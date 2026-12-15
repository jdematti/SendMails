<?php
declare(strict_types=1);

final class CampaignMedia
{
    public const MAX_BYTES=5*1024*1024;

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("IF OBJECT_ID('dbo.SendMail_CampaignMedia','U') IS NULL
            CREATE TABLE dbo.SendMail_CampaignMedia (
                id varchar(64) NOT NULL PRIMARY KEY, branch_id int NOT NULL, kind varchar(20) NOT NULL,
                name nvarchar(255) NOT NULL, mime varchar(30) NOT NULL, size int NOT NULL,
                sha256 char(64) NOT NULL, content_base64 varchar(max) NOT NULL, created_by int NULL,
                created_at datetime2 NOT NULL DEFAULT SYSDATETIME(),
                meta_id varchar(200) NULL, meta_phone_id varchar(100) NULL, meta_uploaded_at datetime2 NULL,
                CONSTRAINT UX_CampaignMedia_Content UNIQUE(branch_id,kind,sha256));");
    }

    private static function branch(string $kind): int
    {
        if(!in_array($kind,['campaign','invoice','template'],true)) throw new InvalidArgumentException('Tipo de envío inválido.');
        Auth::requirePermission($kind==='template'?'templates.whatsapp.view':$kind.'.prepare');
        $user=Auth::currentUser(); $branch=(int)BranchRepository::currentId();
        if(!$user || !$branch || !BranchRepository::userCanAccess((int)$user['id'],$branch)) throw new DomainException('No tienes acceso a esta sucursal.');
        return $branch;
    }

    public static function store(string $path,string $name,string $kind): array
    {
        if($kind==='template') Auth::requirePermission('templates.whatsapp.create');
        $branch=self::branch($kind); $size=is_file($path)?filesize($path):0;
        if(!$size || $size>self::MAX_BYTES) throw new InvalidArgumentException('Elegí una imagen JPG o PNG de hasta 5 MB.');
        $bytes=file_get_contents($path); $info=@getimagesizefromstring($bytes);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if(!$info || !in_array($mime,['image/jpeg','image/png'],true) || ($info['mime']??'')!==$mime
            || $info[0]*$info[1]>40000000) throw new InvalidArgumentException('La imagen debe ser JPG o PNG válida, de hasta 40 megapíxeles.');
        $hash=hash('sha256',$bytes); $pdo=Database::pdo();
        $lookup=$pdo->prepare('SELECT id FROM dbo.SendMail_CampaignMedia WHERE branch_id=? AND kind=? AND sha256=?');
        $lookup->execute([$branch,$kind,$hash]); $existing=$lookup->fetchColumn();
        if($existing) return self::metadata((string)$existing,$kind);
        $id=bin2hex(random_bytes(32));
        $name=mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/','',basename(str_replace('\\','/',$name)))),0,255)?:'imagen';
        $s=$pdo->prepare('INSERT dbo.SendMail_CampaignMedia(id,branch_id,kind,name,mime,size,sha256,content_base64,created_by) VALUES(?,?,?,?,?,?,?,?,?)');
        try { $s->execute([$id,$branch,$kind,$name,$mime,$size,$hash,base64_encode($bytes),(int)Auth::currentUser()['id']]); }
        catch(PDOException $e) {
            if((string)$e->getCode()!=='23000') throw $e;
            $lookup->execute([$branch,$kind,$hash]); $id=(string)$lookup->fetchColumn();
            if($id==='') throw $e;
        }
        return self::metadata($id,$kind);
    }

    public static function metadata(string $id,string $kind): array
    {
        $row=self::row($id,$kind,self::branch($kind));
        return array_intersect_key($row,array_flip(['id','branch_id','kind','name','mime','size','sha256']))
            + ['preview_url'=>'campaign_media.php?'.http_build_query(['kind'=>$kind,'id'=>$id,'branch_id'=>(int)$row['branch_id']])];
    }

    public static function content(string $id,string $kind): array
    {
        $row=self::row($id,$kind,self::branch($kind),true);
        return ['bytes'=>self::decode($row),'mime'=>$row['mime'],'size'=>$row['size']];
    }

    private static function row(string $id,string $kind,int $branch,bool $content=false): array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$id)) throw new RuntimeException('Imagen no encontrada en esta sucursal.');
        $s=Database::pdo()->prepare('SELECT id,branch_id,kind,name,mime,size,sha256,meta_id,meta_phone_id,
            CASE WHEN meta_uploaded_at>DATEADD(hour,-24,SYSDATETIME()) THEN 1 ELSE 0 END AS fresh'
            .($content?',content_base64':'').' FROM dbo.SendMail_CampaignMedia WHERE id=? AND kind=? AND branch_id=?');
        $s->execute([$id,$kind,$branch]); return $s->fetch()?:throw new RuntimeException('Imagen no encontrada en esta sucursal.');
    }

    private static function decode(array $row): string
    {
        $bytes=base64_decode($row['content_base64'],true);
        if($bytes===false || strlen($bytes)!==(int)$row['size'] || !hash_equals($row['sha256'],hash('sha256',$bytes))) throw new RuntimeException('La imagen guardada no coincide con el archivo original.');
        return $bytes;
    }

    /** Worker-only resolution uses the batch scope, independently of the web session. */
    public static function metaId(array $config,array $template): string
    {
        $ref=$template['header_media']??[];
        $branch=(int)($template['branch_id']??0); $kind=(string)($template['source_type']??'');
        if(!$branch || $branch!==(int)($ref['branch_id']??0) || $kind!==($ref['kind']??'')
            || !in_array($kind,['campaign','invoice'],true)) throw new RuntimeException('La imagen no pertenece a la sucursal o tipo de este envío.');
        $row=self::row((string)($ref['id']??''),$kind,$branch);
        if(!hash_equals($row['sha256'],(string)($ref['sha256']??''))) throw new RuntimeException('La imagen no coincide con la revisión confirmada.');
        if($row['fresh'] && $row['meta_phone_id']===(string)$config['phone_number_id'] && $row['meta_id']) return $row['meta_id'];
        $full=self::row($row['id'],$kind,$branch,true); $bytes=self::decode($full);
        $path=tempnam(sys_get_temp_dir(),'sendmails-media-');
        if($path===false) throw new RuntimeException('No se pudo preparar la imagen para Meta.');
        try {
            if(file_put_contents($path,$bytes)!==strlen($bytes)) throw new RuntimeException('No se pudo preparar la imagen completa.');
            $id=WhatsAppBusinessService::uploadCampaignImage($config,$path,$row['mime'],$row['name']);
        } finally { if(is_file($path)) unlink($path); }
        $s=Database::pdo()->prepare('UPDATE dbo.SendMail_CampaignMedia SET meta_id=?,meta_phone_id=?,meta_uploaded_at=SYSDATETIME() WHERE id=? AND sha256=?');
        $s->execute([$id,(string)$config['phone_number_id'],$row['id'],$row['sha256']]);
        return $id;
    }
}
