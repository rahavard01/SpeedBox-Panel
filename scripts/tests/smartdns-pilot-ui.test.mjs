import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require(process.env.SPEEDBOX_TEST_JSDOM || 'jsdom');
const source = await readFile(new URL('../../public/speedbox/managed-vpn-services.js', import.meta.url), 'utf8');
const hosts = [
  { id: 11, name: 'Lab Iran', host: '192.0.2.11', status: 'ready' },
  { id: 22, name: 'Lab foreign', host: '192.0.2.22', status: 'ready' },
];
const baseRow = {
  id: 51, name: 'Lab DNS', dns_primary: '192.0.2.22', enabled: true, managed_server_id: 22,
  doh_host: 'dns.example.test', doh_port: 443, ingress_instance_id: 52,
  ingress: { managed_server_id: 11, dns_primary: '192.0.2.11', doh_host: 'dns.example.test' },
};

async function mount(row, gaming = false) {
  const dom = new JSDOM('<main></main><aside></aside>', { runScripts: 'outside-only' });
  const win = dom.window;
  const main = win.document.querySelector('main');
  const modal = win.document.querySelector('aside');
  const posts = [];
  const errors = [];
  let close;
  let session;
  win.SpeedboxVpnManagement = {
    esc: value => String(value ?? ''),
    toolbar: () => '<button data-sdns-new>Add</button><input id="sdnsSearch"><div data-sdns-list></div>',
    table: (_, body) => '<table><tbody>' + body + '</tbody></table>',
    status: () => '', operationPending: () => false, scheduleResultExpiry: () => undefined,
  };
  win.SpeedboxCertificateDns = { render: () => '', bind() {}, capture() {} };
  win.eval(await readFile(new URL('../../public/speedbox/infrastructure.js', import.meta.url), 'utf8'));
  win.eval(await readFile(new URL('../../public/speedbox/smartdns-engine.js', import.meta.url), 'utf8'));
  win.eval(source);
  const ui = {
    async api(uri, options) {
      if (uri === '/smartdns-lab') return { sessions: session ? [session] : [], catalog: [{ id: 'google-1' }], trials: [], rules: [], versions: [],
        proxy_pilot: { available: true, pilots: [] }, gaming_services: gaming ? [row.id] : [] };
      if (uri === '/smartdns-lab/engine/' + row?.id) return {hosts:{entry:{ state:'ready', resolver:{} }},knowledge:{}};
      if (uri.startsWith('/smartdns-lab/inventory?')) return {rows:[],total:0,more:false};
      if (!gaming && uri === '/smartdns-lab/proxy/' + row?.id + '?gaming=1') return {gaming:{state:'disabled'}};
      if (gaming && uri === `/smartdns-lab/proxy/${row.id}?gaming=1`) {
        return { gaming: { state: 'ready', hosts: { entry: { state: 'ready', ready: 2, rules: 2, connections: 1, entry_payload_bytes: 456, ready_domains: ['login.ea.com', 'signin.ea.com'] } } } };
      }
      if (session && uri === `/smartdns-lab/sessions/${session.id}` && options.method === 'DELETE') return {items:[]};
      if (session && uri === `/smartdns-lab/sessions/${session.id}` && options.method === 'GET') {
        return { items: [{ name: 'video.sample.net', type: 'A', phase: 'feature', asn: 44244, sample: 'b'.repeat(64),
          confidence: 0.5, destinations: ['1.2.3.4'], rcodes: { 0: 1 }, comparable: true }] };
      }
      if (uri.startsWith('/smartdns-lab/subscriptions/')) {
        assert.equal(uri, `/smartdns-lab/subscriptions/${row.id}?q=te`);
        return { subscriptions: [{ username: 'test-sample.test', email: 'test@sample.test' }] };
      }
      if (uri === '/smartdns-lab/sessions' && options.method === 'POST') {
        const data = JSON.parse(options.body);
        posts.push({ uri, method: options.method, data });
        session = { id: 'a'.repeat(32), service_id: row.id, status: 'active', configuration: { scenario: data.scenario }, ends_at: 2000000000 };
        return { session: session.id };
      }
      if (uri === '/smartdns-lab/comparisons') {
        posts.push({ uri, method: options.method, data: JSON.parse(options.body) });
        return {comparison:'e'.repeat(32), domain:'video.sample.net', window:1, state:'measure_forced_direct'};
      }
      if (options) {
        posts.push({ uri, method: options.method, data: JSON.parse(options.body || 'null') });
        return {};
      }
      if (uri === '/servers') return { data: hosts };
      assert.equal(uri, '/smartdns');
      return { data: row ? [row] : [] };
    },
    openModal(_, html, { onClose }) { modal.innerHTML = html; close = onClose; },
    modalBody: () => modal,
    closeModal() { modal.innerHTML = ''; close(); },
    toast(message, kind) { if (kind === 'error') errors.push(message); },
  };
  const management = win.SpeedboxManagedService.mount(main, ui, 'smartdns');
  await management.load();
  function open() {
    main.querySelector(row ? '[data-action="edit"]' : '[data-sdns-new]').click();
    return modal.querySelector('form');
  }
  async function save(form) {
    const button = form.querySelector('[type="submit"]');
    form.dispatchEvent(new win.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button }));
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(errors, []);
    return posts.at(-1);
  }
  function change(control, value) {
    if (control.type === 'checkbox') control.checked = value;
    else control.value = value;
    control.dispatchEvent(new win.Event('change', { bubbles: true }));
  }
  async function openLab() {
    main.querySelector('[data-sdns-lab]').click();
    await new Promise(resolve => setImmediate(resolve));
    return modal;
  }
  return { open, openLab, save, change, close() { management.dispose(); win.close(); } };
}

