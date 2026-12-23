import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

const source = readFileSync(new URL('../../public/speedbox/telegram-broadcast-status.js', import.meta.url), 'utf8')
const usersPath = '/api/user-bot/broadcast/status'
const partnersPath = '/api/admin/bot/broadcast/status'
const completed = {
  id: 18, created_at: '۱۰:۳۰ ۱۴۰۵/۰۹/۱۷', finished_at: '۱۴۰۵/۰۹/۱۷ ۱۰:۳۲', message: 'ارسال پیام گروهی به پایان رسید.\n✅ ارسال موفق: ۳ نفر',
  counts: { total: 5, sent: 3, failed: 1, uncertain: 1 },
}
const pending = { id: 19, created_at: '۱۱:۰۰', finished_at: null, message: 'ارسال پیام گروهی در حال انجام است.' }
const partners = { ...completed, id: 9, created_at: '۰۹:۰۰', finished_at: '۰۹:۰۴', counts: { ...completed.counts, sent: 0 } }

class Element {
  children = []
  dataset = {}
  attrs = new Map()
  listeners = new Map()
  textContent = ''
  isConnected = true

  append(...children) { this.children.push(...children) }
  replaceChildren() { this.children = [] }
  setAttribute(key, value) { this.attrs.set(key, value) }
  removeAttribute(key) { this.attrs.delete(key) }
  addEventListener(name, callback) { this.listeners.set(name, callback) }
  getClientRects() { return [1] }
}

const responses = new Map([
  [usersPath, { busy: false, campaign: completed }],
  [partnersPath, { busy: false, campaign: partners }],
])
const requests = []
let token = 'fake-dashboard-token'

async function loadPage() {
  let tick, time = 1000
  const hooks = new Map()
  const buildCard = guide => {
    const card = new Element(), button = new Element()
    button.closest = () => button
    card.querySelector = selector => selector === '.userbot-broadcast-guide' ? { textContent: guide } : button
    const read = function content(node) {
      return [node.textContent, ...node.children.map(content)].join(' ')
    }
    return { card, button, read: () => read(card.children[0]).trim() }
  }
  const users = buildCard('کاربرانی که ربات را استارت کرده باشند')
  const reps = buildCard('نمایندگانی که داخل ربات لاگین کرده باشند')
  runInNewContext(source, {
    window: { setInterval: callback => { tick = callback } },
    document: {
      readyState: 'complete', hidden: false,
      createElement: () => new Element(),
      addEventListener: (name, callback) => hooks.set(name, callback),
      querySelectorAll: () => [users.card, reps.card],
      getElementById: () => new Element(),
    },
    MutationObserver: class { observe() {} },
    Date: { now: () => time },
    localStorage: { getItem: () => token },
    fetch: async (url, options) => {
      requests.push(url)
      assert.equal(options.headers.Authorization, 'Bearer ' + token)
      const result = responses.get(url)
      return { ok: result !== null, json: async () => result }
    },
  })
  const settle = () => new Promise(resolve => setImmediate(resolve))
  await settle()
  return {
    users, reps,
    async refresh() { hooks.get('visibilitychange')(); await settle() },
    async wait() { time += 11000; tick(); await settle() },
  }
}

let tab = await loadPage()
assert.match(tab.users.read(), /ثبت: ۱۰:۳۰ ۱۴۰۵\/۰۹\/۱۷.*پایان: ۱۰:۳۲ ۱۴۰۵\/۰۹\/۱۷/)
assert.match(tab.users.read(), /کل گیرندگان ۵ نفر.*ارسال موفق ۳ نفر.*ارسال ناموفق ۱ نفر.*نتیجه نامشخص ۱ نفر/)
assert.doesNotMatch(tab.users.read(), /به پایان رسید/, 'completed status replaces the redundant message')
assert.match(tab.reps.read(), /۰۹:۰۰.*۰۹:۰۴.*ارسال موفق ۰ نفر/)
responses.set(usersPath, null)
await tab.wait()
assert.match(tab.users.read(), /ارسال موفق ۳ نفر/, 'failed fetch preserves the previous report')

responses.set(usersPath, { busy: true, campaign: pending })
await tab.refresh()
assert.match(tab.users.read(), /در حال انجام/)
assert.doesNotMatch(tab.users.read(), /ارسال موفق ۳ نفر/)
assert.ok(tab.users.button.attrs.has('inert'))
assert.ok(!tab.reps.button.attrs.has('inert'))
let stopped = false
tab.users.card.listeners.get('click')({
  target: tab.users.button, preventDefault() {}, stopImmediatePropagation() { stopped = true },
})
assert.ok(stopped, 'busy button blocks submission independently of legacy Vue state')

tab = await loadPage()
assert.match(tab.users.read(), /۱۱:۰۰/)
assert.ok(tab.users.button.attrs.has('inert'), 'refresh restores busy state')
responses.set(usersPath, { busy: false, campaign: { ...completed, id: pending.id, created_at: pending.created_at, finished_at: '۱۱:۰۱' } })
await tab.refresh()
assert.match(tab.users.read(), /پایان‌یافته/)
assert.match(tab.users.read(), /۱۱:۰۱/)
assert.ok(!tab.users.button.attrs.has('inert'))

responses.set(usersPath, { busy: false, campaign: { ...completed, counts: null } })
await tab.refresh()
assert.match(tab.users.read(), /ارسال موفق: ۳ نفر/, 'older API responses still display the plain-text result')

token = null
await tab.refresh()
assert.equal(tab.users.read(), '', 'previous result is cleared on logout')
assert.ok(requests.includes(usersPath) && requests.includes(partnersPath))
console.log('PASS: separate bot status, transient failure, new submission, refresh, completion, and logout.')
