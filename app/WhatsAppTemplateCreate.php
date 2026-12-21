<?php
declare(strict_types=1);

/** Drafts and explicit creation requests, scoped to a branch. Never retry an uncertain POST. */
final class WhatsAppTemplateCreate
{
    public const LANGUAGES = ['es_AR'=>'Español (Argentina)', 'es'=>'Español', 'es_MX'=>'Español (México)', 'en_US'=>'Inglés (EE. UU.)', 'pt_BR'=>'Portugués (Brasil)'];

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec("IF OBJECT_ID('dbo.SendMail_WhatsAppTemplateCreates','U') IS NULL BEGIN
            CREATE TABLE dbo.SendMail_WhatsAppTemplateCreates (
                id varchar(64) NOT NULL PRIMARY KEY, branch_id int NOT NULL, revision int NOT NULL DEFAULT 1,
                name varchar(512) NOT NULL, language varchar(20) NOT NULL, input_json nvarchar(max) NOT NULL,
                status varchar(30) NOT NULL DEFAULT 'draft', waba_id varchar(100) NULL,
                meta_template_id varchar(200) NULL, remote_status varchar(50) NULL,
                fingerprint char(64) NULL, mapping_applied bit NOT NULL DEFAULT 0, detail nvarchar(2000) NULL, created_by int NOT NULL,
                created_at datetime2 NOT NULL DEFAULT SYSDATETIME(), updated_at datetime2 NOT NULL DEFAULT SYSDATETIME(), checked_at datetime2 NULL);
            CREATE INDEX IX_WhatsAppTemplateCreates_Pending ON dbo.SendMail_WhatsAppTemplateCreates(branch_id,status,checked_at);
        END");
    }

    public static function mappings(string $category): array
    {
        return $category === 'UTILITY'
            ? ['client_name','snb','amount_label','due_date_label','invoice_id','invoice_url']
            : ['razon_social','codigo_cliente','plan_contratado','telefono_movil','localidad','provincia'];
    }

    private static function text(mixed $value, int $max, string $label, bool $required = false): string
    {
        if (!is_string($value)) throw new InvalidArgumentException($label . ' inválido.');
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
        if (($required && $value === '') || mb_strlen($value) > $max || preg_match('/[\x00-\x09\x0b-\x1f\x7f]| {5}|\n{3}/', $value)) {
            throw new InvalidArgumentException($label . ': revisá el texto y el límite de ' . $max . ' caracteres.');
        }
        return $value;
    }

