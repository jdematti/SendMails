<?php

declare(strict_types=1);

final class WhatsAppInbox
{
    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("IF OBJECT_ID('dbo.SendMail_WhatsAppChats', 'U') IS NULL
            CREATE TABLE dbo.SendMail_WhatsAppChats (
                branch_id int NOT NULL, phone varchar(32) NOT NULL, owner_id int NULL,
                closed_at_event bigint NULL, PRIMARY KEY (branch_id, phone)
            );
            IF OBJECT_ID('dbo.SendMail_WhatsAppReads', 'U') IS NULL
            CREATE TABLE dbo.SendMail_WhatsAppReads (
                user_id int NOT NULL, branch_id int NOT NULL, phone varchar(32) NOT NULL,
                event_id bigint NOT NULL, PRIMARY KEY (user_id, branch_id, phone)
            );
            IF OBJECT_ID('dbo.SendMail_WhatsAppReplies', 'U') IS NULL
            CREATE TABLE dbo.SendMail_WhatsAppReplies (
                id bigint IDENTITY PRIMARY KEY, branch_id int NOT NULL, phone varchar(32) NOT NULL,
                user_id int NOT NULL, body nvarchar(max) NOT NULL, provider_id nvarchar(300) NOT NULL UNIQUE,
                created_at datetime2(0) NOT NULL DEFAULT SYSDATETIME()
            );
            IF COL_LENGTH('dbo.SendMail_WhatsAppReplies', 'attachment_name') IS NULL
                ALTER TABLE dbo.SendMail_WhatsAppReplies ADD attachment_name nvarchar(255) NULL, attachment_type varchar(12) NULL;
            IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_SendMail_InboxReplies' AND object_id=OBJECT_ID('dbo.SendMail_WhatsAppReplies'))
                CREATE INDEX IX_SendMail_InboxReplies ON dbo.SendMail_WhatsAppReplies(branch_id, phone, id DESC);
            IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_SendMail_InboxReceived' AND object_id=OBJECT_ID('dbo.SendMail_WhatsAppEvents'))
                CREATE INDEX IX_SendMail_InboxReceived ON dbo.SendMail_WhatsAppEvents(branch_id, id DESC) WHERE event_status=N'received';");
        if (!$pdo->query("SELECT OBJECT_ID('dbo.SendMail_WhatsAppBranchReads', 'U')")->fetchColumn()) {
            $pdo->exec('CREATE TABLE dbo.SendMail_WhatsAppBranchReads (
                branch_id int NOT NULL, phone varchar(32) NOT NULL, event_id bigint NOT NULL,
                PRIMARY KEY (branch_id, phone))');
            // A conversation already read by any operator stays read for the branch.
            $pdo->exec('INSERT dbo.SendMail_WhatsAppBranchReads(branch_id,phone,event_id)
                SELECT branch_id,phone,MAX(event_id) FROM dbo.SendMail_WhatsAppReads GROUP BY branch_id,phone');
        }
        $pdo->exec("CREATE OR ALTER VIEW dbo.SendMail_WhatsAppIncoming AS
            SELECT e.id, e.branch_id, e.created_at, e.event_at, e.payload_json, j.phone
            FROM dbo.SendMail_WhatsAppEvents e
            CROSS APPLY (VALUES(JSON_VALUE(CASE WHEN ISJSON(e.payload_json)=1 THEN e.payload_json ELSE '{}' END, '$.from'))) j(phone)
            WHERE e.event_status=N'received' AND LEN(j.phone) BETWEEN 5 AND 32
              AND j.phone COLLATE Latin1_General_BIN2 NOT LIKE '%[^0-9]%'");
    }

    public function __construct(private readonly int $userId, private readonly bool $admin, private readonly bool $manage = false)
    {
    }

    private function scope(): string
    {
        return $this->admin ? '1=1' :
            'EXISTS (SELECT 1 FROM dbo.SendMail_UserBranches ub WHERE ub.branch_id=b.id AND ub.user_id=' . $this->userId . ') AND b.is_active=1';
    }

    private static function query(string $sql, array $args = []): PDOStatement
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($args);
        return $stmt;
    }

    public function summary(): array
    {
        return self::query('SELECT COUNT_BIG(CASE WHEN i.id > COALESCE(r.event_id,0) THEN 1 END) unread,
                COALESCE(MAX(i.id),0) latest
            FROM dbo.SendMail_WhatsAppIncoming i JOIN dbo.SendMail_Branches b ON b.id=i.branch_id
            LEFT JOIN dbo.SendMail_WhatsAppBranchReads r ON r.branch_id=i.branch_id AND r.phone=i.phone
            WHERE ' . $this->scope())->fetch();
    }

    public function conversations(string $search, int $branchId, bool $onlyUnread = false, bool $withClients = true): array
    {
        $having = $onlyUnread ? ' HAVING MAX(i.id) > COALESCE(MAX(r.event_id),0)' : '';
        $rows = self::query('SELECT TOP (100) i.branch_id, i.phone, b.name branch_name, c.owner_id, u.full_name owner_name,
                MAX(i.created_at) latest_at, MAX(i.id) latest,
                COUNT_BIG(CASE WHEN i.id > COALESCE(r.event_id,0) THEN 1 END) unread,
                CASE WHEN MAX(i.id)<=c.closed_at_event THEN 1 ELSE 0 END is_closed
            FROM dbo.SendMail_WhatsAppIncoming i JOIN dbo.SendMail_Branches b ON b.id=i.branch_id
            LEFT JOIN dbo.SendMail_WhatsAppChats c ON c.branch_id=i.branch_id AND c.phone=i.phone
            LEFT JOIN dbo.SendMail_Users u ON u.id=c.owner_id
            LEFT JOIN dbo.SendMail_WhatsAppBranchReads r ON r.branch_id=i.branch_id AND r.phone=i.phone
            WHERE ' . $this->scope() . " AND i.phone LIKE ? AND (?=0 OR i.branch_id=?)
            GROUP BY i.branch_id,i.phone,b.name,c.owner_id,u.full_name,c.closed_at_event{$having} ORDER BY MAX(i.id) DESC",
            ['%' . $search . '%', $branchId, $branchId])->fetchAll();
        // One indexed lookup for at most 100 event IDs, instead of a per-chat query.
        $previews = [];
        if ($rows) {
            $ids = array_column($rows, 'latest');
            foreach (self::query('SELECT id,payload_json,event_at,created_at FROM dbo.SendMail_WhatsAppEvents WHERE id IN (' . implode(',',array_fill(0,count($ids),'?')) . ')', $ids)->fetchAll() as $event) {
                $previews[(string)$event['id']] = $event;
            }
        }
        foreach ($rows as &$row) {
            $event = $previews[(string)$row['latest']] ?? null;
            $row['preview'] = $event ? self::messagePreview((string)$event['payload_json']) : '';
            if ($event) $row['latest_at'] = $event['event_at'] ?? $event['created_at'];
        }
        unset($row);
        if (!$withClients) return $rows;
        $phones = [];
        foreach ($rows as $row) {
            $phones[(int) $row['branch_id']][] = (string) $row['phone'];
        }
        $clients = [];
        foreach ($phones as $branch => $numbers) {
            sort($numbers, SORT_STRING);
            $key = 'whatsapp-clients:' . $branch . ':' . implode(',', $numbers);
            try {
                $clients[$branch] = LocalCache::remember($key, 60, static function () use ($branch, $numbers): array {
                    $config = Settings::whatsapp($branch);
                    return ClientRepository::matchesByWhatsAppPhone($branch, $numbers, (string) $config['country_code']);
                });
            } catch (Throwable $error) {
                error_log('[SendMails WhatsApp] No se pudieron vincular clientes de la sucursal ' . $branch);
            }
        }
        foreach ($rows as &$row) {
            $row['clients'] = $clients[$row['branch_id']][$row['phone']] ?? [];
        }
        unset($row);
        return $rows;
    }

    public static function messagePreview(string $json): string
    {
        $message = json_decode($json,true);
        if (!is_array($message)) return 'Mensaje recibido';
        $type = is_string($message['type'] ?? null) ? $message['type'] : '';
        $label = match ($type) {
            'image'=>'Foto', 'document'=>'Documento', 'audio'=>'Audio', 'video'=>'Video',
            'sticker'=>'Sticker', 'location'=>'Ubicación', 'contacts'=>'Contacto', default=>'',
        };
        $text = $message['text']['body'] ?? $message['button']['text'] ?? $message['interactive']['button_reply']['title']
            ?? $message['interactive']['list_reply']['title'] ?? $message[$type]['caption'] ?? $message[$type]['filename'] ?? '';
        $text = is_scalar($text) ? trim(preg_replace('/\s+/u',' ',(string)$text) ?? '') : '';
        return mb_substr(($label !== '' ? $label . ($text !== '' ? ' · ' : '') : '') . $text,0,140) ?: 'Mensaje recibido';
    }

    public function assertAccess(int $branch, string $phone): void
    {
        if (!preg_match('/\A[0-9]{5,32}\z/', $phone) || !self::query(
            'SELECT TOP 1 1 FROM dbo.SendMail_WhatsAppIncoming i JOIN dbo.SendMail_Branches b ON b.id=i.branch_id
             WHERE i.branch_id=? AND i.phone=? AND ' . $this->scope(), [$branch, $phone]
        )->fetchColumn()) {
            throw new DomainException('Conversacion no disponible.');
        }
    }

    private function state(int $branch, string $phone): array
    {
        $botField = class_exists(BotRuntime::class)
            ? ', (SELECT data FROM dbo.SendMail_BotSessions WHERE branch_id=i.branch_id AND phone=i.phone AND human=1) bot_data'
            : '';
        $state = self::query('SELECT MAX(i.id) latest, MAX(i.event_at) last_incoming, c.owner_id, u.full_name owner_name,
                CASE WHEN MAX(i.id)<=c.closed_at_event THEN 1 ELSE 0 END is_closed' . $botField . '
            FROM dbo.SendMail_WhatsAppIncoming i JOIN dbo.SendMail_Branches b ON b.id=i.branch_id
            LEFT JOIN dbo.SendMail_WhatsAppChats c ON c.branch_id=i.branch_id AND c.phone=i.phone
            LEFT JOIN dbo.SendMail_Users u ON u.id=c.owner_id
            WHERE i.branch_id=? AND i.phone=? AND ' . $this->scope() . '
            GROUP BY i.branch_id,i.phone,c.owner_id,c.closed_at_event,u.full_name', [$branch, $phone])->fetch();
        if (!$state) {
            throw new DomainException('Conversacion no disponible.');
        }
        if (!empty($state['bot_data'])) {
            $context=json_decode($state['bot_data'],true);
            $state['bot_reason']=trim(($context['reason']??'Atención solicitada').(isset($context['line'])?' · Línea '.$context['line']:''));
        }
        unset($state['bot_data']);
        $state['can_reply'] = $state['last_incoming'] !== null && strtotime($state['last_incoming']) > time() - 86400;
        return $state;
    }

    public function thread(int $branch, string $phone, int $limit): array
    {
        if (!preg_match('/\A[0-9]{5,32}\z/', $phone)) throw new DomainException('Conversacion no disponible.');
        $state = $this->state($branch, $phone);
        $limit = max(50, min(1000, $limit));
        $incoming = self::query("SELECT TOP ($limit) CONVERT(varchar(20),id) id, COALESCE(event_at,created_at) created_at, payload_json FROM dbo.SendMail_WhatsAppIncoming
            WHERE branch_id=? AND phone=? ORDER BY dbo.SendMail_WhatsAppIncoming.id DESC", [$branch, $phone])->fetchAll();
        foreach ($incoming as &$item) {
            $message = json_decode($item['payload_json'], true);
            $type = $message['type'] ?? 'mensaje';
            $item['body'] = $message['text']['body'] ?? $message['button']['text']
                ?? $message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? $message[$type]['caption'] ?? '[' . $type . ']';
            if (in_array($type, ['image', 'document'], true)) {
                $item['attachment_type'] = $type;
                $item['attachment_mime'] = (string)($message[$type]['mime_type'] ?? '');
                $item['attachment_name'] = $message[$type]['filename'] ?? ($type === 'image' ? 'Imagen recibida' : 'Archivo recibido');
                $item['body'] = $message[$type]['caption'] ?? '';
                if (!empty($message[$type]['id'])) {
                    $item['attachment_url'] = 'whatsapp_inbox_api.php?' . http_build_query([
                        'action' => 'media', 'branch' => $branch, 'phone' => $phone, 'event' => $item['id'],
                    ]);
                }
            }
            unset($item['payload_json']);
        }
        unset($item);
        $outgoing = self::query("SELECT TOP ($limit) r.id,r.created_at,r.body,r.attachment_name,r.attachment_type,CASE WHEN r.user_id=-1 THEN 'Respuesta automática' WHEN r.user_id=0 THEN 'Bot WhatsApp' ELSE u.full_name END author
            FROM dbo.SendMail_WhatsAppReplies r LEFT JOIN dbo.SendMail_Users u ON u.id=r.user_id
            WHERE r.branch_id=? AND r.phone=? ORDER BY r.id DESC", [$branch, $phone])->fetchAll();
        return ['state' => $state, 'incoming' => $incoming, 'outgoing' => $outgoing,
            'more' => $limit < 1000 && (count($incoming) === $limit || count($outgoing) === $limit)];
    }

    public function media(int $branch, string $phone, string $event): array
    {
        $this->assertAccess($branch, $phone);
        if (!preg_match('/\A[0-9]{1,19}\z/', $event)) {
            throw new DomainException('Adjunto no disponible.');
        }
        $json = self::query('SELECT payload_json FROM dbo.SendMail_WhatsAppIncoming WHERE branch_id=? AND phone=? AND id=?',
            [$branch, $phone, $event])->fetchColumn();
        $message = json_decode((string) $json, true);
        $type = $message['type'] ?? '';
        if (!in_array($type, ['image', 'document'], true) || empty($message[$type]['id'])) {
            throw new DomainException('Adjunto no disponible.');
        }
        return WhatsAppBusinessService::downloadInboxMedia(Settings::whatsapp($branch), (string) $message[$type]['id'])
            + ['name' => (string) ($message[$type]['filename'] ?? 'imagen'), 'type' => $type];
    }

    public static function mediaPresentation(array $file, bool $download): array
    {
        $image = $file['type'] === 'image' && in_array($file['mime'], ['image/jpeg','image/png','image/webp'], true);
        $pdf = $file['type'] === 'document' && $file['mime'] === 'application/pdf' && str_starts_with($file['bytes'], '%PDF-');
        $inline = !$download && ($image || $pdf);
        return ['mime'=>$inline ? $file['mime'] : 'application/octet-stream', 'disposition'=>$inline ? 'inline' : 'attachment', 'pdf'=>$inline && $pdf];
    }

    public function act(string $action, int $branch, string $phone, int $value, string $body, ?array $upload = null): void
    {
        $this->assertAccess($branch, $phone);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $key = "SendMails:wa-inbox:$branch:$phone";
            $lock = self::query("SET NOCOUNT ON; DECLARE @r int; EXEC @r=sp_getapplock @Resource=?,
                @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=3000; SELECT @r", [$key]);
            $result = $lock->fetchColumn();
            if ($result === false || (int) $result < 0) {
                throw new DomainException('Otro operador esta procesando el chat. Intenta nuevamente.');
            }
            $lock->closeCursor();
            $state = $this->state($branch, $phone);
            $owner = (int) ($state['owner_id'] ?? 0);
            $latest = (int) $state['latest'];
            if ($action === 'read') {
                self::saveRead($branch, $phone, max(0, min($latest, $value)));
            } elseif ($action === 'take') {
                if ($owner !== 0 || $state['is_closed']) {
                    throw new DomainException('La conversacion ya esta asignada o cerrada.');
                }
                self::saveChat($branch, $phone, $this->userId, null);
            } elseif ($action === 'reply') {
                if ($owner !== $this->userId || $state['is_closed'] || !$state['can_reply']) {
                    throw new DomainException('Para responder debes tomar la conversacion y estar dentro de las 24 horas del ultimo mensaje.');
                }
                if (str_contains($body,'{{') || str_contains($body,'}}'))
                    throw new DomainException('Completá todos los campos de la respuesta antes de enviar.');
                $file = $upload === null ? null : self::attachment($upload);
                $maxLength = $file ? 1024 : 4096;
                if ((!$file && $body === '') || mb_strlen($body) > $maxLength) {
                    throw new DomainException('Escribe un mensaje de hasta ' . $maxLength . ' caracteres.');
                }
                $config = Settings::whatsapp($branch);
                $id = $file ? WhatsAppBusinessService::sendInboxAttachment($config, $phone, $body, $file)
                    : WhatsAppBusinessService::sendInboxReply($config, $phone, $body);
                self::query('INSERT INTO dbo.SendMail_WhatsAppReplies
                    (branch_id,phone,user_id,body,provider_id,attachment_name,attachment_type) VALUES(?,?,?,?,?,?,?)',
                    [$branch, $phone, $this->userId, $body, $id, $file['name'] ?? null, $file['type'] ?? null]);
            } elseif (in_array($action, ['close', 'assign'], true)) {
                if ($owner === 0 || ($owner !== $this->userId && !$this->admin && !$this->manage)) {
                    throw new DomainException('Solo el responsable o un administrador puede gestionar esta asignacion.');
                }
                if ($action === 'assign' && !in_array($value, array_column($this->assignees($branch), 'id'), true)) {
                    throw new DomainException('El operador no tiene acceso a esta sucursal.');
                }
                if ($action === 'close' && class_exists(BotRuntime::class)) BotRuntime::reset($branch,$phone);
                self::saveChat($branch, $phone, $action === 'assign' ? $value : null, $action === 'close' ? $latest : null);
            } else {
                throw new DomainException('Accion desconocida.');
            }
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    private static function attachment(array $upload): array
    {
        $path = $upload['tmp_name'] ?? null;
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new DomainException('El archivo no se pudo subir. Revisa su tamanio e intenta nuevamente.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $type = match ($mime) {
            'image/jpeg', 'image/png' => 'image',
            'application/pdf', 'text/plain',
            'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'document',
            default => throw new DomainException('Formato no admitido. Usa JPG, PNG, PDF, texto o un documento de Office.'),
        };
        $size = filesize($path);
        $limit = $type === 'image' ? 5 : 10;
        if (!$size || $size > $limit * 1024 * 1024) {
            throw new DomainException('El archivo supera el limite de ' . $limit . ' MB o esta vacio.');
        }
        $name = is_string($upload['name'] ?? null) ? $upload['name'] : '';
        $name = basename(str_replace('\\', '/', $name));
        $name = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $name) ?? '');
        return ['path' => $path, 'mime' => $mime, 'type' => $type,
            'name' => $name !== '' ? mb_substr($name, 0, 120) : 'adjunto'];
    }

    public function assignees(int $branch): array
    {
        $users = self::query("SELECT u.* FROM dbo.SendMail_Users u
            WHERE u.is_active=1 AND (u.role='Admin' OR EXISTS (
                SELECT 1 FROM dbo.SendMail_UserBranches ub JOIN dbo.SendMail_Branches b ON b.id=ub.branch_id
                WHERE ub.user_id=u.id AND b.is_active=1 AND ub.branch_id=?))
            ORDER BY u.full_name", [$branch])->fetchAll();
        $users=array_filter($users, static function(array $user): bool {
            $permissions=Access::effective($user);
            return !empty($permissions['inbox.view']) && !empty($permissions['inbox.reply']);
        });
        return array_values(array_map(static fn(array $user): array => ['id' => (int) $user['id'], 'full_name' => $user['full_name']], $users));
    }

    private static function saveChat(int $branch, string $phone, ?int $owner, ?int $closed): void
    {
        $stmt = self::query('UPDATE dbo.SendMail_WhatsAppChats SET owner_id=?, closed_at_event=? WHERE branch_id=? AND phone=?',
            [$owner, $closed, $branch, $phone]);
        if (!$stmt->rowCount()) {
            self::query('INSERT INTO dbo.SendMail_WhatsAppChats(owner_id,closed_at_event,branch_id,phone) VALUES(?,?,?,?)',
                [$owner, $closed, $branch, $phone]);
        }
    }

    private static function saveRead(int $branch, string $phone, int $event): void
    {
        $stmt = self::query('UPDATE dbo.SendMail_WhatsAppBranchReads SET event_id=CASE WHEN event_id>? THEN event_id ELSE ? END
            WHERE branch_id=? AND phone=?', [$event, $event, $branch, $phone]);
        if (!$stmt->rowCount()) {
            self::query('INSERT INTO dbo.SendMail_WhatsAppBranchReads(event_id,branch_id,phone) VALUES(?,?,?)',
                [$event, $branch, $phone]);
        }
    }
}
