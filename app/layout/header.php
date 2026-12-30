<?php
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
$isWhatsAppInbox = $currentPage === 'whatsapp_inbox.php';
$currentUser = Auth::currentUser();
$isAdminUser = Auth::isAdmin();
$currentBranch = $currentUser && Database::configExists() ? BranchRepository::selected() : null;
$navItems = [
    'index.php' => 'Inicio',
    'clients.php' => 'Clientes',
    'prospects.php' => 'Contactos potenciales',
];
$templateItems = [
    ['href' => 'templates.php', 'label' => 'Campañas', 'pages' => ['templates.php', 'template_edit.php']],
    ['href' => 'invoice_templates.php', 'label' => 'Facturas', 'pages' => ['invoice_templates.php', 'invoice_template_edit.php']],
    ['href' => 'whatsapp_templates.php', 'label' => 'WhatsApp', 'pages' => ['whatsapp_templates.php','whatsapp_template_create.php']],
];
$campaignItems = [
    ['href' => 'send.php', 'label' => 'Crear Campaña', 'pages' => ['send.php']],
    ['href' => 'activity.php?kind=campaign', 'label' => 'Ver campañas', 'pages' => ['campaigns.php'], 'kind'=>'campaign'],
];
$invoiceItems = [
    ['href' => 'debt.php', 'label' => 'Avisos de deuda', 'pages' => ['debt.php']],
    ['href' => 'invoices.php', 'label' => 'Preparar Facturas', 'pages' => ['invoices.php']],
    ['href' => 'activity.php?kind=invoice', 'label' => 'Ver facturas', 'pages' => ['invoice_sends.php'], 'kind'=>'invoice'],
];
$configItems = [
    'users.php' => 'Usuarios',
    'roles.php' => 'Roles y permisos',
    'branches.php' => 'Sucursales',
    'smtp.php' => 'Correo saliente (SMTP)',
    'whatsapp.php' => 'WhatsApp / Meta',
    'config_db.php' => 'Base de datos',
    'purge.php' => 'Purgar historial',
];
$tailNavItems = [
    'activity.php' => 'Seguimiento de envíos',
];
$navItems = array_filter($navItems, static fn($href)=>AccessPolicy::canPage($href), ARRAY_FILTER_USE_KEY);
$tailNavItems = array_filter($tailNavItems, static fn($href)=>AccessPolicy::canPage($href), ARRAY_FILTER_USE_KEY);
$configItems = array_filter($configItems, static fn($href)=>AccessPolicy::canPage($href), ARRAY_FILTER_USE_KEY);
foreach (['templateItems','campaignItems','invoiceItems'] as $list) $$list=array_values(array_filter($$list, static fn($item)=>AccessPolicy::canPage($item['href'])));
$displayRole=$currentUser && $currentUser['role']!=='Admin' ? (Access::role((int)($currentUser['role_id']??0))['name']??'Sin rol') : 'Admin';
$isSubItemActive = static function (array $item) use ($currentPage): bool {
    if ($currentPage === 'activity.php' && isset($item['kind'])) return query_string('kind') === $item['kind'];
    if ($currentPage === 'queue.php' && isset($item['type'])) {
        $queueType = query_string('type');
        if ($queueType === '') {
            $queueType = UnifiedQueueService::TYPE_CAMPAIGNS;
        }

        return $queueType === (string) $item['type'];
    }

    return in_array($currentPage, $item['pages'] ?? [$item['href']], true);
};
$isGroupActive = static function (array $items) use ($isSubItemActive): bool {
    foreach ($items as $item) {
        if ($isSubItemActive($item)) {
            return true;
        }
    }

    return false;
};
$isTemplatesActive = $isGroupActive($templateItems);
$isCampaignsActive = $isGroupActive($campaignItems);
$isInvoicesActive = $isGroupActive($invoiceItems);
$isConfigActive = array_key_exists($currentPage, $configItems);
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle ?? APP_NAME) ?> | <?= APP_NAME ?></title>
    <link rel="icon" type="image/png" href="favicon.png">
    <link rel="stylesheet" href="assets/css/app.css">
    <link rel="stylesheet" href="assets/css/agility.css">
    <link rel="stylesheet" href="assets/css/usability.css?v=<?= filemtime(__DIR__.'/../../assets/css/usability.css') ?>">
    <link rel="stylesheet" href="assets/css/navigation.css?v=<?= (int)filemtime(__DIR__.'/../../assets/css/navigation.css') ?>">
    <script src="assets/js/sidebar.js?v=<?= (int)filemtime(__DIR__.'/../../assets/js/sidebar.js') ?>"></script>
    <link rel="stylesheet" href="assets/css/whatsapp-inbox.css?v=<?= (int) filemtime(__DIR__ . '/../../assets/css/whatsapp-inbox.css') ?>">
