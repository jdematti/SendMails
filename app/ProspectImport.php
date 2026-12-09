<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

final class ProspectImport
{
    public const MAX_ROWS=5000;
    public static function read(string $path,string $name): array
    {
        if(!is_file($path) || !filesize($path) || filesize($path)>5*1024*1024) throw new InvalidArgumentException('El archivo debe tener contenido y pesar hasta 5 MB.');
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION)); $rows=[];
        if($ext==='csv') {
            $contents=file_get_contents($path);
            if(!mb_check_encoding($contents,'UTF-8')) $contents=mb_convert_encoding($contents,'UTF-8','Windows-1252');
            $stream=fopen('php://temp','w+'); fwrite($stream,$contents); rewind($stream);
            $line=fgets($stream); $separator=','; $best=0;
            foreach([',',';',"\t"] as $candidate) { $count=count(str_getcsv((string)$line,$candidate,'"','')); if($count>$best) { $separator=$candidate; $best=$count; } }
            rewind($stream);
            while(($row=fgetcsv($stream,0,$separator,'"',''))!==false) { $rows[]=$row; if(count($rows)>self::MAX_ROWS+1) { fclose($stream); throw new InvalidArgumentException('Máximo 5.000 filas por archivo.'); } }
            fclose($stream);
        } elseif(in_array($ext,['xlsx','xls'],true)) {
            if($ext==='xlsx') {
                $zip=new ZipArchive(); if($zip->open($path)!==true) throw new InvalidArgumentException('Archivo Excel inválido.');
                $size=0; for($i=0;$i<$zip->numFiles;$i++) $size+=(int)$zip->statIndex($i)['size'];
                $tooLarge=$zip->numFiles>2000 || $size>25*1024*1024; $zip->close();
                if($tooLarge) throw new InvalidArgumentException('El contenido del Excel supera el límite permitido.');
            }
            $reader=IOFactory::createReader($ext==='xlsx'?'Xlsx':'Xls');
            if(!$reader->canRead($path)) throw new InvalidArgumentException('El contenido no corresponde al formato Excel indicado.');
            $info=$reader->listWorksheetInfo($path); $first=$info[0]??null;
            if(!$first || $first['totalRows']>self::MAX_ROWS+1 || $first['totalColumns']>52) throw new InvalidArgumentException('Excel: máximo 5.000 filas de datos y 52 columnas en la primera hoja.');
            $reader->setReadDataOnly(true); $reader->setReadEmptyCells(false); $reader->setLoadSheetsOnly($first['worksheetName']);
            $book=$reader->load($path);
            try {
                $sheet=$book->getSheet(0);
                for($r=1;$r<=$first['totalRows'];$r++) {
                    $row=[];
                    for($c=1;$c<=$first['totalColumns'];$c++) {
                        $cell=$sheet->getCell([$c,$r]);
                        if($cell->getDataType()===DataType::TYPE_FORMULA) { $row[]=['error'=>'No se admiten fórmulas en los contactos. Usá valores de texto.']; continue; }
                        $value=$cell->getValue(); $row[]=is_float($value)?sprintf('%.0f',$value):$value;
                    }
                    $rows[]=$row;
                }
            } finally { $book->disconnectWorksheets(); }
        } else throw new InvalidArgumentException('Usá CSV, XLSX o XLS.');
        if(count($rows)<2) throw new InvalidArgumentException('Incluí encabezados y al menos una fila de datos.');
        return $rows;
    }
    private static function header(string $name): string
    {
        $name=preg_replace('/^\xEF\xBB\xBF/','',$name);
        return preg_replace('/[^a-z0-9]/','',strtolower(iconv('UTF-8','ASCII//TRANSLIT',trim($name))));
    }
    public static function flag($value): int
    {
        $v=self::header((string)$value);
        if(in_array($v,['1','si','yes','true'],true)) return 1;
        if(in_array($v,['','0','no','false'],true)) return 0;
        throw new InvalidArgumentException('Autorización inválida: usá sí/no o 1/0.');
    }
    public static function preview(array $rows,array $defaults=[]): array
    {
        Auth::requirePermission('prospects.import'); $branch=ProspectRepository::branch();
        $aliases=['nombre'=>'name','name'=>'name','razonsocial'=>'name','email'=>'email','mail'=>'email','telefono'=>'phone','celular'=>'phone','whatsapp'=>'phone','phone'=>'phone','etiquetas'=>'tags','tags'=>'tags','origen'=>'origin','origin'=>'origin','observaciones'=>'notes','notas'=>'notes','notes'=>'notes','autorizaemail'=>'allow_email','autorizaremail'=>'allow_email','allowemail'=>'allow_email','autorizawhatsapp'=>'allow_whatsapp','allowwhatsapp'=>'allow_whatsapp'];
        $columns=[]; foreach(array_shift($rows) as $i=>$header) {
            if(!is_scalar($header) && $header!==null) throw new InvalidArgumentException('Encabezado inválido.');
            $key=$aliases[self::header((string)$header)]??null;
            if($key) { if(in_array($key,$columns,true)) throw new InvalidArgumentException('Hay columnas repetidas: '.$key); $columns[$i]=$key; }
        }
        if(!in_array('phone',$columns,true) && !in_array('email',$columns,true)) throw new InvalidArgumentException('Incluí una columna telefono o email.');
        if(count($rows)>self::MAX_ROWS) throw new InvalidArgumentException('Máximo 5.000 filas.');
        $result=['branch'=>$branch,'user'=>(int)Auth::currentUser()['id'],'expires'=>time()+900,'rows'=>[],'errors'=>[],'invalid'=>0,'duplicates'=>0,'blank'=>0]; $emails=[]; $phones=[];
        foreach($rows as $index=>$row) {
            if(!array_filter($row,static fn($v)=>is_array($v) || trim((string)$v)!=='')) { $result['blank']++; continue; }
            try {
                $data=['name'=>'','email'=>'','phone'=>'','tags'=>$defaults['tags']??'','origin'=>$defaults['origin']??'','notes'=>'','allow_email'=>$defaults['allow_email']??0,'allow_whatsapp'=>$defaults['allow_whatsapp']??0,'is_active'=>1];
                foreach($row as $value) if(is_array($value)) throw new InvalidArgumentException($value['error']??'Celda inválida.');
                foreach($columns as $i=>$key) $data[$key]=$row[$i]??'';
                foreach(['allow_email','allow_whatsapp'] as $key) $data[$key]=self::flag($data[$key]);
                $data=ProspectRepository::normalize($data);
                if(($data['email']!=='' && isset($emails[$data['email']])) || ($data['phone']!=='' && isset($phones[$data['phone']])) || ProspectRepository::duplicate($data)) { $result['duplicates']++; continue; }
                if($data['email']!=='') $emails[$data['email']]=true;
                if($data['phone']!=='') $phones[$data['phone']]=true;
                $result['rows'][]=$data;
            } catch(InvalidArgumentException $e) { $result['invalid']++; if(count($result['errors'])<100) $result['errors'][]=['line'=>$index+2,'error'=>$e->getMessage()]; }
        }
        return $result;
    }
    public static function commit(array $preview): array
    {
        Auth::requirePermission('prospects.import');
        if(($preview['branch']??0)!==ProspectRepository::branch() || ($preview['user']??0)!==(int)Auth::currentUser()['id'] || ($preview['expires']??0)<time()) throw new RuntimeException('La vista previa venció o cambió la sucursal/usuario. Volvé a importar.');
        $pdo=Database::pdo(); $pdo->beginTransaction(); $added=0; $duplicates=0;
        try {
            foreach($preview['rows'] as $r) {
                if(ProspectRepository::duplicate($r)) { $duplicates++; continue; }
                try { ProspectRepository::save(0,$r,0,true); $added++; }
                catch(PDOException $e) { if((string)$e->getCode()!=='23000') throw $e; $duplicates++; }
                catch(RuntimeException $e) { if($e->getCode()!==409) throw $e; $duplicates++; }
            }
            $pdo->commit(); return ['added'=>$added,'duplicates'=>$duplicates];
        } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
}