function assertSimpleResolverFields(form) {
  assert.equal(form.elements.upstream.placeholder, 'خودکار');
  assert.equal(form.elements.upstream_port.placeholder, '53');
  assert(!form.querySelector('[name^="smartdns_pilot"]'));
  assert(!form.textContent.includes('برای بالادست تونلی، آدرس DNS قابل دسترس از مسیر خصوصی تونل را وارد کنید.'));
}

for (const mode of ['direct', 'tunnel']) {
  for (const manual of [false, true]) {
    const harness = await mount();
    try {
      const form = harness.open();
      const controls = form.elements;
      assertSimpleResolverFields(form);
      harness.change(controls.managed_server_id, '22');
      harness.change(controls.smartdns_mode, mode);
      if (mode === 'tunnel') harness.change(controls.ingress_server_id, '11');
      controls.upstream.value = manual ? '8.8.8.8' : '';
      controls.upstream_port.value = manual ? '5353' : '';
      const { method, data } = await harness.save(form);
      assert.equal(method, 'POST');
      assert.equal(data.ingress_server_id, mode === 'tunnel' ? 11 : undefined);
      assert.deepEqual(data.configuration, manual ? { upstream: '8.8.8.8', upstream_port: 5353 }
        : { upstream: null, upstream_port: null });
    } finally {
      harness.close();
    }
  }
}

for (const address of [null, '8.8.8.8']) {
  const managed = {
    ...baseRow,
    configuration: { upstream: address, upstream_port: 53, managed_tunnel: { id: 7 },
      pilot: { resolve_from: 'foreign', ecs: true } },
  };
  const harness = await mount(managed);
  try {
    const form = harness.open();
    assertSimpleResolverFields(form);
    assert.equal(form.elements.upstream.value, address ?? '');
    const { method, data } = await harness.save(form);
    assert.equal(method, 'PUT');
    assert.deepEqual(data.configuration, { upstream: address, upstream_port: 53 });
  } finally {
    harness.close();
  }
}

const legacy = await mount({ ...baseRow, configuration: { upstream: '1.1.1.1' } });
try {
  const form = legacy.open();
  assertSimpleResolverFields(form);
  const { data } = await legacy.save(form);
  assert.equal(data.ingress_instance_id, 52);
  assert(!Object.hasOwn(data.configuration, 'pilot'));
} finally {
  legacy.close();
}

const laboratory = await mount({ ...baseRow, configuration: { upstream: null } }, true);
try {
  const modal = await laboratory.openLab();
  assert.equal(modal.querySelectorAll('[role=tab]').length,2);
  assert(modal.textContent.includes('دامنه‌های پروکسی‌شده'));
  modal.querySelector('[data-tab=diagnosis]').click();
  const registration = modal.querySelector('[data-form=start]');
  assert(registration);
  assert.equal(registration.elements.consent, undefined);
  const username = registration.elements.username;
  assert.equal(username.getAttribute('role'), 'combobox');
  username.focus(); username.value = 'te'; username.dispatchEvent(new modal.ownerDocument.defaultView.Event('input'));
  await new Promise(resolve => setTimeout(resolve,220));
  assert.equal(registration.querySelector('[role=option]').dataset.email, 'test@sample.test');
  assert.equal(username.value, 'te');
  assert.equal(registration.elements.service_id.value, String(baseRow.id));
  laboratory.change(username, 'test@sample.test');
  laboratory.change(registration.elements.game, 'Game');
  laboratory.change(registration.elements.platform, 'Android');
  const sent = await laboratory.save(registration);
  assert.equal(sent.uri, '/smartdns-lab/sessions');
  assert.equal(sent.data.username, 'test@sample.test');
  assert.equal(sent.data.consent, true);
  assert.equal(sent.data.minutes, 10);
  assert.equal(sent.data.platform, 'Android');
  assert(!('subject' in sent.data) && !('variant' in sent.data));
  assert(modal.textContent.includes('وارد حساب بازی شود'));
  modal.querySelector('[data-lab-action=report]').click();
  await new Promise(resolve => setImmediate(resolve));
  const comparison = modal.querySelector('[data-form=compare]');
  const compared = await laboratory.save(comparison);
  assert.equal(compared.uri, '/smartdns-lab/comparisons');
  assert.deepEqual(compared.data, { service_id: 51, username: 'test@sample.test', capture: 'a'.repeat(32), target: 'video.sample.net' });
  assert(modal.textContent.includes('آزمون مستقیم'));
  modal.querySelector('[data-tab=engine]').click();
  modal.querySelector('[data-lab-action=open-bank]').click();
  await new Promise(resolve => setImmediate(resolve));
  assert(!modal.textContent.includes('افزودن دامنه'));
  assert(!modal.textContent.includes('افزودن قانون'));
} finally {
  laboratory.close();
}

console.log('Smart DNS normal forms, session capture, direct comparison, and domain inventory passed.');