<script type="application/json" id="accessPermissions"><?= json_encode($currentUser ? Access::effective($currentUser) : [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <script src="assets/js/access.js" defer></script>
</head>
<body<?= $isWhatsAppInbox ? ' class="wa-inbox-page"' : '' ?>>
<a class="skip-link" href="#mainContent">Ir al contenido</a>
<div class="app-shell">
    <aside class="sidebar" id="appSidebar">
        <div class="sidebar-head">
            <a class="brand" href="index.php" data-wait>
                <span class="brand-mark"><img src="favicon.png" alt=""></span>
                <span>
                    <strong>SendMails</strong>
                </span>
            </a>
            <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="mainNav" aria-label="Abrir menu">
                <span></span>
                <span></span>
                <span></span>
            </button>
        </div>
        <nav class="nav" id="mainNav">
            <?php foreach ($navItems as $href => $label): ?>
                <a href="<?= e($href) ?>" class="<?= $currentPage === $href && ($href !== 'activity.php' || query_string('kind') === '') ? 'active' : '' ?>" data-wait><?= e($label) ?></a>
            <?php endforeach; ?>
            <?php if ($currentUser && Auth::can('inbox.view')): ?>
                <a href="whatsapp_bot.php" class="<?= $currentPage==='whatsapp_bot.php'?'active':'' ?>">Bot WhatsApp</a>
                <a href="whatsapp_inbox.php" class="<?= $isWhatsAppInbox ? 'active' : '' ?>">Bandeja de WhatsApp <span id="wa-unread" hidden></span></a>
            <?php endif; ?>

            <?php if ($templateItems): ?><div class="nav-group <?= $isTemplatesActive ? 'open active' : '' ?>" data-nav-group>
                <button class="nav-group-toggle" type="button" aria-expanded="<?= $isTemplatesActive ? 'true' : 'false' ?>">
                    <span>Plantillas</span>
                </button>
                <div class="nav-submenu">
                    <?php foreach ($templateItems as $item): ?>
                        <a href="<?= e($item['href']) ?>" class="<?= $isSubItemActive($item) ? 'active' : '' ?>" data-wait><?= e($item['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php endif; ?>
            <?php if ($campaignItems): ?><div class="nav-group <?= $isCampaignsActive ? 'open active' : '' ?>" data-nav-group>
                <button class="nav-group-toggle" type="button" aria-expanded="<?= $isCampaignsActive ? 'true' : 'false' ?>">
                    <span>Campañas</span>
                </button>
                <div class="nav-submenu">
                    <?php foreach ($campaignItems as $item): ?>
                        <a href="<?= e($item['href']) ?>" class="<?= $isSubItemActive($item) ? 'active' : '' ?>" data-wait><?= e($item['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php endif; ?>
            <?php if ($invoiceItems): ?><div class="nav-group <?= $isInvoicesActive ? 'open active' : '' ?>" data-nav-group>
                <button class="nav-group-toggle" type="button" aria-expanded="<?= $isInvoicesActive ? 'true' : 'false' ?>">
                    <span>Facturas</span>
                </button>
                <div class="nav-submenu">
                    <?php foreach ($invoiceItems as $item): ?>
                        <a href="<?= e($item['href']) ?>" class="<?= $isSubItemActive($item) ? 'active' : '' ?>" data-wait><?= e($item['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php endif; ?>
            <?php foreach ($tailNavItems as $href => $label): ?>
                <a href="<?= e($href) ?>" class="<?= $currentPage === $href && ($href !== 'activity.php' || query_string('kind') === '') ? 'active' : '' ?>" data-wait><?= e($label) ?></a>
            <?php endforeach; ?>

            <?php if ($configItems): ?>
                <div class="nav-group <?= $isConfigActive ? 'open active' : '' ?>" data-nav-group>
                    <button class="nav-group-toggle" type="button" aria-expanded="<?= $isConfigActive ? 'true' : 'false' ?>">
                        <span>Configuracion</span>
                    </button>
                    <div class="nav-submenu">
                        <?php foreach ($configItems as $href => $label): ?>
                            <a href="<?= e($href) ?>" class="<?= $currentPage === $href ? 'active' : '' ?>" data-wait><?= e($label) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </nav>
    </aside>
    <main class="main" id="mainContent" tabindex="-1">
        <header class="topbar">
            <div class="page-heading">
                <button id="sidebar-toggle" class="sidebar-toggle" type="button" aria-controls="appSidebar" aria-expanded="true" title="Ocultar menú lateral">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M9 4v16M13 9l3 3-3 3"></path></svg>
                    <span>Ocultar menú</span>
                </button>
                <div class="page-title">
                <h1><?= e($pageTitle ?? APP_NAME) ?></h1>
                <?php if (!empty($pageSubtitle)): ?>
                    <p><?= e($pageSubtitle) ?></p>
                <?php endif; ?>
                </div>
            </div>
            <?php if ($currentUser): ?>
                <div class="topbar-user">
                    <?php if (Auth::can('inbox.view')): ?><button class="btn small secondary" id="wa-notifications" type="button" data-user="<?= (int) $currentUser['id'] ?>">Alertas WhatsApp</button><?php endif; ?>
                    <?php if ($currentBranch): ?>
                        <?php if (Auth::can('worker.view')) require __DIR__ . '/service_control.php'; ?>
                        <a class="topbar-branch" href="branch_select.php" data-wait title="Cambiar sucursal">
                            <?= e((string) $currentBranch['name']) ?>
                        </a>
                    <?php endif; ?>
                    <details class="account-menu"><summary aria-label="Mi cuenta: <?= e($currentUser['full_name']) ?>"><?= e($currentUser['full_name']) ?> · <?= e($displayRole) ?></summary><div class="account-actions">
                    <a class="topbar-icon-action" href="change_password.php" data-wait title="Cambiar contraseña" aria-label="Cambiar contraseña">Cambiar contraseña
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <circle cx="8" cy="15" r="3"></circle>
                            <path d="M10.6 13.4 18 6"></path>
                            <path d="M16.2 7.8 18.8 10.4"></path>
                            <path d="M13.9 10.1 16 12.2"></path>
                        </svg>
                    </a>
                    <a class="topbar-icon-action" href="logout.php" title="Cerrar sesión" aria-label="Cerrar sesión">Cerrar sesión
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M10 5H6.75A1.75 1.75 0 0 0 5 6.75v10.5c0 .97.78 1.75 1.75 1.75H10"></path>
                            <path d="M15 8l4 4-4 4"></path>
                            <path d="M19 12H9"></path>
                        </svg>
                    </a>
                    </div></details>
                </div>
            <?php endif; ?>
        </header>
        <?php if ($currentUser): ?>
            <div id="wa-notice" class="wa-notice" role="status" hidden></div>
            <script src="assets/js/whatsapp-alerts.js" defer></script>
        <?php endif; ?>

        <?php if($currentUser && $currentBranch && Auth::can('campaign.prepare') && !($currentPage==='whatsapp_bot.php' && query_string('source')==='branch')): ?>
            <section id="wa-template-notices" aria-label="Estado de plantillas WhatsApp" aria-live="polite" data-branch="<?= (int)$currentBranch['id'] ?>" data-csrf="<?= e(csrf_token()) ?>" hidden></section>
            <script src="assets/js/whatsapp-template-status.js?v=<?= (int)filemtime(__DIR__.'/../../assets/js/whatsapp-template-status.js') ?>" defer></script>
        <?php endif; ?>

        <?php foreach (flashes() as $item): ?>
            <div class="alert <?= e($item['type']) ?>"><?= e($item['message']) ?></div>
        <?php endforeach; ?>
