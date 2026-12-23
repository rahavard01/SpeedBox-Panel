/* SSH secrets are copy-only. Manual TLS pairs are loaded only for the open editor. */
window.SpeedboxCopy = (() => {
  const base = '/api/admin/infrastructure';
  let proof = '', deadline = 0, pending = null, expiry;
  const forget = () => { clearTimeout(expiry); proof = ''; deadline = 0; };
  const cancel = () => {
    pending?.abort();
    pending = null;
  };
  function reset() { cancel(); forget(); }
  window.addEventListener('pagehide', reset);
  window.addEventListener('storage', e => { if (!e.key || e.key === 'token') reset(); });

  function headers() {
    return { Accept: 'application/json', 'Content-Type': 'application/json',
      Authorization: 'Bearer ' + localStorage.getItem('token') };
  }
  const copyIcon = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="8" y="8" width="13" height="13" rx="2.5"/><path d="M15.5 5V4.5A1.5 1.5 0 0 0 14 3H5a2 2 0 0 0-2 2v9a1.5 1.5 0 0 0 1.5 1.5H5"/></svg>';
  const tickIcon = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 12.5 5 5L20 6.5"/></svg>';
  function copied(b) {
    clearTimeout(b.copyTimer);
    b.innerHTML = tickIcon;
    b.classList.add('is-copied');
    b.setAttribute('aria-label', 'کپی شد');
    b.copyTimer = setTimeout(() => {
      b.innerHTML = copyIcon;
      b.classList.remove('is-copied');
      b.setAttribute('aria-label', b.title);
    }, 1500);
  }
  function button(input, title, action) {
    const label = input.closest('.field')?.querySelector('label, span');
    if (!label || label.querySelector('.infra-copy')) return;
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'infra-copy';
    b.title = title;
    b.setAttribute('aria-label', title);
    b.innerHTML = copyIcon;
    b.onclick = e => { e.preventDefault(); e.stopPropagation(); if (!b.disabled) action(b); };
    label.append(b);
    return b;
  }
  function confirmCopy(run, signal) {
    const dialog = document.createElement('dialog');
    dialog.className = 'infra-copy-confirm speedbox-infrastructure-overlay';
    dialog.dir = 'rtl';
    dialog.setAttribute('aria-labelledby', 'infra-copy-label');
    dialog.innerHTML = `
      <form id="infra-copy-login" class="infrastructure-modal" method="post" autocomplete="on">
        <input id="infra-copy-username" name="username" type="text" autocomplete="username"
          inputmode="email" autocapitalize="none" spellcheck="false" style="display:none">
        <div class="modal-fields">
          <div class="field">
            <label id="infra-copy-label" for="infra-copy-password">رمز ورود پنل</label>
            <input id="infra-copy-password" name="password" class="form-input" type="password" dir="ltr"
              autocomplete="current-password" maxlength="1024" required autofocus aria-describedby="infra-copy-error">
          </div>
          <p id="infra-copy-error" role="alert"></p>
        </div>
        <div class="form-actions">
          <button type="submit" class="button primary">تأیید و کپی</button>
          <button type="button" class="button cancel">انصراف</button>
        </div>
      </form>`;
    const form = dialog.querySelector('form');
    const input = form.elements.namedItem('password'), submit = form.querySelector('[type=submit]');
    // Let password managers identify the panel login separately from the SSH editor.
    // The authenticated session determines the account, never the autofilled username.
    try {
      const email = JSON.parse(localStorage.getItem('user') || 'null')?.email;
      if (typeof email === 'string') form.elements.namedItem('username').value = email;
    } catch { /* Manual password entry still works without a cached profile. */ }
    document.body.append(dialog);
    dialog.onkeydown = e => e.stopPropagation();
    const feedback = dialog.querySelector('[role=alert]');
    input.oninput = () => { feedback.textContent = ''; };
    // The form fills the dialog. Only dismiss a tap that began and ended on the backdrop.
    let backdropPress = false;
    dialog.onpointerdown = e => { backdropPress = e.target === dialog && e.button === 0; };
    dialog.onpointercancel = () => { backdropPress = false; };
    dialog.onclick = e => {
      if (backdropPress && e.target === dialog) cancel();
      backdropPress = false;
    };
    dialog.querySelector('[type=button]').onclick = cancel;
    dialog.onclose = () => { input.value = ''; dialog.remove(); if (!signal.aborted) cancel(); };
    signal.addEventListener('abort', () => { input.value = ''; dialog.close(); dialog.remove(); }, { once: true });
    form.onsubmit = async e => {
      e.preventDefault();
      if (submit.disabled) return;
      submit.disabled = true;
      const operation = run(input.value);
      input.value = '';
      const error = await operation;
      if (signal.aborted) return;
      if (!error) { dialog.close(); return; }
      feedback.textContent = error;
      submit.disabled = false;
      input.focus();
    };
    // Mobile keyboards can shrink and pan the visual viewport without resizing the layout.
    const viewport = window.visualViewport;
    if (viewport) {
      const position = () => {
        dialog.style.setProperty('--copy-center', (viewport.offsetTop + viewport.height / 2) + 'px');
        dialog.style.setProperty('--copy-height', viewport.height + 'px');
      };
      viewport.addEventListener('resize', position, { signal });
      viewport.addEventListener('scroll', position, { signal });
      position();
    }
    dialog.showModal();
  }
  function secret(input, kind, id, field, toast) {
    if (!input || !id) return;
    input.placeholder = '••••••••';
    input.spellcheck = false;
    input.autocomplete = 'new-password';
    input.classList.add('infra-private');
    const title = field === 'password' ? 'کپی رمز SSH' : field === 'private_key_passphrase'
      ? 'کپی رمز کلید خصوصی' : 'کپی کلید خصوصی';
    const b = button(input, title, async control => {
      if (!navigator.clipboard) return toast('کپی در این مرورگر در دسترس نیست', 'error');
      cancel();
      const controller = new AbortController();
      pending = controller;
      const signal = controller.signal;
      const active = () => !signal.aborted && input.isConnected && !input.closest('[hidden]');
      const run = async password => {
        let message = '';
        const data = async () => {
          const start = Date.now();
          const response = await fetch(base + '/copy/' + kind + '/' + Number(id) + '/' + field, {
            method: 'POST', headers: headers(), cache: 'no-store', redirect: 'error', signal,
            body: JSON.stringify(password ? { password } : { proof }),
          });
          if (!response.ok) {
            if ([401,403,422,423].includes(response.status)) forget();
            message = ({ 401:'دوباره وارد پنل شوید', 403:'دسترسی ندارید', 404:'مقداری برای کپی موجود نیست',
              422:'رمز ورود پنل درست نیست', 423:'تأیید مجدد لازم است', 429:'کمی بعد دوباره تلاش کنید' })[response.status] || 'دریافت اطلاعات ناموفق بود';
            throw Error();
          }
          const result = await response.json();
          if (!active() || !result.value || !result.proof) throw Error();
          proof = result.proof;
          deadline = start + Math.min(300, Number(result.ttl)) * 1000;
          clearTimeout(expiry);
          expiry = setTimeout(forget, Math.max(0, deadline - Date.now()));
          return result.value;
        };
        try {
          // Start the clipboard operation within the user gesture, including in Safari.
          if (window.ClipboardItem && navigator.clipboard.write) {
            const blob = data().then(value => new Blob([value], { type:'text/plain' }));
            blob.catch(() => {});
            await navigator.clipboard.write([new ClipboardItem({ 'text/plain': blob })]);
          } else {
            await navigator.clipboard.writeText(await data());
          }
          if (active()) copied(control);
          return '';
        } catch {
          return message || 'کپی انجام نشد، دسترسی کلیپ‌بورد را بررسی کنید';
        }
      };
      if (proof && Date.now() < deadline) {
        control.disabled = true;
        const error = await run();
        control.disabled = false;
        if (!active() || !error) return;
        if (error !== 'تأیید مجدد لازم است') return toast(error, 'error');
      }
      if (active()) confirmCopy(run, signal);
    });
    if (b) {
      const refresh = () => { b.hidden = Boolean(input.value); };
      input.addEventListener('input', refresh);
      refresh();
    }
  }

  function changes(root) {
    const cert = root.querySelector('[name=cert_content]');
    const key = root.querySelector('[name=key_content]');
    if (!cert || !key || (key.dataset.loadedKey && !cert.dataset.edited)) return {};
    return { cert_content: cert.value, key_content: key.value };
  }

  function certificate(root, kind, id, saved, toast) {
    const cert = root.querySelector('[name=cert_content],[data-cdn-field=cert_content],[data-path="cert_config.cert_content"]');
    const key = root.querySelector('[name=key_content],[data-cdn-field=key_content],[data-path="cert_config.key_content"]');
    if (!cert || !key) return;
    const refresh = [cert, key].map(input => {
      input.dataset.manualPem = '1';
      input.spellcheck = false;
      input.autocomplete = 'off';
      const copy = button(input, input === cert ? 'کپی گواهی' : 'کپی کلید خصوصی', async control => {
        try { await navigator.clipboard.writeText(input.value); copied(control); }
        catch { toast('کپی انجام نشد', 'error'); }
      });
      const update = () => { if (copy) copy.disabled = !input.value.trim(); };
      input.addEventListener('input', () => {
        input.dataset.edited = '1';
        delete input.dataset.loadedKey;
        update();
      });
      update();
      return update;
    });
    if (!saved || !id || key.value) return;
    const token = localStorage.getItem('token');
    key.placeholder = 'در حال دریافت اطلاعات...';
    const attached = () => key.isConnected && !key.closest('#modalBackdrop[hidden]') && token === localStorage.getItem('token');
    fetch(base + '/certificate/' + kind + '/' + Number(id), {
      method:'POST', headers:headers(), body:'{}', cache:'no-store', redirect:'error',
    }).then(async r => { if (!r.ok) throw Error(); return r.json(); }).then(data => {
      if (!attached()) return;
      if (!cert.dataset.edited && !cert.value) cert.value = data.certificate;
      if (!key.dataset.edited) {
        key.value = data.key;
        key.dataset.loadedKey = '1';
      }
      refresh.forEach(fn => fn());
    }).catch(() => { if (attached()) toast('دریافت گواهی ناموفق بود', 'error'); })
      .finally(() => { key.placeholder = ''; });
  }
  return { secret, certificate, changes, cancel, reset };
})();
