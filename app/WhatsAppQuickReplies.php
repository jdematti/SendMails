<?php
declare(strict_types=1);

final class WhatsAppQuickReplies
{
    public const FIELDS = ['nombre','linea','factura','periodo','vencimiento','importe','periodo_pagado','referencia'];

    public static function defaults(): array
    {
        $rows = [
            ['recibido','Comprobante recibido','comprobante,transferí,ya pagué,adjunto','¡Gracias! Recibimos el comprobante. Vamos a verificar si el pago ya figura en la cuenta.'],
            ['factura','Enviar factura','factura,boleta,pdf','Te adjunto la factura emitida en {{periodo}}, con vencimiento el {{vencimiento}}. Si no podés abrirla, avisame.'],
            ['pendiente','Pago de otro período','deuda,pendiente,impaga','El pago figura aplicado a la factura emitida en {{periodo_pagado}}. Queda pendiente la factura emitida en {{periodo}} por {{importe}}. ¿Querés que te la envíe?'],
            ['comprobante','Pedir comprobante','pagué,aboné,transferencia','¿Podés enviarnos el comprobante donde se vean la fecha, el importe y la referencia de la operación? Podés ocultar los demás movimientos.'],
            ['acreditado','Pago acreditado','acreditó,ingresó el pago','Ya figura acreditado el pago de la factura emitida en {{periodo_pagado}}. ¡Gracias!'],
            ['reconexion','Reconexión solicitada','reconexión,reconectar,rehabilitar','Ya enviamos la solicitud de reconexión. Te avisamos por acá cuando tengamos la confirmación.'],
            ['soporte','Problema técnico','sin internet,anda mal,sin wifi,técnico,no funciona','¿Desde cuándo tenés el problema? ¿Te pasa en todos los dispositivos o solo en uno?'],
            ['tercero','Consulta de un tercero','mi mamá,mi papá,hija,vecino,amigo,otra persona','¿La consulta es por tu servicio o por el de otra persona? Puedo orientarte sobre cómo pagar. Para compartir datos de la cuenta necesitamos validar la autorización.'],
            ['linea','Identificar servicio','línea,domicilio,servicio','¿Me indicás el número de línea del servicio que querés consultar?'],
            ['recordatorio','Aviso de pago','recordatorio,aviso,corte','El mensaje que recibiste es un recordatorio de pago. ¿Querés que revisemos si el pago ya ingresó?'],
            ['audio','Pedir consulta por escrito','audio','¿Podés escribirnos la consulta en un mensaje de texto? Así podemos revisarla por este medio.'],
            ['reclamo','Reclamo registrado','reclamo,orden de reparación','Registramos tu reclamo con el número {{referencia}}. Si volvés a escribirnos por este tema, podés mencionar ese número.'],
            ['clave','Recuperar acceso','clave,contraseña,acceso','Para recuperar el acceso, te guiamos por el canal de recuperación. No compartas tu contraseña ni códigos por este chat.'],
        ];
        return array_map(static fn($r)=>array_combine(['key','title','keywords','text'],$r)+['enabled'=>true,'pdf'=>$r[0]==='factura'],$rows);
    }

    public static function validate(array $rows): array
    {
        if (!array_is_list($rows) || count($rows)>60) throw new DomainException('Se admiten hasta 60 respuestas.');
        $result=[];
        foreach ($rows as $row) {
            $item=[];
            foreach (['key'=>30,'title'=>70,'keywords'=>250,'text'=>4096] as $field=>$max) {
                if (!is_string($row[$field]??null)) throw new DomainException('Formato incorrecto.');
                $value=trim($row[$field]);
                if (($field!=='keywords' && $value==='') || mb_strlen($value)>$max)
                    throw new DomainException('Revisá el atajo, el título, las palabras clave y el mensaje.');
                $item[$field]=$value;
            }
            $key=$item['key'];
            if (!preg_match('/^[a-z][a-z0-9_-]*$/D',$key) || isset($result[$key]))
                throw new DomainException('Usá un atajo único en minúsculas sin espacios ni acentos.');
            $rest=str_replace(array_map(fn($k)=>'{{'.$k.'}}',self::FIELDS),'',$item['text']);
            if (str_contains($rest,'{{') || str_contains($rest,'}}')) throw new DomainException("Variable desconocida en /$key.");
            foreach (['enabled','pdf'] as $flag) {
                if (!is_bool($row[$flag]??null)) throw new DomainException('Configuración incorrecta.');
                $item[$flag]=$row[$flag];
            }
            if ($item['pdf'] && mb_strlen($item['text'])>1024) throw new DomainException("El comentario de /$key supera 1024 caracteres.");
            $result[$key]=$item;
        }
        return array_values($result);
    }

