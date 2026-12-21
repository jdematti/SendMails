<?php
if (!isset($cfg,$b,$real)) exit;
$editor=Auth::can('bot.edit');
$publisher=Auth::can('bot.publish');
$builder=$editor || $publisher;
$actor=(int)Auth::currentUser()['id'];
$previewKey="bot_preview_{$actor}_{$b}";
$preview=query_string('preview')==='1';
if ($preview) {
    if (!$builder || empty($_SESSION[$previewKey])) { http_response_code(403);exit('Abrí una prueba desde el constructor.'); }
    $cfg['flow']=$_SESSION[$previewKey];
    $cfg['version']=-1;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && post_string('action')==='flow') {
    verify_csrf();
    header('Content-Type: application/json; charset=utf-8');
    $op=post_string('operation');
    if (!$builder || $real || $preview || (int)post_string('branch')!==$b ||
        ($op==='publish'?!$publisher:(!in_array($op,['validate','preview'],true) && !$editor))) {
        http_response_code(403);exit(json_encode(['error'=>'Sin permiso o cambió la sucursal.']));
    }
    try {
        $rev=(int)post_string('revision');
        $origin=(int)post_string('origin');
        if ($op==='copy') {
            $available=Auth::isAdmin()?BranchRepository::active():BranchRepository::forUser($actor);
            if ($origin===$b || !in_array($origin,array_map('intval',array_column($available,'id')),true))
                throw new DomainException('Sucursal de origen no habilitada.');
        }
        $flow=json_decode(post_string('graph','{}'),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($flow) || strlen(post_string('graph'))>180000) throw new DomainException('Revisá el tamaño del flujo.');
        if (in_array($op,['validate','preview'],true)) {
            BotFlow::validate($flow);
            if ($op==='preview') {
                $_SESSION[$previewKey]=$flow;
                unset($_SESSION["bot_chat_doc_{$actor}_{$b}_demo_preview"],$_SESSION["bot_chat_doc_{$actor}_{$b}_branch_preview"]);
            }
            exit('{"ok":true}');
        }
        $id=BotFlowStore::save($b,$actor,$rev,$op,$flow,$origin);
        exit(json_encode(['ok'=>true,'revision'=>$id]));
    } catch (DomainException $ex) {
        http_response_code(422);exit(json_encode(['error'=>$ex->getMessage()]));
    } catch (Throwable $ex) {
        http_response_code(400);exit(json_encode(['error'=>'No se pudo procesar el flujo. Revisá los datos y recargá la página.']));
    }
}
