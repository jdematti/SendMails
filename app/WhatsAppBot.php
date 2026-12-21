<?php
declare(strict_types=1);
require_once __DIR__.'/BotAccounts.php';

require_once __DIR__.'/BotFlow.php';
require_once __DIR__.'/BotFlowExecution.php';
final class WhatsAppBot
{
    use BotFlowExecution;
    public const MENU=[1=>'Consultar deuda',2=>'Descargar facturas',3=>'Convenios de pago',4=>'Historial de pagos',
        5=>'Medios de pago',6=>'Informar un pago',7=>'Estado del servicio',8=>'Cambiar de línea',9=>'Hablar con un asesor',0=>'Finalizar atención'];
    public const DEFAULTS=['mode'=>'off','pilot'=>'','welcome'=>'¡Hola! 👋 Soy el asistente virtual.',
        'methods'=>'Consultá con un asesor para conocer los medios de pago.','hours'=>'','timeout'=>15,
        'handoff'=>'Te derivamos a un asesor.','order'=>'1234567890'];
    public function __construct(private BotAccounts $accounts,private array $cfg,private string $phone,private Closure $otp) {}

    // El simulador y el transporte de Meta consumen la misma secuencia.
    public static function messages(array $reply): array
    {
        $topic=$reply['topic']??'';
        if (!in_array($topic,['debt','plans'],true)) return [$reply];
        $t=($reply['templates']??[])+BotFlow::TEXTS;
        $parts=[];
        if (isset($reply['summary'])) {
            $sum=$reply['summary'];
            $parts[]=['text'=>BotFlow::format($t['summary'],['linea'=>$reply['line'],'deuda_vencida'=>$sum['late'],'deuda_a_vencer'=>$sum['future'],'deuda_total'=>$sum['total']])];
        }
        foreach ($reply['files']??[] as $file) {
            $d=$file['details'];
            $status=$file['late']?'🔴 Vencida':'🟡 A vencer';
            $parts[]=['text'=>BotFlow::format($t['invoice'],['factura'=>$file['number'],'emision'=>$d['issued'],'vencimiento'=>$d['due'],'estado'=>$status,'importe'=>$d['amount']]),
                'buttons'=>[$file['ticket']=>$t['download']]];
        }
        $plans=[];
        foreach ($reply['planRows']??[] as $row) {
            $id=$row['id'];
            $plans[$id]??=BotFlow::format($t['plan'],['convenio'=>$id]);
            if (isset($row['balance'])) {
                $plans[$id].="\n\n".BotFlow::format($t['balance'],['saldo'=>$row['balance']]);
                continue;
            }
            $icon=match($row['status']){'Pagada'=>'🟢','Vencida'=>'🔴',default=>'🟡'};
            $plans[$id].="\n\n".BotFlow::format($t['quota'],['estado'=>$icon.' '.$row['status'],'cuota'=>$row['quota'],'vencimiento'=>$row['due'],'importe'=>$row['amount']]);
        }
        foreach ($plans as $text) $parts[]=['text'=>$text];
        if (!$parts) $parts[]=['text'=>$reply['text']];
        $last=array_key_last($parts);
        if ($reply['more']) $parts[$last]['buttons']['MÁS']=$t['more'];
        if ($topic==='plans') $parts[$last]['buttons']['SOLICITAR']=$t['request'];
        $parts[$last]['buttons']['MENÚ']=$t['back'];
        return $parts;
    }

    private function menu(array &$s): array
    {
        if (isset($this->cfg['flow'])) return $this->enterFlow($s,'root');
        $items=[];
        foreach (str_split($this->cfg['order']) as $key) $items[$key]=self::MENU[$key];
        return ['text'=>"📱 Línea {$s['line']}\n¿Qué querés consultar hoy?\n\nElegí una opción o escribí su número. Para hablar con alguien, escribí ASESOR.",
            'items'=>$items];
    }

    private const OTP_BUTTONS=['OTP_UNKNOWN'=>'No lo reconozco','ASESOR'=>'Hablar con un asesor'];

    private static function maskedEmail(string $email): string
    {
        $at=strrpos($email,'@');
        $visible=min(2,max(0,$at-1));
        return substr($email,0,$visible).'***'.substr($email,$at);
    }

