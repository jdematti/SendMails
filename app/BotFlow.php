<?php
declare(strict_types=1);

final class BotFlow
{
    public const TYPES=['menu'=>'Menú','buttons'=>'Botones','message'=>'Mensaje','input'=>'Solicitar información',
        'condition'=>'Condición','query'=>'Consultar datos','action'=>'Función del bot','human'=>'Derivar a asesor','end'=>'Finalizar'];
    public const RULES=['debt'=>'Tiene deuda','late'=>'Tiene deuda vencida','plan'=>'Tiene convenio vigente',
        'active'=>'Línea activa','blocked'=>'Banda ancha bloqueada','equals'=>'Respuesta igual a'];
    public const VARS=['nombre','linea','deuda_vencida','deuda_a_vencer','deuda_total','servicio','convenios','respuesta'];
    public const ACTIONS=['debt','pdf','plans','history','methods','payment','service','lines','reconnect','agreement','support','commercial','billing','report'];
    public const TEXTS=[
        'document'=>'🪪 Ingresá el DNI o CUIT del titular, con o sin puntos y guiones.',
        'documentLength'=>'⚠️ Ingresaste {{digitos}} dígitos. El DNI debe tener 7 u 8 y el CUIT debe tener 11. Revisá el número y volvé a intentarlo.',
        'documentFormat'=>'⚠️ Revisá el documento. Ingresá un DNI de 7 u 8 dígitos o un CUIT de 11. Podés usar puntos, espacios y guiones.',
        'cuitCheck'=>'⚠️ El dígito verificador del CUIT no coincide. Revisá los 11 dígitos y volvé a intentarlo.',
        'invalidDocument'=>'🔒 No pudimos autorizar este celular para la consulta. Revisá el número ingresado, escribinos desde el celular registrado o pedí ayuda a un asesor.',
        'searchService'=>'Buscá escribiendo una calle o el número de línea. También podés elegir de la lista.',
        'addresses'=>'📍 Elegí un domicilio para ver sus servicios.', 'openAddresses'=>'Ver domicilios',
        'openServices'=>'Mis servicios','noService'=>'No hay coincidencias. Probá con otra calle o línea.',
        'summary'=>"🧾 *Resumen de tu cuenta*\nLínea {{linea}}\n\n🔴 Vencido: {{deuda_vencida}}\n🟡 A vencer: {{deuda_a_vencer}}\n\n*Total pendiente: {{deuda_total}}*",
        'invoice'=>"📄 *Factura {{factura}}*\nEmisión: {{emision}}\nVencimiento: {{vencimiento}}\n{{estado}}\n\n*Importe: {{importe}}*",
        'plan'=>'🤝 *Convenio {{convenio}}*','quota'=>"{{estado}} *Cuota {{cuota}}*\nVto. {{vencimiento}} · {{importe}}",
        'balance'=>'💰 *Saldo pendiente: {{saldo}}*','download'=>'Descargar PDF','back'=>'Menú','more'=>'Más',
        'continue'=>'Continuar','lines'=>'📍 ¿Qué servicio querés consultar?','paid'=>'✅ Tus facturas pagadas',
        'noPayments'=>'Todavía no hay pagos registrados para esta línea.',
        'noDebt'=>'✅ Sin importes pendientes en tus facturas autorizadas y convenios vigentes.',
        'noPlan'=>'No tenés convenios vigentes para esta línea.',
        'proof'=>'Adjuntá el comprobante en PDF, JPG o PNG.','payment'=>'Elegí la factura que pagaste',
        'pdf'=>"📄 Tus facturas\nElegí por número de opción o escribí ÚLTIMA, PENDIENTES o TODAS. También podés buscar por mes (AAAA-MM).",
        'request'=>'Solicitar convenio','open'=>'Ver opciones','close'=>'Finalizamos la atención. ¡Gracias por escribirnos! 👋'];
    public const FIELDS=['documentLength'=>['digitos'],'summary'=>['linea','deuda_vencida','deuda_a_vencer','deuda_total'],
        'invoice'=>['factura','emision','vencimiento','estado','importe'],'plan'=>['convenio'],
        'quota'=>['estado','cuota','vencimiento','importe'],'balance'=>['saldo']];
    public static function legacy(array $cfg):bool
    {
        return ($cfg['menuVersion']??null)===1 || (!isset($cfg['menuVersion']) && $cfg['order']!=='1234567890');
    }

