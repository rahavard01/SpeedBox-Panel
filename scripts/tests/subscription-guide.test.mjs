import assert from 'node:assert/strict'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

const { JSDOM } = await import(process.env.SPEEDBOX_TEST_JSDOM || 'jsdom')
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const publicEdition = existsSync(path.join(root, '.speedbox-public-edition.json'))
const presentation = readFileSync(path.join(root, 'public/speedbox/subscription-guide.js'), 'utf8')
const omitted = ['تماشای یوتیوب بدون تبلیغات', 'باز کردن سایت‌های نتفلیکس و اسپاتیفای']
const retained = ['انتخاب خودکار بهترین سرور', 'باز کردن سایت‌های ایرانی بدون نیاز به خاموش کردن وی پی ان', 'به اشتراک گذاری وی پی ان با دیگر دستگاهها']
const deviceCounts = { v2ray: 3, wireguard: 3, anyconnect: 3, openvpn: 3, ikev2: 2, l2tp: 2, outline: 3, smartdns: 4 }
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}

function fixture(defaults) {
  const result = spawnSync(process.env.SPEEDBOX_TEST_PHP || 'php',
    [path.join(root, 'scripts/tests/subscription-guides-fixture.php'), ...defaults ? [defaults] : []],
    { cwd: root, encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 })
  assert.equal(result.status, 0, result.error?.message || result.stderr || result.stdout.slice(0, 500))
  return JSON.parse(result.stdout)
}

function inspect(html, callback) {
  const { window } = new JSDOM(html, { runScripts: 'outside-only', url: 'https://fixture.example/' })
  window.matchMedia = () => ({ matches: true })
  try {
    window.eval(presentation)
    window.eval([...window.document.scripts].find(script => script.textContent.includes('function openTutorial')).textContent)
    return callback(window, window.document)
  } finally {
    window.close()
  }
}

function verifyDownload(doc, url) {
  const link = doc.querySelector('.app-summary #modalDownload')
  check(!link.hidden && link.href === url && link.textContent.trim() === 'دانلود برنامه', 'The download button appears above the steps')
  check(![...doc.querySelectorAll('#modalSteps a')].some(stepLink => stepLink.href === url), 'The program download is not repeated in the steps')
  check(link.target === '_blank' && link.rel.includes('noopener') && link.querySelector('svg path'), 'The download keeps its icon and opens in its own tab')
}

function verifyViews(views, isPublic) {
  const originalSteps = {}
  for (const [service, count] of Object.entries(deviceCounts)) {
    inspect(views[service], (window, doc) => {
      const cards = [...doc.querySelectorAll('.tutorial-item')]
      check(cards.length === count, `Correct platform count for ${service}`)
      if (service === 'v2ray') {
        check([...doc.querySelectorAll('.platform-app')].map(el => el.textContent).join(',') === 'Streisand,SPEEDBOX,SPEEDBOX', 'V2Ray cards retain their app names')
      } else {
        check(!doc.querySelector('#copyButton'), `No V2Ray import control on a ${service} account`)
        check(doc.querySelector('#subscriptionConnection'), `Connection details are available for ${service}`)
      }
      for (const card of cards) {
        const platform = card.dataset.platform
        window.openTutorial(platform)
        const modal = doc.querySelector('#tutorialModal')
        const steps = [...doc.querySelectorAll('#modalSteps li')]
        check(modal.getAttribute('aria-hidden') === 'false', `Modal opens for ${service}/${platform}`)
        check(doc.activeElement.id === 'tutorialModalTitle', 'Opening a guide focuses the title instead of scrolling to the footer')
        check(doc.querySelector('#tutorialModalTitle').textContent === 'راهنمای اتصال ' + card.querySelector('.platform-name').textContent, 'Title matches the selected device')
        check(steps.length > 0 && steps[0].querySelector('.step-number').textContent === '۱', 'Steps use Persian numbering')
        if (service === 'v2ray') {
          originalSteps[platform] = steps.map(el => el.textContent)
          const features = [...doc.querySelectorAll('#speedboxFeatures li')].map(el => el.textContent)
          if (platform === 'ios') {
            check(steps.length === 7 && features.length === 0 && doc.querySelector('#modalAppName').textContent === 'Streisand', 'Complete original iPhone guide')
            check(doc.querySelector('#modalDownload').hidden, 'A guide without a download URL hides the button')
          } else {
            verifyDownload(doc, 'https://io.subupdatefast.info/Download/speedbox/SPEEDBOX.' + (platform === 'android' ? 'apk' : 'exe'))
            check(steps[0].textContent.includes('در بالای راهنما'), 'The built-in instructions point to the download button')
            check(retained.every(note => features.includes(note)) && features.length === (isPublic ? 3 : 5), 'Original edition features are visible')
            check(omitted.every(note => features.includes(note) === !isPublic), 'Public export filters edition-specific notes')
          }
        } else {
          check(doc.querySelector('.guide-action[href="#subscriptionConnection"]'), 'Guide action leads to the matching account details')
        }
        window.closeTutorial()
        check(modal.getAttribute('aria-hidden') === 'true' && doc.activeElement === card, 'Closing the modal restores focus')
      }
    })
  }
  return originalSteps
}

