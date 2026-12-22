<?php
declare(strict_types=1);

trait BotServiceSelector
{
    private static function digits(string $value): string
    {
        return str_replace(['.','-',' '],'',trim($value));
    }

    private static function searchKey(string $text): string
    {
        return strtr(mb_strtoupper(trim($text)),['Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ý'=>'I']);
    }

    private static function address(array $r): string
    {
        $city=trim((string)($r['city']??''));
        if (self::searchKey($city)==='OLAVARRIA') $city='Olavarría';
        $street=trim((string)($r['street']??''));
        $number=trim((string)($r['number']??''));
        $address=$street===''?'Domicilio sin calle':$street.' '.($number==='' || $number==='0'?'s/n':$number);
        foreach (['floorNo'=>'Piso','unit'=>'Depto.'] as $k=>$label) {
            $part=trim((string)($r[$k]??''));
            if ($part!=='') $address.=" · $label $part";
        }
        return $address.($city!==''?' · '.$city:'');
    }

    private function authorized(array $row): bool
    {
        return $this->operator || ($this->phone!=='' && WhatsAppPhone::normalize((string)$row['mobile'])===$this->phone);
    }

    private function services(string $field,string $value): array
    {
        $rows=[];
        foreach ($this->accounts->services($field,$value) as $r) {
            if (!$this->authorized($r) || trim($r['client'])==='' || trim($r['line'])==='') continue;
            $r['address']=self::address($r);
            $r['kind']=!empty($r['ba'])?(!empty($r['te'])?'Internet + Telefonía':'Internet'):(!empty($r['te'])?'Telefonía':'Servicio');
            $rows[]=$r;
        }
        return $rows;
    }

    private function identify(array &$s,string $cmd,array $t): array
    {
        $number=self::digits($cmd);
        $field=match(strlen($number)){7,8=>'dni',11=>'cuit',default=>'client'};
        $rows=[];
        if (!ctype_digit($number)) return $this->invalidIdentity($s,$t['documentFormat']);
        if ($field!=='client') {
            if (count(array_unique(str_split($number)))===1)
                return $this->invalidIdentity($s,$t['documentFormat']);
            if ($field==='cuit') {
                $sum=0;
                foreach ([5,4,3,2,7,6,5,4,3,2,1] as $i=>$w) $sum+=$w*(int)$number[$i];
                if ($sum%11) return $this->invalidIdentity($s,$t['cuitCheck']);
            }
            $rows=$this->services($field,$number);
        } elseif (preg_match('/^\d{3,6}$/D',$cmd)) {
            $owner=$this->accounts->owner($cmd);
            if ($owner && $this->authorized($owner)) {
                if (!$owner['active']) {
                    $s=['step'=>'menu','line'=>$cmd,'client'=>$owner['client'],'field'=>'client',
                        'multiple'=>false,'directInactive'=>true,'verified'=>$this->operator?'operator':'phone'];
                    return $this->menu($s);
                }
                $number=$owner['client'];
                $rows=$this->services('client',$number);
                foreach ($rows as $r) if ($r['line']===$cmd) {
                    $s=['field'=>'client','multiple'=>count($rows)>1];
                    return $this->selectService($s,$r);
                }
            }
        } else {
            return $this->invalidIdentity($s,BotFlow::format($t['documentLength'],['digitos'=>strlen($number)]));
        }
        if (!$rows) return $this->invalidIdentity($s,$this->operator
            ? 'No encontramos servicios activos para estos datos en la sucursal. Revisá el documento o la línea.'
            : $t['invalidDocument'],true);
        $s=['scope'=>hash('sha256',$number),'field'=>$field,'multiple'=>count($rows)>1,'line'=>$rows[0]['line'],'client'=>$rows[0]['client']];
        if (count($rows)===1) return $this->selectService($s,$rows[0]);
        return $this->selector($s,$rows,'',$t);
    }

    private function invalidIdentity(array &$s,string $message,bool $authorization=false): array
    {
        $s['tries']=($s['tries']??0)+1;
        if ($s['tries']>=3) {
            $reply=$this->handoff($s,$authorization?'Validación manual de titularidad':'Revisar formato del documento');
            $reply['text']=$message."\n\n".$reply['text'];
            return $reply;
        }
        return ['text'=>$message,'buttons'=>['ASESOR'=>'Hablar con un asesor','TERCERO'=>'Para otra persona']];
    }

    private function sameDocument(array $s,array $owner): bool
    {
        $field=$s['field']??'client';
        return $field==='client' || hash_equals($s['scope']??'',hash('sha256',self::digits((string)$owner[$field])));
    }

