<?php
declare(strict_types=1);

/** Permissions are global per user; branch membership remains a separate check. */
final class Access
{
    private static array $cache = [];
    public static function clear(): void { self::$cache=[]; }

    public static function catalog(): array
    {
        $groups = [
            'prospects'=>['Contactos potenciales', ['view'=>'Consultar y seleccionar para campañas','create'=>'Crear contactos','edit'=>'Editar contactos y autorizaciones','import'=>'Importar contactos']],
            'clients'=>['Clientes', ['view'=>'Consultar','exclude'=>'Gestionar exclusiones']],
            'campaign'=>['Campañas', ['view'=>'Consultar','prepare'=>'Preparar borradores']],
            'invoice'=>['Facturas', ['view'=>'Consultar','prepare'=>'Preparar borradores','export'=>'Exportar']],
            'templates.campaign'=>['Plantillas de campañas', ['view'=>'Consultar','draft'=>'Editar borradores','publish'=>'Publicar','test'=>'Enviar pruebas']],
            'templates.invoice'=>['Plantillas de facturas', ['view'=>'Consultar','draft'=>'Editar borradores','publish'=>'Publicar','test'=>'Enviar pruebas']],
            'templates.whatsapp'=>['Plantillas WhatsApp', ['view'=>'Consultar','create'=>'Crear y editar borradores','edit'=>'Editar variables','sync'=>'Sincronizar','publish'=>'Crear y modificar plantillas en Meta']],
            'bot'=>['Constructor de conversaciones',['edit'=>'Editar y copiar borradores','publish'=>'Publicar conversaciones']],
            'inbox'=>['Bandeja WhatsApp', ['view'=>'Consultar','reply'=>'Responder','take'=>'Tomar conversación','assign'=>'Asignar','close'=>'Cerrar','manage'=>'Gestionar conversaciones de otros']],
            'history'=>['Seguimiento e historial', ['view'=>'Consultar','preview'=>'Previsualizar purga','purge'=>'Ejecutar purga']],
            'worker'=>['Servicio de envíos', ['view'=>'Consultar estado','start'=>'Iniciar','stop'=>'Detener']],
            'admin'=>['Administración', ['users'=>'Administrar usuarios','roles'=>'Administrar roles','branches'=>'Administrar sucursales','smtp'=>'Configurar SMTP','meta'=>'Configurar Meta','database'=>'Configurar base central','settings'=>'Configurar enlaces de recuperación']],
        ];
        foreach (['campaign'=>'Campañas','invoice'=>'Facturas'] as $kind=>$label) {
            foreach (['email'=>'Email','whatsapp'=>'WhatsApp'] as $channel=>$name) {
                $actions=['send'=>'Enviar','schedule'=>'Programar','pause'=>'Pausar','resume'=>'Reanudar','stop'=>'Detener'];
                if($channel==='email') $actions['delete']='Eliminar';
                $groups[$kind.'.'.$channel]=[$label.' · '.$name, $actions];
            }
        }
        $result=[];
        foreach ($groups as $prefix=>[$group,$actions]) foreach ($actions as $action=>$label) $result[$prefix.'.'.$action]=['group'=>$group,'label'=>$label];
        return $result;
    }

