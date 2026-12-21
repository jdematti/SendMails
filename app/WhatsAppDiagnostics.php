<?php
declare(strict_types=1);

/** Read-only interpretation of the original delivery events, including older campaigns. */
final class WhatsAppDiagnostics
{
    public const WARNING = 'Posible número sin WhatsApp';
    private const CATALOG = [
        '131026' => ['Entrega', 'Mensaje no entregado. Meta no especificó la causa.',
            'Verificá el número y si el destinatario usa WhatsApp. Este error por sí solo no confirma que el número sea inválido.'],
        '130472' => ['Experimento de Meta', 'Meta excluyó al destinatario de este envío por un experimento.',
            'No reintentes la campaña para este número. Si necesitás comunicarte, usá otro canal autorizado.'],
        '131049' => ['Restricción de Meta', 'Meta limitó la entrega del mensaje comercial.',
            'Evitá el reenvío inmediato. Revisá la frecuencia y la relevancia de tus campañas.'],
    ];

    public static function explain(?string $json, ?string $fallback): array
    {
        $payload = json_decode((string)$json, true);
        $errors = $payload['errors'] ?? [];
        // A rejected API request may never get a provider id or webhook event.
        if (!$errors && preg_match('/\(c[oó]digo (\d+)\)\s*$/iu',(string)$fallback,$match)) {
            $errors=[['code'=>$match[1],'message'=>$fallback]];
        }
        $parts = ['code'=>[], 'category'=>[], 'description'=>[], 'action'=>[], 'technical'=>[]];
        foreach (is_array($errors) ? $errors : [] as $error) {
            if (!is_array($error)) continue;
            $code = is_scalar($error['code'] ?? null) ? (string)$error['code'] : '';
            $parts['code'][] = $code;
            [$parts['category'][], $parts['description'][], $parts['action'][]] = self::CATALOG[$code] ??
                ['Otro error de Meta', 'Meta informó un fallo sin clasificación local.', 'Revisá el detalle original y consultá el código en la documentación de Meta.'];
            foreach ([$error['title'] ?? null, $error['message'] ?? null, $error['error_data']['details'] ?? null] as $text) {
                if (is_string($text) && trim($text)!=='') $parts['technical'][] = $text;
            }
        }
        if (!$parts['category']) {
            $parts['category'][] = 'Sin evento detallado';
            $parts['description'][] = 'No hay un diagnóstico de Meta disponible.';
            $parts['action'][] = 'Revisá el error registrado y el estado del envío antes de decidir si corresponde reintentar.';
        }
        if (!$parts['technical']) $parts['technical'][] = $fallback ?: 'Sin detalle original';
        $result = array_map(static fn($values)=>implode(' | ',array_unique(array_diff($values,['']))), $parts);
        $result['undeliverable'] = in_array('131026',$parts['code'],true);
        return $result;
    }

    // One lookup per group of destinations. The queue already stores normalized phone numbers.
    public static function annotate(PDO $db, int $branch, array $rows): array
    {
        $phones = $targets = [];
        foreach ($rows as $index=>$row) {
            if ($row['channel']!=='whatsapp' || $row['status']!=='failed') continue;
            $phones[] = $row['recipient'];
            $targets[$row['id']] = $index;
        }
        if (!$phones) return $rows;
        $phones = array_values(array_unique($phones));
        $marks = implode(',',array_fill(0,count($phones),'?'));
        $stmt = $db->prepare("SELECT q.id,q.phone_to,q.status,q.batch_id,b.source_type,ev.payload_json,
            CASE WHEN q.status='failed' THEN q.last_error END AS last_error
            FROM dbo.SendMail_WhatsAppQueue q
            INNER JOIN dbo.SendMail_WhatsAppBatches b ON b.branch_id=q.branch_id AND b.id=q.batch_id
            OUTER APPLY (SELECT TOP 1 e.payload_json FROM dbo.SendMail_WhatsAppEvents e
                WHERE q.status='failed' AND e.branch_id=q.branch_id AND e.event_status='failed'
                AND e.provider_message_id=q.provider_message_id COLLATE DATABASE_DEFAULT
                ORDER BY e.event_at DESC,e.id DESC) ev
            WHERE q.branch_id=? AND q.phone_to IN ($marks) AND q.status IN ('failed','delivered','read')
            ORDER BY COALESCE(q.failed_at,q.delivered_at,q.read_at,q.created_at) DESC,q.id DESC");
        $stmt->execute([$branch,...$phones]);
        $campaigns = $delivered = $failed = [];
        while ($item=$stmt->fetch(PDO::FETCH_ASSOC)) {
            $phone=$item['phone_to'];
            if ($item['status']!=='failed') {
                $delivered[$phone]=true;
                continue;
            }
            $failed[$phone]=($failed[$phone]??0)+1;
            $index=$targets[$item['id']]??null;
            $info=self::explain($item['payload_json'],$item['last_error']);
            if ($index!==null) $rows[$index]['diagnostic']=$info;
            if ($info['undeliverable'] && $item['source_type']==='campaign' && !isset($delivered[$phone])) {
                $campaigns[$phone][$item['batch_id']]=true;
            }
        }
        foreach ($targets as $index) {
            $phone=$rows[$index]['recipient'];
            $info=$rows[$index]['diagnostic']??self::explain(null,$rows[$index]['last_error']);
            $count=count($campaigns[$phone]??[]);
            $rows[$index]['diagnostic']=$info+['failures'=>$failed[$phone]??0,'campaigns'=>$count,
                'warning'=>$count>=2 ? self::WARNING : ''];
        }
        return $rows;
    }

    public static function exportRows(PDO $db,int $branch,PDOStatement $stmt): Generator
    {
        do {
            $chunk=[];
            while (count($chunk)<500 && ($row=$stmt->fetch(PDO::FETCH_ASSOC))) $chunk[]=$row;
            yield from self::annotate($db,$branch,$chunk);
        } while (count($chunk)===500);
    }
}
