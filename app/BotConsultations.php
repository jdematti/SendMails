<?php
declare(strict_types=1);

trait BotConsultations
{
    private function intent(string $text): ?string
    {
        return match (true) {
            (bool)preg_match('/\b(RECONEXION|RECONECT\w*|RESTABLEC\w*|REHABILIT\w*|CORTAD[OA]|ME CORTARON)\b|PAGUE.*(SIN |NO TENGO|NO ANDA)|SIN (INTERNET|SERVICIO).*PAGUE/u',$text) => 'reconnect',
            (bool)preg_match('/\b(SIN (INTERNET|WIFI|SERVICIO|SEÑAL|TONO)|NO (TENGO|ANDA|FUNCIONA) (INTERNET|WIFI|SERVICIO|SEÑAL)|TECNICO|SOPORTE|MALA SEÑAL|SE CORTA|CONTRASEÑA|INTERNET LENTO)\b/u',$text) => 'support',
            (bool)preg_match('/\b(BAJA|CONTRATAR|COBERTURA|MUDANZA|INSTALACION|CAMBI(AR|O) DE (PLAN|DOMICILIO)|ALTA DE SERVICIO)\b/u',$text) => 'commercial',
            (bool)preg_match('/\b(PAGUE|PAGAMOS|YA ABONE|YA TRANSFERI|COMPROBANTE|INFORMAR (UN )?PAGO|PAGO REALIZADO)\b/u',$text) && !preg_match('/\bNO (PAGUE|PAGAMOS)\b/',$text) => 'payment',
            (bool)preg_match('/\b(QR|ALIAS|CBU|CVU|COMO (PUEDO )?(PAGAR|ABONAR|PAGO)|DONDE (PAGO|ABONO|PAGAR)|MEDIOS? DE PAGO|LINK (DE|PARA) PAG\w*)\b/u',$text) => 'methods',
            (bool)preg_match('/\b(CONVENIO|CUOTAS|PLAN DE PAGO|PRORROGA|FECHA DE PAGO|PROMESA|MAÑANA (PAGO|ABONO)|PAGO EL|VIERNES PAGO)\b/u',$text) => 'agreement',
            (bool)preg_match('/\b(HISTORIAL|PAGOS REGISTRADOS)\b/',$text) => 'history',
            (bool)preg_match('/\b(DEUDA|DEBO|ADEUDO|IMPAGAS?|VENCIDAS?|SALDO|CUANTO|VENCIMIENTO)\b/',$text) => 'debt',
            (bool)preg_match('/\b(BOLETAS?|FACTURAS?|PDF)\b/',$text) => 'pdf',
            default => null
        };
    }

    // Solo tomar atajos hacia funciones visibles del inicio, sin saltar condiciones del constructor.
    private function route(string $action): ?string
    {
        $actions=match($action) {
            'debt'=>['debt','billing'],
            'payment'=>['payment','report'],
            default=>[$action]
        };
        $nodes=$this->cfg['flow']['nodes'];
        foreach ($nodes['root']['links'] as $link) {
            $n=$nodes[$link['to']];
            if ($n['type']==='action' && ($n['active']??true) && in_array($n['action'],$actions,true)) return $link['to'];
        }
        return null;
    }

