<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/test_bootstrap.php';
$db=Database::pdo();
if (isset($argv[1])) {
    foreach (['SendMail_Queue','SendMail_WhatsAppQueue'] as $table) {
        $rows=$db->query("SELECT client_oid,context_json FROM dbo.$table WHERE scheduled_at='20990115 12:30:00' AND status='pending' ORDER BY client_oid")->fetchAll();
        $context=json_decode($rows[0]['context_json'],true,512,JSON_THROW_ON_ERROR);
        if ($context['debt_from']!==DebtNotice::startDate()) throw new RuntimeException('Fecha de inicio perdida');
        DebtNotice::verify($context,1);
        if(count($rows)!==2 || array_column($rows,'client_oid')!==['1','2'] ||
            !str_contains($rows[0]['context_json'],'$220,50')) throw new RuntimeException("Cola inesperada $table");
    }
    echo "OK programación en ambas colas\n";
    exit;
}
$db->exec("ALTER TABLE FacturasTel ALTER COLUMN IdCliente nvarchar(80) COLLATE Modern_Spanish_CI_AS NULL;
    ALTER TABLE FacturasTel ADD FEmision date, NroLegal varchar(30), V2_FechaVto date, V2_M_Final decimal(18,2), FPago date;
    CREATE TABLE GMS_Convenios(IdCnvP int,IdCliente varchar(10) COLLATE SQL_Latin1_General_CP850_CI_AS,Estado int,NCuotas int,NFacts int,StrFacts varchar(500));
    CREATE TABLE GMS_CuotasCnvP(IdCnvP int,NCuota int,Estado varchar(2),Monto float,FactsAfectadas varchar(500),Vencimiento date,FPago date)");
$start=str_replace('-','',DebtNotice::startDate());
$db->exec("UPDATE FacturasTel SET Estado='P';
    UPDATE FacturasTel SET Estado='I',V1_FechaVto='$start',V2_FechaVto='20990110',V2_M_Final=110.25,NroLegal=Id WHERE CAST(IdCliente AS int)<=53;
    INSERT FacturasTel(Id,IdCliente,Estado,Autorizada,V1_FechaVto,V2_FechaVto,V2_M_Final,NroLegal)
    VALUES('extra','1','I',1,'$start','20990113',110.25,'OTRA'),
          ('old','1','I',1,'20000101','20000110',300,'ANTERIOR'),
          ('old2','55','I',1,'20000101','20000110',300,'ANTERIOR2'),
          ('today','54','I',1,'".date('Ymd')."','20990101',200,'HOY')");
Settings::saveWhatsapp(['graph_version'=>'v25.0','waba_id'=>'fixture','phone_number_id'=>'fixture','access_token'=>'fixture-only','is_enabled'=>true],1);
$db->exec("INSERT dbo.SendMail_WhatsAppTemplates(branch_id,meta_template_id,name,language,category,status,components_json,body_variables_json,is_active)
    VALUES(1,'fixture-debt','aviso_deuda_detalle','es_AR','UTILITY','APPROVED','[{\"type\":\"BODY\",\"text\":\"Hola {{1}}. Detalle {{2}}. Total {{3}}.\"}]','[]',1)");
$body=DebtNotice::preset(InvoiceRepository::defaultTemplate());
$id=TemplateRepository::save(null,'Deuda','Deuda {{codigo_cliente}}',$body,true);
if(TemplateRepository::find($id)['html_body']!==$body) throw new RuntimeException('El HTML cambió al guardar');

// Historial voluminoso sin cambiar los destinatarios de la prueba de navegador.
$db->beginTransaction();
try {
    $db->exec("UPDATE FacturasTel SET V1_M_Final=100 WHERE Id='today';
        UPDATE FacturasTel SET Estado='I',V1_FechaVto='$start',V2_FechaVto='20990110',V2_M_Final=110.25,NroLegal=Id
        WHERE Id LIKE 'F%' AND CAST(IdCliente AS int)<=1000;
        INSERT FacturasTel(Id,IdCliente,Estado,Autorizada,V1_FechaVto,V2_FechaVto,V2_M_Final,NroLegal)
        SELECT 'P'+a.Id+'-'+b.Id,a.IdCliente,'P',1,'20190101','20190110',100,b.Id
        FROM FacturasTel a CROSS JOIN (SELECT TOP 40 Id FROM FacturasTel ORDER BY Id) b
        WHERE a.Estado='I' AND a.Id LIKE 'F%'");
    $start=microtime(true);
    $list=DebtNotice::subscribers(1);
    if(count($list['rows'])!==1000 || $list['rows'][0]['total']!==22050) throw new RuntimeException('Listado incorrecto con historial');
    echo 'Listado 1000 abonados y 40000 pagadas: '.round(1000*(microtime(true)-$start))." ms\n";
} finally {
    $db->rollBack();
}
