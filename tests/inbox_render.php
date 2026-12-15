<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../app/helpers.php';
final class Auth {
    public static function currentUser(): array { return ['id'=>7,'role'=>'Admin','full_name'=>'Operador de prueba']; }
    public static function isAdmin(): bool { return true; }
    public static function can(string $permission): bool { return $permission !== 'campaign.prepare'; }
}
final class Database { public static function configExists(): bool { return true; } }
final class AccessPolicy { public static function canPage(string $href): bool { return true; } }
final class Access { public static function effective(array $user): array { return array_fill_keys(['inbox.view','inbox.manage','inbox.take','inbox.assign','inbox.close','inbox.reply','worker.view','worker.start','worker.stop'],true); } }
final class BranchRepository {
    public static function active(): array { return [['id'=>1,'name'=>'Olavarría'],['id'=>2,'name'=>'Pehuajó']]; }
    public static function selected(): array { return self::active()[0]; }
}
final class WorkerRuntime {
    public static function serviceStatus(int $branch): array { return ['healthy'=>true,'label'=>'Activo','enabled'=>true,'state'=>'active','revision'=>1,'message'=>'Proceso automático activo.','detail'=>'','last_activity'=>'2026-12-15 12:00']; }
}
final class Settings { public static function whatsapp(int $branch): array { return ['display_phone'=>'+54 9 2284 59-9522']; } }
$_SESSION=['csrf_token'=>'inbox-browser-fixture'];
$_SERVER['SCRIPT_NAME']='/whatsapp_inbox.php';
define('APP_NAME','SendMails');
$root=dirname(__DIR__); $code=file_get_contents($root.'/whatsapp_inbox.php');
$code=str_replace("require __DIR__ . '/app/bootstrap.php';",'', $code);
$code=str_replace('__DIR__',var_export($root,true),$code);
eval(preg_replace('/^<\?php\s*/','',$code));
