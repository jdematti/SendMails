<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/WhatsAppBusinessService.php';
require __DIR__ . '/../app/WhatsAppRepository.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$prefix = 'https://facturas.example.org/?l=a%3D&f=';
$template = [
    'name' => 'envio_de_facturas',
    'language' => 'es_AR',
    'category' => 'UTILITY',
    'body_variables_json' => '["client_name","amount_label","invoice_url"]',
    'components_json' => json_encode([
        ['type' => 'HEADER', 'format' => 'IMAGE'],
        ['type' => 'BODY', 'text' => 'Hola {{nombre}}. Importe {{importe}}, vence {{vencimiento}}.'],
        ['type' => 'FOOTER', 'text' => 'Gracias'],
        ['type' => 'BUTTONS', 'buttons' => [
            ['type' => 'URL', 'url' => 'https://example.org/ayuda'],
            ['type' => 'URL', 'url' => $prefix . '{{1}}'],
        ]],
    ], JSON_THROW_ON_ERROR),
];
$config = ['template_header_image_url' => 'https://example.org/logo.png'];
$context = ['client_name' => 'Cliente demo', 'amount_label' => '27.500,00',
    'due_date_label' => '04/12/2026', 'invoice_url' => $prefix . 'fact%2B%3D'];
$payload = WhatsAppBusinessService::buildTemplatePayload($config, $template, $context);
expect($payload['components'] === [
    ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $config['template_header_image_url']]]]],
    ['type' => 'body', 'parameters' => [
        ['type' => 'text', 'text' => 'Cliente demo', 'parameter_name' => 'nombre'],
        ['type' => 'text', 'text' => '27.500,00', 'parameter_name' => 'importe'],
        ['type' => 'text', 'text' => '04/12/2026', 'parameter_name' => 'vencimiento'],
    ]],
    ['type' => 'button', 'sub_type' => 'url', 'index' => '1', 'parameters' => [['type' => 'text', 'text' => 'fact%2B%3D']]],
], 'El payload de la factura no coincide.');

foreach ([
    [[], $context, 'logo'],
    [$config, array_replace($context, ['invoice_url' => 'https://example.org/otra-factura']), 'parte fija'],
] as [$settings, $data, $message]) {
    try {
        WhatsAppBusinessService::buildTemplatePayload($settings, $template, $data);
        throw new LogicException('Se esperaba un error de configuracion.');
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), $message), 'Error de configuracion inesperado.');
    }
}

$template['body_variables_json'] = '["client_name"]';
$template['components_json'] = '[{"type":"BODY","text":"Hola {{1}}"}]';
$payload = WhatsAppBusinessService::buildTemplatePayload([], $template, $context);
expect($payload['components'] === [
    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Cliente demo']]],
], 'Cambio el formato de una plantilla posicional.');
echo "Plantillas WhatsApp OK: nombres, fecha, logo, boton, validaciones y formato posicional.\n";
