(() => {
  const { esc, toolbar, table, status, operationPending, scheduleResultExpiry } = window.SpeedboxVpnManagement;
  const headers = ['نام', 'آدرس اتصال', 'مقصدها', 'اکانت‌ها', 'کاربران آنلاین', 'وضعیت', 'عملیات'];
  const count = value => Number(value || 0).toLocaleString('fa-IR');

  window.SpeedboxOpenVpn = {
    mount(content, ui) {
      let disposed = false, fetching = false, editing = false, acting = false;
      let timer, resultTimer, rows = [], servers = [];

      const resultsView = window.SpeedboxVpnManagement.listState(content, 'ovpn', headers, 'openvpn', ui.entityLayout, render);

      function schedule() {
        clearTimeout(timer);
        if (disposed) return;
        timer = setTimeout(() => {
          if (document.hidden || editing || acting || ui.isBusy?.()) schedule();
          else void load(true);
        }, rows.some(operationPending) ? 1500 : 5000);
      }

      async function load(background = false) {
        if (disposed || fetching) return;
        clearTimeout(timer);
        fetching = true;
        if (!content.querySelector('#ovpnSearch')) content.innerHTML = toolbar('OpenVPN', 'ovpn');
        content.querySelector('[data-ovpn-new]').onclick = () => form();
        resultsView.begin();
        try {
          const [result, hosts] = await Promise.all([ui.api('/openvpn'), background && !resultsView.needsHosts() ? null : ui.api('/servers')]);
          if (disposed) return;
          rows = result.data || [];
          if (hosts) servers = hosts.data || [];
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
        const target = content.querySelector('[data-ovpn-list]');
        if (disposed || !target) return;
        const now = Date.now(), query = content.querySelector('#ovpnSearch').value.trim().toLowerCase();
        const list = rows.filter(row => [row.name, row.endpoint_host, row.backup_host, ...row.nodes.map(n => n.server?.name)].join(' ').toLowerCase().includes(query));
        const html = table(headers, list.map(row => {
          const disabled = acting || operationPending(row) ? 'disabled' : '';
          const nodes = row.nodes.filter(node => node.desired);
          return `<tr data-ovpn-row="${esc(row.id)}"><td><b>${esc(row.name)}</b></td>
            <td><bdi dir="ltr">${esc(row.endpoint_host)}:${esc(row.port)} (${esc(row.protocol.toUpperCase())})</bdi>
            ${row.backup_host ? `<small><bdi dir="ltr">${esc(row.backup_host)}</bdi></small>` : ''}</td>
            <td>${nodes.map(node => `<div>${esc(node.server?.name || '—')}
              ${node.capacity ? `<small title="اتصال هم‌زمان"><bdi dir="ltr">${node.connections == null ? '—' : count(node.connections)} / ${count(node.capacity)}</bdi></small>` : ''}</div>`).join('')}</td>
            <td>${count(row.accounts_count)}</td><td>${count(row.users_online)}</td>
            <td>${status(row,ui.operationStatus,now)}</td><td><div class="actions">
            <button type="button" class="button ${row.enabled ? 'entity-restart' : 'entity-install'}" data-ovpn-action="${row.enabled ? 'disable' : 'enable'}" ${disabled}>${row.enabled ? 'غیرفعال‌سازی' : 'نصب و فعال‌سازی'}</button>
            <button type="button" class="button entity-edit" data-ovpn-action="edit" ${disabled}>ویرایش</button>
            ${row.enabled ? `<button type="button" class="button entity-report" data-ovpn-action="sync" ${disabled}>همگام‌سازی</button>` : ''}
            <button type="button" class="button entity-report" data-ovpn-action="report">گزارش</button>
            <button type="button" class="button entity-delete" data-ovpn-action="delete" ${disabled}>حذف</button></div></td></tr>`;
        }).join(''), query);
        const scroll = target.querySelector('.table-wrap')?.scrollLeft || 0;
        target.innerHTML = ui.entityLayout ? ui.entityLayout(html,'openvpn') : html;
        if (target.querySelector('.table-wrap')) target.querySelector('.table-wrap').scrollLeft = scroll;
        clearTimeout(resultTimer);
        resultTimer = scheduleResultExpiry(list,now,render);
        target.querySelectorAll('[data-ovpn-action]').forEach(button => button.onclick = () => {
          const row = rows.find(item => item.id == button.closest('[data-ovpn-row]').dataset.ovpnRow);
          const action = button.dataset.ovpnAction;
          if (action === 'report') return ui.showDeployments(row.id,'openvpn');
          if (action === 'edit') return form(row);
          if (action === 'delete') {
            editing = true;
            clearTimeout(timer);
            ui.openModal('حذف سرویس', `<p dir="rtl">حذف سرویس «<bdi dir="auto">${esc(row.name)}</bdi>» را تأیید کنید.</p>
              <div class="form-actions"><button type="button" class="button server-delete-confirm" data-ovpn-confirm>تأیید</button>
              <button type="button" class="button cancel" data-close>انصراف</button></div>`,{
                kind:'server-delete',onClose:() => { editing = false; schedule(); },
              });
            ui.modalBody().querySelector('[data-ovpn-confirm]').onclick = event => request(row,action,event.currentTarget);
            return;
          }
          void request(row,action);
        });
      }

      async function request(row,action,confirmation = null) {
        if (acting) return;
        acting = true;
        if (confirmation) confirmation.disabled = true;
        render();
        try {
          const deleting = action === 'delete';
          const result = await ui.api(`/openvpn/${row.id}${deleting ? '' : '/actions'}`,{
            method: deleting ? 'DELETE' : 'POST', body: deleting ? undefined : JSON.stringify({action}), background:true,
          });
          if (disposed) return;
          if (deleting) {
            ui.closeModal();
            editing = false;
          }
          ui.toast(result.message);
          await load(true);
        } catch (error) {
          if (!disposed && error.name !== 'AbortError') ui.toast(error.message,'error');
        } finally {
          acting = false;
          if (confirmation) confirmation.disabled = false;
          render();
          schedule();
        }
      }

      function form(row = null) {
        const lock = row ? 'readonly' : '';
        const options = selected => servers.map(server => `<option value="${esc(server.id)}" ${String(selected) === String(server.id) ? 'selected' : ''}>${esc(server.name)}</option>`).join('');
        const input = (name,label,value,attributes) => `<div class="field"><label for="ovpn-${name}">${label}</label><input id="ovpn-${name}" class="form-input" name="${name}" value="${esc(value)}" ${attributes}></div>`;
        const node = (item = {}) => `<div class="ovpn-destination" data-ovpn-destination>
          <label>سرور خروجی<select class="form-input" data-ovpn-exit aria-label="سرور خروجی" required><option value="">انتخاب</option>${options(item.managed_server_id)}</select></label>
          <button type="button" class="button entity-delete" data-ovpn-remove>حذف مقصد</button>
        </div>`;
        editing = true;
        ui.openModal(row ? 'ویرایش OpenVPN' : 'ساخت OpenVPN', `<form data-ovpn-form><div class="form-grid">
          ${input('name','نام کشور',row?.name,'required maxlength="100"')}
          <div class="wg-field-row">${input('endpoint_host','دامنهٔ اصلی اتصال',row?.endpoint_host,`dir="ltr" required ${lock}`)}
            ${input('backup_host','دامنهٔ پشتیبان اتصال',row?.backup_host,`dir="ltr" ${lock}`)}</div>
          <div class="wg-field-row"><div class="field"><label for="ovpn-protocol">پروتکل</label>
            <select id="ovpn-protocol" class="form-input" name="protocol" ${row ? 'disabled' : ''}><option value="udp">UDP</option><option value="tcp" ${row?.protocol === 'tcp' ? 'selected' : ''}>TCP</option></select></div>
            ${input('port','پورت اتصال',row?.port || 1194,`dir="ltr" type="number" min="1" max="65535" required ${lock}`)}</div>
          ${input('dns','DNS',(row?.dns || ['1.1.1.1','8.8.8.8']).join(', '),'required dir="ltr"')}
          <div class="ovpn-destinations"><b>مقصدهای سرویس</b><div data-ovpn-destinations>${(row?.nodes.filter(item => item.desired) || [{}]).map(node).join('')}</div>
            <button type="button" class="button" data-ovpn-add>افزودن مقصد</button></div>
          <p class="plan-form-hint">دامنهٔ پشتیبان اختیاری است. اگر برنامه نتواند به دامنهٔ اصلی وصل شود، دامنهٔ پشتیبان را امتحان می‌کند.</p>
          </div><div class="form-actions"><button class="button primary" type="submit">${row ? 'ذخیره تغییرات' : 'ساخت'}</button></div>
          </form>`,{kind:'openvpn',onClose:() => { editing = false; schedule(); }});
        const element = ui.modalBody().querySelector('[data-ovpn-form]');
        const destinations = element.querySelector('[data-ovpn-destinations]');
        const add = element.querySelector('[data-ovpn-add]');
        const refresh = () => {
          const items = [...destinations.children];
          add.disabled = items.length >= 4;
          items.forEach(item => item.querySelector('[data-ovpn-remove]').disabled = items.length <= 1);
        };
        add.onclick = () => { destinations.insertAdjacentHTML('beforeend',node()); refresh(); ui.enhanceControls?.(destinations); };
        destinations.onclick = e => { if (e.target.matches('[data-ovpn-remove]')) { e.target.closest('[data-ovpn-destination]').remove(); refresh(); } };
        refresh();
        ui.enhanceControls?.(element);
        element.onsubmit = async e => {
          e.preventDefault();
          const data = Object.fromEntries(new FormData(element));
          data.protocol = row?.protocol || data.protocol;
          data.backup_host = data.backup_host.trim() || null;
          data.port = Number(data.port);
          data.dns = data.dns.split(',').map(item => item.trim()).filter(Boolean);
          data.nodes = [...destinations.children].map(item => {
            const server = Number(item.querySelector('[data-ovpn-exit]').value);
            const current = row?.nodes.find(node => node.desired && Number(node.managed_server_id) === server);
            return { managed_server_id:server, ingress_server_id:current?.ingress_server_id ?? null };
          });
          try {
            await ui.api(row ? `/openvpn/${row.id}` : '/openvpn',{method:row ? 'PUT' : 'POST',body:JSON.stringify(data)});
            ui.closeModal();
            await load(true);
          } catch (error) { if (error.name !== 'AbortError') ui.toast(error.message,'error'); }
        };
      }

      return {load,redraw:resultsView.draw,dispose(){disposed=true;clearTimeout(timer);clearTimeout(resultTimer);}};
    },
  };
})();