    public static function initial(array $cfg): array
    {
        $nodes=['root'=>['name'=>'Menú principal','type'=>'menu','text'=>"📱 Línea {{linea}}\n¿Qué querés consultar hoy?",'links'=>[]]];
        $legacy=self::legacy($cfg);
        $labels=$legacy?WhatsAppBot::LEGACY:WhatsAppBot::MENU;
        if (!$legacy) {
            $nodes['root']['text'].="\nPodés escribir tu consulta o TERCERO para ayudar a otra persona.";
            if (str_contains($cfg['order'],'1')) $nodes['root']['text'].="\nFACTURAS para buscar un PDF.";
            if (str_contains($cfg['order'],'2')) $nodes['root']['text'].="\nHISTORIAL para ver pagos.";
        }
        foreach(str_split($cfg['order']) as $key) {
            $id='n'.$key;
            $nodes['root']['links'][]=['key'=>$key,'to'=>$id];
            $nodes[$id]=['name'=>$labels[$key],'type'=>match($key){'9'=>'human','0'=>'end',default=>'action'},
                'action'=>($legacy?self::ACTIONS[(int)$key-1]??'debt':WhatsAppBot::ROUTES[$key]??'debt'),'text'=>''];
        }
        return ['nodes'=>$nodes,'texts'=>self::TEXTS];
    }