const original = fixture()
const privateSteps = verifyViews(original.views, publicEdition)
inspect(original.telegram, (window, doc) => {
  const header = doc.querySelector('main .card-header')
  const bot = header.querySelector('.subscription-bot-link')
  check(header.classList.contains('card-header--with-bot') && bot?.textContent.includes('ربات تلگرام'), 'The bot action appears in the status header')
  check(bot.href === 'https://t.me/FixturePartnerBot' && bot.target === '_blank' && bot.rel.includes('noreferrer'), 'The bot link exposes only the public username')
})
inspect(original.views.v2ray, (window, doc) => {
  check(!doc.querySelector('.subscription-bot-link, .card-header--with-bot'), 'A missing bot leaves the original centered status header')
})
inspect(original.saved, (window, doc) => {
  window.openTutorial('ios')
  const first = doc.querySelector('#modalSteps li')
  check(first.textContent.includes('<b>به صورت متن</b>') && !first.querySelector('b'), 'Admin guide text is rendered as literal text')
  check(first.querySelector('a')?.href === 'https://fixture.example/help', 'Legacy help links still render on the correct step')
  verifyDownload(doc, 'https://fixture.example/download')
  check(doc.querySelector('#modalAppName').textContent === 'Fixture Client', 'Portal displays saved app name')
})
inspect(original.withIcon, (window, doc) => {
  const appIcon = doc.querySelector('#modalAppIcon')
  const headerIcon = doc.querySelector('#modalPlatformIcon')
  window.openTutorial('ios')
  const image = appIcon.querySelector('img')
  check(image.getAttribute('src').startsWith('/storage/subscription-guides/icons/'), 'The portal loads the uploaded icon')
  check(image.hidden && appIcon.querySelector('svg'), 'The device icon is available while the file loads')
  image.dispatchEvent(new window.Event('load'))
  check(!image.hidden && !appIcon.querySelector('svg') && headerIcon.querySelector('svg'), 'A loaded image replaces only the program badge')
  window.closeTutorial()
  window.openTutorial('ios')
  appIcon.querySelector('img').dispatchEvent(new window.Event('error'))
  check(!appIcon.querySelector('img') && appIcon.querySelector('svg'), 'An unavailable image restores the device icon')
  window.closeTutorial()
  window.openTutorial('android')
  check(!appIcon.querySelector('img') && appIcon.querySelector('svg'), 'Unconfigured guides retain their own device icon')
})
inspect(original.legacy, (window, doc) => {
  window.openTutorial('ios')
  const [first, second, third] = doc.querySelectorAll('#modalSteps li')
  check(first.querySelector('a')?.href === 'https://fixture.example/help', 'The step link stays on its own step')
  verifyDownload(doc, 'https://fixture.example/download')
  check(second.textContent.includes('در بالای راهنما') && !second.querySelector('a'), 'The old download instruction points to the new location')
  check(third.textContent.includes('از لینک زیر') && third.querySelector('a')?.href === 'https://fixture.example/handout', 'References to other files are preserved')
})
inspect(original.modern, (window, doc) => {
  window.openTutorial('ios')
  const first = doc.querySelector('#modalSteps li')
  check(first.querySelectorAll('a').length === 2, 'Every inline HTTPS address becomes a link')
  check(first.querySelector('a').href === 'https://fixture.example/help?a=1&b=2', 'Parentheses and Persian punctuation stay outside the URL')
  check(first.querySelectorAll('a')[1].textContent === 'https://fixture.example/faq', 'A link is rendered with its own address')
  check(!first.querySelector('b') && first.textContent.includes('<b>متن</b>'), 'Inline text is kept as text')
  verifyDownload(doc, 'https://fixture.example/download')
  check(doc.querySelector('#modalSteps li:nth-child(2)').textContent.includes('دکمهٔ «دانلود برنامه»'), 'An old inline download URL becomes a reference to the button')
  check(doc.querySelector('#guideNotesTitle').textContent === 'راهنمای تکمیلی نمونه', 'The custom notes heading reaches the portal')
  check(doc.querySelector('#modalConnectionAction').textContent === 'کپی لینک اشتراک', 'The V2Ray guide uses the same label as the main copy button')
  check(doc.querySelector('#modalConnectionAction').previousElementSibling.querySelector('rect'), 'The V2Ray copy icon is rendered inline')
})
if (!publicEdition) {
  const temporary = mkdtempSync(path.join(tmpdir(), 'speedbox-public-guide-'))
  try {
    const originalConfig = readFileSync(path.join(root, 'config/subscription-guides.php'), 'utf8')
    const exported = spawnSync('python3', ['-c', 'import runpy,sys; print(runpy.run_path(sys.argv[1])["public_subscription"](sys.stdin.read()),end="")',
      path.join(root, 'scripts/public-release/export.py')], { input: originalConfig, encoding: 'utf8' })
    assert.equal(exported.status, 0, exported.stderr)
    const publicConfig = path.join(temporary, 'subscription-guides.php')
    writeFileSync(publicConfig, exported.stdout)
    assert.deepEqual(verifyViews(fixture(publicConfig).views, true), privateSteps, 'Public V2Ray preserves instructions and download URLs')
  } finally {
    rmSync(temporary, { recursive: true, force: true })
  }
}
console.log(`PASS: ${checks} rendered guide checks with isolated admin HTTP persistence`)
