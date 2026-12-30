<?php
declare(strict_types=1);
require_once __DIR__.'/WhatsAppBot.php';

require_once __DIR__.'/BotFlowStore.php';
final class BotRuntime
{
    public static function migrate(PDO $db): void
    {
        $db->exec("IF OBJECT_ID('dbo.SendMail_BotFlows','U') IS NULL BEGIN
            CREATE TABLE dbo.SendMail_BotFlows(id int IDENTITY PRIMARY KEY,branch_id int NOT NULL,actor int NOT NULL,
                event varchar(16) NOT NULL, origin int NULL, created datetime2 NOT NULL DEFAULT SYSDATETIME(),payload nvarchar(max) NOT NULL);
            CREATE INDEX IX_BotFlows ON dbo.SendMail_BotFlows(branch_id,id DESC);
            END
            IF OBJECT_ID('dbo.SendMail_BotSettings','U') IS NULL
            CREATE TABLE dbo.SendMail_BotSettings(branch_id int PRIMARY KEY, config nvarchar(max) NOT NULL);
            IF OBJECT_ID('dbo.SendMail_BotSessions','U') IS NULL
            CREATE TABLE dbo.SendMail_BotSessions(branch_id int,phone varchar(32), data nvarchar(max), human bit NOT NULL,
                updated datetime2 NOT NULL, PRIMARY KEY(branch_id,phone));
            IF OBJECT_ID('dbo.SendMail_BotQueue','U') IS NULL BEGIN
            CREATE TABLE dbo.SendMail_BotQueue(id bigint IDENTITY PRIMARY KEY,branch_id int NOT NULL,
                phone varchar(32) NOT NULL,provider nvarchar(300) COLLATE Latin1_General_100_BIN2 NOT NULL,
                payload nvarchar(max),status varchar(20) NOT NULL DEFAULT 'pending',created datetime2 NOT NULL DEFAULT SYSDATETIME(),
                note nvarchar(500),line varchar(32),invoice varchar(40),UNIQUE(branch_id,provider));
            CREATE INDEX IX_BotPending ON dbo.SendMail_BotQueue(branch_id,status,id);
            CREATE INDEX IX_BotPhone ON dbo.SendMail_BotQueue(branch_id,phone,created);
            END");
    }

    public static function sql(string $sql,array $args=[]): PDOStatement
    {
        $stmt=Database::pdo()->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public static function config(int $branch): array
    {
        $data=self::sql('SELECT config FROM dbo.SendMail_BotSettings WHERE branch_id=?',[$branch])->fetchColumn();
        $cfg=(json_decode((string)$data,true)?:[])+WhatsAppBot::DEFAULTS;
        $published=BotFlowStore::latest($branch,true);
        if ($published) { $cfg['flow']=$published['flow']; $cfg['version']=$published['id']; }
        return $cfg;
    }

    public static function enabled(array $cfg,string $phone): bool
    {
        return $cfg['mode']==='live' || ($cfg['mode']==='pilot' && in_array($phone,explode(',',$cfg['pilot']),true));
    }

    public static function greeting(array $cfg): string
    {
        $lines=[];
        $hours=trim($cfg['hours']);
        foreach (preg_split('/\R/u',$cfg['greetingText']) as $line) {
            if ($hours==='' && str_contains($line,'{{horario}}')) continue;
            $lines[]=str_replace('{{horario}}',$hours,$line);
        }
        return trim(implode("\n",$lines));
    }

    private static function route(array $cfg,string $phone,string $type): ?string
    {
        if ($type==='audio') return $cfg['autoAudio'] ? 'audio' : null;
        if (self::enabled($cfg,$phone)) return 'bot';
        if (!$cfg['autoGreeting'] || !in_array($type,['text','image','document','video','location','contacts','sticker','button','interactive'],true)) return null;
        return 'greeting';
    }

    public static function enqueue(int $b,string $phone,array $message,string $receiver,?array $cfg=null): bool
    {
        $id=trim((string)($message['id']??''));
        if (!$id || !$receiver) return false;
        $type=$message['type']??'';
        $route=self::route($cfg??self::config($b),$phone,$type);
        if ($route===null) return false;
        $data=['route'=>$route,'type'=>$type,'ts'=>(int)($message['timestamp']??0),'receiver'=>$receiver,
            'input'=>$route!=='bot'?'':$message['interactive']['list_reply']['id']??$message['interactive']['button_reply']['id']??$message['text']['body']??$message['button']['text']??'',
            'media'=>$route==='bot' && in_array($type,['image','document'],true)?$message[$type]??[]:[]];
        self::sql("INSERT dbo.SendMail_BotQueue(branch_id,phone,provider,payload)
            SELECT ?,?,?,? WHERE NOT EXISTS(SELECT 1 FROM dbo.SendMail_BotQueue WITH(UPDLOCK,HOLDLOCK)
            WHERE branch_id=? AND provider=?)",[$b,$phone,$id,SecretBox::encrypt(json_encode($data,JSON_THROW_ON_ERROR)),$b,$id]);
        return true;
    }

    public static function reset(int $b,string $phone): void
    {
        self::sql('DELETE dbo.SendMail_BotSessions WHERE branch_id=? AND phone=?',[$b,$phone]);
        self::sql("UPDATE dbo.SendMail_BotQueue SET status='skipped',payload=NULL WHERE branch_id=? AND phone=? AND status IN ('pending','running')",[$b,$phone]);
    }

    private static function deliver(array $wa,string $phone,array $reply,?string $path): string
    {
        if ($path) return WhatsAppBusinessService::sendInboxAttachment($wa,$phone,$reply['text'],[
            'type'=>'document','mime'=>'application/pdf','name'=>WhatsAppBot::filename($reply),'path'=>$path]);
        if (!empty($reply['buttons'])) {
            $buttons=[];
            foreach ($reply['buttons'] as $id=>$title)
                $buttons[]=['type'=>'reply','reply'=>['id'=>(string)$id,'title'=>$title]];
            return WhatsAppBusinessService::sendInboxMessage($wa,$phone,'interactive',[
                'type'=>'button','body'=>['text'=>$reply['text']],'action'=>['buttons'=>$buttons]]);
        }
        if (!empty($reply['items'])) {
            $rows=[];
            foreach ($reply['items'] as $key=>$label) {
                $row=['id'=>(string)$key,'title'=>is_numeric($key)?"$key. $label":$label];
                if (isset($reply['details'][$key])) $row['description']=$reply['details'][$key];
                $rows[]=$row;
            }
            return WhatsAppBusinessService::sendInboxMessage($wa,$phone,'interactive',[
                'type'=>'list','body'=>['text'=>$reply['text']],
                'action'=>['button'=>$reply['open']??'Ver opciones','sections'=>[['title'=>'Menú','rows'=>$rows]]]]);
        }
        return WhatsAppBusinessService::sendInboxReply($wa,$phone,$reply['text']);
    }

    public static function invoiceBytes(int $branch,string $id): string
    {
        $rows=self::sql('SELECT DISTINCT web,loc_prefix FROM dbo.SendMail_InvoiceTemplates WHERE branch_id=?',[$branch])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1 || !preg_match('/^[a-z0-9.-]+$/iD',$rows[0]['web'])) throw new RuntimeException('Portal ambiguo');
        $url=InvoiceCrypto::invoiceUrl($rows[0]['web'],$rows[0]['loc_prefix'],$id);
        $curl=curl_init($url);
        $bytes='';
        curl_setopt_array($curl,[CURLOPT_TIMEOUT=>18,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_WRITEFUNCTION=>static function($c,$chunk) use (&$bytes) {
                if (strlen($bytes)+strlen($chunk)>12*1024*1024) return 0;
                $bytes.=$chunk;
                return strlen($chunk);
            }]);
        if (!curl_exec($curl) || curl_getinfo($curl,CURLINFO_HTTP_CODE)!==200 ||
            !str_starts_with(strtolower((string)curl_getinfo($curl,CURLINFO_CONTENT_TYPE)),'application/pdf') ||
            !str_starts_with($bytes,'%PDF-') || !str_contains(substr($bytes,-2048),'%%EOF'))
            throw new RuntimeException('PDF no disponible');
        return $bytes;
    }

    private static function pdf(int $branch,string $id): string
    {
        $bytes=self::invoiceBytes($branch,$id);
        $path=tempnam(sys_get_temp_dir(),'smb');
        if (!$path) throw new RuntimeException('Temporal');
        if (file_put_contents($path,$bytes)!==strlen($bytes)) {
            unlink($path);
            throw new RuntimeException('Temporal');
        }
        return $path;
    }

    public static function dispatch(int $b,string $phone): void
    {
        if (empty(BranchRepository::find($b)['is_active'])) return;
        $deadline=microtime(true)+15;
        for ($i=0;$i<5 && microtime(true)<$deadline;$i++) {
            if (is_file(STORAGE_PATH.'/maintenance.flag') || !WorkerControl::read($b)['enabled']) break;
            $step=self::process($b,$phone);
            if (!$step || $step['failed']) break;
        }
    }

    public static function process(int $b,?string $onlyPhone=null): ?array
    {
        $filter=$onlyPhone===null?'':' AND q.phone=?';
        $job=self::sql("SELECT TOP 1 q.* FROM dbo.SendMail_BotQueue q WHERE q.branch_id=? AND q.status='pending' $filter
            AND NOT EXISTS (SELECT 1 FROM dbo.SendMail_BotQueue prev WHERE prev.branch_id=q.branch_id
                AND prev.phone=q.phone AND prev.id<q.id AND prev.status IN ('pending','running'))
            ORDER BY q.id",$onlyPhone===null?[$b]:[$b,$onlyPhone])->fetch(PDO::FETCH_ASSOC);
        if (!$job) return null;
        $phone=$job['phone'];
        $db=Database::pdo();
        // Reserve before any external I/O. A crash must never replay an uncertain delivery.
        $claim=self::sql("UPDATE dbo.SendMail_BotQueue SET status='running',note=? OUTPUT INSERTED.id
            WHERE id=? AND status='pending'",[$onlyPhone===null?null:'webhook',$job['id']]);
        $claimed=$claim->fetchColumn();
        $claim->closeCursor();
        if (!$claimed) return null;
        $db->beginTransaction();
        $path=null;
        try {
            $lock=self::sql("SET NOCOUNT ON; DECLARE @r int; EXEC @r=sp_getapplock @Resource=?,
                @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=3000; SELECT @r",["SendMails:wa-inbox:$b:$phone"]);
            $rc=$lock->fetchColumn();
            $lock->closeCursor();
            if ($rc===false || (int)$rc<0) throw new RuntimeException('Chat ocupado');
            if (!self::sql("SELECT id FROM dbo.SendMail_BotQueue WITH(UPDLOCK) WHERE id=? AND status='running'",[$job['id']])->fetchColumn()) {
                $db->rollBack();
                return null;
            }
            $cfg=self::config($b);
            $status='skipped';
            $note=$invoice=$line=null;
            $session=self::sql('SELECT *,DATEDIFF(second,updated,SYSDATETIME()) age FROM dbo.SendMail_BotSessions WHERE branch_id=? AND phone=?',[$b,$phone])->fetch(PDO::FETCH_ASSOC);
            $owner=self::sql('SELECT owner_id FROM dbo.SendMail_WhatsAppChats WHERE branch_id=? AND phone=?',[$b,$phone])->fetchColumn();
            $msg=json_decode(SecretBox::decrypt($job['payload']),true,512,JSON_THROW_ON_ERROR);
            $route=$msg['route']??'bot';
            $current=self::route($cfg,$phone,$msg['type']??'');
            $available=!$owner && empty($session['human']);
            if ($route==='bot' && $current==='bot' && $available) {
                $s=[];
                try {
                    $wa=Settings::whatsapp($b);
                    if ($msg['receiver']!==$wa['phone_number_id'] || abs(time()-$msg['ts'])>900) throw new RuntimeException('Mensaje vencido');
                    if ($session && $session['age']<$cfg['timeout']*60) $s=json_decode($session['data'],true,512,JSON_THROW_ON_ERROR);
                    $bot=new WhatsAppBot(new BotAccounts($b),$cfg,$phone);
                    try {
                        $reply=$bot->reply($s,$msg['input'],$msg['media']+['job'=>(int)$job['id']]);
                        if (isset($reply['pdf'])) $path=self::pdf($b,$reply['pdf']);
                    } catch (Throwable $error) {
                        $reason=isset($reply['pdf'])?'PDF no disponible':'Consulta o validación no disponible';
                        $s=['step'=>'human','reason'=>$reason]+array_intersect_key($s,array_flip(['client','line']));
                        $reply=['issue'=>true,'handoff'=>$reason,'text'=>"$reason. ".$cfg['handoff']];
                    }
                    $line=$s['line']??null;
                    $invoice=$reply['proof']??$reply['pdf']??null;
                    $note=$reply['handoff']??($s['step']??'end');
                    $status=match(true) {
                        isset($reply['issue'])=>'incident',
                        isset($reply['proof'])=>'proof',
                        isset($reply['pdf'])=>'pdf',
                        isset($reply['handoff'])=>'human',
                        default=>'sent'
                    };
                    if ($status==='proof') $reply['text']="Comprobante recibido · Seguimiento #{$job['id']}. Pendiente de verificación.\n".$reply['text'];
                    foreach (WhatsAppBot::messages($reply) as $part) {
                        $provider=self::deliver($wa,$phone,$part,$path);
                        $body=$part['text'];
                        foreach ($part['items']??[] as $k=>$v) $body.="\n".(is_numeric($k)?"$k. ":'').$v;
                        foreach ($part['buttons']??[] as $title) $body.="\n".$title;
                        self::sql("INSERT dbo.SendMail_WhatsAppReplies(branch_id,phone,user_id,body,provider_id,attachment_name,attachment_type)
                            VALUES(?,?,0,?,?,?,?)",[$b,$phone,$body,$provider,$path?WhatsAppBot::filename($reply):null,$path?'document':null]);
                    }
                } catch (Throwable $error) {
                    $status='failed';
                    $note='Revisar entrega y conversación · '.get_class($error);
                    $s=['step'=>'human','reason'=>$note];
                }
                self::sql('DELETE dbo.SendMail_BotSessions WHERE branch_id=? AND phone=?',[$b,$phone]);
                if ($s) self::sql('INSERT dbo.SendMail_BotSessions(branch_id,phone,data,human,updated) VALUES(?,?,?,?,SYSDATETIME())',
                    [$b,$phone,json_encode($s,JSON_THROW_ON_ERROR),(int)($s['step']==='human')]);
            } elseif ($route===$current && ($route==='audio' || ($route==='greeting' && $available))) {
                // La misma exclusión por chat protege el saludo de webhooks simultáneos.
                $hours=max(0,min(168,(int)$cfg['greetingHours']));
                $recent=$route==='greeting' && $hours && self::sql("SELECT TOP 1 id FROM dbo.SendMail_BotQueue
                    WHERE branch_id=? AND phone=? AND status='sent' AND note='auto:greeting'
                    AND created>DATEADD(hour,-$hours,SYSDATETIME())",[$b,$phone])->fetchColumn();
                $text=$route==='audio'?trim($cfg['audioText']):self::greeting($cfg);
                $note="auto:$route";
                if (!$recent && $text!=='' && abs(time()-$msg['ts'])<=900) {
                    $wa=Settings::whatsapp($b);
                    if ($msg['receiver']===$wa['phone_number_id']) {
                        try {
                            $provider=WhatsAppBusinessService::sendInboxReply($wa,$phone,$text);
                            self::sql('INSERT dbo.SendMail_WhatsAppReplies(branch_id,phone,user_id,body,provider_id)
                                VALUES(?,?,-1,?,?)',[$b,$phone,$text,$provider]);
                            $status='sent';
                        } catch (Throwable $error) {
                            $status='failed';
                            $note='Revisar respuesta automática · '.get_class($error);
                        }
                    }
                }
            }
            self::sql('UPDATE dbo.SendMail_BotQueue SET payload=NULL,status=?,note=?,line=?,invoice=? WHERE id=?',[$status,$note,$line,$invoice,$job['id']]);
            $db->commit();
            return ['processed'=>1,'failed'=>(int)($status==='failed'),'sent'=>(int)!in_array($status,['failed','skipped'],true),
                'skipped'=>(int)($status==='skipped'),'errors'=>$status==='failed'?['Revisar Bot WhatsApp #'.$job['id']]:[]];
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            self::sql("UPDATE dbo.SendMail_BotQueue SET status='failed',payload=NULL,note='Revisar procesamiento interrumpido' WHERE id=? AND status='running'",[$job['id']]);
            throw $e;
        } finally {
            if ($path) unlink($path);
        }
    }
}
