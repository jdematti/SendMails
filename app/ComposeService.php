<?php
declare(strict_types=1);

final class ComposeService
{
    public static function input(array $data): array
    {
        $result = [];
        if (isset($data['debt_from'])) $result['debt_from'] = DebtNotice::startDate((string)$data['debt_from']);
        foreach (['name', 'channel', 'scheduled_at', 'q', 'due_date', 'status', 'snb', 'email', 'phone', 'client_name', 'manual_emails', 'whatsapp_header_image_url', 'whatsapp_header_media_id', 'whatsapp_text', 'whatsapp_edit_id'] as $key) {
            $result[$key] = is_scalar($data[$key] ?? null) ? trim((string) $data[$key]) : '';
        }
        if (!in_array($result['channel'], ['email', 'whatsapp', 'both'], true)) $result['channel'] = 'email';
        foreach (['template_id', 'whatsapp_template_id'] as $key) $result[$key] = max(0, (int) ($data[$key] ?? 0));
        foreach (['ids', 'plans'] as $key) {
            $values = is_array($data[$key] ?? null) ? $data[$key] : [];
            $result[$key] = array_values(array_unique(array_map('strval', array_filter($values, 'is_scalar'))));
        }
        if (count($result['ids']) > 20000 || count($result['plans']) > 100) throw new InvalidArgumentException('La seleccion supera el limite permitido.');
        if(strlen($result['whatsapp_header_image_url'])>2048) throw new InvalidArgumentException('La URL de la imagen supera 2.048 caracteres.');
        if($result['whatsapp_header_media_id']!=='' && !preg_match('/^[a-f0-9]{64}$/D',$result['whatsapp_header_media_id'])) throw new InvalidArgumentException('Identificador de imagen inválido.');
        $result['whatsapp_text_mode']=($data['whatsapp_text_mode']??'variables')==='full'?'full':'variables';
        $result['whatsapp_text']=str_replace(["\r\n","\r"],"\n",$result['whatsapp_text']);
        if(mb_strlen($result['whatsapp_text'])>1024) throw new InvalidArgumentException('El cuerpo de WhatsApp admite hasta 1.024 caracteres.');
        $result['whatsapp_body_values']=WhatsAppBusinessService::bodyValues($data['whatsapp_body_values']??[]);
        $result['recipient_source']=$data['recipient_source']??'clients';
        if(!in_array($result['recipient_source'],['clients','prospects'],true)) throw new InvalidArgumentException('Origen de destinatarios inválido.');
        $result['tag']=is_scalar($data['tag']??'')?mb_substr(trim((string)($data['tag']??'')),0,150):'';
        $result['invoice_scope'] = ($data['invoice_scope'] ?? '') === 'mass' ? 'mass' : 'reminder';
        $result['include_sent'] = !empty($data['include_sent']);
        $result['name'] = mb_substr($result['name'], 0, 150);
        return $result;
    }

    private static function invoiceFilters(array $input): array
    {
        return ['invoice_scope' => $input['invoice_scope'] ?? 'reminder', 'snb' => $input['snb'], 'email' => $input['email'], 'phone' => $input['phone'], 'name' => $input['client_name']];
    }