    public static function migrate(PDO $pdo): void
    {
        // Older installations can have sequence-backed IDs without a primary key.
        // SQL Server requires an unfiltered unique key before accepting a foreign key.
        self::ensureUserKey($pdo);
        $pdo->exec("IF OBJECT_ID('dbo.SendMail_Roles','U') IS NULL CREATE TABLE dbo.SendMail_Roles (
            id int IDENTITY PRIMARY KEY, name nvarchar(100) NOT NULL UNIQUE, revision int NOT NULL DEFAULT 1);
            IF OBJECT_ID('dbo.SendMail_Permissions','U') IS NULL CREATE TABLE dbo.SendMail_Permissions (
            code varchar(100) NOT NULL PRIMARY KEY);
            IF OBJECT_ID('dbo.SendMail_RolePermissions','U') IS NULL CREATE TABLE dbo.SendMail_RolePermissions (
            role_id int NOT NULL REFERENCES dbo.SendMail_Roles(id), permission varchar(100) NOT NULL REFERENCES dbo.SendMail_Permissions(code), PRIMARY KEY(role_id,permission));
            IF OBJECT_ID('dbo.SendMail_UserPermissions','U') IS NULL CREATE TABLE dbo.SendMail_UserPermissions (
            user_id int NOT NULL REFERENCES dbo.SendMail_Users(id), permission varchar(100) NOT NULL REFERENCES dbo.SendMail_Permissions(code), allowed bit NOT NULL, PRIMARY KEY(user_id,permission));
            IF OBJECT_ID('dbo.SendMail_AccessAudit','U') IS NULL CREATE TABLE dbo.SendMail_AccessAudit (
            id bigint IDENTITY PRIMARY KEY, actor_id int NULL, event nvarchar(80) NOT NULL, target_id int NOT NULL,
            before_json nvarchar(max) NULL, after_json nvarchar(max) NULL, created_at datetime2 NOT NULL DEFAULT SYSDATETIME());");
        if (!$pdo->query("SELECT COL_LENGTH('dbo.SendMail_Users','role_id')")->fetchColumn()) {
            $pdo->exec('ALTER TABLE dbo.SendMail_Users ADD role_id int NULL REFERENCES dbo.SendMail_Roles(id)');
        }
        foreach (self::catalog() as $code=>$unused) {
            $s=$pdo->prepare('IF NOT EXISTS (SELECT 1 FROM dbo.SendMail_Permissions WHERE code=?) INSERT dbo.SendMail_Permissions(code) VALUES (?)');
            $s->execute([$code,$code]);
        }
        // A marker prevents subsequent migrations from restoring removed grants.
        if (!$pdo->query("SELECT COUNT(*) FROM dbo.SendMail_Settings WHERE setting_key='access_seeded'")->fetchColumn()) {
            $pdo->exec("INSERT dbo.SendMail_Roles(name) VALUES (N'Usuario');");
            $id=(int)$pdo->query("SELECT id FROM dbo.SendMail_Roles WHERE name=N'Usuario'")->fetchColumn();
            foreach (self::catalog() as $code=>$unused) {
                if (str_starts_with($code,'bot.') || str_starts_with($code,'admin.') || str_starts_with($code,'prospects.') || in_array($code,['history.preview','history.purge','inbox.manage','templates.whatsapp.publish','templates.whatsapp.create'],true)) continue;
                $s=$pdo->prepare('INSERT dbo.SendMail_RolePermissions(role_id,permission) VALUES (?,?)'); $s->execute([$id,$code]);
            }
            $s=$pdo->prepare("UPDATE dbo.SendMail_Users SET role_id=? WHERE role='Usuario'"); $s->execute([$id]);
            $pdo->exec("INSERT dbo.SendMail_Settings(setting_key,setting_value) VALUES ('access_seeded','1')");
        }
    }

