<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

final class WhatsAppBusinessService
{
    public static function downloadInboxMedia(array $config, string $id): array
    {
        if ($id === '987654321') return ['bytes'=>"%PDF-1.4\nfixture",'mime'=>'application/pdf'];
        if ($id !== '123456789') throw new RuntimeException('Medio inesperado.');
        return ['bytes' => 'fixture-image', 'mime' => 'image/png'];
    }
    public static function sendInboxReply(array $config, string $phone, string $body): string
    {
        if ($phone === '5491100000010' && $body === 'Hola 😊 👍 ❤️ 👩‍💻 🇦🇷') return 'wamid.inbox.emoji';
        if ($phone !== '5491100000010' || $body !== 'Respuesta de prueba') {
            throw new RuntimeException('El destinatario o el texto no coincide.');
        }
        return 'wamid.inbox.reply';
    }
}

require __DIR__ . '/test_bootstrap.php';
require_once __DIR__.'/../app/WhatsAppQuickReplies.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function denied(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Se esperaba que la operacion fuera rechazada.');
}

$branch = (int) BranchRepository::active()[0]['id'];
$firstId = UserRepository::create('inbox_alpha', 'Inbox Alpha', 'alpha@example.invalid', 'Usuario', 'Inbox test password #1', false);
$secondId = UserRepository::create('inbox_beta', 'Inbox Beta', 'beta@example.invalid', 'Usuario', 'Inbox test password #2', false);
BranchRepository::saveUserBranches($firstId, [$branch]);
$first = new WhatsAppInbox($firstId, false);
$second = new WhatsAppInbox($secondId, false);
$admin = new WhatsAppInbox(1, true);
$phone = '5491100000010';
$payload = json_encode(['from' => $phone, 'type' => 'text', 'text' => ['body' => 'Consulta de prueba']], JSON_THROW_ON_ERROR);
WhatsAppRepository::insertEvent($branch, 'wamid.inbox.incoming', 'received', new DateTimeImmutable(), $payload);

check($second->conversations($phone, $branch) === [], 'Un operador sin sucursal puede ver el chat.');
denied(fn() => $second->thread($branch, $phone, 50));
check(count($admin->conversations($phone, $branch)) === 1, 'El administrador no ve todas las sucursales.');
check($admin->conversations($phone,$branch)[0]['preview']==='Consulta de prueba','La lista no incluye el último mensaje recibido.');

BranchRepository::saveUserBranches($secondId, [$branch]);
$thread = $first->thread($branch, $phone, 50);
check($thread['incoming'][0]['body'] === 'Consulta de prueba', 'No aparece el mensaje recibido.');
$event = (int) $thread['incoming'][0]['id'];
$firstUnread = (int) $first->summary()['unread'];
$secondUnread = (int) $second->summary()['unread'];
$first->act('read', $branch, $phone, $event, '');
check((int) $first->summary()['unread'] === $firstUnread - 1, 'El contador del lector no cambio.');
check((int) $second->summary()['unread'] === $secondUnread - 1, 'La lectura no actualizo al otro operador.');

