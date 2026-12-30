param([switch]$DebtOnly, [switch]$BotOnly, [switch]$Browser, [switch]$Smoke, [switch]$AccessOnly, [switch]$AccessBrowser, [switch]$InboxOnly, [switch]$ProspectsOnly, [switch]$MailOnly, [switch]$WhatsAppPreviewOnly, [switch]$CampaignMediaOnly, [switch]$TemplateEditOnly, [switch]$WhatsAppBrowserOnly, [switch]$TemplateCreateOnly, [ValidateSet('.\SQLEXPRESS','(localdb)\SendMailsTests')][string]$SqlServer='.\SQLEXPRESS')
$Browser = $Browser -or $Smoke
$ErrorActionPreference='Stop'
$project=Split-Path -Parent $PSScriptRoot
$testName='SendMails_Agility_Test_'+[guid]::NewGuid().ToString('N').Substring(0,12)
$server=$null
$created=$false
$previousDatabase=$env:SENDMAILS_TEST_DATABASE
$previousTestServer=$env:SENDMAILS_TEST_SERVER
$noTransport='mail,fsockopen,pfsockopen,stream_socket_client,curl_exec,exec,shell_exec,system,passthru,proc_open,popen'
function Run-Php([string]$File) {
    & php -d ('disable_functions='+$noTransport) (Join-Path $PSScriptRoot $File)
    if ($LASTEXITCODE -ne 0) { throw ('Fallo: '+$File) }
}
Push-Location $project
try {
    Run-Php 'whatsapp_template_create_validation.php'
    Run-Php 'whatsapp_template_create_permissions.php'
    Run-Php 'whatsapp_inbox_media.php'
    $env:SENDMAILS_TEST_SERVER=$SqlServer
    & sqlcmd -S $SqlServer -E -C -b -Q "CREATE DATABASE [$testName]"
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo crear la base temporal local.' }
    $created=$true
    $env:SENDMAILS_TEST_DATABASE=$testName
    if ($DebtOnly) {
        Run-Php 'integration.php'
        Run-Php 'debt_screen.php'
        & python (Join-Path $PSScriptRoot 'debt_screen.py')
        if ($LASTEXITCODE -ne 0) { throw 'Error en pantalla de deuda' }
        & php (Join-Path $PSScriptRoot 'debt_screen.php') verify
        if ($LASTEXITCODE -ne 0) { throw 'Error en colas de deuda' }
        return
    }
    Run-Php 'bot.php'
    if ($BotOnly) {
        Run-Php 'access.php'
        Run-Php 'smoke_setup.php'
        Run-Php 'bot_setup.php'
        $log=Join-Path $env:TEMP $testName
        $server=Start-Process -FilePath (Get-Command php).Source -ArgumentList @('-d',('disable_functions='+$noTransport),'-S','127.0.0.1:8794','tests/fixture_router.php') -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput ($log+'.out') -RedirectStandardError ($log+'.err') -PassThru
        Start-Sleep -Seconds 1
        if ($server.HasExited) { throw 'Servidor de pruebas no disponible.' }
        & node (Join-Path $PSScriptRoot 'bot_http.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Falló la prueba HTTP del bot.' }
        if ($Browser) {
            & node (Join-Path $PSScriptRoot 'bot_browser.cjs')
            if ($LASTEXITCODE -ne 0) { throw 'Falló la prueba visual del constructor.' }
        }
        if (Select-String -LiteralPath ($log+'.err') -Pattern 'PHP (Warning|Fatal|Parse|Deprecated|Notice)' -Quiet) { throw 'Errores PHP en el bot.' }
        return
    }
    if ($TemplateCreateOnly) {
        Run-Php 'integration.php'; Run-Php 'whatsapp_template_create.php'
        if ($Browser) {
            Run-Php 'smoke_setup.php'
            $log=Join-Path $env:TEMP ($testName+'-template-create-http')
            $server=Start-Process -FilePath (Get-Command php).Source -ArgumentList @('-d',('disable_functions='+$noTransport),'-S','127.0.0.1:8765','tests/smoke_router.php') -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput ($log+'.out') -RedirectStandardError ($log+'.err') -PassThru
            Start-Sleep -Milliseconds 500
            if ($server.HasExited) { throw 'No se pudo iniciar el servidor de creación de plantillas.' }
            & node (Join-Path $PSScriptRoot 'browser_whatsapp_template_http.cjs')
            if ($LASTEXITCODE -ne 0) { throw 'Falló el flujo HTTP de creación de plantillas.' }
            if (Select-String -LiteralPath ($log+'.err') -Pattern 'PHP (Warning|Fatal|Parse|Deprecated|Notice)' -Quiet) { throw 'PHP registró errores en la creación de plantillas.' }
        }
        return
    }
    if ($TemplateEditOnly) { Run-Php 'integration.php'; Run-Php 'whatsapp_template_edit.php'; return }
    if ($CampaignMediaOnly) { Run-Php 'integration.php'; Run-Php 'campaign_media.php'; return }
    if ($WhatsAppPreviewOnly) { Run-Php 'integration.php'; Run-Php 'whatsapp_campaign_preview.php'; return }
    if ($MailOnly) {
        Run-Php 'smtp_reuse_test.php'
        Run-Php 'campaign_attachments_test.php'
        & python (Join-Path $PSScriptRoot 'smtp_transport_test.py')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba del transporte SMTP local.' }
        Run-Php 'integration.php'
        Run-Php 'prospects.php'
        Run-Php 'worker_pipeline.php'
        Run-Php 'whatsapp_pipeline.php'
        return
    }
    if ($ProspectsOnly) { Run-Php 'integration.php'; Run-Php 'prospects.php'; return }
    if ($InboxOnly) { Run-Php 'access.php'; Run-Php 'whatsapp_inbox.php'; return }
    if ($AccessOnly) { Run-Php 'access.php'; Run-Php 'access_legacy.php'; return }
    if ($WhatsAppBrowserOnly) {
        Run-Php 'integration.php'
        Run-Php 'whatsapp_template_edit.php'
        Run-Php 'smoke_setup.php'
        Run-Php 'whatsapp_campaign_preview.php'
        $log=Join-Path $env:TEMP ($testName+'-whatsapp-http')
        $phpExe=(Get-Command php).Source
        $server=Start-Process -FilePath $phpExe -ArgumentList @('-d',('disable_functions='+$noTransport),'-S','127.0.0.1:8765','tests/smoke_router.php') -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput ($log+'.out') -RedirectStandardError ($log+'.err') -PassThru
        Start-Sleep -Milliseconds 500
        if ($server.HasExited) { throw 'No se pudo iniciar el servidor de WhatsApp.' }
        & node (Join-Path $PSScriptRoot 'browser_whatsapp_preview.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo el compositor WhatsApp en navegador.' }
        if (Select-String -LiteralPath ($log+'.err') -Pattern 'PHP (Warning|Fatal|Parse|Deprecated|Notice)' -Quiet) { throw 'PHP registro errores en el compositor WhatsApp.' }
        Run-Php 'worker_pipeline.php'
        Run-Php 'whatsapp_pipeline.php'
        Run-Php 'whatsapp_inbox.php'
        Write-Output 'WHATSAPP BROWSER OK: modos de texto, permisos, aprobacion simulada y worker.'
        return
    }
    if ($AccessBrowser) {
        Run-Php 'integration.php'
        Run-Php 'whatsapp_template_edit.php'
        Run-Php 'campaign_media.php'
        Run-Php 'whatsapp_campaign_preview.php'
        Run-Php 'whatsapp_events.php'
        Run-Php 'access.php'
        Run-Php 'access_legacy.php'
        Run-Php 'prospects.php'
        Run-Php 'smoke_setup.php'
        $log=Join-Path $env:TEMP ($testName+'-access-http')
        $phpExe=(Get-Command php).Source
        $server=Start-Process -FilePath $phpExe -ArgumentList @('-d',('disable_functions='+$noTransport),'-S','127.0.0.1:8765','tests/smoke_router.php') -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput ($log+'.out') -RedirectStandardError ($log+'.err') -PassThru
        Start-Sleep -Milliseconds 500
        if ($server.HasExited) { throw 'No se pudo iniciar el servidor de permisos.' }
        & node (Join-Path $PSScriptRoot 'browser_smoke.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo el smoke test de compatibilidad.' }
        & node (Join-Path $PSScriptRoot 'browser_access.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo el navegador de permisos.' }
        & node (Join-Path $PSScriptRoot 'browser_usability.cjs') --verify --smoke
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la revision de usabilidad.' }
        & node (Join-Path $PSScriptRoot 'browser_prospects.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo el navegador de contactos potenciales.' }
        Run-Php 'whatsapp_campaign_preview.php'
        & node (Join-Path $PSScriptRoot 'browser_whatsapp_preview.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la vista previa de WhatsApp.' }
        if (Select-String -LiteralPath ($log+'.err') -Pattern 'PHP (Warning|Fatal|Parse|Deprecated|Notice)' -Quiet) { throw 'PHP registro errores en la prueba de permisos.' }
        Run-Php 'worker_pipeline.php'
        Run-Php 'whatsapp_pipeline.php'
        Run-Php 'whatsapp_inbox.php'
        Write-Output 'ACCESS BROWSER OK: compatibilidad y permisos, sin errores PHP.'
        return
    }
    Run-Php 'smtp_reuse_test.php'
    Run-Php 'campaign_attachments_test.php'
    Run-Php 'invoice_selection.php'
    Run-Php 'integration.php'
    Run-Php 'access.php'
    Run-Php 'access_legacy.php'
    Run-Php 'invoice_select_all.php'
    Run-Php 'campaign_select_all.php'
    Run-Php 'mixed_collations.php'
    Run-Php 'pagination.php'
    Run-Php 'activity_performance.php'
    Run-Php 'history_performance.php'
    Run-Php 'campaign_preparation.php'
    Run-Php 'edge_cases.php'
    Run-Php 'prospects.php'
    Run-Php 'management_lists.php'
    Run-Php 'whatsapp_events.php'
    Run-Php 'whatsapp_diagnostics.php'
    Run-Php 'whatsapp_template_payload.php'
    Run-Php 'whatsapp_campaign_preview.php'
    Run-Php 'campaign_media.php'
    Run-Php 'whatsapp_template_edit.php'
    Run-Php 'worker_dispatch.php'
    Run-Php 'purge.php'
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'deploy.ps1')
    if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de despliegue.' }
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot 'updater.ps1')
    if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba del actualizador.' }
    if ($Browser) {
        $log=Join-Path $env:TEMP ($testName+'-http')
        $phpExe=(Get-Command php).Source
        $server=Start-Process -FilePath $phpExe -ArgumentList @('-d',('disable_functions='+$noTransport),'-S','127.0.0.1:8765','tests/fixture_router.php') -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput ($log+'.out') -RedirectStandardError ($log+'.err') -PassThru
        Start-Sleep -Milliseconds 500
        if ($server.HasExited) { throw 'No se pudo iniciar el servidor de pruebas.' }
        & node (Join-Path $PSScriptRoot 'browser.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba del navegador.' }
        & node (Join-Path $PSScriptRoot 'browser_attachments.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de vista previa de adjuntos.' }
        & node (Join-Path $PSScriptRoot 'browser_purge_errors.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de errores de purga.' }
        & node (Join-Path $PSScriptRoot 'browser_operations.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de control y purga.' }
        & node (Join-Path $PSScriptRoot 'browser_html_xlsx.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de plantillas HTML y exportaciones XLSX.' }
        & php -d ('disable_functions='+$noTransport) (Join-Path $PSScriptRoot 'whatsapp_diagnostics.php') --browser
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la preparación de diagnósticos WhatsApp.' }
        & node (Join-Path $PSScriptRoot 'browser_whatsapp_diagnostics.cjs')
        if ($LASTEXITCODE -ne 0) { throw 'Fallo el historial de WhatsApp en navegador.' }
        if ($Smoke) {
            Stop-Process -Id $server.Id -Force
            Run-Php 'smoke_setup.php'
            $server=Start-Process -FilePath $phpExe -ArgumentList @('-d',('disable_functions='+$noTransport),'-S','127.0.0.1:8765','tests/smoke_router.php') -WorkingDirectory $project -WindowStyle Hidden -RedirectStandardOutput ($log+'-smoke.out') -RedirectStandardError ($log+'-smoke.err') -PassThru
            Start-Sleep -Milliseconds 500
            if ($server.HasExited) { throw 'No se pudo iniciar el servidor de smoke test.' }
            & node (Join-Path $PSScriptRoot 'browser_smoke.cjs')
            if ($LASTEXITCODE -ne 0) { throw 'Fallo el smoke test completo.' }
            & node (Join-Path $PSScriptRoot 'browser_usability.cjs') --verify --smoke
            if ($LASTEXITCODE -ne 0) { throw 'Fallo la revision de usabilidad.' }
            & node (Join-Path $PSScriptRoot 'browser_access.cjs')
            if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de roles y permisos en navegador.' }
            & node (Join-Path $PSScriptRoot 'browser_prospects.cjs')
            if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de contactos potenciales en navegador.' }
            if (Select-String -LiteralPath ($log+'-smoke.err') -Pattern 'PHP (Warning|Fatal|Parse|Deprecated|Notice)' -Quiet) {
                throw ('PHP registro errores durante el smoke test: '+$log+'-smoke.err')
            }
            Write-Output 'SMOKE PHP LOG OK: sin warnings, errores fatales ni avisos de PHP.'
        }
    }
    Run-Php 'worker_pipeline.php'
    Run-Php 'whatsapp_template_create.php'
    Run-Php 'whatsapp_pipeline.php'
    Run-Php 'whatsapp_inbox.php'
    Write-Output 'TODAS LAS PRUEBAS OK. Solo datos ficticios; sin transportes externos ni tareas reales.'
} finally {
    if ($server -and !$server.HasExited) { Stop-Process -Id $server.Id -Force }
    if ($created -and $testName -match '^SendMails_Agility_Test_[a-f0-9]{12}$') {
        & sqlcmd -S $SqlServer -E -C -b -Q "ALTER DATABASE [$testName] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE [$testName]"
        if ($LASTEXITCODE -ne 0) { Write-Warning ('No se pudo eliminar la base temporal '+$testName) }
        $tempRoot=[IO.Path]::GetFullPath($env:TEMP).TrimEnd('\')
        $testStorage=[IO.Path]::GetFullPath((Join-Path $tempRoot $testName))
        if ($testStorage.StartsWith($tempRoot+'\',[StringComparison]::OrdinalIgnoreCase) -and (Split-Path -Leaf $testStorage) -eq $testName) {
            if (Test-Path -LiteralPath $testStorage) { Remove-Item -LiteralPath $testStorage -Recurse -Force }
        } else { throw 'Ruta temporal inesperada; no se elimino.' }
    }
    $env:SENDMAILS_TEST_DATABASE=$previousDatabase
    $env:SENDMAILS_TEST_SERVER=$previousTestServer
    Pop-Location
}