    private function consult(array &$s,string $input,array $media):array
    {
        $step=$s['step']??'start';
        if ($step==='human') return [];
        $cmd=self::searchKey($input);
        if (in_array($cmd,['SALIR','0'],true) || ($cmd==='ASESOR' && $step!=='third')) return $this->respond($s,$input,[]);
        $context=trim($cmd.' '.self::searchKey((string)($media['caption']??'')));
        if (preg_match('/\b(TERCERO|OTRA PERSONA|OTRO CLIENTE|UN (VECINO|AMIGO|PARIENTE|FAMILIAR)|UNA (VECINA|AMIGA)|NO SOY [A-Z]+|MI (SUEGR[AO]|PAREJA|PRIM[AO]|CUÑAD[AO])|NO SOY (EL |LA )?TITULAR|A NOMBRE DE (OTR[OA]|MI )|MI (MAMA|PAPA|MADRE|PADRE|HIJ[AO]|VECIN[AO]|AMIG[AO]|ABUEL[AO]|HERMAN[AO]|ESPOS[AO]|TIA|TIO)|SOY (LA |EL |SU )?(HIJ[AO]|VECIN[AO]|AMIG[AO]|FAMILIAR|SOBRIN[AO]|NIET[AO]))\b/u',$context)) {
            $s=['step'=>'third'];
            return ['text'=>'Para cuidar la privacidad del titular, no compartimos datos de su cuenta por este chat sin validar la autorización. No envíes documentos. Podés ver cómo pagar o pedir que un asesor revise la autorización.',
                'buttons'=>['ORIENTACION'=>'Cómo pagar','AUTORIZACION'=>'Pedir revisión','PROPIA'=>'Mi propia cuenta']];
        }
        if ($step==='payOptions' && empty($s['verified'])) {
            if ($cmd==='QR') return $this->handoff($s,'Solicitud de QR · validar titularidad');
            $s=[];
            return $this->consult($s,$cmd==='MENU'?'':$input,$media);
        }
        if ($step==='third') {
            if ($cmd==='PROPIA') {
                $s=[];
                return $this->respond($s,'',[]);
            }
            if ($cmd==='ORIENTACION' || $this->intent($cmd)==='methods')
                return ['text'=>$this->cfg['methods']?:'Pedí ayuda a un asesor para conocer los medios de pago.',
                    'buttons'=>['AUTORIZACION'=>'Pedir revisión','PROPIA'=>'Mi propia cuenta']];
            return $this->handoff($s,'Tercero · validar autorización antes de informar');
        }
        if ($cmd==='9' && $step==='confirmFile') return $this->handoff($s,'Solicitud de atención');
        if ($step==='confirmFile') {
            if (in_array($cmd,['NO','MENU','VOLVER'],true)) {
                unset($s['candidate']);
                $s['step']=$s['resume'];
                unset($s['resume']);
                if ($s['step']==='selector') return $this->respond($s,'TODOS',[]);
                if (empty($s['verified'])) $s=[];
                return $this->respond($s,isset($s['verified'])?'MENU':'',[]);
            }
            if (in_array($cmd,['SI','CONFIRMAR'],true)) {
                $s['attachment']=$s['candidate'];
                $step=$s['step']=$s['resume'];
                unset($s['candidate'],$s['resume']);
                $input=$cmd='YA PAGUE';
            } elseif (empty($media['id'])) return $this->fileQuestion();
        }
        if ($step!=='proof' && !empty($media['id']) && in_array($media['mime_type']??'',['application/pdf','image/jpeg','image/png'],true)
            && $this->route('payment')!==null) {
            unset($s['attachment'],$s['intent']);
            $s['resume']??=$step;
            $s['candidate']=isset($media['job'])?'Adjunto #'.(int)$media['job']:'Adjunto del chat';
            $s['step']='confirmFile';
            return $this->fileQuestion();
        }
        if (in_array($cmd,['MENU','VOLVER'],true)) {
            unset($s['intent'],$s['attachment']);
            if ($step==='line') return ['text'=>$this->cfg['flow']['texts']['document']??BotFlow::TEXTS['document']];
        }
        $free=in_array($step,['start','line','menu','debt','history','pdf','payment','service'],true)
            || ($step==='flow' && $s['node']==='root');
        if ($free && preg_match('/\b(ASESOR|OPERADOR|HABLAR CON ALGUIEN)\b/',$cmd))
            return $this->handoff($s,'Solicitud de atención');
        $action=$free?$this->intent($cmd):null;
        if ($action==='commercial' && empty($s['verified']) && $this->route('commercial'))
            return $this->handoff($s,'Consulta comercial · sin validar titularidad');
        if ($action==='methods' && empty($s['verified']) && $this->route('methods')) {
            $s=[];
            return $this->methods($s);
        }
        if (isset($s['attachment']) && $cmd==='YA PAGUE') $action='payment';
        if ($action && ($this->route($action) || $this->secondary($action))) {
            $s['intent']=$action;
            if ($action!=='payment') unset($s['attachment']);
            $input=empty($s['verified'])?'':'MENU';
            if ($step==='selector') return $this->respond($s,'TODOS',[]);
            if ($step==='line') return ['text'=>$this->cfg['flow']['texts']['document']??BotFlow::TEXTS['document']];
        }
        $pending=array_intersect_key($s,array_flip(['intent','attachment']));
        $result=$this->respond($s,$input,$media);
        if (!$s || $s['step']==='human') return $result;
        $s+=$pending;
        if (isset($s['verified'],$s['intent']) && $s['step']==='flow' && $s['node']==='root') {
            $target=$s['intent'];
            unset($s['intent']);
            if ($id=$this->route($target)) return $this->enterFlow($s,$id);
            if ($this->secondary($target)) {
                $s['step']=$target;
                return $this->respond($s,'',[]);
            }
        }
        return $result;
    }