check((int)$second->conversations($phone,$branch)[0]['unread']===0, 'El chat sigue sin leer para el otro usuario.');
$first->act('read',$branch,$phone,0,'');
check((int)$second->summary()['unread']===$secondUnread-1, 'Una lectura antigua hizo retroceder el estado compartido.');
$pdo=Database::pdo();
$otherBranch=(int)$pdo->query("INSERT dbo.SendMail_Branches(name,server,database_name,username,password_cipher)
    OUTPUT INSERTED.id VALUES ('Inbox otra sucursal','fixture','fixture','fixture','fixture')")->fetchColumn();
WhatsAppRepository::insertEvent($otherBranch,'wamid.inbox.other-branch','received',new DateTimeImmutable(),$payload);
BranchRepository::saveUserBranches($secondId,[$branch,$otherBranch]);
WhatsAppQuickReplies::checkBranch($branch,$firstId,false);
denied(fn()=>WhatsAppQuickReplies::checkBranch($otherBranch,$firstId,false));
$original=WhatsAppQuickReplies::catalog($branch,true);
check(count($original['rows'])===13,'Faltan respuestas iniciales');
$edited=$original['rows'];
$edited[0]['text']='¡Gracias, {{nombre}}! 😊';
$edited[1]['enabled']=false;
$saved=WhatsAppQuickReplies::save($branch,$original['revision'],$edited);
check($saved['rows']===$edited,'No se conservaron los textos y opciones');
check(count(WhatsAppQuickReplies::catalog($branch,false)['rows'])===12,'Atajo desactivado visible');
check(WhatsAppQuickReplies::catalog($otherBranch,true)===$original,'Cambios compartidos entre sucursales');
denied(fn()=>WhatsAppQuickReplies::save($branch,$original['revision'],$edited));
denied(fn()=>WhatsAppQuickReplies::validate([...$edited,$edited[0]]));
$invalid=$edited;
$invalid[0]['text']='Hola {{desconocido}}';
denied(fn()=>WhatsAppQuickReplies::validate($invalid));
WhatsAppQuickReplies::save($branch,$saved['revision'],$original['rows']);
$otherUnread=(int)$second->summary()['unread'];
$first->act('read',$branch,$phone,$event,'');
check((int)$second->summary()['unread']===$otherUnread, 'Leer en una sucursal afecto otra sucursal.');
check((int)$second->conversations($phone,$otherBranch)[0]['unread']===1, 'Se marco leido el mismo telefono en otra sucursal.');
denied(fn()=>$first->act('read',$otherBranch,$phone,PHP_INT_MAX,''));
// Check migration of individual history, choosing the greatest known read event.
$pdo->beginTransaction();
try {
    $pdo->exec('DROP TABLE dbo.SendMail_WhatsAppBranchReads');
    $insert=$pdo->prepare('INSERT dbo.SendMail_WhatsAppReads(user_id,branch_id,phone,event_id) VALUES(?,?,?,?)');
    $insert->execute([$firstId,$branch,$phone,0]); $insert->execute([$secondId,$branch,$phone,$event]);
    WhatsAppInbox::migrate($pdo);
    check((int)$second->conversations($phone,$branch)[0]['unread']===0,'No se conservaron las lecturas anteriores.');
    $pdo->exec('UPDATE dbo.SendMail_WhatsAppBranchReads SET event_id=event_id+1');
    WhatsAppInbox::migrate($pdo);
    $saved=$pdo->prepare('SELECT event_id FROM dbo.SendMail_WhatsAppBranchReads WHERE branch_id=? AND phone=?'); $saved->execute([$branch,$phone]);
    check((int)$saved->fetchColumn()===$event+1,'Repetir la migracion restauro lecturas individuales antiguas.');
} finally { $pdo->rollBack(); }

$first->act('take', $branch, $phone, 0, '');
denied(fn() => $second->act('take', $branch, $phone, 0, ''));
denied(fn() => $second->act('reply', $branch, $phone, 0, 'Respuesta de prueba'));
$first->act('assign', $branch, $phone, $secondId, '');
$second->act('reply', $branch, $phone, 0, 'Respuesta de prueba');
$second->act('close', $branch, $phone, 0, '');
$thread = $second->thread($branch, $phone, 50);
check((int) $thread['state']['is_closed'] === 1 && $thread['outgoing'][0]['body'] === 'Respuesta de prueba',
    'No se registro la respuesta o el cierre.');

WhatsAppRepository::insertEvent($branch, 'wamid.inbox.reopened', 'received', new DateTimeImmutable(), $payload);
check((int)$first->conversations($phone,$branch)[0]['unread']===1 && (int)$second->conversations($phone,$branch)[0]['unread']===1, 'Un nuevo mensaje no queda pendiente para todos.');
$state = $second->thread($branch, $phone, 50)['state'];
check((int) $state['is_closed'] === 0 && $state['owner_id'] === null,
    'Un nuevo mensaje no reabrio el chat para su asignacion.');
$imagePayload = json_encode(['from' => $phone, 'type' => 'image', 'image' => ['id' => '123456789', 'caption' => 'Comprobante']], JSON_THROW_ON_ERROR);
WhatsAppRepository::insertEvent($branch, 'wamid.inbox.image', 'received', new DateTimeImmutable(), $imagePayload);
$image = $first->thread($branch, $phone, 50)['incoming'][0];
check($image['body'] === 'Comprobante' && str_contains($image['attachment_url'], 'action=media'), 'Falta el acceso al adjunto recibido.');
check($first->media($branch, $phone, $image['id'])['bytes'] === 'fixture-image', 'No se recupera el adjunto del evento.');
denied(fn() => $first->media($otherBranch, $phone, $image['id']));
denied(fn() => $second->media($otherBranch, $phone, $image['id']));
denied(fn() => $first->media($branch, $phone, (string) $event));
denied(fn() => $first->media($branch, $phone, '../123'));
$sentAt = new DateTimeImmutable('-2 days');
$pdfPayload = json_encode(['from'=>$phone,'type'=>'document','document'=>['id'=>'987654321','mime_type'=>'application/pdf','filename'=>'comprobante.pdf']],JSON_THROW_ON_ERROR);
WhatsAppRepository::insertEvent($branch,'wamid.inbox.pdf','received',$sentAt,$pdfPayload);
$pdf = $first->thread($branch,$phone,50)['incoming'][0];
check($pdf['attachment_mime']==='application/pdf' && $pdf['attachment_name']==='comprobante.pdf','No se identificó el PDF recibido.');
check($pdf['created_at']===$sentAt->format('Y-m-d H:i:s'),'Un webhook demorado se muestra con la fecha de recepción en lugar de la fecha del mensaje.');
check(WhatsAppInbox::mediaPresentation($first->media($branch,$phone,$pdf['id']),false)['pdf'],'No se recuperó el PDF para el visor.');
$chat=$first->conversations($phone,$branch)[0];
check($chat['preview']==='Documento · comprobante.pdf' && $chat['latest_at']===$sentAt->format('Y-m-d H:i:s'),'Resumen o fecha original incorrectos en la lista.');
denied(fn()=>$first->media($otherBranch,$phone,$pdf['id']));
$first->act('take',$branch,$phone,0,'');
denied(fn()=>$first->act('reply',$branch,$phone,0,'Hola {{nombre}}'));
$first->act('reply',$branch,$phone,0,'Hola 😊 👍 ❤️ 👩‍💻 🇦🇷');
check($first->thread($branch,$phone,50)['outgoing'][0]['body']==='Hola 😊 👍 ❤️ 👩‍💻 🇦🇷','No se conservaron los emojis al enviar y guardar en SQL.');
// Un chat antiguo pendiente detrás de 100 chats ya leídos.
$pdo->beginTransaction();
try {
    for ($i=0;$i<=100;$i++) {
        $number='549777'.(1000000+$i);
        WhatsAppRepository::insertEvent($branch,"wamid.page.$i",'received',new DateTimeImmutable(),
            json_encode(['from'=>$number,'type'=>'text','text'=>['body'=>'Página']],JSON_THROW_ON_ERROR));
    }
    $pdo->exec("INSERT dbo.SendMail_WhatsAppBranchReads(branch_id,phone,event_id)
        SELECT branch_id,phone,MAX(id) FROM dbo.SendMail_WhatsAppIncoming
        WHERE branch_id=$branch AND phone LIKE '549777%' AND phone<>'5497771000000' GROUP BY branch_id,phone");
    $recent=$first->conversations('549777',$branch,false,false);
    check(!isset($recent[0]['clients']) && $recent[0]['preview']==='Página','La lista rápida debe incluir vistas previas sin directorio');
    check(count($recent)===100 && array_sum(array_column($recent,'unread'))===0,'Preparación de los 100 chats recientes');
    $old=$first->conversations('549777',$branch,true);
    check(array_column($old,'phone')===['5497771000000'],'No leídos no recupera el chat anterior al límite de 100.');
} finally {
    $pdo->rollBack();
}
echo "WHATSAPP INBOX OK: sucursales, lectura compartida, aislamiento, migración, toma, reasignacion, respuesta, cierre, reapertura y adjuntos.\n";
