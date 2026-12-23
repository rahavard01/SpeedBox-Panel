window.SpeedboxVpnManagement = (() => {
  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  })[char]);
  function feedback(state = 'empty') {
    const loading = state === 'loading' || state === 'search';
    const text = ({ loading:'در حال بارگذاری', search:'در حال جستجو', error:'دریافت اطلاعات ناموفق بود' })[state] || 'موردی یافت نشد';
    const icon = loading ? 'fa-spinner fa-spin' : state === 'error' ? 'fa-exclamation-circle' : 'fa-exclamation-triangle';
    return '<div class="table-info-row infra-table-feedback' + (loading ? ' is-waiting' : '') + '" dir="rtl" role="status"><span class="panel-feedback" dir="rtl"><i class="fas ' +
      icon + '" aria-hidden="true"></i><span class="panel-feedback__text">' + text + '</span>' +
      (loading ? '<span aria-hidden="true">...</span>' : '') + '</span></div>';
  }
  function toolbar(service, key) {
    return `<div class="toolbar entity-toolbar">
      <button type="button" class="button primary" data-${key}-new><i class="fas fa-plus" aria-hidden="true"></i> <span dir="rtl">ساخت <bdi dir="ltr">${esc(service)}</bdi></span></button>
      <input class="search" id="${key}Search" placeholder="جستجو" aria-label="جستجوی ${esc(service)}">
      </div><article class="panel-card entity-list-shell" data-${key}-list>${feedback('loading')}</article>`;
  }
  function table(headers, rows, query, state = 'empty', className = 'wg-table') {
    const empty = feedback(state === 'loading' && query ? 'search' : state);
    return `<div class="table-wrap"><table class="${className}"><thead><tr>${headers.map(text => `<th>${esc(text)}</th>`).join('')}</tr></thead>
      <tbody>${rows || `<tr><td colspan="${headers.length}" class="entity-loading-cell" dir="rtl">${empty}</td></tr>`}</tbody></table></div>`;
  }
  // Only the list changes while fetching. Keep the toolbar and the current search intact.
  function listState(content, key, headers, kind, layout, render) {
    let state = 'loading';
    const draw = () => {
      if (state === 'ready') return render();
      const target = content.querySelector(`[data-${key}-list]`);
      if (!target) return;
      const query = content.querySelector(`#${key}Search`).value.trim();
      const markup = table(headers, '', query, state);
      target.innerHTML = layout ? layout(markup, kind) : markup;
    };
    return {
      draw,
      begin() {
        content.querySelector(`#${key}Search`).oninput = draw;
        if (state === 'loading') draw();
      },
      ready() { state = 'ready'; },
      fail() {
        if (state !== 'ready') { state = 'error'; draw(); }
      },
      needsHosts() { return state !== 'ready'; }
    };
  }
  const operationPending = row => ['queued', 'running'].includes(row.operation?.status);
  const resultVisibleMs = 10_000;

  function resultExpiresAt(row) {
    if (!['succeeded', 'failed'].includes(row.operation?.status)) return 0;
    return Date.parse(row.operation.updated_at) + resultVisibleMs;
  }

  function scheduleResultExpiry(rows, now, redraw) {
    const expiry = Math.min(...rows.map(resultExpiresAt).filter(time => time > now));
    return Number.isFinite(expiry) ? setTimeout(redraw, Math.max(0, expiry - Date.now())) : null;
  }

  function status(row, operationStatus, now) {
    if (operationPending(row) || resultExpiresAt(row) > now) {
      return `<div class="server-operation-progress">${operationStatus(row.operation)}</div>`;
    }
    const active = row.status === 'ready';
    return `<span class="badge ${active ? 'online' : 'offline'}">${active ? 'فعال' : 'غیرفعال'}</span>`;
  }
  return { esc, toolbar, table, feedback, listState, status, operationPending, scheduleResultExpiry };
})();

