<?php
declare(strict_types=1);

/** Persistent review requests. Editing and delivery share a SQL application lock per Meta ID. */
final class WhatsAppTemplateEdit
{
    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("IF OBJECT_ID('dbo.SendMail_WhatsAppTemplateEdits','U') IS NULL BEGIN
            CREATE TABLE dbo.SendMail_WhatsAppTemplateEdits (
                id varchar(64) NOT NULL PRIMARY KEY, branch_id int NOT NULL, template_id int NOT NULL,
                meta_template_id varchar(200) NOT NULL, waba_id varchar(100) NOT NULL,
                components_json nvarchar(max) NOT NULL, fingerprint char(64) NOT NULL,
                status varchar(30) NOT NULL, remote_status varchar(50) NULL, detail nvarchar(2000) NULL,
                seen bit NOT NULL DEFAULT 0, is_current bit NOT NULL DEFAULT 1, created_by int NOT NULL,
                created_at datetime2 NOT NULL DEFAULT SYSDATETIME(), checked_at datetime2 NULL);
            CREATE UNIQUE INDEX UX_WhatsAppTemplateEdits_Current ON dbo.SendMail_WhatsAppTemplateEdits(meta_template_id) WHERE is_current=1;
        END;
        IF COL_LENGTH('dbo.SendMail_WhatsAppTemplateEdits','notice_version') IS NULL BEGIN
            ALTER TABLE dbo.SendMail_WhatsAppTemplateEdits ADD notice_version int NOT NULL DEFAULT 0;
        END;
        IF OBJECT_ID('dbo.SendMail_WhatsAppTemplateNoticeReads','U') IS NULL
            CREATE TABLE dbo.SendMail_WhatsAppTemplateNoticeReads (
                edit_id varchar(64) NOT NULL, user_id int NOT NULL, notice_version int NOT NULL,
                PRIMARY KEY(edit_id,user_id));");
    }

    public static function withLock(string $metaId,callable $work)
    {
        if($metaId==='') return $work(); // Legacy snapshots have no remote ID.
        $pdo=Database::pdo(); $resource='SendMails:MetaTemplate:'.hash('sha256',$metaId);
        $s=$pdo->prepare("DECLARE @r int; EXEC @r=sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Session',@LockTimeout=0; SELECT @r");
        $s->execute([$resource]);
        if((int)$s->fetchColumn()<0) throw new RuntimeException('La plantilla está siendo utilizada. Intentá nuevamente en unos segundos.');
        try { return $work(); }
        finally { $s=$pdo->prepare("EXEC sp_releaseapplock @Resource=?,@LockOwner='Session'"); $s->execute([$resource]); }
    }

    public static function body(string $text): string
    {
        $text=trim(str_replace(["\r\n","\r"],"\n",$text));
        if($text==='' || mb_strlen($text)>1024 || preg_match('/[\x00-\x09\x0b-\x1f\x7f]| {5}|\n{3}/',$text))
            throw new InvalidArgumentException('El cuerpo debe tener de 1 a 1.024 caracteres, sin tabulaciones, más de cuatro espacios ni más de una línea vacía seguida.');
        if(str_contains($text,'{{') || str_contains($text,'}}')) throw new InvalidArgumentException('En texto completo escribí el mensaje final, sin variables {{...}}. Para variables usá el modo actual.');
        return $text;
    }

