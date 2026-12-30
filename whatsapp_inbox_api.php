<?php

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/WhatsAppInbox.php';
require_once __DIR__ . '/app/WhatsAppQuickReplies.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$user = Auth::currentUser();
$inbox = new WhatsAppInbox((int) $user['id'], Auth::isAdmin(), Auth::can('inbox.manage'));
$branch = (int) ($_GET['branch'] ?? 0);
$phone = query_string('phone');
$action = query_string('action', 'summary');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$csrfValid = !$isPost || csrf_is_valid(post_string('csrf_token'));

session_write_close();
try {
    if ($isPost) {
        if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            http_response_code(413);
            throw new DomainException('El archivo supera el limite de carga del servidor.');
        }
        if (!$csrfValid) {
            http_response_code(403);
            throw new DomainException('La sesion de la pagina vencio. Recarga SendMails.');
        }
        $upload = $_FILES['attachment'] ?? null;
        if ($action === 'quick_save') {
            Auth::requirePermission('inbox.manage');
            WhatsAppQuickReplies::checkBranch($branch,(int)$user['id'],Auth::isAdmin());
            $rows=json_decode(post_string('rows'),true,16);
            if (!is_array($rows)) throw new DomainException('Lista de respuestas inválida.');
            $result=WhatsAppQuickReplies::save($branch,post_string('revision'),$rows);
        } else {
            $inbox->act($action, $branch, $phone, (int) ($_POST['value'] ?? 0), post_string('body'),
                $action === 'reply' && is_array($upload) ? $upload : null);
            $result = ['ok' => true];
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        if ($action === 'media') {
            $file = $inbox->media($branch, $phone, query_string('event'));
            $presentation = WhatsAppInbox::mediaPresentation($file, query_string('download') === '1');
            header('Content-Type: ' . $presentation['mime']);
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'" . ($presentation['pdf'] ? '' : '; sandbox'));
            header('X-Frame-Options: SAMEORIGIN');
            header('Content-Length: ' . strlen($file['bytes']));
            header('Content-Disposition: ' . $presentation['disposition'] . "; filename*=UTF-8''" . rawurlencode($file['name']));
            echo $file['bytes'];
            exit;
        }
        if ($action === 'quick' || $action === 'quick_context') {
            $manage=$action==='quick' && query_string('manage')==='1';
            Auth::requirePermission($manage?'inbox.manage':'inbox.reply');
            WhatsAppQuickReplies::checkBranch($branch,(int)$user['id'],Auth::isAdmin());
            if (!$manage) $inbox->assertAccess($branch,$phone);
            if ($action==='quick_context') {
                Auth::requirePermission('clients.view');
                Auth::requirePermission('invoice.view');
            }
        }
        if ($action === 'assignees') $inbox->assertAccess($branch, $phone);
        $result = match ($action) {
            'quick' => WhatsAppQuickReplies::catalog($branch,$manage),
            'quick_context' => WhatsAppQuickReplies::context($branch,$phone),
            'assignees' => $inbox->assignees($branch),
            'summary' => $inbox->summary(),
            'list' => $inbox->conversations(preg_replace('/[^0-9]/', '', query_string('q')), $branch, query_string('unread') === '1', query_string('quick') !== '1'),
            'thread' => $inbox->thread($branch, $phone, (int) ($_GET['limit'] ?? 50))
                + (query_string('quick') === '1' ? [] : ['assignees' => $inbox->assignees($branch)]),
            default => throw new DomainException('Accion desconocida.'),
        };
    } else {
        http_response_code(405);
        throw new DomainException('Metodo no permitido.');
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (DomainException | WhatsAppApiException $error) {
    if (http_response_code() < 400) {
        http_response_code(422);
    }
    echo json_encode(['error' => $error->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    error_log('[SendMails WhatsApp inbox] ' . $error->getMessage());
    http_response_code(500);
    echo '{"error":"No se pudo completar la operacion. Si estabas enviando, verifica la entrega antes de reintentar."}';
}
