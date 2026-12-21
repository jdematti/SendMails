<?php
declare(strict_types=1);

final class ProspectRepository
{
    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("IF OBJECT_ID('dbo.SendMail_Prospects','U') IS NULL
            CREATE TABLE dbo.SendMail_Prospects (
                id int IDENTITY PRIMARY KEY, branch_id int NOT NULL,
                name nvarchar(150) NOT NULL, email nvarchar(320) NULL, phone varchar(32) NULL,
                tags nvarchar(150) NOT NULL DEFAULT '', origin nvarchar(100) NOT NULL DEFAULT '',
                notes nvarchar(1000) NOT NULL DEFAULT '', allow_email bit NOT NULL DEFAULT 0,
                allow_whatsapp bit NOT NULL DEFAULT 0, is_active bit NOT NULL DEFAULT 1,
                revision int NOT NULL DEFAULT 1, created_by int NULL, updated_by int NULL,
                created_at datetime2 NOT NULL DEFAULT SYSDATETIME(), updated_at datetime2 NOT NULL DEFAULT SYSDATETIME());
            IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id=OBJECT_ID('dbo.SendMail_Prospects') AND name='UX_Prospects_Email')
                CREATE UNIQUE INDEX UX_Prospects_Email ON dbo.SendMail_Prospects(branch_id,email) WHERE email IS NOT NULL;
            IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id=OBJECT_ID('dbo.SendMail_Prospects') AND name='UX_Prospects_Phone')
                CREATE UNIQUE INDEX UX_Prospects_Phone ON dbo.SendMail_Prospects(branch_id,phone) WHERE phone IS NOT NULL;");
    }
    public static function branch(): int
    {
        Schema::ensure(); $id=(int)BranchRepository::currentId(); $user=Auth::currentUser();
        if(!$user || !$id || !BranchRepository::userCanAccess((int)$user['id'],$id)) throw new DomainException('No tienes acceso a esta sucursal.');
        return $id;
    }
    public static function normalize(array $data): array
    {
        $r=[];
        foreach(['name'=>150,'email'=>320,'phone'=>60,'tags'=>150,'origin'=>100,'notes'=>1000] as $key=>$max) {
            $value=$data[$key]??''; if(!is_scalar($value) && $value!==null) throw new InvalidArgumentException('Dato inválido: '.$key);
            $r[$key]=trim((string)$value); if(mb_strlen($r[$key])>$max) throw new InvalidArgumentException('El campo '.$key.' supera '.$max.' caracteres.');
        }
        $r['email']=strtolower($r['email']);
        if($r['email']!=='' && !filter_var($r['email'],FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Email inválido.');
        if($r['phone']!=='') $r['phone']='+' . WhatsAppPhone::normalizeRequired($r['phone'],(string)Settings::whatsapp(self::branch())['country_code']);
        if($r['email']==='' && $r['phone']==='') throw new InvalidArgumentException('Ingresá un teléfono o email.');
        $r['name']=$r['name']?:mb_substr($r['email']?:$r['phone'],0,150);
        foreach(['allow_email','allow_whatsapp','is_active'] as $key) $r[$key]=!empty($data[$key])?1:0;
        if($r['allow_email'] && $r['email']==='') throw new InvalidArgumentException('La autorización de email requiere una dirección.');
        if($r['allow_whatsapp'] && $r['phone']==='') throw new InvalidArgumentException('La autorización WhatsApp requiere un teléfono.');
        return $r;
    }
    public static function find(int $id,bool $lock=false): array
    {
        Auth::requirePermission('prospects.view');
        $s=Database::pdo()->prepare('SELECT * FROM dbo.SendMail_Prospects'.($lock?' WITH (UPDLOCK,HOLDLOCK)':'').' WHERE id=? AND branch_id=?'); $s->execute([$id,self::branch()]);
        return $s->fetch() ?: throw new RuntimeException('Contacto no encontrado en esta sucursal.');
    }
    public static function duplicate(array $r,int $except=0): bool
    {
        $s=Database::pdo()->prepare('SELECT COUNT(*) FROM dbo.SendMail_Prospects WHERE branch_id=? AND id<>? AND (email=? OR phone=?)');
        $s->execute([self::branch(),$except,$r['email']?:null,$r['phone']?:null]); return (int)$s->fetchColumn()>0;
    }
    public static function save(int $id,array $data,int $revision=0,bool $import=false): int
    {
        Auth::requirePermission($import?'prospects.import':($id?'prospects.edit':'prospects.create'));
        if($import && $id) throw new InvalidArgumentException('La importación solo agrega contactos.');
        $r=self::normalize($data); $branch=self::branch();
        if(self::duplicate($r,$id)) throw new RuntimeException('Ya existe un contacto con ese email o teléfono en esta sucursal.',409);
        $actor=(int)Auth::currentUser()['id']; $args=[$r['name'],$r['email']?:null,$r['phone']?:null,$r['tags'],$r['origin'],$r['notes'],$r['allow_email'],$r['allow_whatsapp'],$r['is_active'],$actor];
        if($id) {
            $s=Database::pdo()->prepare('UPDATE dbo.SendMail_Prospects SET name=?,email=?,phone=?,tags=?,origin=?,notes=?,allow_email=?,allow_whatsapp=?,is_active=?,updated_by=?,revision=revision+1,updated_at=SYSDATETIME() WHERE id=? AND branch_id=? AND revision=?');
            $s->execute(array_merge($args,[$id,$branch,$revision])); if(!$s->rowCount()) throw new RuntimeException('El contacto cambió o no pertenece a esta sucursal. Recargá la página.'); return $id;
        }
        $s=Database::pdo()->prepare('INSERT dbo.SendMail_Prospects(name,email,phone,tags,origin,notes,allow_email,allow_whatsapp,is_active,updated_by,created_by,branch_id) OUTPUT INSERTED.id VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $s->execute(array_merge($args,[$actor,$branch])); return (int)$s->fetchColumn();
    }
    public static function page(string $term='',string $tag='',int $page=1,bool $idsOnly=false,bool $activeOnly=false,string $channel='',bool $export=false): array|PDOStatement
    {
        Auth::requirePermission('prospects.view'); $args=[self::branch()]; $where=['branch_id=?'];
        if($activeOnly) $where[]='is_active=1';
        if($channel==='email') $where[]='allow_email=1 AND email IS NOT NULL';
        if($channel==='whatsapp') $where[]='allow_whatsapp=1 AND phone IS NOT NULL';
        if($channel==='both') $where[]='((allow_email=1 AND email IS NOT NULL) OR (allow_whatsapp=1 AND phone IS NOT NULL))';
        if($term!=='') { $where[]='(name LIKE ? OR email LIKE ? OR phone LIKE ? OR origin LIKE ?)'; for($i=0;$i<4;$i++) $args[]='%'.mb_substr($term,0,150).'%'; }
        if($tag!=='') { $where[]='tags LIKE ?'; $args[]='%'.mb_substr($tag,0,150).'%'; }
        $criteria=' FROM dbo.SendMail_Prospects WHERE '.implode(' AND ',$where); $pdo=Database::pdo();
        if ($export) {
            $s=$pdo->prepare('SELECT id,name,email,phone,tags,origin,is_active,allow_email,allow_whatsapp'.$criteria.' ORDER BY name,id');
            $s->execute($args);
            return $s;
        }
        if($idsOnly) { $s=$pdo->prepare('SELECT TOP (20001) id'.$criteria.' ORDER BY id'); $s->execute($args); $ids=$s->fetchAll(PDO::FETCH_COLUMN); if(count($ids)>20000) throw new RuntimeException('La selección supera 20.000 contactos. Usá filtros.'); return array_map(static fn($id)=>'prospect:'.$id,$ids); }
        $s=$pdo->prepare('SELECT COUNT(*)'.$criteria); $s->execute($args); $total=(int)$s->fetchColumn(); $page=max(1,$page);
        $start=($page-1)*50;
        $s=$pdo->prepare('WITH numbered AS (SELECT *,ROW_NUMBER() OVER(ORDER BY name,id) AS page_row_number'.$criteria.') SELECT * FROM numbered WHERE page_row_number>'.(int)$start.' AND page_row_number<='.(int)($start+50).' ORDER BY page_row_number'); $s->execute($args);
        return ['rows'=>array_map([self::class,'recipient'],$s->fetchAll()),'total'=>$total,'page'=>$page,'size'=>50];
    }
    public static function recipient(array $r): array
    {
        return $r+['oid'=>'prospect:'.$r['id'],'codigo_cliente'=>'Potencial #'.$r['id'],'razon_social'=>$r['name'],
            'telefono_movil'=>$r['phone']?:'','plan_contratado'=>$r['tags'], 'is_prospect'=>true,'prospect_revision'=>(int)$r['revision']];
    }
    public static function selected(array $ids,bool $lock=false): array
    {
        Auth::requirePermission('prospects.view'); $branch=self::branch(); $result=[];
        foreach(array_chunk(array_values(array_unique($ids)),500) as $chunk) {
            $numeric=[]; foreach($chunk as $id) { if(!preg_match('/^prospect:([1-9][0-9]*)$/D',(string)$id,$m)) throw new InvalidArgumentException('Selección de potenciales inválida.'); $numeric[]=(int)$m[1]; }
            $s=Database::pdo()->prepare('SELECT * FROM dbo.SendMail_Prospects'.($lock?' WITH (UPDLOCK,HOLDLOCK)':'').' WHERE branch_id=? AND id IN ('.implode(',',array_fill(0,count($numeric),'?')).')'); $s->execute(array_merge([$branch],$numeric));
            $rows=$s->fetchAll(); if(count($rows)!==count($numeric)) throw new RuntimeException('Un contacto no pertenece a esta sucursal o ya no está disponible.');
            foreach($rows as $r) { if(!$r['is_active']) throw new RuntimeException('Un contacto seleccionado está inactivo. Revisá la selección.'); $result[]=self::recipient($r); }
        }
        return $result;
    }
    /** Worker check: use the item's branch, not the web session's selected branch. */
    public static function deliveryAllowed(array $context,int $branch,string $channel,string $address): bool
    {
        $oid=(string)($context['oid']??'');
        if(!preg_match('/^prospect:([1-9][0-9]*)$/D',$oid,$m)) return empty($context['is_prospect']);
        $s=Database::pdo()->prepare('SELECT email,phone,allow_email,allow_whatsapp,is_active FROM dbo.SendMail_Prospects WHERE id=? AND branch_id=?');
        $s->execute([(int)$m[1],$branch]); $row=$s->fetch();
        if(!$row || !$row['is_active']) return false;
        if($channel==='email') return (bool)$row['allow_email'] && strtolower(trim($address))===$row['email'];
        if($channel==='whatsapp') return (bool)$row['allow_whatsapp'] && WhatsAppPhone::normalize('+' . ltrim($address,'+'))===WhatsAppPhone::normalize((string)$row['phone']);
        return false;
    }
    public static function assertReviewed(array $input,array $review): void
    {
        $current=[]; foreach(self::selected($input['ids'],true) as $row) $current[$row['oid']]=$row;
        $emailRows=$review['email_rows']; $phoneRows=$review['phone_rows'];
        $blockedEmails=EmailExclusionRepository::campaignBlockedEmails(array_column($emailRows,'email'),self::branch());
        $blockedPhones=WhatsAppRepository::optedOutPhones(self::branch());
        foreach(['email'=>$emailRows,'whatsapp'=>$phoneRows] as $channel=>$rows) foreach($rows as $row) {
            $new=$current[$row['oid']]??null;
            if(!$new || (int)$new['prospect_revision']!==(int)$row['prospect_revision'] || !$new[$channel==='email'?'allow_email':'allow_whatsapp']) throw new RuntimeException('Un contacto o su autorización cambió. Volvé a revisar el envío.');
            if($channel==='email' ? !empty($blockedEmails[$new['email']]) : isset($blockedPhones[WhatsAppPhone::normalizeRequired($new['phone'])])) throw new RuntimeException('Un contacto se dio de baja después de la revisión. Volvé a revisar el envío.');
        }
    }
}