    private function selectService(array &$s,array $r): array
    {
        $owner=$this->accounts->owner($r['line']);
        if (!$owner || !$this->sameDocument($s,$owner) || !$owner['active'] || !$this->authorized($owner) || $owner['client']!==$r['client'])
            return $this->handoff($s,'Revalidar titularidad');
        $s=['scope'=>$s['scope']??null,'step'=>'menu','client'=>$r['client'],'line'=>$r['line'],'field'=>$s['field'],
            'multiple'=>$s['multiple'],'verified'=>$this->operator?'operator':'phone'];
        return $this->menu($s);
    }

    private function serviceList(array &$s,array $owner,string $cmd,array $t): array
    {
        $field=$s['field']??='client';
        $value=$field==='client'?$owner['client']:self::digits((string)$owner[$field]);
        return $this->selector($s,$this->services($field,$value),$cmd,$t);
    }

    private function selector(array &$s,array $rows,string $cmd,array $t): array
    {
        if (!$rows) return $this->handoff($s,'Revalidar titularidad');
        unset($s['downloads'],$s['invoice'],$s['choices'],$s['verified']);
        $s['step']='selector';
        $s['multiple']=count($rows)>1;
        if ($cmd==='') unset($s['search'],$s['page'],$s['options'],$s['addressKey']);
        $choice=$s['options'][$cmd]??null;
        if (isset($choice['address'])) {
            $s['addressKey']=$choice['address'];
            $s['page']=0;
        } elseif ($choice!==null) {
            foreach ($rows as $r) if ([$r['client'],$r['line']]===$choice) return $this->selectService($s,$r);
            return $this->handoff($s,'Revalidar servicio');
        }
        if ($cmd==='TODOS' || $cmd==='MENU') unset($s['search'],$s['page'],$s['addressKey']);
        elseif (in_array($cmd,['SIGUIENTE','MAS'],true)) $s['page']=($s['page']??0)+1;
        elseif ($cmd==='ANTERIOR') $s['page']=max(0,($s['page']??0)-1);
        elseif (!$choice && $cmd!=='' && !str_starts_with($cmd,'SVC_')) {
            unset($s['addressKey']);
            $s['search']=self::searchKey(mb_substr($cmd,0,80));
            $s['page']=0;
        }
        $query=$s['search']??'';
        $matches=[];
        $groups=[];
        foreach ($rows as $r) {
            $address=self::searchKey($r['address']);
            $key=hash('sha256',$address);
            if (isset($s['addressKey']) && $key!==$s['addressKey']) continue;
            if ($query!=='' && $r['line']!==$query && !str_contains($address,$query)) continue;
            $matches[]=$r;
            $groups[$key]??=['address'=>$r['address'],'key'=>$key,'count'=>0];
            $groups[$key]['count']++;
        }
        $s['options']=[];
        if (!$matches) return ['text'=>$t['noService'],'buttons'=>['TODOS'=>'Ver todos','ASESOR'=>'Hablar con un asesor']];
        $services=count($matches);
        $grouped=$services>10 && count($groups)>1 && count($groups)<$services;
        if ($grouped) $matches=array_values($groups);
        $count=count($matches);
        $size=$count<=10?10:8;
        $pages=(int)ceil($count/$size);
        $page=$s['page']=min($pages-1,$s['page']??0);
        $items=$details=[];
        foreach (array_slice($matches,$page*$size,$size) as $i=>$r) {
            $id='SVC_'.strtoupper(bin2hex(random_bytes(6)));
            if ($grouped) {
                $s['options'][$id]=$s['options'][$i+1]=['address'=>$r['key']];
                $items[$id]=mb_substr(($i+1).'. '.$r['address'],0,24);
                $details[$id]=mb_substr($r['count'].' servicio'.($r['count']===1?'':'s').' · '.$r['address'],0,72);
                continue;
            }
            $s['options'][$id]=$s['options'][$i+1]=[$r['client'],$r['line']];
            $items[$id]=mb_substr(($i+1).'. Línea '.$r['line'],0,24);
            $details[$id]=mb_substr($r['address'].' · '.$r['kind'],0,72);
        }
        if ($page>0) $items['ANTERIOR']='← Anterior';
        if ($page+1<$pages) $items['SIGUIENTE']='Siguiente →';
        $text=($grouped?$t['addresses']:$t['lines'])."\n\n".$t['searchService']."\n\nServicios: $services";
        if ($grouped) $text.=" · Domicilios: $count";
        if ($pages>1) $text.=' · Página '.($page+1).'/'.$pages;
        if ($query!=='' || isset($s['addressKey'])) $text.="\nEscribí TODOS para quitar el filtro.";
        return ['text'=>$text,'items'=>$items,'details'=>$details,'open'=>$grouped?$t['openAddresses']:$t['openServices']];
    }
}