    private function handoff(array &$s,string $reason): array
    {
        $s=['step'=>'human','reason'=>$reason]+array_intersect_key($s,array_flip(['line','client']));
        return ['text'=>trim($this->cfg['handoff']."\n".$this->cfg['hours']),'handoff'=>$reason];
    }

    private static function display(string $label): string
    {
        return preg_replace('/\b(\d{4})-(\d{2})-(\d{2})\b/', '$3/$2/$1', $label);
    }

    public static function filename(array $reply): string
    {
        $number=trim(preg_replace('/[^A-Za-z0-9_-]+/', '_', $reply['number']??''),'_');
        return 'Factura'.($number!==''?'_'.$number:'').'.pdf';
    }

    private function page(array &$s,array $values,string $heading,bool $select=false): array
    {
        $offset=$s['offset']??0;
        $list=array_slice($values,$offset,7,true);
        $s['choices']=[];
        $text=$heading."\n\n";
        foreach ($list as $id=>$value) {
            $index=count($s['choices'])+1;
            $s['choices'][$index]=(string)$id;
            $text.=($select?"$index. ":'').self::display($value)."\n";
        }
        $s['more']=count($values)>$offset+7;
        if (!$list && $select) $text.="No encontramos opciones disponibles.\n";
        return ['text'=>rtrim($text)."\n\n".($s['more']?"Escribí MÁS para ver el resto o ":'Escribí ').'MENÚ para volver.'];
    }

    public function reply(array &$s,string $input,array $media=[]): array
    {
        $version=$this->cfg['version']??0;
        if ($s && ($s['version']??0)!==$version && ($s['verified']??'')!=='operator') $s=[];
        $result=$this->respond($s,$input,$media);
        if ($s) $s['version']=$version;
        if (isset($result['topic'],$this->cfg['flow'])) $result['templates']=$this->cfg['flow']['texts'];
        return $result;
    }

