import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.SPEEDBOX_TEST_PLAYWRIGHT || 'playwright');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const manifest=JSON.parse(readFileSync(path.join(root,'public/build/manifest.json')));
const css=manifest['resources/js/app.js'].css.map(x=>`<link rel="stylesheet" href="/build/${x}">`).join('');
const template = readFileSync(path.join(root,'resources/views/infrastructure.blade.php'),'utf8').split('<template id="speedbox-infrastructure-template">')[1].split('</template>')[0];
const html=`<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${css}<link rel="stylesheet" href="/speedbox/infrastructure.css"><link rel="stylesheet" href="/speedbox/panel-controls.css"><div class="speedbox-infrastructure" id="root">${template}</div><script src="/speedbox/jalali-calendar.js"></script><script src="/speedbox/wireguard.js"></script><script src="/speedbox/infrastructure.js"></script></html>`;
const server=createServer((req,res)=>{
 const url=new URL(req.url,'http://localhost');
 if(url.pathname==='/'){res.setHeader('Content-Type','text/html;charset=utf-8');res.end(html);return;}
 const p=path.resolve(root,'public','.'+url.pathname);
 if(!p.startsWith(path.join(root,'public')+path.sep)||!existsSync(p)){res.writeHead(404).end();return;}
 res.setHeader('Content-Type',p.endsWith('.js')?'application/javascript':p.endsWith('.css')?'text/css':'application/octet-stream');res.end(readFileSync(p));
});
await new Promise(r=>server.listen(0,'127.0.0.1',r));
const origin=`http://127.0.0.1:${server.address().port}`;
const browser=await chromium.launch({executablePath:process.env.SPEEDBOX_TEST_CHROME||undefined,headless:true,args:['--no-sandbox']});
try {
 for (const width of [1280,390]) {
  const page=await browser.newPage({viewport:{width,height:900}});
  const errors=[];page.on("console",m=>console.log(m.text()));page.on('pageerror',e=>{errors.push(e.message);console.error(e.message)});
  page.setDefaultTimeout(2500);
  await page.goto(origin);
  await page.evaluate(()=>{
    localStorage.setItem('token','fixture');
    localStorage.setItem('user','{"role":1}');
    window.saved = [];
    window.fetch=async (url,opt)=>{
      const plan={id:1,service_type:'wireguard',name:'آزمایشی',country_ids:[1,2],wireguard_instance_id:1,transfer_enable:60,device_limit:2};
      if(opt.method==='PUT') saved.push(JSON.parse(opt.body));
      const data=url.endsWith('/plans')?[plan]:url.endsWith('/wireguard')?[{id:1,name:'🇩🇪 آلمان'},{id:2,name:'🇹🇷 ترکیه'}]:[];
      return Response.json({data});
    };
    window.SpeedboxInfrastructure.mount(document.querySelector('#root'),{view:'plans',notify:console.log});
  });
  await page.locator('[data-plan-edit]:visible').first().click();
  const field=page.locator('[data-wg-plan-instance]');
  await field.locator('.invoice-custom-select__trigger').click();
  assert.equal(await field.locator('[aria-selected=true] .fa-check').count(),2);
  assert.ok(await field.evaluate(el=>el.getBoundingClientRect().right <= innerWidth + 1));
  await field.getByRole('option',{name:/ترکیه/}).click();
  await page.locator('#modalTitle').click();
  await page.locator('[name="force_update"]').check({force:true});
  await page.locator('#planForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>saved.length===1);
  assert.deepEqual(await page.evaluate(()=>saved[0].country_ids),[1]);
  assert.equal(await page.evaluate(()=>saved[0].force_update),true);
  await page.locator('[data-plan-edit]:visible').first().click();
  await field.locator('.invoice-custom-select__trigger').click();
  await field.getByRole('option',{name:/ترکیه/}).click();
  await page.locator('#modalTitle').click();
  await page.locator('#planForm').evaluate(form=>form.requestSubmit());
  await page.waitForFunction(()=>saved.length===2);
  assert.equal(await page.evaluate(()=>saved[1].force_update),false);
  assert.deepEqual(await page.evaluate(()=>saved[1].country_ids),[1]);
  assert.equal(await page.locator('.server-delete-confirm:visible').count(),0);
  assert.deepEqual(errors,[]);
  console.log('PASS',width);
  await page.close();
 }
} finally {await browser.close(); server.close();}
