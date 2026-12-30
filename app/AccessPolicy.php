<?php
declare(strict_types=1);

/** Explicit route catalog. Unknown private routes are denied. */
final class AccessPolicy
{
    public static function pagePermission(string $page): ?string
    {
        $map=[
            'index.php'=>'','branch_select.php'=>'','change_password.php'=>'','logout.php'=>'',
            'users.php'=>'admin.users','user_edit.php'=>'admin.users','roles.php'=>'admin.roles',
            'branches.php'=>'admin.branches','branch_edit.php'=>'admin.branches','smtp.php'=>'admin.smtp',
            'whatsapp_bot.php'=>'inbox.view','whatsapp.php'=>'admin.meta','config_db.php'=>'admin.database','purge.php'=>'history.preview',
            'prospects.php'=>'prospects.view','prospect_edit.php'=>'prospects.view','prospect_import.php'=>'prospects.view',
            'clients.php'=>'clients.view','send.php'=>'campaign.prepare','debt.php'=>'campaign.prepare','invoices.php'=>'invoice.prepare',
            'compose.php'=>'campaign.prepare','compose_api.php'=>'','campaign_media.php'=>'','whatsapp_template_status.php'=>'campaign.prepare',
            'templates.php'=>'templates.campaign.view','template_edit.php'=>'templates.campaign.view',
            'invoice_templates.php'=>'templates.invoice.view','invoice_template_edit.php'=>'templates.invoice.view',
            'whatsapp_templates.php'=>'templates.whatsapp.view','attachment_preview.php'=>'templates.campaign.view',
            'whatsapp_inbox.php'=>'inbox.view','whatsapp_inbox_api.php'=>'inbox.view',
            'whatsapp_template_create.php'=>'templates.whatsapp.view','whatsapp_template_create_api.php'=>'templates.whatsapp.view',
            'activity.php'=>'history.view','logs.php'=>'history.view','queue.php'=>'history.view',
            'campaigns.php'=>'campaign.view','invoice_sends.php'=>'invoice.view','invoice_queue.php'=>'invoice.view',
            'invoice_export.php'=>'invoice.export','queue_process_step.php'=>'history.view','invoice_process_step.php'=>'history.view',
            'worker_control.php'=>'worker.view','grid_export.php'=>'',
        ];
        return $map[$page]??null;
    }
    public static function canPage(string $href): bool {
        $p=self::pagePermission(basename(explode('?', $href)[0]));
        return $p!==null && ($p==='' || Auth::can($p));
    }
    public static function enforce(string $page): void {
        $permission=self::pagePermission($page);
        Auth::requirePermission($permission??'__unknown_route');
        if($page==='campaign_media.php') {
            $kind=query_string('kind','campaign');
            Auth::requirePermission($kind==='template'?'templates.whatsapp.view':(in_array($kind,['campaign','invoice'],true)?$kind.'.prepare':'__invalid_kind'));
            if($kind==='template' && ($_SERVER['REQUEST_METHOD']??'GET')==='POST') Auth::requirePermission('templates.whatsapp.create');
        }
        if(in_array($page,['send.php','compose.php'],true) && query_string('source')==='prospects') Auth::requirePermission('prospects.view');
        if($page==='prospect_import.php') Auth::requirePermission('prospects.import');
        if($page==='prospect_edit.php') Auth::requirePermission((int)query_string('id')>0?'prospects.edit':'prospects.create');
        $post=($_SERVER['REQUEST_METHOD']??'GET')==='POST';
        if(!$post) return;
        $action=post_string('action');
        switch($page) {
            case 'whatsapp_template_create_api.php':
                Auth::requirePermission(['save'=>'templates.whatsapp.create','submit'=>'templates.whatsapp.publish','check'=>'templates.whatsapp.view'][$action]??'__invalid_action'); break;
            case 'clients.php': Auth::requirePermission('clients.exclude'); break;
            case 'users.php': Auth::requirePermission('admin.settings'); break;
            case 'template_edit.php': case 'invoice_template_edit.php':
                $prefix='templates.'.($page==='template_edit.php'?'campaign':'invoice');
                Auth::requirePermission($prefix.'.draft');
                Auth::requirePermission($prefix.'.'.($action==='save_draft'?'draft':($action==='send_preview'?'test':'publish'))); break;
            case 'whatsapp_templates.php': Auth::requirePermission('templates.whatsapp.'.($action==='sync'?'sync':'edit')); break;
            case 'purge.php': Auth::requirePermission($action==='confirm'?'history.purge':'history.preview'); break;
            case 'campaigns.php': case 'invoice_sends.php':
                self::batch($page==='campaigns.php'?'campaign':'invoice',post_string('channel','email'),$action); break;
            case 'whatsapp_inbox_api.php':
                $action=query_string('action','summary');
                Auth::requirePermission(match($action){'read'=>'inbox.view','quick_save'=>'inbox.manage',default=>'inbox.'.$action}); break;
        }
    }
    public static function batch(string $kind,string $channel,string $action): void {
        if(!in_array($kind,['campaign','invoice'],true) || !in_array($channel,['email','whatsapp'],true) || !in_array($action,['pause','resume','stop','delete'],true)) {
            Auth::requirePermission('__invalid_action'); return;
        }
        if($channel==='whatsapp' && $action==='delete') { Auth::requirePermission('__invalid_action'); return; }
        Auth::requirePermission($kind.'.'.$channel.'.'.$action);
    }
    public static function send(string $kind,array $input): void {
        Auth::requirePermission($kind.'.prepare');
        foreach(['email','whatsapp'] as $channel) if(($input['channel']??'email')===$channel || ($input['channel']??'')==='both') {
            Auth::requirePermission($kind.'.'.$channel.'.send');
            if(!empty($input['scheduled_at']) && strtotime($input['scheduled_at'])>time()) Auth::requirePermission($kind.'.'.$channel.'.schedule');
        }
    }
}
