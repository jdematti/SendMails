<?php
declare(strict_types=1);

class BotAccounts
{
    public function __construct(protected int $branch) {}

    private function rows(string $sql, array $args): array
    {
        $st = BranchRepository::pdo($this->branch)->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function owner(string $line): ?array
    {
        $rows = $this->rows("SELECT TOP 2 RTRIM(c.OId) client, RTRIM(COALESCE(NULLIF(c.Empresa,''),c.Apellidos,'')) customer, RTRIM(c.TelMovil) mobile,
            c.DNI dni, c.CUIT cuit, l.Activo active, l.BloqueadoBA blocked
            FROM Lineas l JOIN Clientes c ON c.OId COLLATE Modern_Spanish_CI_AS=l.Oid_Cliente COLLATE Modern_Spanish_CI_AS
            WHERE l.SNB_asignado=?", [$line]);
        return count($rows)===1 && trim($rows[0]['client'])!=='' ? $rows[0] : null;
    }

    public function services(string $field,string $value): array
    {
        $column=match($field){'dni'=>'c.DNI','cuit'=>'c.CUIT','client'=>'c.OId'};
        $key=$field==='client'?$column:"REPLACE(REPLACE(REPLACE($column,'.',''),'-',''),' ','')";
        return $this->rows("SELECT RTRIM(c.OId) client,RTRIM(c.TelMovil) mobile,RTRIM(l.SNB_asignado) line,
            l.Calle street,l.Nro number,l.Piso floorNo,l.Departamento unit,l.Localidad city,
            l.ServicioTE te,l.ServicioBA ba
            FROM Lineas l JOIN Clientes c ON c.OId COLLATE Modern_Spanish_CI_AS=l.Oid_Cliente COLLATE Modern_Spanish_CI_AS
            WHERE l.Activo=1 AND $key=? ORDER BY l.Calle,l.Nro,l.SNB_asignado",[$value]);
    }

    public function canDownload(string $client,string $line,string $invoice): bool
    {
        if (!ctype_digit($invoice) || ($this->owner($line)['client']??null)!==$client) return false;
        return (bool)$this->rows("SELECT TOP 1 Id FROM FacturasTel
            WHERE IdCliente=? AND SNB=? AND Id=? AND Autorizada=1 AND Estado IN ('I','C','P')",
            [$client,$line,$invoice]);
    }

    public function account(string $client, string $line): array
    {
        $args = [$client,$line];
        $invoices = $this->rows("SELECT Id id, RTRIM(Estado) status, Autorizada authorized,
            CONVERT(char(10),FEmision,23) issued, RTRIM(NroLegal) number,
            CONVERT(char(10),V1_FechaVto,23) due, CONVERT(char(10),V2_FechaVto,23) second,
            V1_M_Final firstAmount,V2_M_Final secondAmount,CONVERT(char(10),FPago,23) paid
            FROM FacturasTel WHERE IdCliente=? AND SNB=? AND Estado IN ('I','C','P')
            ORDER BY FEmision DESC,Id DESC",$args);
        $plans = $this->rows("SELECT c.IdCnvP id,c.Estado status,c.NCuotas expected,c.NFacts originals,
            c.StrFacts ids,q.NCuota n,q.Estado state,q.Monto amount,q.FactsAfectadas affected,
            CONVERT(char(10),q.Vencimiento,23) due,CONVERT(char(10),q.FPago,23) paid
            FROM GMS_Convenios c LEFT JOIN GMS_CuotasCnvP q ON q.IdCnvP=c.IdCnvP
            WHERE c.IdCliente=? AND c.SNB=? AND c.Estado IN (1,2,3,4) ORDER BY c.IdCnvP DESC,q.NCuota",$args);
        return self::balance($invoices,$plans,date('Y-m-d'));
    }

    private static function references(array $rows): array
    {
        $refs=[];
        foreach ($rows as $q) {
            foreach (explode(',',(string)$q['affected']) as $ref) {
                if (ctype_digit(trim($ref))) $refs[(int)$ref]=true;
            }
        }
        // StrFacts puede estar truncado. Preferir el detalle completo de las cuotas.
        if (count($refs)!==(int)$rows[0]['originals']) {
            foreach (explode(',',(string)$rows[0]['ids']) as $ref) {
                if (ctype_digit(trim($ref))) $refs[(int)$ref]=true;
            }
        }
        return $refs;
    }

    public static function balance(array $invoices,array $plans,string $today): array
    {
        $out=['pdf'=>[], 'numbers'=>[], 'pending'=>[], 'history'=>[], 'plans'=>[], 'planRows'=>[], 'issues'=>[], 'late'=>0,'future'=>0];
        $covered=$groups=$known=$settled=$uncertain=[];
        foreach ($invoices as $f) $known[$f['id']]=trim($f['status']);
        foreach ($plans as $q) $groups[$q['id']][]=$q;
        foreach ($groups as $id=>$rows) {
            $head=$rows[0];
            $refs=self::references($rows);
            $numbers=[];
            if (in_array((int)$head['status'],[3,4],true)) {
                // Un cierre solo resuelve C si están todas las cuotas pagadas y las referencias son completas.
                $paid=(int)$head['status']===3 && count($rows)===(int)$head['expected'];
                foreach ($rows as $q) {
                    $n=(int)$q['n'];
                    if ($n<1 || $n>(int)$head['expected'] || isset($numbers[$n]) || trim((string)$q['state'])!=='P')
                        $paid=false;
                    $numbers[$n]=true;
                }
                foreach ($refs as $ref=>$_) {
                    if ($paid && count($refs)===(int)$head['originals'] && !isset($settled[$ref]))
                        $settled[$ref]=true;
                    else $uncertain[$ref]=true;
                }
                continue;
            }
            if ((int)$head['status']!==2) {
                $out['issues'][]="Convenio $id generado sin confirmar";
                continue;
            }
            $amountDue=0;
            foreach ($rows as $q) {
                $state=trim((string)$q['state']);
                $n=(int)$q['n'];
                if ($n<1 || $n>(int)$head['expected'] || isset($numbers[$n]) || !in_array($state,['P','I'],true)) {
                    $out['issues'][]="Cuotas inconsistentes en $id";
                    continue;
                }
                $numbers[$n]=true;
                $value=(int)round((float)$q['amount']*100);
                if ($value<=0 || !$q['due']) {
                    $out['issues'][]="Monto o fecha inválidos en $id";
                    continue;
                }
                $label=$state==='P'?'Pagada':($q['due']<$today?'Vencida':'Pendiente');
                $out['planRows'][]=['id'=>$id,'quota'=>$n.'/'.$head['expected'],'status'=>$label,
                    'due'=>date('d/m/Y',strtotime($q['due'])),'amount'=>self::money($value)];
                $out['plans'][]="Convenio $id · Cuota $n/{$head['expected']} · $label · {$q['due']} · ".self::money($value);
                if ($state==='I') {
                    $out[$q['due']<$today?'late':'future']+=$value;
                    $amountDue+=$value;
                }
            }
            if (!$refs || count($refs)!==(int)$head['originals'] || count($numbers)!==(int)$head['expected'])
                $out['issues'][]="Detalle incompleto en $id";
            foreach ($refs as $ref=>$_) {
                if (isset($covered[$ref]) || !isset($known[$ref]) || $known[$ref]==='I')
                    $out['issues'][]="Revisar factura $ref del convenio $id";
                $covered[$ref]=true;
            }
            $out['planRows'][]=['id'=>$id,'balance'=>self::money($amountDue)];
            $out['plans'][]="Convenio $id · Saldo ".self::money($amountDue);
        }
        foreach ($invoices as $f) {
            $id=$f['id'];
            $state=trim($f['status']);
            if (!$f['authorized']) continue;
            if ($state==='C' && !isset($covered[$id]) && (!isset($settled[$id]) || isset($uncertain[$id])))
                $out['issues'][]="Factura $id sin convenio confirmado";
            $label="{$f['issued']} · Factura {$f['number']}";
            $out['pdf'][$id]=$label;
            $out['numbers'][$id]=trim((string)$f['number']);
            if ($state==='P') {
                $paid=in_array($f['paid'],[null,'','1900-01-01','2100-01-01'],true)?'Fecha no informada':$f['paid'];
                $out['paidInvoices'][]=['number'=>$f['number'],'issued'=>$f['issued']];
                $out['history'][]="$paid · Factura {$f['number']} pagada";
            }
            if ($state!=='I' || isset($covered[$id])) continue;
            $late=$f['due']<$today;
            $amount=(int)round((float)($late?$f['secondAmount']:$f['firstAmount'])*100);
            if ($amount<=0 || !$f['due'] || ($late && !$f['second'])) {
                $out['issues'][]="Importe o fecha inválidos en $id";
                continue;
            }
            $out[$late?'late':'future']+=$amount;
            $out['details'][$id]=['late'=>$late,'issued'=>$f['issued'],'due'=>$late?$f['second']:$f['due'],'amount'=>self::money($amount)];
            $out['pending'][$id]=$label.' · Vto. '.($late?$f['second']:$f['due']).' · '.self::money($amount);
        }
        rsort($out['history']);
        return $out;
    }

    public static function money(int $cents): string
    {
        return '$'.number_format($cents/100,2,',','.');
    }
}

final class BotDemo extends BotAccounts
{
    public function owner(string $line): ?array
    {
        if (in_array($line,['123456','654321'],true)) $client='demo';
        elseif ($line==='456789') $client='single';
        elseif (ctype_digit($line) && (int)$line>=700001 && (int)$line<=700154) $client='large';
        else return null;
        return ['client'=>$client,'customer'=>'Alex','mobile'=>'5491112345678','active'=>1,'blocked'=>0,
            'dni'=>match($client){'demo'=>'30123456','single'=>'28456789',default=>''},'cuit'=>$client==='large'?'30712345671':''];
    }

    public function services(string $field,string $value): array
    {
        $rows=[];
        foreach (array_merge(['123456','654321','456789'],range(700001,700154)) as $i=>$line) {
            $line=(string)$line;
            $o=$this->owner($line);
            if ($o[$field]!==$value) continue;
            if ($i>=3) $i=intdiv($i-3,4);
            $rows[]=$o+['line'=>$line,'street'=>['San Martín','Belgrano','Rivadavia'][$i%3],
                'number'=>123+$i,'city'=>'Olavarría','te'=>$i%2,'ba'=>1];
        }
        return $rows;
    }

    public function account(string $client,string $line): array
    {
        $f=['issued'=>'2026-10-01','number'=>'0001','authorized'=>1,'due'=>'2026-10-10','second'=>'2026-10-20','firstAmount'=>100,'secondAmount'=>110,'paid'=>'2026-10-06'];
        return self::balance($line==='123456'?[['id'=>1,'status'=>'I']+$f,['id'=>2,'status'=>'C','number'=>'0002']+$f,['id'=>3,'status'=>'P','number'=>'0003']+$f]:[],
            $line==='123456'?[['id'=>7,'status'=>2,'expected'=>1,'originals'=>1,'ids'=>'2','affected'=>'2','n'=>1,'state'=>'I','amount'=>85,'due'=>'2026-12-20']]:[],'2026-12-16');
    }
}
