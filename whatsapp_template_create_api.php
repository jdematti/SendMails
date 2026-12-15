<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if ((int)query_string('branch_id') !== (int)BranchRepository::currentId()) {
        http_response_code(409); throw new DomainException('La sucursal seleccionada cambió. Recargá la página.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $method === 'POST' ? post_string('action') : query_string('action');
    if ($method === 'POST') {
        verify_csrf();
        session_write_close();
        $id = post_string('id'); $revision = (int)post_string('revision');
        if ($action === 'save') {
            $input = json_decode(post_string('input'), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($input)) throw new InvalidArgumentException('Borrador inválido.');
            $record = WhatsAppTemplateCreate::save($id,$revision,$input);
        } elseif ($action === 'submit') {
            $record = WhatsAppTemplateCreate::submit($id,$revision);
        } elseif ($action === 'check') {
            $record = WhatsAppTemplateCreate::check($id);
        } else { throw new DomainException('Acción desconocida.'); }
    } elseif ($method === 'GET' && $action === 'status') {
        session_write_close();
        $record = WhatsAppTemplateCreate::check(query_string('id'));
    } else {
        http_response_code(405); throw new DomainException('Método no permitido.');
    }
    echo json_encode(['ok'=>true,'record'=>$record],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    if (http_response_code() < 400) http_response_code($e instanceof DomainException ? 403 : 422);
    if ($e instanceof PDOException) error_log('[SendMails template create] '.$e->getMessage());
    echo json_encode(['ok'=>false,'error'=>$e instanceof PDOException ? 'No se pudo guardar o consultar el borrador.' : $e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);
}
