const {chromium}=require(process.env.SENDMAILS_PLAYWRIGHT || 'playwright');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
assert.match(process.env.SENDMAILS_TEST_DATABASE||'',/^SendMails_Agility_Test_[a-f0-9]{12}$/);
(async()=>{
    const browser=await chromium.launch({channel:'msedge'});
    try {
        const page=await browser.newPage({baseURL:'http://127.0.0.1:'+Number(process.env.SENDMAILS_FIXTURE_PORT||8765)});
        page.setDefaultTimeout(10000);
        await page.goto('/activity.php?kind=campaign&channel=whatsapp');
        await page.getByText('Diagnóstico 45',{exact:true}).first().click();
        const grid=page.locator('#recipientResults');
        await grid.waitFor();
        assert.equal(await grid.locator('.wa-diagnostic').count(),45);
        assert.equal(await grid.locator('.wa-warning').count(),1);
        const row=grid.locator('tr').filter({has:page.locator('.wa-warning')});
        await row.locator('summary').click();
        assert.match(await row.innerText(),/Detalle original 131026/);
        const [file]=await Promise.all([page.waitForEvent('download'),grid.locator('a[href*="export=xlsx"]').click()]);
        const verify=`
            require "vendor/autoload.php";
            $rows=PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1])->getActiveSheet()->toArray();
            $head=array_shift($rows);
            foreach ($rows as $r) {
                $item=array_combine($head,$r);
                $codes[]=$item['Código Meta'];
                if (empty($item['Clasificación']) || empty($item['Descripción del error']) || empty($item['Acción recomendada'])
                    || !str_contains($item['Detalle técnico original'],'Detalle original')) exit(1);
            }
            echo json_encode(array_count_values($codes));`;
        const counts=JSON.parse(execFileSync('php',['-r',verify,await file.path()],{encoding:'utf8'}));
        assert.deepEqual(counts,{131026:42,130472:2,131049:1});
        await row.getByRole('link',{name:/Historial de fallos/}).click();
        await grid.getByRole('heading',{name:'Historial de WhatsApp'}).waitFor();
        assert.equal(await grid.locator('tbody tr').count(),3);
        assert.equal(await grid.locator('.wa-warning').count(),3);
        console.log('WHATSAPP DIAGNOSTICS UI OK · detalle, historial y XLSX de 45 filas');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1});
