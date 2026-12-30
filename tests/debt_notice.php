<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
foreach (['DebtNotice','MailerService','WhatsAppRepository','WhatsAppBusinessService'] as $file)
    require_once __DIR__."/../app/$file.php";

function expectDebt(bool $ok): void {
    if (!$ok) throw new RuntimeException('Falla en la prueba de deuda');
}
$base = ['status'=>'I','authorized'=>1,'issued'=>'2026-01-01','due'=>'2026-01-10',
    'second'=>'2026-01-20','firstAmount'=>100,'secondAmount'=>110.25,'paid'=>null];
$rows = [];
foreach (['A<1','B','C','D','E'] as $i=>$number) $rows[] = ['id'=>$i+1,'number'=>$number]+$base;
$rows[2]['status']='P';
$rows[3]['due']='2026-01-15';
$rows[4]['authorized']=0;
$items=DebtNotice::items($rows,[],'2026-01-15');
$lines=DebtNotice::lines($items);
expectDebt(count($lines)===3 && str_contains($lines[0],'10/01/2026') && str_contains($lines[2],'$220,50'));
expectDebt(DebtNotice::items($rows,[],'2026-01-10')===[]);
$context=['debt_lines'=>$lines];
$html=MailerService::render(DebtNotice::TOKEN,$context);
expectDebt(str_contains($html,'A&lt;1') && substr_count($html,'<br>')===2);
$body=DebtNotice::preset(['web'=>'example.invalid','instagram'=>'ejemplo']);
expectDebt(str_contains($body,'instagram.com/ejemplo') && !str_contains($body,'facebook.com/'));
$items[0][4]='https://example.invalid/?a=1&b=2';
$rendered=MailerService::renderCampaignHtml($body,['debt_items'=>$items,'razon_social'=>'A&B','codigo_cliente'=>'12','url_baja'=>'https://example.invalid']);
expectDebt(str_contains($rendered,'a=1&amp;b=2') && str_contains($rendered,'A&amp;B') && str_contains($rendered,'A&lt;1') && !str_contains($rendered,'{{'));
expectDebt(substr_count($rendered,'<tfoot>')===1 && substr_count($rendered,'$220,50')===1);
expectDebt(substr_count($rendered,'$110,25')===2);
$template=['name'=>'aviso','language'=>'es','body_variables_json'=>'["razon_social"]',
    'components_json'=>'[{"type":"BODY","text":"Detalle {{1}}."}]','body_parameter_values'=>[1=>DebtNotice::TOKEN]];
$preview=WhatsAppBusinessService::templatePreview([],$template,$context);
expectDebt($preview['body']==='Detalle '.implode(' | ',$lines).'.');
$wa=['name'=>'aviso_deuda_detalle','category'=>'UTILITY','language'=>'es_AR',
    'components_json'=>'[{"type":"BODY","text":"Hola {{1}}. Detalle {{2}}. Total {{3}}."}]'];
expectDebt(WhatsAppRepository::matchesSource($wa,'campaign') && !WhatsAppRepository::matchesSource($wa,'invoice'));
$preview=WhatsAppBusinessService::templatePreview([],$wa,$context+['razon_social'=>'Alex']);
expectDebt($preview['body']==='Hola Alex. Detalle '.$lines[0].' | '.$lines[1].'. Total $220,50.');
echo "OK deuda\n";

if (getenv('SENDMAILS_TEST_DATABASE')) {
    final class BranchRepository {
        public static PDO $db;
        public static function pdo(int $id): PDO { return self::$db; }
    }
    $dbName = getenv('SENDMAILS_TEST_DATABASE');
    if (!preg_match('/^SendMails_Agility_Test_[a-f0-9]{12}$/D',$dbName)) exit(1);
    $db = BranchRepository::$db = new PDO('sqlsrv:Server=.\SQLEXPRESS;TrustServerCertificate=1;Database='.$dbName);
    $db->exec(file_get_contents(__DIR__.'/bot_accounts.sql'));
    $db->exec("ALTER TABLE FacturasTel ALTER COLUMN IdCliente varchar(10) COLLATE SQL_Latin1_General_CP850_CI_AS NULL;
        ALTER TABLE GMS_Convenios ALTER COLUMN IdCliente varchar(10) COLLATE Modern_Spanish_CI_AS NULL");
    $db->exec("INSERT FacturasTel VALUES(5,'a','654321','I',1,'20240101','E','20240111','20240121',100,110,null)");
    $selected = DebtNotice::select([['oid'=>'a'],['oid'=>'b'],['oid'=>'c']],1);
    expectDebt(count($selected)===2);
    expectDebt(count($selected[0]['debt_lines'])===3 && str_contains($selected[0]['debt_lines'][2],'$220,00'));
    expectDebt(count($selected[1]['debt_lines'])===2 && str_contains($selected[1]['debt_lines'][0],'Factura D'));
    DebtNotice::verify($selected[0],1);
    $db->exec("UPDATE FacturasTel SET Estado='P' WHERE Id=5");
    try { DebtNotice::verify($selected[0],1); throw new LogicException('Pago ignorado'); }
    catch (RuntimeException $e) { expectDebt(str_contains($e->getMessage(),'desde la revisión')); }
    echo "OK SQL Server\n";
}
