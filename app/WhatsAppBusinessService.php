<?php

declare(strict_types=1);

final class WhatsAppBusinessService
{
    public static function assertConfigured(array $config): void
    {
        if (empty($config['is_enabled'])) {
            throw new RuntimeException('WhatsApp no esta habilitado para la sucursal.');
        }
        foreach (['graph_version', 'waba_id', 'phone_number_id', 'access_token'] as $key) {
            if (trim((string) ($config[$key] ?? '')) === '') {
                throw new RuntimeException('La configuracion de WhatsApp esta incompleta: falta ' . $key . '.');
            }
        }
    }

    public static function testConnection(array $config): array
    {
        self::assertConfigured($config);
        return self::request(
            $config,
            'GET',
            '/' . rawurlencode((string) $config['phone_number_id']),
            null,
            ['fields' => 'verified_name,display_phone_number,quality_rating,name_status']
        );
    }

    public static function fetchTemplates(array $config): array
    {
        self::assertConfigured($config);
        $templates = [];
        $path = '/' . rawurlencode((string) $config['waba_id']) . '/message_templates';
        $query = [
            'fields' => 'id,name,status,category,language,components',
            'limit' => '250',
        ];

        for ($page = 0; $page < 20; $page++) {
            $response = self::request($config, 'GET', $path, null, $query);
            foreach (($response['data'] ?? []) as $template) {
                if (is_array($template)) {
                    $templates[] = $template;
                }
            }
            $next = (string) ($response['paging']['next'] ?? '');
            if ($next === '') {
                break;
            }
            $path = $next;
            $query = [];
        }

        return $templates;
    }

    public static function fetchTemplate(array $config,string $id): array
    {
        self::assertConfigured($config);
        // Listing through the configured WABA also verifies template ownership.
        foreach(self::fetchTemplates($config) as $template) if((string)($template['id']??'')===$id) return $template;
        throw new RuntimeException('La plantilla no pertenece a la cuenta de Meta configurada.');
    }

    public static function createTemplate(array $config, array $payload): array
    {
        self::assertConfigured($config);
        return self::request($config, 'POST', '/' . rawurlencode((string) $config['waba_id']) . '/message_templates', $payload);
    }

    public static function editTemplate(array $config,string $id,array $components): void
    {
        self::assertConfigured($config);
        $response=self::request($config,'POST','/'.rawurlencode($id),['components'=>$components]);
        if(empty($response['success'])) throw new RuntimeException('Meta no confirmó la modificación. Consultá el estado antes de reintentar.');
    }

    public static function uploadTemplateSample(array $config,array $file): string
    {
        self::assertConfigured($config);
        if(empty($config['app_id'])) throw new RuntimeException('Configurá el App ID en WhatsApp / Meta para subir la muestra de la plantilla.');
        $session=self::request($config,'POST','/'.rawurlencode($config['app_id']).'/uploads',null,
            ['file_name'=>'campana.'.($file['mime']==='image/png'?'png':'jpg'),'file_length'=>strlen($file['bytes']),'file_type'=>$file['mime']]);
        $id=(string)($session['id']??'');
        if(!str_starts_with($id,'upload:') || preg_match('/[\r\n]/',$id)) throw new RuntimeException('Meta no devolvió una sesión de carga válida.');
        $result=self::request($config,'POST','/'.$id,null,[],false,$file['bytes']);
        return (string)($result['h']??'')?:throw new RuntimeException('Meta no devolvió la muestra de imagen.');
    }

    public static function sendTemplate(array $config, string $phone, array $template, array $context): array
    {
        self::assertConfigured($config);
        return WhatsAppTemplateEdit::withLock((string)($template['meta_template_id']??''),function() use($config,$phone,$template,$context): array {
            WhatsAppTemplateEdit::assertSendable($config,$template);
            if(!empty($template['header_media'])) $template['header_media_meta_id']=CampaignMedia::metaId($config,$template);
            $phone = WhatsAppPhone::normalizeRequired($phone, (string) ($config['country_code'] ?? '54'));
            return self::request(
                $config,
                'POST',
                '/' . rawurlencode((string) $config['phone_number_id']) . '/messages',
                [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $phone,
                    'type' => 'template',
                    'template' => self::buildTemplatePayload($config, $template, $context),
                ]
            );
        });
    }