    public static function search(string $kind, array $input, int $page = 1, bool $idsOnly = false): array
    {
        if ($kind === 'campaign') {
            if(($input['recipient_source']??'clients')==='prospects') return ProspectRepository::page($input['q'],$input['tag']??'',$page,$idsOnly,true,$input['channel']);
            $result=ClientRepository::page($input['q'], $input['plans'], $page, $idsOnly, false);
            if(!$idsOnly) $result['plans']=ClientRepository::plans();
            return $result;
        }
        if ($input['due_date'] === '') return $idsOnly ? [] : ['rows' => [], 'total' => 0, 'page' => 1, 'size' => 50];
        $filters = self::invoiceFilters($input);
        if ($idsOnly) return InvoiceRepository::matchingIds($input['due_date'], $input['status'], $input['include_sent'], $filters, $input['channel'], false);
        // The recipient list does not display a message or invoice links.
        $rows = InvoiceRepository::search($input['due_date'], $input['status'], $input['include_sent'], [], $filters, 50, $input['channel'], $page, false, false);
        $total = InvoiceRepository::searchTotal($input['due_date'], $input['status'], $input['include_sent'], $filters, $input['channel']);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'size' => 50];
    }

    private static function recipients(string $kind, array $input, array $template): array
    {
        if ($kind === 'campaign') {
            if(($input['recipient_source']??'clients')==='prospects') {
                if(trim($input['manual_emails'])!=='') throw new InvalidArgumentException('Con potenciales, seleccioná los emails desde la agenda; no se admiten emails manuales.');
                return ProspectRepository::selected($input['ids']);
            }
            $rows = ClientRepository::findByOids($input['ids']);
            if ($input['channel'] !== 'whatsapp') {
                foreach (preg_split('/[\s,;]+/', $input['manual_emails'], -1, PREG_SPLIT_NO_EMPTY) as $email) {
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Email manual invalido: ' . $email);
                    $rows[] = ['branch_id' => BranchRepository::currentId(), 'oid' => 'manual:' . hash('sha256', strtolower($email)),
                        'codigo_cliente' => 'Manual', 'razon_social' => 'Email manual', 'email' => $email, 'telefono_movil' => ''];
                }
            }
            return $rows;
        }
        if (!$input['ids']) return [];
        return InvoiceRepository::search($input['due_date'], $input['status'], $input['include_sent'], $template,
            ['selected_ids' => $input['ids'], 'invoice_scope' => $input['invoice_scope'] ?? 'reminder'], 0, $input['channel'], 1, false);
    }

    public static function classify(string $kind, array $rows, string $channel, array $blockedEmails, array $blockedPhones, string $country = '54'): array
    {
        $emailRows = []; $phoneRows = []; $seenEmail = []; $seenPhone = [];
        $counts = ['selected' => count($rows), 'email' => 0, 'whatsapp' => 0,
            'email_invalid' => 0, 'email_excluded' => 0, 'email_duplicates' => 0,
            'email_not_authorized'=>0, 'phone_not_authorized'=>0,
            'phone_invalid' => 0, 'phone_excluded' => 0, 'phone_duplicates' => 0];
        foreach ($rows as $row) {
            if ($channel !== 'whatsapp') {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $key = ($kind === 'invoice' ? (string) ($row['invoice_id'] ?? '') . '|' : '') . $email;
                if (!empty($row['is_prospect']) && empty($row['allow_email'])) $counts['email_not_authorized']++;
                elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $counts['email_invalid']++;
                elseif ($kind === 'campaign' && !empty($blockedEmails[$email])) $counts['email_excluded']++;
                elseif (isset($seenEmail[$key])) $counts['email_duplicates']++;
                else { $seenEmail[$key] = true; $emailRows[] = $row; $counts['email']++; }
            }
            if ($channel !== 'email') {
                $phone = WhatsAppPhone::normalize((string) ($row['telefono_movil'] ?? ''), $country);
                $key = ($kind === 'invoice' ? (string) ($row['invoice_id'] ?? '') . '|' : '') . $phone;
                if (!empty($row['is_prospect']) && empty($row['allow_whatsapp'])) $counts['phone_not_authorized']++;
                elseif ($phone === null) $counts['phone_invalid']++;
                elseif ($kind === 'campaign' && isset($blockedPhones[$phone])) $counts['phone_excluded']++;
                elseif (isset($seenPhone[$key])) $counts['phone_duplicates']++;
                else { $seenPhone[$key] = true; $phoneRows[] = $row; $counts['whatsapp']++; }
            }
        }
        return ['counts' => $counts, 'email_rows' => $emailRows, 'phone_rows' => $phoneRows];
    }

    public static function review(string $kind, array $input, bool $debtOnly = false): array
    {
        if ($input['name'] === '') throw new RuntimeException('Ingresa un nombre para identificar el envio.');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $input['scheduled_at']);
        if (!$date || $date->format('Y-m-d\TH:i') !== $input['scheduled_at']) throw new RuntimeException('Selecciona una fecha y hora valida.');
        $hasEmail=$input['channel']!=='whatsapp';
        $template = $kind === 'invoice' ? InvoiceRepository::findTemplate($input['template_id']) : ($hasEmail?TemplateRepository::find($input['template_id']):null);
        if (($kind === 'invoice' || $input['channel'] !== 'whatsapp') && (!$template || empty($template['is_active']))) {
            throw new RuntimeException('Selecciona una plantilla activa.');
        }
        if ($input['channel'] !== 'whatsapp') {
            $smtp = Settings::smtp();
            if (trim((string) ($smtp['host'] ?? '')) === '' || trim((string) ($smtp['from_email'] ?? '')) === '') {
                throw new RuntimeException('Completa la configuracion SMTP de esta sucursal antes de confirmar.');
            }
            if ($kind === 'invoice' && !empty($template['test_mode']) && !filter_var($template['test_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('La plantilla esta en modo prueba y necesita un email de prueba valido.');
            }
        }
        $wa = null; $config = []; $blockedPhones = [];
        if ($input['channel'] !== 'email') {
            $wa = WhatsAppRepository::findTemplate($input['whatsapp_template_id']);
            if(($input['whatsapp_text_mode']??'variables')==='full') {
                if($kind!=='campaign') throw new RuntimeException('La edición completa está disponible para campañas.');
                $wa=WhatsAppTemplateEdit::approved($input['whatsapp_template_id'],$input['whatsapp_edit_id'],$input['whatsapp_text']);
            }
            if (!$wa || !WhatsAppRepository::isTemplateReady($wa) || !WhatsAppRepository::matchesSource($wa, $kind)) throw new RuntimeException('Selecciona una plantilla WhatsApp aprobada y configurada.');
            $config = Settings::whatsapp();
            WhatsAppBusinessService::assertConfigured($config);
            WhatsAppTemplateEdit::assertSendable($config,$wa);
            if ($kind === 'campaign') $blockedPhones = WhatsAppRepository::optedOutPhones((int) BranchRepository::currentId());
        }
        $rows = self::recipients($kind, $input, $template ?? []);
        if (!$rows) throw new RuntimeException('No hay destinatarios disponibles para esa seleccion.');
        $omitted = null;
        if ($kind === 'campaign') {
            $mailDebt = $hasEmail && str_contains((string)$template['html_body'], DebtNotice::TOKEN);
            $waValues = $wa !== null && ($input['whatsapp_text_mode'] ?? '') !== 'full'
                ? WhatsAppBusinessService::bodyValues($input['whatsapp_body_values'] ?? []) : [];
            $automaticDebt = $wa && WhatsAppRepository::isDebtTemplate($wa);
            if ($debtOnly && (($hasEmail && !$mailDebt) || ($wa && !$automaticDebt)
                || $input['whatsapp_text_mode'] !== 'variables' || $input['recipient_source'] !== 'clients'
                || $input['manual_emails'] !== '')) {
                throw new RuntimeException('Elegí plantillas de deuda vigentes y abonados de la sucursal.');
            }
            if ($automaticDebt && $waValues) throw new RuntimeException('El aviso de deuda completa sus tres variables automáticamente.');
            $waDebt = $automaticDebt || in_array(DebtNotice::TOKEN, $waValues, true);
            if ($hasEmail && str_contains((string)$template['subject'], DebtNotice::TOKEN))
                throw new RuntimeException('Colocá el detalle de deuda solo en el cuerpo del mail.');
            foreach ($waValues as $v) if (str_contains($v, DebtNotice::TOKEN) && $v !== DebtNotice::TOKEN)
                throw new RuntimeException('Usá {{facturas_vencidas}} como único valor de la variable.');
            if ($mailDebt || $waDebt) {
                if (($input['recipient_source'] ?? 'clients') !== 'clients' || trim($input['manual_emails']) !== '')
                    throw new RuntimeException('Para deuda seleccioná solo clientes, sin emails manuales.');
                if (($hasEmail && !$mailDebt) || ($wa !== null && !$waDebt))
                    throw new RuntimeException('Incluí {{facturas_vencidas}} en ambos canales.');
                $before = count($rows);
                $rows = DebtNotice::select($rows, (int)BranchRepository::currentId(), $input['debt_from'] ?? null);
                $omitted = $before - count($rows);
                if ($mailDebt && $rows) {
                    $brand = InvoiceRepository::defaultTemplate();
                    foreach ($rows as $i => $recipient) {
                        foreach ($recipient['debt_items'] as $j => $item) {
                            $rows[$i]['debt_items'][$j][4] = InvoiceCrypto::invoiceUrl($brand['web'], $brand['loc_prefix'], $item[3]);
                        }
                    }
                }
                if (!$rows) throw new RuntimeException('No hay facturas vencidas con deuda verificable en la selección.');
            }
        }
        $blockedEmails = [];
        if ($kind === 'campaign' && $input['channel'] !== 'whatsapp') {
            $emails = array_column($rows, 'email');
            $blockedEmails = EmailExclusionRepository::campaignBlockedEmails($emails, (int) BranchRepository::currentId());
        }
        $result = self::classify($kind, $rows, $input['channel'], $blockedEmails, $blockedPhones, (string) ($config['country_code'] ?? '54'));
        if (($input['channel'] !== 'whatsapp' && !$result['email_rows']) || ($input['channel'] !== 'email' && !$result['phone_rows'])) {
            throw new RuntimeException('No hay destinatarios habilitados para uno de los canales elegidos. Ajusta la seleccion o el canal.');
        }
        if ($omitted !== null) {
            $result['counts']['debt_omitted'] = $omitted;
            $result['counts']['selected'] += $omitted;
        }
        $waPreview=null;
        if ($wa !== null) {
            $image=trim((string)($input['whatsapp_header_image_url']??''));
            $mediaId=trim((string)($input['whatsapp_header_media_id']??''));
            if($image!=='' && $mediaId!=='') throw new RuntimeException('Elegí una imagen local o una URL, no ambas.');
            if(($image!=='' || $mediaId!=='') && !WhatsAppBusinessService::hasImageHeader($wa)) throw new RuntimeException('La plantilla seleccionada no tiene encabezado de imagen. Cambialo en Meta y sincronizá la plantilla.');
            if($mediaId!=='') {
                $wa['header_media']=CampaignMedia::metadata($mediaId,$kind);
                $wa['header_image_url']='';
            } else $wa['header_image_url']=WhatsAppBusinessService::hasImageHeader($wa)?($image!==''?$image:WhatsAppBusinessService::headerImageUrl($config,$wa)):'';
            $values=($input['whatsapp_text_mode']??'variables')==='full'?[]:WhatsAppBusinessService::bodyValues($input['whatsapp_body_values']??[]);
            if($kind!=='campaign' && $values) throw new RuntimeException('Las variables de facturas se completan con sus datos originales.');
            $wa['body_parameter_values']=$values;
            if ($omitted !== null) foreach ($result['phone_rows'] as $recipient) {
                $preview = WhatsAppBusinessService::templatePreview($config, $wa, $recipient);
                if (mb_strlen($preview['body']) > 1024)
                    throw new RuntimeException('El detalle de '.$recipient['codigo_cliente'].' supera 1.024 caracteres. Enviá su aviso por mail.');
            }
            $waPreview=WhatsAppBusinessService::templatePreview($config,$wa,$result['phone_rows'][0]);
            $waPreview['time']=$date->format('H:i');
        }
        $example = $result['email_rows'][0] ?? $rows[0];
        $context = $kind === 'invoice' ? array_merge($template ?? [], $example) : $example;
        $render = $kind === 'invoice' ? [InvoiceMailerService::class, 'render'] : [MailerService::class, 'render'];
        $attachments = $hasEmail?CampaignAttachments::fromJson($template['attachments_json'] ?? null):[];
        $result['preview'] = ['email_enabled'=>$hasEmail,'subject' => $hasEmail?$render((string) ($template['subject'] ?? ''), $context):'',
            'html' => $hasEmail?$render((string) ($template['html_body'] ?? ''), $context):'',
            'example' => $hasEmail?(string) ($example['email'] ?? ''):'',
            'test' => $kind === 'invoice' && !empty($template['test_mode']) && $input['channel'] !== 'whatsapp',
            'test_email' => $hasEmail?(string) ($template['test_email'] ?? ''):'',
            'attachments' => array_map(static fn(array $file): array => array_intersect_key($file, array_flip(['name', 'size', 'mime'])), $attachments),
            'whatsapp' => $waPreview];
        $result['snapshot'] = $hasEmail && $template ? MessageSnapshot::capture($template) : null;
        $result['wa_snapshot'] = $wa ? MessageSnapshot::capture($wa, true) : null;
        $result['scheduled_at'] = $date->format('Y-m-d H:i:00');
        return $result;
    }

    public static function confirm(string $kind, int $id, int $revision): array
    {
        $draft=DraftRepository::find($id,$kind);
        if($draft['state']==='sent') return $draft['payload']['result'];
        $input=$draft['payload']['input'];
        $template=$input['channel']!=='email'?WhatsAppRepository::findTemplate((int)$input['whatsapp_template_id']):null;
        return WhatsAppTemplateEdit::withLock((string)($template['meta_template_id']??''),fn()=>self::confirmLocked($kind,$id,$revision));
    }

    private static function confirmLocked(string $kind, int $id, int $revision): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $draft = DraftRepository::find($id, $kind, true);
            if ($draft['state'] === 'sent') { $pdo->commit(); return $draft['payload']['result']; }
            if ((int) $draft['revision'] !== $revision || $draft['state'] !== 'review') {
                throw new RuntimeException('El borrador cambio. Revisalo nuevamente antes de confirmar.');
            }
            $input = $draft['payload']['input']; $review = $draft['payload']['review'];
            AccessPolicy::send($kind, $input);
            if($input['channel']!=='email') {
                $wa=json_decode($review['wa_snapshot'],true,512,JSON_THROW_ON_ERROR);
                if(($input['whatsapp_text_mode']??'variables')==='full') WhatsAppTemplateEdit::approved((int)$input['whatsapp_template_id'],$input['whatsapp_edit_id'],$input['whatsapp_text']);
                WhatsAppTemplateEdit::assertSendable(Settings::whatsapp(),$wa+['template_id'=>(int)$input['whatsapp_template_id']]);
            }
            if($kind==='campaign' && ($input['recipient_source']??'clients')==='prospects') ProspectRepository::assertReviewed($input,$review);
            $links = [];
            if ($input['channel'] !== 'whatsapp') {
                if ($kind === 'campaign') {
                    $batch = QueueRepository::createCampaign($input['template_id'], $input['name'], 'individual', $review['email_rows'], $review['scheduled_at'], $review['snapshot']);
                } else {
                    $batch = null;
                    InvoiceRepository::createQueue($input['template_id'], $review['email_rows'], $input['name'], $review['scheduled_at'], $review['snapshot'], $batch);
                }
                $links[] = ['kind' => $kind, 'channel' => 'email', 'id' => $batch];
            }
            if ($input['channel'] !== 'email') {
                $batch = WhatsAppRepository::createBatch($kind, $input['whatsapp_template_id'], $input['name'], $review['phone_rows'], $review['scheduled_at'], $review['wa_snapshot']);
                $links[] = ['kind' => $kind, 'channel' => 'whatsapp', 'id' => (int) $batch['batch_id']];
            }
            $result = ['links' => $links, 'url' => 'activity.php?kind=' . $kind . '&channel=' . $links[0]['channel'] . '&batch_id=' . $links[0]['id']];
            DraftRepository::save($id, $kind, $input['name'], ['input' => $input, 'result' => $result], $revision, 'sent');
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
