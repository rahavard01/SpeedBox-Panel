(() => {
  const number = value => value == null ? '—' : Number(value).toLocaleString('fa-IR', { maximumFractionDigits: 2 });
  const resolverNames = {cloudflare: 'Cloudflare', google: 'Google', quad9: 'Quad9', adguard: 'AdGuard'};
  const healthLabels = {
    healthy: ['سالم', 'healthy'],
    disabled: ['غیرفعال', 'neutral'],
    entry_dns_failed: ['نیاز به بررسی', 'warning', 'DNS ورودی مشکل دارد'],
    entry_unknown: ['نامشخص', 'warning', 'وضعیت DNS ورودی نامشخص است'],
    exit_dns_failed: ['نیاز به بررسی', 'warning', 'DNS خروجی مشکل دارد'],
    exit_unknown: ['نامشخص', 'warning', 'وضعیت DNS خروجی نامشخص است'],
    fallback_failed: ['نیاز به بررسی', 'warning', 'DNS فعال است، مسیر پشتیبان خارج مشکل دارد'],
    relay_failed: ['نیاز به بررسی', 'warning', 'مسیر تونل Smart DNS مشکل دارد'],
    relay_unknown: ['نامشخص', 'warning', 'وضعیت مسیر تونل نامشخص است'],
  };
  const routeLabels = {
    ready: 'فعال',
    failed: 'مشکل دارد',
    unknown: 'نامشخص',
    disabled: 'غیرفعال',
    not_required: 'تعریف نشده',
    unreported: 'بدون گزارش',
  };
  const monthFormat = new Intl.DateTimeFormat('en-GB-u-ca-persian', {year:'numeric', month:'numeric', timeZone:'UTC'});

  function usageBytes(usage, period) {
    if (period !== 'month') return usage?.[period];
    if (!usage?.as_of || !usage?.days) return null;
    const month = value => monthFormat.format(new Date(value + 'T12:00:00Z'));
    const current = month(usage.as_of);
    return Object.entries(usage.days).reduce((total, [day, bytes]) => month(day) === current ? total + bytes : total, 0);
  }

  function gamingReason(gaming) {
    if (!gaming) return '';
    const states = {
      paused: 'گیمینگ توسط مدیر متوقف شده است.',
      disabled: 'گیمینگ برای این سرویس غیرفعال است.',
      topology_unavailable: 'مسیر گیمینگ آماده نیست.',
      host_unavailable: 'گزارش میزبان گیمینگ در دسترس نیست.',
      destination_changed: 'مقصد بازی تغییر کرده و به بررسی دوباره نیاز دارد.',
      direct_recovered: 'مسیر مستقیم بازی بازیابی شده است.',
      waiting_for_evidence: 'برای فعال شدن مسیر بازی، دادهٔ کافی از شبکهٔ کاربر دریافت نشده است.',
    };
    if (states[gaming.state]) return states[gaming.state];
    for (const host of Object.values(gaming.hosts || {})) {
      if (host?.state === 'gaming_quota_storage_unavailable') return 'ذخیره‌سازی سهمیهٔ حفاظتی گیمینگ در دسترس نیست.';
      if (host?.pending_reasons?.quota_or_storage_unavailable) return 'ظرفیت روزانه یا ذخیره‌سازی سهمیهٔ گیمینگ را بررسی کنید.';
      if (host?.stream_limit && host.connections >= host.stream_limit) return 'ظرفیت اتصال‌های هم‌زمان گیمینگ تکمیل است.';
      if (host?.pending_reasons?.destination_tls_failed) return 'اتصال امن به یکی از مقصدهای بازی برقرار نشد.';
    }
    if (gaming.state === 'ready') return '';
    if (Object.values(gaming.leases || {}).some(lease => lease.remaining === 0)) return 'مجوز کوتاه‌مدت گیمینگ به‌روز نیست.';
    return 'آمادگی مسیر گیمینگ در حال بررسی است.';
  }

  function statusMarkup(period) {
    const label = (title, icon) => `<span class="engine-status-label"><i class="fas fa-${icon}" aria-hidden="true"></i> <span>${title}</span></span>`;
    const value = key => `<bdi class="engine-status-value" data-engine-stat="${key}"${key === 'traffic' ? ' dir="ltr"' : ''}>—</bdi>`;
    return `<section class="panel-card engine-status-list" aria-label="شاخص‌های موتور">
      <section class="engine-dns-path" aria-labelledby="engineDnsPathTitle">
        <header class="engine-path-header">
          <h3 id="engineDnsPathTitle">مسیر <bdi dir="ltr">DNS</bdi></h3>
          <span class="engine-health-badge" data-engine-stat="health" data-tone="neutral" role="status">—</span>
        </header>
        <dl class="engine-path-steps">
          <div class="engine-path-step" data-engine-step="entry" data-state="unknown">
            <dt><bdi dir="ltr">DNS</bdi> ورودی</dt>
            <dd>${value('entry')}</dd>
          </div>
          <div class="engine-path-step" data-engine-step="resolver" data-state="unreported">
            <dt><bdi dir="ltr">DNS</bdi> انتخابی موتور</dt>
            <dd>${value('resolver')}</dd>
          </div>
          <div class="engine-path-step" data-engine-step="foreign" data-state="unreported">
            <dt data-engine-stat="foreign-label">مسیر پشتیبان خارج</dt>
            <dd>${value('foreign')}</dd>
          </div>
        </dl>
        <p class="engine-health-detail" data-engine-stat="health-detail" hidden></p>
        <p class="engine-health-detail" data-engine-stat="gaming-detail" hidden></p>
      </section>
      <button class="engine-status-row engine-bank-link" type="button" data-lab-action="open-bank">
        ${label('بانک دامنه‌ها', 'database')}
        ${value('catalog')}
        <i class="fas fa-chevron-left" aria-hidden="true"></i>
      </button>
      <div class="engine-status-row">
        ${label('دامنه‌های پروکسی‌شده', 'route')}
        ${value('domains')}
      </div>
      <div class="engine-status-row engine-traffic">
        <div class="engine-traffic-controls">
          ${label('مصرف ترافیک پروکسی', 'chart-bar')}
          <div class="engine-traffic-picker">
            <select name="usage_period" aria-label="بازه مصرف ترافیک پروکسی">
              <option value="today" ${period === 'today' ? 'selected' : ''}>امروز</option>
              <option value="month" ${period === 'month' ? 'selected' : ''}>این ماه</option>
              <option value="total" ${period === 'total' ? 'selected' : ''}>از شروع ثبت</option>
            </select>
          </div>
        </div>
        ${value('traffic')}
      </div>
    </section>`;
  }

  function updateStatus(container, engine, gaming, period) {
    const entry = engine?.hosts?.entry?.resolver;
    const report = engine?.health;
    const proxy = gaming?.hosts?.entry;
    const [health, tone, detail = ''] = engine
      ? (healthLabels[report?.state] ?? ['نیاز به بررسی', 'warning'])
      : ['—', 'neutral'];
    const badge = container.querySelector('[data-engine-stat="health"]');
    if (badge && badge.dataset.tone !== tone) badge.dataset.tone = tone;
    const explanation = container.querySelector('[data-engine-stat="health-detail"]');
    if (explanation) {
      explanation.hidden = !detail;
      // The path already shows the reported status of the entry DNS.
      explanation.classList.toggle('engine-health-detail--sr-only', Boolean(detail) && report.state.startsWith('entry_'));
    }
    const reason = container.querySelector('[data-engine-stat="gaming-detail"]');
    if (reason) {
      const message = gamingReason(gaming);
      reason.hidden = !message;
      if (reason.textContent !== message) reason.textContent = message;
    }
    const preferred = entry?.selection?.preferred;
    const resolvers = (Array.isArray(preferred) ? preferred : [preferred]).filter(Boolean);
    const resolver = [...new Set(resolvers.map(name => resolverNames[String(name).replace(/-\d+$/, '')] || name))].join(' / ');
    const disabled = report?.state === 'disabled';
    const entryState = disabled ? 'disabled' : report?.dns?.entry ?? 'unknown';
    const relay = report?.relay;
    const foreignDns = relay?.mode === 'none' ? report?.dns?.exit : null;
    const foreignState = disabled ? 'disabled' : foreignDns ?? relay?.state ?? 'unreported';
    const stepStates = {entry: entryState, resolver: !disabled && resolver ? 'selected' : 'unreported', foreign: foreignState};
    for (const [step, state] of Object.entries(stepStates)) {
      const field = container.querySelector(`[data-engine-step="${step}"]`);
      if (field && field.dataset.state !== state) field.dataset.state = state;
    }
    const traffic = usageBytes(proxy?.entry_traffic_bytes, period) ?? (gaming?.state === 'disabled' ? 0 : null);
    const values = {
      health, 'health-detail': detail, resolver: !disabled && resolver ? resolver : '—',
      entry: routeLabels[entryState] ?? routeLabels.unknown,
      foreign: foreignState === 'unknown' && !foreignDns ? routeLabels.unreported
        : routeLabels[foreignState] ?? routeLabels.unreported,
      'foreign-label': relay?.mode === 'required' ? 'مسیر تونل خارج'
        : foreignDns ? 'DNS پشتیبان خارج' : 'مسیر پشتیبان خارج',
      catalog: number(engine?.bank_count),
      domains: number(proxy?.ready_domains?.length ?? (gaming?.eligible_rules === 0 || gaming?.state === 'disabled' ? 0 : null)),
      traffic: traffic == null ? '—' : window.SpeedboxInfrastructure.formatBytes(traffic),
    };
    for (const [key, value] of Object.entries(values)) {
      const field = container.querySelector(`[data-engine-stat="${key}"]`);
      if (field && field.textContent !== value) field.textContent = value;
    }
  }

  function username(form, api, onError) {
    if (!form) return;
    const input = form.elements.username, menu = form.querySelector('[data-user-options]');
    let timer, serial = 0, index = -1;
    const close = () => { menu.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); index = -1; };
    function choose(option) { input.value = option.dataset.email; close(); input.focus(); }
    async function search() {
      const q = input.value.trim(), service = form.elements.service_id.value;
      const request = ++serial;
      close(); menu.replaceChildren();
      if (q.length < 2 || !service) return;
      try {
        const { subscriptions } = await api('/subscriptions/' + service + '?q=' + encodeURIComponent(q));
        if (request !== serial || !form.isConnected || input.value.trim() !== q || form.elements.service_id.value !== service || document.activeElement !== input) return;
        for (const row of subscriptions || []) {
          const option = document.createElement('button');
          option.id = 'sdns-user-' + menu.children.length;
          option.type = 'button'; option.tabIndex = -1; option.setAttribute('role','option'); option.setAttribute('aria-selected','false');
          option.className = 'invoice-custom-select__option'; option.dataset.email = row.email;
          option.textContent = row.username === row.email ? row.email : row.username + ' · ' + row.email;
          option.onmousedown = e => e.preventDefault(); option.onclick = () => choose(option);
          menu.append(option);
        }
        menu.hidden = !menu.children.length; input.setAttribute('aria-expanded', String(!menu.hidden));
      } catch (e) { if (serial === request && form.isConnected) onError(e.message); }
    }
    input.oninput = () => { clearTimeout(timer); ++serial; close(); timer = setTimeout(search, 180); };
    input.onblur = () => { clearTimeout(timer); ++serial; close(); };
    input.onkeydown = e => {
      if (menu.hidden) return;
      if (e.key === 'Escape') { e.preventDefault(); close(); return; }
      if (e.key === 'Enter' && index >= 0) { e.preventDefault(); choose(menu.children[index]); return; }
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
      e.preventDefault();
      index = (index + (e.key === 'ArrowDown' ? 1 : -1) + menu.children.length) % menu.children.length;
      for (const node of menu.children) node.setAttribute('aria-selected', String(node === menu.children[index]));
      input.setAttribute('aria-activedescendant', menu.children[index].id);
      menu.children[index].scrollIntoView?.({ block: 'nearest' });
    };
    return () => { clearTimeout(timer); ++serial; input.value = ''; close(); };
  }
  window.SpeedboxSmartDnsEngine = { statusMarkup, updateStatus, username };
})();
