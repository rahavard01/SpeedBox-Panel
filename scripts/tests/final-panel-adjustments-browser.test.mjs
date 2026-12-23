// Production assets in a real browser with an isolated, mocked API.
// Optional SPEEDBOX_TEST_PLAYWRIGHT and SPEEDBOX_CHROMIUM_EXECUTABLE.
import { createServer } from 'node:http';
import { readFileSync, existsSync, mkdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
const { chromium } = await import(process.env.SPEEDBOX_TEST_PLAYWRIGHT || 'playwright');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = file => readFileSync(path.join(root, file), 'utf8');
const {version, panelRelease} = JSON.parse(read('package.json'));
const seenRelease = panelRelease?.revision ? `${version}:${panelRelease.revision}` : version;
const manifest = JSON.parse(read('public/build/manifest.json'));
const entry = manifest['resources/js/app.js'];
const template = read('resources/views/infrastructure.blade.php').match(/<template[^>]*>[\s\S]*<\/template>/)[0];
const scripts = ['jalali-calendar', 'node-editor', 'infrastructure-copy', 'tunnel-cdn', 'wattunnel', 'network-tunnels', 'tunnels', 'wireguard', 'emergency-configs', 'infrastructure', 'register-infrastructure', 'panel-tooltip', 'partner-statistics'];
const html = '<!doctype html><html lang="fa"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
  + entry.css.map(file => `<link rel="stylesheet" href="/build/${file}">`).join('')
  + ['panel-controls', 'wireguard', 'bot-faqs', 'branding', 'infrastructure', 'network-tunnels', 'tunnels', 'emergency-configs', 'partner-statistics', 'wide-layout', 'list-layout'].map(name => `<link rel="stylesheet" href="/speedbox/${name}.css">`).join('')
  + '</head><body><div id="app"></div>' + template + '<script id="__BOOTSTRAP__" type="application/json">{}</script>'
  + scripts.map(name => `<script src="/speedbox/${name}.js"></script>`).join('') + `<script type="module" src="/build/${entry.file}"></script></body></html>`;
const future = Math.floor(Date.now() / 1000) + 864000;
const accounts = Array.from({length:45}, (_,index) => ({id:index+1,email:`sample${index+1}@fixture.com`,plan_id:1,account_tariff_group_id:20,account_plan_name:'Sale B',account_group_type:'time',transfer_enable:60*1073741824,u:0,d:0,expired_at:future,banned:0,device_limit:2,created_at:index+1,online_count:0}));
Object.assign(accounts[0], {email:'alpha@fixture.com',reservation:{id:11,title:'Reserved'},account_tariff_group_id:10,account_plan_name:'Sale A'});
Object.assign(accounts[1], {email:'beta@fixture.com',plan_id:2,expired_at:1});
Object.assign(accounts[2], {email:'gamma@fixture.com',expired_at:future-9*86400,plan_id:2,account_tariff_group_id:10,account_plan_name:'Sale A'});
const salesPlans = [{id:10,name:'Sale A'},{id:20,name:'Sale B'}];
const mainPlans = [{id:1,name:'Main A'},{id:2,name:'Main B'}];
const serverRows = [{id:1,name:'Review Server',host:'192.0.2.1',ssh_user:'root',ssh_port:19022,status:'online',connection_status:'online',deployments:[],machine:{nodes_count:2,last_seen_at:future-864000,load_status:{cpu:12,mem:{total:4096,used:1024},disk:{total:40000,used:12000}}}}];
const nodeRows = [{id:1,name:'Review Node',host:'192.0.2.2',type:'vless',kernel:'xray',port:443,show:true,enabled:true,machine_id:1,machine:{name:'Review Server'},runtime:{online:true,online_users:2}}];
const planRows = [{id:1,name:'Review Plan',group_id:1,transfer_enable:60,speed_limit:10,device_limit:2,reset_traffic_method:2,users_count:3,active_users_count:2}];
const writes = [];
const server = createServer(async(req,res) => {
  const url = new URL(req.url, 'http://fixture.test');
  if (url.pathname.startsWith('/api/')) {
    let raw=''; for await (const chunk of req) raw+=chunk;
    const payload=raw?JSON.parse(raw):{};
    if(req.method!=='GET')writes.push({path:url.pathname,method:req.method,payload});
    const admin=String(req.headers.authorization).includes('admin');
    let data={data:[],count:0,status:'success'};
    const p=url.pathname.slice(4);
    if(p==='/user/panel')data={status:'success',user:{id:9,role:admin?1:2,name:'Review',email:'review@fixture.test',code:'fixture',credit:1000000}};
    else if(p==='/store')data={items:[
      {id:1,title:'Gift A',category:'Cards',kind:'text',stock:2,active:true},
      {id:2,title:'Pass B',category:'Passes',kind:'text',stock:2,active:true}
    ],pending:1,partners:[]};
    else if(p==='/store/orders')data={total:1,data:[{id:1,title:'Gift A',order_code:'SB-201',kind:'support',state:'ready',ticket_id:12,can_manage:true,paid_at:'2026-01-01T12:02:00Z',quantity:1,cost:2000,created_at:'2026-01-01T12:00:00Z'}]};
    else if(p==='/admin/partners')data={data:[{id:7,name:'Preview',code:'R7',active:true,credit:10000}],total:1,current_page:1,last_page:1};
    else if(p==='/admin/users')data={data:accounts,meta:{filters:{sales_plans:salesPlans,main_plans:mainPlans}}};
    else if(/^\/admin\/users\/\d+\/details$/.test(p))data={data:{...accounts[0],banned:0,u:0,d:0},plans:[]};
    else if(p==='/users')data=accounts;
    else if(p==='/users/by-token')data={data:[{id:2,email:'beta@fixture.com',expired_at:1}]};
    else if(p==='/settings/link-parts')data={data:{part1:'https://fixture.test',part2:'s',part3:''}};
    else if(p.endsWith('/online'))data={data:(payload.ids||[]).map(id=>({id,online_count:0,device_limit:2}))};
    else if(p==='/admin/infrastructure/tunnels')data={data:[],tests:[],servers:serverRows};
    else if(p==='/admin/infrastructure/servers')data={data:serverRows};
    else if(p==='/admin/infrastructure/nodes')data={data:nodeRows,meta:{kernel_capabilities:{protocols:{vless:['xray','singbox']}}}};
    else if(p==='/admin/infrastructure/plans')data={data:planRows};
    else if(p==='/admin/infrastructure/groups')data={data:[{id:1,name:'Access A'}]};
    else if(p==='/admin/infrastructure/machines')data={data:[{id:1,name:'Review Server'}]};
    else if(p.endsWith('/nodes/1/flags'))data={message:'Updated'};
    res.writeHead(200,{'Content-Type':'application/json'});res.end(JSON.stringify(data));return;
  }
  const file=path.resolve(root,'public','.'+decodeURIComponent(url.pathname));
  if(file.startsWith(path.join(root,'public')+path.sep)&&existsSync(file)&&path.extname(file)){
    const type={'.js':'text/javascript','.css':'text/css','.woff2':'font/woff2','.woff':'font/woff'}[path.extname(file)]||'application/octet-stream';
    res.writeHead(200,{'Content-Type':type});res.end(readFileSync(file));return;
  }
  if(path.extname(url.pathname)){res.writeHead(404);res.end();return;}
  res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'});res.end(html);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin=`http://127.0.0.1:${server.address().port}`;
const executablePath=process.env.SPEEDBOX_CHROMIUM_EXECUTABLE || process.env.SPEEDBOX_TEST_CHROME;
const browser=await chromium.launch({headless:true,...(executablePath?{executablePath}:{}),args:['--no-sandbox','--disable-dev-shm-usage','--disable-gpu']});
let checks=0;
const check=(value,message)=>{assert.ok(value,message);checks++;};
const errors=[];
let lastPage;
async function chooseUserFilter(dialog, index, value, label) {
  const field = dialog.locator('.field').nth(index);
  if (await field.locator('select').count()) await field.locator('select').selectOption(value);
  else { await field.locator('.invoice-custom-select__trigger').click(); await field.getByRole('button', {name:label,exact:true}).click(); }
}
async function checkRadius(locator, pixels, label) {
  const radii = await locator.evaluateAll(items => items.map(item => getComputedStyle(item).borderRadius));
  check(radii.length > 0 && radii.every(value => value === pixels + 'px'), label + ' corner radius: ' + radii.join(', '));
}
async function checkAccountLabels(page) {
  const labels = page.locator(':is(.reservation-users-table, .reservation-mobile-users) :is(.speedbox-online-count, .badge, .account-plan-badge, .account-service-badge, .expiry-badge):visible');
  await labels.first().waitFor();
  const results = await labels.evaluateAll(nodes => nodes.map(el => {
    const box = el.getBoundingClientRect(), css = getComputedStyle(el);
    const cell = el.closest('td,.mobile-info-box').getBoundingClientRect();
    const centered = [...el.querySelectorAll('i,svg,bdi')].every(child => {
      const rect = child.getBoundingClientRect();
      return Math.abs(rect.top + rect.height/2 - box.top - box.height/2) < 0.5;
    });
    return {
      sized: box.height === 24 && css.fontSize === '10px' && css.borderRadius === '8px',
      centered: centered && Math.abs(box.left + box.width/2 - cell.left - cell.width/2) <= 1,
      fits: box.width <= cell.width && el.scrollWidth <= el.clientWidth + 1,
    };
  }));
  check(results.length >= 5 && results.every(item => item.sized && item.centered && item.fits),
    'Account labels fit the row or card and center their text and icons');
}
const screenshot=async(page,name)=>{
  if(!process.env.SPEEDBOX_QA_ARTIFACT_DIR)return;
  mkdirSync(process.env.SPEEDBOX_QA_ARTIFACT_DIR,{recursive:true});
  await page.screenshot({path:path.join(process.env.SPEEDBOX_QA_ARTIFACT_DIR,name+'.png'),fullPage:true});
};
try {
  for(const width of [1280,390]){
    const context=await browser.newContext({viewport:{width,height:900}});
    await context.addInitScript(()=>{localStorage.setItem('token','fixture-admin');localStorage.setItem('user','{"id":9,"role":1,"code":"fixture"}');});
    const page=await context.newPage();lastPage=page;page.on('pageerror',error=>errors.push(error.message));
    page.setDefaultTimeout(10000);
    await page.goto(origin+'/admin/users');await page.locator('.users-table tbody tr').filter({hasText:'sample45'}).waitFor({state:'attached'});
    const closeUpdateNotice = page.locator('.update-modal-close');
    if (await closeUpdateNotice.isVisible()) await closeUpdateNotice.click();
    if(width<768){
      const filter=await page.locator('.account-status-options').boundingBox();
      const toolbar=await page.locator('.user-list-toolbar').boundingBox();
      const card=await page.locator('.mobile-card-row').first().boundingBox();
      check(Math.abs(card.width-toolbar.width)<1 && Math.abs(card.x-toolbar.x)<1,'Mobile controls align with user cards');
      check(filter.height===40 && Math.abs(filter.width-toolbar.width)<1,'Status strip matches the mobile toolbar');
      check(Math.abs(toolbar.y-filter.y-filter.height-20)<1,'Spacing between status and search');
      check(await page.locator('.account-status-options').evaluate(el=>el.scrollWidth>el.clientWidth &&
        getComputedStyle(el).overflowX==='auto' && [...el.children].every(b=>b.offsetTop===el.firstElementChild.offsetTop)),
        'Crowded account tabs stay scrollable on one line');
    }
    await page.locator('.pagination-wrapper button').nth(3).click();
    await page.locator('.users-table tbody tr').filter({hasText:'alpha'}).waitFor({state:'attached'});
    await checkAccountLabels(page);
    const expiry = page.locator('.expiry-badge:visible');
    const warning = await expiry.evaluateAll(items =>
      items.map(el => getComputedStyle(el).boxShadow));
    check(warning.some(value => value.includes('rgba(218, 114, 98, 0.6)')) &&
      warning.some(value => value.includes('rgba(255, 0, 0, 0.7)')), 'Distinct expiring and expired shadows');
    await checkRadius(page.locator('.user-list-filter-trigger:visible'), 10, 'Filter trigger');
    const initialTableTop=await page.locator('.table-toolbar').evaluate(el=>el.getBoundingClientRect().top+scrollY);
    await page.locator('.user-list-filter-trigger').click();
    const dialog=page.getByRole('dialog',{name:'فیلتر کاربران'});await dialog.waitFor();
    check(await dialog.locator('label').allTextContents().then(v=>v.join('|')==='طرح فروش|پلن اصلی'),'Exact filter names');
    check(Math.abs((await page.locator('.table-toolbar').evaluate(el=>el.getBoundingClientRect().top+scrollY))-initialTableTop)<1,'Opening filters does not shift the table');
    await chooseUserFilter(dialog,0,'10','Sale A');
    await chooseUserFilter(dialog,1,'2','Main B');
    await screenshot(page,'user-filters-'+width);
    await dialog.getByRole('button',{name:'اعمال',exact:true}).click();
    await page.locator('.users-table tbody tr').filter({hasText:'gamma'}).waitFor({state:'attached'});
    check(await page.locator('.users-table tbody tr').count()===1,'Sale and main-plan filters combine with AND');
    check((await page.locator('.pagination-wrapper').textContent()).includes('صفحه 1 از 1'),'Filtering resets pagination');
    check(await page.locator('.user-list-filter-count').textContent()==='2','Active filters are visible on the button');
    await page.locator('#userSearch').fill('alpha');
    await page.getByText('موردی یافت نشد',{exact:true}).first().waitFor({state:'attached'});
    await page.locator('#userSearch').fill('gamma');
    await page.locator('.users-table tbody tr').filter({hasText:'gamma'}).waitFor({state:'attached'});
    check(await page.locator('.users-table tbody tr').count()===1,'Text search composes with filters');
    await page.locator('.user-list-filter-trigger').click();
    await chooseUserFilter(dialog,0,'20','Sale B');
    await page.keyboard.press('Escape');
    check(await dialog.count()===0,'Escape closes the modal');
    check(await page.locator('.user-list-filter-trigger').evaluate(el=>el===document.activeElement),'Focus returns to the filter button');
    check((await page.locator('.users-table tbody').textContent()).includes('gamma'),'Closing without apply preserves filters');
    await page.locator('#userSearch').fill('');
    await page.locator('.user-list-filter-trigger').click();
    await dialog.getByRole('button',{name:'پاک‌کردن',exact:true}).click();
    await page.locator('.users-table tbody tr').filter({hasText:'sample45'}).waitFor({state:'attached'});
    check(await page.locator('.user-list-filter-count').count()===0,'Clear removes both filters');
    await page.locator('.user-list-filter-trigger').click();
    await chooseUserFilter(dialog,1,'2','Main B');
    await dialog.getByRole('button',{name:'اعمال',exact:true}).click();
    await page.locator('#userSearch').fill('1234567890abcdef1234567890abcdef');
    await page.locator('.users-table tbody tr').filter({hasText:'beta'}).waitFor({state:'attached'});
    check(await page.locator('.users-table tbody tr').count()===1,'Token search uses the listed account plan metadata');
    await page.getByRole('button',{name:'منقضی',exact:true}).click();
    check((await page.locator('.users-table tbody').textContent()).includes('beta'),'Status filter also composes with token and plan');
    await page.locator('.page-actions .btn-create-user2:visible, .user-list-toolbar .toolbar-actions .btn-create-user:visible').first().click();
    const create = page.locator('.account-create-form:visible');
    for(const mode of ['تکی','گروهی']){
      await create.getByRole('button',{name:mode,exact:true}).click();
      await create.evaluate(async el=>await Promise.allSettled(el.getAnimations({subtree:true}).filter(a=>Number.isFinite(a.effect.getComputedTiming().endTime)).map(a=>a.finished)));
      const balanced = await create.evaluate(modal=>{
        const tabs=modal.querySelector('.create-header .segmented').getBoundingClientRect();
        const actions=modal.querySelector('.create-actions');
        const row=actions.getBoundingClientRect(), edge=modal.getBoundingClientRect();
        const above=row.top-actions.previousElementSibling.getBoundingClientRect().bottom;
        const inset=tabs.top-edge.top;
        const style=getComputedStyle(modal);
        const bottom=parseFloat(style.paddingBottom)+parseFloat(style.borderBottomWidth);
        const top=parseFloat(style.paddingTop)+parseFloat(style.borderTopWidth);
        const unit=parseFloat(style.getPropertyValue('--account-unit'));
        return Math.abs(edge.bottom-row.bottom-bottom)<1 &&
          Math.abs(inset-top-(16*unit+1))<1 && Math.abs(above-(20*unit+1+18*unit))<1;
      });
      check(balanced,'Create user card insets and action spacing in '+mode);
    }
    await create.locator('.form-cancel').click();
    const alignedEdges = async (control,card) => {
      const [a,b]=await Promise.all([control.boundingBox(),card.boundingBox()]);
      return a && b && Math.abs(a.x-b.x)<1 && Math.abs(a.x+a.width-b.x-b.width)<1;
    };
    const checkPair = async (row,container,viewport) => {
      await row.evaluate(async el=>{
        const dialog=el.closest('.create-modal,.infrastructure-modal') || el;
        await Promise.allSettled(dialog.getAnimations({subtree:true})
          .filter(a=>Number.isFinite(a.effect.getComputedTiming().endTime)).map(a=>a.finished));
      });
      check(await alignedEdges(row,container),'Action row fills the form at '+viewport);
      const spacing=await row.evaluate(el=>{
        const rect=node=>node.getBoundingClientRect();
        const review=el.closest('.actions-row');
        const card=review?.closest('.final-result1') || el.closest('.create-modal,.infrastructure-modal');
        const above=(review || el).previousElementSibling;
        const gap=rect(el).top-rect(above).bottom;
        const bottom=rect(card).bottom-rect(el).bottom-parseFloat(getComputedStyle(card).borderBottomWidth);
        const top=review ? rect(card.querySelector('.edit-form')).top-rect(card).top-parseFloat(getComputedStyle(card).borderTopWidth) : gap;
        const inset=rect(el.querySelector('button')).height/2;
        return [top,gap,bottom].map(space=>space-inset);
      });
      check(spacing.every(n=>Math.abs(n)<1),'Spacing matches half a button height at '+viewport+' ('+spacing.join(', ')+')');
      const buttons=await row.locator(':scope > button').evaluateAll(items=>items.map(button=>{
        const rect=button.getBoundingClientRect();
        return [rect.width,rect.height,parseFloat(getComputedStyle(button).fontSize),button.scrollWidth-button.clientWidth];
      }));
      const [a,b]=buttons;
      check(buttons.length===2 && Math.abs(a[0]-b[0])<1 && Math.abs(a[1]-b[1])<1 &&
        Math.abs(a[2]-b[2])<0.1 && a[2]<=18 && a[3]<=1 && b[3]<=1,
        'Paired actions share dimensions and type size without overflow at '+viewport);
    };
    await page.goto(origin+'/admin/users');
    const operation=page.locator('.account-operation-modal');
    // Edit, reset UUID and delete. Each dialog must be dismissible without submitting.
    for(const index of [0,1,4]){
      await page.locator('.account-actions-trigger:visible').first().click();
      await page.locator('.account-actions-menu [role=menuitem]:visible').nth(index).click();
      await operation.locator('.operation-footer button.cancel').waitFor();
      await checkPair(operation.locator('.operation-footer'),operation.locator('.modal-fields'),width);
      if(index===1 && width===390){
        await page.setViewportSize({width:320,height:900});
        await checkPair(operation.locator('.operation-footer'),operation.locator('.modal-fields'),320);
        await page.setViewportSize({width,height:900});
      }
      await operation.locator('.operation-footer button.cancel').click();
      await operation.waitFor({state:'hidden'});
    }
    for(const [view,name] of [['servers','Review Server'],['nodes','Review Node'],['plans','Review Plan']]){
      await page.goto(origin+'/admin/infrastructure/'+view);
      const item=page.locator(width<768?'.entity-mobile-card':'.entity-list-shell tbody tr').filter({hasText:name});
      await item.waitFor();
      const dialog=page.locator('.infrastructure-modal:visible');
      if(view==='servers'){
        await item.locator('[data-server-log]').click();
        const close=dialog.locator('.form-actions > .cancel:only-child');
        await close.waitFor();
        check(await close.evaluate(el=>parseFloat(getComputedStyle(el).paddingInlineStart)>=20),
          'Standalone close retains viewer padding at '+width);
        await close.click();
      }
      await item.locator('.entity-delete').click();
      const cancel=dialog.locator('.form-actions > [data-close]');
      await cancel.waitFor();
      await checkPair(dialog.locator('.form-actions'),dialog.locator('.modal-fields'),width);
      check(await cancel.innerText()==='انصراف',view+' confirms with Cancel');
      await cancel.click();
      await dialog.waitFor({state:'hidden'});
      check(await item.count()===1,view+' contains a single interactive rendering');
      if(width<768){
        check(await page.locator('.entity-list-shell table').count()===0,view+' mobile cards do not depend on table elements');
        check(await item.locator('.entity-card-label').count()>0,view+' has real visible field labels');
        const fields=await item.locator('.entity-card-field').evaluateAll(nodes=>nodes.map(el=>({text:el.textContent.trim(),height:el.getBoundingClientRect().height,visible:getComputedStyle(el).visibility,display:getComputedStyle(el).display})));
        check(fields.every(field=>field.text&&field.height>0&&field.visible==='visible'&&field.display!=='none'),view+' information fields render');
        check((await item.boundingBox()).height<850,view+' height follows content without the blank screen');
        const geometry=await item.locator('.entity-card-actions').evaluate(footer=>{
          const bounds=footer.getBoundingClientRect();
          const rows=new Map();
          let fits=true;
          for(const button of footer.querySelectorAll('button')){
            const r=button.getBoundingClientRect(), top=Math.round(r.top);
            rows.set(top,(rows.get(top)||0)+1);
            fits &&= r.left>=bounds.left-1 && r.right<=bounds.right+1 && r.height>=40;
          }
          return {fits,counts:[...rows.values()].join(',')};
        });
        const search=await page.locator('.entity-toolbar input.search').boundingBox();
        const row=await item.boundingBox();
        check(Math.abs(search.width-row.width)<1 && Math.abs(search.x-row.x)<1,view+' search matches card edges');
        check(geometry.fits && geometry.counts===({servers:'3,2',nodes:'3',plans:'2'})[view],view+' balanced mobile actions');
        await screenshot(page,'mobile-'+view);
      }else check(await page.locator('.entity-card-list').count()===0,view+' desktop keeps its table');
      if(view==='nodes'){
        await item.locator('[data-node-show]').uncheck();
        await page.waitForTimeout(100);
        check(writes.some(w=>w.path.endsWith('/nodes/1/flags')&&w.payload.show===false),'Mobile/desktop node switch keeps its API action');
        await page.locator('.entity-toolbar .primary:visible').first().click();
        const nodeForm=page.locator('#nodeEditorForm');
        const protocol=nodeForm.locator('.protocol-select .invoice-custom-select__trigger');
        const nodeCard=nodeForm.locator('.node-editor-scroll');
        await protocol.waitFor();
        check(await alignedEdges(protocol,nodeCard),'Protocol selector aligns with the node card');
        if(width<768){
          const native=nodeForm.locator('select[data-protocol-picker]');
          check(await alignedEdges(native,nodeCard),'Native protocol touch target matches the node card');
          await native.selectOption({index:1});
          check(await alignedEdges(protocol,nodeCard),'Protocol changes preserve the picker width');
        }else{
          await protocol.click();
          check(await alignedEdges(nodeForm.locator('.protocol-select .invoice-custom-select__menu'),nodeCard),
            'The open protocol menu matches the node card');
          await protocol.click();
        }
        await page.keyboard.press('Escape');
      }
      if(view==='servers'){
        await item.locator('[data-server-edit]').click();
        await page.locator('#serverForm').waitFor();
        check(await page.locator('#serverForm input[name="name"]').inputValue()===name,'Server edit retains the selected record');
        for(const viewport of width<768?[width]:[1920,2560,width]){
          await page.setViewportSize({width:viewport,height:900});
          await checkPair(page.locator('#serverForm .form-actions'),page.locator('#serverForm .modal-fields'),viewport);
        }
        check(await page.locator('#serverForm').evaluate(form=>form.scrollWidth<=form.clientWidth+1),
          'The hidden native selector does not create horizontal scrolling');
        await page.keyboard.press('Escape');
      }
    }
    await page.setViewportSize({width:width<768?1280:390,height:900});
    await page.locator(width<768?'.entity-list-shell table':'.entity-card-list').waitFor();
    check(true,'Crossing the breakpoint rebuilds the current view');
    await page.setViewportSize({width,height:900});
    await page.goto(origin+'/admin/partners');
    const partnerButtons=page.locator('.panel-row-action:is(.entity-edit,.entity-delete):visible');
    await partnerButtons.first().waitFor();
    check(await partnerButtons.evaluateAll(items=>items.length===2 &&
      items.every(b=>!b.hasAttribute('title')&&!b.hasAttribute('data-sb-tooltip'))),
      'Labeled partner actions have no duplicate tooltip at '+width);
    await page.locator('.page-actions .btn-create-user2:visible, .toolbar-actions .btn-create-user:visible').filter({hasText:'نماینده جدید'}).click();
    const partnerCard=page.locator('.create-modal > .final-result2--create');
    const partnerActions=page.locator('.create-modal > .final-result2--create + .paired-actions');
    await partnerActions.waitFor();
    for(const viewport of width<768?[width]:[1366,1440,1920,2560,width]){
      await page.setViewportSize({width:viewport,height:1100});
      await checkPair(partnerActions,partnerCard,viewport);
    }
    await partnerActions.locator('.form-cancel').click();
    await page.setViewportSize({width,height:900});
    await page.goto(origin+'/admin/store');
    const catalog=page.locator('.center-box .store-root').first();
    await catalog.locator('.categories button').filter({hasText:'Cards'}).click();
    const productSearch=catalog.locator('.store-toolbar:not(.orders) input[type=search]');
    await productSearch.fill('Gift');
    const trigger=catalog.locator(width<768?'.store-orders-link':'.store-toolbar .user-list-filter-trigger');
    if(width<768){
      const [category,orders,search,row]=await Promise.all([
        catalog.locator('.categories'),trigger,productSearch,catalog.locator('.mobile-card-row').first()
      ].map(el=>el.boundingBox()));
      check(category.y<orders.y && orders.y<search.y,'Orders follows categories and precedes search');
      check([category,orders,search].every(b=>Math.abs(b.width-row.width)<1 && Math.abs(b.x-row.x)<1),'Store controls align with cards');
    }
    await trigger.click();
    const storeDialog=page.locator('dialog[open]');
    const orderQuery=storeDialog.locator('input[type=search]');
    await Promise.all([
      page.waitForResponse(res=>res.url().includes('/store/orders?') && res.url().includes('SB-201')),
      orderQuery.fill('SB-201')
    ]);
    await checkRadius(storeDialog.locator('.chip:visible'), 8, 'Order status labels');
    await checkRadius(storeDialog.locator('.view-btn:visible'), width < 768 ? 13 : 10, 'Order list actions');
    await storeDialog.locator('.view-btn:visible').first().click();
    await storeDialog.locator('#store-title').waitFor();
    check(await storeDialog.count()===1 && page.url()===origin+'/admin/store','Order details reuse the same dialog without navigating');
    await checkRadius(storeDialog.locator('.delivery-actions button, .back-button a:visible'), 12, 'Order detail actions');
    const history=storeDialog.locator('.order-history');
    check(await history.locator('dl').isHidden(),'Order history starts collapsed');
    check(await storeDialog.locator('.chip:visible').innerText()==='در انتظار تحویل','Paid support order awaits actual delivery');
    await history.locator('summary').click();
    check(await history.locator('dl').isVisible() && (await history.innerText()).includes('تأیید پرداخت'),'Payment history stays available');
    await history.locator('summary').click();
    const balanced=await storeDialog.locator('.delivery-actions button').evaluateAll(buttons=>{
      const first=buttons[0];
      return buttons.length===3 && buttons.every(btn=>btn.offsetTop===first.offsetTop &&
        btn.offsetHeight===first.offsetHeight && Math.abs(btn.offsetWidth-first.offsetWidth)<=1 &&
        btn.scrollWidth<=btn.clientWidth+1);
    });
    check(balanced,'Order actions share a row and fit their labels');
    for(const viewport of width<768?[width]:[1920,2560,width]){
      await page.setViewportSize({width:viewport,height:900});
      check(await storeDialog.locator('#store-editor').evaluate(form=>{
        const note=form.querySelector('.store-guide');
        const row=form.querySelector('.delivery-actions');
        const box=form.getBoundingClientRect(), buttons=row.getBoundingClientRect();
        const gap=buttons.top-note.getBoundingClientRect().bottom;
        const inset=row.querySelector('button').getBoundingClientRect().height/2;
        const bottom=box.bottom-buttons.bottom-parseFloat(getComputedStyle(form).borderBottomWidth);
        return row===form.lastElementChild && Math.abs(gap-inset)<1 &&
          Math.abs(bottom-inset)<1 && Math.abs(buttons.width-note.getBoundingClientRect().width)<1;
      }),'Order guidance precedes the full-width action row with balanced spacing at '+viewport);
    }
    const closeDetails=storeDialog.locator('.back-button a:visible');
    check(await closeDetails.innerText()==='بستن','Detail uses the standard close label');
    await closeDetails.click();
    check(await orderQuery.inputValue()==='SB-201','Order query survives returning from details');
    await page.keyboard.press('Escape');
    await storeDialog.waitFor({state:'detached'});
    check(await productSearch.inputValue()==='Gift' && await catalog.locator('.categories .active').innerText()==='Cards','Catalog filters survive closing orders');
    check(await trigger.evaluate(btn=>btn===document.activeElement),'Focus returns to the orders trigger');
    // Footer controls are outside the field card, but still submit that form.
    const addProduct = catalog.locator('button:visible').filter({hasText:'افزودن محصول'});
    const editor = page.locator('dialog[open] #store-editor');
    const footer = page.locator('dialog[open] #store-editor + .paired-actions');
    const saveProduct = footer.locator('button[type=submit]');
    const savedProducts = () => writes.filter(w=>w.path==='/api/store/products');
    const initialSaves = savedProducts().length;
    await addProduct.click();
    await footer.waitFor();
    for(const viewport of width<768?[width]:[1366,1367,1920,2560,width]){
      await page.setViewportSize({width:viewport,height:900});
      await checkPair(footer,editor,viewport);
    }
    check(await saveProduct.evaluate(b=>b.form===b.parentElement.previousElementSibling),
      'The external submit button belongs to the product form');
    const [fields,save,cancel] = await Promise.all([editor,saveProduct,footer.locator('.form-cancel')].map(el=>el.boundingBox()));
    check(Math.abs(save.y-fields.y-fields.height-save.height/2)<1 && save.y===cancel.y &&
      Math.abs(save.width-cancel.width)<=1 && save.x>cancel.x && save.height===cancel.height,
      'Equal RTL actions sit below the field card at the server editor spacing');
    await saveProduct.click();
    check(await editor.evaluate(f=>!f.checkValidity()) && savedProducts().length===initialSaves,
      'Required fields block submissions from the external footer');
    await footer.locator('.form-cancel').click();
    await editor.waitFor({state:'detached'});
    check(savedProducts().length===initialSaves,'Cancel dismisses the editor without writing');
    await addProduct.click();
    await editor.locator('input[required]').first().fill('Test product');
    await editor.locator('input[list=store-categories]').fill('Cards');
    await editor.locator('input[inputmode=numeric]').first().fill('50000');
    await Promise.all([page.waitForResponse(r=>r.url().endsWith('/store/products')),saveProduct.click()]);
    await editor.waitFor({state:'detached'});
    check(savedProducts().length===initialSaves+1 && savedProducts().at(-1).payload.title==='Test product',
      'Valid input is submitted exactly once');
    // The wide-layout rules at 1367px used to shrink approval buttons to their labels.
    {
      const referral={id:1,status:'pending',referee_code:'R24',referrer_code:'R12',referee_email:'demo@example.com'};
      await page.route('**/api/admin/referrals**',route=>{
        const detail=new URL(route.request().url()).pathname.endsWith('/1');
        return route.fulfill({json:detail?{ok:true,item:referral}:{ok:true,items:[referral]}});
      });
      const receipt={id:1,status:'pending',amount:100000,name:'Demo',code:'R24'};
      await page.route('**/api/admin/wallet/receipts**',route=>{
        const detail=new URL(route.request().url()).pathname.endsWith('/1');
        return route.fulfill({json:{data:detail?receipt:[receipt]}});
      });
      for(const path of ['/admin/requests','/admin/deposits']){
        await page.goto(origin+path);
        await page.getByRole('button',{name:'بررسی',exact:true}).first().click();
        const review=page.locator('.create-modal .actions-row');
        await review.waitFor();
        for(const viewport of width<768?[width]:[1366,1367,1920,2560]){
          await page.setViewportSize({width:viewport,height:900});
          await checkPair(review.locator('.edit-input'),review,viewport);
        }
      }
      await page.setViewportSize({width,height:900});
    }
    // Hold the response so the check cannot pass just because the API was fast.
    await page.route('**/api/admin/partner-campaigns',route=>route.fulfill({json:{items:[]}}));
    let release, attempts=0;
    const gate=new Promise(resolve=>{release=resolve});
    await page.route('**/api/admin/partner-campaigns/report?*',async route=>{
      if(++attempts===1){
        await gate;
        return route.fulfill({json:{summary:{}}});
      }
      await route.fulfill({json:{summary:{charges:3,topups:500,charge_reward:50,invites:0,active:0,referral_reward:0,league_reward:0,spent:50}}});
    });
    await page.goto(origin+'/admin/partner-campaigns');
    await page.getByRole('button',{name:'گزارشات',exact:true}).click();
    const report=page.locator('dialog[open] .growth-report-list');
    try {
      const loading=page.locator('dialog[open] .campaign-report-feedback [role=status]');
      await loading.waitFor();
      check(await report.count()===0,'No zero-valued report is visible while waiting');
      check(await loading.locator('.fa-spin').count()===1 && (await loading.innerText()).includes('در حال بارگذاری'),'Standard loading feedback');
    } finally { release(); }
    await page.locator('dialog[open] .campaign-report-feedback [role=alert]').waitFor();
    check(await report.count()===0,'A malformed response is never rendered as zero totals');
    await page.getByRole('button',{name:'تلاش مجدد',exact:true}).click();
    await page.locator('dialog[open] .growth-report-list[aria-busy=false]').waitFor();
    check(await report.locator('dt').count()===8,'Retry restores all report rows');
    check(await report.locator('dd').nth(1).innerText()==='۳','Retry fills the same report with actual totals');
    await context.close();
  }
  // Local-only tunnel fixtures exercise the same wizard as the panel without
  // creating a tunnel. Check the actual control bounds, not just CSS classes.
  {
    const context = await browser.newContext({viewport:{width:390,height:900}});
    await context.addInitScript(seenRelease=>{
      localStorage.setItem('token','fixture-admin');
      localStorage.setItem('user','{"id":9,"role":1,"code":"fixture"}');
      localStorage.setItem('panel_seen_version',seenRelease);
    },seenRelease);
    const page = await context.newPage();
    lastPage = page;
    page.on('pageerror', error=>errors.push(error.message));
    page.setDefaultTimeout(10000);
    const route = origin+'/admin/infrastructure/tunnels';
    const nav = page.locator('.tunnel-modal .network-navigation:visible');
    const verify = async (stage, count) => {
      await nav.waitFor();
      await checkRadius(nav.locator('button:visible'), 12, 'Tunnel form actions');
      for (const width of [320,360,390,768,1366]) {
        await page.setViewportSize({width,height:900});
        await nav.evaluate(async el=>{
          await document.fonts.ready;
          await Promise.allSettled(el.closest('.modal-backdrop').getAnimations({subtree:true})
            .filter(a=>a.effect.getComputedTiming().endTime<1000).map(a=>a.finished));
        });
        check(await nav.evaluate(el=>{
          const rect=el.getBoundingClientRect(), fields=el.previousElementSibling.getBoundingClientRect();
          return Math.abs(rect.x-fields.x)<1 && Math.abs(rect.width-fields.width)<1;
        }),stage+' navigation aligns with the fields at '+width);
        const boxes = await nav.locator('button').evaluateAll(buttons=>buttons.map(b=>{
          const {width,height,top} = b.getBoundingClientRect();
          const text = document.createRange();
          text.selectNodeContents(b);
          return {width,height,top,lines:text.getClientRects().length,overflow:b.scrollWidth-b.clientWidth};
        }));
        const rows = new Set(boxes.map(b=>b.top));
        const label = stage+' at '+width;
        check(boxes.length===count && rows.size===(count===4 && width<768 ? 2 : 1),label+' rows');
        check(boxes.every(b=>b.lines===1 && b.height>=40 && b.overflow<=1 &&
          Math.abs(boxes[0].width-b.width)<1 && boxes.filter(x=>x.top===b.top).length===count/rows.size),
          label+' balanced buttons '+JSON.stringify(boxes));
      }
      await page.setViewportSize({width:390,height:900});
    };
    await page.goto(route);
    await page.locator('[data-new-tunnel]:visible').first().click();
    await page.locator('[data-engine="backpack"]').click();
    await nav.locator('[data-go-servers]').waitFor();
    await nav.locator('[data-close]').click();
    await page.setViewportSize({width:1280,height:900});
    await page.goto(route+'?tunnel_preview=full');
    const menu=page.locator('.tunnel-actions > summary:visible').first();
    await menu.click();
    await page.mouse.move(0,0);
    const menuPaint=await page.locator('.tunnel-actions[open] button[data-tunnel-action="logs"]').evaluate(el=>{
      const paint=button=>{
        const css=getComputedStyle(button);
        return [css.backgroundColor,css.backgroundImage,css.border].join('|');
      };
      return paint(el)===paint(el.previousElementSibling);
    });
    check(menuPaint,'Tunnel log entry uses the surrounding menu style');
    await menu.click();
    await page.setViewportSize({width:390,height:900});
    for (const engine of ['backpack','gost','gre','wattunnel']) {
      await page.locator('[data-new-tunnel]:visible').first().click();
      await page.locator('.network-engine-choice[data-engine="'+engine+'"]').click();
      const form = page.locator('[data-test-form],[data-network-test]');
      await form.waitFor();
      check(!(await form.innerText()).includes('مدیریت سرورها'),engine+' no setup prompt with available servers');
      const selectServers = async () => {
        await form.locator('select[name=iran_server_id]').selectOption('901',{force:true});
        await form.locator('select[name=foreign_server_id]').selectOption('902',{force:true});
      };
      await verify(engine+' choice',4);
      await selectServers();
      await nav.locator('.tunnel-create-untested').click();
      await nav.locator('.network-back').waitFor();
      await verify(engine+' manual',3);
      await nav.locator('.network-back').click();
      await form.waitFor();
      await selectServers();
      await nav.locator('.primary').click();
      const result = form.locator('[data-select-result]:enabled,[data-select-network-result]:enabled').first();
      await result.waitFor();
      await verify(engine+' results',4);
      await result.click();
      await nav.locator('.network-back').waitFor();
      await verify(engine+' setup',3);
      await nav.locator('[data-close]').click();
    }
    await context.close();
  }
  const partner=await browser.newContext();
  await partner.addInitScript(()=>{localStorage.setItem('token','fixture-partner');localStorage.setItem('user','{"id":8,"role":2,"code":"fixture"}');});
  const page=await partner.newPage();await page.goto(origin+'/panel/users');await page.locator('.users-table').waitFor({state:'attached'});
  check(await page.locator('.user-list-filter-trigger').count()===0,'The new filters are admin-only');
  await checkAccountLabels(page);
  await page.setViewportSize({width:320,height:900});
  await checkAccountLabels(page);
  await partner.close();
  check(errors.length===0,'No browser runtime errors: '+errors.join('; '));
  console.log(`PASS: ${checks} production-browser filter, mobile-card and tunnel checks.`);
} catch(error) {
  console.error(JSON.stringify({errors,url:lastPage?.url(),text:await lastPage?.locator('body').textContent().catch(()=>'' )}));
  if(lastPage)await screenshot(lastPage,'failure');
  throw error;
} finally {await browser.close();await new Promise(resolve=>server.close(resolve));}