    public static function fingerprint(array $components): string
    {
        $clean=function($value) use (&$clean) {
            if(!is_array($value)) return $value;
            unset($value['example']);
            foreach($value as $key=>$item) $value[$key]=$clean($item);
            if(!array_is_list($value)) ksort($value);
            return $value;
        };
        return hash('sha256',json_encode($clean($components),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }

    private static function template(int $id): array
    {
        Auth::requirePermission('campaign.prepare');
        $t=WhatsAppRepository::findTemplate($id);
        if(!$t || empty($t['is_active']) || $t['category']!=='MARKETING') throw new RuntimeException('Seleccioná una plantilla de marketing activa de esta sucursal.');
        return $t;
    }

    private static function record(string $id): array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$id)) throw new RuntimeException('Solicitud de revisión inválida.');
        $s=Database::pdo()->prepare('SELECT * FROM dbo.SendMail_WhatsAppTemplateEdits WHERE id=? AND branch_id=?');
        $s->execute([$id,(int)BranchRepository::currentId()]);
        return $s->fetch()?:throw new RuntimeException('Solicitud no encontrada en esta sucursal.');
    }

    private static function current(string $metaId): ?array
    {
        $s=Database::pdo()->prepare('SELECT * FROM dbo.SendMail_WhatsAppTemplateEdits WHERE meta_template_id=? AND is_current=1');
        $s->execute([$metaId]); return $s->fetch()?:null;
    }

    private static function noPendingBatches(string $metaId): void
    {
        // Meta IDs are global: include every branch, including paused and scheduled batches.
        $s=Database::pdo()->prepare("SELECT COUNT(*) FROM dbo.SendMail_WhatsAppBatches b
            JOIN dbo.SendMail_WhatsAppTemplates t ON t.id=b.template_id
            WHERE t.meta_template_id=? AND b.status IN ('queued','processing','paused')");
        $s->execute([$metaId]);
        if($s->fetchColumn()) throw new RuntimeException('Esta plantilla tiene campañas pendientes o pausadas. Finalizalas o detenelas antes de modificarla en Meta.');
    }

    public static function submit(int $templateId,string $text,string $mediaId=''): array
    {
        Auth::requirePermission('templates.whatsapp.publish');
        $text=self::body($text); $t=self::template($templateId);
        return self::withLock($t['meta_template_id'],function() use($t,$text,$mediaId): array {
            self::noPendingBatches($t['meta_template_id']);
            $config=Settings::whatsapp();
            $remote=WhatsAppBusinessService::fetchTemplate($config,$t['meta_template_id']);
            if(($remote['name']??'')!==$t['name'] || ($remote['language']??'')!==$t['language'] || ($remote['category']??'')!=='MARKETING') throw new RuntimeException('La identidad o categoría de Meta cambió. Sincronizá las plantillas.');
            $old=self::current($t['meta_template_id']);
            if($old && in_array($old['status'],['submitting','pending','unknown'],true)) {
                foreach(json_decode($old['components_json'],true) as $component) if(($component['type']??'')==='BODY' && ($component['text']??'')===$text && (int)$old['branch_id']===(int)$t['branch_id'] && (int)$old['template_id']===(int)$t['id']) return self::publicRecord($old);
                throw new RuntimeException('Ya existe una modificación en revisión. Consultá su estado antes de solicitar otra.');
            }
            if(!in_array(strtoupper($remote['status']??''),['APPROVED','REJECTED','PAUSED'],true)) throw new RuntimeException('Meta no permite editar la plantilla en su estado actual: '.($remote['status']??'desconocido'));
            $components=$remote['components']??[]; $bodies=0;
            foreach($components as &$c) {
                $type=strtoupper($c['type']??'');
                if(!in_array($type,['HEADER','BODY','FOOTER','BUTTONS'],true)) throw new RuntimeException('Este formato especial de plantilla debe editarse desde Meta.');
                if($type==='BODY') { $c=['type'=>'BODY','text'=>$text]; $bodies++; }
                if($type==='HEADER' && ($c['format']??'')==='IMAGE') {
                    if($mediaId==='') throw new RuntimeException('Subí una imagen local para usarla como muestra en la revisión de Meta.');
                    $file=CampaignMedia::content($mediaId,'campaign');
                    $c['example']=['header_handle'=>[WhatsAppBusinessService::uploadTemplateSample($config,$file)]];
                } elseif($type==='HEADER' && !in_array($c['format']??'',['TEXT'],true)) throw new RuntimeException('La edición admite encabezado de texto o imagen.');
            }
            unset($c);
            if($bodies!==1) throw new RuntimeException('La plantilla no tiene un cuerpo compatible.');
            $id=bin2hex(random_bytes(32)); $pdo=Database::pdo();
            $pdo->beginTransaction();
            try {
                $s=$pdo->prepare('UPDATE dbo.SendMail_WhatsAppTemplateEdits SET is_current=0 WHERE meta_template_id=? AND is_current=1'); $s->execute([$t['meta_template_id']]);
                $s=$pdo->prepare("INSERT dbo.SendMail_WhatsAppTemplateEdits(id,branch_id,template_id,meta_template_id,waba_id,components_json,fingerprint,status,created_by) VALUES(?,?,?,?,?,?,?,'submitting',?)");
                $s->execute([$id,$t['branch_id'],$t['id'],$t['meta_template_id'],$config['waba_id'],json_encode($components,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),self::fingerprint($components),(int)Auth::currentUser()['id']]);
                $pdo->commit();
            } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            try {
                WhatsAppBusinessService::editTemplate($config,$t['meta_template_id'],$components);
                self::update($id,'pending','PENDING','Solicitud enviada. Consultá el estado de aprobación.');
            } catch(Throwable $e) {
                // A timeout can happen after Meta applied the edit. Never automatically POST again.
                $definitive=$e instanceof WhatsAppApiException && !$e->isRetryable() && $e->httpStatus()>=400;
                self::update($id,$definitive?'error':'unknown',null,'No se confirmó la solicitud: '.$e->getMessage());
            }
            return self::publicRecord(self::record($id));
        });
    }

    private static function update(string $id,string $status,?string $remote,string $detail,bool $seen=false): void
    {
        $s=Database::pdo()->prepare("UPDATE dbo.SendMail_WhatsAppTemplateEdits SET notice_version=notice_version+CASE WHEN status<>? AND ? IN ('approved','rejected') THEN 1 ELSE 0 END,status=?,remote_status=?,detail=?,checked_at=SYSDATETIME(),seen=CASE WHEN ?=1 THEN 1 ELSE seen END WHERE id=?");
        $s->execute([$status,$status,$status,$remote,mb_substr($detail,0,2000),(int)$seen,$id]);
    }

    private static function publicRecord(array $row): array
    {
        $result=array_intersect_key($row,array_flip(['id','template_id','status','remote_status','detail','checked_at','notice_version']));
        if(isset($result['notice_version'])) $result['notice_version']=(int)$result['notice_version'];
        foreach(json_decode($row['components_json']??'[]',true)??[] as $c) if(($c['type']??'')==='BODY') $result['body_text']=$c['text']??'';
        return $result;
    }

    public static function discard(string $id): array
    {
        Auth::requirePermission('templates.whatsapp.publish');
        $row=self::record($id); self::template((int)$row['template_id']);
        return self::withLock($row['meta_template_id'],function() use($row): array {
            $row=self::record($row['id']);
            if(!$row['is_current']) throw new RuntimeException('La solicitud fue reemplazada.');
            self::noPendingBatches($row['meta_template_id']);
            self::update($row['id'],'cancelled',null,'Solicitud descartada en SendMails. Esto no revierte cambios ni detiene la revisión en Meta.');
            return self::publicRecord(self::record($row['id']));
        });
    }

    public static function latest(int $templateId): string
    {
        $t=self::template($templateId); $row=self::current($t['meta_template_id']);
        if(!$row || (int)$row['branch_id']!==(int)$t['branch_id'] || (int)$row['template_id']!==$templateId) throw new RuntimeException('No hay una solicitud de esta plantilla en la sucursal.');
        return $row['id'];
    }

    public static function check(string $id): array
    {
        Auth::requirePermission('campaign.prepare'); $row=self::record($id); self::template((int)$row['template_id']);
        return self::withLock($row['meta_template_id'],function() use($row): array {
            $row=self::record($row['id']);
            if(!$row['is_current']) throw new RuntimeException('La solicitud fue reemplazada por otra modificación.');
            $config=Settings::whatsapp();
            if($row['waba_id']!==$config['waba_id']) throw new RuntimeException('La cuenta Meta cambió desde la solicitud.');
            return self::refresh($row,$config);
        });
    }

    private static function refresh(array $row,array $config): array
    {
        if($row['waba_id']!==$config['waba_id']) throw new RuntimeException('La cuenta Meta cambió desde la solicitud.');
        $remote=WhatsAppBusinessService::fetchTemplate($config,$row['meta_template_id']);
        $pdo=Database::pdo(); $ownsTransaction=!$pdo->inTransaction();
        if($ownsTransaction) $pdo->beginTransaction();
        try {
            $matches=hash_equals($row['fingerprint'],self::fingerprint($remote['components']??[]));
            $status=strtoupper($remote['status']??'UNKNOWN');
            if($matches) {
                $state=$status==='APPROVED'?'approved':($status==='REJECTED'?'rejected':(in_array($status,['PAUSED','DISABLED','ARCHIVED','DELETED'],true)?'blocked':'pending'));
                self::update($row['id'],$state,$status,$state==='approved'?'Texto aprobado. Revisá y confirmá la campaña.':($state==='rejected'?'Meta rechazó el texto. Corregilo y solicitá una nueva revisión.':($state==='blocked'?'Meta bloqueó la plantilla: '.$status.'. Revisá su estado en Meta.':'Esperando aprobación de Meta.')),true);
                if($state==='approved') {
                    $s=Database::pdo()->prepare("UPDATE dbo.SendMail_WhatsAppTemplates SET components_json=?,body_variables_json='[]',status='APPROVED',synced_at=SYSDATETIME(),updated_at=SYSDATETIME() WHERE id=? AND branch_id=? AND meta_template_id=?");
                    $s->execute([json_encode($remote['components'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$row['template_id'],$row['branch_id'],$row['meta_template_id']]);
                }
            } elseif(!in_array($row['status'],['error','cancelled'],true)) self::update($row['id'],$row['seen']?'conflict':'pending',$status,$row['seen']?'El contenido de Meta cambió. No se puede enviar esta versión.':'Meta todavía no muestra el texto solicitado. Esperá y consultá nuevamente.');
            $s=$pdo->prepare('SELECT * FROM dbo.SendMail_WhatsAppTemplateEdits WHERE id=?');
            $s->execute([$row['id']]); $result=self::publicRecord($s->fetch());
            if($ownsTransaction) $pdo->commit();
            return $result;
        } catch(Throwable $e) { if($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }

    public static function pollWorker(int $branch): void
    {
        if(PHP_SAPI!=='cli') throw new RuntimeException('Consulta del worker solo por consola.');
        self::pollBranch($branch);
    }

    public static function pollCurrent(): void
    {
        Auth::requirePermission('campaign.prepare');
        self::pollBranch((int)BranchRepository::currentId());
    }

    private static function pollBranch(int $branch): void
    {
        $pdo=Database::pdo();
        $s=$pdo->prepare("SELECT TOP 1 e.* FROM dbo.SendMail_WhatsAppTemplateEdits e
            JOIN dbo.SendMail_Branches b ON b.id=e.branch_id AND b.is_active=1
            JOIN dbo.SendMail_WhatsAppTemplates t ON t.id=e.template_id AND t.branch_id=e.branch_id AND t.is_active=1
            WHERE e.branch_id=? AND e.is_current=1 AND e.status IN ('submitting','pending','unknown')
            AND (e.checked_at IS NULL OR e.checked_at<=DATEADD(second,-60,SYSDATETIME()))
            ORDER BY e.checked_at,e.created_at,e.id");
        $s->execute([$branch]); $candidate=$s->fetch(); if(!$candidate) return;
        try {
            self::withLock($candidate['meta_template_id'],function() use($candidate,$pdo,$branch): void {
                // Recheck after acquiring the common lock; several tabs/workers may poll together.
                $s=$pdo->prepare("SELECT * FROM dbo.SendMail_WhatsAppTemplateEdits WHERE id=? AND is_current=1
                    AND status IN ('submitting','pending','unknown') AND (checked_at IS NULL OR checked_at<=DATEADD(second,-60,SYSDATETIME()))");
                $s->execute([$candidate['id']]); $row=$s->fetch(); if(!$row) return;
                try { self::refresh($row,Settings::whatsapp($branch)); }
                catch(Throwable $e) {
                    // Connectivity/configuration errors are never treated as a Meta rejection.
                    $s=$pdo->prepare('UPDATE dbo.SendMail_WhatsAppTemplateEdits SET checked_at=SYSDATETIME(),detail=? WHERE id=?');
                    $s->execute([mb_substr('No se pudo consultar Meta. Se reintentará automáticamente. '.$e->getMessage(),0,2000),$row['id']]);
                }
            });
        } catch(RuntimeException $e) {
            // A busy template is retried on the next cycle without competing with a submission/send.
            if($e instanceof PDOException) throw $e;
        }
    }

    public static function notifications(string $editId=''): array
    {
        Auth::requirePermission('campaign.prepare');
        $branch=(int)BranchRepository::currentId(); $user=(int)Auth::currentUser()['id'];
        $s=Database::pdo()->prepare("SELECT TOP 20 e.id,e.template_id,e.status,e.detail,e.notice_version,t.name
            FROM dbo.SendMail_WhatsAppTemplateEdits e JOIN dbo.SendMail_WhatsAppTemplates t ON t.id=e.template_id AND t.branch_id=e.branch_id
            LEFT JOIN dbo.SendMail_WhatsAppTemplateNoticeReads r ON r.edit_id=e.id AND r.user_id=?
            WHERE e.branch_id=? AND e.is_current=1 AND e.status IN ('approved','rejected')
                AND e.notice_version>COALESCE(r.notice_version,0) ORDER BY e.checked_at DESC,e.id");
        $s->execute([$user,$branch]); $notices=$s->fetchAll();
        $state=null;
        if($editId!=='') {
            $row=self::record($editId); $state=self::publicRecord($row);
            if(!$row['is_current']) { $state['status']='conflict'; $state['detail']='La solicitud fue reemplazada por otra modificación.'; }
        }
        return ['notices'=>$notices,'meta_edit'=>$state];
    }

    public static function dismissNotice(string $id,int $version): void
    {
        Auth::requirePermission('campaign.prepare'); $row=self::record($id);
        if($version<1 || $version>(int)$row['notice_version']) throw new InvalidArgumentException('Versión de aviso inválida.');
        $s=Database::pdo()->prepare("MERGE dbo.SendMail_WhatsAppTemplateNoticeReads WITH (HOLDLOCK) AS target
            USING (SELECT ? AS edit_id,? AS user_id,? AS notice_version) AS source
            ON target.edit_id=source.edit_id AND target.user_id=source.user_id
            WHEN MATCHED THEN UPDATE SET notice_version=CASE WHEN target.notice_version>source.notice_version THEN target.notice_version ELSE source.notice_version END
            WHEN NOT MATCHED THEN INSERT(edit_id,user_id,notice_version) VALUES(source.edit_id,source.user_id,source.notice_version);");
        $s->execute([$id,(int)Auth::currentUser()['id'],$version]);
    }

    public static function approved(int $templateId,string $id,string $text): array
    {
        $row=self::record($id);
        if((int)$row['template_id']!==$templateId) throw new RuntimeException('La revisión corresponde a otra plantilla.');
        $state=self::check($id);
        if($state['status']!=='approved') throw new RuntimeException($state['detail']);
        $t=self::template($templateId); $components=json_decode($t['components_json'],true);
        foreach($components as $c) if(($c['type']??'')==='BODY' && ($c['text']??'')!==self::body($text)) throw new RuntimeException('El texto cambió después de solicitar aprobación. Solicitá otra revisión.');
        $t['template_edit_id']=$id; $t['template_edit_waba']=$row['waba_id']; return $t;
    }

    public static function assertSendable(array $config,array $template): void
    {
        $id=(string)($template['meta_template_id']??'');
        if($id==='' && !empty($template['template_id'])) {
            $s=Database::pdo()->prepare('SELECT meta_template_id FROM dbo.SendMail_WhatsAppTemplates WHERE id=?'); $s->execute([$template['template_id']]); $id=(string)$s->fetchColumn();
        }
        if($id==='') return;
        $current=self::current($id);
        if(!$current) return;
        if($current['status']!=='approved') throw new RuntimeException('La plantilla tiene una modificación sin aprobación confirmada. Consultá su estado antes de enviar.');
        if(isset($template['template_edit_waba']) && $template['template_edit_waba']!==$config['waba_id']) throw new RuntimeException('La cuenta Meta cambió desde la aprobación.');
        $remote=WhatsAppBusinessService::fetchTemplate($config,$id);
        if(($remote['status']??'')!=='APPROVED' || ($remote['category']??'')!==($template['category']??'') || !hash_equals($current['fingerprint'],self::fingerprint($remote['components']??[])) || !hash_equals(self::fingerprint(json_decode($template['components_json']??'[]',true)),self::fingerprint($remote['components']??[])))
            throw new RuntimeException('La plantilla de Meta no está aprobada con el contenido confirmado. No se envió el mensaje.');
    }
}
