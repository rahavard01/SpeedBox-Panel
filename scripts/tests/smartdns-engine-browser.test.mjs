import assert from 'node:assert/strict';
import { readFileSync, mkdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const { chromium } = await import(process.env.SPEEDBOX_TEST_PLAYWRIGHT || 'playwright');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = file => readFileSync(path.join(root, file), 'utf8');
const prod = JSON.parse(read('public/build/manifest.json'))['resources/js/app.js'];
const template = read('resources/views/infrastructure.blade.php').match(/<template[^>]*>([\s\S]*)<\/template>/)[1];
const shell = read('resources/views/app.blade.php');
const shared = Array.from(shell.matchAll(/href="(\/speedbox\/[\w-]+\.css)/g), m => m[1]);
const styles = [shared[0], ...prod.css.map(x => '/build/' + x), ...shared.slice(1)];
const scripts = ['certificate-dns', 'node-editor', 'jalali-calendar', 'wireguard', 'smartdns-engine', 'managed-vpn-services', 'infrastructure'];
const html = '<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
  + styles.map(s => '<link rel="stylesheet" href="' + s + '">').join('') + '<body><div id="app"><main class="speedbox-infrastructure">'
  + template + '</main></div>' + scripts.map(s => '<script src="/speedbox/' + s + '.js"></script>').join('')
  + '<script>SpeedboxInfrastructure.mount(document.querySelector("main"),{view:"smartdns",router:{replace(){}},notify(){}})</script></body></html>';
const browser = await chromium.launch({headless:true, executablePath:process.env.SPEEDBOX_TEST_CHROME || undefined, args:['--no-sandbox','--disable-dev-shm-usage']});
const errors = [];
try {
  for (const width of process.env.SPEEDBOX_TEST_WIDTH ? [Number(process.env.SPEEDBOX_TEST_WIDTH)] : [360,390,768,1280]) for (const theme of ['light','dark']) {
    const page = await browser.newPage({viewport:{width,height:900}, colorScheme:theme, deviceScaleFactor:1});
    await page.addInitScript(() => {
      localStorage.token = 'fixture';
      localStorage.user = JSON.stringify({role:1});
      const timer = window.setTimeout;
      window.setTimeout = (callback, delay, ...args) => timer(callback, delay === 5000 ? 800 : delay === 30000 ? 1000 : delay, ...args);
    });
    page.on('pageerror', e => errors.push(e.message));
    const queries = [], submitted = [], filters = [];
    let session, capturedItems, stops = 0, outcomes = [], refreshes = 0, pilotChecks = 0;
    let healthState = 'healthy';
    await page.route('**/*', async route => {
      const url = new URL(route.request().url()), p = url.pathname;
      if (url.hostname !== 'panel.test') return route.abort();
      if (p === '/') return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
      if (p.startsWith('/api/')) {
        const name = p.split('/infrastructure')[1];
        const host = {state:'ready',resolver:{updated_at:1700000000,resources:{rss_bytes:40000000,file_descriptors:18},cache:{entries:7},management:{state:'renewed'},
          ingress_listeners:{'192.0.2.1':{dns:true},'192.0.2.2':{dns:true}},
          profile_443:{addresses:['192.0.2.2'],errors:{'192.0.2.1':'proxy_port_443_in_use'}},
          https_listeners:[{address:'192.0.2.1',port:2083,role:'doh',ready:false,error:'doh_port_in_use'},{address:'192.0.2.2',port:443,role:'shared',ready:true}]}};
        let data = {data:[]};
        if (name === '/smartdns') data = {data:[{id:1,name:'سرویس آزمایشی',enabled:true,status:'ready',dns_primary:'192.0.2.1', accounts_count:2,configuration:{upstream:null}}]};
        if (name === '/smartdns-lab') data = {catalog:[],trials:[],rules:[],versions:[],sessions:session ? [session] : [],gaming_services:[]};
        if (name?.includes('/engine/')) {
          refreshes++;
          host.resolver.selection = { preferred: 'cloudflare-1' };
          const dns = {entry: healthState === 'entry_unknown' ? 'unknown' : 'ready'};
          if (healthState === 'exit_dns_failed') dns.exit = 'failed';
          const relay = {mode: healthState === 'relay_unknown' ? 'required' : 'fallback',
            state: healthState === 'fallback_failed' ? 'failed'
              : ['entry_unknown', 'relay_unknown'].includes(healthState) ? 'unknown' : 'ready'};
          data = {hosts:{entry:host,exit:{state:'unavailable'}},health:{state:healthState,dns,relay},bank_count:20 + refreshes,knowledge:{installed_at:1700000000,source:'V2Fly'}};
        }
        const login = 'login.publisher.net';
        if (name?.includes('/proxy/') && url.search) data = {gaming:{state:'ready',hosts:{entry:{ready_domains:[login],entry_traffic_bytes:{today:2048,total:10240,as_of:'2026-12-11',days:{'2026-12-11':2048,'2026-11-28':6144,'2026-11-15':2048}}}}}};
        else if (name?.includes('/proxy/')) data = {proxy:{state:++pilotChecks % 2 ? 'checking' : 'ready',pilot:'pilot'}};
        if (name?.endsWith('/inventory')) {
          if (!filters.length) await new Promise(resolve => setTimeout(resolve, 320));
          filters.push(Object.fromEntries(url.searchParams));
          data = {rows:[{domain:login,game:'Game',route:'review',checkable:true,review:{publisher:'publisher'}},
            {domain:'example.entertainment.net',game:null,route:'direct',checkable:true}],total:url.searchParams.get('q') ? 63 : 40092,more:true};
        }
        if (name?.includes('/connection/')) {
          await new Promise(resolve => setTimeout(resolve, 260));
          data = {domain:url.searchParams.get('domain'),route:'direct',dns:'ready',tls:'ready'};
        }
        if (name?.includes('/subscriptions/')) {queries.push(url.searchParams.get('q')); data={subscriptions:[{username:'pilot-team',email:'pilot@team.com'}]};}
        if (name?.endsWith('/sessions') && route.request().method()==='POST') {
          submitted.push(route.request().postDataJSON());
          session = {id:'a'.repeat(32), ends_at:Date.now()/1000+600};
          data = {session:session.id};
        }
        if (session && name === '/smartdns-lab/sessions/' + session.id) {
          if (route.request().method() === 'DELETE') stops++;
          data = {items:capturedItems ?? [{name:login,type:'A',phase:'ea-login',comparable:true}, {name:'new.publisher.net',type:'A',phase:'ea-login',discoverable:true}]};
        }
        if (name?.endsWith('/domains') && name?.includes('/sessions/')) data = { domain:'new.publisher.net' };
        if (name?.endsWith('/comparisons')) data = {comparison:'b'.repeat(32),window:1,domain:login,state:'measure_forced_direct'};
        if (name === '/smartdns-lab/comparisons/' + 'b'.repeat(32) && route.request().method() === 'DELETE') {
          data = {comparison:'b'.repeat(32),domain:login,state:'inconclusive'};
        }
        if (name?.includes('/windows/')) {
          const result = route.request().postDataJSON();
          outcomes.push(result);
          const state = name.endsWith('/1') ? result.success ? 'direct_sufficient' : 'measure_reviewed_proxy'
            : result.success ? 'proxy_selected' : 'inconclusive';
          data = {...session,comparison:'b'.repeat(32),pilot:'pilot',window:2,domain:login,state};
        }
        return route.fulfill({json:data});
      }
      if (!/^\/(build|speedbox)\/[a-zA-Z0-9_./-]+$/.test(p)) return route.abort();
      const type = {'.css':'text/css','.js':'application/javascript','.woff2':'font/woff2'}[path.extname(p)];
      return route.fulfill({contentType:type || 'application/octet-stream',path:path.join(root,'public',p)});
    });
    try {
      page.setDefaultTimeout(6000);
      await page.goto('https://panel.test/');
      await page.locator('[data-sdns-lab]').waitFor();
      const heights = await page.locator('.entity-toolbar :is([data-sdns-new],[data-sdns-lab],#sdnsSearch)').evaluateAll(nodes =>
        nodes.map(node => node.getBoundingClientRect().height));
      assert.equal(new Set(heights).size,1,JSON.stringify(heights));
      const buttonSize = button => button.evaluate(element => {
        const {minHeight, paddingBlockStart, paddingInlineStart, borderRadius, fontSize} = getComputedStyle(element);
        return {minHeight, paddingBlockStart, paddingInlineStart, borderRadius, fontSize};
      });
      await page.locator('[data-sdns-new]').click();
      const createDialog = page.getByRole('dialog',{name:'ساخت Smart DNS',exact:true});
      const actionSize = await buttonSize(createDialog.getByRole('button',{name:'ساخت',exact:true}));
      await createDialog.getByRole('button',{name:'انصراف',exact:true}).click();
      await page.getByRole('button',{name:'مدیریت موتور',exact:true}).click();
      const engineDialog = page.getByRole('dialog',{name:'مدیریت موتور',exact:true});
      const bankDialog = page.getByRole('dialog',{name:'بانک دامنه‌ها',exact:true});
      let dialog = engineDialog;
      const record = async name => {
        if (!process.env.SPEEDBOX_QA_ARTIFACT_DIR) return;
        mkdirSync(process.env.SPEEDBOX_QA_ARTIFACT_DIR,{recursive:true});
        await page.screenshot({path:path.join(process.env.SPEEDBOX_QA_ARTIFACT_DIR,[width,theme,name].join('-')+'.png')});
      };
      await dialog.getByText('مصرف ترافیک پروکسی',{exact:true}).waitFor();
      await dialog.getByText('Cloudflare',{exact:true}).waitFor();
      await dialog.getByText('2.0 KB',{exact:true}).waitFor();
      assert.equal(await dialog.getByText('قوانین فعال',{exact:true}).count(),0);
      assert.equal(await dialog.getByText('جزئیات فنی',{exact:true}).count(),0);
      assert.equal(await dialog.getByRole('button',{name:'به‌روزرسانی وضعیت',exact:true}).count(),0);
      assert.equal(await dialog.getByText(/در حال دریافت وضعیت میزبان‌ها/).count(),0);
      assert.equal(await dialog.getByRole('tab').count(),2);
      const pathCard = dialog.locator('.engine-dns-path');
      const reasons = await page.evaluate(() => {
        const ui = window.SpeedboxSmartDnsEngine;
        const box = document.createElement('div');
        box.innerHTML = ui.statusMarkup('today');
        return [{state:'paused'}, {state:'checking', hosts:{entry:{pending_reasons:{quota_or_storage_unavailable:1}}}},
          {state:'ready'}].map(gaming => {
          ui.updateStatus(box, null, gaming, 'today');
          const note = box.querySelector('[data-engine-stat=gaming-detail]');
          return note.hidden ? '' : note.textContent;
        });
      });
      assert.match(reasons[0], /متوقف/);
      assert.match(reasons[1], /ظرفیت/);
      assert.equal(reasons[2], '');
      assert.equal(await pathCard.getByRole('heading').textContent(), 'مسیر DNS');
      assert.deepEqual(await pathCard.locator('dt').allTextContents(), ['DNS ورودی', 'DNS انتخابی موتور', 'مسیر پشتیبان خارج']);
      assert.deepEqual(await pathCard.locator('dd').allTextContents(), ['فعال', 'Cloudflare', 'فعال']);
      assert.equal(await dialog.locator('.engine-status-list > .engine-status-row').count(),3);
      assert.equal(await dialog.getByText('آخرین به‌روزرسانی بانک دامنه‌ها',{exact:true}).count(),0);
      assert.equal(await dialog.getByText('وضعیت موتور',{exact:true}).count(),1);
      const period = dialog.locator('select[name=usage_period]');
      assert.deepEqual(await period.locator('option').allTextContents(), ['امروز','این ماه','از شروع ثبت']);
      await period.selectOption('month');
      await dialog.getByText('8.0 KB',{exact:true}).waitFor();
      await period.selectOption('total');
      await dialog.getByText('10.0 KB',{exact:true}).waitFor();
      const trafficLayout = await dialog.locator('.engine-traffic').evaluate(row => {
        const title = row.querySelector('.engine-status-label').getBoundingClientRect();
        const usage = row.querySelector('[data-engine-stat=traffic]').getBoundingClientRect();
        const trigger = row.querySelector('.invoice-custom-select__trigger');
        const picker = trigger.getBoundingClientRect();
        const centerY = ({top, bottom}) => (top + bottom) / 2;
        const {width, height, fontSize} = getComputedStyle(trigger);
        const unit = parseFloat(fontSize) / 10;
        return {
          headerGap: title.left - picker.right,
          valueGap: picker.left - usage.right,
          pickerOffset: centerY(title) - centerY(picker),
          height: parseFloat(height) / unit,
          width: parseFloat(width) / unit,
          clipped: trigger.firstElementChild.scrollWidth > trigger.firstElementChild.clientWidth + 1,
        };
      });
      assert(trafficLayout.headerGap >= 0 && trafficLayout.valueGap >= 0 && Math.abs(trafficLayout.pickerOffset) <= 1 &&
        trafficLayout.height <= 23 && trafficLayout.width <= 87 && !trafficLayout.clipped, JSON.stringify(trafficLayout));
      const [catalog, domains, usage] = await dialog.locator('[data-engine-stat=catalog], [data-engine-stat=domains], [data-engine-stat=traffic]')
        .evaluateAll(fields => fields.map(field => field.getBoundingClientRect().left));
      assert(Math.abs(catalog - domains) <= 1 && Math.abs(domains - usage) <= 1, 'Summary values align on the left');
      if (width <= 767) {
        const [create, engine, search] = await page.locator('.smartdns-toolbar > :is(button,input)').evaluateAll(controls =>
          controls.map(control => control.getBoundingClientRect().toJSON()));
        assert.equal(create.width, engine.width);
        assert.equal(engine.width, search.width);
        assert(create.bottom < engine.top && engine.bottom < search.top);
        assert(Math.abs(engine.top - create.bottom - (search.top - engine.bottom)) <= 1);

      }
      const health = dialog.locator('[data-engine-stat=health]');
      await health.filter({hasText:/^سالم$/}).waitFor();
      const baseline = await dialog.boundingBox();
      assert(baseline.height < (width <= 720 ? 820 : 650), 'status summary should be compact');
      if (width >= 1280) assert(baseline.width <= 650 && baseline.width > 450, 'expected compact engine modal');
      if ((width === 390 || width === 1280) && theme === 'dark') {
        const detail = dialog.locator('[data-engine-stat=health-detail]');
        for (const [state, badge, reason] of [
          ['entry_unknown', 'نامشخص', 'وضعیت DNS ورودی نامشخص است'],
          ['fallback_failed', 'نیاز به بررسی', 'DNS فعال است، مسیر پشتیبان خارج مشکل دارد'],
          ['exit_dns_failed', 'نیاز به بررسی', 'DNS خروجی مشکل دارد'],
          ['relay_unknown', 'نامشخص', 'وضعیت مسیر تونل نامشخص است'],
        ]) {
          healthState = state;
          await detail.filter({hasText:reason}).waitFor();
          assert.equal(await health.textContent(),badge);
          assert.equal(await health.getAttribute('data-tone'),'warning');
          if (state === 'entry_unknown') {
            assert.equal(await pathCard.locator('[data-engine-stat=entry]').textContent(), 'نامشخص');
            assert.equal(await pathCard.locator('[data-engine-stat=foreign]').textContent(), 'بدون گزارش');
            await record('unknown-health');
          }
          if (state === 'fallback_failed') assert.equal(await pathCard.locator('[data-engine-stat=foreign]').textContent(), 'مشکل دارد');
          if (state === 'relay_unknown') assert.equal(await pathCard.locator('[data-engine-stat=foreign-label]').textContent(), 'مسیر تونل خارج');
        }
        healthState = 'healthy';
        await health.filter({hasText:/^سالم$/}).waitFor();
        assert.equal(await detail.isVisible(),false);
        assert.equal(await dialog.locator('select[name=usage_period]').inputValue(),'total');
      }
      for (const tab of ['engine','domains','diagnosis']) {
        if (tab === 'domains') {
          await dialog.getByRole('button',{name:/بانک دامنه‌ها/}).click();
          dialog = bankDialog;
          const loading = dialog.getByRole('status').filter({hasText:'در حال بارگذاری'});
          await loading.waitFor();
          const relativeGap = marker => parseFloat(getComputedStyle(marker).columnGap) / parseFloat(getComputedStyle(marker).fontSize);
          const spinnerGap = await loading.locator('.panel-feedback').evaluate(relativeGap);

          assert.equal(await engineDialog.count(),0);
          assert.equal(await dialog.getByRole('button',{name:'بازگشت',exact:true}).count(),1);
          assert.equal(await dialog.locator('[data-lab-panel] [data-close]').count(),0);
          await dialog.getByText('login.publisher.net',{exact:true}).waitFor();
          if (width >= 1280) {
            const bankWidth = await dialog.evaluate(element => element.offsetWidth);
            assert(bankWidth <= 650 && bankWidth > 450, 'expected compact bank modal');
          }
          const bounds = await dialog.locator('.engine-inventory-view').evaluate(filter => {
            const search = filter.nextElementSibling.querySelector('input[type=search]').getBoundingClientRect();
            const list = filter.parentElement.querySelector('[data-bank-results]').getBoundingClientRect();
            const row = filter.getBoundingClientRect();
            return {active: filter.querySelector('.active').offsetHeight, inner: filter.clientHeight,
              height: row.height, inputHeight: search.height, width: row.width, inputWidth: search.width,
              start: row.left, inputStart: search.left, filterGap: search.top - row.bottom, listGap: list.top - search.bottom,
              filterMargin: getComputedStyle(filter).margin, searchMargin: getComputedStyle(filter.nextElementSibling).margin,
              searchPadding: getComputedStyle(filter.nextElementSibling).padding};
          });
          assert(Math.abs(bounds.active - bounds.inner) <= 1 && Math.abs(bounds.height - bounds.inputHeight) <= 1 &&
            Math.abs(bounds.width - bounds.inputWidth) <= 1 && Math.abs(bounds.start - bounds.inputStart) <= 1 &&
            Math.abs(bounds.filterGap - bounds.listGap) <= 1, JSON.stringify(bounds));
          await dialog.getByText('صفحه ۱ از ۲۰۰۵ ( کل دامنه‌ها : ۴۰۰۹۲ )',{exact:true}).waitFor();

          assert.equal(await dialog.getByRole('tab').count(),0);
          assert.equal(await dialog.getByRole('button',{name:'افزودن دامنه',exact:true}).count(),0);
          assert.equal(await dialog.getByRole('button',{name:'جست‌وجو',exact:true}).count(),0);
          const search = dialog.getByRole('searchbox',{name:'جست‌وجوی دامنه یا بازی'});
          const searched = page.waitForResponse(response => new URL(response.url()).searchParams.get('q') === 'publisher');
          await search.fill('publisher');
          await searched;
          assert.equal(filters.at(-1).path,'all');
          assert.equal(filters.at(-1).q,'publisher');
          assert.equal(await search.evaluate(element => element === document.activeElement),true);
          assert.equal(await search.evaluate(element => getComputedStyle(element).textAlign),'center');
          await dialog.getByRole('button',{name:'صفحه آخر',exact:true}).click();
          await dialog.getByText('صفحه ۴ از ۴ ( کل دامنه‌ها : ۶۳ )',{exact:true}).waitFor();
          assert.equal(filters.at(-1).offset,'60');
          await dialog.locator('select[name=bank_limit]').selectOption('50');
          await dialog.getByText('صفحه ۱ از ۲',{exact:false}).waitFor();
          assert.equal(filters.at(-1).limit,'50');
          assert.equal(await dialog.locator(width <= 767 ? '.entity-mobile-card' : '.panel-managed-table').count(), width <= 767 ? 2 : 1);
          await record('bank');
          await dialog.getByRole('button',{name:'بازبینی',exact:true}).click();
          assert.equal(await dialog.locator('[data-form=domain] [name=domain]').inputValue(),'login.publisher.net');
          await dialog.locator('[data-form=domain]').getByRole('button',{name:'بستن',exact:true}).click();
          const inspected = dialog.locator('[data-domain-actions="example.entertainment.net"]');
          const unaffected = dialog.locator('[data-domain-actions="login.publisher.net"]');
          const check = inspected.getByRole('button',{name:'بررسی اتصال',exact:true});
          const cardButton = width <= 767 ? await buttonSize(check) : null;
          await check.click();
          await inspected.getByRole('button',{name:'در حال بررسی',exact:true}).waitFor();
          assert.equal(await inspected.locator('.fa-spinner').count(),1);
          const buttonGap = await inspected.locator('.panel-feedback').evaluate(relativeGap);
          assert(spinnerGap > 0 && Math.abs(buttonGap - spinnerGap) < 0.01, 'Both spinners use the same em spacing');
          await inspected.getByText('پاسخ DNS سرور',{exact:true}).waitFor();
          assert.equal(await unaffected.getByText('پاسخ DNS سرور',{exact:true}).count(),0);
          assert.equal(await inspected.getByRole('button',{name:'بررسی اتصال',exact:true}).count(),0);
          assert.equal(await inspected.getByRole('button',{name:'آزمون روی دستگاه',exact:true}).count(),1);
          assert.equal(await inspected.locator('.engine-domain-result button').count(),0);
          assert.equal(await inspected.locator('.engine-domain-result + .engine-domain-controls button').count(),2);
          if (width <= 767) {
            const spacing = await inspected.evaluate(actions => {
              const footer = actions.closest('footer');
              const result = actions.querySelector('.engine-domain-result').getBoundingClientRect();
              const buttons = actions.querySelector('.engine-domain-controls').getBoundingClientRect();
              const stats = footer.previousElementSibling.getBoundingClientRect();
              return {before: result.top - stats.bottom, after: buttons.top - result.bottom,
                expected: parseFloat(getComputedStyle(footer).marginTop)};
            });
            assert(Math.abs(spacing.before - spacing.expected) <= 1 &&
              Math.abs(spacing.after - spacing.expected) <= 1, JSON.stringify(spacing));
            for (const button of await inspected.locator('.engine-domain-controls button').all()) {
              assert.deepEqual(await buttonSize(button), cardButton);
            }
          }
          await record('inline-connection');
          await inspected.getByRole('button',{name:'بستن نتیجه',exact:true}).click();
          assert.equal(await inspected.getByText('اتصال TLS',{exact:true}).count(),0);
          await inspected.getByRole('button',{name:'بررسی اتصال',exact:true}).waitFor();
        }
        if (tab === 'diagnosis') {
          await dialog.getByRole('button',{name:'بازگشت',exact:true}).click();
          dialog = engineDialog;
          await dialog.getByRole('tab',{name:'عیب‌یابی',exact:true}).click();
          const field = dialog.getByRole('combobox',{name:'نام کاربری',exact:true});
          assert.equal(await field.getAttribute('placeholder'),null);
          assert.equal(await dialog.locator('[name=game]').getAttribute('placeholder'),null);
          await field.fill('p'); await page.waitForTimeout(210); assert.equal(queries.length,0);
          await field.fill('pi');
          await dialog.getByRole('option',{name:/pilot-team/}).waitFor();
          assert.deepEqual(queries,['pi']);
          await field.press('ArrowDown'); await field.press('Enter');
          assert.equal(await field.inputValue(),'pilot@team.com');
          assert.equal(await dialog.locator('[name="service_id"]').getAttribute('type'),'hidden');
          assert.equal(await dialog.locator('[name="consent"]').count(),0);
          await dialog.locator('[name="game"]').fill('PUBG Mobile');
          await dialog.locator('select[name=platform]').selectOption('Android');
          await record('form');
          const start = dialog.getByRole('button',{name:'شروع عیب‌یابی',exact:true});
          assert.deepEqual(await buttonSize(start), actionSize);
          await start.click();
          const report = dialog.getByRole('button',{name:'پایان ثبت و مشاهده دامنه‌ها',exact:true});
          await report.waitFor();
          assert.deepEqual(await buttonSize(report), actionSize);
          const metadata = dialog.locator('.engine-session-meta .entity-card-field');
          assert.equal(await metadata.count(),3);
          const labelRows = await metadata.locator('dt').evaluateAll(labels => labels.map(label => label.getBoundingClientRect().top));
          assert.equal(new Set(labelRows).size,1);
          assert.equal(await dialog.getByRole('heading',{name:'ثبت درخواست‌های DNS',exact:true})
            .evaluate(el => getComputedStyle(el).textAlign),'center');
          const followupGaps = await dialog.locator('.engine-session').evaluate(card => {
            const meta = card.querySelector('.engine-session-meta').getBoundingClientRect();
            const instructions = card.querySelector('.engine-instruction').getBoundingClientRect();
            const actions = card.querySelector('.form-actions').getBoundingClientRect();
            return [instructions.top - meta.bottom, actions.top - instructions.bottom];
          });
          assert(Math.abs(followupGaps[0] - followupGaps[1]) <= 1, JSON.stringify(followupGaps));
          assert.deepEqual(submitted[0],{service_id:'1',username:'pilot@team.com',game:'PUBG Mobile',platform:'Android',phase:'ea-login',
            minutes:10,consent:true,scenario:'custom',transport:'ip'});
          await dialog.getByText('از کاربر بخواهید با همان DNS سرویس و همان اینترنت، وارد حساب بازی شود.',{exact:true}).waitFor();
          await record('capture');
          await report.click();
          const compare = dialog.getByRole('button',{name:'مقایسه مسیر',exact:true});
          assert.deepEqual(await buttonSize(compare), actionSize);
          await record('captured-domains');
          await compare.click();
          await dialog.getByRole('heading',{name:'آزمون مستقیم',exact:true}).waitFor();
          await record('direct');
          const failed = dialog.getByRole('button',{name:'همچنان خطا دارد',exact:true});
          for (const action of await dialog.locator('.engine-session .form-actions button').all()) {
            assert.deepEqual(await buttonSize(action), actionSize);
          }
          await failed.click();
          await dialog.getByRole('heading',{name:'آزمون پروکسی', exact:true}).waitFor();
          await dialog.getByText('پروکسی موقت در حال آماده‌سازی است', {exact:true}).waitFor();
          await record('proxy-pending');
          await dialog.getByRole('button',{name:'این مرحله انجام شد',exact:true}).waitFor();
          await record('proxy');
          await dialog.getByRole('button',{name:'این مرحله انجام شد',exact:true}).click();
          await dialog.getByText('مسیر پروکسی برای این دامنه ثبت شد و برای مشترک‌های این سرویس اعمال می‌شود.',{exact:true}).waitFor();
          assert.deepEqual(outcomes,[{success:false},{success:true}]);
          assert.equal(stops,1);
          await record('result');
          await dialog.getByRole('button',{name:'عیب‌یابی جدید',exact:true}).click();
          await dialog.getByRole('combobox',{name:'نام کاربری',exact:true}).waitFor();
          if (width === 390 && theme === 'dark') {
            for (const items of [[], [{name:'new.publisher.net',type:'A',phase:'ea-login',discoverable:true}], undefined]) {
              capturedItems = items;
              await field.fill('pi');
              await dialog.getByRole('option',{name:/pilot-team/}).waitFor();
              await field.press('ArrowDown'); await field.press('Enter');
              await dialog.locator('[name=game]').fill('PUBG Mobile');
              await dialog.locator('select[name=platform]').selectOption('Android');
              await start.click();
              await report.click();
              if (items) {
                const expected = items.length ? 'در درخواست‌های این مرحله دامنه‌ای برای مقایسه پیدا نشد.'
                  : 'در درخواست‌های این مرحله دامنه‌ای پیدا نشد.';
                await dialog.getByText(expected,{exact:true}).waitFor();
                assert.equal(await compare.count(),0);
                if (items.length) {
                  await dialog.getByText('دامنه‌های نیازمند بازبینی',{exact:true}).click();
                  assert.deepEqual(await buttonSize(dialog.getByRole('button',{name:'مشاهده در بانک دامنه‌ها'})), actionSize);
                }
                await record(items.length ? 'reviewable-domains' : 'no-domains');
              } else {
                await compare.click();
                await dialog.getByRole('button',{name:'پایان آزمون',exact:true}).click();
                await dialog.getByText('مقایسه بدون تغییر مسیر پایان یافت.',{exact:true}).waitFor();
              }
              await dialog.getByRole('button',{name:'عیب‌یابی جدید',exact:true}).click();
            }
          }
        }
        const rect=await dialog.boundingBox();
        assert(rect && rect.x >= -1 && rect.x + rect.width <= width + 1, 'dialog exceeds viewport at ' +width+' '+tab+' '+JSON.stringify(rect));
        assert.equal(await dialog.evaluate(el => getComputedStyle(el).direction), 'rtl');
        assert(await dialog.evaluate(el=>el.clientWidth + 2 >= el.scrollWidth),'uncontained dialog overflow at '+width+' '+tab);
        await record(tab);
      }
      console.log(width,theme,'dashboard, domain bank and comparison passed');
    } catch (error) {
      console.error('Browser errors:', errors, await page.locator('[role=dialog]').evaluate(el => {const rows=[]; for(let n=el;n;n=n.parentElement) rows.push([n.className,n.clientWidth,n.scrollWidth,n.getBoundingClientRect().x,n.scrollLeft]); return rows;}));
      if (process.env.SPEEDBOX_QA_ARTIFACT_DIR) await page.screenshot({path:path.join(process.env.SPEEDBOX_QA_ARTIFACT_DIR,[width,theme,'error'].join('-')+'.png')});
      console.error(await page.locator('[role=dialog]').evaluate(el => {
        const boundary = el.getBoundingClientRect();
        return [...el.querySelectorAll('*')].filter(node => {
          const r = node.getBoundingClientRect();
          return r.width && (r.left < boundary.left - 1 || r.right > boundary.right + 1);
        }).slice(0, 20).map(node => [node.className, node.outerHTML.slice(0, 125), node.getBoundingClientRect().toJSON()]);
      }));
      throw error;
    } finally {await page.close();}
  }
  assert.deepEqual(errors,[]);
} finally {await browser.close();}