    private function secondary(string $action):bool
    {
        return ($action==='pdf' && $this->route('billing')) || ($action==='history' && $this->route('report'));
    }

    private function fileQuestion():array
    {
        return ['text'=>'¿Querés informar un pago con el último archivo que enviaste?',
            'buttons'=>['CONFIRMAR'=>'Sí, es un pago','NO'=>'No','ASESOR'=>'Hablar con un asesor']];
    }

    private function methods(array &$s):array
    {
        $s['step']='payOptions';
        return ['text'=>$this->cfg['methods']?:'Podés solicitar los datos de pago a un asesor.',
            'buttons'=>['QR'=>'Solicitar QR','MENÚ'=>'Volver al menú']];
    }

    private function specialAction(array &$s,string $cmd,array $owner):?array
    {
        switch ($s['step']) {
            case 'payOptions':
                if ($cmd==='QR') return $this->handoff($s,'Solicitud de QR de pago');
                return $this->methods($s);
            case 'agreement':
                if ($cmd==='FECHA') {
                    $s['step']='promise';
                    return ['text'=>'¿Qué día podrías pagar? Un asesor revisará la fecha. Esto no modifica los vencimientos.'];
                }
                if ($cmd==='CONVENIOS') {
                    $s['step']='plans';
                    return $this->builtin($s,'',[],$owner);
                }
                return ['text'=>'¿Querés informar una fecha de pago o consultar un convenio?',
                    'buttons'=>['FECHA'=>'Informar fecha','CONVENIOS'=>'Convenios','MENÚ'=>'Volver al menú']];
            case 'promise':
                if ($cmd==='') return ['text'=>'Escribí la fecha de pago propuesta.'];
                return $this->handoff($s,'Fecha propuesta · revisar mensaje del cliente');
            case 'support':
                return $this->handoff($s,'Soporte técnico');
            case 'commercial':
                return $this->handoff($s,'Altas, cambios o baja');
        }
        return null;
    }

    private function reconnect(array &$s,array $owner,array $account):array
    {
        $status=!$owner['active']?'inactiva':($owner['blocked']?'con bloqueo registrado':'activa sin bloqueo registrado');
        $late=$account['late']>0?'Saldo vencido '.BotAccounts::money($account['late']):'Sin saldo vencido';
        $payment=$account['history']?'Pago registrado · '.self::display($account['history'][0]):'Sin facturas pagadas en el historial consultado';
        $paidQuotas=count(array_filter($account['planRows'],static fn($row)=>($row['status']??'')==='Pagada'));
        if ($paidQuotas) $payment.=" · Cuotas pagadas de convenios vigentes: $paidQuotas";
        $reason=match(true) {
            !$owner['active']=>'Revisar línea inactiva',
            $account['late']>0=>'Verificar deuda y acreditación',
            (bool)$owner['blocked']=>'Revisar desbloqueo sin deuda vencida',
            default=>'Soporte técnico sin bloqueo registrado'
        };
        $reply=$this->handoff($s,"Reconexión · $reason · $status · $late · $payment");
        $reply['text']="Línea $status.\n$late.\n$payment.\nUn asesor debe verificar la conexión y la aplicación del pago. ".$reply['text'];
        return $reply;
    }
}
