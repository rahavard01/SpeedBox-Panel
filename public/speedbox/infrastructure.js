window.SpeedboxInfrastructure = { mount(root, { router, notify, view = 'overview' }) {
  const overlay = root.querySelector('#infrastructureOverlay');
  document.body.appendChild(overlay);
  const scope = {
    getElementById: id => root.querySelector('#' + id) || overlay.querySelector('#' + id),
    querySelector: selector => root.querySelector(selector) || overlay.querySelector(selector),
    querySelectorAll: selector => [...root.querySelectorAll(selector), ...overlay.querySelectorAll(selector)]
  };
  let disposed = false;
  let requests = new AbortController();
  const timers = new Set();
  const viewCache = new Map();
  let savingCount = 0;
  let panelResourceTimer = null, panelResourceVersion = 0, panelResourceRequest = null, panelResourceWarmup = 0;
  let serverPollTimer = null;
  let serverFetchVersion = 0;
  let nodePollTimer = null;
  let nodeFetchVersion = 0;
  let nodeEditorDispose = null;
  let emergencySession = null;
  let tunnelSession = null;
  let modalCloseHandler = null;
  let draggingNode = null;
  let nodeOrderSaving = false, nodeTouchCleanup = null;
  const later = (callback, delay) => { const id = setTimeout(() => { timers.delete(id); if (!disposed) callback(); }, delay); timers.add(id); return id; };
  const apiBase = '/api/admin/infrastructure';
  const token = localStorage.getItem('token');
  let user = null;
  try { user = JSON.parse(localStorage.getItem('user') || 'null'); } catch (_) {}
  if (!token || Number(user?.role) !== 1) { router.replace('/login'); overlay.remove(); return { dispose() {}, showView() {} }; }

  const { todayDate, displayDate, persianParts, persianMonths, faNumber, monthDays } = window.SpeedboxJalaliCalendar;
  const rankRequests = {node:null, user:null};
  let calendarSession = null;
  const rankState = {node:{range:'today', data:[]}, user:{range:'today', data:[]}};
  const state = {view, queue:null, overview:null, servers:[], machines:[], nodes:[], groups:[], routes:[], plans:[], settings:null};
  const content = scope.getElementById('content');
  const modalBackdrop = scope.getElementById('modalBackdrop');
  const titles = {
    wireguard:'مدیریت WireGuard',
    openvpn:'مدیریت \u2066OpenVPN\u2069',
    ipsec:'مدیریت IPsec',
    outline:'مدیریت \u2066Outline\u2069',
    smartdns:'مدیریت \u2066Smart DNS\u2069',
    anyconnect:'مدیریت \u2066AnyConnect\u2069',
    tunnels:'مدیریت تونل‌ها', configuration:'پیکربندی سیستم', overview:'داشبورد', servers:'مدیریت سرورها', nodes:'مدیریت نودهای V2Ray', 'emergency-configs':'کانفیگ‌های اضطراری',
    plans:'مدیریت پلن‌ها', routing:'گروه‌های دسترسی و مسیریابی', settings:'تنظیمات سرورها',
    'site-settings':'تنظیمات سایت', 'security-settings':'تنظیمات امنیت',
    'subscription-settings':'تنظیمات سابسکرایب', 'server-settings':'تنظیمات سرورها',
    'subscription-templates':'قالب‌های سابسکرایب'
  };

  const dashboardIcons = {"Network": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"16\" y=\"16\" width=\"6\" height=\"6\" rx=\"1\" /><rect x=\"2\" y=\"16\" width=\"6\" height=\"6\" rx=\"1\" /><rect x=\"9\" y=\"2\" width=\"6\" height=\"6\" rx=\"1\" /><path d=\"M5 16v-3a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v3\" /><path d=\"M12 12V8\" /></svg>", "Users": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2\" /><circle cx=\"9\" cy=\"7\" r=\"4\" /><path d=\"M22 21v-2a4 4 0 0 0-3-3.87\" /><path d=\"M16 3.13a4 4 0 0 1 0 7.75\" /></svg>", "Timer": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><line x1=\"10\" x2=\"14\" y1=\"2\" y2=\"2\" /><line x1=\"12\" x2=\"15\" y1=\"14\" y2=\"11\" /><circle cx=\"12\" cy=\"14\" r=\"8\" /></svg>", "Cpu": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect width=\"16\" height=\"16\" x=\"4\" y=\"4\" rx=\"2\" /><rect width=\"6\" height=\"6\" x=\"9\" y=\"9\" rx=\"1\" /><path d=\"M15 2v2\" /><path d=\"M15 20v2\" /><path d=\"M2 15h2\" /><path d=\"M2 9h2\" /><path d=\"M20 15h2\" /><path d=\"M20 9h2\" /><path d=\"M9 2v2\" /><path d=\"M9 20v2\" /></svg>", "Activity": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2\" /></svg>", "ArrowUp": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m5 12 7-7 7 7\" /><path d=\"M12 19V5\" /></svg>", "ArrowDown": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M12 5v14\" /><path d=\"m19 12-7 7-7-7\" /></svg>", "Calendar": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M8 2v4\" /><path d=\"M16 2v4\" /><rect width=\"18\" height=\"18\" x=\"3\" y=\"4\" rx=\"2\" /><path d=\"M3 10h18\" /></svg>", "CircleCheck": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\" /><path d=\"m9 12 2 2 4-4\" /></svg>", "CircleAlert": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\" /><line x1=\"12\" x2=\"12\" y1=\"8\" y2=\"12\" /><line x1=\"12\" x2=\"12.01\" y1=\"16\" y2=\"16\" /></svg>", "Eye": "<svg class=\"dashboard-icon\" xmlns=\"http://www.w3.org/2000/svg\" width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z\" /><circle cx=\"12\" cy=\"12\" r=\"3\" /></svg>"};
  dashboardIcons.Server='<svg class="dashboard-icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="7" rx="2"/><rect x="2" y="14" width="20" height="7" rx="2"/><path d="M6 6.5h.01M6 17.5h.01"/></svg>';
  dashboardIcons.Layers='<svg class="dashboard-icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 10 5-10 5L2 8l10-5Zm-10 9 10 5 10-5M2 16l10 5 10-5"/></svg>';
  const dashboardIcon = name => dashboardIcons[name] || "";
  const escape = value => String(value ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
  const faDigits = value => String(value ?? '').replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
  const number = value => Number(value || 0).toLocaleString('fa-IR');
  const bytes = window.SpeedboxInfrastructure.formatBytes;
  const timeAgo = ts => { if(!ts)return 'هنوز متصل نشده'; const s=Math.max(0,Math.floor(Date.now()/1000-Number(ts))); if(s<60)return `${faDigits(s)} ثانیه پیش`; if(s<3600)return `${faDigits(Math.floor(s/60))} دقیقه پیش`; if(s<86400)return `${faDigits(Math.floor(s/3600))} ساعت پیش`; return `${faDigits(Math.floor(s/86400))} روز پیش`; };
  const statusLabel = s => ({not_seen:'نامشخص',online:'آنلاین',deploying:'در حال نصب',failed:'ناموفق',draft:'آماده نصب',degraded:'نیازمند بررسی',queued:'در صف',running:'در حال اجرا',succeeded:'موفق',released:'بازگشت به صف',cancelled:'متوقف شد',offline:'آفلاین'}[s]||s||'نامشخص');
  const badge = (s, label) => `<span class="badge ${escape(s)}">${escape(label||statusLabel(s))}</span>`;

  async function api(path='', options={}) {
    const signal = options.signal || requests.signal;
    const method = (options.method || 'GET').toUpperCase();
    let action = '';
    if(method === 'POST' && /^\/(?:tunnels|network-tunnels)\/\d+\/actions$/.test(path)) {
      try { action = JSON.parse(options.body || '{}').action || ''; } catch (_) {}
    }
    // These requests only retrieve/queue status; their modal already
    // renders its own progress. They must not flash a saving overlay.
    const statusCheck = ['status','maintenance-status'].includes(action);
    const mutation = ['POST','PUT','PATCH','DELETE'].includes(method) && !statusCheck;
    if(mutation && savingCount) throw new Error('لطفاً تا پایان عملیات جاری صبر کنید.');
    const finish = mutation && !options.background ? savingOverlay(operationMessage(path, method, action)) : () => {};
    try {
      const url = path === '/panel/dashboard/online' ? '/api' + path : apiBase + path;
      const response = await fetch(url, {
        ...options, signal,
        headers:{'Accept':'application/json','Content-Type':'application/json','Authorization':`Bearer ${token}`,...(options.headers||{})}
      });
      if(response.status===401){ router.replace('/login'); throw new Error('نشست شما منقضی شده است.'); }
      const data = await response.json().catch(()=>({}));
      if (disposed || signal.aborted) throw new DOMException('View unmounted', 'AbortError');
      if(!response.ok) {
        const error = new Error(Object.values(data.errors||{})?.flat()?.[0] || data.message || 'خطا در ارتباط با سرور');
        error.status = response.status;
        throw error;
      }
      return data;
    } finally { finish(); }
  }
  function operationMessage(path, method, action){
    if(method==='DELETE'||action==='delete')return 'در حال حذف';
    if(path.endsWith('/cancel'))return 'در حال لغو عملیات';
    if(path.endsWith('/clone'))return 'در حال ساخت کپی';
    if(['/tunnel-tests','/network-tunnel-tests','/tunnel-cdn-tests'].includes(path))return 'در حال شروع بررسی اتصال';
    if(path==='/nodes/order')return 'در حال ذخیرهٔ ترتیب';
    if(path.startsWith('/keys/'))return 'در حال تولید کلید';
    if(path==='/nodes/certificate-fingerprint')return 'در حال دریافت اثرانگشت گواهی';
    if(action==='optimize')return 'در حال شروع بهینه‌سازی';
    if(action==='update')return 'در حال شروع به‌روزرسانی';
    if(action==='logs')return 'در حال دریافت گزارش';
    if(action||/\/(?:deploy|warp)$/.test(path))return 'در حال اجرای عملیات';
    return 'در حال ذخیره';
  }
  function savingOverlay(message){
    savingCount++;
    const target = !modalBackdrop.hidden ? overlay.querySelector('.infrastructure-modal') : content;
    const layer=document.createElement('div'); layer.className='creating-overlay'; layer.role='status'; layer.setAttribute('aria-live','polite');
    layer.innerHTML='<div class="creating-box">'+progressFeedback(message)+'</div>';
    target.appendChild(layer); target.setAttribute('aria-busy','true');
    return () => { savingCount--; layer.remove(); target.removeAttribute('aria-busy'); };
  }

  function toast(message,type='success'){
    if (!disposed && message) (notify[type] || notify.notif)(message, { mode: 'global' });
  }
  function empty(title){ return `<div class="empty" dir="rtl"><strong>${escape(title)}</strong></div>`; }
  function loadingTable(headers,kind=''){const markup=`<div class="table-wrap"><table><thead><tr>${headers.map(label=>`<th>${escape(label)}</th>`).join('')}</tr></thead><tbody><tr><td class="entity-loading-cell" colspan="${headers.length}">${window.SpeedboxVpnManagement.feedback("loading")}</td></tr></tbody></table></div>`;return kind?entityCardLayout(markup,kind):markup;}
  // Preserve the viewport at the time of the DOM update, not before a request:
  // the user may scroll while a quiet refresh is in flight.
  function saveListPosition(target){
    const page={left:window.scrollX,top:window.scrollY};
    const ancestors=[];
    for(let el=target;el;el=el.parentElement)ancestors.push([el,el.scrollLeft,el.scrollTop]);
    const selector='.table-wrap,.table-scroll,.table-scroll-rtl';
    const tables=[...target.querySelectorAll(selector)].map(el=>[el.scrollLeft,el.scrollTop]);
    return ()=>{
      ancestors.forEach(([el,left,top])=>{if(el.isConnected){el.scrollLeft=left;el.scrollTop=top;}});
      target.querySelectorAll(selector).forEach((el,i)=>{if(tables[i]){el.scrollLeft=tables[i][0];el.scrollTop=tables[i][1];}});
      window.scrollTo({left:page.left,top:page.top,behavior:'instant'});
    };
  }
  function updateEntityList(markup){
    const target=content.querySelector('.panel-card');
    if(!target)return;
    const restore=saveListPosition(target),template=document.createElement('template');
    template.innerHTML=markup;
    const selector='[data-node-row],[data-server-row],[data-plan-row]';
    const before=[...target.querySelectorAll(selector)],after=[...template.content.querySelectorAll(selector)];
    const key=el=>['node','server','plan'].map(type=>el.getAttribute(`data-${type}-row`)).find(id=>id!==null);
    const oldParent=before[0]?.parentElement,newParent=after[0]?.parentElement;
    const focused=target.contains(document.activeElement)?document.activeElement:null;
    const focusSelector=focused?[...focused.attributes].filter(a=>a.name.startsWith('data-')).map(a=>`[${a.name}="${CSS.escape(a.value)}"]`).join(''):'';
    if(before.length&&after.length&&oldParent.tagName===newParent.tagName&&oldParent.className===newParent.className){
      const oldRows=new Map(before.map(row=>[key(row),row]));
      const wanted=new Set(after.map(key));
      before.forEach(row=>{if(!wanted.has(key(row)))row.remove();});
      after.forEach((incoming,index)=>{
        let row=oldRows.get(key(incoming));
        if(!row)row=incoming;
        else if(row.outerHTML!==incoming.outerHTML){row.replaceWith(incoming);row=incoming;}
        const current=oldParent.children[index];
        if(current!==row)oldParent.insertBefore(row,current||null);
      });
    }else target.replaceChildren(template.content);
    if(focused&&!focused.isConnected&&focusSelector)target.querySelector(focusSelector)?.focus({preventScroll:true});
    restore();
  }
  function progressFeedback(text) {
    return `<span class="panel-feedback" dir="rtl"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i><span class="panel-feedback__text">${escape(text)}</span><span aria-hidden="true">...</span></span>`;
  }
  function loading(){ return '<div class="loading" role="status" aria-live="polite">'+progressFeedback('در حال دریافت اطلاعات')+'</div>'; }
  let modalRevision=0, modalPagePosition=null;
  function openModal(title,body,options={}){
    modalRevision++;
    const previousTitle=scope.getElementById('modalTitle').textContent;
    const previousBody=scope.getElementById('modalBody');
    const signature=form=>form?[form.id,...form.getAttributeNames().filter(n=>n.startsWith('data-')).sort()].join('|'):null;
    const previousForm=signature(previousBody.querySelector('form'));
    const disclosures=new Map();
    if(options.kind==='tunnel')for(const el of previousBody.querySelectorAll('details')){const key=el.querySelector('summary')?.textContent;const states=disclosures.get(key)||[];states.push(el.open);disclosures.set(key,states);}
    const visible=!modalBackdrop.hidden;
    if(!visible)modalPagePosition={left:window.scrollX,top:window.scrollY};
    const scroll=[modalBackdrop,overlay.querySelector('.infrastructure-modal'),previousBody,previousBody.querySelector('.modal-fields')].map(el=>({top:el?.scrollTop||0,left:el?.scrollLeft||0}));
    const focused=previousBody.contains(document.activeElement)?document.activeElement:null;
    const focusName=focused?.getAttribute('name'),focusId=focused?.id;
    const selection=focused&&typeof focused.selectionStart==='number'?[focused.selectionStart,focused.selectionEnd]:null;
    modalCloseHandler=options.onClose||null;
    nodeEditorDispose?.(); nodeEditorDispose=null;
    overlay.querySelector('.infrastructure-modal').classList.toggle('node-modal',!!options.node||['wireguard','anyconnect','openvpn','ipsec','outline','smartdns'].includes(options.kind));
    for(const kind of ['group','routing','plan','server','server-delete','job','emergency','emergency-delete','tunnel','wireguard','anyconnect','openvpn','ipsec','outline','smartdns','smartdns-engine']) overlay.querySelector('.infrastructure-modal').classList.toggle(`${kind}-modal`, options.kind===kind);
    scope.getElementById('modalTitle').textContent=title;
    const modalBody=scope.getElementById('modalBody');
    modalBody.innerHTML=body;
    modalBody.querySelectorAll('pre.log-box').forEach(log => renderLog(log, log.textContent));
    const form=modalBody.querySelector('form');
    const container=form || modalBody;
    if(!options.node&&!options.bare){const fields=document.createElement('div'); fields.className='modal-fields';
      [...container.children].filter(child=>!child.classList.contains('form-actions')).forEach(child=>fields.appendChild(child));
      container.prepend(fields);}
    let actions=container.querySelector('.form-actions');
    if(!actions){actions=document.createElement('div');actions.className='form-actions';container.appendChild(actions);}
    if(!container.querySelector('[data-close]')){
      const canCancel=form||actions.querySelector('.server-delete-confirm,[data-confirm-network]');
      actions.insertAdjacentHTML('beforeend',`<button class="button cancel" type="button" data-close>${canCancel?'انصراف':'بستن'}</button>`);
    }
    modalBody.querySelectorAll('[data-close]').forEach(button=>{button.classList.add('cancel');button.onclick=closeModal;});
    const preserve=options.preserveView??(visible&&previousTitle===title&&previousForm!==null&&previousForm===signature(form));
    modalBackdrop.hidden=false; document.body.style.overflow='hidden';
    const restore=()=>{
      if(modalBackdrop.hidden||modalBody.firstElementChild!==rendered)return;
      const next=focusName?[...modalBody.querySelectorAll('[name]')].find(el=>el.name===focusName):focusId?[...modalBody.querySelectorAll('[id]')].find(el=>el.id===focusId):null;
      if(next&&!next.disabled&&(!mobileMedia.matches||document.activeElement===document.body||document.activeElement===focused)){next.focus({preventScroll:true});if(selection&&typeof next.setSelectionRange==='function')try{next.setSelectionRange(...selection);}catch{}}
      [modalBackdrop,overlay.querySelector('.infrastructure-modal'),modalBody,modalBody.querySelector('.modal-fields')].forEach((el,i)=>{if(el){el.scrollTop=scroll[i].top;el.scrollLeft=scroll[i].left;}});
    };
    const rendered=modalBody.firstElementChild;
    if(preserve){
      for(const el of modalBody.querySelectorAll('details')){const states=disclosures.get(el.querySelector('summary')?.textContent);if(states?.length)el.open=states.shift();}
      restore();if(options.kind!=='tunnel')requestAnimationFrame(restore);}else modalBackdrop.scrollTop=0;
  }
  function closeModal(force=false){ if(savingCount && force!==true)return; window.SpeedboxCopy?.cancel();
    modalBackdrop.querySelectorAll('input[type=password],textarea.infra-private,textarea[data-manual-pem]').forEach(el => { el.value = ''; el.defaultValue = ''; });
    modalRevision++; nodeEditorDispose?.();nodeEditorDispose=null;const wasVisible=!modalBackdrop.hidden;modalBackdrop.hidden=true; document.body.style.overflow='';if(wasVisible&&force!==true&&modalPagePosition)window.scrollTo({left:modalPagePosition.left,top:modalPagePosition.top,behavior:'instant'});modalPagePosition=null;const handler=modalCloseHandler;modalCloseHandler=null;handler?.(); }
  modalBackdrop.addEventListener('click',e=>{if(e.target===modalBackdrop)closeModal()});

  async function loadView(){
    const currentView = state.view;
    if(!content.children.length && !['overview','servers','nodes','plans','routing','wireguard','anyconnect','openvpn','ipsec','outline','smartdns'].includes(currentView)) content.innerHTML=loading();
    try{
      if(currentView==='overview') await loadOverview();
      if(currentView==='servers') await loadServers();
      if(currentView==='nodes') await loadNodes();
      if(currentView==='emergency-configs') {
        emergencySession?.dispose();
        emergencySession=window.SpeedboxEmergencyConfigs.mount(content,{api,toast,openModal,closeModal,modalBody:()=>scope.getElementById('modalBody')});
        await emergencySession.load();
      }
      if(currentView==='wireguard') {
        tunnelSession?.dispose();
        tunnelSession=window.SpeedboxWireGuard.mount(content,{api,toast,openModal,closeModal,modalBody:()=>scope.getElementById('modalBody'),enhanceControls,entityLayout:entityCardLayout,operationStatus,showDeployments,isBusy:()=>savingCount>0});
        await tunnelSession.load();
      }
      if (['ipsec', 'outline', 'smartdns'].includes(currentView)) {
        tunnelSession?.dispose();
        tunnelSession = window.SpeedboxManagedService.mount(content, {api,toast,openModal,closeModal,
          modalBody:()=>scope.getElementById('modalBody'),enhanceControls,entityLayout:entityCardLayout,operationStatus,showDeployments,isBusy:()=>savingCount>0}, currentView);
        await tunnelSession.load();
      }
      if (currentView === 'openvpn') {
        tunnelSession?.dispose();
        tunnelSession = window.SpeedboxOpenVpn.mount(content, {api,toast,openModal,closeModal,
          modalBody:()=>scope.getElementById('modalBody'),enhanceControls,entityLayout:entityCardLayout,operationStatus,showDeployments,isBusy:()=>savingCount>0});
        await tunnelSession.load();
      }
      if (currentView === 'anyconnect') {
        tunnelSession?.dispose();
        tunnelSession = window.SpeedboxAnyConnect.mount(content, { api, toast, openModal, closeModal,
          modalBody: () => scope.getElementById('modalBody'), enhanceControls, entityLayout: entityCardLayout, operationStatus, showDeployments, isBusy: () => savingCount > 0 });
        await tunnelSession.load();
      }
      if(currentView==='tunnels') {
        tunnelSession?.dispose();
        tunnelSession=window.SpeedboxTunnels.mount(content,{api,toast,openModal,closeModal,modalBody:()=>scope.getElementById('modalBody'),navigate:switchView,enhanceControls,
          openNode:async(node,prefill)=>{const [nodes,machines,groups,routes]=await Promise.all([api('/nodes'),api('/machines'),api('/groups'),api('/routes')]);state.nodes=nodes.data;state.kernelCapabilities=nodes.meta?.kernel_capabilities;state.machines=machines.data;state.groups=groups.data;state.routes=routes.data;nodeForm(node?.id?state.nodes.find(n=>n.id===node.id):null,prefill);}
        });
        await tunnelSession.load();
      }
      if(currentView==='plans') await loadPlans();
      if(currentView==='routing') await loadRouting();
      if(currentView==='configuration' || configurationViews[currentView]) await loadSystemConfiguration();
    }catch(e){ if(disposed || e.name==='AbortError')return; content.innerHTML=window.SpeedboxVpnManagement.feedback('error'); toast(e.message,'error'); }
  }

  // The main admin dashboard counts distinct accounts, including multi-country sessions.
  let onlineUsers = null, presenceTimer = null, presenceRequest = null;
  function stopPresence(){
    clearTimeout(presenceTimer);
    presenceRequest?.abort();
    presenceRequest = null;
  }
  async function refreshPresence(){
    if(disposed || document.hidden || state.view !== 'overview' || presenceRequest) return;
    clearTimeout(presenceTimer);
    const request = presenceRequest = new AbortController();
    try {
      const {data} = await api('/panel/dashboard/online', {signal:request.signal});
      if(request !== presenceRequest || !Number.isInteger(data?.usersOnline) || data.usersOnline < 0
        || !Number.isInteger(data.onlineIps) || data.onlineIps < data.usersOnline) return;
      onlineUsers = data.usersOnline;
      const value = content.querySelector('.stat-icon-user-check .stat-value');
      if(value) value.textContent = faDigits(onlineUsers);
    } catch {
      // A missing report must not reset the last valid reading to zero.
    } finally {
      if(request === presenceRequest){
        presenceRequest = null;
        presenceTimer = setTimeout(refreshPresence, 5000);
      }
    }
  }
  const onPresenceVisibility = () => document.hidden ? stopPresence() : refreshPresence();
  document.addEventListener('visibilitychange', onPresenceVisibility);
  window.addEventListener('focus', refreshPresence);

  function renderOverview(o,initial=false){
    content.innerHTML=`
      <div class="dashboard-overview">
      <section class="panel-card panel-host-resources" aria-labelledby="panel-host-resources-title"><div class="panel-head"><h2 class="dashboard-card-title" id="panel-host-resources-title">${dashboardIcon('Activity')}<span>وضعیت سرور پنل</span></h2></div><div class="panel-resource-grid" data-panel-resource-grid></div><small data-panel-resource-time></small></section>
      <section class="panel-card dashboard-summary" aria-labelledby="dashboard-summary-title">
      <div class="panel-head"><h2 class="dashboard-card-title" id="dashboard-summary-title"><i class="fas fa-list" aria-hidden="true"></i><span>صورت وضعیت زیرساخت</span></h2></div>
      <div class="stats-grid">
        ${stat('سرورهای مدیریت‌شده',o.managed_servers ?? '—','server','servers')}
        ${stat('نودهای فعال V2Ray',initial?'—':`${o.online_nodes} / ${o.nodes}`,'project-diagram','nodes')}
        ${stat('تونل‌های متصل',initial?'—':`${o.connected_tunnels ?? 0} / ${o.tunnels ?? 0}`,'exchange-alt','tunnels')}
        ${stat('سرویس‌های فعال',o.services == null ? '—' : `${o.active_services} / ${o.services}`,'shield-alt')}
        ${stat('کاربران فعال',o.active_users ?? '—','users')}
        ${stat('کاربران آنلاین',onlineUsers ?? '—','user-check')}
      </div>
      </section>
      <div class="dashboard-grid">
        <article class="panel-card"><div class="panel-head"><h2 class="dashboard-card-title">${dashboardIcon('Server')}<span>آخرین سرورها</span></h2><button class="button secondary small invoice-surface-button" data-go="servers">مشاهده همه</button></div>${initial?loading():recentServerCards(state.servers.slice(0,6))}</article>
        <article class="panel-card"><div class="panel-head"><h2 class="dashboard-card-title">${dashboardIcon('Activity')}<span>وضعیت سرورها</span></h2></div><div class="machine-list">${initial?loading():serverStatusCards()}</div></article>
      </div>
      <div class="traffic-rank-grid">${rankCard('node')}${rankCard('user')}</div>
      <div class="queue-grid"><article class="panel-card" id="queueStatusCard"></article><article class="panel-card" id="jobDetailsCard"></article></div>
      </div>`;
    renderPanelResources(o.resources);
    bindRankControls();
    renderQueue({status:'not_seen',wait:0,recentJobs:0,jobsPerMinute:0,peakJobsPerMinute:0,failedJobs:0,processes:0,workload:[],active_queues:[],queueWithMaxRuntime:null});
    content.querySelector('[data-go="servers"]')?.addEventListener('click',()=>switchView('servers'));
    content.querySelectorAll('[data-stat-go]').forEach(link=>link.addEventListener('click',event=>{
      if(event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
      event.preventDefault();switchView(link.dataset.statGo);
    }));
  }
  async function loadOverview(){
    if(!content.querySelector('.dashboard-grid')) renderOverview({},true);
    refreshPresence();
    const [overview,servers,machines]=await Promise.all([api('/overview'),api('/servers'),api('/machines')]);
    if(disposed||state.view!=='overview')return;
    state.overview=overview.data;state.servers=servers.data;state.machines=machines.data;
    renderOverview(state.overview);
    panelResourceWarmup=0;
    schedulePanelResources();
    await Promise.all([loadRank('node'),loadRank('user'),loadQueue()]);
  }
  function renderPanelResources(resources,failed=false){
    const grid=content.querySelector('[data-panel-resource-grid]');if(!grid)return;
    const metrics=[['cpu','CPU','microchip',resources?.cpu,null],['memory','RAM','memory',resources?.memory?.percent,resources?.memory],['disk','Disk','hdd',resources?.disk?.percent,resources?.disk]];
    grid.innerHTML=metrics.map(([key,label,icon,percent,usage])=>{
      const known=typeof percent==='number'&&Number.isFinite(percent),value=known?Math.max(0,Math.min(100,percent)):0;
      const text=known?value.toFixed(1)+'%':'—';
      const detail=usage?`${bytes(usage.used)} / ${bytes(usage.total)}`:key==='cpu'?(resources?.cores ? resources.cores + (resources.cores === 1 ? ' Core' : ' Cores') : resources ? '—' : 'در انتظار اطلاعات'):'اطلاعات در دسترس نیست';
      return `<div class="panel-resource-item"><div class="panel-resource-ring ${!known?'is-unknown':value>=90?'high':value>=70?'medium':''}" ${known?`role="meter" aria-label="${label}" aria-valuenow="${value.toFixed(1)}" aria-valuemin="0" aria-valuemax="100"`:`role="img" aria-label="${label}: اطلاعات در دسترس نیست"`}><svg viewBox="0 0 120 120" aria-hidden="true"><circle class="ring-track" cx="60" cy="60" r="50"/><circle class="ring-value" cx="60" cy="60" r="50" pathLength="100" stroke-dasharray="${value} 100"/></svg><strong>${text}</strong></div><div class="panel-resource-label"><i class="fas fa-${icon}" aria-hidden="true"></i><span lang="en">${label}</span></div><small class="panel-resource-detail" dir="${usage || (key==='cpu' && resources?.cores)?'ltr':'rtl'}">${escape(detail)}</small></div>`;
    }).join('');
    const stamp=content.querySelector('[data-panel-resource-time]');
    stamp.textContent=failed?'به‌روزرسانی نشد؛ آخرین مقادیر نمایش داده می‌شوند':resources?.sampled_at?'آخرین به‌روزرسانی: '+new Date(resources.sampled_at*1000).toLocaleTimeString('fa-IR',{hour:'2-digit',minute:'2-digit',second:'2-digit'}):'در حال دریافت اطلاعات';
  }
  function cancelPanelResources(){
    clearTimeout(panelResourceTimer);timers.delete(panelResourceTimer);panelResourceTimer=null;
    panelResourceVersion++;panelResourceRequest?.abort();panelResourceRequest=null;
  }
  function schedulePanelResources(){
    clearTimeout(panelResourceTimer);timers.delete(panelResourceTimer);
    if(disposed||state.view!=='overview'||document.hidden)return;
    panelResourceTimer=later(loadPanelResources,state.overview?.resources?.cpu===null&&panelResourceWarmup++<2?2500:30000);
  }
  async function loadPanelResources(){
    if(disposed||state.view!=='overview'||document.hidden)return;
    const version=++panelResourceVersion;
    panelResourceRequest?.abort();panelResourceRequest=new AbortController();
    try{
      const reply=await api('/overview?resources_only=1',{signal:panelResourceRequest.signal});
      if(disposed||version!==panelResourceVersion||state.view!=='overview')return;
      state.overview={...state.overview,resources:reply.data.resources};renderPanelResources(reply.data.resources);
    }catch(error){if(error.name!=='AbortError'&&version===panelResourceVersion&&state.view==='overview')renderPanelResources(state.overview?.resources,true);}
    finally{if(version===panelResourceVersion){panelResourceRequest=null;schedulePanelResources();}}
  }
  const onPanelResourceVisibility=()=>{if(document.hidden)cancelPanelResources();else if(state.view==='overview')loadPanelResources();};
  document.addEventListener('visibilitychange',onPanelResourceVisibility);
  function serviceBadge(type){
    const labels = {v2ray:'V2Ray',wireguard:'WireGuard',anyconnect:'AnyConnect',openvpn:'OpenVPN',
      ikev2:'L2TP / IKEv2',l2tp:'L2TP / IKEv2',outline:'Outline',smartdns:'Smart DNS'};
    if(typeof type !== 'string' || !Object.hasOwn(labels, type)) return '';
    return `<span class="plan-service-badge ${type}" dir="ltr">${labels[type]}</span>`;
  }
  function rankCard(type) {
    const rank = rankState[type];
    return `<article class="panel-card traffic-rank-card" data-rank-card="${type}">
      <div class="panel-head"><h2 class="dashboard-card-title">${dashboardIcon(type==='node'?'Network':'Users')}<span>${type==='node'?'رتبه‌بندی ترافیک نودهای V2Ray':'رتبه‌بندی ترافیک کاربران'}</span></h2>
        <div class="rank-range"><select data-rank-range="${type}" aria-label="بازهٔ رتبه‌بندی ${type==='node'?'نودها':'کاربران'}">${[['today','امروز'],['last7days','۷ روز گذشته'],['last30days','۳۰ روز گذشته'],['custom','بازهٔ دلخواه']].map(([value,label])=>`<option value="${value}" ${rank.range===value?'selected':''}>${label}</option>`).join('')}</select>${dashboardIcon('Activity')}</div>
      </div>
      <div class="rank-dates" data-rank-dates="${type}" ${rank.range!=='custom'?'hidden':''}>${rankDateControl(type,'start','از تاریخ')}${rankDateControl(type,'end','تا تاریخ')}</div>
      <div class="rank-list" data-rank-list="${type}">${loading()}</div>
    </article>`;
  }
  function bindRankControls() {
    content.querySelectorAll('[data-rank-range]').forEach(select=>select.onchange=()=>{
      closeRankCalendar();
      const type=select.dataset.rankRange, rank=rankState[type];rank.range=select.value;
      content.querySelector(`[data-rank-dates="${type}"]`).hidden=rank.range!=='custom';loadRank(type);
    });
    content.querySelectorAll('[data-rank-date]').forEach(button=>button.onclick=()=>openRankCalendar(button));
  }
  function rankDateControl(type,edge,label) {
    const value=rankState[type][edge]||todayDate();
    return `<div class="rank-date-control"><span>${label}</span><div class="rank-date-picker"><button type="button" class="rank-date-trigger" data-rank-date="${type}" data-date-edge="${edge}" data-date-value="${value}" aria-label="${label}، ${displayDate(value)}" aria-haspopup="dialog" aria-expanded="false" aria-controls="rank-calendar-${type}-${edge}">${dashboardIcon('Calendar')}<b>${displayDate(value)}</b><i class="fas fa-chevron-down rank-date-caret" aria-hidden="true"></i></button></div></div>`;
  }
  function closeRankCalendar(restoreFocus=false) {
    if(!calendarSession)return;
    const {trigger,picker,menu,card}=calendarSession;
    calendarSession=null;
    menu.remove();picker.classList.remove('is-calendar-open');picker.onfocusout=null;
    card?.classList.remove('is-calendar-open');trigger.setAttribute('aria-expanded','false');
    if(restoreFocus&&trigger.isConnected)trigger.focus({preventScroll:true});
  }
  function openRankCalendar(trigger) {
    if(calendarSession?.trigger===trigger){closeRankCalendar(true);return;}
    closeRankCalendar();closeAllSelects();
    const picker=trigger.closest('.rank-date-picker'),card=trigger.closest('.traffic-rank-card');
    const menu=document.createElement('div');
    menu.id=trigger.getAttribute('aria-controls');menu.className='rank-calendar-menu';
    menu.setAttribute('role','dialog');menu.setAttribute('aria-label','انتخاب تاریخ شمسی');
    picker.appendChild(menu);picker.classList.add('is-calendar-open');card?.classList.add('is-calendar-open');
    trigger.setAttribute('aria-expanded','true');calendarSession={trigger,picker,menu,card};
    picker.onfocusout=e=>{if(e.relatedTarget&&!picker.contains(e.relatedTarget))closeRankCalendar();};
    const selected=trigger.dataset.dateValue,initial=persianParts(new Date(selected+'T12:00:00Z'));
    let year=initial.year,month=initial.month;
    const choose=iso=>{
      if(!trigger.isConnected)return;
      trigger.dataset.dateValue=iso;
      trigger.querySelector('b').textContent=displayDate(iso);
      trigger.setAttribute('aria-label',`${trigger.dataset.dateEdge==='start'?'از تاریخ':'تا تاریخ'}، ${displayDate(iso)}`);
      rankState[trigger.dataset.rankDate][trigger.dataset.dateEdge]=iso;
      closeRankCalendar(true);loadRank(trigger.dataset.rankDate);
    };
    const render=()=>{
      const today=todayDate();
      const cells=monthDays(year,month).map(day=>day
        ? `<button type="button" class="jalali-day${day.iso===selected?' is-selected':''}${day.iso===today?' is-today':''}" data-calendar-day="${day.iso}" aria-label="${displayDate(day.iso)}" aria-pressed="${day.iso===selected}">${faNumber(day.number)}</button>`
        : '<span aria-hidden="true"></span>');
      menu.innerHTML=`<div class="jalali-calendar"><div class="jalali-calendar-head"><button type="button" class="button small" data-calendar-prev aria-label="ماه قبل"><i class="fas fa-chevron-right" aria-hidden="true"></i></button><select data-calendar-month aria-label="ماه">${persianMonths.map((name,index)=>`<option value="${index+1}" ${index+1===month?'selected':''}>${name}</option>`).join('')}</select><select data-calendar-year aria-label="سال">${Array.from({length:201},(_,index)=>initial.year-100+index).map(value=>`<option value="${value}" ${value===year?'selected':''}>${faNumber(value)}</option>`).join('')}</select><button type="button" class="button small" data-calendar-next aria-label="ماه بعد"><i class="fas fa-chevron-left" aria-hidden="true"></i></button></div><div class="jalali-calendar-grid">${['ش','ی','د','س','چ','پ','ج'].map(name=>`<span class="jalali-weekday">${name}</span>`).join('')}${cells.join('')}</div><div class="jalali-calendar-footer"><button type="button" class="button small" data-calendar-today>امروز</button></div></div>`;
      menu.querySelector('[data-calendar-month]').onchange=e=>{month=Number(e.target.value);render();};
      menu.querySelector('[data-calendar-year]').onchange=e=>{year=Number(e.target.value);render();};
      const move=step=>{month+=step;if(month<1){month=12;year--;}if(month>12){month=1;year++;}year=Math.max(initial.year-100,Math.min(initial.year+100,year));render();};
      menu.querySelector('[data-calendar-prev]').onclick=()=>move(-1);
      menu.querySelector('[data-calendar-next]').onclick=()=>move(1);
      menu.querySelector('[data-calendar-today]').onclick=()=>choose(today);
      menu.querySelectorAll('[data-calendar-day]').forEach(button=>button.onclick=()=>choose(button.dataset.calendarDay));
      menu.querySelector('.jalali-calendar-grid').onkeydown=e=>{
        const days=[...menu.querySelectorAll('[data-calendar-day]')],index=days.indexOf(e.target);
        const steps={ArrowRight:-1,ArrowLeft:1,ArrowDown:7,ArrowUp:-7};
        if(index>=0&&e.key in steps){e.preventDefault();days[Math.max(0,Math.min(days.length-1,index+steps[e.key]))].focus({preventScroll:true});}
      };
      enhanceControls(menu);
      menu.querySelector('.jalali-day.is-selected, .jalali-day')?.focus({preventScroll:true});
    };
    hideRankTooltip();render();
  }
  const trafficGB = value => `${(Number(value||0)/1024**3).toFixed(2)} GB`;
  const entityTooltip=document.createElement('div');entityTooltip.className='custom-tooltip speedbox-entity-tooltip';entityTooltip.id='speedbox-entity-tooltip';entityTooltip.role='tooltip';entityTooltip.hidden=true;document.body.appendChild(entityTooltip);
  let entityTooltipTarget=null;
  function hideEntityTooltip(){entityTooltipTarget?.removeAttribute('aria-describedby');entityTooltipTarget=null;entityTooltip.hidden=true;}
  function showEntityTooltip(target){
    if(!target?.isConnected)return;
    hideEntityTooltip();entityTooltipTarget=target;target.setAttribute('aria-describedby',entityTooltip.id);
    entityTooltip.textContent=target.dataset.entityTooltip;entityTooltip.hidden=false;
    const r=target.getBoundingClientRect(),w=entityTooltip.offsetWidth,h=entityTooltip.offsetHeight;
    entityTooltip.style.left=Math.max(8,Math.min(innerWidth-w-8,r.left+r.width/2-w/2))+'px';
    entityTooltip.style.top=Math.max(8,Math.min(innerHeight-h-8,r.top>h+12?r.top-h-10:r.bottom+10))+'px';
  }
  function entityTooltipEvent(event){const target=event.target.closest?.('[data-entity-tooltip]');if(target&&root.contains(target))showEntityTooltip(target);else if(event.type==='click')hideEntityTooltip();}
  function leaveEntityTooltip(event){if(event.target.closest?.('[data-entity-tooltip]')&&!event.target.contains(event.relatedTarget))hideEntityTooltip();}
  root.addEventListener('pointerover',entityTooltipEvent);root.addEventListener('focusin',entityTooltipEvent);root.addEventListener('pointerout',leaveEntityTooltip);root.addEventListener('focusout',leaveEntityTooltip);document.addEventListener('click',entityTooltipEvent);
  window.addEventListener('scroll',hideEntityTooltip,true);window.addEventListener('resize',hideEntityTooltip);
  const rankTooltip=document.createElement('div');rankTooltip.className='custom-tooltip speedbox-rank-tooltip';rankTooltip.role='tooltip';rankTooltip.hidden=true;document.body.appendChild(rankTooltip);
  function hideRankTooltip(){rankTooltip.hidden=true;}
  function showRankTooltip(target,row,period) {
    rankTooltip.innerHTML=`<div><span>ترافیک فعلی</span><b dir="ltr">${trafficGB(row.value)}</b></div><div><span>ترافیک بازهٔ قبلی</span><b dir="ltr">${trafficGB(row.previousValue)}</b></div><div><span>تغییر مصرف</span><b class="${row.change>=0?'traffic-up':'traffic-down'}" dir="ltr">${row.change>=0?'+':''}${faDigits(row.change)}٪</b></div><div class="rank-tooltip-period">${displayDate(period.start)} — ${displayDate(period.end)}</div><span class="custom-tooltip-arrow"></span>`;
    rankTooltip.hidden=false;const rect=target.getBoundingClientRect(),width=rankTooltip.offsetWidth,height=rankTooltip.offsetHeight;
    rankTooltip.style.left=Math.max(8,Math.min(window.innerWidth-width-8,rect.left+rect.width/2-width/2))+'px';
    const above=rect.top>=height+14;rankTooltip.dataset.side=above?'top':'bottom';
    rankTooltip.style.top=Math.max(8,above?rect.top-height-10:rect.bottom+10)+'px';
    rankTooltip.querySelector('.custom-tooltip-arrow').style.left=Math.max(10,Math.min(width-10,rect.left+rect.width/2-parseFloat(rankTooltip.style.left)))+'px';
  }
  async function loadRank(type) {
    if(disposed||state.view!=='overview')return;
    const list=content.querySelector(`[data-rank-list="${type}"]`);if(!list)return;
    rankRequests[type]?.abort();
    const rank=rankState[type],query=new URLSearchParams({type,range:rank.range});
    if(rank.range==='custom'){
      rank.start=content.querySelector(`[data-rank-date="${type}"][data-date-edge="start"]`).dataset.dateValue;
      rank.end=content.querySelector(`[data-rank-date="${type}"][data-date-edge="end"]`).dataset.dateValue;
      if(!rank.start||!rank.end)return;
      if(rank.end<rank.start){list.innerHTML=empty('تاریخ پایان باید پس از تاریخ شروع باشد');return;}
      query.set('start_date',rank.start);query.set('end_date',rank.end);
    }
    const controller=new AbortController();rankRequests[type]=controller;
    try{
      const result=await api('/traffic-rank?'+query,{signal:controller.signal});
      if(disposed||state.view!=='overview'||!list.isConnected)return;
      rank.data=result.data;rank.period=result.period;hideRankTooltip();
      const maximum=Math.max(1,...rank.data.map(row=>Number(row.value)));
      list.innerHTML=rank.data.length?rank.data.map((row,index)=>`<div class="rank-row" tabindex="0" data-rank-index="${index}"><div class="rank-row-top"><span class="rank-identity"><b class="rank-name" title="${escape(row.name)}" dir="auto">${escape(row.name)}</b>${type==='user'?serviceBadge(row.service_type):''}</span><span class="rank-change ${row.change>=0?'traffic-up':'traffic-down'}" dir="ltr">${dashboardIcon(row.change>=0?'ArrowUp':'ArrowDown')}${faDigits(Math.abs(row.change))}٪</span></div><div class="rank-row-bottom"><div class="rank-bar"><span style="width:${Math.min(100,Number(row.value)/maximum*100)}%"></span></div><span class="rank-traffic" dir="ltr">${trafficGB(row.value)}</span></div></div>`).join(''):empty('مصرفی ثبت نشده است');
      list.querySelectorAll('[data-rank-index]').forEach(item=>{
        const show=()=>showRankTooltip(item,rank.data[Number(item.dataset.rankIndex)],rank.period);
        item.onmouseenter=show;item.onfocus=show;item.onmouseleave=hideRankTooltip;item.onblur=hideRankTooltip;
      });
    }catch(error){if(error.name==='AbortError'||disposed)return;list.innerHTML=empty('دریافت رتبه‌بندی ناموفق بود');toast(error.message,'error');}
  }
  function queueMetric(label,value,extra='',action='') {
    return `<${action?'button':'div'} class="queue-metric" ${action?`type="button" data-queue-action="${action}"`:''}><span>${label}</span><b>${value===null||value===undefined?'—':escape(faDigits(value))}</b>${extra}</${action?'button':'div'}>`;
  }
  function queueDisplayName(name){return ({default:'صف عمومی',deployments:'عملیات سرورها'})[name]||name||'—';}
  function queueLanes(data,selectedNames){
    const workload=Array.isArray(data.workload)?data.workload:[],active=Array.isArray(data.active_queues)?data.active_queues:[];
    const names=selectedNames||[...new Set(['default','deployments',...workload.map(queue=>queue.name).filter(Boolean)])];
    return `<section class="queue-lanes" aria-label="صف‌های پردازش">${names.map(name=>{
      const queue=workload.find(item=>item.name===name),inline=data.status==='inline',listening=inline||(data.status==='running'&&active.includes(name));
      const count=value=>value===null||value===undefined?'—':number(value);
      return `<div class="queue-lane" data-queue-name="${escape(name)}"><div class="queue-lane-heading"><div class="queue-lane-identity"><span class="queue-lane-icon" aria-hidden="true">${dashboardIcon(name==='deployments'?'Server':'Layers')}</span><div><b>${escape(queueDisplayName(name))}</b><code dir="ltr">${escape(name)}</code></div></div><span class="queue-lane-status badge ${inline||listening?'online':'not_seen'} ${listening?'is-listening':''}">${inline?'اجرای مستقیم':listening?'فعال':'مشاهده نشده'}</span></div><div class="queue-lane-counts"><span>منتظر <bdi>${count(queue?.pending)}</bdi></span><span>در حال اجرا <bdi>${count(queue?.running)}</bdi></span><span>زمان‌بندی‌شده <bdi>${count(queue?.delayed)}</bdi></span></div></div>`;
    }).join('')}</section>`;
  }
  function renderQueue(data){
    const statusCard=scope.getElementById('queueStatusCard'),detailsCard=scope.getElementById('jobDetailsCard');
    if(!statusCard||!detailsCard)return;
      const completed=Number(data.recentJobs||0),pending=(data.workload||[]).reduce((total,queue)=>total+Number(queue.pending||0)+Number(queue.running||0),0);
      const recentProgress=`<span class="queue-mini-progress"><i style="width:${completed/(completed+pending||1)*100}%"></i></span>`;
      const minuteProgress=`<span class="queue-mini-progress"><i style="width:${Math.min(100,Number(data.jobsPerMinute||0)/Math.max(1,Number(data.peakJobsPerMinute||0))*100)}%"></i></span>`;
      const healthy=['running','inline'].includes(data.status),statusText={running:'فعال',inline:'اجرای مستقیم',not_seen:'مشاهده نشده'}[data.status]||'نامشخص';
      statusCard.innerHTML=`<div class="panel-head"><h2 class="dashboard-card-title">${dashboardIcon('Timer')}<span>وضعیت صف</span></h2></div><div class="queue-running"><span class="queue-run-status ${healthy?'is-running':'is-stopped'}">${dashboardIcon(healthy?'CircleCheck':'CircleAlert')} پردازش صف</span>${badge(healthy?'online':'not_seen',statusText)}<div>زمان انتظار <b class="queue-duration" dir="rtl">${data.wait===null?'—':`<bdi>${number(data.wait)}</bdi><span>ثانیه</span>`}</b></div></div><div class="queue-metrics">${queueMetric('کارهای اخیر (۱ ساعت)',data.recentJobs,recentProgress,'recent')}${queueMetric('کارها در دقیقه',data.jobsPerMinute,minuteProgress)}</div>`;
      const generalNames=[...new Set(['default',...(data.workload||[]).map(queue=>queue.name).filter(name=>name&&name!=='deployments')])];
      statusCard.insertAdjacentHTML('beforeend',queueLanes(data,generalNames));
      detailsCard.innerHTML=`<div class="panel-head"><h2 class="dashboard-card-title">${dashboardIcon('Cpu')}<span>جزئیات کارها</span></h2></div><div class="queue-metrics">${queueMetric('کارهای ناموفق (۷ روز)',data.failedJobs,`<span class="queue-metric-meta">${dashboardIcon('Eye')}</span>`,'failed')}${queueMetric('طولانی‌ترین اجرای صف',data.queueWithMaxRuntime?faDigits(data.queueWithMaxRuntime.runtime)+' ثانیه':'—',`<span class="queue-metric-meta" dir="ltr">${escape(queueDisplayName(data.queueWithMaxRuntime?.name))}</span>`)}</div><div class="queue-processes"><span>پردازش‌های فعال</span><b>${number(data.processes)}</b></div>`;
      detailsCard.insertAdjacentHTML('beforeend',queueLanes(data,['deployments']));
  }
  async function loadQueue() {
    if(disposed||state.view!=='overview')return;
    const statusCard=scope.getElementById('queueStatusCard'),detailsCard=scope.getElementById('jobDetailsCard');if(!statusCard)return;
    try{
      const {data}=await api('/queue');if(disposed||state.view!=='overview'||!statusCard.isConnected)return;state.queue=data;
      renderQueue(data);
      statusCard.querySelector('[data-queue-action=recent]').onclick=()=>showQueueJobs(data.recent,'کارهای اخیر');
      detailsCard.querySelector('[data-queue-action=failed]').onclick=async()=>{try{const result=await api('/queue/failed-jobs');showQueueJobs(result.data,'کارهای ناموفق')}catch(error){if(error.name!=='AbortError')toast(error.message,'error')}};
    }catch(error){if(error.name==='AbortError'||disposed)return;statusCard.innerHTML=empty('دریافت وضعیت صف ناموفق بود');detailsCard.innerHTML='';toast(error.message,'error');}
  }
  const jobName = name => String(name||'عملیات صف').split('\\').at(-1);
  const jobDate = value => {
    if(!value)return '—';
    let timestamp=String(value).replace(' ','T');
    if(!/(Z|[+-]\d{2}:?\d{2})$/.test(timestamp))timestamp+='+03:30';
    const date=new Date(timestamp);
    return Number.isNaN(date.getTime())?'—':'\u2066'+date.toLocaleDateString('fa-IR-u-ca-persian',{timeZone:'Asia/Tehran'})+' — '+date.toLocaleTimeString('fa-IR',{timeZone:'Asia/Tehran',hour:'2-digit',minute:'2-digit',hour12:false})+'\u2069';
  };
  function showQueueJobs(jobs,title) {
    openModal(title,jobs.length?`<div class="queue-job-list">${jobs.map((job,index)=>`<button type="button" class="queue-job" data-job-detail="${index}"><span><b dir="ltr">${escape(jobName(job.name))}</b><small>${jobDate(job.finished_at||job.started_at)}</small></span>${badge(job.status)}</button>`).join('')}</div>`:empty('کاری ثبت نشده است'));
    scope.querySelectorAll('[data-job-detail]').forEach(button=>button.onclick=()=>{
      const job=jobs[Number(button.dataset.jobDetail)];
      const fields=[['شناسه',job.job_id],['کار',jobName(job.name)],['صف',queueDisplayName(job.queue)],['وضعیت',statusLabel(job.status)],['تعداد تلاش',job.attempts==null?'—':number(job.attempts)],['مدت اجرا',job.duration==null?'—':faDigits(job.duration)+' ثانیه'],['شروع',jobDate(job.started_at)],['پایان',jobDate(job.finished_at)]];
      openModal('جزئیات کار',`<div class="job-detail-grid">${fields.map(([label,value])=>`<div><span>${label}</span><b dir="${label==='مدت اجرا'?'rtl':'auto'}">${escape(value??'—')}</b></div>`).join('')}${job.exception_class?`<div class="job-error-detail"><span>نوع خطا</span><b dir="ltr">${escape(job.exception_class)}</b></div>`:''}</div>`,{kind:'job'});
    });
  }
  function dashboardPoll() {
    later(async()=>{
      if(state.view==='overview'&&modalBackdrop.hidden&&!calendarSession)await Promise.all([loadRank('node'),loadRank('user'),loadQueue()]);
      if(!disposed)dashboardPoll();
    },30000);
  }
  dashboardPoll();
  window.addEventListener('scroll',hideRankTooltip,true);
  window.addEventListener('resize',hideRankTooltip);

  function stat(label,value,icon,view){const tag=view?'a':'article';return `<${tag} class="stat-card stat-icon-${icon}${view?' stat-link':''}"${view?` href="/admin/infrastructure/${view}" data-stat-go="${view}"`:''}><div class="stat-label"><i class="fas fa-${icon}" aria-hidden="true"></i> ${escape(label)}</div><div class="stat-value">${escape(faDigits(value))}</div></${tag}>`}
  function serverReport(server){
    const m = server.machine;
    const seen = Number(m?.last_seen_at);
    const reported = Number.isFinite(seen) && seen > 0;
    const online = m?.online ?? server.connection_status === 'online';
    return {status:!reported ? 'not_seen' : online ? 'online' : 'offline', last:reported ? timeAgo(seen) : '—'};
  }
  function serverStatusCards(){
    const machines = new Map(state.machines.map(m => [String(m.id), m]));
    const rows = state.servers.map(server => {
      const id = String(server.machine_id ?? server.machine?.id);
      const machine = machines.get(id) ?? server.machine;
      machines.delete(id);
      return {...server, machine};
    });
    for(const machine of machines.values()) rows.push({name:machine.name, machine});
    return rows.slice(0,5).map(machineCard).join('') || empty('سروری ثبت نشده است');
  }
  function machineCard(server){
    const {status,last} = serverReport(server);
    const raw = server.machine?.load_status?.cpu;
    const cpu = status === 'online' && (typeof raw === 'number' || (typeof raw === 'string' && raw.trim()))
      && Number.isFinite(Number(raw)) && Number(raw) >= 0 ? Number(raw) : null;
    return `<div class="machine-item"><div class="machine-top"><div class="entity"><span class="entity-icon"><i class="fas fa-server" aria-hidden="true"></i></span><div><b>${escape(server.name)}</b><small>تعداد نودهای متصل: <bdi dir="ltr">${Number(server.machine?.nodes_count || 0).toLocaleString('fa-IR')}</bdi></small></div></div>${badge(status)}</div>
      <div class="machine-meta"><span>پردازنده<b dir="ltr">${cpu === null ? '—' : cpu.toFixed(1)+'%'}</b></span><span>آخرین اتصال<b>${last}</b></span></div>
      <div class="meter"><span style="width:${Math.min(100,cpu ?? 0)}%"></span></div></div>`;
  }

  function cancelServerRefresh(){if(serverPollTimer!==null){clearTimeout(serverPollTimer);timers.delete(serverPollTimer);serverPollTimer=null;}}
  function scheduleServerRefresh(){
    cancelServerRefresh();
    if(state.view!=='servers')return;
    const pending=state.servers.some(s=>['queued','running'].includes(s.deployments?.[0]?.status));
    serverPollTimer=later(async()=>{
      serverPollTimer=null;
      if(state.view!=='servers')return;
      if(savingCount){scheduleServerRefresh();return;}
      try{await loadServers(true);}catch(e){if(e.name!=='AbortError'&&state.view==='servers')scheduleServerRefresh();}
    },pending?4000:10000);
  }
  async function loadServers(background=false){
    cancelServerRefresh();
    const version=++serverFetchVersion;
    if(!background||!scope.getElementById('serverSearch')){
      const query=scope.getElementById('serverSearch')?.value||'';
      content.innerHTML=`<div class="toolbar entity-toolbar"><button class="button primary" id="addServer"><i class="fas fa-plus" aria-hidden="true"></i> افزودن سرور</button><input class="search" id="serverSearch" placeholder="جستجو"></div><article class="panel-card entity-list-shell"></article>`;
      scope.getElementById('serverSearch').value=query;
      bindServers();
      content.querySelector('.panel-card').innerHTML=loadingTable(['سرور','وضعیت','نودهای متصل','منابع','آخرین عملیات','عملیات'],'servers');
    }
    const data=await api('/servers');
    if(version!==serverFetchVersion||state.view!=='servers')return;
    state.servers=data.data;
    renderServerRows();
    scheduleServerRefresh();
  }
  function deploymentProgress(deployment){
    const value=Number(deployment.progress);
    const progress=Number.isFinite(value)?Math.max(0,Math.min(100,value)):0;
    const label=new Intl.NumberFormat('en-US',{style:'percent',maximumFractionDigits:0}).format(progress/100);
    return `<div class="deployment-progress ${escape(deployment.status)}"><small class="progress-value" dir="ltr">${label}</small><div class="progress" role="progressbar" aria-label="پیشرفت عملیات" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${progress}"><span style="width:${progress}%"></span></div></div>`;
  }
  function operationStatus(operation) {
    return operation ? badge(operation.status) + deploymentProgress(operation) : '';
  }
  function serverLoad(machine){
    const load=machine?.load_status;if(!load)return '<span class="resource-unseen">بدون گزارش منابع</span>';
    const memory=Number(load.mem?.total??load.mem_total??0),disk=Number(load.disk?.total??load.disk_total??0),memUsed=Number(load.mem?.used??load.mem_used??0),diskUsed=Number(load.disk?.used??load.disk_used??0);
    const metrics=[['microchip','CPU',Number(load.cpu||0),`${Number(load.cpu||0).toFixed(1)}%`],['memory','حافظه',memory?memUsed/memory*100:0,`${bytes(memUsed)} / ${bytes(memory)}`],['hdd','دیسک',disk?diskUsed/disk*100:0,`${bytes(diskUsed)} / ${bytes(disk)}`]];
    return `<div class="server-resources">${metrics.map(([icon,label,percent,value])=>{const n=Math.max(0,Math.min(100,Number.isFinite(percent)?percent:0));return `<div class="resource-row"><span class="resource-label"><i class="fas fa-${icon}" aria-hidden="true"></i> ${label}</span><span class="resource-value" dir="ltr">${escape(value)}</span><div class="resource-meter ${n>=90?'high':n>=70?'medium':''}" role="progressbar" aria-label="${label}" aria-valuenow="${n.toFixed(1)}" aria-valuemin="0" aria-valuemax="100"><i style="width:${n}%"></i></div></div>`;}).join('')}</div>`;
  }
  // One set of controls: table on desktop, labeled cards on mobile.
  function recentServerCards(list) {
    if (!list.length) return empty('سروری ثبت نشده است');
    return `<div class="recent-server-list">${list.map(server => {
      const {status,last} = serverReport(server);
      return `<article class="recent-server-item"><header><div class="recent-server-name"><b>${escape(server.name)}</b><small dir="ltr">${escape(server.host)}</small></div>${badge(status)}</header><footer><span>نودهای متصل: <b dir="ltr">${Number(server.machine?.nodes_count || 0).toLocaleString('fa-IR')}</b></span><small>${last}</small></footer></article>`;
    }).join('')}</div>`;
  }
  function entityCardLayout(markup, kind) {
    if (!mobileMedia.matches) {
      const desktop = document.createElement('template');
      desktop.innerHTML = markup;
      const table = desktop.content.querySelector('table');
      if (!table) return markup;
      table.classList.add('billing-table', 'panel-managed-table');
      table.setAttribute('dir', 'ltr');
      table.parentElement.classList.add('table-scroll-rtl');
      // Match representative tables: LTR cells inside an RTL scroll viewport.
      // Reversing the DOM preserves the existing physical column positions.
      for (const row of table.rows) {
        const cells = [...row.cells];
        cells.forEach((cell, index) => cell.dataset.panelCol = index);
        row.replaceChildren(...cells.reverse());
      }
      return desktop.innerHTML;
    }
    const template = document.createElement('template');
    template.innerHTML = markup;
    const message = template.content.querySelector('.entity-loading-cell .infra-table-feedback');
    if (message && ['nodes','wireguard','anyconnect','openvpn','ipsec','outline','smartdns'].includes(kind)) {
      message.classList.add('entity-mobile-card');
      return message.outerHTML;
    }
    const table = template.content.querySelector('table');
    if (!table) return markup;
    const labels = [...table.querySelectorAll('thead th')].map(cell => cell.textContent.trim());
    const cards = document.createElement('div');
    cards.className = 'entity-card-list';
    cards.dataset.mobileLayout = kind;
    const titleIndex = kind === 'nodes' ? 2 : 0;
    const wideFields = {servers: [3, 4], nodes: [], plans: [5], anyconnect: [5], openvpn: [5]};
    table.querySelectorAll('tbody tr').forEach(row => {
      const card = document.createElement('article');
      card.className = 'entity-mobile-card';
      for (const attribute of row.attributes) card.setAttribute(attribute.name, attribute.value);
      const body = document.createElement('div');
      body.className = 'entity-card-body';
      let footer = null;
      let nodeOrder = null, nodeNumber = null;
      [...row.cells].forEach((cell, index) => {
        if (kind === 'nodes' && !cell.classList.contains('entity-loading-cell') && (index === 0 || index === 1)) {
          const element = document.createElement('div');
          element.className = index === 0 ? 'entity-card-order' : 'entity-card-meta';
          while (cell.firstChild) element.appendChild(cell.firstChild);
          if (index === 0) nodeOrder = element; else nodeNumber = element;
          return;
        }
        const actions = cell.querySelector('.actions');
        if (actions) {
          footer = document.createElement('footer');
          footer.className = 'entity-card-actions';
          footer.appendChild(actions);
          return;
        }
        const title = index === titleIndex && !cell.classList.contains('entity-loading-cell');
        const field = document.createElement(title ? 'header' : 'div');
        field.className = title ? 'entity-card-heading' : 'entity-card-field';
        if ((wideFields[kind] || []).includes(index) || cell.colSpan > 1) field.classList.add('entity-card-field--wide');
        if (cell.classList.contains('entity-loading-cell')) field.classList.add('entity-card-loading');
        if (!title && cell.colSpan === 1) {
          const label = document.createElement('small');
          label.className = 'entity-card-label';
          label.textContent = labels[index] || '';
          field.appendChild(label);
        }
        while (cell.firstChild) field.appendChild(cell.firstChild);
        if (title) card.prepend(field); else body.appendChild(field);
      });
      if (kind === 'nodes' && nodeNumber) {
        const heading = card.querySelector('.entity-card-heading');
        heading.classList.add('entity-card-heading--node');
        const identity = document.createElement('div');
        identity.className = 'entity-card-node-identity';
        while (heading.firstChild) identity.appendChild(heading.firstChild);
        const tools = document.createElement('div');
        tools.className = 'entity-card-node-tools';
        tools.appendChild(nodeNumber);
        if (nodeOrder) tools.appendChild(nodeOrder);
        heading.append(identity, tools);
      }
      card.appendChild(body);
      if (footer) card.appendChild(footer);
      cards.appendChild(card);
    });
    return cards.outerHTML;
  }
  function serverTable(list,actions=true){
    if(!list.length)return window.SpeedboxVpnManagement.feedback();
    const markup = `<div class="table-wrap"><table><thead><tr><th>سرور</th><th>وضعیت</th><th>نودهای متصل</th><th>منابع</th><th>آخرین عملیات</th>${actions?'<th>عملیات</th>':''}</tr></thead><tbody>${list.map(s=>{
      const d=s.deployments?.[0],busy=['queued','running'].includes(d?.status)||s.status==='removing';
      const connection=s.connection_status||'not_seen';
      return `<tr data-server-row="${s.id}"><td><div class="entity server-identity"><div><b>${escape(s.name)}</b><small>${escape(s.ssh_user)}@${escape(s.host)}:${s.ssh_port}</small></div></div></td><td>${badge(connection,({inactive:'غیرفعال',not_seen:'هنوز متصل نشده'})[connection])}${busy?`<small class="server-operation-label">${s.status==='removing'?'در حال حذف':statusLabel(d?.status)}</small>`:''}<small class="server-last-seen">${timeAgo(s.machine?.last_seen_at)}</small></td><td><span class="server-node-count" dir="ltr">${Number(s.machine?.nodes_count||0).toLocaleString('fa-IR')}</span><small class="server-system">${escape(s.operating_system||'—')} ${escape(s.architecture||'')}</small></td><td>${serverLoad(s.machine)}</td><td class="server-operation-progress">${d?operationStatus(d):'—'}</td>${actions?`<td><div class="actions"><button class="button entity-install" data-server-action="install" data-id="${s.id}" ${busy?'disabled':''} title="${s.status==='draft'?'نصب سرویس مدیریت نود':'نصب دوباره فایل‌ها و سرویس مدیریت نود و تنظیم مجدد اتصال به پنل'}">${s.status==='draft'?'نصب':'نصب مجدد'}</button><button class="button entity-restart" data-server-action="restart" data-id="${s.id}" ${busy?'disabled':''} title="راه‌اندازی مجدد هسته‌های نود؛ بدون ریبوت ماشین">راه‌اندازی مجدد هسته‌ها</button><button class="button entity-report" data-server-log="${s.id}">گزارش</button><button class="button entity-edit" data-server-edit="${s.id}" ${busy?'disabled':''}>ویرایش</button><button class="button entity-delete" data-server-delete="${s.id}" ${busy?'disabled':''}>حذف</button></div></td>`:''}</tr>`;
    }).join('')}</tbody></table></div>`;
    return actions ? entityCardLayout(markup, 'servers') : markup;
  }
  function deleteServer(id){
    const server=state.servers.find(s=>s.id==id);if(!server)return;
    const watch={closed:false};
    const options={kind:'server-delete',onClose:()=>{watch.closed=true;}};
    openModal('حذف سرور',`<p class="server-delete-description">سرور «${escape(server.name)}» حذف شود؟ پاک‌سازی امتحان می‌شود؛ عدم دسترسی مانع حذف از پنل نمی‌شود.</p><div class="form-actions"><button type="button" class="button server-delete-confirm" data-confirm-server-delete>حذف</button><button type="button" class="button cancel" data-close>انصراف</button></div>`,options);
    scope.querySelector('[data-confirm-server-delete]').onclick=async()=>{
      try{
        const r=await api(`/servers/${id}`,{method:'DELETE',body:'{}'});
        if(watch.closed)return;
        if(!r.data?.id){openModal('نتیجهٔ حذف',`<p>${escape(r.message)}</p>`,options);await loadServers(true);return;}
        openModal('حذف سرور','<p dir="rtl">در حال حذف سرور ...</p>',options);
        const poll=async()=>{
          if(watch.closed||disposed)return;
          try{
            const {data}=await api(`/server-removals/${r.data.id}`);
            if(watch.closed||disposed)return;
            if(['succeeded','failed'].includes(data.status)){
              openModal('نتیجهٔ حذف',`<p>${escape(data.message)}</p>`,options);
              if(state.view==='servers')await loadServers(true);return;
            }
          }catch(e){if(e.name==='AbortError')return;}
          later(poll,2000);
        };poll();
      }catch(e){if(e.name!=='AbortError')toast(e.message,'error');}
    };
  }
  function bindServers(){
    scope.getElementById('addServer').onclick=()=>serverForm();
    scope.getElementById('serverSearch').oninput=renderServerRows;
  }
  function renderServerRows(){
    const q=(scope.getElementById('serverSearch')?.value||'').toLowerCase();
    const list=state.servers.filter(s=>`${s.name} ${s.host}`.toLowerCase().includes(q));
    updateEntityList(serverTable(list,true));
    bindServerRows();
  }
  function bindServerRows(){
    content.querySelectorAll('[data-server-action]').forEach(b=>b.onclick=()=>runDeployment(b.dataset.id,b.dataset.serverAction));
    content.querySelectorAll('[data-server-edit]').forEach(b=>b.onclick=()=>serverForm(state.servers.find(x=>x.id==b.dataset.serverEdit)));
    content.querySelectorAll('[data-server-log]').forEach(b=>b.onclick=()=>showDeployments(b.dataset.serverLog));
    content.querySelectorAll('[data-server-delete]').forEach(b=>b.onclick=()=>deleteServer(b.dataset.serverDelete));
  }
  function serverForm(server=null){
    openModal(server?'ویرایش سرور':'افزودن سرور',`<form id="serverForm"><div class="form-grid">
      ${field('name','نام سرور',server?.name||'',true)}${field('host','IP یا دامنه',server?.host||'',true,'text','ltr')}
      ${field('ssh_port','پورت SSH',server?.ssh_port||22,true,'number','ltr')}${field('ssh_user','کاربر SSH',server?.ssh_user||'root',true,'text','ltr')}
      <div class="field"><label>روش ورود</label><select name="auth_type" id="authType"><option value="password" ${server?.auth_type!=='key'?'selected':''}>رمز عبور</option><option value="key" ${server?.auth_type==='key'?'selected':''}>کلید خصوصی</option></select></div>
      <div class="field" id="passwordField"><label>رمز عبور</label><input name="password" type="password" autocomplete="new-password" placeholder="${server?'بدون تغییر':'رمز SSH'}"></div>
      <div class="field full" id="keyField"><label>کلید خصوصی SSH</label><textarea class="infra-private" spellcheck="false" name="private_key" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----"></textarea></div>
      ${field('private_key_passphrase','رمز کلید خصوصی (اختیاری)','',false,'password')}
      ${field('host_fingerprint','اثر انگشت SSH (اختیاری)',server?.host_fingerprint||'',false,'text','ltr')}
    </div><div class="form-actions"><button class="button primary">${server?'ذخیره تغییرات':'ذخیره و نصب خودکار'}</button><button type="button" class="button secondary" data-close>انصراف</button></div></form>`,{kind:'server'});
    const inputs = scope.getElementById('serverForm').elements;
    if (server) {
      const field = server.auth_type === 'key' ? 'private_key' : 'password';
      window.SpeedboxCopy.secret(inputs[field], 'server', server.id, field, toast);
      if (server.has_passphrase) window.SpeedboxCopy.secret(inputs.private_key_passphrase, 'server', server.id, 'private_key_passphrase', toast);
    }
    const toggle=()=>{const key=scope.getElementById('authType').value==='key';inputs.private_key_passphrase.closest('.field').style.display=key?'grid':'none';scope.getElementById('keyField').style.display=key?'grid':'none';scope.getElementById('passwordField').style.display=key?'none':'grid'}; scope.getElementById('authType').onchange=toggle;toggle();
    scope.querySelector('[data-close]').onclick=closeModal;
    scope.getElementById('serverForm').onsubmit=async e=>{e.preventDefault();const body=Object.fromEntries(new FormData(e.target));try{const r=await api(server?`/servers/${server.id}`:'/servers',{method:server?'PUT':'POST',body:JSON.stringify(body)});toast(r.message);closeModal();await loadServers(true);}catch(err){toast(err.message,'error')}};
  }
  async function runDeployment(id,action){try{const r=await api(`/servers/${id}/deploy`,{method:'POST',body:JSON.stringify({action,kernel:'singbox'})});toast(r.message);await loadServers(true);}catch(e){toast(e.message,'error')}}
  const deploymentActionLabel=action=>({sync_nodes:'اعمال تنظیمات نود',install:'نصب',upgrade:'ارتقا',repair:'نصب مجدد',restart:'راه‌اندازی مجدد هسته‌ها',check:'بررسی وضعیت',uninstall:'حذف کامل سرویس مدیریت نود',enable:'فعال‌سازی',disable:'غیرفعال‌سازی',sync:'همگام‌سازی',transfer:'انتقال سرویس',delete:'حذف',previous:'آخرین خطای ثبت‌شده',warp_prepare:'آماده‌سازی WARP',warp_test:'تست اتصال WARP'}[action]||action);
  // Persian reports always start with the clock on the right, then the message.
  // Keep technical runs in logical LTR order without inserting bidi marks into copied logs.
  const logClock = /^([ \t]*\[?[0-9۰-۹٠-٩]{1,2}:[0-9۰-۹٠-٩]{2}(?::[0-9۰-۹٠-٩]{2}(?:[.,][0-9۰-۹٠-٩]+)?)?\]?)([ \t]+|$)/;
  const hasPersianText = /[\u0620-\u063F\u0641-\u064A\u066E-\u06D3\u06FA-\u06FF]/;
  const technicalRun = /\[[0-9a-fA-F:.]+\](?::[0-9]+)?|[A-Za-z0-9۰-۹٠-٩+\/#@_-][A-Za-z0-9۰-۹٠-٩_@.:+\/%#?&=~٫٬٪-]*(?:[ \t]+[A-Za-z0-9۰-۹٠-٩+\/#@_-][A-Za-z0-9۰-۹٠-٩_@.:+\/%#?&=~٫٬٪-]*)*/g;
  function isolateLogText(message, text) {
    let offset = 0;
    for (const match of text.matchAll(technicalRun)) {
      let token = match[0];
      while (/[.:?]$/.test(token)) token = token.slice(0, -1);
      if (!token) continue;
      const run = document.createElement('bdi');
      run.dir = 'ltr';
      run.textContent = token;
      message.append(text.slice(offset, match.index), run);
      offset = match.index + token.length;
    }
    message.append(text.slice(offset));
  }
  function renderLog(log, text) {
    const fragment = document.createDocumentFragment();
    const lines = text.split(/\r?\n/);
    for (const [index, line] of lines.entries()) {
      if (index) fragment.append('\n');
      const clock = line.match(logClock);
      const body = clock ? line.slice(clock[0].length) : line;
      const rtl = hasPersianText.test(body);
      const row = document.createElement('span');
      row.className = 'log-line';
      row.dir = clock || rtl ? 'rtl' : 'ltr';
      if (clock) {
        const time = document.createElement('bdi');
        time.dir = 'ltr';
        time.className = 'log-clock';
        time.textContent = clock[1];
        row.append(time, clock[2]);
      }
      const message = document.createElement('bdi');
      message.dir = rtl ? 'rtl' : 'ltr';
      message.className = 'log-message';
      if (rtl) isolateLogText(message, body);
      else message.textContent = body;
      row.append(message);
      fragment.append(row);
    }
    log.classList.add('formatted-log');
    log.replaceChildren(fragment);
  }
  async function showDeployments(id, service){
    const path = service ? `/${service}/${id}/operations` : `/servers/${id}/deployments`;
    openModal('گزارش عملیات', '<div data-deployment-log aria-live="polite">'+loading()+'</div>');
    const revision=modalRevision, target=scope.querySelector('[data-deployment-log]');
    let hasSnapshot=false;
    const renderedLogs = new WeakMap();
    const active=()=>!disposed&&!modalBackdrop.hidden&&revision===modalRevision&&target.isConnected;
    const poll=async()=>{
      if(!active())return;
      try{
        const initial=!hasSnapshot;
        const {data}=await api(`${path}${initial?'':'?latest=1'}`);
        if(!active())return;
        hasSnapshot=true;target.removeAttribute('data-error');
        if(!data.length)target.innerHTML=empty('گزارشی وجود ندارد');
        for(const d of data){
          let row=target.querySelector(`[data-deployment-id="${Number(d.id)}"]`);
          if(!row){
            if(!target.querySelector('[data-deployment-id]'))target.replaceChildren();
            row=document.createElement('div');row.className='machine-item';row.dataset.deploymentId=Number(d.id);
            row.innerHTML='<div data-deployment-summary></div><pre class="log-box" dir="rtl" tabindex="0" aria-label="گزارش عملیات"></pre>';if(initial)target.appendChild(row);else target.prepend(row);
          }
          row.querySelector('[data-deployment-summary]').innerHTML=`<div class="machine-top"><b dir="rtl"><bdi>${escape(deploymentActionLabel(d.action))}</bdi> · <bdi dir="ltr">${jobDate(d.created_at)}</bdi></b>${badge(d.status)}</div>${deploymentProgress(d)}`;
          const log=row.querySelector('pre'),follow=log.scrollHeight-log.clientHeight-log.scrollTop<24;
          const checks=(d.dns_checks??[]).map(check=>`DNS ${check.domain} — ${check.ready?'روی مقصد تأیید شد':'هنوز روی مقصد تأیید نشده'}`);
          const text=[d.log||'بدون گزارش',...checks].join('\n');
          if (renderedLogs.get(log) === text) continue;
          renderLog(log, text);
          renderedLogs.set(log, text);
          if (follow) log.scrollTop=log.scrollHeight;
        }
        if(initial)for(const row of target.querySelectorAll('[data-deployment-id]'))if(!data.some(d=>Number(d.id)===Number(row.dataset.deploymentId)))row.remove();
        if(data.some(d=>['queued','running'].includes(d.status)))later(poll,1500);
        else if(data.some(d=>d.dns_checks?.some(check=>!check.ready)))later(poll,10000);
      }catch(error){
        if(!active()||error.name==='AbortError')return;
        target.dataset.error='دریافت گزارش قطع شد؛ تلاش مجدد…';later(poll,3000);
      }
    };
    await poll();
  }

  const nodeHeaders = ['ترتیب','شماره نود','نود','نمایش','کاربران آنلاین','سرور مقصد','هسته','پورت','ترافیک مصرفی','عملیات'];
  let nodeListState = 'loading';
  function cancelNodeRefresh(){if(nodePollTimer!==null){clearTimeout(nodePollTimer);timers.delete(nodePollTimer);nodePollTimer=null;}}
  function scheduleNodeRefresh(){
    cancelNodeRefresh();if(state.view!=='nodes')return;
    nodePollTimer=later(async()=>{nodePollTimer=null;if(state.view!=='nodes')return;if(savingCount||nodeOrderSaving||draggingNode!==null){scheduleNodeRefresh();return;}try{await loadNodes(true);}catch(e){if(e.name!=='AbortError'&&state.view==='nodes')scheduleNodeRefresh();}},5000);
  }
  async function loadNodes(background=false){
    if(background && nodeOrderSaving)return;
    cancelNodeRefresh();const version=++nodeFetchVersion;
    if(!background||!scope.getElementById('nodeSearch')){
      const query=scope.getElementById('nodeSearch')?.value||'';
      content.innerHTML=`<div class="toolbar entity-toolbar"><button class="button primary" id="addNode"><i class="fas fa-plus" aria-hidden="true"></i> ساخت نود</button><input class="search" id="nodeSearch" placeholder="جستجو"></div><article class="panel-card entity-list-shell"></article>`;
      nodeListState='loading';
      scope.getElementById('nodeSearch').value=query;
      scope.getElementById('addNode').disabled=true;
      scope.getElementById('addNode').onclick=()=>nodeForm();scope.getElementById('nodeSearch').oninput=renderNodeRows;
      renderNodeRows();
    }
    const full = !background || nodeListState !== 'ready';
    let results;
    try {
      results = full ? await Promise.all([api('/nodes'),api('/machines'),api('/groups'),api('/routes')]) : [await api('/nodes')];
    } catch (error) {
      if(error.name === 'AbortError' || version !== nodeFetchVersion || state.view !== 'nodes' || disposed) return;
      if(full){ nodeListState='error'; renderNodeRows(); }
      scheduleNodeRefresh();
      return;
    }
    if(version!==nodeFetchVersion||state.view!=='nodes')return;
    state.nodes=results[0].data;state.kernelCapabilities=results[0].meta?.kernel_capabilities;
    nodeEditorDispose?.refreshOperatorStatus?.();
    nodeListState='ready';
    if(full){state.machines=results[1].data;state.groups=results[2].data;state.routes=results[3].data;scope.getElementById('addNode').disabled=false;}
    if(draggingNode===null){hideEntityTooltip();renderNodeRows();}scheduleNodeRefresh();
  }
  function nodeTraffic(node){
    const usage=node.traffic_usage||{total:Number(node.u||0)+Number(node.d||0),limit:Number(node.transfer_enable||0)};
    const used=Number(usage.total||0),limit=Number(usage.limit||0);
    const percent=limit>0?Math.max(0,used/limit*100):0;
    const title=`مصرف: ${bytes(used)}${limit>0?` / سقف: ${bytes(limit)} / ${percent.toFixed(1)}%`:''}${usage.shared?` / مصرف مشترک با نود ${usage.source_name}`:''}`;
    return `<div class="node-traffic" title="${escape(title)}"><span dir="ltr">${escape(bytes(used))}${limit>0?` / ${escape(bytes(limit))}`:''}</span>${limit>0?`<div class="node-traffic-bar"><span class="${percent>=90?'danger':''}" style="width:${Math.min(100,percent).toFixed(1)}%"></span></div>`:''}${usage.shared?'<small>مشترک با نود والد</small>':''}</div>`;
  }
  function nodeStatusDot(node){
    const runtime=node.runtime||{};
    const code=runtime.connection_state||(!node.machine_id?'unassigned':!node.enabled?'disabled':runtime.online?(Number(runtime.online_users)>0?'active':'idle'):runtime.connected?'kernel_stopped':'offline');
    const states={active:['green','در حال اجرای عادی'],idle:['orange','بدون استفاده یا غیرعادی'],waiting_for_users:['orange','بدون استفاده یا غیرعادی'],initializing:['orange','بدون استفاده یا غیرعادی']};
    const [color,label]=states[code]||['red','در حال اجرا نیست'];
    return `<button type="button" class="node-runtime-dot ${color}" data-entity-tooltip="${escape(label)}" aria-label="${escape(label)}"><span aria-hidden="true"></span></button>`;
  }
  function nodeOperatorLabels(node) {
    const live = node.operator_filter_live;
    const names = {mci:'همراه اول', irancell:'ایرانسل'};
    const blocked = (live?.blocked || []).map(operator => names[operator]).filter(name => typeof name === 'string');
    const status = node.operator_filter_status;
    const notice = status && !['applied','manual'].includes(status)
      ? window.SpeedboxNodeEditor.operatorFilterStatus(status)
      : live?.manual === 'partial' && !blocked.includes(names.mci) ? 'محدودیت جزئی همراه اول' : '';
    const icon = '<i class="fas fa-ban operator-filter-icon" role="img" aria-label="محدودیت"></i>';
    const labels = blocked.map(name => `${icon} ${escape(name)}`).join(' / ');
    return [labels, escape(notice)].filter(Boolean)
      .map(message => `<small class="operator-filter-state" dir="rtl">${message}</small>`).join('');
  }
  function nodeTable(list, query){
    if(nodeListState !== 'ready' || !list.length){
      return entityCardLayout(window.SpeedboxVpnManagement.table(nodeHeaders, '', query,
        nodeListState === 'ready' ? 'empty' : nodeListState, 'node-table'), 'nodes');
    }
    const markup = `<div class="table-wrap"><table class="node-table"><thead><tr>${nodeHeaders.map(label=>`<th>${label}</th>`).join('')}</tr></thead><tbody>${list.map(n=>{
      return `<tr data-node-row="${n.id}"><td><div class="node-order-controls"><button type="button" class="node-drag" draggable="true" data-drag-node="${n.id}" aria-label="جابه‌جایی نود" title="برای مرتب‌سازی بکشید"><svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><circle cx="9" cy="5" r="1.6"/><circle cx="15" cy="5" r="1.6"/><circle cx="9" cy="12" r="1.6"/><circle cx="15" cy="12" r="1.6"/><circle cx="9" cy="19" r="1.6"/><circle cx="15" cy="19" r="1.6"/></svg></button><span><button type="button" data-node-move="${n.id}" data-step="-1" aria-label="یک ردیف بالاتر" ${state.nodes[0]?.id===n.id?'disabled':''}><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 15 12 9 18 15"/></svg></button><button type="button" data-node-move="${n.id}" data-step="1" aria-label="یک ردیف پایین‌تر" ${state.nodes.at(-1)?.id===n.id?'disabled':''}><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg></button></span></div></td><td><span class="node-number"><span class="node-id-badge"><bdi dir="ltr">${escape(n.id)}${n.parent_id?` <span class="node-parent-arrow" aria-hidden="true">→</span> ${escape(n.parent_id)}`:''}</bdi></span>${window.SpeedboxNodeEditor.protocolBadge(n.type)}</span></td><td><div class="entity node-identity"><div><div class="node-name-line">${nodeStatusDot(n)}<b>${escape(n.name)}</b></div><small dir="ltr">${escape(n.host)}</small>${nodeOperatorLabels(n)}</div></div></td><td><label class="switch-line ios"><input type="checkbox" data-node-show="${n.id}" aria-label="نمایش ${escape(n.name)} در سابسکرایب" ${n.show?'checked':''}></label></td><td><span dir="ltr">${Number(n.runtime?.online_users||0)}</span>${n.parent_id?'<small class="server-system">مشترک با نود اصلی</small>':''}</td><td>${escape(n.machine?.name||'—')}${n.parent_id?`<small class="server-system">نود اصلی: ${escape(n.parent_id)}</small>`:''}</td><td><span class="badge">${n.kernel==='xray'?'Xray':'Sing-box'}</span></td><td><span dir="ltr">${escape(n.port)}</span></td><td>${nodeTraffic(n)}</td><td><div class="actions"><button class="button entity-edit" data-node-edit="${n.id}">ویرایش</button><button class="button entity-copy" data-node-clone="${n.id}">کپی</button><button class="button entity-delete" data-node-delete="${n.id}">حذف</button></div></td></tr>`;
    }).join('')}</tbody></table></div>`;
    return entityCardLayout(markup, 'nodes');
  }
  function renderNodeRows(){
    const q=(scope.getElementById('nodeSearch')?.value||'').trim().toLowerCase();
    updateEntityList(nodeTable(state.nodes.filter(n=>`${n.id} ${n.name} ${n.host} ${n.type} ${n.kernel} ${n.machine?.name}`.toLowerCase().includes(q)),q));bindNodeRows();
  }
  async function saveNodeOrder(ids){
    if(nodeOrderSaving)return;
    const original=state.nodes.map(node=>Number(node.id));
    const nodes=new Map(state.nodes.map(node=>[Number(node.id),node]));
    nodeOrderSaving=true;cancelNodeRefresh();nodeFetchVersion++;
    state.nodes=ids.map(id=>nodes.get(id));renderNodeRows();
    content.querySelectorAll('[data-node-move],[data-drag-node]').forEach(button=>button.disabled=true);
    try{
      const result=await api('/nodes/order',{method:'PUT',body:JSON.stringify({ids})});
      if(!disposed&&state.view==='nodes')toast(result.message);
    }catch(error){
      if(!disposed&&state.view==='nodes'){
        state.nodes=original.map(id=>nodes.get(id));
        if(error.name!=='AbortError')toast(error.message,'error');
      }
    }finally{
      nodeOrderSaving=false;
      if(!disposed&&state.view==='nodes'){
        renderNodeRows();
        await loadNodes(true).catch(()=>scheduleNodeRefresh());
      }
    }
  }
  function moveNode(id,target,after=false){
    if(nodeOrderSaving)return;
    const ids=state.nodes.map(node=>Number(node.id)),from=ids.indexOf(Number(id));
    if(from<0||Number(id)===Number(target))return;
    ids.splice(from,1);const to=ids.indexOf(Number(target));if(to<0)return;
    ids.splice(to+(after?1:0),0,Number(id));
    saveNodeOrder(ids);
  }
  function bindTouchNodeDrag(handle){
    handle.draggable=false;
    handle.onpointerdown=event=>{
      if(event.button!==0||savingCount||nodeOrderSaving||disposed)return;
      nodeTouchCleanup?.();event.preventDefault();
      const id=Number(handle.dataset.dragNode),pointer=event.pointerId,row=handle.closest('[data-node-row]');
      let x=event.clientX,y=event.clientY,target=null,after=false,active=false,frame;
      const startY=y;
      draggingNode=id;cancelNodeRefresh();nodeFetchVersion++;
      handle.setPointerCapture(pointer);
      const updateTarget=()=>{
        const candidate=document.elementFromPoint(x,y)?.closest('[data-node-row]');
        target=candidate&&candidate!==row&&content.contains(candidate)?candidate:null;
        content.querySelectorAll('.node-drop-target,.node-drop-after').forEach(item=>item.classList.remove('node-drop-target','node-drop-after'));
        if(target){const rect=target.getBoundingClientRect();after=y>rect.top+rect.height/2;target.classList.add('node-drop-target');target.classList.toggle('node-drop-after',after);}
      };
      const tick=()=>{
        if(active){
          const step=y<70?-10:y>window.innerHeight-70?10:0;
          if(step)window.scrollBy(0,step);
          updateTarget();
        }
        frame=requestAnimationFrame(tick);
      };
      nodeTouchCleanup=()=>{
        cancelAnimationFrame(frame);
        handle.onpointermove=handle.onpointerup=handle.onpointercancel=handle.onlostpointercapture=null;
        if(handle.hasPointerCapture(pointer))handle.releasePointerCapture(pointer);
        content.querySelectorAll('.is-dragging,.node-drop-target,.node-drop-after').forEach(item=>item.classList.remove('is-dragging','node-drop-target','node-drop-after'));
        draggingNode=null;nodeTouchCleanup=null;scheduleNodeRefresh();
      };
      handle.onpointermove=move=>{
        if(move.pointerId!==pointer)return;
        x=move.clientX;y=move.clientY;
        if(Math.abs(y-startY)>6){active=true;row.classList.add('is-dragging');updateTarget();}
      };
      handle.onpointerup=up=>{
        if(up.pointerId!==pointer)return;
        const destination=active?target?.dataset.nodeRow:null,insertAfter=after;
        nodeTouchCleanup?.();
        if(destination)moveNode(id,destination,insertAfter);
      };
      handle.onpointercancel=handle.onlostpointercapture=()=>nodeTouchCleanup?.();
      frame=requestAnimationFrame(tick);
    };
  }
  function bindNodeRows(){
    content.querySelectorAll('[data-node-edit]').forEach(b=>b.onclick=()=>nodeForm(state.nodes.find(n=>n.id==b.dataset.nodeEdit)));
    content.querySelectorAll('[data-node-clone]').forEach(b=>b.onclick=async()=>{try{const r=await api(`/nodes/${b.dataset.nodeClone}/clone`,{method:'POST'});toast(r.message);await loadNodes(true);}catch(e){if(e.name!=='AbortError')toast(e.message,'error');}});
    content.querySelectorAll('[data-node-delete]').forEach(button=>button.onclick=()=>deleteEntity('nodes',button.dataset.nodeDelete));
    content.querySelectorAll('[data-node-show]').forEach(input=>input.onchange=async()=>{const id=input.dataset.nodeShow,value=input.checked;input.disabled=true;try{const r=await api(`/nodes/${id}/flags`,{method:'PATCH',body:JSON.stringify({show:value})});const node=state.nodes.find(n=>n.id==id);if(node)node.show=value;toast(r.message);}catch(e){input.checked=!value;if(e.name!=='AbortError')toast(e.message,'error');}finally{input.disabled=false;}});
    content.querySelectorAll('[data-node-move]').forEach(b=>b.onclick=()=>{const index=state.nodes.findIndex(n=>n.id==b.dataset.nodeMove),step=Number(b.dataset.step),target=state.nodes[index+step];if(target)moveNode(b.dataset.nodeMove,target.id,step>0);});
    content.querySelectorAll('[data-drag-node]').forEach(handle=>{
      if(handle.closest('.entity-mobile-card')){bindTouchNodeDrag(handle);return;}
      handle.ondragstart=e=>{if(savingCount||nodeOrderSaving){e.preventDefault();return;}draggingNode=Number(handle.dataset.dragNode);cancelNodeRefresh();nodeFetchVersion++;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',String(draggingNode));handle.closest('[data-node-row]').classList.add('is-dragging');};
      handle.ondragend=()=>{draggingNode=null;content.querySelectorAll('.is-dragging,.node-drop-target').forEach(row=>row.classList.remove('is-dragging','node-drop-target'));scheduleNodeRefresh();};
    });
    content.querySelectorAll('[data-node-row]').forEach(row=>{
      row.ondragover=e=>{if(draggingNode!==null){e.preventDefault();e.dataTransfer.dropEffect='move';row.classList.add('node-drop-target');}};
      row.ondragleave=()=>row.classList.remove('node-drop-target');
      row.ondrop=e=>{e.preventDefault();const id=draggingNode;draggingNode=null;const rect=row.getBoundingClientRect();if(id!==null)moveNode(id,row.dataset.nodeRow,e.clientY>rect.top+rect.height/2);};
    });
  }
  async function refreshSavedNode(saved){
    if(disposed||state.view!=='nodes')return;
    cancelNodeRefresh();nodeFetchVersion++;
    if(saved?.id){
      const index=state.nodes.findIndex(n=>Number(n.id)===Number(saved.id));
      if(index>=0)state.nodes[index]={...state.nodes[index],...saved};
      else state.nodes.push(saved);
      renderNodeRows();
    }
    await loadNodes(true).catch(error=>{if(error.name!=='AbortError')scheduleNodeRefresh();});
  }
  function nodeForm(node=null,prefill=null){nodeEditorDispose=window.SpeedboxNodeEditor.mount({node,prefill,state,api,openModal,closeModal,toast,reload:saved=>state.view==='tunnels'?tunnelSession.load():refreshSavedNode(saved),enhanceControls,isSaving:()=>savingCount>0});}

  const trafficResetOptions = [['','مطابق تنظیمات سیستم'],['0','ابتدای هر ماه'],['1','ماهانه در روز پایان دوره'],['2','بدون بازنشانی'],['3','ابتدای هر سال'],['4','سالانه در روز پایان دوره']];
  const trafficResetLabel = value => trafficResetOptions.find(([key])=>key===String(value ?? ''))?.[1] || 'مطابق تنظیمات سیستم';
  const planTags = plan => {if(Array.isArray(plan?.tags))return plan.tags;if(typeof plan?.tags==='string'){try{const tags=JSON.parse(plan.tags);return Array.isArray(tags)?tags:[];}catch(_){return [];}}return [];};
  async function loadPlans(background=false){
    if(!background||!scope.getElementById('planSearch')){
      const query=scope.getElementById('planSearch')?.value||'';
      content.innerHTML=`<div class="toolbar entity-toolbar"><button class="button primary" id="addPlan"><i class="fas fa-plus" aria-hidden="true"></i> ساخت پلن</button><input class="search" id="planSearch" placeholder="جستجو" aria-label="جستجوی پلن"></div><article class="panel-card entity-list-shell"></article>`;
      content.querySelector('.panel-card').innerHTML=loadingTable(['نام پلن','گروه دسترسی','ترافیک پلن','محدودیت سرعت','محدودیت اتصال','بازنشانی ترافیک','عملیات'],'plans');
      scope.getElementById('planSearch').value=query;
      scope.getElementById('planSearch').oninput=renderPlanRows;
      scope.getElementById('addPlan').disabled=true;
    }
    const [plans,groups]=await Promise.all([api('/plans'),api('/groups')]);
    if(disposed||state.view!=='plans')return;
    state.plans=plans.data;state.groups=groups.data;
    scope.getElementById('addPlan').disabled=false;scope.getElementById('addPlan').onclick=()=>planForm();renderPlanRows();
  }
  function planUserStats(plan){
    const total=Number(plan.users_count||0),active=Number(plan.active_users_count||0);
    return `<div class="plan-user-stats"><button type="button" class="plan-user-count total" data-entity-tooltip="کل کاربران این پلن، شامل اشتراک‌های منقضی‌شده" aria-label="کل کاربران: ${total}">${dashboardIcon('Users')}<span>${faDigits(total)}</span></button><button type="button" class="plan-user-count active" data-entity-tooltip="کاربران فعال این پلن" aria-label="کاربران فعال این پلن: ${active}">${dashboardIcon('Users')}<span>${faDigits(active)}</span></button></div>`;
  }
  function renderPlanRows(){
    const query=(scope.getElementById('planSearch')?.value||'').trim().toLowerCase();
    const list=state.plans.filter(p=>`${p.name} ${planTags(p).join(' ')} ${state.groups.find(g=>g.id==p.group_id)?.name||''}`.toLowerCase().includes(query));
    updateEntityList(list.length?entityCardLayout(`<div class="table-wrap"><table class="plan-table"><thead><tr><th>نام پلن</th><th>گروه دسترسی</th><th>ترافیک پلن</th><th>محدودیت سرعت</th><th>محدودیت اتصال</th><th>بازنشانی ترافیک</th><th>عملیات</th></tr></thead><tbody>${list.map(p=>`<tr data-plan-row="${p.id}"><td><div class="plan-name-service"><b>${escape(p.name)}</b>${serviceBadge(p.service_type || "v2ray")}</div>${planUserStats(p)}</td><td>${escape(state.groups.find(g=>g.id==p.group_id)?.name||p.group_id||'—')}</td><td><span dir="ltr">${p.service_type==='smartdns'?'نامحدود':`${escape(p.transfer_enable)} GB`}</span></td><td>${Number(p.speed_limit)>0?`<span dir="ltr">${escape(p.speed_limit)} Mbps</span>`:'نامحدود'}</td><td>${Number(p.device_limit)>0?escape(p.device_limit):'نامحدود'}</td><td>${escape(trafficResetLabel(p.reset_traffic_method))}</td><td><div class="actions"><button class="button entity-edit" data-plan-edit="${p.id}">ویرایش</button><button class="button entity-delete" data-plan-delete="${p.id}">حذف</button></div></td></tr>`).join('')}</tbody></table></div>`, 'plans'):window.SpeedboxVpnManagement.feedback());
    content.querySelectorAll('[data-plan-edit]').forEach(b=>b.onclick=()=>planForm(state.plans.find(p=>p.id==b.dataset.planEdit)));
    content.querySelectorAll('[data-plan-delete]').forEach(b=>b.onclick=()=>deletePlan(state.plans.find(p=>p.id==b.dataset.planDelete)));
  }
  async function planForm(plan=null){
    let wg, ac, ov, sd, ol, ip;
    try {
      [wg, ac, ov, sd, ol, ip] = (await Promise.all([api('/wireguard'), api('/anyconnect'), api('/openvpn'), api('/smartdns'), api('/outline'), api('/ipsec')])).map(response => response.data);
    } catch (err) { toast(err.message, 'error'); return; }
    const original = (plan?.country_ids || []).map(Number);
    const selected = id => original.includes(Number(id)) ? 'selected' : '';
    openModal(plan?'ویرایش پلن':'ساخت پلن',`<form id="planForm"><div class="form-grid">
      <div class="field plan-service-field"><label for="planService">نوع سرویس</label><select id="planService" name="service_type" ${plan?'disabled':''}><option value="v2ray">V2Ray</option><option value="wireguard" ${plan?.service_type==='wireguard'?'selected':''}>WireGuard</option><option value="anyconnect" ${plan?.service_type==='anyconnect'?'selected':''}>AnyConnect</option><option value="openvpn" ${plan?.service_type==='openvpn'?'selected':''}>OpenVPN</option><option value="ikev2" ${plan?.service_type==='ikev2'?'selected':''}>L2TP / IKEv2</option>${plan?.service_type==='l2tp'?'<option value="l2tp" selected>L2TP / IKEv2</option>':''}<option value="outline" ${plan?.service_type==='outline'?'selected':''}>Outline</option><option value="smartdns" ${plan?.service_type==='smartdns'?'selected':''}>Smart DNS</option></select></div>
      <div class="field" data-ipsec-plan-instance><label for="planIpsecInstance">سرویس IPsec</label><select id="planIpsecInstance" name="ipsec_instance_id" multiple data-country-list>${ip.map(i=>`<option value="${Number(i.id)}" data-protocols="${escape(i.protocols.join(','))}" ${selected(i.id)} ${['deleting','delete_failed'].includes(i.status)?'disabled':''}>${escape(i.name)}</option>`).join('')}</select></div>
      <div class="field" data-outline-plan-instance><label for="planOutlineInstance">سرویس <bdi dir="ltr">Outline</bdi></label><select id="planOutlineInstance" name="outline_instance_id" multiple data-country-list>${ol.map(i=>`<option value="${i.id}" ${selected(i.id)} ${['deleting','delete_failed'].includes(i.status)?'disabled':''}>${escape(i.name)}</option>`).join('')}</select></div>
      <div class="field" data-sdns-plan-instance><label for="planDnsInstance">سرویس <bdi dir="ltr">Smart DNS</bdi></label><select id="planDnsInstance" name="smart_dns_instance_id" ${plan?'disabled':''}><option value="">انتخاب</option>${sd.map(i=>`<option value="${i.id}" ${plan?.smart_dns_instance_id==i.id?'selected':''} ${['deleting','delete_failed'].includes(i.status)?'disabled':''}>${escape(i.name)}</option>`).join('')}</select></div>
      <div class="field" data-ovpn-plan-instance><label for="planOvInstance">سرویس <bdi dir="ltr">OpenVPN</bdi></label><select id="planOvInstance" name="openvpn_instance_id" multiple data-country-list>${ov.map(i=>`<option value="${i.id}" ${selected(i.id)} ${i.status==='deleting'?'disabled':''}>${escape(i.name)}</option>`).join('')}</select></div>
      <div class="field" data-wg-plan-instance><label for="planWgInstance">سرویس WireGuard</label><select id="planWgInstance" name="wireguard_instance_id" multiple data-country-list>${wg.map(i=>`<option value="${i.id}" ${selected(i.id)} ${['deleting','delete_failed'].includes(i.status)?'disabled':''}>${escape(i.name)}</option>`).join('')}</select></div>
      <div class="field" data-ac-plan-instance><label for="planAcInstance">سرور <bdi dir="ltr">AnyConnect</bdi></label><select id="planAcInstance" name="anyconnect_instance_id" multiple data-country-list>${ac.map(i=>`<option value="${i.id}" ${selected(i.id)} ${i.status==='deleting'?'disabled':''}>${escape(i.name)}</option>`).join('')}</select></div>
      ${field('name','نام پلن',plan?.name||'',true)}
      ${field('tags','تگ‌های پلن',planTags(plan).join(', '))}
      <div class="field"><label for="planGroup">گروه دسترسی</label><select id="planGroup" name="group_id" required><option value="" disabled ${!plan?.group_id?'selected':''}>انتخاب گروه دسترسی</option>${state.groups.map(g=>`<option value="${g.id}" ${plan?.group_id==g.id?'selected':''}>${escape(g.name)}</option>`).join('')}</select></div>
      ${field('transfer_enable','ترافیک پلن (GB)',plan?.transfer_enable??'',true,'number','ltr')}
      ${field('speed_limit','محدودیت سرعت (Mbps)',plan?.speed_limit??'',false,'number','ltr')}
      ${field('device_limit','محدودیت اتصال (تعداد IP)',plan?.device_limit??'',false,'number','ltr')}
      ${field('capacity_limit','محدودیت ظرفیت',plan?.capacity_limit??'',false,'number','ltr')}
      <div class="field plan-reset-field"><label for="planReset">روش بازنشانی ترافیک</label><select id="planReset" name="reset_traffic_method">${trafficResetOptions.map(([value,label])=>`<option value="${value}" ${String(plan?.reset_traffic_method??'')===value?'selected':''}>${label}</option>`).join('')}</select></div>
      <p class="plan-form-hint">ظرفیت، سقف تعداد کاربران فعال این پلن است؛ خالی یعنی نامحدود و صفر یعنی توقف ساخت کاربر جدید.</p>
      <p class="plan-form-hint" data-sdns-plan-note hidden>ترافیک سرویس نامحدود است و هر اشتراک برای یک کاربر است.</p>
      ${plan?'<div class="switch-field full"><span>اعمال تغییرات روی کاربران فعلی</span><label class="switch-line ios"><input type="checkbox" name="force_update" aria-label="اعمال تغییرات روی کاربران فعلی"></label></div><p class="plan-form-hint">فقط گزینه‌های تغییرکردهٔ سرویس، گروه دسترسی، ترافیک، محدودیت سرعت و اتصال روی کاربران این پلن اعمال می‌شوند. محدودیت اختصاصی تعرفه، مصرف و تاریخ انقضا حفظ می‌شود.</p>':''}
      </div><div class="form-actions"><button class="button primary" type="submit">ذخیره پلن</button></div></form>`,{kind:'plan'});
    const form=scope.getElementById('planForm');
    const adjustService = () => {
      const type = form.elements.service_type.value;
      form.dataset.planService = type;
      const wireguard = type === 'wireguard';
      const anyconnect = type === 'anyconnect';
      const openvpn = type === 'openvpn';
      const ipsec = type === 'ikev2' || type === 'l2tp';
      const gateway = form.elements.ipsec_instance_id;
      form.querySelector('[data-ipsec-plan-instance]').hidden = !ipsec;
      gateway.required = ipsec;
      for (const option of gateway.options) {
        if (option.value) option.hidden = !['ikev2', 'l2tp'].every(protocol => option.dataset.protocols.split(',').includes(protocol));
      }
      for (const option of gateway.options) if (option.hidden) option.selected = false;
      gateway.dispatchEvent(new Event('speedbox:select-refresh'));
      const outline = type === 'outline';
      const smartDns = type === 'smartdns';
      form.querySelector('[data-outline-plan-instance]').hidden = !outline;
      form.elements.outline_instance_id.required = outline;
      form.querySelector('[data-sdns-plan-instance]').hidden = !smartDns;
      form.querySelector('[data-sdns-plan-note]').hidden = !smartDns;
      form.elements.smart_dns_instance_id.required = smartDns;
      for (const field of ['transfer_enable','speed_limit','device_limit','reset_traffic_method']) {
        form.elements[field].closest('.field').hidden = smartDns || (outline && field === 'speed_limit');
        form.elements[field].disabled = smartDns || (outline && field === 'speed_limit');
      }
      form.elements.transfer_enable.required = !smartDns;
      form.querySelector('[data-ovpn-plan-instance]').hidden = !openvpn;
      form.elements.openvpn_instance_id.required = openvpn;
      form.querySelector('[data-wg-plan-instance]').hidden = !wireguard;
      form.querySelector('[data-ac-plan-instance]').hidden = !anyconnect;
      form.elements.wireguard_instance_id.required = wireguard;
      form.elements.anyconnect_instance_id.required = anyconnect;
      form.elements.group_id.closest('.field').hidden = type !== 'v2ray';
      form.elements.group_id.required = type === 'v2ray';
      form.elements.device_limit.closest('.field').querySelector('label').textContent =
        wireguard || openvpn || outline ? 'تعداد پروفایل دستگاه (۱ تا ۱۶)' : (anyconnect || ipsec ? 'محدودیت اتصال هم‌زمان' : 'محدودیت اتصال (تعداد IP)');
      if ((wireguard || openvpn || outline) && !form.elements.device_limit.value) form.elements.device_limit.value = 1;
    };
    form.elements.service_type.onchange=adjustService;adjustService();
    for(const key of ['transfer_enable','speed_limit','device_limit','capacity_limit'])form.elements[key].min='0';
    for(const key of ['speed_limit','device_limit','capacity_limit'])form.elements[key].placeholder='بدون محدودیت';
    form.onsubmit=async e=>{
      e.preventDefault();const body=Object.fromEntries(new FormData(form));
      body.service_type=plan?.service_type||body.service_type||'v2ray';
      body.wireguard_instance_id = body.service_type === 'wireguard' ? plan?.wireguard_instance_id || Number(body.wireguard_instance_id) || null : null;
      body.openvpn_instance_id = body.service_type === 'openvpn' ? plan?.openvpn_instance_id || Number(body.openvpn_instance_id) || null : null;
      body.anyconnect_instance_id = body.service_type === 'anyconnect' ? plan?.anyconnect_instance_id || Number(body.anyconnect_instance_id) || null : null;
      body.group_id=Number(body.group_id);body.transfer_enable=Number(body.transfer_enable);
      for(const key of ['speed_limit','device_limit','capacity_limit','reset_traffic_method'])body[key]=body[key]===''?null:Number(body[key]);
      body.ipsec_instance_id = ['ikev2', 'l2tp'].includes(body.service_type)
        ? plan?.ipsec_instance_id || Number(body.ipsec_instance_id) || null : null;
      body.outline_instance_id = body.service_type === 'outline' ? plan?.outline_instance_id || Number(body.outline_instance_id) || null : null;
      const countryField = form.querySelector('[data-country-list]:required');
      if (countryField) {
        if (!countryField.selectedOptions.length) return;
        body.country_ids = Array.from(countryField.selectedOptions, option => Number(option.value));
        body[countryField.name] = body.country_ids[0];
        if (plan) body.original_country_ids = original;
      }
      if (body.service_type === 'outline') body.speed_limit = null;
      body.smart_dns_instance_id = body.service_type === 'smartdns' ? plan?.smart_dns_instance_id || Number(body.smart_dns_instance_id) || null : null;
      if (body.service_type === 'smartdns') Object.assign(body, { transfer_enable: 0, speed_limit: null, device_limit: 1, reset_traffic_method: 2 });
      body.tags=[...new Set(body.tags.split(/[,،\n]/).map(tag=>tag.trim()).filter(Boolean))];
      body.force_update=!!form.elements.force_update?.checked;
      try{const r=await api(plan?`/plans/${plan.id}`:'/plans',{method:plan?'PUT':'POST',body:JSON.stringify(body)});toast(r.message);closeModal();await loadPlans(true);}catch(err){if(err.name!=='AbortError')toast(err.message,'error');}
    };
  }
  function deletePlan(plan){
    if(!plan)return;
    openModal('حذف پلن',`<p class="server-delete-description">پلن «${escape(plan.name)}» حذف شود؟ پلنی که توسط کاربران یا تعرفه‌های فروش استفاده می‌شود قابل حذف نیست.</p><div class="form-actions"><button type="button" class="button server-delete-confirm" data-confirm-plan-delete>حذف</button><button type="button" class="button cancel" data-close>انصراف</button></div>`,{kind:'server-delete'});
    scope.querySelector('[data-confirm-plan-delete]').onclick=async()=>{try{const r=await api(`/plans/${plan.id}`,{method:'DELETE'});toast(r.message);closeModal();await loadPlans(true);}catch(err){if(err.name!=='AbortError')toast(err.message,'error');}};
  }
  async function loadRouting(){
    if(!content.children.length) content.innerHTML=`<div class="two-columns">${['گروه‌های دسترسی','قوانین مسیریابی'].map(title=>`<article class="panel-card"><div class="panel-head"><h2>${title}</h2></div>${loading()}</article>`).join('')}</div>`;
    const [groups,routes]=await Promise.all([api('/groups'),api('/routes')]);
    if(disposed||state.view!=='routing')return;
    state.groups=groups.data;state.routes=routes.data;const restore=saveListPosition(content);content.innerHTML=`<div class="two-columns"><article class="panel-card"><div class="panel-head"><div><h2>گروه‌های دسترسی</h2></div><button class="button primary routing-create" id="addGroup"><i class="fas fa-plus" aria-hidden="true"></i> گروه جدید</button></div>${simpleList(state.groups,'group')}</article><article class="panel-card"><div class="panel-head"><div><h2>قوانین مسیریابی</h2></div><button class="button primary routing-create" id="addRoute"><i class="fas fa-plus" aria-hidden="true"></i> قانون جدید</button></div>${simpleList(state.routes,'route')}</article></div>`;bindRouting();restore()
  }
  function simpleList(list,type){if(!list.length)return window.SpeedboxVpnManagement.feedback();return `<div class="machine-list">${list.map(x=>`<div class="machine-item"><div class="machine-top"><div><b>${escape(type==='group'?x.name:x.remarks)}</b>${type==='route'?`<small style="display:block;color:var(--muted)">${escape(({block:'مسدودسازی',direct:'اتصال مستقیم',dns:'DNS',proxy:'پروکسی'})[x.action]||x.action)} · ${escape(JSON.stringify(x.match))}</small>`:''}</div><div class="actions"><button class="button entity-edit" data-${type}-edit="${x.id}">ویرایش</button><button class="button entity-delete" data-${type}-delete="${x.id}">حذف</button></div></div></div>`).join('')}</div>`}
  function bindRouting(){scope.getElementById('addGroup').onclick=()=>groupForm();scope.getElementById('addRoute').onclick=()=>routeForm();content.querySelectorAll('[data-group-edit]').forEach(b=>b.onclick=()=>groupForm(state.groups.find(x=>x.id==b.dataset.groupEdit)));content.querySelectorAll('[data-route-edit]').forEach(b=>b.onclick=()=>routeForm(state.routes.find(x=>x.id==b.dataset.routeEdit)));content.querySelectorAll('[data-group-delete]').forEach(b=>b.onclick=()=>deleteEntity('groups',b.dataset.groupDelete));content.querySelectorAll('[data-route-delete]').forEach(b=>b.onclick=()=>deleteEntity('routes',b.dataset.routeDelete))}
  function groupForm(x=null){openModal(x?'ویرایش گروه دسترسی':'گروه دسترسی جدید',`<form id="smallForm">${field('name','نام گروه',x?.name||'',true)}<div class="form-actions"><button class="button primary">ذخیره</button></div></form>`,{kind:'group'});smallSubmit('groups',x)}
  function routeForm(x=null){
    const actions = [['block','مسدودسازی'],['direct','اتصال مستقیم'],['dns','DNS'],['proxy','پروکسی']];
    const rules = Array.isArray(x?.match) ? x.match.join('\n') : '';
    openModal(x?'ویرایش قانون مسیریابی':'قانون مسیریابی جدید',`<form id="smallForm"><div class="form-grid">${field('remarks','نام قانون',x?.remarks||'',true)}<div class="field full"><label for="routeRules">شرایط اعمال قانون</label><textarea id="routeRules" name="match" dir="ltr" required placeholder="domain:example.com&#10;ip:1.1.1.1">${escape(rules)}</textarea></div><div class="field"><label for="routeAction">عملیات</label><select id="routeAction" name="action">${actions.map(([value,label])=>`<option value="${value}" ${value===(x?.action||'block')?'selected':''}>${label}</option>`).join('')}</select></div><div id="routeActionValue" class="field"><label for="routeTarget">مقصد عملیات</label><input id="routeTarget" name="action_value" dir="ltr" value="${escape(x?.action_value||'')}"></div></div><div class="form-actions"><button class="button primary">ذخیره</button></div></form>`,{kind:'routing'});
    const form=scope.getElementById('smallForm'), action=form.elements.action, value=form.elements.action_value;
    const update=()=>{const needed=['dns','proxy'].includes(action.value);scope.getElementById('routeActionValue').hidden=!needed;value.disabled=!needed;scope.getElementById('routeActionValue').querySelector('label').textContent=action.value==='dns'?'آدرس DNS':'مقصد پروکسی';};
    action.onchange=update; update(); smallSubmit('routes',x,true);
  }
  function smallSubmit(kind,x,json=false){scope.getElementById('smallForm').onsubmit=async e=>{
    e.preventDefault();const body=Object.fromEntries(new FormData(e.target));
    if(json){
      const text=body.match.trim();
      if(text.startsWith('[')){try{body.match=JSON.parse(text);if(!Array.isArray(body.match))throw Error();}catch(_){toast('شرایط اعمال قانون معتبر نیست.','error');return;}}
      else body.match=text.split(/\r?\n/).map(rule=>rule.trim()).filter(Boolean);
      if(!body.match.length){toast('حداقل یک شرط برای اعمال قانون وارد کنید.','error');return;}
      if(!['dns','proxy'].includes(body.action))body.action_value=null;
    }
    try{const r=await api(`/${kind}${x?`/${x.id}`:''}`,{method:x?'PUT':'POST',body:JSON.stringify(body)});toast(r.message);closeModal();loadRouting()}catch(err){if(err.name!=='AbortError')toast(err.message,'error')}
  };}
  function deleteEntity(kind,id){
    const item=state[kind]?.find(row=>String(row.id)===String(id));
    const label={nodes:'نود',groups:'گروه دسترسی',routes:'قانون مسیریابی'}[kind];
    if(!item||!label)return;
    const name=kind==='routes'?item.remarks:item.name;
    openModal('حذف '+label,`<p class="server-delete-description">${label} «${escape(name||id)}» حذف شود؟</p>
      <div class="form-actions"><button type="button" class="button server-delete-confirm" data-confirm-entity-delete>حذف</button></div>`,
      {kind:'server-delete'});
    const confirmButton=scope.querySelector('[data-confirm-entity-delete]');
    confirmButton.onclick=async()=>{
      if(confirmButton.disabled||!confirmButton.isConnected||modalBackdrop.hidden)return;
      confirmButton.disabled=true;
      try{
        const result=await api(`/${kind}/${id}`,{method:'DELETE'});
        toast(result.message);
        if(confirmButton.isConnected)closeModal();
        if(kind==='nodes')await loadNodes(true);
        else await loadRouting();
      }catch(error){
        if(error.name!=='AbortError')toast(error.message,'error');
      }finally{confirmButton.disabled=false;}
    };
    confirmButton.parentElement.querySelector('[data-close]').focus({preventScroll:true});
  }


  const configurationViews = {'site-settings':'general','security-settings':'general','subscription-settings':'subscribe','server-settings':'server',settings:'server','subscription-templates':'templates'};
  async function loadSystemConfiguration() {
    if(content.querySelector('.configuration-shell')) {
      await Promise.all([...content.querySelectorAll('[data-configuration-panel]')].filter(panel=>!panel.querySelector('form')).map(async target=>{
        const section=target.dataset.configurationPanel;
        try{if(section==='templates')await loadTemplates(target,()=>target.isConnected);else await loadConfiguration(section,target,()=>target.isConnected);}
        catch(error){if(error.name!=='AbortError')toast(error.message,'error');}
      }));
      return;
    }
    const tabs = [['general','عمومی و امنیت'],['subscribe','تنظیمات سابسکرایب'],['server','تنظیمات سرورها'],['templates','قالب‌های سابسکرایب']];
    let active = configurationViews[state.view] || 'general';
    content.innerHTML = `<section class="configuration-shell"><nav class="segmented configuration-tabs" aria-label="بخش‌های پیکربندی سیستم">${tabs.map(([key,label])=>`<button type="button" class="seg-btn" data-section="${key}">${label}</button>`).join('')}</nav>${tabs.map(([key])=>`<div data-configuration-panel="${key}" ${key!==active?'hidden':''}></div>`).join('')}</section>`;
    const panels=[...content.querySelectorAll('[data-configuration-panel]')];
    const select = section => {
      if(savingCount)return;
      active=section;
      content.querySelectorAll('[data-section]').forEach(button=>{button.classList.toggle('active',button.dataset.section===active);button.setAttribute('aria-pressed',String(button.dataset.section===active));});
      panels.forEach(panel=>panel.hidden=panel.dataset.configurationPanel!==active);
    };
    content.querySelectorAll('[data-section]').forEach(button=>button.onclick=()=>select(button.dataset.section));
    select(active);
    await Promise.all(panels.map(async target=>{
      const section=target.dataset.configurationPanel;
      const valid=()=>!disposed && (target.isConnected || viewCache.has(state.view) || viewCache.has('configuration'));
      target.innerHTML=loading();
      try{if(section==='templates')await loadTemplates(target,valid);else await loadConfiguration(section,target,valid);}
      catch(error){if(error.name!=='AbortError' && !disposed){target.innerHTML=empty('دریافت تنظیمات ناموفق بود')+`<button type="button" class="button secondary" data-retry>تلاش دوباره</button>`;target.querySelector('[data-retry]').onclick=()=>{target.innerHTML='';(section==='templates'?loadTemplates(target):loadConfiguration(section,target)).catch(e=>toast(e.message,'error'));};toast(error.message,'error');}}
    }));
  }
  function configurationField(field, value) {
    const name = escape(field.name), label = escape(field.label);
    const hint = field.description ? `<small class="plan-form-hint">${escape(field.description)}</small>` : '';
    if (field.type === 'boolean') return `<div class="switch-field full"><span>${label}${hint}</span><label class="switch-line ios"><input type="checkbox" name="${name}" aria-label="${label}" ${value ? 'checked' : ''}></label></div>`;
    if (field.type === 'select') return `<div class="field"><label for="config-${name}">${label}</label><select id="config-${name}" name="${name}">${Object.entries(field.options).map(([key,text])=>`<option value="${escape(key)}" ${Number(key) === Number(value) ? 'selected' : ''}>${escape(text)}</option>`).join('')}</select>${hint}</div>`;
    const secret = field.name === 'server_token';
    const input = `<input id="config-${name}" name="${name}" value="${escape(value ?? '')}" type="${secret ? 'password' : field.type === 'integer' ? 'number' : 'text'}" dir="ltr" ${field.type === 'integer' ? `required min="${field.min}" max="${field.max}" step="1"` : ''} ${secret ? 'autocomplete="new-password" spellcheck="false"' : ''}>`;
    return `<div class="field ${secret || ['subscribe_url','server_ws_url'].includes(field.name) ? 'full' : ''}"><label for="config-${name}">${label}</label>${secret ? `<div class="configuration-secret">${input}<button class="token-eye" type="button" id="toggleServerToken" aria-label="نمایش توکن"><i class="fas fa-eye" aria-hidden="true"></i></button><button class="token-generate" type="button" id="generateServerToken" aria-label="ساخت توکن جدید" title="ساخت توکن جدید"><i class="fas fa-sync-alt" aria-hidden="true"></i></button></div>` : input}</div>`;
  }
  async function loadConfiguration(section,target=content,valid=()=>true) {
    const {data,fields} = await api('/configuration/' + section);
    if(!valid()) return;
    state.settings = data;
    target.innerHTML = `<article class="panel-card configuration-card configuration-${section}"><form id="configurationForm-${section}"><div class="form-grid">${fields.map(field=>configurationField(field,data[field.name])).join('')}</div><div class="form-actions"><button class="button primary" type="submit"><i class="fas fa-save" aria-hidden="true"></i> ذخیره تنظیمات</button></div></form></article>`;
    const form = target.querySelector('form');
    form.oninput = () => { form.dataset.dirty='true'; };
    form.onchange = form.oninput;
    if (section === 'server') {
      const input = form.elements.server_token;
      target.querySelector('#toggleServerToken').onclick = event => {
        input.type = input.type === 'password' ? 'text' : 'password';
        const button = event.currentTarget;
        button.setAttribute('aria-label',input.type === 'text' ? 'پنهان کردن توکن' : 'نمایش توکن');
        button.innerHTML = `<i class="fas fa-${input.type === 'text' ? 'eye-slash' : 'eye'}" aria-hidden="true"></i>`;
      };
      target.querySelector('#generateServerToken').onclick = () => {
        if (input.value && !confirm('توکن جدید ساخته شود؟ پس از ذخیره، عامل‌های استفاده‌کننده از توکن عمومی باید به‌روزرسانی شوند.')) return;
        form.dataset.dirty='true';
        input.value = Array.from(crypto.getRandomValues(new Uint8Array(32)),value=>value.toString(16).padStart(2,'0')).join('');
      };
    }
    form.onsubmit = async event => {
      event.preventDefault();
      if(form.dataset.busy==='true') return;
      const body = {};
      fields.forEach(field=>{
        const control = form.elements[field.name];
        body[field.name] = field.type === 'boolean' ? control.checked : ['integer','select'].includes(field.type) ? Number(control.value) : control.value.trim() || null;
      });
      const submit = form.querySelector('[type=submit]');
      submit.disabled = true; form.dataset.busy='true';
      [...form.elements].forEach(control=>control.disabled=true);
      try {
        const result = await api('/configuration/' + section,{method:'PUT',body:JSON.stringify(body)});
        state.settings = result.data; form.dataset.dirty='false'; toast(result.message);
      } catch (error) { if (error.name !== 'AbortError') toast(error.message,'error'); }
      finally { [...form.elements].forEach(control=>control.disabled=false); form.dataset.busy='false'; }
    };
  }
  async function loadTemplates(target=content,valid=()=>true) {
    const {data} = await api('/configuration/templates');
    if(!valid()) return;
    let current = data[0], saved = current.content;
    target.innerHTML = `<article class="panel-card configuration-card template-card"><form id="templateForm"><nav class="segmented template-tabs" aria-label="قالب سابسکرایب">${data.map(item=>`<button class="seg-btn ${item.name===current.name?'active':''}" type="button" data-template="${escape(item.name)}" aria-pressed="${item.name===current.name}">${escape(item.label)}</button>`).join('')}</nav><div class="field"><label for="templateContent">محتوای قالب</label><textarea id="templateContent" name="content" dir="ltr" spellcheck="false" autocapitalize="off" required>${escape(current.content)}</textarea></div><div class="form-actions"><button class="button primary" type="submit"><i class="fas fa-save" aria-hidden="true"></i> ذخیره قالب</button><button class="button secondary" type="button" id="resetTemplate">بازیابی قالب پیش‌فرض</button></div></form></article>`;
    const form = target.querySelector('#templateForm'), editor = target.querySelector('#templateContent'), selectors = [...target.querySelectorAll('[data-template]')], reset = target.querySelector('#resetTemplate');
    let busy = false;
    editor.oninput = () => { form.dataset.dirty = String(editor.value !== saved); };
    selectors.forEach(button=>button.onclick=()=>{
      if(button.dataset.template===current.name || busy) return;
      if(editor.value!==saved && !confirm('تغییرات ذخیره‌نشده کنار گذاشته شود؟')) return;
      current=data.find(item=>item.name===button.dataset.template); saved=current.content; editor.value=saved; form.dataset.dirty='false';
      selectors.forEach(item=>{item.classList.toggle('active',item===button);item.setAttribute('aria-pressed',String(item===button));});
    });
    const setBusy = value => {
      busy=value; form.dataset.busy=String(value); selectors.forEach(button=>button.disabled=value);
      editor.readOnly=value; form.querySelector('[type=submit]').disabled=value; reset.disabled=value;
    };
    form.onsubmit = async event => {
      event.preventDefault(); if (busy) return; setBusy(true);
      try {
        const result = await api('/configuration/templates/' + current.name,{method:'PUT',body:JSON.stringify({content:editor.value})});
        current.content = editor.value; saved = current.content; form.dataset.dirty='false'; toast(result.message);
      } catch (error) { if (error.name !== 'AbortError') toast(error.message,'error'); }
      finally { setBusy(false); }
    };
    reset.onclick = async () => {
      if (busy || !confirm('قالب انتخاب‌شده با نسخه پیش‌فرض جایگزین شود؟')) return;
      setBusy(true);
      try {
        const result = await api('/configuration/templates/' + current.name,{method:'DELETE'});
        current.content = result.data.content; saved = current.content; editor.value = saved; form.dataset.dirty='false'; toast(result.message);
      } catch (error) { if (error.name !== 'AbortError') toast(error.message,'error'); }
      finally { setBusy(false); }
    };
  }
  function field(name,label,value='',required=false,type='text',dir='',step=''){return `<div class="field"><label>${escape(label)}</label><input name="${name}" value="${escape(value)}" type="${type}" ${required?'required':''} ${dir?`dir="${dir}"`:''} ${step?`step="${step}"`:''}></div>`}

  function enhanceControls(container) {
    const invoiceScope = getComputedStyle(root).getPropertyValue('--speedbox-invoice-scope').trim() || 'data-v-f8294ed3';
    container.querySelectorAll('input:not([type=checkbox]),textarea').forEach(input=>{ input.dir=input.classList.contains('search')?'auto':'ltr'; if(input.type==='number')input.inputMode=input.step.includes('.')?'decimal':'numeric'; });
    container.querySelectorAll('input:not([type=checkbox]), textarea, select').forEach(el => el.classList.add('form-input'));
    container.querySelectorAll('select:not([data-enhanced])').forEach(select => {
      select.dataset.enhanced = 'true';
      const wrap = document.createElement('div');
      const protocolPicker=select.hasAttribute('data-protocol-picker');
      wrap.className = 'invoice-custom-select'+(protocolPicker?' protocol-select':'');
      wrap.classList.toggle('cipher-select', select.hasAttribute('data-allow-custom'));
      wrap.setAttribute(invoiceScope,'');
      select.before(wrap); wrap.appendChild(select);
      select.classList.add('infrastructure-native-select');
      select.setAttribute('aria-hidden','true');
      select.tabIndex=-1;
      const trigger = document.createElement('button');
      trigger.setAttribute(invoiceScope,'');
      trigger.type='button'; trigger.className='invoice-custom-select__trigger';
      trigger.setAttribute('aria-haspopup','listbox'); trigger.setAttribute('aria-expanded','false');
      const label = document.createElement('span'); const caret = document.createElement('i');
      label.setAttribute(invoiceScope,''); caret.setAttribute(invoiceScope,'');
      caret.className='fas fa-chevron-down'; caret.setAttribute('aria-hidden','true'); trigger.append(label,caret);
      const menu=document.createElement('div'); menu.className='invoice-custom-select__menu'; menu.role='listbox'; menu.hidden=true;
      menu.setAttribute(invoiceScope,'');
      if(select.multiple)menu.setAttribute('aria-multiselectable','true');
      const accessibleName = select.getAttribute('aria-label') || select.closest('.field')?.querySelector('label')?.textContent || select.name;
      trigger.setAttribute('aria-label',accessibleName); menu.setAttribute('aria-label',accessibleName);
      const update=()=>{
        label.textContent=[...select.selectedOptions].map(o=>o.textContent).join('، ') || 'انتخاب کنید';
        const color=select.selectedOptions[0]?.dataset.color;
        if(protocolPicker){
          wrap.style.setProperty('--protocol-color',color||'#555');
          wrap.style.setProperty('--protocol-ink',['trojan','tuic','mieru'].includes(select.value)?'#101010':'#fff');
          label.dir='ltr';
        }else if(color){label.innerHTML=window.SpeedboxNodeEditor.protocolBadge(select.value);}
        trigger.disabled=select.disabled;
        menu.replaceChildren();
        const options = [...select.options].filter(option => !option.hidden);
        options.forEach(option=>{
          const button=document.createElement('button'); button.type='button'; button.role='option';
          button.setAttribute(invoiceScope,'');
          button.className='invoice-custom-select__option'+(option.selected?' is-selected':'');
          button.textContent=option.textContent; button.disabled=option.disabled;
          if (select.multiple && option.selected) {
            const check=document.createElement('i');
            check.className='fas fa-check';
            check.setAttribute('aria-hidden','true');
            check.style.marginInlineEnd='8px';
            button.prepend(check);
          }
          if(protocolPicker){
            button.style.setProperty('--protocol-color',option.dataset.color||'#555');
            button.style.setProperty('--protocol-ink',['trojan','tuic','mieru'].includes(option.value)?'#101010':'#fff');
            button.dir='ltr';
          }else if(option.dataset.color){button.innerHTML=window.SpeedboxNodeEditor.protocolBadge(option.value);}
          button.setAttribute('aria-selected',String(option.selected));
          button.onclick=()=>{
            if(select.multiple)option.selected=!option.selected; else select.value=option.value;
            select.dispatchEvent(new Event('change',{bubbles:true}));
            if(!select.multiple)closeSelect(wrap);
            else menu.children[options.indexOf(option)]?.focus({preventScroll:true});
          }; menu.appendChild(button);
        });
        if(select.hasAttribute('data-allow-custom')){
          const search=document.createElement('input');search.type='text';search.className='form-input select-cipher-search';search.dir='ltr';search.placeholder='جستجو یا رمزنگاری سفارشی';search.setAttribute('aria-label','جستجو یا وارد کردن رمزنگاری سفارشی');
          const custom=document.createElement('button');custom.type='button';custom.className='invoice-custom-select__option';custom.hidden=true;
          const options=[...menu.children];search.oninput=()=>{const q=search.value.trim();options.forEach(b=>b.hidden=!b.textContent.toLowerCase().includes(q.toLowerCase()));custom.hidden=!q||[...select.options].some(o=>o.value===q);custom.textContent='استفاده از '+q;};
          custom.onclick=()=>{const value=search.value.trim();if(!value)return;const option=new Option(value,value,true,true);select.appendChild(option);select.dispatchEvent(new Event('change',{bubbles:true}));closeSelect(wrap);trigger.focus({preventScroll:true});};
          search.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();if(!custom.hidden)custom.click();else options.find(b=>!b.hidden)?.click();}};
          menu.prepend(search);menu.appendChild(custom);
        }
      };
      trigger.onclick=()=>{
        const open=menu.hidden;
        closeAllSelects();
        if(open){wrap.classList.add('is-open');menu.hidden=false;trigger.setAttribute('aria-expanded','true');menu.querySelector('.is-selected,button')?.focus({preventScroll:true});}
      };
      trigger.onkeydown=e=>{if(e.key==='ArrowDown'){e.preventDefault();if(menu.hidden)trigger.click();else menu.querySelector('button')?.focus({preventScroll:true});}};
      menu.onkeydown=e=>{
        const items=[...menu.querySelectorAll('button:not(:disabled)')].filter(button=>!button.hidden); const index=items.indexOf(document.activeElement);
        if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();items[(index+(e.key==='ArrowDown'?1:-1)+items.length)%items.length]?.focus({preventScroll:true});}
        if(e.key==='Escape'){e.preventDefault();e.stopPropagation();closeSelect(wrap);trigger.focus({preventScroll:true});}
      };
      select.addEventListener('change',update);
      select.addEventListener('speedbox:select-refresh',update);
      select.addEventListener('invalid',()=>{if(!mobileMedia.matches || select.multiple || select.hasAttribute('data-allow-custom'))trigger.focus({preventScroll:true});wrap.classList.add('is-invalid');});
      wrap.append(trigger,menu);
      update();
    });
    updateNativeSelects();
  }
  const mobileMedia = window.matchMedia('(max-width: 767px)');
  function updateNativeSelects(){
    scope.querySelectorAll('.infrastructure-native-select').forEach(select=>{
      const trigger=select.parentElement.querySelector('.invoice-custom-select__trigger');
      if(mobileMedia.matches && !select.multiple && !select.hasAttribute('data-allow-custom')){
        select.removeAttribute('aria-hidden');select.removeAttribute('tabindex');
        trigger?.setAttribute('aria-hidden','true');if(trigger)trigger.tabIndex=-1;
        if(select.parentElement.classList.contains('is-open'))closeSelect(select.parentElement);
      }else{
        select.setAttribute('aria-hidden','true');select.tabIndex=-1;
        trigger?.removeAttribute('aria-hidden');trigger?.removeAttribute('tabindex');
      }
    });
  }
  mobileMedia.addEventListener('change',updateNativeSelects);
  function updateEntityLayout() {
    nodeTouchCleanup?.();
    if (disposed || !content.querySelector('.entity-list-shell')) return;
    hideEntityTooltip();
    if (state.view === 'servers') renderServerRows();
    else if (state.view === 'nodes' && draggingNode === null) renderNodeRows();
    else if (state.view === 'plans') renderPlanRows();
    else if (['wireguard', 'anyconnect', 'openvpn', 'ipsec', 'outline', 'smartdns'].includes(state.view)) tunnelSession?.redraw?.();
  }
  mobileMedia.addEventListener('change',updateEntityLayout);
  function closeSelect(wrap){wrap.classList.remove('is-open');wrap.querySelector('[role=listbox]').hidden=true;wrap.querySelector('.invoice-custom-select__trigger').setAttribute('aria-expanded','false');}
  function closeAllSelects(){scope.querySelectorAll('.invoice-custom-select.is-open').forEach(closeSelect);}
  const closeActionMenus=except=>scope.querySelectorAll('details.tunnel-actions[open],details[data-panel-menu][open]').forEach(menu=>{if(!except?.includes(menu))menu.open=false;});
  const onOutsideSelect=e=>{closeActionMenus(e.composedPath());const path=e.composedPath();if(!path.some(el=>el.classList?.contains('invoice-custom-select')))closeAllSelects();if(calendarSession&&!path.includes(calendarSession.picker))closeRankCalendar();};
  const onEscape=e=>{if(e.key==='Escape'){const menu=scope.querySelector('details.tunnel-actions[open],details[data-panel-menu][open]');if(menu){e.preventDefault();menu.open=false;menu.querySelector('summary')?.focus({preventScroll:true});return;}const open=scope.querySelector('.invoice-custom-select.is-open');if(open){closeSelect(open);open.querySelector('button').focus({preventScroll:true});}else if(calendarSession){e.preventDefault();closeRankCalendar(true);}else if(!modalBackdrop.hidden)closeModal();}};
  document.addEventListener('click',onOutsideSelect); document.addEventListener('keydown',onEscape);
  const selectObserver=new MutationObserver(()=>{enhanceControls(root);enhanceControls(overlay);});
  selectObserver.observe(root,{childList:true,subtree:true});selectObserver.observe(overlay,{childList:true,subtree:true});
  enhanceControls(root);enhanceControls(overlay);

  function switchView(view) {
    router.push(view === 'overview' ? '/admin/infrastructure' : `/admin/infrastructure/${view}`);
  }
  function showView(view) {
    if (disposed) return;
    stopPresence();
    cancelPanelResources();
    const selected = titles[view] ? view : 'overview';
    if(selected!==state.view)nodeTouchCleanup?.();
    emergencySession?.dispose(); emergencySession=null;
    tunnelSession?.dispose(); tunnelSession=null;
    cancelServerRefresh(); serverFetchVersion++;cancelNodeRefresh();nodeFetchVersion++;
    if(content.children.length && state.view) viewCache.set(state.view,[...content.childNodes]);
    content.replaceChildren(...(viewCache.get(selected)||[]));
    requests.abort(); Object.values(rankRequests).forEach(controller => controller?.abort()); requests = new AbortController();
    closeRankCalendar(); closeModal(true); closeAllSelects(); hideRankTooltip();
    state.view = selected;
    scope.getElementById('pageTitle').textContent = titles[selected];
    scope.getElementById('pageTitle').dir = 'rtl';
    loadView();
  }
  showView(state.view);
  return {
    showView,
    dispose() {
      stopPresence();
      document.removeEventListener('visibilitychange', onPresenceVisibility);
      window.removeEventListener('focus', refreshPresence);
      window.SpeedboxCopy?.reset();
      cancelPanelResources();document.removeEventListener('visibilitychange',onPanelResourceVisibility);
      nodeTouchCleanup?.();
      closeRankCalendar();
      nodeEditorDispose?.();nodeEditorDispose=null;
      emergencySession?.dispose(); emergencySession=null;
    tunnelSession?.dispose(); tunnelSession=null;
      disposed=true; viewCache.clear(); requests.abort(); Object.values(rankRequests).forEach(controller => controller?.abort()); timers.forEach(clearTimeout); selectObserver.disconnect();
      document.removeEventListener('click', onOutsideSelect); document.removeEventListener('keydown', onEscape);
      window.removeEventListener('scroll',hideRankTooltip,true); window.removeEventListener('resize',hideRankTooltip); rankTooltip.remove();
      root.removeEventListener('pointerover',entityTooltipEvent);root.removeEventListener('focusin',entityTooltipEvent);root.removeEventListener('pointerout',leaveEntityTooltip);root.removeEventListener('focusout',leaveEntityTooltip);document.removeEventListener('click',entityTooltipEvent);window.removeEventListener('scroll',hideEntityTooltip,true);window.removeEventListener('resize',hideEntityTooltip);hideEntityTooltip();entityTooltip.remove();
      mobileMedia.removeEventListener('change',updateNativeSelects);
      mobileMedia.removeEventListener('change',updateEntityLayout);
      overlay.remove(); document.body.style.overflow='';
    }
  };
}, formatBytes(value) {
  const units = ['B','KB','MB','GB','TB'];
  let amount = Number(value || 0);
  let unit = 0;
  while (amount >= 1024 && unit < units.length - 1) {
    amount /= 1024;
    unit++;
  }
  return `${amount.toFixed(unit ? 1 : 0)} ${units[unit]}`;
}};






