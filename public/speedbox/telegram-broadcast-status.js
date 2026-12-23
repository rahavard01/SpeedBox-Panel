(() => {
  const cards = new Map()
  const selector = '.userbot-broadcast-card'
  const statusBase = '/api'
  const countFormat = new Intl.NumberFormat('fa-IR')
  const metrics = [
    ['total', 'کل گیرندگان'],
    ['sent', 'ارسال موفق'],
    ['failed', 'ارسال ناموفق'],
    ['uncertain', 'نتیجه نامشخص'],
  ]
  let booted = false

  function add(card) {
    const button = card.querySelector('.userbot-broadcast-actions button')
    if (!button) return
    const guide = card.querySelector('.userbot-broadcast-guide')?.textContent || ''
    const path = guide.includes('نمایندگان') ? '/admin/bot/broadcast/status' : '/user-bot/broadcast/status'
    const report = document.createElement('section')
    report.className = 'speedbox-broadcast-report'
    report.setAttribute('aria-live', 'polite')
    report.dir = 'rtl'
    report.hidden = true
    card.append(report)
    cards.set(card, { button, path, report, next: 0, eagerUntil: 0, busy: false, refreshing: false, signature: null, token: null })

    // Catch clicks and keyboard activations even if a legacy build re-renders the button.
    card.addEventListener('click', event => {
      const state = cards.get(card)
      if (!state || event.target.closest('.userbot-broadcast-actions button') !== state.button) return
      if (state.busy) {
        event.preventDefault()
        event.stopImmediatePropagation()
        return
      }
      state.eagerUntil = Date.now() + 12000
      state.next = Date.now() + 750
    }, true)
  }

  function draw(state, data) {
    state.busy = !!data.busy
    if (state.busy) {
      state.button.setAttribute('aria-disabled', 'true')
      state.button.setAttribute('inert', '')
    } else {
      state.button.removeAttribute('aria-disabled')
      state.button.removeAttribute('inert')
    }

    const campaign = data.campaign
    const signature = JSON.stringify(campaign)
    if (signature === state.signature) return
    state.signature = signature
    state.report.hidden = !campaign
    state.report.replaceChildren()
    if (!campaign) return

    const header = document.createElement('div')
    header.className = 'speedbox-broadcast-header'
    const title = document.createElement('strong')
    title.textContent = 'آخرین ارسال'
    const status = document.createElement('span')
    status.className = 'speedbox-broadcast-status'
    status.dataset.state = campaign.finished_at ? 'finished' : 'running'
    status.textContent = campaign.finished_at ? 'پایان‌یافته' : 'در حال انجام'
    header.append(title, status)

    const dates = document.createElement('div')
    dates.className = 'speedbox-broadcast-dates'
    for (const [label, value] of [['ثبت', campaign.created_at], ['پایان', campaign.finished_at]]) {
      if (!value) continue
      const row = document.createElement('span')
      row.className = 'speedbox-broadcast-date'
      const caption = document.createElement('span')
      caption.textContent = label + ':'
      row.append(caption)
      const parts = value.trim().split(/\s+/)
      const clock = parts.findIndex(part => /^[0-9۰-۹]+:[0-9۰-۹]+$/.test(part))
      const display = parts.length === 2 && clock >= 0 ? [parts[clock], parts[1 - clock]] : [value]
      for (const part of display) {
        const timestamp = document.createElement('bdi')
        timestamp.dir = 'ltr'
        timestamp.textContent = part
        row.append(timestamp)
      }
      dates.append(row)
    }
    state.report.append(header, dates)
    if (!campaign.counts && campaign.message) {
      const message = document.createElement('div')
      message.className = 'speedbox-broadcast-result'
      message.textContent = campaign.message
      state.report.append(message)
    }
    if (campaign.counts) {
      const summary = document.createElement('dl')
      summary.className = 'speedbox-broadcast-metrics'
      for (const [key, label] of metrics) {
        const item = document.createElement('div')
        item.dataset.metric = key
        const name = document.createElement('dt')
        name.textContent = label
        const value = document.createElement('dd')
        value.textContent = countFormat.format(campaign.counts[key] ?? 0) + ' نفر'
        item.append(name, value)
        summary.append(item)
      }
      state.report.append(summary)
    }
  }

  async function refresh(card, state) {
    const token = localStorage.getItem('token')
    if (token !== state.token) {
      state.token = token
      state.next = 0
      draw(state, { busy: false, campaign: null })
    }
    if (!token || state.refreshing || state.next > Date.now() || document.hidden || !card.getClientRects().length) return

    state.refreshing = true
    const previousDue = state.next
    try {
      const response = await fetch(statusBase + state.path, {
        headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
        cache: 'no-store',
      })
      if (!response.ok) return
      const result = await response.json()
      // A late response from a previous login/session must never update the page.
      if (card.isConnected && localStorage.getItem('token') === token) draw(state, result)
    } catch {
      // Keep the last known report visible during transient connection failures.
    } finally {
      const now = Date.now()
      if (state.next === previousDue) {
        state.next = now + (state.busy ? 3500 : now < state.eagerUntil ? 1000 : 10000)
      }
      state.refreshing = false
    }
  }

  function tick() {
    for (const [card, state] of cards) {
      if (!card.isConnected) cards.delete(card)
      else refresh(card, state)
    }
  }

  function scan() {
    for (const card of document.querySelectorAll(selector)) {
      if (!cards.has(card)) add(card)
      else {
        const state = cards.get(card)
        const button = card.querySelector('.userbot-broadcast-actions button')
        if (button && button !== state.button) {
          state.button = button
          state.signature = null
          state.next = 0
        }
      }
    }
    tick()
  }

  function boot() {
    if (booted) return
    const app = document.getElementById('app')
    if (!app) return
    booted = true
    scan()
    const observer = new MutationObserver(events => {
      // Status rendering only changes our own subtree.
      if (events.some(event => !event.target.closest?.('.speedbox-broadcast-report'))) scan()
    })
    observer.observe(app, { childList: true, subtree: true })
    window.setInterval(tick, 750)
    document.addEventListener('visibilitychange', () => {
      if (document.hidden) return
      for (const state of cards.values()) state.next = 0
      tick()
    })
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true })
  else boot()
})()
