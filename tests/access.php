<?php
declare(strict_types=1);
require __DIR__.'/test_bootstrap.php';
function accessCheck(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
function accessReject(callable $fn,string $message): void {
    try { $fn(); } catch(DomainException|InvalidArgumentException|RuntimeException $e) { return; }
    throw new RuntimeException('No rechazó: '.$message);
}
$pdo=Database::pdo(); Schema::migrate();
$admin=(int)$pdo->query("SELECT TOP 1 id FROM dbo.SendMail_Users WHERE role='Admin' AND is_active=1")->fetchColumn();
$_SESSION['auth_user_id']=$admin; Auth::clearCache();
$role=Access::saveRole(0,'Consulta '.bin2hex(random_bytes(3)),['clients.view','campaign.prepare'],0);
$user=UserRepository::create('acl_'.bin2hex(random_bytes(3)),'ACL Test','acl_'.bin2hex(random_bytes(3)).'@example.invalid','Usuario','fixture-pass-123',false);
$pdo->beginTransaction(); Access::saveUser($user,$role,['clients.view'=>0,'invoice.export'=>1]); BranchRepository::saveUserBranches($user,[1]); $pdo->commit();
$_SESSION['auth_user_id']=$user; Auth::clearCache();
accessCheck(!Auth::can('bot.edit') && !Auth::can('bot.publish'),'Permisos del constructor separados de campañas');
accessCheck(!Auth::can('clients.view'),'Denegación individual prevalece sobre rol');
accessCheck(Auth::can('invoice.export'),'Permiso individual adicional');
accessCheck(Auth::can('campaign.prepare'),'Herencia del rol');
accessCheck(!Auth::can('campaign.email.send'),'Preparar no autoriza enviar');
accessReject(fn()=>AccessPolicy::send('campaign',['channel'=>'both','scheduled_at'=>'']), 'envío mixto requiere ambos canales');
accessReject(fn()=>AccessPolicy::enforce('unknown.php'),'Ruta nueva denegada');
accessReject(fn()=>Access::saveRole(0,'Escalada',['admin.roles'],0),'Administración no autorizada');
accessCheck(!AccessPolicy::canPage('clients.php'),'URL bloqueada');
accessCheck(AccessPolicy::canPage('invoice_export.php'),'URL autorizada por excepción');
$_SESSION['auth_user_id']=$admin; Auth::clearCache();
$r=Access::role($role); Access::saveRole($role,$r['name'],['clients.view'],(int)$r['revision']);
accessReject(fn()=>Access::saveRole($role,$r['name'],[],(int)$r['revision']),'Conflicto de edición');
$pdo->beginTransaction(); Access::saveUser($user,$role,[]); $pdo->commit();
$_SESSION['auth_user_id']=$user; Auth::clearCache();
accessCheck(Auth::can('clients.view') && !Auth::can('invoice.export') && !Auth::can('campaign.prepare'),'Actualización y revocación');
$_SESSION['auth_user_id']=$admin; Auth::clearCache();
$delegateRole=Access::saveRole(0,'Delegado '.bin2hex(random_bytes(3)),['admin.users','admin.roles','clients.view'],0);
$pdo->beginTransaction(); Access::saveUser($user,$delegateRole,[]); $pdo->commit();
$_SESSION['auth_user_id']=$user; Auth::clearCache();
accessReject(fn()=>Access::saveRole(0,'Escalada 2',['admin.database'],0),'Delegado no puede conceder permiso superior');
accessReject(fn()=>UserRepository::update($admin,'hijack','hijack','hijack@example.invalid','Usuario',true),'Proteger Admin');
accessReject(fn()=>UserRepository::setPassword($admin,'hijacked-pass',true),'Proteger contraseña Admin');
$_SESSION['auth_user_id']=$admin; Auth::clearCache();
$default=(int)$pdo->query("SELECT id FROM dbo.SendMail_Roles WHERE name=N'Usuario'")->fetchColumn();
// A channel permission does not grant the other channel or scheduling.
$channelRole=Access::saveRole(0,'Canal '.bin2hex(random_bytes(3)),['campaign.prepare','campaign.email.send','campaign.whatsapp.pause'],0);
$pdo->beginTransaction(); Access::saveUser($user,$channelRole,[]); $pdo->commit();
$_SESSION['auth_user_id']=$user; Auth::clearCache();
AccessPolicy::send('campaign',['channel'=>'email','scheduled_at'=>'']);
$s=$pdo->query("INSERT dbo.SendMail_WhatsAppBatches(branch_id,source_type,template_id,name,status) OUTPUT INSERTED.id VALUES(1,'invoice',1,'ACL tipo persistido','queued')"); $waId=(int)$s->fetchColumn();
accessReject(fn()=>ActivityRepository::change('campaign','whatsapp',$waId,'pause'),'No puede falsear tipo de lote WhatsApp');
accessCheck($pdo->query('SELECT status FROM dbo.SendMail_WhatsAppBatches WHERE id='.$waId)->fetchColumn()==='queued','Rechazo conserva lote');
accessReject(fn()=>AccessPolicy::batch('campaign','whatsapp','delete'),'No deriva eliminación WhatsApp a email');
$pdo->exec('DELETE dbo.SendMail_WhatsAppBatches WHERE id='.$waId);
accessReject(fn()=>AccessPolicy::send('campaign',['channel'=>'both','scheduled_at'=>'']), 'No concede WhatsApp');
accessReject(fn()=>AccessPolicy::send('campaign',['channel'=>'email','scheduled_at'=>date('Y-m-d H:i',time()+3600)]), 'Programación requiere permiso específico');
$_SESSION['auth_user_id']=$admin; Auth::clearCache();
$pdo->beginTransaction(); Access::saveUser($user,$role,[]); $pdo->commit();
$pdo->exec('DELETE dbo.SendMail_RolePermissions WHERE role_id='.$channelRole.'; DELETE dbo.SendMail_Roles WHERE id='.$channelRole);
$before=Access::grants($default); Access::migrate($pdo); accessCheck($before===Access::grants($default),'Migración no restaura permisos');
$pdo->exec("UPDATE dbo.SendMail_Settings SET setting_value='20261207-2' WHERE setting_key='schema_version'"); Schema::migrate();
accessCheck((int)UserRepository::find($user)['role_id']===$role && $before===Access::grants($default),'Upgrade conserva asignaciones y permisos');
accessCheck((int)$pdo->query('SELECT COUNT(*) FROM dbo.SendMail_AccessAudit')->fetchColumn()>0,'Auditoría persistida');
$pdo->exec('DELETE dbo.SendMail_UserPermissions WHERE user_id='.$user.'; DELETE dbo.SendMail_UserBranches WHERE user_id='.$user.'; DELETE dbo.SendMail_Users WHERE id='.$user.'; DELETE dbo.SendMail_RolePermissions WHERE role_id IN ('.$role.','.$delegateRole.'); DELETE dbo.SendMail_Roles WHERE id IN ('.$role.','.$delegateRole.')');
$_SESSION['auth_user_id']=$admin; Auth::clearCache();
echo "ACCESS OK: herencia, excepciones, revocación, rutas, canales, delegación, protección Admin, concurrencia, migración y auditoría.\n";
