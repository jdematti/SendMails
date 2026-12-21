<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/test_bootstrap.php';
function verifyDiagnostic(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
$db=Database::pdo();
$db->beginTransaction();
try {
    $_SESSION['branch_id']=1;
    $batch=$db->prepare("INSERT dbo.SendMail_WhatsAppBatches(branch_id,source_type,template_id,name,status)
        OUTPUT INSERTED.id VALUES (?,'campaign',1,?,'completed')");
    foreach (['Diagnóstico 45','Historial anterior','Otra sucursal'] as $i=>$name) {
        $batch->execute([$i===2?2:1,$name]);
        $ids[]=(int)$batch->fetchColumn();
        $batch->closeCursor();
    }
    $insert=$db->prepare("INSERT dbo.SendMail_WhatsAppQueue(branch_id,batch_id,template_id,phone_to,status,
        scheduled_at,provider_message_id,failed_at,delivered_at,last_error)
        OUTPUT INSERTED.id VALUES (?,?,1,?,?,'20260101',?,?,?,?)");
    $add=static function(int $batch,int $phone,int $code,string $date) use($ids,$insert):int {
        $branch=$batch===2?2:1;
        $provider='fixture.'.bin2hex(random_bytes(8));
        $insert->execute([$branch,$ids[$batch],(string)(5491100100000+$phone),$code?'failed':'delivered',
            $provider,$code?$date:null,$code?null:$date,$code?'Message undeliverable':null]);
        $id=(int)$insert->fetchColumn();
        $insert->closeCursor();
        if ($code) {
            $payload=json_encode(['errors'=>[['code'=>$code,'title'=>'Meta fixture','error_data'=>['details'=>"Detalle original $code"]]]]);
            WhatsAppRepository::insertEvent($branch,$provider,'failed',new DateTimeImmutable($date),$payload);
        }
        return $id;
    };
    for ($i=1;$i<=45;$i++) $messages[$i]=$add(0,$i,$i<=42?131026:($i<=44?130472:131049),'20260102');
    $add(1,1,131026,'20260101');
    $add(1,1,131026,'20260101');
    $add(1,2,131026,'20260101');
    $add(1,2,0,'20260103');
    $foreign=$add(2,3,131026,'20260101');
    $filters=ActivityRepository::filters(['kind'=>'campaign','channel'=>'whatsapp','batch_id'=>$ids[0],'status'=>'failed']);
    $rows=ActivityRepository::page($filters,1)['rows'];
    $byId=array_column($rows,'diagnostic','id');
    $codes=array_count_values(array_column($byId,'code'));
    ksort($codes);
    verifyDiagnostic(count($rows)===45 && $codes===[130472=>2,131026=>42,131049=>1],'Distribución de fallos');
    verifyDiagnostic($byId[$messages[1]]['campaigns']===2 && $byId[$messages[1]]['warning']!=='','Campañas distintas');
    verifyDiagnostic(!$byId[$messages[2]]['warning'] && !$byId[$messages[3]]['warning'],'Entrega posterior y sucursal');
    foreach ([$messages[1]=>3,$foreign=>0] as $id=>$total) {
        $h=ActivityRepository::filters(['history_id'=>$id,'status'=>'failed']);
        verifyDiagnostic(ActivityRepository::page($h,1)['total']===$total,'Historial por teléfono');
    }
    verifyDiagnostic(WhatsAppDiagnostics::explain('invalid','Fallo local')['technical']==='Fallo local','Sin evento');
    verifyDiagnostic(WhatsAppDiagnostics::explain(null,'Meta (codigo 131049)')['code']==='131049','Rechazo sin webhook');
    verifyDiagnostic(WhatsAppDiagnostics::explain('{"errors":[{"code":99999}]}',null)['code']==='99999','Código nuevo');
    if (in_array('--browser',$argv,true)) $db->commit();
    echo "DIAGNOSTICOS OK · 45 fallos ficticios, historial, repetición, entrega posterior y aislamiento.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