window.SpeedboxWireGuard={mount(content,{api,toast,openModal,closeModal,modalBody,enhanceControls,entityLayout,operationStatus,showDeployments,isBusy}){
  let disposed=false,timer=null,resultTimer=null,version=0,fetching=false,editing=false,acting=false,rows=[],servers=[];
  const { esc, toolbar, table, status, operationPending, scheduleResultExpiry } = window.SpeedboxVpnManagement;
  const headers = ['نام','سرور خروجی','آدرس اتصال','ظرفیت','وضعیت','عملیات'];
  const resultsView = window.SpeedboxVpnManagement.listState(content, 'wg', headers, 'wireguard', entityLayout, render);
  const schedule=()=>{clearTimeout(timer);if(!disposed)timer=setTimeout(()=>{if(document.hidden||editing||acting||isBusy?.()){schedule();return;}load(true).catch(()=>{});},rows.some(operationPending)?1500:5000);};
  const removing=i=>['deleting','delete_failed'].includes(i.status);
  const busy=i=>operationPending(i)||['queued','sync_queued','deleting'].includes(i.status);
  function actions(i){
    const disabled=busy(i)||acting?'disabled':'';
    const main=removing(i)?'':`<button type="button" class="button ${i.enabled?'entity-restart':'entity-install'}" data-wg-action="${i.enabled?'disable':'enable'}" data-id="${i.id}" ${disabled}>${i.status==='queued'?(i.enabled?(i.public_key?'در حال فعال‌سازی':'در حال نصب'):'در حال غیرفعال‌سازی'):i.enabled?'غیرفعال‌سازی':i.public_key?'فعال‌سازی':'نصب و فعال‌سازی'}</button><button type="button" class="button entity-edit" data-wg-edit="${i.id}" ${disabled}>ویرایش</button>${i.public_key?`<button type="button" class="button entity-report" data-wg-action="sync" data-id="${i.id}" ${disabled}>${i.status==='sync_queued'?'در حال همگام‌سازی':'همگام‌سازی'}</button>`:''}`;
    return `<div class="actions">${main}<button type="button" class="button entity-report" data-wg-report="${i.id}">گزارش</button><button type="button" class="button entity-delete" data-wg-delete="${i.id}" ${disabled}>${i.status==='deleting'?'در حال حذف':i.status==='delete_failed'?'تلاش دوباره حذف':'حذف'}</button></div>`;
  }
  async function operate(path,options){
    if(acting)return;acting=true;render();
    try{const r=await api(path,{...options,background:true});toast(r.message);await load(true);return true;}
    catch(err){if(!disposed&&err.name!=='AbortError')toast(err.message,'error');return false;}
    finally{acting=false;if(!disposed)render();schedule();}
  }
  function usedPorts(server){
    const used=new Set();for(const row of rows){
      if(Number(row.managed_server_id)===Number(server)){used.add(Number(row.listen_port));if(row.mode==='tunnel')used.add(Number(row.tunnel_port));}
      if(row.mode==='tunnel'&&Number(row.ingress_server_id)===Number(server)){used.add(Number(row.endpoint_port));used.add(Number(row.tunnel_port));}
    }return used;
  }
  function freePort(server){const used=usedPorts(server);for(let p=51820;p<=65535;p++)if(!used.has(p))return p;throw new Error('پورت آزاد برای این سرور یافت نشد');}
  function shell(){if(!content.querySelector('#wgSearch'))content.innerHTML=toolbar('WireGuard','wg');content.querySelector('[data-wg-new]').onclick=()=>form();resultsView.begin();}
  function capacity(row){
    const held=Number(row.held_slots||0);
    const used=Number(row.peers_count||0)+held;
    const total=Number(row.capacity);
    if(!total)return '<bdi dir="ltr">'+used+'</bdi>';
    const tone=used>=total*.95?'offline':used>=total*.8?'wg-capacity-warning':'online';
    const hint=held?' title="'+held+' پروفایل در انتظار پرداخت یا تأیید"':'';
    return '<span class="badge '+tone+'"'+hint+'><bdi dir="ltr">'+used+' / '+total+'</bdi></span>';
  }
  function render(){
    const now=Date.now();
    const query=(content.querySelector('#wgSearch')?.value||'').trim().toLowerCase();
    const list=rows.filter(i=>`${i.name} ${i.server?.name||''} ${i.endpoint_host}`.toLowerCase().includes(query));
    const markup=table(headers,list.map(i=>`<tr data-wg-row="${i.id}"><td><b>${esc(i.name)}</b></td><td>${esc(i.server?.name||'—')}</td><td><bdi dir="ltr">${esc(i.endpoint_host)}:${esc(i.endpoint_port)}</bdi></td><td>${capacity(i)}</td><td>${status(i,operationStatus,now)}</td><td>${actions(i)}</td></tr>`).join(''),query);
    const target=content.querySelector('[data-wg-list]');if(!target)return;
    const scroll=target.querySelector('.table-wrap')?.scrollLeft||0;
    target.innerHTML=entityLayout?entityLayout(markup,'wireguard'):markup;
    if(target.querySelector('.table-wrap'))target.querySelector('.table-wrap').scrollLeft=scroll;
    clearTimeout(resultTimer);
    resultTimer=scheduleResultExpiry(list,now,render);
    target.querySelectorAll('[data-wg-report]').forEach(b=>b.onclick=()=>showDeployments(Number(b.dataset.wgReport),'wireguard'));
    target.querySelectorAll('[data-wg-edit]').forEach(b=>b.onclick=()=>form(rows.find(i=>i.id===Number(b.dataset.wgEdit))));
    target.querySelectorAll('[data-wg-action]').forEach(b=>b.onclick=()=>operate(`/wireguard/${b.dataset.id}/actions`,{method:'POST',body:JSON.stringify({action:b.dataset.wgAction})}));
    target.querySelectorAll('[data-wg-delete]').forEach(b=>b.onclick=()=>{
      const row=rows.find(i=>i.id===Number(b.dataset.wgDelete));if(!row)return;
      editing=true;clearTimeout(timer);
      openModal('حذف سرویس', `<p dir="rtl">حذف سرویس «<bdi dir="auto">${esc(row.name)}</bdi>» را تأیید کنید.</p>
        <div class="form-actions"><button type="button" class="button server-delete-confirm" data-wg-confirm>تأیید</button>
        <button type="button" class="button cancel" data-close>انصراف</button></div>`,{kind:'server-delete',onClose:()=>{editing=false;schedule();}});
      const confirmButton=modalBody().querySelector('[data-wg-confirm]');
      confirmButton.onclick=async()=>{confirmButton.disabled=true;if(await operate(`/wireguard/${row.id}`,{method:'DELETE'})){closeModal();editing=false;}else confirmButton.disabled=false;};
    });
  }
  async function load(background=false){
    if(disposed||fetching)return;clearTimeout(timer);fetching=true;const current=++version;
    shell();
    try{const r=await api('/wireguard');if(disposed||current!==version)return;rows=r.data||[];servers=r.servers||[];resultsView.ready();if(!editing)render();}
    catch(err){if(!disposed&&err.name!=='AbortError')resultsView.fail();}
    finally{fetching=false;schedule();}
  }
  function form(i=null){
    editing=true;clearTimeout(timer);const fixed=!!i?.public_key;let addressEdited=false,portEdited=false;
    const input=(name,label,value,{type='text',required=false,extra=''}={})=>`<div class="field"><label for="wg-${name}">${label}</label><input class="form-input" id="wg-${name}" name="${name}" type="${type}" value="${esc(value)}" ${required?'required':''} ${extra}></div>`;
    const options=selected=>servers.map(s=>`<option value="${s.id}" ${String(s.id)===String(selected)?'selected':''}>${esc(s.name)}</option>`).join('');
    openModal(i?'ویرایش \u2066WireGuard\u2069':'ساخت \u2066WireGuard\u2069',`<form data-wg-form><div class="form-grid">
      ${input('name','نام کشور',i?.name??'',{required:true,extra:'maxlength="100"'})}
      <div class="wg-field-row">
      <div class="field"><label for="wg-server">سرور خروجی</label><select class="form-input" id="wg-server" name="managed_server_id" required><option value="">انتخاب</option>${options(i?.managed_server_id)}</select></div>
      ${input('endpoint_host','IP یا دامنهٔ اتصال',i?.endpoint_host||'',{extra:'dir="ltr" placeholder="آدرس سرور خروجی"'})}
      </div>
      ${input('endpoint_port','پورت اتصال (UDP)',i?.endpoint_port||51820,{type:'number',required:true,extra:`min="1024" max="65535" ${fixed||i?.ingress_server_id?'readonly':''}`})}
      <details class="wg-advanced"><summary>تنظیمات پیشرفته</summary><div class="wg-field-row">
      ${input('network','شبکه داخلی IPv4',i?.auto_network&&!fixed?'':i?.network||'',{extra:`dir="ltr" placeholder="خودکار" ${fixed?'readonly':''}`})}
      ${input('dns','DNS',(i?.dns||['1.1.1.1','8.8.8.8']).join(', '),{required:true,extra:'dir="ltr"'})}
      ${input('mtu','MTU',i?.mtu||1380,{type:'number',required:true,extra:`min="1280" max="1420" ${fixed?'readonly':''}`})}
      </div></details></div><div class="form-actions"><button class="button primary" type="submit">${i?'ذخیره تغییرات':'ساخت'}</button></div></form>`,{kind:'wireguard',onClose:()=>{editing=false;schedule();}});
    const f=modalBody().querySelector('[data-wg-form]');
    f.elements.managed_server_id.onchange=()=>{
      if(i)return;
      const id=Number(f.elements.managed_server_id.value);
      if(!addressEdited)f.elements.endpoint_host.value=servers.find(s=>Number(s.id)===id)?.host||'';
      if(id&&!portEdited){
        try{f.elements.endpoint_port.value=freePort(id);}catch(err){toast(err.message,'error');}
      }
    };
    f.elements.endpoint_host.oninput=()=>{addressEdited=!!f.elements.endpoint_host.value.trim();};
    f.elements.endpoint_port.oninput=()=>{portEdited=true;};
    f.onsubmit=async ev=>{
      ev.preventDefault();const d=Object.fromEntries(new FormData(f));
      d.dns=d.dns.split(',').map(s=>s.trim()).filter(Boolean);
      for(const key of ['managed_server_id','endpoint_port','mtu'])d[key]=Number(d[key]);
      const previousIngress=Number(i?.managed_server_id)===d.managed_server_id ? i.ingress_server_id : null;
      d.mode=previousIngress?'tunnel':'direct';
      d.ingress_server_id=previousIngress||null;
      d.listen_port=previousIngress?Number(i.listen_port):d.endpoint_port;
      d.link_network=previousIngress?i.link_network:null;
      d.tunnel_port=previousIngress?i.tunnel_port:null;
      try{const r=await api('/wireguard'+(i?'/'+i.id:''),{method:i?'PUT':'POST',body:JSON.stringify(d)});toast(r.message);closeModal();await load(true);}catch(err){if(!disposed&&err.name!=='AbortError')toast(err.message,'error');}
    };
    enhanceControls?.(f);
  }
  return{load,redraw:resultsView.draw,dispose(){disposed=true;version++;clearTimeout(timer);clearTimeout(resultTimer);}};
}};