    public static function buildTemplatePayload(array $config, array $template, array $context): array
    {
        $name = trim((string) ($template['template_name'] ?? $template['name'] ?? ''));
        $language = trim((string) ($template['language'] ?? ''));
        if ($name === '' || $language === '') {
            throw new RuntimeException('La plantilla de WhatsApp no tiene nombre o idioma.');
        }

        $variables = WhatsAppRepository::templateVariables($template);
        $bodyParameters = WhatsAppRepository::bodyParameters($template);
        $expected = count($bodyParameters);
        if ($expected !== count($variables)) {
            throw new RuntimeException('La plantilla ' . $name . ' requiere ' . $expected . ' variables y tiene ' . count($variables) . ' configuradas.');
        }

        $body = [];
        $custom=self::bodyValues($template['body_parameter_values']??[]);
        if (WhatsAppRepository::isDebtTemplate($template)) {
            $lines = $context['debt_lines'] ?? [];
            if (count($lines) < 2 || $custom) throw new RuntimeException('Falta el detalle automático de deuda.');
            $context['debt_total'] = str_replace('Total de facturas vencidas ', '', array_pop($lines));
            $context['debt_detail'] = implode(' | ', $lines);
        }
        foreach ($custom as $key => $value) {
            if ($value !== '{{facturas_vencidas}}') continue;
            if (empty($context['debt_lines'])) throw new RuntimeException('Falta el detalle de deuda.');
            $custom[$key] = implode(' | ', $context['debt_lines']);
        }
        foreach($custom as $key=>$value) if(!in_array((string)$key,$bodyParameters,true)) throw new RuntimeException('La variable {{'.$key.'}} no pertenece a esta plantilla.');
        foreach ($variables as $index => $variable) {
            $parameter = [
                'type' => 'text',
                'text' => $custom[$bodyParameters[$index]]??self::contextValue($context, $variable),
            ];
            if($parameter['text']==='') throw new RuntimeException('Completá la variable {{'.$bodyParameters[$index].'}} para esta campaña o configurá su dato automático.');
            if (!ctype_digit($bodyParameters[$index])) {
                $parameter['parameter_name'] = $bodyParameters[$index];
            }
            $body[] = $parameter;
        }

        $templatePayload = [
            'name' => $name,
            'language' => ['code' => $language],
        ];
        $components = [];
        $definition = json_decode((string) ($template['components_json'] ?? '[]'), true);
        foreach (is_array($definition) ? $definition : [] as $component) {
            if (!is_array($component)) {
                continue;
            }
            $type = strtoupper((string) ($component['type'] ?? ''));
            if ($type === 'HEADER' && strtoupper((string) ($component['format'] ?? '')) === 'IMAGE') {
                if(!empty($template['header_media'])) {
                    $id=trim((string)($template['header_media_meta_id']??''));
                    if($id==='') throw new RuntimeException('La imagen local todavía no fue subida a Meta.');
                    $image=['id'=>$id];
                } else $image=['link'=>self::headerImageUrl($config,$template)];
                $components[] = ['type' => 'header', 'parameters' => [
                    ['type' => 'image', 'image' => $image],
                ]];
            }
            if ($type === 'BODY' && $body) {
                $components[] = ['type' => 'body', 'parameters' => $body];
            }
            if ($type === 'BUTTONS') {
                foreach (($component['buttons'] ?? []) as $index => $button) {
                    $url = (string) ($button['url'] ?? '');
                    if (strtoupper((string) ($button['type'] ?? '')) !== 'URL' || !str_contains($url, '{{')) {
                        continue;
                    }
                    $invoiceUrl = self::contextValue($context, 'invoice_url');
                    if (!preg_match('/\A([^{}]+)\{\{1\}\}\z/', $url, $matches)
                        || parse_url($matches[1], PHP_URL_SCHEME) !== 'https'
                        || !filter_var($invoiceUrl, FILTER_VALIDATE_URL)
                        || !str_starts_with($invoiceUrl, $matches[1])
                        || strlen($invoiceUrl) === strlen($matches[1])) {
                        throw new RuntimeException('El enlace de factura no coincide con la parte fija del boton en Meta. Revisa el dominio y el prefijo de la URL.');
                    }
                    $components[] = [
                        'type' => 'button',
                        'sub_type' => 'url',
                        'index' => (string) $index,
                        'parameters' => [['type' => 'text', 'text' => substr($invoiceUrl, strlen($matches[1]))]],
                    ];
                }
            }
        }
        if ($components) {
            $templatePayload['components'] = $components;
        }
        return $templatePayload;
    }

    public static function hasImageHeader(array $template): bool
    {
        $definition=json_decode((string)($template['components_json']??'[]'),true);
        foreach(is_array($definition)?$definition:[] as $component) {
            if(is_array($component) && strtoupper((string)($component['type']??''))==='HEADER' && strtoupper((string)($component['format']??''))==='IMAGE') return true;
        }
        return false;
    }