    private function respond(array &$s,string $input,array $media):array
    {
        $cmd=strtr(mb_strtoupper(trim($input)),['Ú'=>'U','Á'=>'A','É'=>'E']);
        $step=$s['step']??'start';
        if ($step==='human') return [];
        $reserved=$step==='flow' && in_array($cmd,['0','9'],true) && in_array($this->cfg['flow']['nodes'][$s['node']]['type'],['menu','buttons'],true);
        if ($cmd==='SALIR' || ($cmd==='0' && !$reserved)) {
            $s=[];
            return ['text'=>$this->cfg['flow']['texts']['close']??BotFlow::TEXTS['close']];
        }
        if ($step==='otp' && in_array($cmd,['OTP_UNKNOWN','NO LO RECONOZCO','NO RECONOZCO ESTE CORREO'],true))
            return $this->handoff($s,'Correo no reconocido por el cliente');
        if ($cmd==='ASESOR' || ($step==='otp' && $cmd==='HABLAR CON UN ASESOR') || ($cmd==='9' && !$reserved)) return $this->handoff($s,'Solicitud de atención');
        if ($step==='start') {
            $s=['step'=>'line'];
            if (!preg_match('/^\d{3,20}$/D',$cmd)) return ['text'=>$this->cfg['welcome']."\n\n¿Con qué línea te ayudo? Ingresá el número sin espacios.\n\nSi preferís hablar con alguien, escribí ASESOR."];
            $step='line';
        }
        if ($step==='line') {
            $owner=preg_match('/^\d{3,20}$/D',$cmd)?$this->accounts->owner($cmd):null;
            if (!$owner) {
                $s['tries']=($s['tries']??0)+1;
                if ($s['tries']>=3) return $this->handoff($s,'Identificación pendiente');
                return ['text'=>'No pudimos validar la línea. Ingresá el número o escribí ASESOR.'];
            }
            $s=['step'=>'menu','line'=>$cmd,'client'=>$owner['client']];
            if (WhatsAppPhone::normalize((string)$owner['mobile'])!==$this->phone) {
                if (!filter_var($owner['email'],FILTER_VALIDATE_EMAIL)) return $this->handoff($s,'Validación manual');
                $code=(string)random_int(100000,999999);
                ($this->otp)($owner['email'],$code);
                $s+=['contact'=>hash('sha256',$owner['email']),'hash'=>password_hash($code,PASSWORD_DEFAULT),'until'=>time()+300,'tries'=>0];
                $s['step']='otp';
                $masked=self::maskedEmail($owner['email']);
                return ['text'=>"🔐 Enviamos un código al correo registrado del titular: $masked\n\nIngresá los 6 dígitos acá. El código vence en 5 minutos.",
                    'buttons'=>self::OTP_BUTTONS];
            }
            $s['verified']='phone';
            return $this->menu($s);
        }
        $owner=$this->accounts->owner($s['line']);
        if (!$owner || $owner['client']!==$s['client'] ||
            (isset($s['contact']) && !hash_equals($s['contact'],hash('sha256',(string)$owner['email']))) ||
            (($s['verified']??'')==='phone' && WhatsAppPhone::normalize((string)$owner['mobile'])!==$this->phone))
            return $this->handoff($s,'Revalidar titularidad');
        if ($step==='otp') {
            if (time()>$s['until']) return $this->handoff($s,'Código vencido');
            if (!password_verify($cmd,$s['hash'])) {
                if (++$s['tries']>=3) return $this->handoff($s,'Validación pendiente');
                return ['text'=>'Código incorrecto. Volvé a intentarlo.','buttons'=>self::OTP_BUTTONS];
            }
            unset($s['hash'],$s['tries'],$s['until']);
            $s['verified']='email';
            $s['step']='menu';
            return $this->menu($s);
        }
        if (empty($s['verified'])) return $this->handoff($s,'Identidad pendiente');
        if (in_array($cmd,['MENU','VOLVER'],true)) {
            unset($s['downloads']);
            $s['step']='menu';
            return $this->menu($s);
        }
        if (isset($this->cfg['flow'])) {
            if ($step==='flow') return $this->followFlow($s,$input);
            if ($step==='menu') return $this->menu($s);
        }
        if ($step==='menu') {
            if (strlen($cmd)!==1 || !str_contains($this->cfg['order'],$cmd)) return $this->menu($s);
            $step=$s['step']=['','debt','pdf','plans','history','methods','payment','service','lines'][(int)$cmd];
            $s['offset']=0;
            unset($s['filter'],$s['invoice']);
            $s['choices']=[];
            $cmd='';
        }
        return $this->builtin($s,$cmd,$media,$owner,$input);
    }

