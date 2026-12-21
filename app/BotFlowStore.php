<?php
declare(strict_types=1);

final class BotFlowStore
{
    public static function latest(int $branch,bool $published=false,int $version=0):array
    {
        $where=$published?" AND event='publish'":'';
        $params=[$branch];
        if ($version) { $where.=' AND id=?'; $params[]=$version; }
        $row=BotRuntime::sql("SELECT TOP 1 id,event,payload FROM dbo.SendMail_BotFlows WHERE branch_id=? $where ORDER BY id DESC",$params)->fetch(PDO::FETCH_ASSOC);
        return $row?['id'=>(int)$row['id'],'event'=>$row['event'],'flow'=>json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR)]:[];
    }

    public static function history(int $b):array
    {
        return BotRuntime::sql('SELECT id,event,actor,origin,CONVERT(varchar(16),created,120) stamp FROM dbo.SendMail_BotFlows WHERE branch_id=? ORDER BY id DESC',[$b])->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function save(int $b,int $actor,int $revision,string $event,array $flow,int $origin=0):int
    {
        $db=Database::pdo();
        $db->beginTransaction();
        try {
            $current=(int)BotRuntime::sql('SELECT MAX(id) FROM dbo.SendMail_BotFlows WITH(UPDLOCK,HOLDLOCK) WHERE branch_id=?',[$b])->fetchColumn();
            if ($revision!==$current) throw new DomainException('Otra persona guardó cambios. Actualizá la página antes de continuar.');
            if ($event==='publish') {
                $flow=self::latest($b)['flow']??[];
                BotFlow::validate($flow);
            } elseif ($event==='restore') {
                if (!$origin) throw new DomainException('Seleccioná una versión.');
                $flow=self::latest($b,false,$origin)['flow']??[];
            } elseif ($event==='copy') {
                $flow=self::latest($origin)['flow']??BotFlow::initial(BotRuntime::config($origin));
            } elseif ($event!=='draft') throw new DomainException('Acción incorrecta.');
            BotFlow::validate($flow,false);
            $json=json_encode($flow,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if (strlen($json)>180000) throw new DomainException('El flujo supera el tamaño permitido.');
            $id=(int)BotRuntime::sql('INSERT dbo.SendMail_BotFlows(branch_id,actor,event,origin,payload) OUTPUT INSERTED.id VALUES(?,?,?,?,?)',
                [$b,$actor,$event,$origin?:null,$json])->fetchColumn();
            $db->commit();
            return $id;
        } catch(Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