    public static function headerImageUrl(array $config,array $template): string
    {
        // Explicit snapshot value takes precedence; old snapshots keep their fallback.
        $url=trim((string)($template['header_image_url']??$config['template_header_image_url']??''));
        if(!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https'
            || parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_PASS)!==null) {
            throw new RuntimeException('La plantilla requiere una imagen (logo o promoción). Ingresá una URL HTTPS pública en la campaña o configurala en WhatsApp / Meta.');
        }
        return $url;
    }

    public static function templatePreview(array $config,array $template,array $context): array
    {
        $forPreview=$template;
        if(!empty($template['header_media'])) $forPreview['header_media_meta_id']='preview-only';
        $payload=self::buildTemplatePayload($config,$forPreview,$context);
        $values=[]; $buttonValues=[]; $image='';
        foreach($payload['components']??[] as $component) {
            if($component['type']==='body') foreach($component['parameters'] as $i=>$parameter) {
                $values['{{'.($parameter['parameter_name']??($i+1)).'}}']=$parameter['text'];
            }
            if($component['type']==='header') $image=(string)($component['parameters'][0]['image']['link']??'');
            if($component['type']==='button') $buttonValues[(int)$component['index']]=(string)($component['parameters'][0]['text']??'');
        }
        if(!empty($template['header_media'])) $image='campaign_media.php?'.http_build_query(['kind'=>$template['header_media']['kind'],'id'=>$template['header_media']['id'],'branch_id'=>$template['header_media']['branch_id']]);
        $result=['name'=>$payload['name'],'header'=>'','image_url'=>$image,'body'=>'','footer'=>'','buttons'=>[],
            'example_name'=>(string)($context['razon_social']??$context['client_name']??''),
            'example_phone'=>(string)($context['telefono_movil']??$context['phone_to']??'')];
        $definition=json_decode((string)($template['components_json']??'[]'),true);
        $result['components']=is_array($definition)?$definition:[];
        foreach($result['components'] as $component) {
            $type=strtoupper((string)($component['type']??''));
            if($type==='HEADER' && strtoupper((string)($component['format']??''))==='TEXT') $result['header']=(string)($component['text']??'');
            if($type==='BODY') $result['body']=strtr((string)($component['text']??''),$values);
            if($type==='FOOTER') $result['footer']=(string)($component['text']??'');
            if($type==='BUTTONS') foreach($component['buttons']??[] as $i=>$button) {
                $result['buttons'][]=['type'=>(string)($button['type']??''),'text'=>(string)($button['text']??''),
                    'url'=>str_replace('{{1}}',$buttonValues[$i]??'',(string)($button['url']??''))];
            }
        }
        return $result;
    }

    public static function bodyValues($values): array
    {
        if(!is_array($values) || count($values)>50) throw new InvalidArgumentException('Valores de variables inválidos.');
        $result=[];
        foreach($values as $key=>$value) {
            if(!preg_match('/^[a-zA-Z0-9_]+$/D',(string)$key) || !is_string($value)) throw new InvalidArgumentException('Variable de texto inválida.');
            $value=trim($value);
            if(mb_strlen($value)>1024 || preg_match('/[\x00-\x1f\x7f]| {4}/',$value)) throw new InvalidArgumentException('Las variables admiten hasta 1.024 caracteres en una línea, sin tabulaciones ni cuatro espacios seguidos.');
            if($value!=='') $result[(string)$key]=$value;
        }
        return $result;
    }

    public static function uploadCampaignImage(array $config,string $path,string $mime,string $name): string
    {
        self::assertConfigured($config);
        $response=self::request($config,'POST','/'.rawurlencode((string)$config['phone_number_id']).'/media',[
            'messaging_product'=>'whatsapp','type'=>$mime,'file'=>new CURLFile($path,$mime,$name),
        ],[],true);
        $id=trim((string)($response['id']??''));
        if($id==='') throw new RuntimeException('Meta no devolvió el identificador de la imagen.');
        return $id;
    }

    public static function sendHelloWorld(array $config, string $phone): array
    {
        self::assertConfigured($config);
        $phone = WhatsAppPhone::normalizeRequired($phone, (string) ($config['country_code'] ?? '54'));
        return self::request(
            $config,
            'POST',
            '/' . rawurlencode((string) $config['phone_number_id']) . '/messages',
            [
                'messaging_product' => 'whatsapp',
                'to' => $phone,
                'type' => 'template',
                'template' => [
                    'name' => 'hello_world',
                    'language' => ['code' => 'en_US'],
                ],
            ]
        );
    }

    public static function sendInboxReply(array $config, string $phone, string $body): string
    {
        return self::sendInboxMessage($config, $phone, 'text', ['body' => $body]);
    }

    public static function sendInboxAttachment(array $config, string $phone, string $caption, array $file): string
    {
        self::assertConfigured($config);
        if (!class_exists(CURLFile::class)) {
            throw new RuntimeException('La extension cURL de PHP es necesaria para adjuntar archivos.');
        }
        $media = self::request($config, 'POST', '/' . rawurlencode($config['phone_number_id']) . '/media', [
            'messaging_product' => 'whatsapp',
            'type' => $file['mime'],
            'file' => new CURLFile($file['path'], $file['mime'], $file['name']),
        ], [], true);
        $id = trim((string) ($media['id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('Meta no devolvio el identificador del adjunto.');
        }
        $payload = ['id' => $id];
        if ($caption !== '') {
            $payload['caption'] = $caption;
        }
        if ($file['type'] === 'document') {
            $payload['filename'] = $file['name'];
        }
        return self::sendInboxMessage($config, $phone, $file['type'], $payload);
    }

    public static function downloadInboxMedia(array $config, string $id): array
    {
        self::assertConfigured($config);
        if (!preg_match('/\A[0-9]+\z/', $id)) throw new DomainException('Identificador de adjunto invalido.');
        $media = self::request($config, 'GET', '/' . $id, null, ['phone_number_id' => $config['phone_number_id']]);
        $url = (string) ($media['url'] ?? '');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !($host === 'fbsbx.com' || str_ends_with($host, '.fbsbx.com'))
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
            || (parse_url($url, PHP_URL_PORT) ?? 443) !== 443) {
            throw new DomainException('Meta no devolvio una URL de adjunto valida.');
        }
        $bytes = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $config['access_token']],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > 100 * 1024 * 1024) return 0;
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);
        if ($ok === false || $status !== 200 || $bytes === '') {
            throw new DomainException('No se pudo descargar el adjunto desde Meta. Puede haber vencido o no estar disponible.');
        }
        return ['bytes' => $bytes, 'mime' => (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream'];
    }

    public static function sendInboxMessage(array $config, string $phone, string $type, array $payload): string
    {
        self::assertConfigured($config);
        $response = self::request($config, 'POST', '/' . rawurlencode($config['phone_number_id']) . '/messages', [
            'messaging_product' => 'whatsapp',
            'to' => $phone,
            'type' => $type,
            $type => $payload,
        ]);
        $id = (string) ($response['messages'][0]['id'] ?? '');
        if ($id === '') {
            throw new RuntimeException('Meta no devolvio un identificador de mensaje. Verifica la entrega antes de volver a enviar.');
        }
        return $id;
    }

    private static function contextValue(array $context, string $variable): string
    {
        $aliases = [
            'nombre' => 'client_name',
            'razon_social' => 'razon_social',
            'codigo_cliente' => 'codigo_cliente',
            'plan' => 'plan_contratado',
            'telefono' => 'telefono_movil',
            'importe' => 'amount_label',
            'vencimiento' => 'due_date_label',
            'url_factura' => 'invoice_url',
        ];
        $key = $aliases[$variable] ?? $variable;
        $value = $context[$key] ?? ($key==='client_name'?($context['razon_social']??''):'');
        if (is_scalar($value)) {
            return trim((string) $value);
        }
        return '';
    }

    private static function request(array $config, string $method, string $path, ?array $payload = null, array $query = [], bool $multipart = false, ?string $rawBody = null): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('La extension cURL de PHP es necesaria para WhatsApp.');
        }

        if (preg_match('#^https://graph\.facebook\.com/#', $path)) {
            $url = $path;
        } else {
            $url = 'https://graph.facebook.com/' . rawurlencode((string) $config['graph_version']) . $path;
            if ($query) {
                $url .= '?' . http_build_query($query);
            }
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('No se pudo iniciar la conexion con Meta.');
        }

        $headers = [
            'Authorization: Bearer ' . (string) $config['access_token'],
            'Accept: application/json',
        ];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($rawBody !== null) {
            $options[CURLOPT_HTTPHEADER] = ['Authorization: OAuth '.(string)$config['access_token'],'Accept: application/json','Content-Type: application/octet-stream','file_offset: 0'];
            $options[CURLOPT_POSTFIELDS] = $rawBody;
        } elseif ($multipart) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        } elseif ($payload !== null) {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                throw new RuntimeException('No se pudo preparar la solicitud a Meta.');
            }
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POSTFIELDS] = $json;
        }
        curl_setopt_array($handle, $options);
        $raw = curl_exec($handle);
        $curlError = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);

        if (!is_string($raw)) {
            throw new WhatsAppApiException('No se pudo conectar con Meta: ' . $curlError, 0);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        if ($status < 200 || $status >= 300) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $message = trim((string) ($error['message'] ?? 'Error HTTP ' . $status . ' de Meta.'));
            $code = trim((string) ($error['code'] ?? ''));
            if ($code !== '') {
                $message .= ' (codigo ' . $code . ')';
            }
            throw new WhatsAppApiException($message, $status, $error);
        }

        return $decoded;
    }
}
