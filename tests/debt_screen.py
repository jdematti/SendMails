import os, re, subprocess
from playwright.sync_api import sync_playwright

assert re.fullmatch(r'SendMails_Agility_Test_[a-f0-9]{12}', os.environ['SENDMAILS_TEST_DATABASE'])
server = subprocess.Popen(['php','-d','disable_functions=mail,fsockopen,pfsockopen,stream_socket_client,curl_exec,exec,shell_exec,system,passthru,proc_open,popen','-S','127.0.0.1:8797','tests/fixture_router.php'], creationflags=subprocess.CREATE_NO_WINDOW)
try:
    with sync_playwright() as pw:
        b=pw.chromium.launch(channel='msedge',headless=True)
        p=b.new_page()
        p.route('**/*',lambda r:r.continue_() if r.request.url.startswith('http://127.0.0.1:8797/') else r.abort())
        p.on('pageerror',lambda e: print('JS',e))
        p.set_default_timeout(6000)
        try:
            if server.poll() is not None: raise RuntimeError('Servidor no disponible')
            p.goto('http://127.0.0.1:8797/debt.php')
            p.wait_for_selector('#debtRows input')
            assert '53 de 53' in p.inner_text('#summary')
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