    /** A single server-side definition for saving, previewing and submitting. */
    public static function definition(array $data): array
    {
        $name = self::text($data['name'] ?? '', 512, 'Nombre', true);
        if (!preg_match('/\A[a-z0-9_]+\z/', $name)) throw new InvalidArgumentException('El nombre admite solo minúsculas, números y guion bajo.');
        $category = $data['category'] ?? '';
        if (!in_array($category, ['MARKETING','UTILITY'], true)) throw new InvalidArgumentException('Elegí Campañas o Facturas.');
        $language = $data['language'] ?? '';
        if (!is_string($language) || !isset(self::LANGUAGES[$language])) throw new InvalidArgumentException('Idioma no admitido.');
        $body = self::text($data['body'] ?? '', 1024, 'Mensaje', true);
        preg_match_all('/\{\{([1-9][0-9]*)\}\}/', $body, $matches);
        $parameters = array_values(array_unique($matches[1]));
        $without = preg_replace('/\{\{[1-9][0-9]*\}\}/', '', $body);
        $expected = $parameters ? array_map('strval', range(1, count($parameters))) : [];
        if (strpbrk($without, '{}') !== false || count($parameters) > 6 || $parameters !== $expected) {
            throw new InvalidArgumentException('Usá variables consecutivas en orden: {{1}}, {{2}}… (hasta seis).');
        }
        if (preg_match('/\A\{\{|\}\}\z|\}\}\s*\{\{/', $body)) throw new InvalidArgumentException('Separá las variables con texto y agregá texto al principio y al final del mensaje.');
        $variables = []; $examples = [];
        if (!is_array($data['variables'] ?? []) || !is_array($data['examples'] ?? [])) throw new InvalidArgumentException('Variables y ejemplos inválidos.');
        foreach ($parameters as $parameter) {
            $mapping = $data['variables'][$parameter] ?? null;
            if (!is_string($mapping) || !in_array($mapping, self::mappings($category), true)) throw new InvalidArgumentException('Asigná un dato válido a la variable {{' . $parameter . '}}.');
            $sample = self::text($data['examples'][$parameter] ?? '', 1024, 'Ejemplo de {{' . $parameter . '}}', true);
            if (strpbrk($sample, "{}\n") !== false) throw new InvalidArgumentException('Los ejemplos deben ser valores concretos en una sola línea.');
            $variables[$parameter] = $mapping; $examples[$parameter] = $sample;
        }
        $header = $data['header'] ?? 'NONE';
        if (!in_array($header, ['NONE','TEXT','IMAGE'], true)) throw new InvalidArgumentException('Encabezado no admitido.');
        $headerText = $header === 'TEXT' ? self::text($data['header_text'] ?? '', 60, 'Encabezado', true) : '';
        $footer = self::text($data['footer'] ?? '', 60, 'Pie');
        if (strpbrk($headerText . $footer, "{}\n") !== false) throw new InvalidArgumentException('El encabezado y el pie deben ser texto fijo en una sola línea.');
        $mediaId = $header === 'IMAGE' ? ($data['media_id'] ?? '') : '';
        if (!is_string($mediaId) || $mediaId !== '' && !preg_match('/\A[a-f0-9]{64}\z/', $mediaId)) throw new InvalidArgumentException('Imagen de muestra inválida.');
        $buttons = $data['buttons'] ?? [];
        if (!is_array($buttons) || !array_is_list($buttons) || count($buttons) > 3) throw new InvalidArgumentException('Agregá hasta tres respuestas rápidas o dos enlaces.');
        $cleanButtons = []; $labels = []; $buttonType = '';
        foreach ($buttons as $button) {
            if (!is_array($button)) throw new InvalidArgumentException('Botón inválido.');
            $type = $button['type'] ?? '';
            if (!in_array($type, ['QUICK_REPLY','URL'], true) || ($buttonType !== '' && $buttonType !== $type)) throw new InvalidArgumentException('Elegí respuestas rápidas o enlaces, sin combinarlos.');
            $buttonType = $type;
            $label = self::text($button['text'] ?? '', 25, 'Texto del botón', true);
            if (strpbrk($label, "{}\n") !== false || in_array($label, $labels, true)) throw new InvalidArgumentException('Los botones deben tener textos fijos, distintos y en una sola línea.');
            $labels[] = $label;
            $clean = ['type'=>$type, 'text'=>$label];
            if ($type === 'URL') {
                $url = self::text($button['url'] ?? '', 2000, 'Enlace', true);
                if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https' || strpbrk($url, "{}\n") !== false
                    || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) throw new InvalidArgumentException('Los botones admiten enlaces HTTPS fijos, sin variables.');
                $clean['url'] = $url;
            }
            $cleanButtons[] = $clean;
        }
        if ($buttonType === 'URL' && count($cleanButtons) > 2) throw new InvalidArgumentException('Se admiten hasta dos enlaces.');
        $input = ['name'=>$name,'category'=>$category,'language'=>$language,'body'=>$body,'variables'=>$variables,'examples'=>$examples,
            'header'=>$header,'header_text'=>$headerText,'media_id'=>$mediaId,'footer'=>$footer,'buttons'=>$cleanButtons];
        $components = [];
        if ($header === 'TEXT') $components[] = ['type'=>'HEADER','format'=>'TEXT','text'=>$headerText];
        if ($header === 'IMAGE') $components[] = ['type'=>'HEADER','format'=>'IMAGE'];
        $bodyComponent = ['type'=>'BODY','text'=>$body];
        if ($examples) $bodyComponent['example'] = ['body_text'=>[array_values($examples)]];
        $components[] = $bodyComponent;
        if ($footer !== '') $components[] = ['type'=>'FOOTER','text'=>$footer];
        if ($cleanButtons) $components[] = ['type'=>'BUTTONS','buttons'=>$cleanButtons];
        return ['input'=>$input,'payload'=>['name'=>$name,'language'=>$language,'category'=>$category,'components'=>$components]];
    }

    private static function branch(string $permission = 'templates.whatsapp.view'): int
    {
        Auth::requirePermission('templates.whatsapp.view'); Auth::requirePermission($permission);
        $branch = (int) BranchRepository::currentId(); $user = Auth::currentUser();
        if (!$branch || !$user || !BranchRepository::userCanAccess((int)$user['id'], $branch)) throw new DomainException('No tienes acceso a esta sucursal.');
        return $branch;
    }

    public static function find(string $id): array
    {
        $branch = self::branch();
        return self::record($id, $branch);
    }

    private static function record(string $id, int $branch): array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $id)) throw new DomainException('Borrador no encontrado.');
        $s = Database::pdo()->prepare('SELECT * FROM dbo.SendMail_WhatsAppTemplateCreates WHERE id=? AND branch_id=?');
        $s->execute([$id, $branch]); $row = $s->fetch();
        if (!$row) throw new DomainException('Borrador no encontrado en esta sucursal.');
        $row['input'] = json_decode($row['input_json'], true, 32, JSON_THROW_ON_ERROR);
        unset($row['input_json']);
        return $row;
    }

    public static function listing(bool $export=false): array|PDOStatement
    {
        $s = Database::pdo()->prepare('SELECT '.($export?'':'TOP 100 ').'id,name,language,status,remote_status,detail,updated_at FROM dbo.SendMail_WhatsAppTemplateCreates WHERE branch_id=? ORDER BY updated_at DESC,id');
        $s->execute([self::branch()]); return $export ? $s : $s->fetchAll();
    }

    public static function save(string $id, int $revision, array $data): array
    {
        $branch = self::branch('templates.whatsapp.create'); $definition = self::definition($data); $input = $definition['input'];
        if ($input['media_id'] !== '') CampaignMedia::metadata($input['media_id'], 'template');
        $json = json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $pdo = Database::pdo();
        if ($id === '') {
            $id = bin2hex(random_bytes(32));
            $s = $pdo->prepare('INSERT dbo.SendMail_WhatsAppTemplateCreates(id,branch_id,name,language,input_json,created_by) VALUES(?,?,?,?,?,?)');
            $s->execute([$id,$branch,$input['name'],$input['language'],$json,(int)Auth::currentUser()['id']]);
        } else {
            self::record($id, $branch);
            $s = $pdo->prepare("UPDATE dbo.SendMail_WhatsAppTemplateCreates SET name=?,language=?,input_json=?,revision=revision+1,status='draft',detail=NULL,updated_at=SYSDATETIME()
                WHERE id=? AND branch_id=? AND revision=? AND status IN ('draft','error')");
            $s->execute([$input['name'],$input['language'],$json,$id,$branch,$revision]);
            if (!$s->rowCount()) throw new DomainException('El borrador cambió o ya fue enviado a Meta. Recargá la página.');
        }
        return self::record($id, $branch);
    }

    public static function submit(string $id, int $revision): array
    {
        $branch = self::branch('templates.whatsapp.publish'); $row = self::record($id, $branch);
        $config = Settings::whatsapp($branch); WhatsAppBusinessService::assertConfigured($config);
        // WABA/name/language is shared by branches using the same account.
        return WhatsAppTemplateEdit::withLock('create:' . $config['waba_id'] . ':' . $row['name'] . ':' . $row['language'], function () use ($id,$revision,$branch,$config): array {
            $row = self::record($id, $branch);
            if (!in_array($row['status'], ['draft','error'], true)) return $row;
            if ((int)$row['revision'] !== $revision) throw new DomainException('El borrador cambió. Recargá antes de enviarlo.');
            $s = Database::pdo()->prepare("SELECT COUNT(*) FROM dbo.SendMail_WhatsAppTemplateCreates WHERE waba_id=? AND name=? AND language=? AND id<>? AND status NOT IN ('draft','error')");
            $s->execute([$config['waba_id'],$row['name'],$row['language'],$id]);
            if ($s->fetchColumn()) throw new DomainException('Ya existe una solicitud con este nombre e idioma en la cuenta Meta.');
            foreach (WhatsAppBusinessService::fetchTemplates($config) as $remote) {
                if (($remote['name'] ?? '') === $row['name'] && ($remote['language'] ?? '') === $row['language']) throw new DomainException('Ese nombre e idioma ya existen en Meta. Elegí otro nombre.');
            }
            $definition = self::definition($row['input']); $payload = $definition['payload'];
            if ($row['input']['header'] === 'IMAGE') {
                if ($row['input']['media_id'] === '') throw new DomainException('Subí una imagen de muestra antes de enviar a Meta.');
                $file = CampaignMedia::content($row['input']['media_id'], 'template');
                $payload['components'][0]['example'] = ['header_handle'=>[WhatsAppBusinessService::uploadTemplateSample($config, $file)]];
            }
            $s = Database::pdo()->prepare("UPDATE dbo.SendMail_WhatsAppTemplateCreates SET status='submitting',waba_id=?,fingerprint=?,revision=revision+1,updated_at=SYSDATETIME(),detail=N'Enviando a Meta.' WHERE id=? AND revision=? AND status IN ('draft','error')");
            $s->execute([$config['waba_id'],WhatsAppTemplateEdit::fingerprint($payload['components']),$id,$revision]);
            if (!$s->rowCount()) throw new DomainException('El borrador cambió. Recargá antes de enviarlo.');
            try {
                $response = WhatsAppBusinessService::createTemplate($config, $payload);
                $metaId = (string)($response['id'] ?? '');
                if ($metaId === '') throw new RuntimeException('Meta no confirmó el identificador de la plantilla.');
                $s = Database::pdo()->prepare("UPDATE dbo.SendMail_WhatsAppTemplateCreates SET meta_template_id=?,status='pending',remote_status=?,detail=N'Solicitud enviada. Esperando revisión de Meta.',updated_at=SYSDATETIME() WHERE id=?");
                $s->execute([$metaId,(string)($response['status'] ?? 'PENDING'),$id]);
            } catch (Throwable $e) {
                $definitive = $e instanceof WhatsAppApiException && !$e->isRetryable() && $e->httpStatus() >= 400;
                self::update($id, $definitive ? 'error' : 'unknown', null, 'No se confirmó la creación: ' . $e->getMessage() . ($definitive ? '' : ' Consultá el estado; no vuelvas a crearla.'));
            }
            return self::record($id, $branch);
        });
    }

    private static function update(string $id, string $status, ?string $remote, string $detail): void
    {
        $s = Database::pdo()->prepare('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET status=?,remote_status=?,detail=?,checked_at=SYSDATETIME(),updated_at=SYSDATETIME() WHERE id=?');
        $s->execute([$status,$remote,mb_substr($detail,0,2000),$id]);
    }

    public static function check(string $id): array
    {
        $branch = self::branch();
        $row = self::record($id, $branch);
        if (in_array($row['status'], ['draft','error'], true)) return $row;
        return self::refresh($row, Settings::whatsapp($branch));
    }

    private static function refresh(array $row, array $config): array
    {
        return WhatsAppTemplateEdit::withLock('create:' . $row['waba_id'] . ':' . $row['name'] . ':' . $row['language'], function () use ($row,$config): array {
            $row = self::record($row['id'], (int)$row['branch_id']);
            if ($row['waba_id'] !== $config['waba_id']) throw new DomainException('La cuenta Meta cambió desde la solicitud.');
            if ($row['checked_at'] && strtotime($row['checked_at']) > time()-60) return $row;
            try {
                foreach (WhatsAppBusinessService::fetchTemplates($config) as $remote) {
                    if (($remote['name'] ?? '') !== $row['name'] || ($remote['language'] ?? '') !== $row['language']) continue;
                    if ((!empty($row['meta_template_id']) && $row['meta_template_id'] !== (string)($remote['id'] ?? ''))
                        || ($remote['category'] ?? '') !== $row['input']['category']
                        || !hash_equals($row['fingerprint'], WhatsAppTemplateEdit::fingerprint($remote['components'] ?? []))) {
                        self::update($row['id'], 'conflict', (string)($remote['status'] ?? 'UNKNOWN'), 'El contenido o la categoría de Meta no coincide con el borrador. Revisá la plantilla sincronizada.');
                        return self::record($row['id'], (int)$row['branch_id']);
                    }
                    $pdo = Database::pdo(); $pdo->beginTransaction();
                    try {
                        WhatsAppRepository::importTemplates([$remote], (int)$row['branch_id']);
                        if (!$row['mapping_applied']) {
                            $s = $pdo->prepare('UPDATE dbo.SendMail_WhatsAppTemplates SET body_variables_json=? WHERE branch_id=? AND meta_template_id=?');
                            $s->execute([json_encode(array_values($row['input']['variables']),JSON_THROW_ON_ERROR),$row['branch_id'],$remote['id']]);
                        }
                        $s = $pdo->prepare('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET meta_template_id=?,mapping_applied=1 WHERE id=?');
                        $s->execute([$remote['id'],$row['id']]);
                        $status = strtoupper((string)($remote['status'] ?? 'UNKNOWN'));
                        $state = $status === 'APPROVED' ? 'approved' : ($status === 'REJECTED' ? 'rejected' : (in_array($status,['PENDING','IN_APPEAL'],true) ? 'pending' : 'blocked'));
                        self::update($row['id'],$state,$status,match($state) {
                            'approved'=>'Meta aprobó la plantilla. Ya podés seleccionarla al preparar un envío.',
                            'rejected'=>'Meta rechazó la plantilla. Creá un nuevo borrador con otro nombre y el texto corregido.',
                            'blocked'=>'La plantilla no está disponible para enviar: ' . $status . '.',
                            default=>'Esperando revisión de Meta.',
                        });
                        $pdo->commit();
                    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
                    return self::record($row['id'], (int)$row['branch_id']);
                }
                self::update($row['id'], 'unknown', null, 'Meta todavía no muestra la plantilla. Se seguirá consultando sin repetir la creación.');
            } catch (Throwable $e) {
                // A failed lookup never implies rejection and never triggers another creation.
                $s = Database::pdo()->prepare('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=SYSDATETIME(),detail=? WHERE id=?');
                $s->execute([mb_substr('No se pudo consultar Meta: ' . $e->getMessage(),0,2000),$row['id']]);
            }
            return self::record($row['id'], (int)$row['branch_id']);
        });
    }

    public static function pollWorker(int $branch): void
    {
        if (PHP_SAPI !== 'cli') throw new DomainException('Solo disponible por consola.');
        self::poll($branch);
    }

    public static function pollCurrent(): void { self::poll(self::branch()); }

    private static function poll(int $branch): void
    {
        $s = Database::pdo()->prepare("SELECT TOP 1 id FROM dbo.SendMail_WhatsAppTemplateCreates WHERE branch_id=? AND status IN ('submitting','unknown','pending') AND (checked_at IS NULL OR checked_at<=DATEADD(second,-60,SYSDATETIME())) ORDER BY checked_at,created_at");
        $s->execute([$branch]); $id = $s->fetchColumn();
        if ($id) {
            try { self::refresh(self::record((string)$id,$branch),Settings::whatsapp($branch)); }
            catch (RuntimeException | DomainException $e) {
                if ($e instanceof PDOException) throw $e;
                if ($e instanceof DomainException) {
                    self::update((string)$id, 'conflict', null, $e->getMessage());
                } else {
                    // Do not let one busy/unavailable request starve other pending creations.
                    $s = Database::pdo()->prepare('UPDATE dbo.SendMail_WhatsAppTemplateCreates SET checked_at=SYSDATETIME(),detail=? WHERE id=?');
                    $s->execute([mb_substr($e->getMessage(),0,2000),$id]);
                }
            }
        }
    }
}