    private static function ensureUserKey(PDO $pdo): void
    {
        $hasKey=$pdo->query("SELECT COUNT(*) FROM sys.indexes i
            WHERE i.object_id=OBJECT_ID('dbo.SendMail_Users') AND i.is_unique=1
              AND i.has_filter=0 AND i.is_disabled=0 AND i.is_hypothetical=0
              AND (SELECT COUNT(*) FROM sys.index_columns ic WHERE ic.object_id=i.object_id
                   AND ic.index_id=i.index_id AND ic.key_ordinal>0)=1
              AND EXISTS (SELECT 1 FROM sys.index_columns ic JOIN sys.columns c
                   ON c.object_id=ic.object_id AND c.column_id=ic.column_id
                   WHERE ic.object_id=i.object_id AND ic.index_id=i.index_id
                   AND ic.key_ordinal=1 AND c.name='id')")->fetchColumn();
        if ((int)$hasKey>0) return;
        $invalid=$pdo->query("SELECT CASE WHEN EXISTS (SELECT 1 FROM dbo.SendMail_Users WHERE id IS NULL)
            OR EXISTS (SELECT id FROM dbo.SendMail_Users GROUP BY id HAVING COUNT(*)>1)
            THEN 1 ELSE 0 END")->fetchColumn();
        if ((int)$invalid) throw new RuntimeException('No se pueden migrar los permisos: SendMail_Users contiene IDs duplicados o nulos. Se requiere revisar esos datos sin reasignar usuarios automáticamente.');
        $pdo->exec('CREATE UNIQUE NONCLUSTERED INDEX UX_SendMail_Users_id_Roles ON dbo.SendMail_Users(id)');
    }

    public static function roles(): array { return Database::pdo()->query('SELECT * FROM dbo.SendMail_Roles ORDER BY name')->fetchAll(); }
    public static function role(int $id): ?array {
        $s=Database::pdo()->prepare('SELECT * FROM dbo.SendMail_Roles WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null;
    }
    public static function grants(int $id): array {
        $s=Database::pdo()->prepare('SELECT permission FROM dbo.SendMail_RolePermissions WHERE role_id=?'); $s->execute([$id]); return array_values(array_intersect($s->fetchAll(PDO::FETCH_COLUMN),array_keys(self::catalog())));
    }
    public static function overrides(int $id): array {
        $s=Database::pdo()->prepare('SELECT permission,allowed FROM dbo.SendMail_UserPermissions WHERE user_id=?'); $s->execute([$id]);
        $r=[]; foreach($s->fetchAll() as $row) if(isset(self::catalog()[$row['permission']])) $r[$row['permission']]=(int)$row['allowed']; return $r;
    }
    public static function effective(array $user): array {
        $key=$user['id'].':'.$user['role'].':'.($user['role_id']??0);
        if(isset(self::$cache[$key])) return self::$cache[$key];
        $r=array_fill_keys(array_keys(self::catalog()),false);
        if ($user['role']==='Admin') return array_fill_keys(array_keys($r),true);
        foreach(self::grants((int)($user['role_id']??0)) as $code) if(array_key_exists($code,$r)) $r[$code]=true;
        foreach(self::overrides((int)$user['id']) as $code=>$allowed) if(array_key_exists($code,$r)) $r[$code]=(bool)$allowed;
        return self::$cache[$key]=$r;
    }
    public static function audit(string $event,int $id,$before,$after): void {
        $s=Database::pdo()->prepare('INSERT dbo.SendMail_AccessAudit(actor_id,event,target_id,before_json,after_json) VALUES (?,?,?,?,?)');
        $s->execute([(int)(Auth::currentUser()['id']??0)?:null,$event,$id,json_encode($before,JSON_THROW_ON_ERROR),json_encode($after,JSON_THROW_ON_ERROR)]);
    }
    public static function assertDelegable(array $codes): void {
        foreach($codes as $code) {
            if(!isset(self::catalog()[$code])) throw new InvalidArgumentException('Permiso inválido.');
            if(!Auth::can($code)) throw new RuntimeException('No puedes conceder ni modificar permisos que no posees: '.$code);
        }
    }
    public static function saveRole(int $id,string $name,array $codes,int $revision): int {
        Auth::requirePermission('admin.roles');
        $codes=array_values(array_unique($codes));
        $name=trim($name); if($name==='' || mb_strlen($name)>100 || strcasecmp($name,'Admin')===0) throw new InvalidArgumentException('Nombre de rol inválido o reservado.');
        $pdo=Database::pdo(); $pdo->beginTransaction();
        try {
            $old=$id?self::grants($id):[];
            $oldRole=$id?self::role($id):null;
            self::assertDelegable(array_unique(array_merge($old,$codes)));
            if($id) {
                $s=$pdo->prepare('UPDATE dbo.SendMail_Roles SET name=?,revision=revision+1 WHERE id=? AND revision=?'); $s->execute([$name,$id,$revision]);
                if(!$s->rowCount()) throw new RuntimeException('El rol cambió. Recargá la página.');
            } else { $s=$pdo->prepare('INSERT dbo.SendMail_Roles(name) OUTPUT INSERTED.id VALUES (?)'); $s->execute([$name]); $id=(int)$s->fetchColumn(); }
            $s=$pdo->prepare('DELETE dbo.SendMail_RolePermissions WHERE role_id=?'); $s->execute([$id]);
            foreach($codes as $code) { $s=$pdo->prepare('INSERT dbo.SendMail_RolePermissions(role_id,permission) VALUES (?,?)'); $s->execute([$id,$code]); }
            self::audit('role.save',$id,['role'=>$oldRole,'permissions'=>$old],['name'=>$name,'permissions'=>$codes]); $pdo->commit(); self::clear(); return $id;
        } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    public static function saveUser(int $id,int $roleId,array $overrides): void {
        $pdo=Database::pdo();
        $ownsTransaction=!$pdo->inTransaction();
        if($ownsTransaction) $pdo->beginTransaction();
        try {
            self::persistUser($id,$roleId,$overrides);
            if($ownsTransaction) $pdo->commit();
        } catch(Throwable $e) {
            if($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            self::clear();
            throw $e;
        }
    }
    private static function persistUser(int $id,int $roleId,array $overrides): void {
        Auth::requirePermission('admin.users');
        $user=UserRepository::find($id); if(!$user) throw new RuntimeException('Usuario inexistente.');
        if($user['role']==='Admin') { if($roleId || $overrides) throw new RuntimeException('El administrador protegido no admite excepciones.'); return; }
        if(!self::role($roleId)) throw new InvalidArgumentException('Seleccioná un rol.');
        foreach($overrides as $code=>$value) if(!isset(self::catalog()[$code]) || !in_array($value,[0,1],true)) throw new InvalidArgumentException('Excepción inválida.');
        $before=['role_id'=>$user['role_id'],'overrides'=>self::overrides($id)];
        self::assertDelegable(array_unique(array_merge(self::grants((int)$user['role_id']), self::grants($roleId),array_keys($before['overrides']),array_keys($overrides))));
        $s=Database::pdo()->prepare('UPDATE dbo.SendMail_Users SET role_id=? WHERE id=?'); $s->execute([$roleId,$id]);
        $s=Database::pdo()->prepare('DELETE dbo.SendMail_UserPermissions WHERE user_id=?'); $s->execute([$id]);
        foreach($overrides as $code=>$value) { $s=Database::pdo()->prepare('INSERT dbo.SendMail_UserPermissions(user_id,permission,allowed) VALUES (?,?,?)'); $s->execute([$id,$code,$value]); }
        self::audit('user.access',$id,$before,['role_id'=>$roleId,'overrides'=>$overrides]); self::clear();
    }
}
