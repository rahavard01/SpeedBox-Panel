(() => {
  const { esc, toolbar, table, status, operationPending, scheduleResultExpiry } = window.SpeedboxVpnManagement;
  window.SpeedboxManagedService = {
    mount(content, ui, kind) {
      const outline = kind === 'outline';
      const ipsec = kind === 'ipsec';
      const service = ipsec ? 'IPsec' : outline ? 'Outline' : 'Smart DNS';
      const labels = ['نام', outline || ipsec ? 'سرور خروجی' : 'سرور ورودی', outline || ipsec ? 'آدرس اتصال' : 'آدرس DNS برای کاربر', 'اکانت‌ها', 'وضعیت', 'عملیات'];
      const endpoint = `/${kind}`;
      function capacity(row) {
        if (outline) {
          const count = value => value == null ? '—' : Number(value).toLocaleString('fa-IR');
          return `<small title="کلیدهای آنلاین / کلیدهای فعال"><bdi dir="ltr">${count(row.online_keys)} / ${count(row.active_keys)}</bdi> کلید</small>`;
        }
        if (!ipsec) return '';
        return [['ikev2', 'IKEv2'], ['l2tp', 'L2TP']].map(([key, name]) => {
          if (!row.capacity?.[key]) return '';
          const live = row.connections?.[key];
          const count = live == null ? '—' : Number(live).toLocaleString('fa-IR');
          return `<small title="اتصال هم‌زمان"><bdi dir="ltr">${name} ${count} / ${Number(row.capacity[key]).toLocaleString('fa-IR')}</bdi></small>`;
        }).join('');
      }
      function connectionAddress(row) {
        if (ipsec) return row.endpoint_host;
        if (outline) return `${row.endpoint_host}:${row.port}`;
        const ingress = row.ingress || rows.find(candidate => Number(candidate.id) === Number(row.ingress_instance_id));
        if (ingress && row.configuration?.relay_address && ingress.doh_host === row.doh_host) return ingress.dns_primary;
        return row.dns_primary;
      }
      let disposed = false, busy = false, editing = false, fetching = false;
      let timer, resultTimer, rows = [], hosts = [];

      const resultsView = window.SpeedboxVpnManagement.listState(content, 'sdns', labels, kind, ui.entityLayout, render);

      function schedule() {
        clearTimeout(timer);
        if (disposed) return;
        timer = setTimeout(() => {
          if (document.hidden || editing || busy || ui.isBusy?.()) schedule();
          else void load(true);
        }, rows.some(operationPending) ? 1500 : 5000);
      }

      async function load(background = false) {
        if (disposed || fetching) return;
        fetching = true;
        if (!content.querySelector('[data-sdns-list]')) content.innerHTML = toolbar(service, 'sdns');
        content.querySelector('[data-sdns-new]').onclick = () => form();
        if (kind === 'smartdns' && !content.querySelector('[data-sdns-lab]')) {
          const create = content.querySelector('[data-sdns-new]');
          create.closest('.entity-toolbar')?.classList.add('smartdns-toolbar');
          create.insertAdjacentHTML('afterend',
            '<button type="button" class="button primary smartdns-engine-trigger" data-sdns-lab>مدیریت موتور</button>');
          content.querySelector('[data-sdns-lab]').onclick = openLab;
        }
        resultsView.begin();
        try {
          const [data, servers] = await Promise.all([
            ui.api(endpoint), background && !resultsView.needsHosts() ? null : ui.api('/servers'),
          ]);
          if (disposed) return;
          rows = data.data;
          if (servers) hosts = servers.data;
          resultsView.ready();
          if (!editing) render();
        } catch (error) {
          if (!disposed && error.name !== 'AbortError') resultsView.fail();
        } finally {
          fetching = false;
          schedule();
        }
      }

      function render() {
        const list = content.querySelector('[data-sdns-list]');
        if (disposed || !list) return;
        const query = content.querySelector('#sdnsSearch').value.trim().toLowerCase();
        const filtered = rows.filter(row => [row.name, row.server?.name, connectionAddress(row)].join(' ').toLowerCase().includes(query));
        const now = Date.now();
        const html = table(labels, filtered.map(row => {
          const disabled = busy || operationPending(row) ? 'disabled' : '';
          const serverName = hosts.find(host => Number(host.id) === Number(row.ingress?.managed_server_id))?.name || row.server?.name || '—';
          return `<tr data-sdns-id="${Number(row.id)}"><td><b>${esc(row.name)}</b></td><td>${esc(serverName)}${capacity(row)}</td>
            <td><bdi dir="ltr">${esc(connectionAddress(row))}</bdi></td><td>${Number(row.accounts_count).toLocaleString('fa-IR')}</td>
            <td>${status(row, ui.operationStatus, now)}</td><td><div class="actions">
            <button class="button ${row.enabled ? 'entity-restart' : 'entity-install'}" data-action="${row.enabled ? 'disable' : 'enable'}" ${disabled}>${row.enabled ? 'غیرفعال‌سازی' : 'نصب و فعال‌سازی'}</button>
            <button class="button entity-edit" data-action="edit" ${disabled}>ویرایش</button>
            ${row.enabled ? `<button class="button entity-report" data-action="sync" ${disabled}>همگام‌سازی</button>` : ''}
            <button class="button entity-report" data-action="report">گزارش</button>
            <button class="button entity-delete" data-action="delete" ${disabled}>حذف</button>
            </div></td></tr>`;
        }).join(''), query);
        list.innerHTML = ui.entityLayout ? ui.entityLayout(html, kind) : html;
        clearTimeout(resultTimer);
        resultTimer = scheduleResultExpiry(filtered, now, render);
        for (const button of list.querySelectorAll('[data-action]')) {
          button.onclick = () => {
            const row = rows.find(item => item.id == button.closest('[data-sdns-id]').dataset.sdnsId);
            const action = button.dataset.action;
            if (action === 'report') return ui.showDeployments(row.id, kind);
            if (action === 'edit') return form(row);
            if (action === 'delete') return confirmDelete(row);
            return send(`/${row.id}/actions`, 'POST', { action });
          };
        }
      }

      function confirmDelete(row) {
        editing = true;
        ui.openModal('حذف سرویس', `<p>حذف سرویس «<bdi>${esc(row.name)}</bdi>» را تأیید کنید.</p>
          <div class="form-actions"><button class="button server-delete-confirm" data-confirm>تأیید</button>
          <button class="button cancel" data-close>انصراف</button></div>`, { kind: 'server-delete', onClose });
        const button = ui.modalBody().querySelector('[data-confirm]');
        button.onclick = () => send(`/${row.id}`, 'DELETE', null, button);
      }

      function onClose() {
        editing = false;
        schedule();
      }

      function openLab() {
        editing = true;
        let pilotTimer, searchTimer, statusTimer, statusRequest, bankRequest, closed = false;
        let panel, returnTab = 'engine';
        const checks = new Map();
        const inventoryLayout = window.matchMedia?.('(max-width: 767px)');

        function openSurface(bank = false) {
          ui.openModal(bank ? 'بانک دامنه‌ها' : 'مدیریت موتور', '<div data-lab-panel></div>', {
            kind: 'smartdns-engine', bare: true,
            onClose: () => {
              closed = true;
              clearTimeout(pilotTimer);
              clearTimeout(searchTimer);
              stopStatus();
              bankRequest?.abort();
              clearChecks();
              document.removeEventListener('visibilitychange', statusVisibility);
              inventoryLayout?.removeEventListener('change', inventoryResults);
              onClose();
            },
          });
          const body = ui.modalBody();
          const mount = body.querySelector('[data-lab-panel]');
          if (panel) mount.replaceWith(panel);
          else panel = mount;
          const footer = body.querySelector('[data-close]');
          if (bank && footer) {
            footer.textContent = 'بازگشت';
            footer.onclick = () => {
              if (!pending) navigate(returnTab);
            };
          }
        }

        const engineUI = window.SpeedboxSmartDnsEngine;
        const tabs = { engine: 'وضعیت موتور', diagnosis: 'عیب‌یابی' };
        const paths = { all: 'همه', direct: 'مستقیم', proxy: 'پروکسی', review: 'در حال بررسی', scoped: 'پروکسی محدود' };
        const phases = {
          'ea-login': ['ورود به حساب', 'وارد حساب بازی شود'],
          store: ['باز کردن فروشگاه', 'فروشگاه بازی را باز کند'],
          gameplay: ['پیدا کردن مسابقه', 'وارد صف مسابقه شود'],
          download: ['دانلود یا به‌روزرسانی', 'دانلود یا به‌روزرسانی بازی را شروع کند'],
          feature: ['باز کردن بازی', 'بازی را باز کند'],
        };
        const purposes = {
          publisher: 'ناشر', game: 'بازی', authentication: 'ورود به حساب', api: 'API',
          matchmaking: 'مسابقه', download: 'دانلود', media: 'رسانه', revoked: 'لغوشده',
        };
        const outcomes = {
          direct_sufficient: 'مسیر مستقیم برای این دامنه ثبت شد.',
          proxy_selected: 'مسیر پروکسی برای این دامنه ثبت شد و برای مشترک‌های این سرویس اعمال می‌شود.',
          inconclusive: 'مقایسه بدون تغییر مسیر پایان یافت.',
        };
        const serviceOptions = rows.map(row => [row.id, row.name]);
        let service = rows.find(row => row.enabled)?.id || rows[0]?.id;
        let tab = 'engine', offset = 0, limit = 20, query = '', path = 'all', pending = false, period = 'today';
        let engine, gaming, inventory, capture, report, comparison, draft;
        let editor = null, pilotReady = false, settings = {}, target = '';

        const sendLab = (endpoint, method = 'GET', payload, signal) => ui.api('/smartdns-lab' + endpoint,
          { method, body: payload ? JSON.stringify(payload) : undefined, signal });
        const options = (items, value) => items.map(([id, title]) =>
          `<option value="${esc(id)}" ${String(value) === String(id) ? 'selected' : ''}>${esc(title)}</option>`).join('');
        const select = (name, title, items, value, required = false) => `<label class="field"><span>${title}</span>
          <select class="form-input" name="${name}" aria-label="${esc(title)}" dir="auto" ${required ? 'required' : ''}>${options(items, value)}</select></label>`;
        const button = (key, title, style = 'entity-report') =>
          `<button type="button" class="button ${style}" data-lab-action="${key}">${title}</button>`;
        const data = form => Object.fromEntries(new FormData(form));
        const disclosure = (_key, title, body) => `<details class="wg-advanced managed-advanced"><summary>${title}</summary>
          <div class="engine-disclosure-body">${body}</div></details>`;
        const currentService = () => rows.find(row => String(row.id) === String(service));
        const notice = (message = '') => { const node = panel.querySelector('[data-lab-status]'); if (node) node.textContent = message; };

        function stopStatus() {
          clearTimeout(statusTimer);
          statusRequest?.abort();
          statusRequest = null;
        }

        function statusVisibility() {
          if (document.hidden) stopStatus();
          else if (tab === 'engine') void refreshStatus();
        }

        async function refreshStatus() {
          if (closed || document.hidden || tab !== 'engine' || !service || statusRequest) return;
          clearTimeout(statusTimer);
          const request = statusRequest = new AbortController();
          const id = service;
          try {
            await Promise.all([
              sendLab('/engine/' + id, 'GET', undefined, request.signal).then(main => {
                if (statusRequest !== request) return;
                engine = main;
                engineUI.updateStatus(panel, engine, gaming, period);
              }),
              sendLab('/proxy/' + id + '?gaming=1', 'GET', undefined, request.signal).then(proxy => {
                if (statusRequest !== request) return;
                gaming = proxy.gaming;
                engineUI.updateStatus(panel, engine, gaming, period);
              }),
            ].map(task => task.catch(() => {})));
          } finally {
            if (statusRequest === request) {
              statusRequest = null;
              if (!closed && !document.hidden && tab === 'engine') statusTimer = setTimeout(refreshStatus, 30000);
            }
          }
        }

        async function loadInventory() {
          clearTimeout(searchTimer);
          searchTimer = null;
          if (closed || tab !== 'domains' || !service) return;
          bankRequest?.abort();
          const request = bankRequest = new AbortController();
          const results = panel.querySelector('[data-bank-results]');
          results?.setAttribute('aria-busy', 'true');
          if (results && (!inventory || query)) results.innerHTML = window.SpeedboxVpnManagement.feedback(query ? 'search' : 'loading');
          try {
            const getPage = () => sendLab('/inventory?' + new URLSearchParams({ service_id: service, q: query, path, offset, limit }),
              'GET', undefined, request.signal);
            let page = await getPage();
            if (bankRequest !== request || closed) return;
            if (offset > 0 && offset >= page.total) {
              offset = Math.max(0, Math.ceil(page.total / limit) - 1) * limit;
              page = await getPage();
              if (bankRequest !== request || closed) return;
            }
            inventory = page;
            inventoryResults();
            notice();
          } catch (error) {
            if (bankRequest === request && !closed && error.name !== 'AbortError') {
              if (results) results.innerHTML = window.SpeedboxVpnManagement.feedback('error');
              notice(error.message);
            }
          } finally {
            if (bankRequest === request) {
              bankRequest = null;
              panel.querySelector('[data-bank-results]')?.removeAttribute('aria-busy');
            }
          }
        }

        function domainEditor() {
          if (!editor) return '';
          return `<form data-form="domain" class="panel-card configuration-card engine-session"><div class="form-grid">
            ${field('domain', 'دامنه', editor.domain, true, 'text', 'ltr', { readOnly: true })}
            ${field('publisher', 'شناسه ناشر', editor.publisher, true)}
            ${field('game', 'شناسه بازی', editor.game)}${select('category', 'کاربرد', Object.entries(purposes), editor.purpose || 'authentication')}
            ${field('source', 'نشانی منبع ناشر', editor.source, true, 'url')}
            ${select('method', 'روش بازبینی', [['publisher_document', 'سند ناشر'], ['dns_control_with_publisher_confirmation', 'کنترل DNS با تأیید ناشر']], 'publisher_document')}
            ${field('reviewer', 'بازبین', '', true)}${field('days', 'اعتبار مدرک (روز)', 30, true, 'number', 'ltr', { min: 1, max: 366 })}
            <label class="field"><span>متن مدرک مالکیت</span><textarea class="form-input" name="body" dir="auto" maxlength="32768" required></textarea></label></div>
            <div class="form-actions"><button type="submit" class="button primary">بازبینی مدرک</button>${button('close-editor', 'بستن', 'cancel')}</div>
          </form>`;
        }

        function spinner(text) {
          return `<span class="panel-feedback" dir="rtl"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i><span class="panel-feedback__text">${esc(text)}</span><span aria-hidden="true">...</span></span>`;
        }

        function loading(text) {
          return `<div class="loading engine-loading" role="status">${spinner(text)}</div>`;
        }

        function pageControls() {
          const total = inventory.total;
          const pages = Math.max(1, Math.ceil(total / limit));
          const page = Math.floor(offset / limit) + 1;
          const count = value => Number(value).toLocaleString('fa-IR', {useGrouping: false});
          const control = (direction, label, icon, disabled) => `<button class="button invoice-surface-button" type="button"
            aria-label="${label}" data-page="${direction}" ${disabled ? 'disabled' : ''}><span aria-hidden="true">${icon}</span></button>`;
          return `<nav class="pagination-wrapper engine-pagination" aria-label="صفحه‌بندی دامنه‌ها">
            <div class="engine-page-buttons" dir="ltr">
              ${control('first', 'صفحه اول', '⏮︎', page <= 1)}
              ${control('previous', 'صفحه قبل', '◀', page <= 1)}
              <span dir="rtl">صفحه ${count(page)} از ${count(pages)} <small>( کل دامنه‌ها : ${count(total)} )</small></span>
              ${control('next', 'صفحه بعد', '▶', page >= pages)}
              ${control('last', 'صفحه آخر', '⏭︎', page >= pages)}
            </div>
            <label class="engine-page-size"><span>ردیف در هر صفحه</span><select name="bank_limit" aria-label="ردیف در هر صفحه">
              ${options([20,50,100,500].map(size => [size, count(size)]), limit)}</select></label>
          </nav>`;
        }

        function domainActions(row) {
          const domain = esc(row.domain);
          const state = checks.get(row.domain);
          if (state?.result) {
            const result = state.result;
            const labels = {ready: 'موفق', unavailable: 'ناموفق'};
            const details = [['مسیر', paths[result.route]], ['پاسخ DNS سرور', labels[result.dns] || 'نامشخص'],
              ['اتصال TLS', labels[result.tls] || 'نامشخص']];
            if (result.proxy) details.push(['رله پروکسی', result.proxy === 'ready' ? 'آماده' : 'در حال آماده‌سازی']);
            return `<section class="engine-domain-result" aria-label="نتیجه بررسی اتصال">
              ${metadata(details)}
            </section>
            <div class="engine-domain-controls">
              <button type="button" class="button primary" data-test-domain="${domain}">آزمون روی دستگاه</button>
              <button type="button" class="button cancel" data-clear-domain="${domain}">بستن نتیجه</button>
            </div>`;
          }
          const waiting = Boolean(state?.controller);
          return `${state?.error ? `<div class="engine-domain-error" role="alert">${esc(state.error)}</div>` : ''}
            ${row.checkable ? `<button type="button" class="button entity-report" data-check-domain="${domain}"
              ${waiting ? 'disabled aria-busy="true"' : ''}>
              ${waiting ? spinner('در حال بررسی') : 'بررسی اتصال'}
            </button>` : ''}
            ${row.review && !waiting ? `<button type="button" class="button entity-edit" data-review-domain="${domain}">بازبینی</button>` : ''}`;
        }

        function updateDomainActions(row, focus = '') {
          const area = [...panel.querySelectorAll('[data-domain-actions]')].find(node => node.dataset.domainActions === row.domain);
          if (!area) return;
          area.innerHTML = domainActions(row);
          if (focus) area.querySelector(focus)?.focus({preventScroll: true});
        }

        function clearChecks() {
          for (const state of checks.values()) state.controller?.abort();
          checks.clear();
        }

        async function checkDomain(domain, control) {
          const row = inventory?.rows.find(item => item.domain === domain);
          if (!row?.checkable || checks.get(domain)?.controller) return;
          const state = {controller: new AbortController()};
          const focus = control === document.activeElement;
          checks.set(domain, state);
          updateDomainActions(row);
          try {
            const result = await sendLab('/connection/' + service + '?domain=' + encodeURIComponent(domain), 'GET', undefined, state.controller.signal);
            if (checks.get(domain) !== state || closed) return;
            checks.set(domain, {result});
          } catch (error) {
            if (checks.get(domain) !== state || closed || error.name === 'AbortError') return;
            checks.set(domain, {error: error.message});
          }
          updateDomainActions(row, focus && document.activeElement === document.body
            ? (checks.get(domain)?.result ? '[data-test-domain]' : '[data-check-domain]') : '');
        }

        function inventoryResults() {
          const target = panel.querySelector('[data-bank-results]');
          if (!target || !inventory || closed || tab !== 'domains') return;
          const routeStyles = { direct: 'online', proxy: 'running', scoped: 'running', review: 'degraded' };
          const rows = inventory.rows.map(row => `<tr><td><bdi dir="ltr">${esc(row.domain)}</bdi></td><td><bdi>${esc(row.game || '—')}</bdi></td>
            <td><span class="badge ${routeStyles[row.route] || ''}">${esc(paths[row.route] || '—')}</span></td>
            <td><div class="actions" aria-live="polite" data-domain-actions="${esc(row.domain)}">${domainActions(row)}</div></td></tr>`).join('');
          const list = rows ? table(['دامنه', 'بازی یا گروه', 'مسیر', 'عملیات'], rows, query) : '';
          target.innerHTML = (inventory.catalog_state === 'unavailable' ? '<p role="status">بانک دامنه‌ها در دسترس نیست.</p>' : '') +
            (list ? (ui.entityLayout ? ui.entityLayout(list, 'smartdns-domains') : list)
              : window.SpeedboxVpnManagement.feedback()) + pageControls();
          ui.enhanceControls?.(target);
        }

        function bankDetails() {
          const draftList = inventory?.drafts || [];
          return `${domainEditor()}
            ${draft ? `<section class="panel-card engine-session"><h3>بازبینی دامنه</h3>
              ${draft.changes.map(row => `<div><bdi>${esc(row.domain)}</bdi> · <bdi>${esc(row.publisher)}</bdi> · ${esc(purposes[row.category] || row.category)}</div>`).join('')}
              <div class="form-actions">${button('publish-domain', 'تأیید و ثبت در بانک', 'primary')}${button('close-draft', 'بستن', 'cancel')}</div></section>` : ''}
            ${draftList.length && !draft ? disclosure('drafts', 'دامنه‌های در انتظار ثبت', draftList.map(row =>
              `<button type="button" class="button entity-edit" data-draft="${esc(row.digest)}">بازبینی · ${new Date(row.created_at * 1000).toLocaleString('fa-IR')}</button>`).join('')) : ''}`;
        }

        function domains() {
          return `<div class="segmented configuration-tabs engine-inventory-view" role="group" aria-label="مسیر دامنه">
              ${Object.entries(paths).slice(0, 4).map(([id, title]) => `<button type="button" data-path="${id}" class="seg-btn ${path === id ? 'active' : ''}"
                aria-pressed="${path === id}">${title}</button>`).join('')}</div>
            <div class="table-toolbar engine-bank-search" dir="ltr"><div class="search-field">
            <input class="search form-control" name="q" type="search" dir="auto" placeholder="جستجو"
              inputmode="search" autocomplete="off" autocapitalize="none" spellcheck="false"
              aria-label="جست‌وجوی دامنه یا بازی" maxlength="180" value="${esc(query)}">
            </div></div>
            <div data-bank-details>${bankDetails().trim()}</div>
            <div class="engine-inventory-table" data-bank-results></div>`;
        }

        function metadata(pairs) {
          return `<dl class="engine-session-info">${pairs.map(([label, value]) =>
            `<div><dt>${label}</dt><dd><bdi>${esc(value || '—')}</bdi></dd></div>`).join('')}</dl>`;
        }

        function sessionDetails() {
          const phase = phases[settings.phase] || phases.feature;
          const pairs = [['بازی', settings.game], ['پلتفرم', settings.platform], ['مرحله', phase[0]]];
          return `<dl class="entity-card-body engine-session-meta">${pairs.map(([label, value]) =>
            `<div class="entity-card-field"><dt class="entity-card-label">${label}</dt><dd><bdi>${esc(value || '—')}</bdi></dd></div>`).join('')}</dl>
            <div class="engine-instruction"><i class="fas fa-info-circle" aria-hidden="true"></i>
              <p>از کاربر بخواهید با همان DNS سرویس و همان اینترنت، ${phase[1]}.</p></div>`;
        }

        function diagnosis() {
          if (!currentService()?.enabled) return '<p class="engine-session-message">برای عیب‌یابی، یک سرویس فعال انتخاب کنید.</p>';
          if (comparison) {
            const state = comparison.state;
            if (outcomes[state]) return `<section class="panel-card engine-session"><header class="engine-session-heading"><h3>نتیجه عیب‌یابی</h3><bdi dir="ltr">${esc(comparison.domain)}</bdi></header>
              <p class="engine-session-message">${esc(outcomes[state])}</p><div class="form-actions">${button('reset', 'عیب‌یابی جدید', 'primary')}</div></section>`;
            const direct = state === 'measure_forced_direct';
            return `<section class="panel-card engine-session"><header class="engine-session-heading"><h3>${direct ? 'آزمون مستقیم' : 'آزمون پروکسی'}</h3>
              <bdi dir="ltr">${esc(comparison.domain)}</bdi></header>
              ${direct || pilotReady ? sessionDetails() : `<p class="engine-session-message" role="status">${spinner('پروکسی موقت در حال آماده‌سازی است')}</p>`}
              <div class="form-actions">${direct || pilotReady ? button('success', 'این مرحله انجام شد', 'primary') + button('failure', 'همچنان خطا دارد', 'entity-restart') : ''}
              ${button('stop-comparison', 'پایان آزمون', 'cancel')}</div></section>`;
          }
          if (capture && !report) return `<section class="panel-card engine-session"><header class="engine-session-heading"><h3>ثبت درخواست‌های DNS</h3></header>
            ${sessionDetails()}<div class="form-actions">${button('report', 'پایان ثبت و مشاهده دامنه‌ها', 'primary')}</div></section>`;
          if (report) {
            const items = [...new Set(report.items.filter(row => row.comparable).map(row => row.name))];
            const discovered = [...new Set(report.items.filter(row => row.discoverable && !row.comparable).map(row => row.name))];
            return `<section class="panel-card engine-session"><header class="engine-session-heading"><h3>دامنه‌های همین مرحله</h3></header>
              ${items.length ? `<form data-form="compare">${select('target', 'دامنه برای مقایسه', items.map(name => [name, name]), items.includes(target) ? target : items[0], true)}
                <div class="form-actions"><button type="submit" class="button primary">مقایسه مسیر</button></div></form>`
                : `<p class="engine-session-message">${report.items.length
                  ? 'در درخواست‌های این مرحله دامنه‌ای برای مقایسه پیدا نشد.'
                  : 'در درخواست‌های این مرحله دامنه‌ای پیدا نشد.'}</p>`}
              ${discovered.length ? disclosure('discovered', 'دامنه‌های نیازمند بازبینی', `<form data-form="remember">
                ${select('domain', 'دامنه پیدا شده', discovered.map(name => [name, name]), discovered.includes(target) ? target : discovered[0], true)}
                <div class="form-actions"><button type="submit" class="button">مشاهده در بانک دامنه‌ها</button></div></form>`) : ''}
              <div class="form-actions">${button('reset', 'عیب‌یابی جدید')}</div></section>`;
          }
          return `<form data-form="start" class="panel-card configuration-card engine-session">
            <input type="hidden" name="service_id" value="${esc(service)}">
            <div class="form-grid">
              <div class="field"><label for="sdns-username">نام کاربری</label><div class="invoice-custom-select">
                <input class="form-input" id="sdns-username" name="username" dir="ltr" role="combobox" aria-controls="sdns-user-options"
                  aria-expanded="false" aria-autocomplete="list" autocomplete="off" maxlength="255" value="${esc(settings.username || '')}" required>
                <div class="invoice-custom-select__menu" id="sdns-user-options" data-user-options role="listbox" hidden></div></div></div>
              ${field('game', 'نام بازی یا سرویس', settings.game, true, 'text', 'auto')}
              ${select('platform', 'پلتفرم', [['', 'انتخاب پلتفرم'], ['Android','Android'], ['iOS','iOS'], ['PC','PC'],
                ['PlayStation','PlayStation'], ['Xbox','Xbox'], ['Switch','Nintendo Switch'], ['سایر','سایر']], settings.platform || '', true)}
              ${select('phase', 'مرحله مشکل', Object.entries(phases).map(([key, value]) => [key, value[0]]), settings.phase || 'ea-login')}
              ${field('minutes', 'مدت ثبت (دقیقه)', settings.minutes || 10, true, 'number', 'ltr', { min: 2, max: 20 })}
            </div>
            <div class="form-actions"><button type="submit" class="button primary">شروع عیب‌یابی</button></div>
          </form>`;
        }

        function render() {
          if (closed || !panel.isConnected) return;
          const bank = tab === 'domains';
          panel.innerHTML = `${bank ? '' :
            `<nav class="segmented configuration-tabs" role="tablist" aria-label="مدیریت موتور">
            ${Object.entries(tabs).map(([id, title]) => `<button type="button" class="seg-btn ${id === tab ? 'active' : ''}"
              role="tab" id="sdns-tab-${id}" aria-controls="sdns-tab-panel" aria-selected="${id === tab}" data-tab="${id}">${title}</button>`).join('')}</nav>`}
            <div data-lab-status role="status" aria-live="polite"></div>
            <section class="engine-tab-content" id="sdns-tab-panel" ${bank ? 'aria-label="بانک دامنه‌ها"' : `role="tabpanel" aria-labelledby="sdns-tab-${tab}"`}>
              ${service ? `${!bank && serviceOptions.length > 1 ? `<div class="engine-service">${select('engine_service', 'سرویس', serviceOptions, service)}</div>` : ''}
                ${tab === 'engine' ? engineUI.statusMarkup(period) : bank ? domains() : diagnosis()}`
                : '<div class="empty" dir="rtl">ابتدا یک سرویس Smart DNS بسازید.</div>'}
            </section>`;
          engineUI.username(panel.querySelector('[data-form="start"]'), sendLab, notice);
          ui.enhanceControls?.(panel);
          if (tab === 'engine' && service) engineUI.updateStatus(panel, engine, gaming, period);
          if (bank) {
            inventoryResults();
            const input = panel.querySelector('[name="q"]');
            input.onfocus = () => { input.placeholder = 'نام دامنه یا بازی را وارد کنید'; };
            input.onblur = () => { input.placeholder = 'جستجو'; };
          }
        }

        function navigate(view) {
          if (view === tab) return;
          const form = panel.querySelector('[data-form="start"]');
          if (form) settings = data(form);
          clearTimeout(searchTimer);
          searchTimer = null;
          bankRequest?.abort();
          bankRequest = null;
          stopStatus();
          const leavingBank = tab === 'domains';
          if (view === 'domains') returnTab = tab;
          tab = view;
          if (leavingBank || view === 'domains') openSurface(view === 'domains');
          render();
          if (leavingBank && view === 'engine') panel.querySelector('[data-lab-action="open-bank"]')?.focus({preventScroll: true});
          if (tab === 'engine') void refreshStatus();
          else if (tab === 'domains') void loadInventory();
        }

        function reset(keepSettings = false) {
          capture = report = comparison = null;
          clearTimeout(pilotTimer);
          pilotReady = false;
          target = '';
          if (!keepSettings) settings = {};
        }

        async function perform(operation, control) {
          if (pending || closed || !panel.isConnected) return;
          pending = true;
          notice();
          if (control) {
            control.disabled = true;
            control.setAttribute('aria-busy', 'true');
          }
          try {
            await operation();
            notice();
          } catch (error) {
            notice(error.message === 'این اشتراک مبدأ ثبت‌شده و اختصاصی یا توکن DoH معتبر ندارد.'
              ? 'از کاربر بخواهید از همان اینترنت آزمون، «ثبت آی‌پی فعلی» را در صفحه اشتراک بزند.' : error.message);
          } finally {
            pending = false;
            if (control) {
              control.disabled = false;
              control.removeAttribute('aria-busy');
            }
          }
        }

        async function checkPilot() {
          clearTimeout(pilotTimer);
          const current = comparison;
          try {
            const { proxy } = await sendLab('/proxy/' + service);
            if (current !== comparison || closed || !panel.isConnected) return;
            pilotReady = proxy?.state === 'ready' && proxy.pilot === current.pilot;
            if (pilotReady && tab === 'diagnosis') render();
          } finally {
            if (current === comparison && !pilotReady && !closed && panel.isConnected && Date.now() < current.ends_at * 1000) {
              pilotTimer = setTimeout(() => { void checkPilot().catch(() => {}); }, 5000);
            }
          }
        }

        const actions = {
          'open-bank': () => navigate('domains'),
          'close-editor': () => { editor = null; render(); },
          'close-draft': () => { draft = null; render(); },
          'publish-domain': async () => {
            await sendLab('/knowledge/' + draft.id + '/publish', 'POST', { reviewed: true });
            draft = null;
            render();
            await loadInventory();
          },
          report: async () => {
            await sendLab('/sessions/' + capture.session, 'DELETE');
            report = await sendLab('/sessions/' + capture.session);
            render();
          },
          'stop-comparison': async () => {
            clearTimeout(pilotTimer);
            comparison = await sendLab('/comparisons/' + comparison.comparison, 'DELETE');
            render();
          },
          reset: () => { reset(); render(); },
        };
        async function markResult(success) {
          comparison = await sendLab(`/comparisons/${comparison.comparison}/windows/${comparison.window}`, 'POST', { success });
          render();
          if (comparison.state === 'measure_reviewed_proxy') void checkPilot().catch(() => {});
        }

        openSurface();
        panel.onclick = event => {
          const item = event.target.closest('button');
          if (!item || pending || (item.closest('[data-bank-results]') && (bankRequest || searchTimer))) return;
          if (item.dataset.tab) {
            navigate(item.dataset.tab);
            panel.querySelector(`[data-tab="${tab}"]`)?.focus({ preventScroll: true });
          } else if (item.dataset.path) {
            if (path === item.dataset.path) return;
            path = item.dataset.path;
            offset = 0;
            panel.querySelectorAll('[data-path]').forEach(filter => {
              filter.classList.toggle('active', filter.dataset.path === path);
              filter.setAttribute('aria-pressed', String(filter.dataset.path === path));
            });
            void loadInventory();
          } else if (item.dataset.page && inventory && !bankRequest) {
            const offsets = { first: 0, previous: offset - limit, next: offset + limit, last: (Math.ceil(inventory.total / limit) - 1) * limit };
            offset = offsets[item.dataset.page];
            void loadInventory();
          } else if (item.dataset.checkDomain) {
            void checkDomain(item.dataset.checkDomain, item);
          } else if (item.dataset.clearDomain) {
            const domain = item.dataset.clearDomain;
            const row = inventory?.rows.find(item => item.domain === domain);
            checks.delete(domain);
            if (row) updateDomainActions(row, '[data-check-domain]');
          } else if (item.dataset.testDomain) {
            if (!capture && !comparison) {
              target = item.dataset.testDomain;
              const row = inventory?.rows.find(item => item.domain === target);
              settings.game ||= row?.game || '';
            }
            navigate('diagnosis');
          } else if (item.dataset.reviewDomain) {
            const row = inventory?.rows.find(row => row.domain === item.dataset.reviewDomain);
            if (row?.review) {
              editor = { domain: row.domain, ...row.review };
              render();
              panel.querySelector('[data-form="domain"]').scrollIntoView?.({ block: 'nearest' });
            }
          } else if (item.dataset.draft) {
            void perform(async () => {
              const id = item.dataset.draft;
              draft = { id, ...(await sendLab('/knowledge/drafts/' + id)) };
              render();
            }, item);
          } else if (item.dataset.labAction) {
            const action = item.dataset.labAction;
            void perform(action === 'success' || action === 'failure' ? () => markResult(action === 'success') : actions[action], item);
          }
        };
        panel.oninput = event => {
          if (event.target.name !== 'q') return;
          const next = event.target.value.trim();
          if (next === query) return;
          query = next;
          offset = 0;
          clearTimeout(searchTimer);
          bankRequest?.abort();
          bankRequest = null;
          panel.querySelector('[data-bank-results]')?.setAttribute('aria-busy', 'true');
          searchTimer = setTimeout(loadInventory, 250);
        };
        panel.onchange = event => {
          const { name, value } = event.target;
          if (name === 'usage_period') {
            period = value;
            engineUI.updateStatus(panel, engine, gaming, period);
            return;
          }
          if (name === 'bank_limit') {
            limit = Number(value);
            offset = 0;
            void loadInventory();
            return;
          }
          if (name !== 'engine_service' || pending) return;
          void perform(async () => {
            if (comparison && !outcomes[comparison.state]) await sendLab('/comparisons/' + comparison.comparison, 'DELETE');
            else if (capture && !report) await sendLab('/sessions/' + capture.session, 'DELETE');
            stopStatus();
            service = value;
            reset();
            clearChecks();
            engine = gaming = inventory = draft = editor = null;
            offset = 0;
            render();
            if (tab === 'engine') void refreshStatus();
          });
        };
        panel.onsubmit = event => {
          event.preventDefault();
          const form = event.target, value = data(form);
          void perform(async () => {
            switch (form.dataset.form) {
              case 'start':
                capture = await sendLab('/sessions', 'POST', { ...value, game: value.game.trim(),
                  minutes: Number(value.minutes), consent: true, scenario: 'custom', transport: 'ip' });
                settings = value;
                break;
              case 'compare':
                comparison = await sendLab('/comparisons', 'POST',
                  { service_id: service, username: settings.username, capture: capture.session, target: value.target });
                break;
              case 'remember': {
                const { domain } = await sendLab('/sessions/' + capture.session + '/domains', 'POST', { domain: value.domain });
                query = domain;
                path = 'review';
                offset = 0;
                navigate('domains');
                return;
              }
              case 'domain': {
                const record = { domain: value.domain.trim().toLowerCase(), publisher: value.publisher,
                  game: value.game || null, category: value.category, source: value.source };
                if (value.body.trim()) {
                  if (!value.reviewer.trim()) throw new Error('نام بازبین مدرک مالکیت را وارد کنید.');
                  const proof = await sendLab('/knowledge/artifacts', 'POST', { domain: record.domain, source: record.source, body: value.body });
                  const now = Math.floor(Date.now() / 1000);
                  record.review = { method: value.method, reviewer: value.reviewer, checked_at: now,
                    review_by: now + 86400 * Number(value.days), evidence_sha256: proof.evidence_sha256 };
                }
                const { draft: id } = await sendLab('/knowledge/drafts', 'POST', { records: [record] });
                draft = { id, ...(await sendLab('/knowledge/drafts/' + id)) };
                editor = null;
                break;
              }
            }
            render();
          }, event.submitter);
        };

        render();
        document.addEventListener('visibilitychange', statusVisibility);
        inventoryLayout?.addEventListener('change', inventoryResults);
        void refreshStatus();
      }

      async function send(path, method, data, button = null) {
        if (busy) return;
        busy = true;
        if (button) button.disabled = true;
        try {
          const response = await ui.api(endpoint + path, { method, body: data ? JSON.stringify(data) : undefined });
          if (disposed) return;
          if (editing) ui.closeModal();
          ui.toast(response.message || 'عملیات در صف قرار گرفت.');
          await load(true);
        } catch (error) {
          if (!disposed && error.name !== 'AbortError') ui.toast(error.message, 'error');
        } finally {
          busy = false;
          if (button) button.disabled = false;
          if (!editing) render();
          schedule();
        }
      }

      function field(name, label, value, required = false, type = 'text', dir = 'ltr', options = {}) {
        const { hint, placeholder, min, max, readOnly } = options;
        return `<label class="field"><span>${label}</span>
          <input class="form-input" dir="${dir}" type="${type}" name="${name}" value="${esc(value ?? '')}"
            ${required ? 'required' : ''} ${readOnly ? 'readonly' : ''} ${placeholder ? `placeholder="${esc(placeholder)}"` : ''}
            ${min ? `min="${min}"` : ''} ${max ? `max="${max}"` : ''}>
          ${hint ? `<small>${hint}</small>` : ''}</label>`;
      }

      function refreshControls(container, selector, disabled) {
        for (const control of container.querySelectorAll(selector)) {
          control.disabled = disabled;
          control.dispatchEvent(new Event('speedbox:select-refresh'));
        }
      }

      function certificateFields(title) {
        return `<details class="wg-advanced managed-advanced" data-managed-certificate>
          <summary>${title}</summary>
          <div class="managed-fields">
            <div class="field"><label for="managed-cert-mode">روش گواهی</label>
              <select id="managed-cert-mode" class="form-input" name="cert_mode">
                <option value="dns">DNS-01 (ACME)</option>
                <option value="http">HTTP-01 (ACME)</option>
                <option value="content">محتوای گواهی و کلید خصوصی</option>
              </select>
            </div>
            <div class="managed-fields" data-certificate-settings></div>
          </div>
        </details>`;
      }

      function certificateEditor(section, domain, saved, legacyDomain, id) {
        const mode = section.querySelector('[name="cert_mode"]');
        const settings = section.querySelector('[data-certificate-settings]');
        const dnsEditor = window.SpeedboxCertificateDns;
        const state = {
          dns_provider: saved?.dns_provider ?? '', has_saved_secret: saved?.mode === 'dns',
          saved_secret_mode: saved?.mode, saved_dns_fields: saved?.saved_dns_fields ?? [],
        };
        const dnsOptions = { context: 'tunnel', prefix: 'managed-cert-dns' };
        let visible = true;
        const legacy = legacyDomain && (!saved?.mode || ['existing', 'reuse_smartdns'].includes(saved.mode));
        if (legacy) mode.prepend(new Option('حفظ تنظیمات فعلی گواهی', '', true, true));
        else mode.value = saved?.mode && saved.mode !== 'existing' ? saved.mode : 'dns';

        function validateMode() {
          mode.setCustomValidity(visible && !mode.value && domain.value.trim().toLowerCase() !== legacyDomain
            ? 'برای دامنهٔ جدید، روش گواهی را انتخاب کنید.' : '');
        }

        function drawDns() {
          const target = settings.querySelector('[data-managed-cert-dns]');
          target.innerHTML = dnsEditor.render(state, dnsOptions);
          dnsEditor.bind(target, state, { ...dnsOptions, onChange: drawDns });
        }
        function draw() {
          if (mode.value === 'dns' || mode.value === 'http') {
            settings.innerHTML = field('cert_email', 'ایمیل ACME', saved?.email, false, 'email', 'ltr', { placeholder: 'اختیاری' })
              + (mode.value === 'dns' ? '<div data-managed-cert-dns></div>'
                : field('cert_http_port', 'پورت چالش HTTP روی سرور صادرکننده', saved?.http_port ?? 80, true, 'number', 'ltr', { min: 1, max: 65535 })
                  + '<p class="tunnel-muted">دامنه باید از اینترنت روی پورت ۸۰ به سرور صادرکننده برسد.</p>');
            if (mode.value === 'dns') drawDns();
          } else if (mode.value === 'content') {
            const isSaved = saved?.mode === 'content';
            const area = (name, label) => `<label class="field"><span>${label}</span>
              <textarea class="form-input" name="${name}" dir="ltr" spellcheck="false" rows="4" ${isSaved ? '' : 'required'}></textarea>
            </label>`;
            settings.innerHTML = area('cert_content', 'محتوای گواهی') + area('key_content', 'کلید خصوصی');
            window.SpeedboxCopy.certificate(settings, kind, id, isSaved, ui.toast);
          } else {
            settings.innerHTML = '';
          }
        }
        if (legacy) {
          const placeholder = mode.options[0];
          placeholder.hidden = true;
          placeholder.disabled = true;
        }
        mode.addEventListener('change', () => {
          draw();
          validateMode();
        });
        domain.addEventListener('input', () => {
          validateMode();
        });
        draw();
        return {
          show(value) {
            if (value && !visible) section.open = true;
            visible = value;
            section.hidden = !value;
            refreshControls(settings, 'input, select, textarea', !value);
            validateMode();
          },
          payload(data) {
            if (!visible || !mode.value) return {};
            const certificate = { mode: mode.value };
            if (mode.value === 'dns' || mode.value === 'http') certificate.email = data.cert_email || null;
            if (mode.value === 'dns') {
              dnsEditor.capture(settings, state, dnsOptions);
              Object.assign(certificate, { dns_provider: state.dns_provider, dns_env: state.dns_env ?? {} });
            } else if (mode.value === 'http') {
              certificate.http_port = Number(data.cert_http_port);
            } else if (mode.value === 'content') {
              Object.assign(certificate, window.SpeedboxCopy.changes(settings));
            }
            return { certificate };
          },
        };
      }

      function ipsecFields(row) {
        const selected = row?.protocols ?? ['ikev2', 'l2tp'];
        const protocols = [['ikev2', 'IKEv2'], ['l2tp', 'L2TP/IPsec']];
        return `<fieldset class="managed-protocols"><legend>پروتکل‌ها</legend>
          <div class="managed-protocol-options">${protocols.map(([name, title]) => `<label class="managed-toggle">
            <input type="checkbox" name="protocols" value="${name}" ${selected.includes(name) ? 'checked' : ''}>
            <bdi dir="ltr">${title}</bdi></label>`).join('')}</div>
          </fieldset>
          ${field('endpoint_host', 'دامنهٔ اتصال کاربران', row?.endpoint_host, true, 'text', 'ltr', { placeholder: 'vpn.example.com' })}
          ${field('ipsec_ports', 'پورت‌های اتصال', 'UDP 500, UDP 4500', false, 'text', 'ltr', {
            readOnly: true, hint: 'در مدیریت تونل‌ها، انتقال ترافیک UDP را فعال کنید و هر دو پورت را با همان شماره به یک آدرس روی سرور خروجی بفرستید. روش ارتباط بین دو سرور می‌تواند TCP باشد، به شرطی که تونل انتقال UDP را پشتیبانی کند.'
          })}
          ${certificateFields('گواهی IKEv2')}
          <details class="wg-advanced managed-advanced"><summary>تنظیمات پیشرفته</summary>
            <div class="managed-fields">
              <div class="wg-field-row">
                <div data-ipsec-range="ikev2">${field('ike_network', 'بازهٔ IP داخلی IKEv2', row?.ike_network, false, 'text', 'ltr', { placeholder: 'خودکار' })}</div>
                <div data-ipsec-range="l2tp">${field('l2tp_network', 'بازهٔ IP داخلی L2TP', row?.l2tp_network, false, 'text', 'ltr', { placeholder: 'خودکار' })}</div>
              </div>
              ${field('dns', 'DNS دستگاه‌ها پس از اتصال', row?.dns?.join(', '), false, 'text', 'ltr',
                { placeholder: '1.1.1.1, 8.8.8.8', hint: 'در صورت تغییر، دو آدرس را با ویرگول جدا کنید.' })}
            </div>
          </details>`;
      }

      function smartDnsFields(row) {
        const config = row?.configuration;
        const selected = row?.ingress?.managed_server_id;
        return `<div data-smartdns-primary>${field('dns_primary', 'آدرس DNS اصلی', row?.dns_primary, false, 'text', 'ltr',
            { placeholder: 'خودکار از سرور نصب' })}</div>
          <div data-smartdns-secondary>
            ${field('dns_secondary', 'آدرس DNS دوم', row?.configuration?.managed_tunnel ? null : row?.dns_secondary, false, 'text', 'ltr',
              { placeholder: 'اختیاری' })}
          </div>
          <div class="managed-fields" data-smartdns-tunnel hidden>
            <label class="field"><span>سرور ورودی ایران</span>
              <select class="form-input" name="ingress_server_id">
                <option value="">انتخاب سرور ایران</option>
                ${hosts.filter(host => host.status !== 'removing').map(host => `<option value="${Number(host.id)}" ${Number(selected) === Number(host.id) ? 'selected' : ''}>${esc(host.name)}</option>`).join('')}
              </select>
            </label>
            ${field('ingress_address', 'آدرس DNS اصلی', row?.ingress?.dns_primary, false, 'text', 'ltr',
              { placeholder: 'خودکار از سرور ایران' })}
            <div data-smartdns-backup>
              ${field('tunnel_dns_secondary', 'آدرس DNS دوم', config?.ingress_dns_secondary, false, 'text', 'ltr',
                { placeholder: 'اختیاری' })}
            </div>
          </div>
          <label class="managed-toggle"><input type="checkbox" name="use_doh" ${row?.doh_host ? 'checked' : ''}><span>DNS رمزگذاری‌شده (DoH)</span></label>
          <div class="managed-fields" data-doh-settings>
            <div class="wg-field-row">
              ${field('doh_host', 'دامنهٔ DNS رمزگذاری‌شده', row?.doh_host, true, 'text', 'ltr', { placeholder: 'dns.example.com' })}
              ${field('doh_port', 'پورت DNS رمزگذاری‌شده', row?.doh_port, false, 'number', 'ltr', { placeholder: '443', min: 1, max: 65535 })}
            </div>
            <small data-smartdns-doh-help hidden>در حالت تونلی، دامنهٔ DNS رمزگذاری‌شده باید به IP سرور ورودی ایران اشاره کند. دکمهٔ ثبت IP هم از همین دامنه استفاده می‌کند.</small>
          </div>
          ${certificateFields('گواهی دامنهٔ DoH')}
          <details class="wg-advanced managed-advanced"><summary>تنظیمات پیشرفته</summary>
            <div class="managed-fields">
              <div class="wg-field-row">
                ${field('upstream', 'آدرس DNS بالادست', config?.upstream, false, 'text', 'ltr', { placeholder: 'خودکار' })}
                ${field('upstream_port', 'پورت DNS بالادست', config?.upstream_port, false, 'number', 'ltr', { placeholder: '53', min: 1, max: 65535 })}
              </div>
            </div>
          </details>`;
      }

      function form(row) {
        editing = true;
        const names = new Set(rows.map(item => item.name));
        let suffix = 1;
        while (names.has(service + ' ' + suffix)) suffix++;
        ui.openModal(`${row ? 'ویرایش' : 'ساخت'} ${service}`, `<form data-sdns-edit><div class="form-grid managed-fields">
          ${field('name', outline || ipsec ? 'نام کشور' : 'نام سرویس در پنل', row?.name ?? (outline || ipsec ? '' : service + ' ' + suffix), true, 'text', 'auto')}
          ${outline || ipsec ? '' : `<label class="field"><span>مسیر اتصال</span>
            <select class="form-input" name="smartdns_mode">
              <option value="direct" ${row?.ingress_instance_id ? '' : 'selected'}>مستقیم</option>
              <option value="tunnel" ${row?.ingress_instance_id ? 'selected' : ''}>تونلی</option>
            </select></label>`}
          <label class="field"><span data-managed-server-label>${outline || ipsec ? 'سرور خروجی' : 'سرور نصب Smart DNS'}</span>
            <select name="managed_server_id" class="form-input" required>
              <option value="">انتخاب سرور</option>${hosts.map(host => `<option value="${Number(host.id)}" ${row?.managed_server_id == host.id ? 'selected' : ''}>${esc(host.name)}</option>`).join('')}
            </select></label>
          ${ipsec ? ipsecFields(row) : outline ? `<div class="wg-field-row">
            ${field('endpoint_host', 'دامنهٔ اتصال', row?.endpoint_host, true)}${field('port', 'پورت اتصال', row?.port ?? 8388, true, 'number', 'ltr', { min: 1, max: 65535 })}
            </div><p class="tunnel-muted">برای تونل، پورت اتصال را در مدیریت تونل‌ها برای TCP و UDP نگاشت کنید.</p>` : smartDnsFields(row)}
          </div><div class="form-actions"><button class="button primary" type="submit">${row ? 'ذخیره تغییرات' : 'ساخت'}</button></div></form>`, { kind, onClose });
        const form = ui.modalBody().querySelector('[data-sdns-edit]');
        const host = form.elements.managed_server_id;
        const destinationChanged = () => Boolean(row && Number(host.value) !== Number(row.managed_server_id));
        let certificate;
        form.addEventListener('invalid', event => {
          for (let details = event.target.closest('details'); details; details = details.parentElement.closest('details')) details.open = true;
        }, true);
        if (ipsec) {
          const domain = form.elements.endpoint_host;
          certificate = certificateEditor(form.querySelector('[data-managed-certificate]'), domain, row?.certificate,
            row?.protocols?.includes('ikev2') ? row.endpoint_host : null, row?.id);
          function adjustIpsec() {
            const protocols = new FormData(form).getAll('protocols');
            for (const range of form.querySelectorAll('[data-ipsec-range]')) range.hidden = !protocols.includes(range.dataset.ipsecRange);
            certificate.show(protocols.includes('ikev2'));
          }
          for (const input of form.querySelectorAll('[name="protocols"]')) input.addEventListener('change', adjustIpsec);
          adjustIpsec();
          if (!row) form.querySelector('[data-managed-certificate]').open = true;
        }
        if (!outline && !ipsec) {
          const domain = form.elements.doh_host;
          certificate = certificateEditor(form.querySelector('[data-managed-certificate]'), domain, row?.certificate,
            row?.doh_host, row?.id);
          const useDoh = form.elements.use_doh;
          const address = form.elements.dns_primary;
          const mode = form.elements.smartdns_mode;
          const ingress = form.elements.ingress_server_id;
          const managedTunnel = Boolean(row?.configuration?.managed_tunnel);
          const ingressAddress = form.elements.ingress_address;
          const httpsPort = form.elements.doh_port;
          const primaryField = form.querySelector('[data-smartdns-primary]');
          if (managedTunnel) {
            httpsPort.readOnly = true;
          }
          function adjustServers() {
            for (const option of ingress.options) {
              option.disabled = Boolean(option.value && Number(option.value) === Number(host.value));
            }
            if (Number(ingress.value) === Number(host.value)) ingress.value = '';
          }
          ingress.addEventListener('change', () => {
            const existing = Number(ingress.value) === Number(row?.ingress?.managed_server_id);
            ingressAddress.value = existing ? row.ingress.dns_primary ?? '' : '';
            form.elements.tunnel_dns_secondary.value = existing ? row.configuration?.ingress_dns_secondary ?? '' : '';
            adjustBackup(mode.value === 'tunnel');
          });
          const tunnelFields = form.querySelector('[data-smartdns-tunnel]');
          const backup = form.elements.tunnel_dns_secondary;
          const backupFields = form.querySelector('[data-smartdns-backup]');
          function adjustBackup(tunneled) {
            const existingLegacy = row?.ingress_instance_id && !managedTunnel
              && Number(ingress.value) === Number(row.ingress?.managed_server_id)
              && (!row.configuration?.relay_address || row.doh_host !== row.ingress?.doh_host);
            backupFields.hidden = !tunneled || Boolean(existingLegacy);
            backup.disabled = backupFields.hidden;
          }
          const secondaryField = form.querySelector('[data-smartdns-secondary]');
          let directDoh = useDoh.checked;
          let resolveAttempt = 0;
          function adjustDoh() {
            form.querySelector('[data-doh-settings]').hidden = !useDoh.checked;
            domain.disabled = !useDoh.checked;
            form.elements.doh_port.disabled = !useDoh.checked;
            certificate.show(useDoh.checked && !(managedTunnel && mode.value === 'tunnel' && destinationChanged()));
          }
          async function fillDnsAddress() {
            const selected = hosts.find(item => Number(item.id) === Number(host.value));
            const attempt = ++resolveAttempt;
            address.value = '';
            if (!selected) return;
            if (/^[\d.]+$/.test(selected.host) || selected.host.includes(':')) {
              address.value = selected.host;
              return;
            }
            try {
              const result = await ui.api(`${endpoint}/servers/${Number(selected.id)}/address`);
              if (attempt === resolveAttempt && address.isConnected) address.value = result.address;
            } catch (error) {
              if (attempt === resolveAttempt && address.isConnected && error.name !== 'AbortError') ui.toast(error.message, 'error');
            }
          }
          function adjustMode() {
            const tunneled = mode.value === 'tunnel';
            form.querySelector('[data-managed-server-label]').textContent = tunneled ? 'سرور خروجی (خارج)' : 'سرور نصب Smart DNS';
            primaryField.hidden = tunneled;
            address.disabled = tunneled && !row;
            tunnelFields.hidden = !tunneled;
            secondaryField.hidden = tunneled;
            form.elements.dns_secondary.disabled = tunneled;
            adjustServers();
            refreshControls(tunnelFields, 'input, select', !tunneled);
            form.querySelector('[data-smartdns-doh-help]').hidden = !tunneled;
            adjustBackup(tunneled);
            ingress.required = tunneled && !ingress.disabled;
            useDoh.checked = tunneled || directDoh;
            useDoh.disabled = tunneled;
            adjustDoh();
          }
          adjustMode();
          mode.addEventListener('change', adjustMode);
          useDoh.addEventListener('change', () => {
            directDoh = useDoh.checked;
            adjustDoh();
          });
          host.addEventListener('change', () => {
            const previousIngress = ingress.value;
            adjustServers();
            if (previousIngress !== ingress.value) ingress.dispatchEvent(new Event('change'));
            ingress.dispatchEvent(new Event('speedbox:select-refresh'));
            if (mode.value === 'direct') {
              form.elements.dns_secondary.value = destinationChanged() ? '' : row?.dns_secondary ?? '';
              void fillDnsAddress();
            } else {
              address.value = '';
              adjustBackup(true);
              adjustDoh();
            }
          });
          address.addEventListener('input', () => { resolveAttempt++; });
        }

        ui.enhanceControls?.(form);
        form.onsubmit = event => {
          event.preventDefault();
          const fields = new FormData(form);
          const data = Object.fromEntries(fields);
          const payload = { name: data.name.trim(), managed_server_id: Number(host.value) };
          if (ipsec) {
            const protocols = fields.getAll('protocols');
            if (!protocols.length) return ui.toast('حداقل یک پروتکل انتخاب کنید.', 'error');
            Object.assign(payload, {
              endpoint_host: data.endpoint_host.trim().toLowerCase(),
              dns: data.dns.trim() ? data.dns.split(/[,،]/).map(value => value.trim()).filter(Boolean) : null,
              protocols, ike_network: data.ike_network.trim() || null, l2tp_network: data.l2tp_network.trim() || null,
              ...certificate.payload(data),
            });
          } else if (outline) {
            Object.assign(payload, { endpoint_host: data.endpoint_host.trim(), port: Number(data.port) });
          } else {
            const tunneled = data.smartdns_mode === 'tunnel';
            const legacy = row?.ingress_instance_id && !row.configuration?.managed_tunnel;
            const sameLegacy = legacy && Number(form.elements.ingress_server_id.value) === Number(row.ingress?.managed_server_id);
            const route = tunneled && !sameLegacy ? {
              ingress_server_id: Number(form.elements.ingress_server_id.value),
              ingress_address: data.ingress_address?.trim() || null,
            } : { ingress_instance_id: tunneled ? Number(row.ingress_instance_id) : null };
            Object.assign(payload, {
              ...route,
              dns_primary: data.dns_primary?.trim() || null,
              dns_secondary: tunneled ? null : data.dns_secondary?.trim() || null,
              ...(tunneled && data.tunnel_dns_secondary !== undefined
                ? { ingress_dns_secondary: data.tunnel_dns_secondary.trim() || null } : {}),
              doh_host: data.doh_host?.trim() || null, doh_port: Number(data.doh_port) || null,
              configuration: {
                upstream: data.upstream.trim() || null, upstream_port: Number(data.upstream_port) || null,
              },
              ...certificate.payload(data),
            });
          }
          void send(row ? `/${row.id}` : '', row ? 'PUT' : 'POST', payload, event.submitter);
        };
      }

      return { load, redraw: resultsView.draw, dispose() { disposed = true; clearTimeout(timer); clearTimeout(resultTimer); } };
    },
  };
})();
