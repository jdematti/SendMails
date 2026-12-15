<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../app/helpers.php';
final class Auth {
    public static function currentUser(): array { return ['id'=>7]; }
    public static function isAdmin(): bool { return true; }
    public static function can(string $permission): bool { return true; }
}
final class BranchRepository { public static function active(): array { return [['id'=>1,'name'=>'Olavarría']]; } }
final class Settings { public static function whatsapp(int $branch): array { return ['display_phone'=>'+54 9 2284 59-9522']; } }
$_SESSION=['csrf_token'=>'inbox-browser-fixture'];
$root=dirname(__DIR__); $code=file_get_contents($root.'/whatsapp_inbox.php');
$code=str_replace("require __DIR__ . '/app/bootstrap.php';",'', $code);
$header='<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bandeja WhatsApp</title><link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/whatsapp-inbox.css"></head><body class="wa-inbox-page"><div class="app-shell"><aside class="sidebar"><h2>SendMails</h2></aside><main class="main"><header class="topbar"><h1>Bandeja de WhatsApp</h1></header>';
$code=str_replace("require __DIR__ . '/app/layout/header.php';",'echo '.var_export($header,true).';', $code);
$code=str_replace("require __DIR__ . '/app/layout/footer.php';",'echo \'</main></div></body></html>\';', $code);
$code=str_replace('__DIR__',var_export($root,true),$code);
eval(preg_replace('/^<\?php\s*/','',$code));