    public static function label(array $n):string { return trim(($n['icon']??'').' '.$n['name']); }
    public static function format(string $text,array $values):string
    {
        return preg_replace_callback('/{{(\w+)}}/',static fn($m)=>(string)($values[$m[1]]??''),$text);
    }
    private static function checkText(string $text,array $allowed,int $max,string $where):void
    {
        $rest=str_replace(array_map(fn($v)=>'{{'.$v.'}}',$allowed),'',$text);
        if (strpbrk($rest,'{}')!==false || mb_strlen($text)>$max)
            throw new DomainException("$where · Variable desconocida o texto demasiado largo (máximo $max).");
    }
    public static function validate(array $flow,bool $strict=true):void
    {
        $nodes=$flow['nodes']??null;
        if (!is_array($nodes) || count($nodes)>80 || ($nodes['root']['type']??'')!=='menu' || !($nodes['root']['active']??true))
            throw new DomainException('Se necesita un menú principal activo y hasta 80 bloques.');
        if (!is_array($flow['texts']??null)) throw new DomainException('Faltan los mensajes.');
        foreach ($flow['texts'] as $key=>$value) {
            if (!isset(self::TEXTS[$key]) || !is_string($value) || !trim($value)) throw new DomainException('Revisá los textos del bot.');
            if (!$strict) continue;
            self::checkText($value,self::FIELDS[$key]??[],isset(self::FIELDS[$key])?($key==='quota'?85:300):(in_array($key,['download','back','more','request','open','continue','openServices','openAddresses'],true)?20:400),$key);
            foreach (self::FIELDS[$key]??[] as $field)
                if (!str_contains($value,'{{'.$field.'}}')) throw new DomainException("$key · Falta {{$field}}.");
        }
        foreach ($nodes as $id=>$n) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D',(string)$id) || !is_array($n) || !isset(self::TYPES[$n['type']??'']))
                throw new DomainException('Tipo o identificador de bloque inválido.');
            foreach (['name','icon','text','next','otherwise','action','rule','value','key','query'] as $k)
                if (isset($n[$k]) && !is_string($n[$k])) throw new DomainException('Campo inválido.');
            if (!is_array($n['links']??[]) || count($n['links']??[])>10 || !is_bool($n['active']??true))
                throw new DomainException('Revisá las opciones de los bloques.');
            foreach ($n['links']??[] as $link)
                if (!is_array($link) || !is_string($link['to']??null) || !is_string($link['key']??null)) throw new DomainException('Opción inválida.');
            if (!array_is_list($n['links']??[]) || !is_int($n['x']??0) || !is_int($n['y']??0) || abs($n['x']??0)>30000 || abs($n['y']??0)>30000)
                throw new DomainException('Posición o conexiones inválidas.');
            if (!isset($n['name']) || mb_strlen($n['name'])>80 || mb_strlen($n['text']??'')>800) throw new DomainException('Nombre o mensaje inválido.');
        }
        if (!$strict) return;
        // Rechazar ciclos que nunca esperan una respuesta del usuario.
        foreach ($nodes as $start=>$node) {
            if (!($node['active']??true)) continue;
            if (!in_array($node['type'],['query','condition'],true)) continue;
            foreach (['next','otherwise'] as $port) {
                if ($port==='otherwise' && $node['type']==='query') continue;
                if (!isset($nodes[$node[$port]??''])) throw new DomainException('Completá los destinos de '.$node['name'].'.');
            }
        }
        $variables=self::VARS;
        foreach ($nodes as $node) if ($node['type']==='input' && ($node['active']??true)) $variables[]='dato_'.($node['key']??'');
        foreach (['download','request'] as $button) {
            $group=array_intersect_key(($flow['texts']+self::TEXTS),array_flip([$button,'more','back']));
            if (count(array_unique($group))!==3) throw new DomainException('Los botones de una respuesta deben tener títulos distintos.');
        }
        $done=[];$visiting=[];
        $auto=function($id) use(&$auto,&$done,&$visiting,$nodes) {
            if (isset($visiting[$id])) throw new DomainException('Hay un ciclo automático. Agregá una pregunta o un menú.');
            $node=$nodes[$id];
            if (isset($done[$id]) || !($node['active']??true) || !in_array($node['type'],['query','condition'],true)) return;
            $visiting[$id]=true;
            $auto($node['next']);
            if ($node['type']==='condition') $auto($node['otherwise']);
            unset($visiting[$id]);
            $done[$id]=true;
        };
        foreach (array_keys($nodes) as $id) $auto($id);
        $seen=[];
        $walk=function(string $id) use(&$walk,&$seen,$nodes,$variables) {
            if (isset($seen[$id])) return;
            $n=$nodes[$id]??null;
            if (!$n || !($n['active']??true)) throw new DomainException('Hay una conexión vacía o inactiva.');
            $name=$n['name'];$type=$n['type'];$text=$n['text']??'';
            if (!trim($name) || (in_array($type,['menu','buttons','message','input'],true) && !trim($text)))
                throw new DomainException("Completá nombre y mensaje en $id.");
            self::checkText($text,$variables,700,$name);
            $seen[$id]=true;
            if (in_array($type,['menu','buttons'],true)) {
                $keys=[];$titles=[];
                foreach ($n['links']??[] as $edge) {
                    $to=$edge['to'];$key=$edge['key'];$dest=$nodes[$to]??null;
                    if ($dest && !($dest['active']??true)) continue;
                    if (!$dest || !preg_match('/^[0-9]$/D',$key) || isset($keys[$key]) ||
                        ($key==='9' && $dest['type']!=='human') || ($key==='0' && $dest['type']!=='end'))
                        throw new DomainException("$name · Revisá destinos y números. 9 es asesor y 0 es salir.");
                    $title=self::label($dest);
                    if (isset($titles[$title]) || mb_strlen($title)>($type==='buttons'?20:21))
                        throw new DomainException("$name · Título repetido o muy largo: $title.");
                    $keys[$key]=$titles[$title]=true;
                    $walk($to);
                }
                if (!$keys || ($type==='buttons' && count($keys)>3) || ($id==='root' && !isset($keys[9],$keys[0])))
                    throw new DomainException("$name · Revisá las opciones activas. Máximo 3 botones y el inicio requiere 9 y 0.");
            } elseif ($type==='action') {
                if (!in_array($n['action']??'',self::ACTIONS,true)) throw new DomainException("$name · Función inválida.");
            } elseif ($type==='condition' || $type==='query') {

                if ($type==='condition') {
                    if (!isset(self::RULES[$n['rule']??'']) || ($n['rule']==='equals' && !trim($n['value']??''))) throw new DomainException("$name · Completá la condición.");
                    $walk($n['otherwise']??'');
                }
                $walk($n['next']??'');

            } elseif ($type==='input' || $type==='message') {
                if ($type==='input' && !preg_match('/^[a-z][a-z0-9_]{0,25}$/D',$n['key']??'')) throw new DomainException("$name · Indicá un nombre de campo válido.");
                $walk($n['next']??'');
            }
        };
        $walk('root');
        foreach ($nodes as $id=>$n) if (($n['active']??true) && !isset($seen[$id])) throw new DomainException("Bloque sin conectar: ".$n['name']);
    }
}
