<?php
declare(strict_types=1);
// CLI renderer for the actual editor. No database or network; browser transport is mocked.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../app/helpers.php';
require __DIR__.'/../app/WhatsAppTemplateCreate.php';
final class Auth {
    public static function can(string $code): bool {
        global $argv;
        return $code==='templates.whatsapp.view' || $code==='templates.whatsapp.create' && ($argv[1]??'')!=='readonly'
            || $code==='templates.whatsapp.publish' && ($argv[1]??'')==='publisher';
    }
}
final class BranchRepository { public static function currentId(): int { return 1; } }
$_SESSION = ['csrf_token'=>'browser-fixture'];
$renderRecord = isset($argv[2]) ? json_decode($argv[2],true,32,JSON_THROW_ON_ERROR) : null;
$_GET = $renderRecord ? ['id'=>$renderRecord['id']] : [];
$root = dirname(__DIR__); $code = file_get_contents($root.'/whatsapp_template_create.php');
$code = str_replace("require __DIR__ . '/app/bootstrap.php';", '', $code);
$code = str_replace("WhatsAppTemplateCreate::find(query_string('id'))", '$renderRecord', $code);
$code = str_replace("require __DIR__ . '/app/layout/header.php';", 'echo \'<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="assets/css/app.css"></head><body>\';', $code);
$code = str_replace("require __DIR__ . '/app/layout/footer.php';", 'echo \'</body></html>\';', $code);
$code = str_replace('__DIR__', var_export($root,true), $code);
eval(preg_replace('/^<\?php\s*/','',$code));