    private function builtin(array &$s,string $cmd,array $media,array $owner,string $input=''):array
    {
        $step=$s['step'];
        $t=($this->cfg['flow']['texts']??[])+BotFlow::TEXTS;
        if ($cmd==='MAS' && !empty($s['more'])) {
            $s['offset']+=7;
            $cmd='';
        }
        $choice=$s['choices'][$cmd]??null;
        if ($step==='lines') {
            $lines=$this->accounts->lines($s['client']);
            if ($choice!==null && in_array($choice,$lines,true) && ($this->accounts->owner($choice)['client']??null)===$s['client']) {
                $s['line']=$choice;
                $s['step']='menu';
                return $this->menu($s);
            }
            return $this->page($s,array_combine($lines,$lines),$t['lines'],true);
        }
        if ($step==='methods' || $step==='service') {
            $s['step']='menu';
            return ['text'=>($step==='methods'?$this->cfg['methods']:('Línea '.($owner['active']?'activa':'inactiva').($owner['blocked']?' · Bloqueo de banda ancha registrado.':'')))."\nEscribí MENÚ para volver."];
        }
        $a=$this->accounts->account($s['client'],$s['line']);
        if ($a['issues'] && !in_array($step,['pdf','history'],true)) {
            $reply=$this->handoff($s,'Revisión · '.$a['issues'][0]);
            $reply['text']="Necesitamos verificar tu cuenta antes de informar un saldo. ".$reply['text'];
            return $reply+['issue'=>true];
        }
        switch ($step) {
            case 'debt':
                if (isset($s['downloads'][$input])) {
                    $id=$s['downloads'][$input];
                    if (!isset($a['pending'][$id])) return ['text'=>'Esta factura ya no figura como pendiente. Escribí MENÚ para actualizar tu consulta.'];
                    return ['pdf'=>$id,'number'=>$a['numbers'][$id],
                        'text'=>"📄 ".self::display($a['pending'][$id])."\n\nPodés elegir otra factura del resumen o escribir MENÚ para volver."];
                }
                $sum=$a['late']+$a['future'];
                $title=$sum?"🧾 Total pendiente: ".BotAccounts::money($sum)."\n\nVencido: ".BotAccounts::money($a['late'])."\nA vencer: ".BotAccounts::money($a['future'])."\n\nDetalle de tu línea":$t['noDebt'];
                $reply=$this->page($s,array_merge(array_values($a['pending']),$a['plans']),$title);
                $s['downloads']=[];
                foreach (array_slice($a['pending'],$s['offset']??0,7,true) as $id=>$label) {
                    $token=bin2hex(random_bytes(16));
                    $s['downloads'][$token]=(string)$id;
                    $reply['files'][]=['ticket'=>$token,'pdf'=>(string)$id,'number'=>$a['numbers'][$id],
                        'line'=>$s['line'],'client'=>$s['client'],'late'=>$a['details'][$id]['late'],'details'=>array_map(self::display(...),array_diff_key($a['details'][$id],['late'=>true]))];
                }
                $planOffset=max(0,($s['offset']??0)-count($a['pending']));
                $reply['planRows']=array_slice($a['planRows'],$planOffset,7-count($reply['files']??[]));
                if (!empty($reply['files']) || $reply['planRows']) {
                    $reply['summary']=['total'=>BotAccounts::money($sum),'late'=>BotAccounts::money($a['late']),
                        'future'=>BotAccounts::money($a['future'])];
                }
                return $reply+['topic'=>'debt','more'=>$s['more'],'line'=>$s['line']];
            case 'plans':
                if ($cmd==='SOLICITAR') return $this->handoff($s,'Solicitud de convenio');
                $reply=$this->page($s,$a['plans'],($a['plans']?'📅 Tus convenios vigentes':$t['noPlan'])."\n\n¿Querés pedir un convenio? Escribí SOLICITAR.");
                $reply['planRows']=array_slice($a['planRows'],$s['offset']??0,7);
                return $reply+['topic'=>'plans','more'=>$s['more']];
            case 'history':
                return $this->page($s,$a['history'],$a['history']?$t['paid']:$t['noPayments']);
            case 'proof':
                if (!isset($a['pending'][$s['invoice']])) return $this->handoff($s,'Revisar factura');
                if (empty($media['id']) || !in_array($media['mime_type']??'',['application/pdf','image/jpeg','image/png'],true))
                    return ['text'=>$t['proof']];
                $invoice=$s['invoice'];
                return $this->handoff($s,"Comprobante · Factura $invoice")+['proof'=>$invoice];
            case 'payment':
            case 'pdf':
                $pdf=$step==='pdf';
                if ($pdf && in_array($cmd,['PENDIENTES','TODAS'],true)) {
                    $s['filter']=$cmd;
                    $s['offset']=0;
                }
                $list=$pdf && ($s['filter']??'')!=='PENDIENTES'?$a['pdf']:$a['pending'];
                if ($pdf && $cmd==='ULTIMA') $choice=array_key_first($a['pdf']);
                if ($pdf && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$cmd)) {
                    $s['filter']=$cmd;
                    $s['offset']=0;
                }
                if ($pdf && isset($s['filter']) && str_contains($s['filter'],'-')) {
                    $list=array_filter($a['pdf'],fn($label)=>str_starts_with($label,$s['filter']));
                }
                if ($choice!==null && isset($list[$choice])) {
                    if ($pdf) {
                        $s['step']='menu';
                        return ['text'=>"📄 ".self::display($list[$choice])."\n\nEscribí MENÚ para volver.",'pdf'=>$choice,'number'=>$a['numbers'][$choice]??'' ];
                    }
                    $s['invoice']=$choice;
                    $s['step']='proof';
                    return ['text'=>"{$list[$choice]}\n".$t['proof']];
                }
                return $this->page($s,$list,$pdf?$t['pdf']:$t['payment'],true);
        }
        return $this->handoff($s,'Consulta general');
    }
}