    public static function checkBranch(int $branch,int $user,bool $admin): void
    {
        if ($branch<=0 || empty(BranchRepository::find($branch)['is_active'])
            || (!$admin && !in_array($branch,BranchRepository::idsForUser($user),true)))
            throw new DomainException('Sucursal no disponible.');
    }

    private static function read(int $branch,bool $lock=false): array
    {
        $hint=$lock?' WITH (UPDLOCK,HOLDLOCK)':'';
        $stmt=Database::pdo()->prepare("SELECT setting_value FROM dbo.SendMail_Settings$hint WHERE setting_key=?");
        $stmt->execute(["wa_quick_$branch"]);
        $raw=$stmt->fetchColumn();
        $stmt->closeCursor();
        return ['revision'=>hash('sha256',(string)$raw),'rows'=>$raw===false?self::defaults():json_decode($raw,true,16,JSON_THROW_ON_ERROR)];
    }

    public static function catalog(int $branch,bool $manage): array
    {
        $data=self::read($branch);
        if (!$manage) $data['rows']=array_values(array_filter($data['rows'],fn($r)=>$r['enabled']));
        return $data;
    }

    public static function save(int $branch,string $revision,array $rows): array
    {
        $json=json_encode(self::validate($rows),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $db=Database::pdo();
        $db->beginTransaction();
        try {
            if (self::read($branch,true)['revision']!==$revision)
                throw new DomainException('Otra persona modificó las respuestas. Cerrá y volvé a abrir la configuración.');
            $stmt=$db->prepare('UPDATE dbo.SendMail_Settings SET setting_value=?,updated_at=SYSDATETIME() WHERE setting_key=?');
            $stmt->execute([$json,"wa_quick_$branch"]);
            if (!$stmt->rowCount()) {
                $db->prepare('INSERT dbo.SendMail_Settings(setting_key,setting_value) VALUES(?,?)')->execute(["wa_quick_$branch",$json]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return self::catalog($branch,true);
    }

    public static function context(int $branch,string $phone): array
    {
        $country=(string)Settings::whatsapp($branch)['country_code'];
        $matches=ClientRepository::matchesByWhatsAppPhone($branch,[$phone],$country)[$phone]??[];
        if (count($matches)!==1) throw new DomainException('No hay un único titular asociado. Verificá los datos y completá el texto manualmente.');
        $accounts=new BotAccounts($branch);
        $client=(string)$matches[0]['oid'];
        $lines=$accounts->services('client',$client);
        if (count($lines)!==1) throw new DomainException('No hay una única línea activa. Confirmá la línea y completá los datos manualmente.');
        $line=$lines[0]['line'];
        $owner=$accounts->owner($line);
        if (!$owner || !$owner['active'] || $owner['client']!==$client || WhatsAppPhone::normalize((string)$owner['mobile'],$country)!==$phone)
            throw new DomainException('No se pudo verificar el servicio.');
        return self::fields($matches[0]['name'],$line,$accounts->account($client,$line));
    }

    public static function fields(string $name,string $line,array $account): array
    {
        if ($account['issues']) throw new DomainException('La cuenta requiere revisión manual.');
        $result=['nombre'=>$name,'linea'=>$line,'pending'=>[],'paid'=>[]];
        foreach ($account['details'] as $id=>$detail) {
            $result['pending'][]=['factura'=>$account['numbers'][$id],'importe'=>$detail['amount'],
                'vencimiento'=>self::date($detail['due']),'periodo'=>self::date($detail['issued'],true)];
        }
        foreach ($account['paidInvoices']??[] as $invoice) {
            $result['paid'][]=['factura'=>$invoice['number'],'periodo_pagado'=>self::date($invoice['issued'],true)];
        }
        return $result;
    }

    private static function date(?string $date,bool $month=false): string
    {
        if (!$date || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$date,$m)) return '';
        return ($month?'':$m[3].'/').$m[2].'/'.$m[1];
    }
}
