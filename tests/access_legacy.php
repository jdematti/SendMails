<?php
declare(strict_types=1);
require __DIR__.'/test_bootstrap.php';
$pdo=Database::pdo(); Schema::migrate();
// Reproduce the historical user table lacking a candidate key, preserving rows.
$pdo->exec('DROP TABLE dbo.SendMail_UserPermissions');
$keys=$pdo->query("SELECT name FROM sys.foreign_keys WHERE parent_object_id=OBJECT_ID('dbo.SendMail_Users') AND referenced_object_id=OBJECT_ID('dbo.SendMail_Roles')")->fetchAll(PDO::FETCH_COLUMN);
foreach($keys as $key) $pdo->exec('ALTER TABLE dbo.SendMail_Users DROP CONSTRAINT ['.str_replace(']',']]',$key).']');
$pdo->exec("ALTER TABLE dbo.SendMail_Users DROP COLUMN role_id;
    ALTER TABLE dbo.SendMail_Users DROP CONSTRAINT PK_SendMail_Users;
    DROP TABLE dbo.SendMail_RolePermissions; DROP TABLE dbo.SendMail_Roles;
    DROP TABLE dbo.SendMail_Permissions; DROP TABLE dbo.SendMail_AccessAudit;
    DELETE dbo.SendMail_Settings WHERE setting_key='access_seeded';
    UPDATE dbo.SendMail_Settings SET setting_value='20261207-2' WHERE setting_key='schema_version';");
$before=$pdo->query('SELECT id,username,password_hash,role FROM dbo.SendMail_Users ORDER BY id')->fetchAll();
Schema::migrate(); Schema::migrate();
$after=$pdo->query('SELECT id,username,password_hash,role FROM dbo.SendMail_Users ORDER BY id')->fetchAll();
if($before!==$after) throw new RuntimeException('La migración alteró usuarios existentes.');
if(!(int)$pdo->query("SELECT COUNT(*) FROM sys.indexes WHERE object_id=OBJECT_ID('dbo.SendMail_Users') AND name='UX_SendMail_Users_id_Roles' AND is_unique=1")->fetchColumn()) throw new RuntimeException('Falta clave candidata.');
if(!(int)$pdo->query("SELECT COUNT(*) FROM sys.foreign_keys WHERE parent_object_id=OBJECT_ID('dbo.SendMail_UserPermissions') AND referenced_object_id=OBJECT_ID('dbo.SendMail_Users')")->fetchColumn()) throw new RuntimeException('Falta referencia de permisos a usuarios.');
// Invalid historical IDs must fail before creating access tables or changing data.
$pdo->beginTransaction();
try {
    $pdo->exec('DROP TABLE dbo.SendMail_UserPermissions; DROP INDEX UX_SendMail_Users_id_Roles ON dbo.SendMail_Users');
    $pdo->exec("SET IDENTITY_INSERT dbo.SendMail_Users ON; INSERT dbo.SendMail_Users(id,username,full_name,email,password_hash,role) SELECT MIN(id),'legacy_duplicate','Legacy','legacy-duplicate@example.invalid','fixture','Usuario' FROM dbo.SendMail_Users; SET IDENTITY_INSERT dbo.SendMail_Users OFF");
    $rejected=false;
    try { Access::migrate($pdo); } catch(RuntimeException $e) { $rejected=str_contains($e->getMessage(),'duplicados o nulos'); }
    if(!$rejected) throw new RuntimeException('Se aceptaron IDs duplicados.');
} finally { $pdo->rollBack(); }
echo "ACCESS LEGACY OK: usuarios sin clave primaria, datos conservados, FK válida, idempotencia y rechazo de duplicados.\n";
