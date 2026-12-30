<?php
declare(strict_types=1);
$requestStarted = microtime(true);
require __DIR__ . '/app/bootstrap.php';
$bootstrapFinished = microtime(true);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); throw new RuntimeException('Metodo no permitido.'); }
    $request = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($request) || !csrf_is_valid((string) ($request['csrf_token'] ?? ''))) {
        http_response_code(419); throw new RuntimeException('La sesion vencio. Recarga la pagina.');
    }
    $kind = (string) ($request['kind'] ?? '');
    if (!in_array($kind, ['campaign', 'invoice'], true)) throw new InvalidArgumentException('Tipo de envio invalido.');
    Auth::requirePermission($kind . '.prepare');
    $input = ComposeService::input(is_array($request['input'] ?? null) ? $request['input'] : []);
    if($kind==='campaign' && $input['recipient_source']==='prospects') Auth::requirePermission('prospects.view');
    $id = max(0, (int) ($request['id'] ?? 0));
    $revision = max(0, (int) ($request['revision'] ?? 0));
    // Authentication and branch validation are complete. Other tabs need not wait for this query.
    session_write_close();
    switch ($request['action'] ?? '') {
        case 'debt_list':
        case 'debt_review':
        case 'debt_preview':
            $branch = (int) BranchRepository::currentId();
            if ($kind !== 'campaign' || !$branch || (int)($request['branch'] ?? 0) !== $branch)
                throw new RuntimeException('La sucursal cambió. Recargá Avisos de deuda.');
            if ($request['action'] === 'debt_list') {
                $result = DebtNotice::subscribers($branch, $input['debt_from'] ?? null);
                break;
            }
            if ($id) {
                $draft = DraftRepository::find($id, $kind);
                if (empty($draft['payload']['debt']) || $draft['state'] !== 'review' || (int)$draft['revision'] !== $revision)
                    throw new RuntimeException('La revisión cambió. Volvé a preparar el aviso.');
            }
            if ($request['action'] === 'debt_preview') {
                if (!$id) throw new RuntimeException('Revisá el envío primero.');
                $result = DebtNotice::preview($draft['payload']['review'], (string)($request['oid'] ?? ''));
                break;
            }
            if (!$input['ids']) throw new RuntimeException('Seleccioná al menos un abonado.');
            $input['debt_from'] = DebtNotice::startDate($input['debt_from'] ?? null);
            if (!empty($request['immediate'])) $input['scheduled_at'] = date('Y-m-d\TH:i');
            elseif (strtotime($input['scheduled_at']) <= time()) throw new RuntimeException('Elegí una fecha y hora futuras.');
            $review = ComposeService::review($kind, $input, true);
            $mailIds = array_map('strval',array_column($review['email_rows'],'oid'));
            $phoneIds = array_map('strval',array_column($review['phone_rows'],'oid'));
            $result = DraftRepository::save($id, $kind, $input['name'], ['input'=>$input,'debt'=>true,'review'=>$review], $revision, 'review')
                + ['counts'=>$review['counts'],'emailIds'=>$mailIds,'phoneIds'=>$phoneIds,
                   'attachments'=>$review['preview']['attachments'],'scheduled_at'=>$review['scheduled_at'],
                   'example'=>DebtNotice::preview($review,$mailIds[0] ?? $phoneIds[0])];
            break;
        case 'meta_submit':
            if($kind!=='campaign' || $input['channel']==='email' || $input['whatsapp_text_mode']!=='full') throw new RuntimeException('Elegí el modo de texto completo de WhatsApp.');
            $result=['meta_edit'=>WhatsAppTemplateEdit::submit($input['whatsapp_template_id'],$input['whatsapp_text'],$input['whatsapp_header_media_id'])];
            break;
        case 'meta_discard':
            if($kind!=='campaign') throw new RuntimeException('Disponible solo para campañas.');
            $result=['meta_edit'=>WhatsAppTemplateEdit::discard($input['whatsapp_edit_id'])];
            break;
        case 'meta_check':
            if($kind!=='campaign') throw new RuntimeException('Disponible solo para campañas.');
            $result=['meta_edit'=>WhatsAppTemplateEdit::check($input['whatsapp_edit_id']?:WhatsAppTemplateEdit::latest($input['whatsapp_template_id']))];
            break;
        case 'xlsx':
            if ($kind!=='campaign' || (int)($request['branch']??0)!==(int)BranchRepository::currentId())
                throw new RuntimeException('Revisá la sucursal seleccionada.');
            if ($input['recipient_source']==='prospects') {
                XlsxExport::columns('destinatarios',['id'=>'ID','name'=>'Contacto','tags'=>'Etiquetas','email'=>'Email','phone'=>'WhatsApp'],
                    ProspectRepository::page($input['q'],$input['tag'],1,false,true,$input['channel'],true));
            }
            XlsxExport::columns('destinatarios',['codigo_cliente'=>'Código','razon_social'=>'Cliente',
                'plan_contratado'=>'Plan','email'=>'Email','telefono_movil'=>'WhatsApp'],
                ClientRepository::page($input['q'],$input['plans'],export:true));
        case 'search': $result = ComposeService::search($kind, $input, max(1, (int) ($request['page'] ?? 1))); break;
        case 'select_all': $result = ['ids' => ComposeService::search($kind, $input, 1, true)]; break;
        case 'load':
            $draft = DraftRepository::find($id, $kind);
            if($kind==='campaign' && ($draft['payload']['input']['recipient_source']??'clients')==='prospects') Auth::requirePermission('prospects.view');
            if ($draft['state'] === 'sent') throw new RuntimeException('Este borrador ya fue confirmado.');
            $result = ['id' => $id, 'revision' => (int) $draft['revision'], 'input' => $draft['payload']['input']];
            break;
        case 'save': $result = DraftRepository::save($id, $kind, $input['name'], ['input' => $input], $revision); break;
        case 'review':
            $review = ComposeService::review($kind, $input);
            $result = DraftRepository::save($id, $kind, $input['name'], ['input' => $input, 'review' => $review], $revision, 'review')
                + ['counts' => $review['counts'], 'preview' => $review['preview'], 'scheduled_at' => $review['scheduled_at']];
            break;
        case 'confirm': $result = ComposeService::confirm($kind, $id, $revision); break;
        default: throw new InvalidArgumentException('Accion invalida.');
    }
    header(sprintf('Server-Timing: bootstrap;dur=%.1f, action;dur=%.1f',
        ($bootstrapFinished - $requestStarted) * 1000, (microtime(true) - $bootstrapFinished) * 1000));
    echo json_encode(['ok' => true] + $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    if (http_response_code() < 400) http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
