<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8'); header('Cache-Control: private, no-store');
try {
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST') { http_response_code(405); throw new RuntimeException('Método no permitido.'); }
    $data=json_decode((string)file_get_contents('php://input'),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data) || !csrf_is_valid((string)($data['csrf_token']??''))) { http_response_code(419); throw new RuntimeException('La sesión venció. Recargá la página.'); }
    Auth::requirePermission('campaign.prepare');
    if((int)($data['branch_id']??0)!==(int)BranchRepository::currentId()) { http_response_code(409); throw new RuntimeException('La sucursal cambió. Recargá la página.'); }
    session_write_close();
    if(($data['action']??'poll')==='dismiss') WhatsAppTemplateEdit::dismissNotice((string)($data['id']??''),(int)($data['version']??0));
    elseif(($data['action']??'poll')==='poll') WhatsAppTemplateEdit::pollCurrent();
    else throw new InvalidArgumentException('Acción inválida.');
    echo json_encode(['ok'=>true]+WhatsAppTemplateEdit::notifications((string)($data['edit_id']??'')),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch(Throwable $e) {
    if(http_response_code()<400) http_response_code(400);
    echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException?'No se pudo consultar el estado de las plantillas.':$e->getMessage()],JSON_UNESCAPED_UNICODE);
}
