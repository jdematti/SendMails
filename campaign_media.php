<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
$kind=query_string('kind','campaign');
try {
    if((int)query_string('branch_id')!==(int)BranchRepository::currentId()) {
        http_response_code(409); throw new RuntimeException('La sucursal seleccionada cambió. Recargá la campaña.');
    }
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        verify_csrf(); $file=$_FILES['image']??null;
        if(!$file || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('No se recibió la imagen. Revisá el límite de carga de PHP e intentá con un JPG/PNG más pequeño.');
        $media=CampaignMedia::store($file['tmp_name'],(string)$file['name'],$kind);
        header('Content-Type: application/json; charset=UTF-8'); echo json_encode(['ok'=>true,'media'=>$media],JSON_THROW_ON_ERROR); exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { http_response_code(405); throw new RuntimeException('Método no permitido.'); }
    $file=CampaignMedia::content(query_string('id'),$kind);
    header('Content-Type: '.$file['mime']); header('Content-Length: '.strlen($file['bytes']));
    header('Content-Disposition: inline; filename="imagen-campana"'); header("Content-Security-Policy: default-src 'none'; sandbox");
    echo $file['bytes'];
} catch(Throwable $e) {
    if(http_response_code()<400) http_response_code(($_SERVER['REQUEST_METHOD']??'GET')==='GET'?404:400);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException?'No se pudo guardar o consultar la imagen.':$e->getMessage()],JSON_UNESCAPED_UNICODE);
}
