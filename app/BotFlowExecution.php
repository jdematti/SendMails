<?php
declare(strict_types=1);

trait BotFlowExecution
{
    private function enterFlow(array &$s,string $id):array
    {
        $flow=$this->cfg['flow'];
        $owner=$this->accounts->owner($s['line']);
        if (empty($s['verified']) || !$owner || !$this->sameDocument($s,$owner) || !$this->authorized($owner)
            || (!$owner['active'] && empty($s['directInactive'])) || $owner['client']!==$s['client'])
            return $this->handoff($s,'Revalidar titularidad');
        $s['step']='flow';
        $s['more']=false;
        unset($s['downloads'],$s['invoice'],$s['filter'],$s['choices']);
        $s['offset']=0;
        $values=['nombre'=>$owner['customer']??'','linea'=>$s['line'],'respuesta'=>$s['answer']??'',
            'servicio'=>$owner['blocked']?'Bloqueado':($owner['active']?'Activo':'Inactivo')];
        foreach ($s['answers']??[] as $key=>$value) $values['dato_'.$key]=$value;
        $account=null;
        for ($i=0;$i<80;$i++) {
            $n=$flow['nodes'][$id]??null;
            if (!$n || !($n['active']??true)) break;
            $s['node']=$id;
            $type=$n['type'];
            $rule=$n['rule']??'';
            $text=$n['text']??'';
            if ($type==='query' || ($type==='condition' && in_array($rule,['debt','late','plan'],true))
                || preg_match('/{{(deuda_\w+|convenios)}}/',$text)) {
                $account??=$this->accounts->account($s['client'],$s['line']);
                if ($account['issues']) return $this->handoff($s,'Revisión · '.$account['issues'][0])+['issue'=>true];
                $values+=['deuda_vencida'=>BotAccounts::money($account['late']),'deuda_a_vencer'=>BotAccounts::money($account['future']),
                    'deuda_total'=>BotAccounts::money($account['future']+$account['late']),'convenios'=>$account['plans']?'Sí':'No'];
            }
            $text=BotFlow::format($text,$values);
            if (mb_strlen($text)>1024) return $this->handoff($s,'Mensaje demasiado largo');
            switch ($type) {
                case 'query':
                    $id=$n['next'];
                    continue 2;
                case 'condition':
                    $yes=match($rule) {
                        'debt'=>$account['late']+$account['future']>0,'late'=>$account['late']>0,
                        'plan'=>!empty($account['plans']),'active'=>(bool)$owner['active'],'blocked'=>(bool)$owner['blocked'],
                        'equals'=>mb_strtolower(trim($values['respuesta']))===mb_strtolower(trim($n['value']))
                    };
                    $id=$yes?$n['next']:$n['otherwise'];
                    continue 2;
                case 'buttons':
                case 'menu':
                    $items=[];
                    foreach ($n['links'] as $link) {
                        $dest=$flow['nodes'][$link['to']];
                        if ($id==='root' && empty($s['multiple']) && $dest['type']==='action' && $dest['action']==='lines') continue;
                        if ($dest['active']??true) $items[$link['key']]=BotFlow::label($dest);
                    }
                    return $type==='menu'?['text'=>$text,'items'=>$items,'open'=>$flow['texts']['open']??'Ver opciones']:
                        ['text'=>$text,'buttons'=>$items];
                case 'message':return ['text'=>$text,'buttons'=>['CONTINUAR'=>$flow['texts']['continue']??'Continuar']];
                case 'input':return ['text'=>$text];
                case 'human':
                    $reply=$this->handoff($s,$n['name']);
                    if ($text!=='') $reply['text']=$text;
                    return $reply;
                case 'end':
                    $s=[];
                    return ['text'=>$text?:($flow['texts']['close']??BotFlow::TEXTS['close'])];
                case 'action':
                    $s['step']=$n['action'];
                    return $this->builtin($s,'',[],$owner);
            }
        }
        return $this->handoff($s,'Revisar conexiones del flujo');
    }

    private function followFlow(array &$s,string $input):array
    {
        $nodes=$this->cfg['flow']['nodes'];
        $id=$s['node']??'root';
        $n=$nodes[$id]??$nodes['root'];
        if ($n['type']==='input') {
            $s['answer']=$s['answers'][$n['key']]=mb_substr(trim($input),0,120);
            return $this->enterFlow($s,$n['next']);
        }
        if ($n['type']==='message' && mb_strtoupper(trim($input))==='CONTINUAR')
            return $this->enterFlow($s,$n['next']);
        if (!in_array($n['type'],['buttons','menu'],true)) return $this->enterFlow($s,$id);
        foreach ($n['links']??[] as $link) {
            if ($link['key']===$input && ($nodes[$link['to']]['active']??true))
                return $this->enterFlow($s,$link['to']);
        }
        return $this->enterFlow($s,$id);
    }
}
