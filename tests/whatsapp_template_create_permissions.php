<?php
declare(strict_types=1);
require __DIR__.'/../app/helpers.php';
require __DIR__.'/../app/AccessPolicy.php';
require __DIR__.'/../app/WhatsAppTemplateCreate.php';
require __DIR__.'/../app/CampaignMedia.php';
final class Auth {
    public static array $permissions = [];
    public static function requirePermission(string $code): void {
        if ($code !== '' && !in_array($code,self::$permissions,true)) throw new DomainException('Permiso denegado: '.$code);
    }
    public static function currentUser(): array { return ['id'=>7]; }
}
final class BranchRepository {
    public static bool $access = true;
    public static function currentId(): int { return 1; }
    public static function userCanAccess(int $user, int $branch): bool { return self::$access; }
}
function pdeny(callable $fn): void {
    try { $fn(); } catch (DomainException) { return; }
    throw new RuntimeException('Faltó rechazar una operación sin permisos.');
}
$_SERVER['REQUEST_METHOD']='POST'; $_GET=[];
Auth::$permissions=['templates.whatsapp.view','templates.whatsapp.create'];
$_POST=['action'=>'save']; AccessPolicy::enforce('whatsapp_template_create_api.php');
$_POST=['action'=>'submit']; pdeny(fn()=>AccessPolicy::enforce('whatsapp_template_create_api.php'));
pdeny(fn()=>WhatsAppTemplateCreate::submit(str_repeat('a',64),1));
Auth::$permissions=['templates.whatsapp.view','templates.whatsapp.publish'];
$_POST=['action'=>'submit']; AccessPolicy::enforce('whatsapp_template_create_api.php');
$_POST=['action'=>'save']; pdeny(fn()=>AccessPolicy::enforce('whatsapp_template_create_api.php'));
pdeny(fn()=>WhatsAppTemplateCreate::save('',0,[]));
pdeny(fn()=>CampaignMedia::store(__FILE__,'test.png','template'));
Auth::$permissions=['templates.whatsapp.view'];
$_POST=['action'=>'check']; AccessPolicy::enforce('whatsapp_template_create_api.php');
$_GET=['kind'=>'template']; pdeny(fn()=>AccessPolicy::enforce('campaign_media.php'));
$_SERVER['REQUEST_METHOD']='GET'; AccessPolicy::enforce('campaign_media.php');
BranchRepository::$access=false;
pdeny(fn()=>WhatsAppTemplateCreate::find(str_repeat('a',64)));
pdeny(fn()=>WhatsAppTemplateCreate::check(str_repeat('a',64)));
Auth::$permissions=[];
pdeny(fn()=>AccessPolicy::enforce('whatsapp_template_create.php'));
pdeny(fn()=>AccessPolicy::enforce('whatsapp_template_create_api.php'));
echo "TEMPLATE CREATE PERMISSIONS OK: crear/publicar separados, comprobación en servidor, imágenes privadas y sucursal.\n";
