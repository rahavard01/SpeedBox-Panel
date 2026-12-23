import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const { chromium } = await import(process.env.SPEEDBOX_TEST_PLAYWRIGHT || 'playwright');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = file => readFileSync(path.join(root, file), 'utf8');
const prod = JSON.parse(read('public/build/manifest.json'))['resources/js/app.js'];
const template = read('resources/views/infrastructure.blade.php').match(/<template[^>]*>([\s\S]*)<\/template>/)[1];
const shell = read('resources/views/app.blade.php');
const shared = Array.from(shell.matchAll(/href="(\/speedbox\/[\w-]+\.css)/g), m => m[1]);
const styles = [shared[0], ...prod.css.map(x => '/build/' + x), ...shared.slice(1)];
const html = '<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
  + styles.map(s => '<link rel="stylesheet" href="' + s + '">').join('') + '<body><div id="app"><main class="speedbox-infrastructure">'
  + template + '</main></div><script src="/speedbox/jalali-calendar.js"></script><script src="/speedbox/infrastructure.js"></script></body></html>';

const services = ['wireguard','anyconnect','openvpn','ipsec','outline','smartdns',null];
const lines = [
  'عملیات در صف قرار گرفت.',
  '04:36:01  اجرای عملیات شروع شد.',
  '04:36:02  OpenVPN از پنل حذف شد. پاک‌سازی مسیر قبلی هنوز تأیید نشد و خودکار پیگیری می‌شود.',
  '04:36:03  انتقال IPsec به 192.0.2.10:443 با پیشرفت 75% انجام شد.',
  '۰۴:۳۶:۰۴  بررسی Smart DNS روی vpn.example.test انجام شد.',
  '[04:36:05]  SSH connection timed out',
  'خطا در اتصال به [2001:db8::1]:443 و ۱۲۳٫۴۵٪',
  'systemctl status example.service',
  'نام میزبان ' + 'example.'.repeat(12) + 'test',
  '<img src=x onerror=alert(1)>'
];
const browser = await chromium.launch({executablePath:process.env.SPEEDBOX_TEST_CHROME || undefined, args:['--no-sandbox']});
try {
  for (const width of [320,390,768,1280]) {
    const page = await browser.newPage({viewport:{width,height:900}});
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.hostname !== 'panel.test') return route.abort();
      if (url.pathname === '/') return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
      if (url.pathname.startsWith('/api/')) {
        const latest = url.searchParams.has('latest');
        const running = url.pathname.includes('/wireguard/') && !latest;
        return route.fulfill({json:{data:[{
          id:12,action:'delete',created_at:'2026-12-15 04:36:00',progress:running?55:100,status:running?'running':'succeeded',
          log:lines.join('\n') + (latest?'\n04:36:06  عملیات تکمیل شد.':''),
          dns_checks:[{domain:'vpn.example.test',ready:true}]
        }]}});
      }
      return route.fulfill({path:path.join(root, 'public', url.pathname)});
    });
    await page.goto('http://panel.test/');
    await page.evaluate(() => {
      localStorage.token = 'fixture';
      localStorage.user = JSON.stringify({role:1});
      window.SpeedboxWireGuard = {mount(_, ui) {window.ui = ui; return {load(){}};}};
      window.SpeedboxInfrastructure.mount(document.querySelector('main'),{view:'wireguard',router:{replace(){}},notify(){}});
    });
    for (const service of services) {
      await page.evaluate(kind => window.ui.showDeployments(1, kind), service);
      await page.evaluate(() => document.fonts.ready);
      const log = page.locator('[data-deployment-log] pre');
      assert.equal(await log.textContent({timeout:3000}), lines.join('\n') + '\nDNS vpn.example.test — روی مقصد تأیید شد');
      assert.equal(await log.locator('img').count(),0);
      const checks = await log.evaluate(el => {
        const rows = [...el.querySelectorAll('.log-line')];
        const clocks = rows.flatMap(row => [...row.querySelectorAll('.log-clock')]);
        const rect = node => node.getBoundingClientRect();
        return {
          count:clocks.length,
          order:clocks.every(t => getComputedStyle(t).direction === 'ltr' &&
            rect(t).left > rect(t.nextElementSibling).right && Math.abs(rect(t).right - rect(t.parentElement).right)<1),
          fits:el.scrollWidth <= el.clientWidth+1 && rect(el).right <= innerWidth && rect(el).left >= 0,
          dirs:rows.map(r=>getComputedStyle(r.querySelector('.log-message')).direction),
          technical:[...el.querySelectorAll('.log-message bdi[dir=ltr]')].map(e=>e.textContent),
        };
      });
      assert.equal(checks.count,5);
      assert.ok(checks.order && checks.fits, JSON.stringify({service,width,checks}));
      assert.equal(checks.dirs[2],'rtl');
      assert.equal(checks.dirs[7],'ltr');
      for (const run of ['OpenVPN','192.0.2.10:443','75%','Smart DNS','DNS vpn.example.test','[2001:db8::1]:443','۱۲۳٫۴۵٪']) assert.ok(checks.technical.includes(run),run);
      if (service === 'wireguard') {
        await page.waitForFunction(()=>document.querySelector('.log-box')?.textContent.includes('04:36:06'),null,{timeout:4000});
        assert.equal(await log.locator('.log-clock').count(),6);
      }
    }
    await page.evaluate(() => window.ui.openModal('گزارش دو سرور','<pre class="log-box" dir="ltr">04:10:03  DNS برقرار شد.\n  system ready</pre>'));
    assert.equal(await page.locator('.log-clock').textContent(),'04:10:03');
    assert.equal(await page.locator('.log-line').last().getAttribute('dir'),'ltr');
    assert.deepEqual(errors,[]);
    await page.close();
    console.log('Report layout passed at ' + width + 'px');
  }
} finally {
  await browser.close();
}
