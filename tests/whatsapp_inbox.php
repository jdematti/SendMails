<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

final class WhatsAppBusinessService
{
    public static function sendInboxReply(array $config, string $phone, string $body): string
    {
        if ($phone !== '5491100000010' || $body !== 'Respuesta de prueba') {
            throw new RuntimeException('El destinatario o el texto no coincide.');
        }
        return 'wamid.inbox.reply';
    }
}

require __DIR__ . '/test_bootstrap.php';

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

BranchRepository::saveUserBranches($secondId, [$branch]);
$thread = $first->thread($branch, $phone, 50);
check($thread['incoming'][0]['body'] === 'Consulta de prueba', 'No aparece el mensaje recibido.');
$event = (int) $thread['incoming'][0]['id'];
$firstUnread = (int) $first->summary()['unread'];
$secondUnread = (int) $second->summary()['unread'];
$first->act('read', $branch, $phone, $event, '');
check((int) $first->summary()['unread'] === $firstUnread - 1, 'El contador del lector no cambio.');
check((int) $second->summary()['unread'] === $secondUnread, 'Leer cambio el contador de otro operador.');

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
$state = $second->thread($branch, $phone, 50)['state'];
check((int) $state['is_closed'] === 0 && $state['owner_id'] === null,
    'Un nuevo mensaje no reabrio el chat para su asignacion.');
echo "WHATSAPP INBOX OK: sucursales, lectura individual, toma, reasignacion, respuesta, cierre y reapertura.\n";
