// Run after npm run build. Render the real admin layout against isolated API fixtures.
import assert from 'node:assert/strict';
import {readFileSync, mkdirSync, existsSync} from 'node:fs';
import {resolve, extname} from 'node:path';
import {fileURLToPath} from 'node:url';
const {chromium} = await import(process.env.SPEEDBOX_TEST_PLAYWRIGHT || 'playwright');
const root = fileURLToPath(new URL('../../', import.meta.url));
const read = name => readFileSync(resolve(root, name), 'utf8');
const {version, panelRelease} = JSON.parse(read('package.json'));
const seenRelease = panelRelease?.revision ? `${version}:${panelRelease.revision}` : version;
const entry = JSON.parse(read('public/build/manifest.json'))['resources/js/app.js'];
const assets = read('resources/views/app.blade.php').split('\n').map(line => {
  const asset = line.match(/(?:src|href)="(\/speedbox\/[^?"]+)/)?.[1];
  if(asset) return asset.endsWith('.js') ? `<script src="${asset}"></script>` : `<link rel="stylesheet" href="${asset}">`;
  if(line.includes('@vite(')) return entry.css.map(file => `<link rel="stylesheet" href="/build/${file}">`).join('')
    + `<script type="module" src="/build/${entry.file}"></script>`;
  return '';
}).join('\n');
const html = `<!DOCTYPE html><html dir="ltr" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${assets}<body><div id="app"></div>${read('resources/views/infrastructure.blade.php')}</body></html>`;
const origin = 'https://fixture.test';
const user = {id:1, role:1, name:'Demo', email:'admin@example.net', code:'demo'};
const names = ['آلمان ۰۲','فنلاند ۰۱','ترکیه ۰۳','هلند ۰۱','فرانسه ۰۲','اتریش ۰۱'];
const gb = 2 ** 30;
const kinds = ['wireguard','v2ray','anyconnect','ikev2','openvpn','outline','l2tp','wireguard','openvpn','v2ray'];
const serviceViews = ['wireguard','anyconnect','openvpn','ipsec','outline','smartdns'];
const browser = await chromium.launch({executablePath:process.env.SPEEDBOX_TEST_CHROME || undefined, args:['--no-sandbox']});
const output = process.env.SPEEDBOX_SCREENSHOTS;
if(output) mkdirSync(output,{recursive:true});
const errors = [];
async function test(width) {
  const mobile = width < 768;
  const page = await browser.newPage({reducedMotion:'reduce',viewport:{width,height:1100},deviceScaleFactor:mobile?2:1});
  page.setDefaultTimeout(4000);
  page.on('pageerror',error=>{errors.push(error.message); console.error(error.message);});
  await page.addInitScript(({user,seenRelease})=>{
    localStorage.setItem('token','fixture');
    localStorage.setItem('user',JSON.stringify(user));
    localStorage.setItem('panel_seen_version',seenRelease);
  },{user,seenRelease});
  let mode = 'empty', online = 386;
  const now = Math.floor(Date.now()/1000);
  const servers = names.map((name,i)=>{
    const machine = i===1 ? null : {id:i+1,name,nodes_count:[3,0,2,0,2,1][i],online:i!==3,
      last_seen_at:now-[60,0,96,7200,3420,480][i],load_status:{cpu:[24.7,null,18.2,89,42.3,0][i]}};
    return {id:i+1,name,host:['de2','fi1','tr3','nl1','fr2','at1'][i]+'.example.net',machine,
      machine_id:machine?.id,connection_status:!machine?'inactive':machine.online?'online':'offline'};
  });
  await page.route('**/*',async route=>{
    const url = new URL(route.request().url()), path = url.pathname;
    if(url.origin!==origin) return route.abort();
    if(path.startsWith('/admin/infrastructure')) return route.fulfill({contentType:'text/html',body:html});
    if(!path.startsWith('/api/')){
      const file = resolve(root,'public','.'+path);
      if(!existsSync(file) || !file.startsWith(resolve(root,'public')+'/')) return route.abort();
      return route.fulfill({path:file,contentType:({'.js':'application/javascript','.css':'text/css','.woff2':'font/woff2'})[extname(file)]});
    }
    const key = path.split('/').at(-1);
    if(path==='/api/user/panel') return route.fulfill({json:{status:'success',user}});
    let data = [];
    if(path==='/api/panel/dashboard/online') data = {usersOnline:online,onlineIps:482};
    if(key==='overview') data = {managed_servers:18,nodes:24,online_nodes:21,tunnels:8,connected_tunnels:7,
      services:15,active_services:12,active_users:1248,resources:{cpu:18.2,cores:4,sampled_at:now,
        memory:{percent:42,used:3.36*gb,total:8*gb},disk:{percent:36,used:36*gb,total:100*gb}}};
    if(key==='servers') data = servers;
    if(key==='machines') data = servers.map(s=>s.machine).filter(Boolean);
    if(key==='queue') data = {status:'running',wait:0,recentJobs:20,jobsPerMinute:2,peakJobsPerMinute:6,failedJobs:0,processes:2,workload:[],active_queues:['default','deployments']};
    if(key==='traffic-rank'){
      const accounts = url.searchParams.get('type')==='user';
      const labels = accounts ? ['Aria','Kian','Sara','Nima','Raha','Sina','Hasti','Parsa','Tara','Ava'].map(s=>s+'-demo')
        : ['آلمان ۰۲','کانادا ۰۱','ترکیه ۰۳','هلند ۰۱','فرانسه ۰۲','اتریش ۰۱','انگلیس ۰۱','سوئد ۰۱','ترکیه ۰۲','آلمان ۰۱'];
      data = labels.map((name,i)=>{
        const value = (accounts?[48.2,42.5,36.8,31.6,27.1,23.4,20.3,17.6,15.2,11.4]:[412,384,291,268,237,206,139,124,117,94])[i]*gb;
        const change = [12,-5,8,14,-7,9,-8,11,7,3][i];
        return {name,value,change,previousValue:value/(1+change/100),service_type:accounts?kinds[i]:undefined};
      });
    }
    if([...serviceViews,'nodes'].includes(key)){
      const pending = mode;
      if(pending==='slow') await new Promise(resolve=>setTimeout(resolve,850));
      if(pending==='error') return route.fulfill({status:503,json:{message:'fixture'}});
    }
    return route.fulfill({json:{data,servers}});
  });
  const locator = selector=>page.locator(selector);
  const go = view=>page.goto(origin+'/admin/infrastructure'+(view?'/'+view:''));
  async function capture(selector, file){
    if(!output) return;
    await page.evaluate(()=>document.fonts.ready);
    await locator(selector).screenshot({animations:'disabled',path:resolve(output,`SpeedBox-${file}-${mobile?'Mobile':'Desktop'}.png`)});
  }
  await go('');
  await locator('.rank-identity .plan-service-badge').first().waitFor();
  const stats = locator('.dashboard-summary .stat-value');
  assert.deepEqual(await stats.allTextContents(),['۱۸','۲۱ / ۲۴','۷ / ۸','۱۲ / ۱۵','۱۲۴۸','۳۸۶']);
  assert.equal(await locator('.stats-grid').evaluate(el=>getComputedStyle(el).gridTemplateColumns.split(' ').length),mobile?2:3);
  assert.equal(await locator('.machine-item').count(),5);
  assert.deepEqual(await locator('.machine-item .badge').allTextContents(),['آنلاین','نامشخص','آنلاین','آفلاین','آنلاین']);
  assert.deepEqual(await locator('.machine-meta span:first-child b').allTextContents(),['24.7%','—','18.2%','—','42.3%']);
  assert.equal(await locator('[data-rank-card=node] .plan-service-badge').count(),0);
  assert.equal(await locator('[data-rank-card=user] .plan-service-badge').count(),10);
  assert.equal(new Set(await locator('.rank-identity .plan-service-badge').evaluateAll(els=>els.map(el=>getComputedStyle(el).color))).size,6);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth+1));
  await capture('.dashboard-summary','Summary');
  await capture('.dashboard-grid','Servers');
  await capture('.traffic-rank-grid','Ranking');
  if(output){
    // Expand only for the extra reference capture so all ten entries can be inspected.
    await locator('.traffic-rank-grid').screenshot({animations:'disabled',
      style:'.speedbox-infrastructure .dashboard-overview .rank-list{height:auto!important}',
      path:resolve(output,'SpeedBox-Top10-'+(mobile?'Mobile':'Desktop')+'.png')});
  }
  online=17;
  await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await page.waitForFunction(()=>document.querySelector('.stat-icon-user-check .stat-value').textContent==='۱۷');
  await locator('.hamburger-menu').first().click();
  const menu=locator('[data-speedbox-view]');
  await menu.first().waitFor();
  assert.deepEqual(await menu.evaluateAll(list=>list.map(item=>item.dataset.speedboxView)),['overview','configuration','servers','tunnels','plans','nodes','routing','emergency-configs',...serviceViews]);
  assert.equal(await locator('.server-menu-v2ray').count(),0);
  for(const view of ['nodes','routing','emergency-configs']){
    assert.match(await locator(`[data-speedbox-view="${view}"]`).innerText(),/V2Ray/i);
  }
  await page.waitForTimeout(450);
  await capture('.drawer-content','Menu');
  for(const view of ['nodes',...serviceViews]){
    mode='empty';
    await go(view);
    const feedback=locator('.entity-list-shell .panel-feedback__text');
    const input=locator('.entity-toolbar input.search');
    await page.getByText('موردی یافت نشد',{exact:true}).first().waitFor();
    assert.equal(await locator('.entity-list-shell thead').count(),mobile?0:1);
    assert.equal(await locator('.entity-list-shell .entity-card-label').count(),0);
    if(mobile) assert.equal(await locator('.entity-list-shell>.entity-mobile-card').count(),1);
    if(view==='nodes') await capture('#speedbox-infrastructure','Nodes');
    if(view==='smartdns') await locator('[data-sdns-lab]').waitFor();
    await input.fill('ژاپن');
    assert.equal(await feedback.textContent(),'موردی یافت نشد');
    await input.blur();
    if(view==='smartdns') await capture('#speedbox-infrastructure','Search');
    mode='error';
    await go(view);
    await page.getByText('دریافت اطلاعات ناموفق بود',{exact:true}).first().waitFor();
    await input.fill('ژاپن');
    assert.equal(await feedback.textContent(),'دریافت اطلاعات ناموفق بود');
    assert.equal(await input.inputValue(),'ژاپن');
    assert.equal(await locator('.entity-list-shell thead').count(),mobile?0:1);
    await input.blur();
    if(view==='wireguard') await capture('#speedbox-infrastructure','Error');
  }
  mode='slow';
  await go('wireguard');
  await locator('#wgSearch').fill('ژاپن');
  await page.getByText('در حال جستجو',{exact:true}).first().waitFor();
  await page.getByText('موردی یافت نشد',{exact:true}).first().waitFor();
  assert.equal(await locator('#wgSearch').inputValue(),'ژاپن');
  await page.close();
  console.log('PASS',width);
}
try {
  for(const width of [1440,390]) await test(width);
  assert.deepEqual(errors,[]);
} finally { await browser.close(); }
