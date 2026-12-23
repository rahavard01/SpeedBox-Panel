import assert from 'node:assert/strict'
import { readFileSync, existsSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import path from 'node:path'
const { chromium } = await import(process.env.SPEEDBOX_TEST_PLAYWRIGHT || 'playwright')
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const read = file => readFileSync(path.join(root, file), 'utf8')
const entry = JSON.parse(read('public/build/manifest.json'))['resources/js/app.js']
const pkg = JSON.parse(read('package.json'))
const shell = read('resources/views/app.blade.php')
const shared = Array.from(shell.matchAll(/href="(\/speedbox\/[\w-]+\.css)/g), m => m[1])
const styles = [shared[0], ...entry.css.map(x => '/build/' + x), ...shared.slice(1)]
const html = '<!doctype html><html dir="ltr" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
  + styles.map(s => '<link rel="stylesheet" href="' + s + '">').join('')
  + '<script src="/speedbox/register-infrastructure.js"></script><script defer src="/speedbox/wide-layout.js"></script>'
  + '<body><div id="app"></div><script type="module" src="/build/' + entry.file + '"></script></body></html>'
const group = (id, volume=false, service_type='v2ray') => ({
  id, name: (volume ? 'طرح حجمی ' : 'طرح زمانی ') + id, service_type, is_default:id===1,
  items:(volume?['volume_gig']:['gig','test','1m','3m','6m','12m']).map(plan_key=>({
    plan_key, default_price:50000, details:'توضیحات پلن', v2_plan_id:1, enable:1
  }))
})
const tariffs = {status:'ok', v2_options:[{id:1,label:'پلن اول',service_type:'v2ray'}],
  volume_groups:[group(1,true),group(2,true)],groups:[group(1),group(2),group(3,false,'smartdns')]}
const browser = await chromium.launch({executablePath:process.env.SPEEDBOX_TEST_CHROME || undefined,args:['--no-sandbox']})
try {
  for (const width of [390,1280,320,768]) {
    const page = await browser.newPage({viewport:{width,height:900}})
    page.setDefaultTimeout(4500)
    const errors = [], saved = []
    page.on('pageerror', err => {console.error(err.message);errors.push(err.message)})
    await page.addInitScript(version => {
      localStorage.token = 'fixture'
      localStorage.user = JSON.stringify({role:1})
      localStorage.panel_seen_version = version
    }, pkg.version + ':' + pkg.panelRelease.revision)
    await page.route('**/*', route => {
      const url = new URL(route.request().url()), p = url.pathname
      if (url.hostname !== 'panel.test') return route.abort()
      if (p === '/admin/settings') return route.fulfill({contentType:'text/html; charset=utf-8',body:html})
      if (p.startsWith('/api/')) {
        let json = {status:'ok',data:[],count:0}
        if (p === '/api/admin/tariffs') {
          if (route.request().method()==='PUT') saved.push(route.request().postDataJSON())
          else json = tariffs
        }
        if (p === '/api/admin/payment-settings') json.data = {methods:{card:{},crypto:{}},crypto_wallet:{}}
        if (p === '/api/user-bot/settings') json = {status:'success',data:{}}
        return route.fulfill({json})
      }
      const file = path.join(root,'public',p)
      return existsSync(file) ? route.fulfill({path:file}) : route.abort()
    })
    await page.goto('http://panel.test/admin/settings')
    const section = page.locator('.settings-stack > .settings-card').first()
    const header = section.locator('.settings-card__header').first()
    await header.click()
    const volume = page.locator('#tariff-card-db_volume_1')
    const timed = page.locator('#tariff-card-db_2')
    const dns = page.locator('#tariff-card-db_3')
    const toggle = card => card.locator('.tariff-details-toggle')
    await toggle(volume).waitFor()
    await page.evaluate(()=>document.fonts.ready)
    assert.equal(await section.locator('.tariff-details-toggle[aria-expanded=false]').count(),5)
    assert.equal(await section.locator('.tariff-group-title:visible').count(),5)
    assert.equal(await section.locator('.tariff-table:visible').count(),0)
    if (process.env.PREVIEW) await page.screenshot({path:'../plans'+width+'.png'})
    await toggle(volume).click()
    await toggle(timed).press('Enter')
    assert.equal(await volume.locator('[data-tariff-key]').count(),1)
    assert.equal(await timed.locator('[data-tariff-key]').count(),6)
    if (process.env.PREVIEW) await volume.screenshot({path:'../vol'+width+'.png'})
    const price = timed.locator('[data-tariff-key="3m"] .td-price input')
    await price.fill('123456')
    await toggle(timed).click()
    await section.locator('.tariff-sort-toggle').last().click()
    assert.equal(await toggle(timed).isVisible(),false)
    await timed.locator('button[title="انتقال به بالا"]').click()
    await section.locator('.tariff-sort-toggle').last().click()
    await toggle(timed).click()
    assert.equal(await price.inputValue(),'123,456')
    assert.equal(await toggle(volume).getAttribute('aria-expanded'),'true')
    await toggle(dns).click()
    assert.equal(await dns.locator('[data-tariff-key]').count(),5)
    await header.click()
    await header.click()
    assert.equal(await price.inputValue(),'123,456')
    await price.fill('')
    await toggle(timed).click()
    const save = section.locator('.card-save-actions button').last()
    await save.click()
    await price.waitFor()
    assert.ok(await price.evaluate(e=>document.activeElement===e))
    assert.equal(saved.length,0)
    await price.fill('125000')
    await toggle(timed).click()
    await save.click()
    await page.waitForFunction(()=>document.querySelectorAll('.tariff-details-toggle[aria-expanded=false]').length===5)
    assert.equal(saved.length,1)
    assert.equal(saved[0].groups[0].id,2)
    assert.equal(saved[0].groups[0].items.find(i=>i.plan_key==='3m').default_price,'125000')
    assert.equal(saved[0].volume_groups.length,2)
    assert.ok(!JSON.stringify(saved[0]).includes('detailsOpen'))
    const bulk = section.locator('.bulk-box')
    assert.equal(await bulk.locator('input[type="checkbox"]').count(),0)
    assert.match(await bulk.locator('.bulk-hint').innerText(),/همه پلن‌ها و قیمت‌های شخصی‌سازی‌شده/)
    assert.equal(await section.locator('.tariff-groups-toolbar').count(),2)
    for (const card of [timed,volume]) {
      const delta=await card.evaluate(el=>{
        const h=el.querySelector('.tariff-group-head').getBoundingClientRect()
        const t=el.querySelector('.tariff-details-toggle').getBoundingClientRect()
        return Math.max(Math.abs(h.width-t.width),Math.abs(h.left-t.left))
      })
      assert.ok(delta<1, 'misaligned details at '+width)
    }
    for (const mode of ['increase','decrease']) {
      await bulk.locator('input[value="'+mode+'"]').check()
      await bulk.locator('input[type="number"]').fill('12.5')
      const [req] = await Promise.all([
        page.waitForRequest(r=>r.url().endsWith('/admin/tariffs/percent-adjust') && r.method()==='POST'),
        save.click()
      ])
      assert.deepEqual(req.postDataJSON(),{mode,percent:12.5})
      assert.ok(!('bulk' in saved.at(-1)))
      await page.waitForFunction(()=>document.querySelector('.bulk-percent input').value==='')
    }
    for (const row of await section.locator('.tariff-groups-toolbar').all()) {
      await row.locator('button').first().click()
      const added = row.locator('xpath=following-sibling::div[starts-with(@id,"tariff-card-new_")][1]')
      assert.equal(await toggle(added).getAttribute('aria-expanded'),'true')
    }
    assert.deepEqual(errors,[])
    console.log('Tariff details passed at '+width+'px')
    await page.close()
  }
} finally { await browser.close() }
