import os, re, subprocess
from playwright.sync_api import sync_playwright

assert re.fullmatch(r'SendMails_Agility_Test_[a-f0-9]{12}', os.environ['SENDMAILS_TEST_DATABASE'])
server = subprocess.Popen(['php','-d','disable_functions=mail,fsockopen,pfsockopen,stream_socket_client,curl_exec,exec,shell_exec,system,passthru,proc_open,popen','-S','127.0.0.1:8797','tests/fixture_router.php'], creationflags=subprocess.CREATE_NO_WINDOW)
try:
    with sync_playwright() as pw:
        b=pw.chromium.launch(channel='msedge',headless=True)
        p=b.new_page()
        p.route('**/*',lambda r:r.continue_() if r.request.url.startswith('http://127.0.0.1:8797/') else r.abort())
        waits=[]
        def check_wait(route):
            action=route.request.post_data_json['action']
            if action.startswith('debt_'):
                waits.append((action,p.is_visible('#waitModal.show'),p.inner_text('#waitModal')))
                if action=='debt_list' and len(waits)==2:
                    route.fulfill(status=400,json={'ok':False,'error':'Error simulado'})
                    return
            route.continue_()
        p.route('**/compose_api.php',check_wait)
        p.on('pageerror',lambda e: print('JS',e))
        p.set_default_timeout(6000)
        try:
            if server.poll() is not None: raise RuntimeError('Servidor no disponible')
            p.goto('http://127.0.0.1:8797/debt.php')
            p.wait_for_selector('#debtRows input')
            assert waits[0][1] and 'Consultando facturas' in waits[0][2]
            assert p.is_hidden('#waitModal')
            p.click('#refresh')
            p.wait_for_selector('#debtStatus.alert')
            assert p.is_hidden('#waitModal') and 'Error simulado' in p.inner_text('#debtStatus')
            assert '53 de 53' in p.inner_text('#summary')
            original=p.input_value('#debtFrom')
            assert '$220,50' in p.locator('#debtRows tr').first.inner_text()
            for start,count,total in [('2000-01-01',54,'$520,50'),(original,53,'$220,50')]:
                p.fill('#debtFrom',start)
                assert p.is_disabled('#review')
                p.click('#refresh')
                p.wait_for_function("!document.getElementById('debtApp').inert")
                assert f'{count} de {count}' in p.inner_text('#summary')
                assert total in p.locator('#debtRows tr').first.inner_text()
            p.click('#next')
            assert p.locator('#debtRows input:checked').count()==3
            p.click('#none')
            p.click('#prev')
            p.click('#debtRows input >> nth=0')
            p.click('#debtRows input >> nth=1')
            assert '2 de 53' in p.inner_text('#summary')
            p.click('#refresh')
            p.wait_for_function("!document.getElementById('debtApp').inert")
            assert '2 de 53' in p.inner_text('#summary')
            for channel in ['email','whatsapp','both']:
                p.select_option('#channel',channel)
                if channel=='both':
                    p.select_option('#when','later')
                    p.fill('#schedule','2099-01-15T12:30')
                p.click('#review')
                p.wait_for_selector('#check')
                assert p.locator('#example option').count()==2
                if channel!='whatsapp':
                    assert '$220,50' in p.frame_locator('#mailPreview').locator('tfoot').inner_text()
                if channel!='email':
                    assert '$220,50' in p.inner_text('#waPreview')
                p.select_option('#example','2')
                p.wait_for_function("!document.getElementById('debtApp').inert")
                assert not p.inner_text('#debtStatus')
                if channel!='whatsapp':
                    assert '$110,25' in p.frame_locator('#mailPreview').locator('tfoot').inner_text()
                if channel!='email':
                    assert '$110,25' in p.inner_text('#waPreview') and 'OTRA' not in p.inner_text('#waPreview')
                if channel!='both': p.click('#back')
            assert all(visible for _,visible,_ in waits)
            p.click('#confirm')
            p.wait_for_url('**/activity.php?**')
            print('OK selección, exclusiones, vista previa, programación y confirmación')
        except Exception:
            print(p.locator('body').inner_text()[:900])
            raise
        finally:
            b.close()
finally:
    server.terminate()
    server.wait()
