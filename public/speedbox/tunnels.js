/* BackPack tunnel management. Uses the existing authenticated infrastructure API. */
window.SpeedboxTunnels = (() => {
  const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const clone=v=>JSON.parse(JSON.stringify(v));
  const active=o=>o&&['queued','running'].includes(o.status);
  const progress=o=>{
    const value=Math.max(0,Math.min(100,Number(o?.progress)||0));
    return `<div class="deployment-progress ${esc(o?.status||'running')}"><small class="progress-value" dir="ltr">${Math.round(value).toLocaleString('fa-IR')}٪</small><div class="progress" role="progressbar" aria-label="پیشرفت عملیات" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${value}"><span style="width:${value}%"></span></div></div>`;
  };
  const labels={queued:'در صف',running:'در حال اجرا',checking:'در حال بررسی',degraded:'نیازمند بررسی',connected:'متصل',degraded:'نیازمند بررسی',offline:'قطع',stopped:'متوقف',needs_review:'نیازمند بررسی',deleted:'حذف شده',failed:'ناموفق',succeeded:'انجام شد',cancelled:'متوقف شد',completed:'تکمیل شد',ok:'موفق',unstable:'ناپایدار',down:'ناموفق',skipped:'بررسی نشده',testing:'در حال بررسی'};
  const badge=(s,text=labels[s]||'نامشخص')=>`<span class="tunnel-badge tunnel-${esc(s)}">${esc(text)}</span>`;
  const bytes=v=>{if(v===undefined||v===null)return '—';let n=Number(v),i=0;const u=['B','KB','MB','GB','TB'];while(n>=1024&&i<4){n/=1024;i++;}return n.toFixed(i?1:0)+' '+u[i];};
  const methodLabel=row=>window.SpeedboxNetworkTunnels.methodLabel({...row,engine:'backpack'});
  const methodSummary=(row,pair,actions='')=>window.SpeedboxNetworkTunnels.methodSummary({...row,engine:'backpack'},pair,actions);
  const numeric=(v,unit)=>v>0?`<bdi dir="ltr">${Number(v).toLocaleString('en-US',{maximumFractionDigits:1})} ${unit}</bdi>`:'—';
  const linkIcon='<svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16m-4-4 4 4-4 4M20 17H4m4-4-4 4 4 4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';

  const endpoint=(host,port,end)=>`${String(host).includes(':')&&!String(host).startsWith('[')?'['+host+']':host}:${port}${Number(end??port)>Number(port)?'–'+end:''}`;
  const clock=d=>d.toLocaleTimeString('fa-IR',{hour:'2-digit',minute:'2-digit',hour12:false,timeZone:'Asia/Tehran'});
  const calendar=d=>d.toLocaleDateString('fa-IR',{timeZone:'Asia/Tehran'});
  const timeText=stamp=>{const d=new Date(stamp*1000);return '\u2066'+calendar(d)+' — '+clock(d)+'\u2069';};
  const timeValue=stamp=>{
    if(!stamp)return '<span class="tunnel-muted">—</span>';
    const d=new Date(stamp*1000);
    return `<time class="tunnel-time-value" dir="rtl" datetime="${d.toISOString()}"><bdi dir="ltr">${clock(d)}</bdi><span aria-hidden="true">—</span><bdi dir="ltr">${calendar(d)}</bdi></time>`;
  };
  const checkedTime=stamp=>`<div class="tunnel-checked-time"><span>آخرین بررسی</span>${timeValue(stamp)}</div>`;

  // Opt-in localhost-only visual fixtures. No request ever reaches the real API.
  function previewBackend(mode,currentServers=null){
    const stamp=()=>Math.floor(Date.now()/1000),iso=()=>new Date().toISOString();
    const servers=[{id:901,name:'نمایشی — ایران رسپینا',host:'192.0.2.10',machine_id:901},{id:902,name:'نمایشی — خارج آلمان',host:'192.0.2.20',machine_id:902},{id:903,name:'نمایشی — خارج فنلاند',host:'192.0.2.30',machine_id:903},{id:904,name:'نمایشی — ایران پیشگامان',host:'198.51.100.10',machine_id:904},{id:905,name:'نمایشی — خارج هلند',host:'198.51.100.20',machine_id:905}];
    const watDefaults={engine:'wattunnel',version:'2.10.9-sb3',name:'',iran_server_id:null,foreign_server_id:null,public_host:'',peer_host:'',local_endpoint:'',address_source:'servers',ip_family:'ipv4',transport:'icmp',reverse:false,protocol:'both',tunnel_port:4443,mappings:[{public_port:443,public_end:443,target_port:443,target_end:443}],mtu:0,conns:8,sessions:1,lanes:4,icmp_type:'echo',fec:'off',max_mbps:0,tcp_cc:'system',path:'/wat',sni:'',tls_pin:'',fingerprint:'go',host_header:'',tls_small_ch:false,tls_frag:0,hedge:false,ping_every:2,udp_idle:60,monitor:true,monitor_interval:15,restart_hours:0};
    const raw=[['reverse','wss','ok',60,42,38,32],['reverse','pck','ok',60,49,31,26],['reverse','tcp','unstable',38,74,12,9],['reverse','tcpmux','unstable',32,87,8,6],['reverse','ws','down',0,0,0,0],['reverse','quic','skipped',0,0,0,0],['direct','xdi','ok',60,57,24,20]];
    const rows=raw.map(([kind,transport,status,ok,rtt,download,upload],i)=>({id:`normal:${kind}:${transport}`,label:`${kind==='reverse'?'Reverse':'Direct'} ${transport.toUpperCase()}`,kind,transport,status,ok,total:60,rtt,download,upload,orientation:'normal',measurement:'round_trip_1mib',speed:download,selectable:['ok','unstable'].includes(status),cdn_selectable:kind==='reverse'&&['ws','wss','wsmux','wssmux'].includes(transport),recommended:i===0,reason:status==='skipped'?'نمونهٔ نمایشیِ روشی که آمادهٔ آزمایش نبوده است.':''}));
    rows.push({id:'swapped:reverse:tcp',label:'Reverse TCP',kind:'reverse',transport:'tcp',status:'ok',ok:60,total:60,rtt:52,download:22,upload:18,orientation:'swapped',measurement:'round_trip_1mib',speed:22,selectable:true,recommended:false,reason:''});
    const tests=[{id:701,iran_server_id:901,foreign_server_id:902,compare_both:true,status:'completed',results:rows,message:'نتایج نمونه برای بررسی ظاهر؛ هیچ تست شبکه‌ای اجرا نشده است.',created_at:iso()},{id:702,iran_server_id:904,foreign_server_id:905,compare_both:false,status:'failed',results:[],message:'نمونهٔ نمایشیِ تست ناموفق.',created_at:new Date(Date.now()-3600000).toISOString()}];
    const hosts=Object.fromEntries(servers.map((s,i)=>[s.id,{checked_at:stamp(),optimized:i%2===0,installed:true,compatible:true,up_to_date:i%2===0,version:i%2===0?'v1.8.5':'v1.8.4',target_version:'v1.8.5',reserved_ports_ok:true,limits_ok:true}]));
    const end=(connected=true,active=true)=>({active,checked_at:stamp(),metrics:{connected,bytes_in:1288490188,bytes_out:536870912,taken:iso()},targets:{'5790':true}});
    const make=(id,name,a,b,transport,status,port)=>({id,name,iran_server_id:a,foreign_server_id:b,iran:servers.find(s=>s.id===a),foreign:servers.find(s=>s.id===b),kind:'reverse',transport,orientation:'normal',status,message:'دادهٔ نمایشی برای بررسی ظاهر کارت و جزئیات تونل.',settings:{name,public_host:servers.find(s=>s.id===a).host,peer_host:'',tunnel_port:port,accept_udp:false,mappings:[{public_port:port+1,target_port:5790}]},remote_status:{iran:end(status==='connected',status!=='stopped'),foreign:end(status==='connected',status!=='stopped')},nodes:[{id:801,name:'نود نمایشی',host:'192.0.2.10',port:String(port+1),server_port:5790,machine_id:b}],operation:null});
    let tunnels=mode==='empty'?[]:[make(601,'نمایشی — رسپینا به آلمان',901,902,'wss','connected',8443),make(602,'نمایشی — رسپینا به فنلاند',901,903,'pck','offline',8744),make(603,'نمایشی — پیشگامان به هلند',904,905,'tcp','stopped',7435),make(604,'نمایشی — نام طولانی برای بررسی شکست متن در کارت تونل ایران و خارج',904,902,'tcpmux','needs_review',9443)];
    const cdnScenario=new URLSearchParams(location.search).get('tunnel_cdn_result')||'success';
    const cdnTests=new Map();
    if(mode==='cdn'){
      rows.push(...['wsmux','wssmux'].map(transport=>({id:'normal:reverse:'+transport,label:'Reverse '+transport.toUpperCase(),kind:'reverse',transport,orientation:'normal',status:'down',ok:0,total:60,selectable:false,cdn_selectable:true})));
      const fixtures=[['backpack','wss','normal','dns'],['backpack','wssmux','swapped','content'],['wattunnel','ws','normal','none'],['wattunnel','wss','normal','file'],['wattunnel','grpc','normal','http']];
      for(const [i,[engine,transport,orientation,cert_mode]] of fixtures.entries()){
        const t=make(610+i,'نمایشی CDN — '+engine+' '+transport.toUpperCase(),901,902,transport,i===4?'needs_review':'connected',18443+i);
        t.engine=engine;t.orientation=orientation;t.kind=engine==='wattunnel'?'direct':'reverse';t.settings.tunnel_port=transport==='ws'?8080:8443;
        t.settings={...(engine==='wattunnel'?clone(watDefaults):{}),...t.settings,iran_server_id:901,foreign_server_id:902,engine,transport,reverse:false,connection_mode:'cdn',cdn:{domain:'tunnel.example.com',port:transport==='ws'?8080:8443,edge_ip:'',cert_config:{cert_mode,cert_content:cert_mode==='content'?'-----BEGIN CERTIFICATE-----\nنمونهٔ نمایشی؛ گواهی واقعی نیست.\n-----END CERTIFICATE-----':'',has_saved_secret:true,...(cert_mode==='dns'?{saved_dns_fields:['ARVANCLOUD_API_KEY'],saved_dns_previews:{ARVANCLOUD_API_KEY:'demo********-key'}}:{}),dns_provider:'arvancloud',email:'demo@example.com',http_port:80,cert_file:'/etc/example/fullchain.pem',key_file:'/etc/example/privkey.pem'}}};
        const listener=engine==='wattunnel'||orientation==='swapped'?'foreign':'iran',dialer=listener==='iran'?'foreign':'iran';
        if(engine==='wattunnel')for(const side of ['iran','foreign'])Object.assign(t.remote_status[side],{connected:i!==4,traffic_available:true,totals:{rx:1073741824,tx:536870912}});
        t.remote_status[listener].cdn={expires_at:stamp()+(i===4?-86400:60*86400)};
        t.remote_status[dialer].cdn={cdn_verified:i!==4,peer_addresses:i===4?[]:['198.51.100.80'],checked_at:stamp()};tunnels.push(t);
      }
    }
    const networkDefaults={"engine":"gost","name":"","iran_server_id":null,"foreign_server_id":null,"public_host":"","peer_host":"","local_endpoint":"","version":"3.3.3","transport":"tcp","protocol":"tcp","tunnel_port":8443,"mappings":[{"public_port":443,"target_port":443}],"mtu":1400,"ttl":64,"gre_key":0,"inner_iran":"","inner_foreign":"","addresses":[],"bind_device":"","tos":0,"tx_queue":1000,"checksum":false,"sequence":false,"pmtud":true,"ignore_df":false,"hop_limit":64,"encap_limit":4,"flow_label":0,"nat":"masquerade","snat_address":"","balance":"round_robin","allowed_sources":[],"max_connections":0,"connection_rate":0,"clamp_mss":true,"proxy_protocol":false,"monitor":true,"monitor_interval":15,"monitor_port":null,"failover":false,"failure_threshold":3,"recovery_threshold":2,"timeout":3,"keepalive":true,"restart_hours":0,"quota_gb":0,"quota_period":"monthly","quota_direction":"both","quota_mode":"warn","persistence":"systemd"};
    if(mode!=='empty'&&window.SpeedboxNetworkTunnels){for(const [id,engine,transport,a,b]of[[605,'gost','tcp',901,902],[606,'gre','gre',904,905]]){const t=make(id,'نمایشی — '+engine.toUpperCase(),a,b,transport,'connected',10443+id);t.engine=engine;t.settings={...clone(networkDefaults),...t.settings,engine,transport,iran_server_id:a,foreign_server_id:b,peer_host:t.foreign.host,local_endpoint:t.iran.host,inner_iran:'10.226.0.1/30',inner_foreign:'10.226.0.2/30',mappings:[{public_port:12443,target_port:443,public_end:12443,target_end:443}]};t.remote_status={iran:{active:true,connected:true,checked_at:stamp(),traffic_available:engine==='gre',totals:{rx:1073741824,tx:536870912}},foreign:{active:true,connected:true,checked_at:stamp()}};tunnels.push(t);}}
    let next=800,operationId=9000;const operations=new Map(),networkTests=new Map();
    function scope(t){const ids=new Set([t.iran_server_id,t.foreign_server_id]);let change;do{change=false;for(const x of tunnels.filter(x=>x.status!=='deleted'))if(ids.has(x.iran_server_id)||ids.has(x.foreign_server_id)){const n=ids.size;ids.add(x.iran_server_id);ids.add(x.foreign_server_id);change||=ids.size!==n;}}while(change);return [...ids];}
    function operation(t,action,payload){
      const ids=t.engine&&t.engine!=='backpack'?[t.iran_server_id,t.foreign_server_id]:scope(t),id=++operationId;
      if(action==='optimize')for(const side of payload.sides||[])hosts[side==='iran'?t.iran_server_id:t.foreign_server_id].optimized=true;
      if(action==='engine-update')for(const hostId of ids){hosts[hostId].up_to_date=true;hosts[hostId].version=hosts[hostId].target_version;}
      const result=['maintenance-status','optimize','engine-update'].includes(action)?{hosts:Object.fromEntries(ids.map(hostId=>[hostId,{name:servers.find(s=>s.id===hostId).name,status:hosts[hostId],logs:action==='maintenance-status'?[]:['DEMO ONLY — no server was contacted.','OK: simulated '+action+' output.']}]))}:{iran:{text:'DEMO ONLY — Iran log preview; no SSH session.'},foreign:{text:'DEMO ONLY — foreign log preview; no SSH session.'}};
      if(t.engine&&t.engine!=='backpack')for(const hostId of ids){hosts[hostId].target_version=t.engine==='gre'?'ابزار همراه پنل':t.settings.version;hosts[hostId].version=hosts[hostId].up_to_date?hosts[hostId].target_version:'نسخهٔ قبلی';}
      const op={id,action,tunnel_id:t.id,status:'succeeded',progress:100,message:'عملیات نمایشی انجام شد؛ هیچ تغییری روی سرورها ایجاد نشده است.',result};operations.set(id,op);t.operation=op;
      if(action==='delete')t.status='deleted';if(action==='stop')t.status='stopped';if(['start','restart','status'].includes(action))t.status='connected';
      return {data:op,message:op.message};
    }
    return async(url,options={})=>{
      const method=options.method||'GET',body=options.body?JSON.parse(options.body):{};let answer;
      if(url==='/tunnel-cdn-tests'&&method==='POST'){
        const id=++next,ok=cdnScenario==='success',message=ok?'اتصال نمایشی CDN تأیید شد؛ تست واقعی شبکه اجرا نشده است.':cdnScenario==='cleanup'?'پاک‌سازی آزمون نمایشی تأیید نشد.':'مسیر CDN در این نمونه ناموفق است.';
        const test={id,iran_server_id:body.iran_server_id,foreign_server_id:body.foreign_server_id,status:ok?'completed':'failed',message};
        const operation={id:++operationId,action:'cdn-test',test_id:id,status:ok?'succeeded':'failed',progress:100,message,result:{cdn_verified:ok,peer_addresses:ok?['198.51.100.80']:[],cleanup_pending:cdnScenario==='cleanup'?['foreign']:[]}};
        cdnTests.set(id,test);operations.set(operation.id,operation);answer={data:test,operation};
      }
      else if(/^\/tunnel-cdn-tests\/\d+$/.test(url)){const id=Number(url.split('/').at(-1));answer={data:cdnTests.get(id),operation:[...operations.values()].find(o=>o.action==='cdn-test'&&o.test_id===id)};}
      else if(url==='/network-tunnel-tests'&&method==='POST'){
        const records=currentServers?.()||servers,iran=records.find(s=>s.id===body.iran_server_id),foreign=records.find(s=>s.id===body.foreign_server_id),family=foreign.host.includes(':')?'ipv6':'ipv4';
        for(const record of records){const original=servers.find(s=>s.id===record.id);if(original)Object.assign(original,record);}
        if(body.engine==='gre'&&iran.host.includes(':')!==foreign.host.includes(':'))throw Error('برای GRE آدرس دو سرور باید از یک خانواده باشد.');
        const methods=body.engine==='gost'?['3.3.3']:family==='ipv6'?['ip6gre','ip6gretap']:['gre','gretap'];
        let results=methods.map((v,i)=>({id:body.engine+':'+v+':'+family,engine:body.engine,version:body.engine==='gost'?v:'3.3.3',transport:body.engine==='gost'?'tcp':v,ip_family:family,label:(body.engine==='gost'?'GOST '+(v.startsWith('2.')?'2':'3'):v.toUpperCase())+' · '+(family==='ipv6'?'IPv6':'IPv4'),status:'ok',selectable:true,recommended:i===0,ok:20,total:20,rtt:42,download:38,upload:32,protocols:{tcp:{status:'ok',ok:20,total:20,rtt:42,download:38,upload:32},udp:{status:'ok',ok:20,total:20,rtt:46,download:30,upload:28}}}));
        if(body.engine==='wattunnel')results=(body.carriers||['icmp','tcp']).flatMap(c=>(body.direction==='both'?[false,true]:[body.direction==='reverse']).filter(reverse=>!(reverse&&c==='udp')&&!(family==='ipv6'&&c==='icmp')).map(reverse=>({...results[0],id:'wattunnel:'+c+':'+(reverse?'reverse':'normal')+':'+family,version:'2.10.9-sb3',transport:c,reverse,label:'WatTunnel · '+c.toUpperCase()+' · '+(reverse?'Reverse':'Direct')+' · '+(family==='ipv6'?'IPv6':'IPv4')}))).map((r,i)=>({...r,recommended:i===0,cdn_selectable:['ws','wss','grpc'].includes(r.transport),...(mode==='cdn'&&['ws','wss','grpc'].includes(r.transport)?{status:'down',selectable:false,ok:0,protocols:{tcp:{status:'down'},udp:{status:'down'}}}:{})}));
        const test={id:++next,...body,status:'completed',results,message:'نتیجهٔ نمونه؛ تست واقعی شبکه اجرا نشده است.'},operation={id:++operationId,test_id:test.id,action:'network-test',status:'succeeded',progress:100,message:test.message};
        networkTests.set(test.id,test);operations.set(operation.id,operation);answer={data:test,operation,message:test.message};
      }
      else if(/^\/network-tunnel-tests\/\d+$/.test(url)){const test=networkTests.get(Number(url.split('/').at(-1)));answer={data:test,operation:[...operations.values()].find(o=>o.action==='network-test'&&o.test_id===test.id)};}
      else if(/^\/tunnel-operations\/\d+\/cancel$/.test(url)){const operation=operations.get(Number(url.split('/')[2]));if(operation?.action==='network-test'){operation.status='cancelled';operation.message='تست نمایشی متوقف شد.';networkTests.get(operation.test_id).status='cancelled';}answer={message:'درخواست توقف نمایشی ثبت شد.'};}
      else if(url==='/network-tunnels/capabilities')answer={data:{wat_defaults:watDefaults,wat_carriers:['icmp','udp','tcp','tls','ws','wss','h2','h2c','grpc'],defaults:networkDefaults,versions:['3.3.3'],gre_types:['gre','gretap','ip6gre','ip6gretap'],profiles:{pools:[],sources:[]}}};
      else if(url==='/network-tunnels'&&method==='POST'){const t=make(++next,body.name,body.iran_server_id,body.foreign_server_id,body.transport,'connected',body.tunnel_port);t.engine=body.engine;t.settings=body;tunnels.unshift(t);answer={data:t,message:'کارت نمایشی ساخته شد؛ هیچ اتصال واقعی ایجاد نشده است.'};}
      else if(/^\/network-tunnels\/\d+$/.test(url)&&method==='PUT'){const t=tunnels.find(x=>x.id===Number(url.split('/')[2]));t.settings=body;t.name=body.name;t.transport=body.transport;answer={data:operation(t,'apply',body).data,message:'ویرایش نمایشی ذخیره شد.'};}
      else if(/^\/network-tunnels\/\d+\/export$/.test(url)){const t=tunnels.find(x=>x.id===Number(url.split('/')[2]));answer={data:{format:'speedbox-network-v1',engine:t.engine,name:t.name,settings:t.settings}};}
      else if(/^\/network-tunnels\/\d+\/actions$/.test(url)){const t=tunnels.find(x=>x.id===Number(url.split('/')[2]));answer=operation(t,body.action,body);if(!['maintenance-status','optimize','engine-update'].includes(body.action))answer.data.result={hosts:{iran:{text:'DEMO ONLY — no remote command.'},foreign:{text:'DEMO ONLY — no remote command.'}}};}
      else if(url==='/tunnels'&&method==='GET')answer={data:tunnels,tests:mode==='empty'&&tunnels.length===0?[]:[...[...networkTests.values()].reverse(),...tests],servers,host_status:hosts,alerting:{available:new URLSearchParams(location.search).get('tunnel_preview_bot')!=='off',reason:new URLSearchParams(location.search).get('tunnel_preview_bot')==='off'?'ابتدا ربات پنل/نمایندگان را فعال کنید.':''}};
      else if(url==='/tunnel-tests'&&method==='POST'){
        const test={...tests[0],id:++next,...body,status:'completed',created_at:iso()};tests.unshift(test);answer={data:test,operation:{id:++operationId,status:'succeeded'},message:'نتایج نمونه بارگذاری شد؛ تست شبکه اجرا نشد.'};
      }else if(/^\/tunnels\/\d+\/tests$/.test(url)){const t=tunnels.find(x=>x.id===Number(url.split('/')[2]));answer={data:tests.filter(x=>x.iran_server_id===t.iran_server_id&&x.foreign_server_id===t.foreign_server_id&&x.status==='completed')};}
      else if(/^\/tunnel-tests\/\d+$/.test(url))answer={data:tests.find(t=>t.id===Number(url.split('/').at(-1))),operation:{status:'succeeded'}};
      else if(/^\/tunnel-operations\/\d+$/.test(url))answer={data:operations.get(Number(url.split('/').at(-1)))};
      else if(/^\/tunnels\/\d+\/actions$/.test(url)){const t=tunnels.find(t=>t.id===Number(url.split('/')[2]));if(!t)throw Error('کارت نمایشی پیدا نشد.');answer=operation(t,body.action,body);}
      else if(url==='/tunnels'&&method==='POST'){
        const test=body.creation_mode==='manual'?null:tests.find(t=>t.id===body.test_id),row=test?test.results.find(r=>r.id===body.result_id):body;
        const t=make(++next,body.name,test?.iran_server_id||body.iran_server_id,test?.foreign_server_id||body.foreign_server_id,row.transport,'connected',body.tunnel_port);t.kind=row.kind;t.orientation=row.orientation;t.settings={...body};tunnels.unshift(t);answer={data:t,message:'کارت نمایشی ساخته شد؛ تونلی روی سرورها ساخته نشده است.'};
      }else if(/^\/tunnels\/\d+$/.test(url)&&method==='PUT'){const t=tunnels.find(t=>t.id===Number(url.split('/').at(-1)));t.name=body.name;t.settings={...body};if(body.test_id){const test=tests.find(x=>x.id===body.test_id),row=test.results.find(x=>x.id===body.result_id);t.kind=row.kind;t.transport=row.transport;t.orientation=row.orientation;}answer={data:t,message:'ویرایش نمایشی ذخیره شد؛ تنظیمات سرورها تغییر نکرده است.'};}
      else throw Error('این عملیات در پیش‌نمایش محلی پشتیبانی نمی‌شود.');
      return clone(answer);
    };
  }

  function mount(content,{api,toast,openModal,closeModal,modalBody,navigate,openNode,enhanceControls=()=>{}}) {
    const previewValue=new URLSearchParams(location.search).get('tunnel_preview');
    const preview=['localhost','127.0.0.1','[::1]'].includes(location.hostname)&&['1','full','empty','cdn'].includes(previewValue);
    if(preview){api=previewBackend(previewValue,()=>data.servers);openNode=async()=>toast('در پیش‌نمایش محلی، ساخت و ویرایش نود واقعی اجرا نمی‌شود.','info');}
    let disposed=false,timer=null,busy=false,version=0,refreshTimer=null;
    const statusChecks=new Map(),statusWaits=new Set();
    let refreshing=false;
    const requireMounted=()=>{if(disposed)throw new DOMException('View unmounted','AbortError');};
    const statusDelay=()=>new Promise(resolve=>{
      const pending={timer:null,finish:()=>{clearTimeout(pending.timer);statusWaits.delete(pending);resolve();}};
      pending.timer=setTimeout(pending.finish,2000);statusWaits.add(pending);
    });
    let shellBound=false,timerDelete=null;
    const closeActionMenus=()=>content.querySelectorAll('.tunnel-actions[open]').forEach(menu=>menu.open=false);
    const actionMobile=window.matchMedia('(max-width:767px), (hover:none) and (pointer:coarse)');
    const syncActionAccessibility=()=>{
      closeActionMenus();
      content.querySelectorAll('.tunnel-actions>summary').forEach(summary=>{
        if(actionMobile.matches){summary.tabIndex=-1;summary.setAttribute('aria-hidden','true');}
        else{summary.removeAttribute('tabindex');summary.removeAttribute('aria-hidden');}
      });
    };
    const closeActionMenusOnScroll=event=>{
      if(event.target?.closest?.('.tunnel-actions'))return;
      // A scroll queued before the click may arrive after the menu opens.
      // Close only when the anchor actually moved since opening the menu.
      content.querySelectorAll('.tunnel-actions[open]').forEach(menu=>{
        const rect=menu.querySelector('summary').getBoundingClientRect(),anchor=menu._actionAnchor;
        if(!anchor||Math.abs(rect.top-anchor.top)>1||Math.abs(rect.left-anchor.left)>1)menu.open=false;
      });
    };
    actionMobile.addEventListener('change',syncActionAccessibility);
    window.addEventListener('resize',closeActionMenus);
    window.addEventListener('scroll',closeActionMenusOnScroll,true);
    let data={data:[],servers:[],tests:[]},test=null,testOperation=null,editing=null,selection=null;
    let switching=false,selectedTestId=null;
    let backpackServers={},backpackSetup=null,wizard=false,expanded=false,filter='all',draft=null,logOperation=null,maintenance=null;
    const wizardBox=()=>modalBody().querySelector('[data-tunnel-wizard]');
    function backpackEncryptionModes(method) {
      if(method.kind!=='reverse')return [];
      if(['tcp','tcpmux'].includes(method.transport))return ['stealth','stealth+','scrap'];
      if(['ws','wss','wsmux','wssmux','naive','xhttp','reality'].includes(method.transport))return ['stealth','stealth+'];
      return [];
    }
    const modalOptions=()=>({kind:'tunnel',onClose:()=>{switching=false;selectedTestId=null;wizard=false;editing=null;draft=null;selection=null;maintenance=null;}});
    const inFlight=new WeakSet();let requestsInFlight=0;
    const safe=fn=>async e=>{
      e?.preventDefault?.();const control=e?.currentTarget||fn;
      if(disposed||inFlight.has(control))return;
      inFlight.add(control);requestsInFlight++;busy=true;content.setAttribute('aria-busy','true');
      try{await fn(e);}catch(error){if(!disposed&&error.name!=='AbortError')toast(error.message,'error');}
      finally{inFlight.delete(control);busy=--requestsInFlight>0;if(!busy)content.removeAttribute('aria-busy');}
    };
    const network=window.SpeedboxNetworkTunnels?.mount({api,toast,openModal,closeModal,modalBody,enhanceControls,openNode,safe,progress,openMaintenance,showServerRequirement,data:()=>data,refresh:()=>refreshCards(),backpack:()=>{wizard=true;editing=null;selection=null;draft=null;renderWizard();}});
    let retainingView=false;
    function retainView(render){
      if(retainingView)return render();
      const containers=new Set([document.scrollingElement]);
      for(const start of [content,modalBody(),modalBody()?.querySelector('.modal-fields')])for(let el=start;el;el=el.parentElement)containers.add(el);
      const positions=[...containers].filter(Boolean).map(el=>[el,el.scrollTop,el.scrollLeft]);
      const focus=document.activeElement;
      const key=focus?.id?['id',focus.id]:focus?.name?['name',focus.name]:focus?[...focus.attributes].filter(a=>a.name.startsWith('data-')).map(a=>[a.name,a.value])[0]:null;
      let output;retainingView=true;try{output=render();}finally{retainingView=false;}
      const restore=()=>{
        if(disposed)return;
        if(key&&!focus?.isConnected){const next=[...content.querySelectorAll('button,input,select,summary'),...modalBody().querySelectorAll('button,input,select,summary')].find(el=>el.getAttribute(key[0])===key[1]);next?.focus({preventScroll:true});}
        for(const [el,top,left] of positions)if(el.isConnected){el.scrollTop=top;el.scrollLeft=left;}
      };
      restore();return output;
    }
    let engineFilter='all';
    const serverName=id=>data.servers.find(s=>s.id===Number(id))?.name||'سرور حذف‌شده';
    function shell() {
      shellBound=true;
      content.innerHTML=`<div class="tunnel-workspace"><div class="tunnel-toolbar"><div class="tunnel-toolbar-create" data-tunnel-toolbar-create></div><div class="segmented network-filters" dir="rtl" role="group" aria-label="فیلتر نوع تونل"><button type="button" class="seg-btn active" data-engine-filter="all" aria-pressed="true">همه</button><button type="button" class="seg-btn" data-engine-filter="backpack" aria-pressed="false">BackPack</button><button type="button" class="seg-btn" data-engine-filter="gost" aria-pressed="false">GOST</button><button type="button" class="seg-btn" data-engine-filter="gre" aria-pressed="false">GRE</button><button type="button" class="seg-btn" data-engine-filter="wattunnel" aria-pressed="false">WatTunnel</button></div><div class="tunnel-toolbar-actions" data-tunnel-toolbar-actions><button type="button" class="button secondary tunnel-refresh" data-reload-tunnels title="تازه‌سازی" aria-label="تازه‌سازی"><i class="fas fa-sync-alt" aria-hidden="true"></i></button><button type="button" class="button tunnel-create" data-new-tunnel><i class="fas fa-plus" aria-hidden="true"></i><span>ساخت تونل</span></button></div></div><div data-tunnel-list class="tunnel-grid"></div><details class="tunnel-history" hidden><summary>بررسی‌های اخیر اتصال <small data-history-count></small></summary><div data-tunnel-history></div></details></div>`;
      if(preview){
        const banner=document.createElement('section');banner.className='panel-card tunnel-preview-banner';
        banner.innerHTML='<p>پیش‌نمایش محلی — داده‌های این صفحه نمایشی‌اند؛ هیچ درخواست عملیاتی به سرورها ارسال نمی‌شود.</p><div class="actions"><a class="button secondary" href="?tunnel_preview=empty">فرم و صفحهٔ خالی</a><a class="button secondary" href="?tunnel_preview=full">کارت‌ها و نتایج نمونه</a><a class="button secondary" href="?tunnel_preview=cdn">نمونه‌های CDN</a><a class="button secondary" href="?tunnel_preview=cdn&tunnel_cdn_result=failed">آزمون CDN ناموفق</a><a class="button secondary" href="?tunnel_preview=cdn&tunnel_cdn_result=cleanup">خطای پاک‌سازی</a><a class="button cancel" href="'+esc(location.pathname)+'">خروج از پیش‌نمایش</a></div>';
        content.querySelector('.tunnel-workspace').prepend(banner);
      }
      content.querySelector('[data-new-tunnel]').onclick=safe(async()=>{if(network){wizard=false;backpackServers={};backpackSetup=null;test=null;testOperation=null;network.choose();}else{wizard=true;editing=null;selection=null;draft=null;renderWizard();}});
      content.querySelectorAll('[data-engine-filter]').forEach(b=>b.onclick=()=>{engineFilter=b.dataset.engineFilter;content.querySelectorAll('[data-engine-filter]').forEach(x=>{x.setAttribute('aria-pressed',String(x===b));x.classList.toggle('active',x===b);});renderCards();});
      content.querySelector('[data-reload-tunnels]').onclick=safe(refresh);
    }
    function refreshIcon(button,state){
      button.classList.toggle('is-refreshed',state==='success');
      button.querySelector('i').className=state==='success'?'fas fa-check':state==='loading'?'fas fa-sync-alt fa-spin':'fas fa-sync-alt';
      const label=state==='success'?'تازه‌سازی شد':state==='loading'?'در حال تازه‌سازی':'تازه‌سازی';
      button.title=label;button.setAttribute('aria-label',label);
    }
    async function refresh(event){
      if(refreshing)return;
      refreshing=true;
      const button=event.currentTarget;clearTimeout(refreshTimer);button.disabled=true;refreshIcon(button,'loading');
      try{
        await refreshCards();requireMounted();
        const tunnels=data.data.filter(t=>!['deleted','stopped'].includes(t.status)&&t.settings?.enabled!==false);
        const failures=[];
        for(const t of tunnels){
          requireMounted();
          try{await checkTunnel(t);}catch(error){if(error.name==='AbortError')throw error;failures.push(`${t.name}: ${error.message}`);}
        }
        if(failures.length)throw new Error(failures.join('\n'));
        refreshIcon(button,'success');
        refreshTimer=setTimeout(()=>{if(!disposed&&button.isConnected)refreshIcon(button,'idle');},1600);
      }catch(error){if(!disposed&&button.isConnected)refreshIcon(button,'idle');throw error;}
      finally{refreshing=false;button.disabled=false;}
    }
    async function waitForOperation(operation,deadline){
      while(active(operation)){
        requireMounted();
        if(Date.now()>=deadline)throw new Error('بررسی هنوز تمام نشده؛ نتیجه پس از پایان عملیات روی کارت به‌روز می‌شود.');
        await statusDelay();requireMounted();
        operation=(await api(`/tunnel-operations/${operation.id}`)).data;
        await refreshCards();
      }
      requireMounted();return operation;
    }
    function checkTunnel(t){
      const id=Number(t.id);
      if(statusChecks.has(id))return statusChecks.get(id);
      const task=Promise.resolve().then(async()=>{
        const deadline=Date.now()+120000;
        let answer;
        while(!answer){
          requireMounted();
          let current=data.data.find(x=>Number(x.id)===id);
          if(!current||current.status==='deleted')return;
          const pending=active(current.operation)?current.operation:active(current.blocking_operation)?current.blocking_operation:null;
          if(pending){
            const completed=await waitForOperation(pending,deadline);
            if(Number(completed.tunnel_id)===id&&completed.action==='status'){
              await refreshCards();
              if(completed.status!=='succeeded')throw new Error(completed.message||'بررسی اتصال ناموفق بود.');
              return;
            }
            current=data.data.find(x=>Number(x.id)===id);
            if(!current||current.status==='deleted')return;
          }
          try{
            const prefix=current.engine&&current.engine!=='backpack'?'/network-tunnels':'/tunnels';
            answer=await api(`${prefix}/${id}/actions`,{method:'POST',body:JSON.stringify({action:'status'})});
          }catch(error){
            if(error.status!==409||Date.now()>=deadline)throw error;
            await statusDelay();requireMounted();await refreshCards();
          }
        }
        requireMounted();
        const current=data.data.find(x=>Number(x.id)===id);
        if(current)current.operation=answer.data;
        renderCards();
        const completed=await waitForOperation(answer.data,deadline);
        await refreshCards();
        if(completed.status!=='succeeded')throw new Error(completed.message||'بررسی اتصال ناموفق بود.');
      }).finally(()=>{statusChecks.delete(id);if(!disposed){renderCards();schedule();}});
      statusChecks.set(id,task);return task;
    }
    function syncLayout(){
      content.querySelector('.tunnel-history').hidden=!data.tests.length;
      const button=content.querySelector('[data-new-tunnel]');
      content.querySelector('[data-tunnel-toolbar-create]').append(button);
    }
    async function load() {
      const request=++version;const answer=await api('/tunnels');if(disposed||request!==version)return false;
      data=answer;
      if(!shellBound||!content.querySelector('.tunnel-workspace'))shell();
      renderCards();renderHistory();
      if(!wizard)renderWizard();
      if(test){await pollTest(false);}
      schedule();return true;
    }
    function schedule(){clearTimeout(timer);if(disposed)return;timer=setTimeout(async()=>{if(disposed)return;try{if(!busy){if(test&&active(testOperation))await pollTest(true);const pending=data.data.some(t=>active(t.operation))||data.tests.some(t=>['queued','running'].includes(t.status));if(pending||logOperation||Date.now()-lastCardsRefresh>=15000)await refreshCards();}}catch(e){/* Background refresh retries silently; the engine keeps running. */}schedule();},4000);}
    let lastCardsRefresh=Date.now();
    async function refreshCards(){lastCardsRefresh=Date.now();const answer=await api('/tunnels');if(disposed)return;data=answer;renderCards();renderHistory();if(logOperation){const id=logOperation;const reply=await api(`/tunnel-operations/${id}`);if(!disposed&&logOperation===id&&!active(reply.data)){logOperation=null;showLogs(reply.data);}}if(maintenance)await refreshMaintenance();}
    async function pollTest(render=true){if(!test)return;const id=test.id;const answer=await api(`/tunnel-tests/${id}`);if(disposed||test?.id!==id)return;test=answer.data;testOperation=answer.operation;data.tests=[test,...data.tests.filter(t=>t.id!==test.id)].slice(0,10);renderHistory();if(render&&wizard&&(!draft||switching))renderWizard();}
    function renderCards(){
      return retainView(()=>{
      const allLive=data.data.filter(t=>t.status!=='deleted');
      const live=allLive.filter(t=>engineFilter==='all'||(t.engine||'backpack')===engineFilter);
      // Keep creation in the same toolbar position, including an empty list.
      content.querySelector('[data-tunnel-toolbar-create]').append(content.querySelector('[data-new-tunnel]'));
      content.querySelector('[data-tunnel-list]').innerHTML=live.length?live.map(t=>{
        const pending=active(t.operation),blocked=active(t.blocking_operation),s=t.settings;
        const disabled=action=>(action==='status'&&statusChecks.has(Number(t.id)))||(pending||blocked)&&!['logs','preview','history','edit'].includes(action);
        const actions=t.engine&&t.engine!=='backpack'?window.SpeedboxNetworkTunnels.actions(t):[['status','تست اتصال'],['start','شروع'],['stop','توقف'],['restart','راه‌اندازی مجدد'],['logs','گزارش'],['optimize','بهینه‌سازی'],['engine-update','به‌روزرسانی'],['edit','ویرایش'],['delete','حذف تونل']];
        return `<article class="panel-card tunnel-card network-${esc(t.engine||'backpack')}" data-tunnel-card="${t.id}"><header><div class="tunnel-card-heading"><h3>${esc(t.name)}</h3><span class="tunnel-method" dir="ltr">${t.engine==='gost'?esc((s.protocol||'tcp').toUpperCase())+' · '+esc(s.version)+(s.ip_family?' · '+(s.ip_family==='ipv6'?'IPv6':'IPv4'):''):t.engine==='gre'?esc(t.transport.toUpperCase()):t.engine==='wattunnel'?esc(t.transport.toUpperCase())+' · '+(s.reverse?'Reverse':'Direct')+' · '+(s.ip_family==='ipv6'?'IPv6':'IPv4'):esc(t.kind==='reverse'?'Reverse':'Direct')+' '+esc(t.transport.toUpperCase())}</span></div><div class="tunnel-card-state">${badge(pending?'running':t.status)}${s.connection_mode==='cdn'?'<span class="tunnel-badge">CDN</span>':''}<span class="network-engine-badge" dir="ltr"><span>${esc(window.SpeedboxNetworkTunnels?.label(t)||'BackPack')}</span></span></div></header><div class="tunnel-pair"><div><span>سرور ایران</span><b>${esc(t.iran?.name)}</b></div><span class="tunnel-link ${t.status==='connected'?'is-connected':['offline','failed','stopped'].includes(t.status)?'is-disconnected':'is-pending'}" role="img" aria-label="${esc(labels[t.status]||'نیازمند بررسی')}">${linkIcon}</span><div><span>سرور خارج</span><b>${esc(t.foreign?.name)}</b></div></div><div class="tunnel-address"><span>آدرس اتصال کاربران</span><div class="tunnel-endpoints">${s.mappings.map(m=>`<div class="tunnel-endpoint"><bdi dir="ltr">${esc(endpoint(s.public_host,m.public_port,m.public_end))}</bdi><small>پورت <bdi dir="ltr">${m.target_port}${Number(m.target_end??m.target_port)>Number(m.target_port)?'–'+m.target_end:''}</bdi></small></div>`).join('')}</div></div><p class="tunnel-card-message">${esc(pending?t.operation.message:t.message||'برای دریافت وضعیت، تست اتصال را اجرا کنید.')}</p>${pending?progress(t.operation):''}${blocked?`<p class="tunnel-muted tunnel-shared-operation">${esc(t.blocking_operation.message)}</p>`:''}<footer><button type="button" class="button secondary tunnel-detail-button" data-tunnel-detail="${t.id}">جزئیات</button><div class="tunnel-action-control"><details class="tunnel-actions"><summary class="button secondary tunnel-actions-button" aria-label="عملیات تونل ${esc(t.name)}">عملیات</summary><div role="group" aria-label="عملیات تونل">${actions.map(([action,label])=>`<button type="button" data-tunnel-action="${action}" data-id="${t.id}" ${disabled(action)?'disabled':''}>${label}</button>`).join('')}</div></details><select id="tunnel-action-${t.id}" class="tunnel-actions-native" data-enhanced="true" data-tunnel-native-action data-id="${t.id}" aria-label="عملیات تونل ${esc(t.name)}"><option value="">عملیات</option>${actions.map(([action,label])=>`<option value="${action}" ${disabled(action)?'disabled':''}>${label}</option>`).join('')}</select></div></footer></article>`;
      }).join(''):`<div class="panel-card tunnel-empty"><div class="tunnel-empty-symbol" aria-hidden="true"><span>ایران</span><svg viewBox="0 0 48 32" fill="none"><path d="M7 10h33m-7-6 7 6-7 6M41 23H8m7-6-7 6 7 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span>خارج</span></div><h3>${allLive.length?'برای این ابزار هنوز تونلی ندارید':'هنوز تونلی ساخته نشده است'}</h3><p>برای شروع، سرور ایران و خارج را انتخاب کنید و روش‌های اتصال را بررسی کنید.</p><div data-empty-action></div><small>هر دو سرور باید در بخش «مدیریت سرورها» اضافه شده باشند.</small></div>`;
      syncLayout();
      content.querySelectorAll('[data-tunnel-detail]').forEach(b=>b.onclick=()=>{const t=data.data.find(t=>t.id===Number(b.dataset.tunnelDetail));if(t.engine&&t.engine!=='backpack')network.details(t);else details(t);});
      content.querySelectorAll('.tunnel-actions>summary').forEach(summary=>summary.onclick=event=>{
        event.preventDefault();
        const details=summary.parentElement,opening=!details.open;
        content.querySelectorAll('.tunnel-actions[open]').forEach(menu=>menu.open=false);
        if(!opening)return;
        const menu=details.querySelector('[role=group]');
        // Measure outside layout before opening: the menu must never extend the page.
        menu.style.maxHeight='';
        menu.style.visibility='hidden';details.open=true;
        const rect=summary.getBoundingClientRect(),viewport=window.visualViewport;
        const top=viewport?.offsetTop||0,bottom=top+(viewport?.height||innerHeight);
        const below=Math.max(0,bottom-rect.bottom-14),above=Math.max(0,rect.top-top-14);
        const upward=menu.scrollHeight>below&&above>below;
        details.classList.toggle('opens-up',upward);
        menu.style.maxHeight=Math.max(0,upward?above:below)+'px';
        menu.style.visibility='';
        details._actionAnchor={top:rect.top,left:rect.left};
      });
      const runAction=b=>safe(async()=>{
        const t=data.data.find(t=>t.id===Number(b.dataset.id));
        b.closest('details')?.removeAttribute('open');
        if(b.dataset.tunnelAction==='status'){await checkTunnel(t);return;}
        if(t.engine&&t.engine!=='backpack'){await network.action(t,b.dataset.tunnelAction);return;}
        if(['optimize','engine-update'].includes(b.dataset.tunnelAction)){await openMaintenance(t,b.dataset.tunnelAction);return;}
        if(b.dataset.tunnelAction==='edit'){editing=t;switching=false;selectedTestId=null;test=null;testOperation=null;selection=null;draft=clone(t.settings);draft.name=t.name;wizard=true;renderWizard();return;}
        if(b.dataset.tunnelAction==='delete'){confirmDelete(t);return;}
        await operation(t,b.dataset.tunnelAction);
      });
      content.querySelectorAll('[data-tunnel-action]').forEach(b=>b.onclick=runAction(b));
      content.querySelectorAll('[data-tunnel-native-action]').forEach(select=>select.onchange=event=>{
        const action=select.value;select.value='';
        if(!action||select.disabled)return;
        const button=select.parentElement.querySelector(`[data-tunnel-action="${action}"]`);
        if(button&&!button.disabled)runAction(button)(event);
      });
      syncActionAccessibility();
      });
    }
    function renderHistory(){
      return retainView(()=>{
      content.querySelector('[data-history-count]').textContent=data.tests.length.toLocaleString('fa-IR');
      content.querySelector('[data-tunnel-history]').innerHTML=data.tests.length?data.tests.map(t=>`<button type="button" class="tunnel-history-row" data-history="${t.id}"><span>${esc(window.SpeedboxNetworkTunnels.label(t))} — ${esc(serverName(t.iran_server_id))} / ${esc(serverName(t.foreign_server_id))}</span>${badge(t.status)}<small>${timeValue(new Date(t.created_at).getTime()/1000)}</small></button>`).join(''):'<p class="tunnel-muted">هنوز بررسی اتصالی انجام نشده است.</p>';
      content.querySelectorAll('[data-history]').forEach(b=>b.onclick=safe(async()=>{const selected=data.tests.find(t=>t.id===Number(b.dataset.history));if(selected.engine&&selected.engine!=='backpack'){wizard=false;await network.resumeTest(selected);return;}test=selected;selection=null;editing=null;draft=null;wizard=true;await pollTest(false);renderWizard();}));
      syncLayout();
      });
    }
    function showServerRequirement(engine){
      openModal('ساخت تونل '+esc(engine),`
        <p class="tunnel-help">برای ساخت تونل، یک سرور ایران و یک سرور خارج در «مدیریت سرورها» ثبت کنید.</p>
        <div class="form-actions network-navigation">
          <button type="button" class="button primary" data-go-servers>مدیریت سرورها</button>
          <button type="button" class="button network-back" data-back-engines>بازگشت</button>
          <button type="button" class="button cancel" data-close>انصراف</button>
        </div>`,modalOptions());
      modalBody().querySelector('[data-go-servers]').onclick=()=>{closeModal();navigate('servers');};
      modalBody().querySelector('[data-back-engines]').onclick=()=>{wizard=false;if(network)network.choose(false);else closeModal();};
    }
    function renderWizard(){
      const draw=()=>{
      if(!wizard)return;
      if(switching){renderMethodPicker();return;}
      if(draft){renderSetup();return;}
      const pending=active(testOperation),hasResults=!!test;
      if(!hasResults&&data.servers.length<2)return showServerRequirement('BackPack');
      openModal('ساخت تونل BackPack',`<form data-test-form data-tunnel-wizard class="tunnel-builder ${hasResults?'has-results':''}">${hasResults?`<div class="tunnel-test-context"><span>${esc(serverName(test.iran_server_id))} / ${esc(serverName(test.foreign_server_id))}</span><button type="button" class="button secondary" data-test-settings aria-expanded="false">ویرایش سرورها</button></div>`:''}${data.servers.length<2?`<div class="empty"><strong>برای ادامه، دو سرور متفاوت نیاز دارید.</strong><button type="button" class="button primary" data-go-servers>رفتن به مدیریت سرورها</button></div>`:`<div class="form-grid"><div class="field"><label for="tunnel-iran">سرور ایران</label><select class="form-input" id="tunnel-iran" name="iran_server_id" required ${pending?'disabled':''}><option value="">انتخاب کنید</option>${serverOptions(test?.iran_server_id||backpackServers.iran_server_id)}</select></div><div class="field"><label for="tunnel-foreign">سرور خارج</label><select class="form-input" id="tunnel-foreign" name="foreign_server_id" required ${pending?'disabled':''}><option value="">انتخاب کنید</option>${serverOptions(test?.foreign_server_id||backpackServers.foreign_server_id)}</select></div><div class="switch-field full"><span>بررسی حالت برعکس، حتی اگر حالت معمول موفق بود</span><label class="switch-line ios"><input type="checkbox" name="compare_both" ${(test?.compare_both??backpackServers.compare_both)?'checked':''} ${pending?'disabled':''} aria-label="بررسی هر دو حالت"></label></div><div class="switch-field full"><span class="tunnel-https-preparation">آماده‌سازی Naive، XHTTP و REALITY<small>(آماده‌سازی اولیه ممکن است چند دقیقه طول بکشد)</small></span><label class="switch-line ios"><input type="checkbox" name="prepare_https" ${backpackServers.prepare_https?'checked':''} ${pending?'disabled':''} aria-label="آماده‌سازی روش‌های HTTPS"></label></div></div><p class="tunnel-muted tunnel-test-note"><span>اگر حالت معمول جواب ندهد، حالت برعکس خودکار بررسی می‌شود.</span></p>`}<div data-test-results></div><div class="form-actions network-navigation">${data.servers.length>=2?`<button class="button primary" type="submit" ${pending?'disabled':''}>${pending?'در حال تست…':hasResults?'تست دوباره':'ساخت با تست (پیشنهادی)'}</button><button type="button" class="button tunnel-create-untested" data-manual-backpack ${pending?'disabled':''}>ساخت بدون تست</button>`:''}<button type="button" class="button network-back" data-back-engines>بازگشت</button><button type="button" class="button cancel" data-close>انصراف</button></div></form>`,modalOptions());
      const form=wizardBox();
      form.querySelector('[data-back-engines]')?.addEventListener('click',()=>{if(form.elements.iran_server_id)backpackServers={iran_server_id:form.elements.iran_server_id.value,foreign_server_id:form.elements.foreign_server_id.value,compare_both:form.elements.compare_both.checked,prepare_https:form.elements.prepare_https.checked};wizard=false;network.choose(false);});
      form.querySelector('[data-test-settings]')?.addEventListener('click',event=>{const show=form.classList.toggle('show-test-settings');event.currentTarget.setAttribute('aria-expanded',String(show));event.currentTarget.textContent=show?'بستن تنظیمات':'ویرایش سرورها';});
      form.querySelector('[data-go-servers]')?.addEventListener('click',()=>{closeModal();navigate('servers');});
      form.querySelector('[data-manual-backpack]')?.addEventListener('click',()=>{
        if(!form.reportValidity())return;
        backpackServers={iran_server_id:Number(form.elements.iran_server_id.value),foreign_server_id:Number(form.elements.foreign_server_id.value)};
        if(backpackServers.iran_server_id===backpackServers.foreign_server_id){toast('دو سرور متفاوت انتخاب کنید.','error');return;}
        test=null;testOperation=null;editing=null;
        selection={manual:true,kind:'reverse',transport:'tcp',orientation:'normal'};
        draft={name:`${serverName(backpackServers.iran_server_id)} — ${serverName(backpackServers.foreign_server_id)}`,public_host:data.servers.find(s=>Number(s.id)===backpackServers.iran_server_id)?.host||'',tunnel_port:8000,accept_udp:false,peer_host:'',mappings:[{public_port:443,target_port:443}]};
        renderWizard();
      });
      form.onsubmit=safe(async()=>{
        if(data.servers.length<2||!form.reportValidity())return;
        const payload={iran_server_id:Number(form.elements.iran_server_id.value),foreign_server_id:Number(form.elements.foreign_server_id.value),compare_both:form.elements.compare_both.checked,prepare_https:form.elements.prepare_https.checked};
        if(payload.iran_server_id===payload.foreign_server_id)throw Error('سرور ایران و خارج باید متفاوت باشند.');
        backpackServers={...backpackServers,...payload};
        const answer=await api('/tunnel-tests',{method:'POST',body:JSON.stringify(payload)});if(disposed)return;test=answer.data;testOperation=answer.operation;data.tests=[test,...data.tests.filter(t=>t.id!==test.id)].slice(0,10);renderHistory();toast(answer.message);renderWizard();schedule();
      });
      renderResults();enhanceControls(modalBody());
      };
      const stage=switching?'data-method-picker':draft?'data-tunnel-setup':'data-test-form';
      return modalBody().querySelector(`[${stage}]`)?retainView(draw):draw();
    }
    function serverOptions(selected){return data.servers.map(s=>`<option value="${s.id}" ${s.id===Number(selected)?'selected':''}>${esc(s.name)} — ${esc(s.host)}</option>`).join('');}
    function renderResults(){
      return retainView(()=>{
      const box=wizardBox()?.querySelector('[data-test-results]');if(!box||!test)return;
      const pending=active(testOperation);
      const rows=(test.results||[]).length?test.results.filter(r=>r.kind!=='direct'||r.transport!=='pck').map(r=>({...r,label:r.kind==='direct'&&r.transport==='paqet'?'Direct PCK':r.label,cdn_selectable:!!window.SpeedboxTunnelCdn?.supported({...r,engine:'backpack'})})):pending?[
        ...['tcp','tcpmux','stealth','pck','ws','wss','wsmux','wssmux','kcp','quic','udp','xdi','naive','xhttp','reality','sudoku','ledger'].map(transport=>({kind:'reverse',transport})),
        ...['xdi','paqet','sni','gre'].map(transport=>({kind:'direct',transport}))
      ].map(r=>({...r,id:`normal:${r.kind}:${r.transport}`,orientation:'normal',label:`${r.kind==='reverse'?'Reverse':'Direct'} ${r.transport==='paqet'?'PCK':r.transport.toUpperCase()}`,status:'queued',ok:null,total:null,measurement:'sustained_directional',speed:null,selectable:false})):[];
      const recommended=rows.find(r=>r.recommended);
      const stale=editing&&(!test.updated_at&&!test.created_at||Date.now()-new Date(test.updated_at||test.created_at).getTime()>=86400000);
      const shown=rows.filter(r=>filter==='all'||r.status===filter);
      box.innerHTML=`<div class="tunnel-results"><div class="tunnel-result-heading"><div><h3>نتیجهٔ بررسی اتصال</h3><p>${esc(testOperation?.message||test.message||'در انتظار شروع تست…')}</p></div>${badge(test.status)}</div>${pending?`<div class="tunnel-test-progress">${progress(testOperation)}<button type="button" class="button secondary" data-cancel-test ${testOperation.cancel_requested?'disabled':''}>توقف بررسی</button></div>`:''}${recommended?`<div class="tunnel-recommendation"><span>روش پیشنهادی</span><b dir="ltr">${esc(recommended.label)}</b><small>می‌توانید هر روش موفق دیگری را هم انتخاب کنید.</small></div>`:''}${rows.length?`<div class="tunnel-result-filters">${[['all','همهٔ روش‌ها'],['ok','موفق'],['unstable','ناپایدار']].map(([v,l])=>`<button type="button" class="button secondary ${filter===v?'is-selected':''}" data-result-filter="${v}">${l}</button>`).join('')}</div><div class="tunnel-result-list" role="list" aria-label="نتایج روش‌های اتصال">${shown.map(r=>`<article class="tunnel-result-row ${r.recommended?'is-recommended':''}" role="listitem"><div class="tunnel-result-method"><b dir="ltr">${esc(r.label)}</b><div>${badge(r.status,r.phase==='speed'?'تست سرعت':r.phase==='speed-queued'?'در انتظار تست سرعت':labels[r.status]||'نامشخص')}${r.recommended?'<span class="tunnel-pick">پیشنهادی</span>':''}<span class="tunnel-orientation">${r.orientation==='swapped'?'برعکس':'معمول'}</span></div></div><dl class="tunnel-result-metrics ${r.measurement==='round_trip_1mib'?'tunnel-roundtrip-metrics':''}"><div><dt>پاسخ موفق</dt><dd><bdi dir="ltr">${r.ok??'—'} / ${r.total??'—'}</bdi></dd></div><div><dt>تأخیر</dt><dd>${numeric(r.rtt,'ms')}</dd></div>${r.measurement==='round_trip_1mib'?`<div><dt>سرعت</dt><dd>${numeric(r.speed,'Mbps')}</dd></div>`:`<div><dt>دریافت</dt><dd>${numeric(r.download,'Mbps')}<small class="tunnel-speed-peak" ${r.download_peak>0?'':'aria-hidden="true"'}>${r.download_peak>0?'اوج '+numeric(r.download_peak,'Mbps'):'&nbsp;'}</small></dd></div><div><dt>ارسال</dt><dd>${numeric(r.upload,'Mbps')}<small class="tunnel-speed-peak" ${r.upload_peak>0?'':'aria-hidden="true"'}>${r.upload_peak>0?'اوج '+numeric(r.upload_peak,'Mbps'):'&nbsp;'}</small></dd></div>`}</dl><button type="button" class="button secondary" data-select-result="${esc(r.id)}" ${(!r.selectable&&!r.cdn_selectable)||pending||stale||test.status!=='completed'?'disabled':''}>ادامه با این روش</button></article>`).join('')}</div><p class="tunnel-muted">این نتایج مربوط به زمان تست هستند؛ کیفیت اتصال ممکن است تغییر کند.</p>`:pending?'<p class="tunnel-muted">آماده‌سازی و بررسی مسیر ممکن است چند دقیقه طول بکشد. بستن صفحه، تست را متوقف نمی‌کند.</p>':'<p class="tunnel-muted">نتیجه‌ای برای نمایش وجود ندارد؛ بررسی اتصال را دوباره اجرا کنید.</p>'}</div>`;
      box.querySelector('[data-cancel-test]')?.addEventListener('click',safe(async()=>{await api(`/tunnel-operations/${testOperation.id}/cancel`,{method:'POST',body:'{}'});await pollTest();}));
      box.querySelectorAll('[data-result-filter]').forEach(b=>b.onclick=()=>{filter=b.dataset.resultFilter;renderResults();});
      box.querySelectorAll('[data-select-result]').forEach(b=>b.onclick=()=>{
        selection=rows.find(r=>r.id===b.dataset.selectResult);
        if(editing&&switching){selectedTestId=test.id;draft.accept_unstable=false;if(!selection.selectable&&selection.cdn_selectable)draft.connection_mode='cdn';switching=false;renderWizard();return;}
        editing=null;
        draft=backpackSetup?.testId===test.id&&backpackSetup?.resultId===selection.id?clone(backpackSetup.draft):{name:`${serverName(test.iran_server_id)} — ${serverName(test.foreign_server_id)}`,public_host:data.servers.find(s=>s.id===test.iran_server_id)?.host||'',tunnel_port:8000,accept_udp:selection.kind==='reverse'&&selection.transport==='udp',peer_host:'',mappings:[{public_port:443,target_port:443}],accept_unstable:false};
        if(!selection.selectable&&selection.cdn_selectable){draft.connection_mode='cdn';draft.accept_unstable=false;}
        renderWizard();
      });
      });
    }
    function renderMethodPicker(){
      const pending=active(testOperation),history=data.tests.filter(t=>Number(t.iran_server_id)===Number(editing.iran_server_id)&&Number(t.foreign_server_id)===Number(editing.foreign_server_id)&&t.status==='completed');
      openModal('تغییر روش اتصال',`<form data-method-picker data-tunnel-wizard class="${test?'has-results':''}"><div class="tunnel-method-intro"><p>${esc(editing.iran?.name||serverName(editing.iran_server_id))} / ${esc(editing.foreign?.name||serverName(editing.foreign_server_id))}</p><p class="tunnel-muted">روش فعلی: <b dir="ltr">${esc(methodLabel(editing))}</b> — نتیجهٔ همین دو سرور را انتخاب کنید یا تست تازه بگیرید. نتیجه باید مربوط به ۲۴ ساعت اخیر باشد.</p></div>${history.length?`<div class="field tunnel-method-history"><label for="tunnel-method-history">بررسی‌های همین دو سرور</label><select id="tunnel-method-history" ${pending?'disabled':''}><option value="">انتخاب نتیجهٔ قبلی</option>${history.map(t=>`<option value="${t.id}" ${t.id===test?.id?'selected':''}>${esc(timeText(new Date(t.updated_at||t.created_at).getTime()/1000))}</option>`).join('')}</select></div>`:''}${!test?'<p class="tunnel-muted">هنوز نتیجه‌ای انتخاب نشده است. برای این دو سرور تست بگیرید.</p>':''}<p class="tunnel-muted">با انتخاب روش، نام تونل و پورت‌های فعلی حفظ می‌شوند. در مرحلهٔ بعد می‌توانید تنظیمات و پشتیبانی UDP را بررسی کنید.</p><div data-test-results></div><div class="form-actions"><button type="button" class="button secondary" data-method-retest ${pending?'disabled':''}>${pending?'در حال بررسی…':'تست دوبارهٔ همین دو سرور'}</button><button type="button" class="button secondary" data-return-edit ${pending?'disabled':''}>بازگشت به ویرایش</button><button type="button" class="button cancel" data-close>انصراف</button></div></form>`,modalOptions());
      const body=wizardBox();body.onsubmit=e=>e.preventDefault();
      body.querySelector('[data-return-edit]').onclick=()=>{switching=false;renderWizard();};
      body.querySelector('#tunnel-method-history')?.addEventListener('change',safe(async e=>{
        const previous=test;test=data.tests.find(t=>t.id===Number(e.target.value))||null;testOperation=null;
        try{if(test)await pollTest(false);}catch(error){test=previous;throw error;}
        if(switching)renderWizard();
      }));
      body.querySelector('[data-method-retest]').onclick=safe(async()=>{
        const answer=await api('/tunnel-tests',{method:'POST',body:JSON.stringify({iran_server_id:Number(editing.iran_server_id),foreign_server_id:Number(editing.foreign_server_id),compare_both:true})});
        if(disposed||!switching)return;test=answer.data;testOperation=answer.operation;data.tests=[test,...data.tests.filter(t=>t.id!==test.id)].slice(0,10);renderHistory();renderWizard();schedule();
      });
      renderResults();enhanceControls(modalBody());
    }
    function field(name,label,value,{number=false,hint=''}={}){return `<div class="field"><label for="bp-${name}">${label}</label><input id="bp-${name}" name="${name}" value="${esc(value)}" class="form-input" type="${number?'number':'text'}" ${number?'min="1" max="65535"':''} required dir="${name==='name'?'auto':'ltr'}">${hint?`<small>${hint}</small>`:''}</div>`;}
    const alertCapability=()=>data.alerting||{available:false,reason:'وضعیت ربات بررسی نشده است؛ صفحه را تازه‌سازی کنید.'};
    function manualMethodFields(){
      if(!selection?.manual)return '';
      const pick=(key,label,values)=>`<div class="field"><label for="bp-manual-${key}">${label}</label><select id="bp-manual-${key}" class="form-input" data-manual-method="${key}">${values.map(([value,text])=>`<option value="${value}" ${selection[key]===value?'selected':''}>${text}</option>`).join('')}</select></div>`;
      const transports=selection.kind==='reverse'?['tcp','tcpmux','stealth','pck','ws','wss','wsmux','wssmux','kcp','quic','udp','xdi','naive','xhttp','reality','sudoku','ledger']:['xdi','paqet','sni','udp','quic','gre'];
      return `<p class="tunnel-muted">ساخت دستی؛ مقایسهٔ سرعت روش‌ها اجرا نمی‌شود.</p><div class="form-grid">${pick('kind','نوع اتصال',[['reverse','Reverse'],['direct','Direct']])}${pick('transport','روش اتصال',transports.map(v=>[v,v==='paqet'?'PCK':v.toUpperCase()]))}${pick('orientation','جهت اتصال',[['normal','معمول'],['swapped','برعکس']])}</div>`;
    }
    function managedMethodFields(method){
      if(!['naive','xhttp','reality'].includes(method.transport))return '';
      const m=draft.managed||={};
      if(!m.server_name)m.server_name=method.transport==='reality'?'www.microsoft.com':method.transport==='xhttp'?'tunnel.speedbox.internal':(draft.peer_host||data.servers.find(s=>Number(s.id)===Number(editing?.iran_server_id||test?.iran_server_id||backpackServers.iran_server_id))?.host||'');
      const input=(name,label,value,hint='',required=true)=>`<div class="field"><label for="bp-managed-${name}">${label}</label><input id="bp-managed-${name}" class="form-input" name="managed_${name}" value="${esc(value||'')}" dir="ltr" ${required?'required':''}><small>${hint}</small></div>`;
      return `<div class="tunnel-managed-fields"><p class="tunnel-muted">ارتباط HTTPS در جهت معمول Reverse؛ اطلاعات امن و ابزارهای لازم خودکار آماده می‌شوند. این روش فقط TCP را منتقل می‌کند.</p><div class="form-grid">${input('server_name',method.transport==='reality'?'نام میزبان REALITY':'نام میزبان TLS',m.server_name,method.transport==='naive'?'IP سرور ایران یا دامنه‌ای که به آن اشاره می‌کند.':'این نام برای تأیید ارتباط امن استفاده می‌شود.')}${method.transport==='reality'?input('target','مقصد REALITY',m.target||m.server_name+':443','مقصد TLS 1.3 / HTTP2 قابل دسترس از سرور ایران.'):''}${method.transport==='xhttp'?input('path','مسیر XHTTP',m.path,'خالی بگذارید تا مسیر خصوصی ساخته شود.',false):''}${method.transport==='naive'?`<div class="field"><label for="bp-managed-connections">اتصال‌های HTTP2</label><input class="form-input" id="bp-managed-connections" name="managed_connections" type="number" min="1" max="16" value="${Number(m.connections)||4}"></div>`:''}</div></div>`;
    }
    function renderSetup(){
      const cdnMethod={engine:'backpack',kind:selection?.kind||editing?.kind,transport:selection?.transport||editing?.transport,orientation:selection?.orientation||editing?.orientation||'normal'};
      const kernelGre=['gre','ip6gre'].includes(cdnMethod.transport);
      if(!window.SpeedboxTunnelCdn?.supported(cdnMethod))draft.connection_mode='direct';
      if(draft.telegram_alerts===undefined)draft.telegram_alerts=editing?false:alertCapability().available;
      if(draft.preserve_client_ip===undefined)draft.preserve_client_ip=true;
      if(['naive','xhttp','reality'].includes(cdnMethod.transport)){draft.accept_udp=false;draft.connection_mode='direct';}
      const portChoices=cdnMethod.kind==='reverse'&&(cdnMethod.orientation||'normal')==='normal'&&!['udp','naive','xhttp','reality'].includes(cdnMethod.transport);
      const encryptions=backpackEncryptionModes(cdnMethod);
      const encryption=encryptions.includes(draft.encryption)?draft.encryption:'';
      const protocol=draft.port_protocol||(draft.accept_udp?'both':'tcp');
      const protocolField=portChoices?`<div class="field"><label for="bp-port-protocol">پروتکل پورت کاربران</label><select class="form-input" id="bp-port-protocol" name="port_protocol">${[['tcp','TCP'],['udp','UDP'],['both','TCP و UDP']].map(([value,label])=>`<option value="${value}" ${protocol===value?'selected':''}>${label}</option>`).join('')}</select></div>`:'';
      const encryptionField=encryptions.length?`<div class="field"><label for="bp-encryption">رمزنگاری بین دو سرور</label><select class="form-input" id="bp-encryption" name="encryption"><option value="">speedbox</option>${encryptions.map(value=>`<option value="${value}" ${encryption===value?'selected':''}>${value}</option>`).join('')}</select></div>`:'';
      openModal(editing?'ویرایش تونل BackPack':'ساخت تونل BackPack',`<form data-tunnel-setup data-tunnel-wizard class="tunnel-builder">${methodSummary({...editing,...selection},[serverName(editing?.iran_server_id||test?.iran_server_id||backpackServers.iran_server_id),serverName(editing?.foreign_server_id||test?.foreign_server_id||backpackServers.foreign_server_id)],editing?'<button type="button" class="button secondary" data-change-method>تغییر روش اتصال</button>':'')}${manualMethodFields()}${managedMethodFields(cdnMethod)}${editing&&selection?`<p class="tunnel-warning tunnel-method-warning">روش جدید: <b dir="ltr">${esc(methodLabel(selection))}</b>${selection.orientation==='swapped'?' — حالت برعکس':''}. با ذخیره، ارتباط موقتاً قطع می‌شود؛ روش جدید پس از تأیید اتصال ثبت خواهد شد.</p>`:''}<div class="form-grid">${field('name','نام تونل',draft.name)}${field('public_host','آدرس اتصال کاربران',draft.public_host,{hint:'IP یا دامنهٔ ورودی سرور ایران؛ این آدرس در کانفیگ کاربران استفاده می‌شود.'})}${kernelGre?'':field('tunnel_port','پورت ارتباط بین دو سرور',draft.tunnel_port,{number:true,hint:'این پورت برای ارتباط خود تونل است؛ با پورت کاربران متفاوت باشد.'})}</div>${window.SpeedboxTunnelCdn?.render(draft,cdnMethod,{editing:!!editing,blockedDirect:!!selection&&!selection.manual&&!selection.selectable,listener:{side:cdnMethod.orientation==='swapped'?'خارج':'ایران',host:data.servers.find(s=>Number(s.id)===Number(cdnMethod.orientation==='swapped'?(editing?.foreign_server_id||test?.foreign_server_id||backpackServers.foreign_server_id):(editing?.iran_server_id||test?.iran_server_id||backpackServers.iran_server_id)))?.host||''}})||''}<div class="tunnel-mapping-heading"><h4>پورت‌های اتصال</h4><button type="button" class="button secondary" data-add-mapping><span aria-hidden="true">+</span> افزودن پورت</button></div><div data-mapping-list></div>${protocolField}${encryptionField}${portChoices?'':`<div class="switch-field"><span>ترافیک UDP هم منتقل شود</span><label class="switch-line ios"><input name="accept_udp" type="checkbox" ${draft.accept_udp?'checked':''} ${(selection?.kind||editing?.kind)==='reverse'&&(selection?.transport||editing?.transport)==='udp'&&(selection?.orientation||editing?.orientation||'normal')==='normal'?'required':''} aria-label="انتقال ترافیک UDP"></label></div><p class="tunnel-muted">برای نودهایی مانند Hysteria و TUIC، پشتیبانی UDP لازم است.${(selection?.kind||editing?.kind)==='reverse'&&(selection?.transport||editing?.transport)==='udp'&&(selection?.orientation||editing?.orientation||'normal')==='normal'?' روش Reverse UDP فقط ترافیک UDP را منتقل می‌کند.':''}</p>`}<div class="switch-field network-toggle"><span>حفظ IP واقعی کاربران</span><label class="switch-line ios"><input name="preserve_client_ip" type="checkbox" ${draft.preserve_client_ip?'checked':''} aria-label="حفظ IP واقعی کاربران" aria-describedby="backpack-client-ip-help"></label></div><p id="backpack-client-ip-help" class="tunnel-muted">برای نودهای V2Ray با محدودیت مبتنی بر IP روشن کنید. در تونل اختصاصی WireGuard، OpenVPN، AnyConnect، IKEv2، L2TP/IPsec یا Outline خاموش بگذارید.</p><div class="switch-field network-toggle tunnel-alert-setting"><span>هشدار قطع تونل در تلگرام</span><label class="switch-line ios"><input name="telegram_alerts" type="checkbox" ${draft.telegram_alerts?'checked':''} aria-label="هشدار قطع تونل در تلگرام" ${!alertCapability().available?'aria-disabled="true"':''}></label></div>${!alertCapability().available?`<p class="tunnel-muted">${esc(alertCapability().reason)}</p>`:''}<details class="tunnel-advanced" ${expanded?'open':''}><summary>تنظیمات پیشرفته</summary><div class="field"><label for="bp-peer_host">${kernelGre?'آدرس سمت خارج GRE':'آدرس ارتباط بین دو سرور'}</label><input class="form-input" id="bp-peer_host" name="peer_host" dir="ltr" value="${esc(draft.peer_host)}" placeholder="خودکار از اطلاعات سرور"><small>اگر این ارتباط باید با دامنه یا IP دیگری برقرار شود، اینجا وارد کنید.</small></div>${kernelGre?`<div class="field"><label for="bp-gre-local">آدرس سمت ایران GRE</label><input id="bp-gre-local" name="gre_local_host" class="form-input" dir="ltr" value="${esc(draft.gre_local_host||'')}" placeholder="خودکار از اطلاعات سرور"><small>برای مسیر سفارشی، IP هر دو سمت را وارد کنید.</small></div>`:''}</details>${draft.connection_mode!=='cdn'&&selection?.status==='unstable'?`<label class="tunnel-check tunnel-warning"><input name="accept_unstable" type="checkbox" required ${draft.accept_unstable?'checked':''}>این روش در تست ناپایدار بود؛ با اطلاع از نتیجه انتخابش می‌کنم.</label>`:''}<div class="form-actions network-navigation"><button class="button primary" type="submit">${editing?'ذخیره و اعمال تغییرات':'ساخت تونل'}</button>${!editing?'<button type="button" class="button network-back" data-back-results>بازگشت</button>':''}<button type="button" class="button cancel" data-close>انصراف</button></div></form>`,modalOptions());

      const form=wizardBox();
      const managed=['naive','xhttp','reality'].includes(cdnMethod.transport);
      if(managed)form.elements.accept_udp.disabled=true;
      const direction=form.querySelector('[data-manual-method="orientation"]');
      if(direction&&(managed||kernelGre||cdnMethod.transport==='paqet'))direction.disabled=true;
      const capture=()=>{for(const name of ['name','public_host','peer_host'])draft[name]=form.elements[name].value;if(form.elements.tunnel_port)draft.tunnel_port=Number(form.elements.tunnel_port.value);if(kernelGre){draft.tunnel_port=0;draft.gre_local_host=form.elements.gre_local_host.value;}else delete draft.gre_local_host;
        if(form.elements.port_protocol){draft.port_protocol=form.elements.port_protocol.value;draft.accept_udp=draft.port_protocol!=='tcp';}
        else {delete draft.port_protocol;draft.accept_udp=form.elements.accept_udp.checked;}
        if(form.elements.encryption)draft.encryption=form.elements.encryption.value;
        else delete draft.encryption;
        draft.preserve_client_ip=form.elements.preserve_client_ip.checked;draft.telegram_alerts=form.elements.telegram_alerts.checked;if(form.elements.accept_unstable)draft.accept_unstable=form.elements.accept_unstable.checked;expanded=form.querySelector('details').open;
        if(['naive','xhttp','reality'].includes(cdnMethod.transport)){draft.managed={server_name:form.elements.managed_server_name.value};for(const key of ['target','path','connections'])if(form.elements['managed_'+key]?.value)draft.managed[key]=key==='connections'?Number(form.elements['managed_'+key].value):form.elements['managed_'+key].value;draft.accept_udp=false;}
        window.SpeedboxTunnelCdn?.capture(form,draft);};
      form.querySelectorAll('[data-manual-method]').forEach(el=>el.addEventListener('change',()=>{
        capture();selection[el.dataset.manualMethod]=el.value;
        delete draft.port_protocol;
        if(!backpackEncryptionModes(selection).includes(draft.encryption))delete draft.encryption;
        if(draft.cdn){draft.cdn.test_id=null;draft.__cdnMessage='روش اتصال تغییر کرده است؛ مسیر CDN را دوباره بررسی کنید.';}
        const supported=selection.kind==='reverse'?['tcp','tcpmux','stealth','pck','ws','wss','wsmux','wssmux','kcp','quic','udp','xdi','naive','xhttp','reality','sudoku','ledger']:['xdi','paqet','sni','udp','quic','gre'];
        if(!supported.includes(selection.transport))selection.transport=supported[0];
        if(selection.transport==='paqet'||['naive','xhttp','reality','gre','ip6gre'].includes(selection.transport))selection.orientation='normal';
        if(['naive','xhttp','reality'].includes(selection.transport))draft.accept_udp=false;
        if(selection.kind==='reverse'&&selection.transport==='udp'&&selection.orientation==='normal')draft.accept_udp=true;
        renderWizard();
      }));
      form.querySelector('[data-change-method]')?.addEventListener('click',safe(async()=>{
        capture();switching=true;const tunnelId=editing.id;renderWizard();
        const answer=await api(`/tunnels/${tunnelId}/tests`);
        if(disposed||!switching||editing?.id!==tunnelId)return;
        data.tests=[...answer.data,...data.tests.filter(t=>!answer.data.some(x=>x.id===t.id))];
        const recent=answer.data[0];
        if(!test||Number(test.iran_server_id)!==Number(editing.iran_server_id)||Number(test.foreign_server_id)!==Number(editing.foreign_server_id)){test=recent||null;testOperation=null;}
        renderWizard();
        if(test){await pollTest(false);if(switching)renderWizard();}
      }));
      form.elements.telegram_alerts.addEventListener('change',()=>{if(form.elements.telegram_alerts.checked&&!alertCapability().available){form.elements.telegram_alerts.checked=false;draft.telegram_alerts=false;toast(alertCapability().reason,'error');}});
      form.addEventListener('input',capture);form.addEventListener('change',capture);
      form.querySelector('[data-back-results]')?.addEventListener('click',()=>{capture();if(!selection.manual)backpackSetup={testId:test.id,resultId:selection.id,draft:clone(draft)};editing=null;draft=null;selection=null;renderWizard();});
      form.querySelector('[data-add-mapping]').onclick=()=>{capture();if(draft.mappings.length>=20){toast('حداکثر ۲۰ پورت می‌توانید اضافه کنید.','error');return;}draft.mappings.push({public_port:0,target_port:0});renderMappings();};
      function renderMappings(){retainView(()=>{form.querySelector('[data-mapping-list]').innerHTML=draft.mappings.map((m,i)=>`<div class="tunnel-mapping-row"><div class="field"><label for="bp-public-${i}">پورت اتصال کاربران روی ایران</label><input class="form-input" id="bp-public-${i}" type="number" min="1" max="65535" value="${m.public_port||''}" data-map="public_port" data-index="${i}" required dir="ltr"></div><span class="tunnel-map-arrow" aria-hidden="true">←</span><div class="field"><label for="bp-target-${i}">پورت نود روی سرور خارج</label><input class="form-input" id="bp-target-${i}" type="number" min="1" max="65535" value="${m.target_port||''}" data-map="target_port" data-index="${i}" required dir="ltr"></div><button type="button" class="button danger" data-remove-map="${i}" ${draft.mappings.length===1?'disabled':''} aria-label="حذف این پورت">حذف</button></div>`).join('');form.querySelectorAll('[data-map]').forEach(input=>input.oninput=()=>draft.mappings[Number(input.dataset.index)][input.dataset.map]=Number(input.value));form.querySelectorAll('[data-remove-map]').forEach(b=>b.onclick=()=>{draft.mappings.splice(Number(b.dataset.removeMap),1);renderMappings();});});}
      renderMappings();enhanceControls(modalBody());
      const methodPayload=()=>selection?.manual?{creation_mode:'manual',iran_server_id:Number(backpackServers.iran_server_id),foreign_server_id:Number(backpackServers.foreign_server_id),kind:selection.kind,transport:selection.transport,orientation:selection.orientation}:selection?{test_id:editing?selectedTestId:test.id,result_id:selection.id}:{};
      window.SpeedboxTunnelCdn?.bind(form,draft,cdnMethod,{api,tunnelId:editing?.id,captureAll:capture,redraw:renderWizard,toast,payload:()=>({...draft,engine:'backpack',...(editing?{tunnel_id:editing.id}:{}),...methodPayload()})});
      form.onsubmit=safe(async()=>{if(!form.reportValidity())return;capture();const payload={...draft,...methodPayload()};const answer=await api(editing?`/tunnels/${editing.id}`:'/tunnels',{method:editing?'PUT':'POST',body:JSON.stringify(payload)});if(disposed)return;toast(answer.message);closeModal();editing=null;draft=null;selection=null;wizard=false;await refreshCards();});
    }
    const maintenancePath=t=>`/${t.engine&&t.engine!=='backpack'?'network-tunnels':'tunnels'}/${t.id}/actions`;
    function maintenanceScope(t){
      if(t.engine&&t.engine!=='backpack')return [Number(t.iran_server_id),Number(t.foreign_server_id)].sort((a,b)=>a-b);
      const ids=new Set([Number(t.iran_server_id||t.iran?.id),Number(t.foreign_server_id||t.foreign?.id)]);
      let changed;
      do{changed=false;for(const item of data.data.filter(x=>x.status!=='deleted'&&(!x.engine||x.engine==='backpack'))){
        const a=Number(item.iran_server_id||item.iran?.id),b=Number(item.foreign_server_id||item.foreign?.id);
        if(ids.has(a)||ids.has(b)){if(!ids.has(a)||!ids.has(b))changed=true;ids.add(a);ids.add(b);}
      }}while(changed);
      return [...ids].sort((a,b)=>a-b);
    }
    async function openMaintenance(t,action,requestApi=api){
      maintenance={t,action,api:requestApi,ids:maintenanceScope(t),selected:['iran','foreign'],operation:null,checking:true,result:null};
      renderMaintenance();
      await requestMaintenanceStatus();
    }
    async function requestMaintenanceStatus(){
      const current=maintenance;if(!current)return;
      current.checking=true;current.result=null;current.error=null;renderMaintenance();
      try{
        const answer=await current.api(maintenancePath(current.t),{method:'POST',body:JSON.stringify({action:'maintenance-status'})});
        if(disposed||maintenance!==current)return;
        current.operation={...answer.data,status:'queued'};await refreshCards();schedule();
      }catch(error){if(maintenance===current){current.checking=false;current.error=error.message;renderMaintenance();}throw error;}
    }
    async function refreshMaintenance(){
      const current=maintenance;if(!current?.operation||!active(current.operation))return;
      if(!modalBody().querySelector('[data-maintenance-form]')){maintenance=null;return;}
      const answer=await api(`/tunnel-operations/${current.operation.id}`);
      if(disposed||maintenance!==current)return;
      current.operation=answer.data;
      if(!active(current.operation)){
        current.checking=false;current.result=current.operation.result||{};
        for(const item of data.data)if(item.operation?.id===current.operation.id)item.operation=current.operation;
        renderCards();
        for(const [id,host] of Object.entries(current.result.hosts||{}))if(host.status)data.host_status={...data.host_status,[id]:host.status};
        if(current.operation.action!=='maintenance-status')toast(current.operation.message,current.operation.status==='succeeded'?'success':'error');
      }
      renderMaintenance();
    }
    function renderMaintenance(){
      const current=maintenance;if(!current||disposed)return;
      const optimize=current.action==='optimize',pending=active(current.operation)||current.checking;
      const allIds=optimize?[Number(current.t.iran_server_id||current.t.iran?.id),Number(current.t.foreign_server_id||current.t.foreign?.id)]:current.ids;
      const states=allIds.map(id=>{const side=id===Number(current.t.iran_server_id||current.t.iran?.id)?'iran':'foreign';return {id,server:data.servers.find(s=>Number(s.id)===id),status:current.result?.hosts?.[id]?.status||current.result?.hosts?.[side]?.status};});
      const unknown=states.some((x,index)=>(!optimize||current.selected.includes(index===0?'iran':'foreign'))&&(!x.status||x.status.error));
      const needsUpdate=states.some(x=>x.status&&!x.status.up_to_date);
      const statusText=s=>!s||s.error?'بررسی نشده':optimize?(s.optimized?'بهینه‌سازی شده':'نیاز به بهینه‌سازی'):(s.up_to_date?'به‌روز':'نیازمند به‌روزرسانی');
      openModal(optimize?'بهینه‌سازی سرورهای تونل':'به‌روزرسانی موتور تونل',`<form data-maintenance-form><div class="tunnel-maintenance-intro"><p>${optimize?'سرورهای موردنظر را برای بهینه‌سازی انتخاب کنید.':'نسخهٔ ابزار تونل روی سرورها بررسی و در صورت نیاز به‌روزرسانی می‌شود.'}</p><p class="tunnel-muted">${optimize?'این عملیات تنظیمات عمومی سرور را تغییر می‌دهد و روی همهٔ تونل‌ها و سرویس‌های آن سرور اثر دارد.':'به‌روزرسانی می‌تواند ارتباط تونل‌های این سرورها را موقتاً قطع کند. فقط نسخهٔ سازگارِ همراه پنل نصب می‌شود.'+(current.t.engine==='gre'?' این عملیات کرنل لینوکس را ارتقا نمی‌دهد.':'')}</p></div><div class="tunnel-host-list">${states.map(({id,server,status},index)=>`<section class="tunnel-host-row"><div class="tunnel-host-heading">${optimize?`<label class="tunnel-host-choice"><input type="checkbox" name="side" value="${index===0?'iran':'foreign'}" ${current.selected.includes(index===0?'iran':'foreign')?'checked':''} ${pending?'disabled':''}><span>${index===0?'سرور ایران':'سرور خارج'}</span></label>`:`<span>${id===Number(current.t.iran_server_id||current.t.iran?.id)?'سرور ایران':id===Number(current.t.foreign_server_id||current.t.foreign?.id)?'سرور خارج':'سرور وابسته'}</span>`}<strong>${esc(server?.name||'سرور')}</strong><span class="badge ${status&&(optimize?status.optimized:status.up_to_date)&&!status.error?'online':'degraded'}">${statusText(status)}</span></div>${!optimize?`<dl class="tunnel-version-pair"><dt>نسخهٔ نصب‌شده</dt><dd><bdi dir="ltr">${esc(status?.version||'نامشخص')}</bdi></dd><dt>نسخهٔ قابل نصب</dt><dd><bdi dir="ltr">${esc(status?.target_version||'—')}</bdi></dd></dl>`:''}<div class="tunnel-host-checked">${checkedTime(status?.checked_at)}</div>${status?.error?`<p class="tunnel-error">${esc(status.error)}</p>`:''}</section>`).join('')}</div>${!optimize&&states.length>2?`<p class="tunnel-muted tunnel-maintenance-note">این سرورها بین چند تونل مشترک‌اند؛ هر ${states.length.toLocaleString('fa-IR')} سرور وابسته با هم بررسی می‌شوند.</p>`:''}${pending?`<div class="tunnel-maintenance-progress" role="status"><span>${esc(current.operation?.message||'در حال دریافت وضعیت سرورها…')}</span>${progress(current.operation)}<small>خروج از این پنجره، عملیات را متوقف نمی‌کند.</small></div>`:''}${!pending&&current.operation?`<p class="tunnel-operation-result" role="status">${esc(current.operation.message)}</p>`:''}${current.error||current.result?.error?`<p class="tunnel-error" role="alert">${esc(current.error||current.result.error)}</p>`:''}${current.result?.hosts?`<div class="tunnel-maintenance-reports">${Object.entries(current.result.hosts).filter(([key])=>/^\d+$/.test(key)||!Object.keys(current.result.hosts).some(k=>/^\d+$/.test(k))).map(([,host])=>host).filter(host=>host.logs?.length||host.error||host.rollback_error).map(host=>`<details><summary>گزارش ${esc(host.name)}</summary><pre class="log-box" dir="ltr">${esc([...(host.logs||[]),host.error,host.rollback_error].filter(Boolean).join('\n'))}</pre></details>`).join('')}</div>`:''}<div class="form-actions"><button type="submit" class="button primary" ${pending||unknown||(!optimize&&!needsUpdate)?'disabled':''}>${optimize?'بهینه‌سازی':'به‌روزرسانی'}</button><button type="button" class="button secondary" data-maintenance-refresh ${pending?'disabled':''}>بررسی دوباره</button><button type="button" class="button cancel" data-close>انصراف</button></div></form>`,{kind:'tunnel',onClose:()=>{maintenance=null;}});
      const form=modalBody().querySelector('[data-maintenance-form]');
      form.querySelectorAll('[name=side]').forEach(input=>input.onchange=()=>{current.selected=[...form.querySelectorAll('[name=side]:checked')].map(x=>x.value);renderMaintenance();});
      form.querySelector('[data-maintenance-refresh]').onclick=safe(requestMaintenanceStatus);
      form.onsubmit=safe(async()=>{
        if(pending||unknown||(!optimize&&!needsUpdate))return;
        if(optimize&&!current.selected.length)throw Error('حداقل یک سرور را انتخاب کنید.');
        const payload=optimize?{action:'optimize',confirm:true,sides:current.selected}:{action:'engine-update',confirm:true,server_ids:current.ids};
        const answer=await current.api(maintenancePath(current.t),{method:'POST',body:JSON.stringify(payload)});
        if(disposed||maintenance!==current)return;
        current.operation={...answer.data,status:'queued'};current.checking=false;current.result=null;current.error=null;
        toast(answer.message);renderMaintenance();await refreshCards();schedule();
      });
    }

    async function operation(t,action){const answer=await api(`/tunnels/${t.id}/actions`,{method:'POST',body:JSON.stringify({action})});if(disposed)return;toast(answer.message);if(action==='logs'){if(active(answer.data))logOperation=answer.data.id;else showLogs(answer.data);}await refreshCards();}
    function confirmDelete(t){
      let closed=false;const options={...modalOptions(),onClose:()=>{closed=true;}};
      openModal('حذف تونل',`<p>تونل «${esc(t.name)}» حذف شود؟ پاک‌سازی روی هر دو سرور امتحان می‌شود؛ عدم دسترسی مانع حذف از پنل نمی‌شود.</p><div class="form-actions"><button type="button" class="button server-delete-confirm" data-confirm-tunnel-delete>حذف</button></div>`,options);
      modalBody().querySelector('[data-confirm-tunnel-delete]').onclick=safe(async()=>{
        const answer=await api(`/tunnels/${t.id}/actions`,{method:'POST',body:JSON.stringify({action:'delete',confirm:true})});
        if(closed||disposed)return;
        openModal('حذف تونل','<p>در حال حذف تونل…</p>',options);
        const poll=async()=>{
          if(closed||disposed)return;
          try{
            const {data}=await api(`/tunnel-operations/${answer.data.id}`);
            if(closed||disposed)return;
            if(!active(data)){await refreshCards();if(!closed)openModal('نتیجهٔ حذف',`<p>${esc(data.message)}</p>`,options);return;}
          }catch(e){if(e.name==='AbortError')return;}
          timerDelete=setTimeout(poll,2000);
        };poll();
      });
    }
    function details(t){
      const s=t.settings;
      openModal('جزئیات تونل BackPack',`<div class="tunnel-details"><section class="tunnel-detail-summary"><header><h3>${esc(t.name)}</h3>${badge(t.status)}</header><p class="tunnel-muted">${esc(t.message)}</p><dl><dt>سرور ایران</dt><dd>${esc(t.iran?.name)}</dd><dt>سرور خارج</dt><dd>${esc(t.foreign?.name)}</dd><dt>آدرس کاربران</dt><dd>${s.mappings.map(m=>`<bdi class="tunnel-detail-endpoint" dir="ltr">${esc(endpoint(s.public_host,m.public_port,m.public_end))}</bdi>`).join('')}</dd><dt>پورت ارتباط دو سرور</dt><dd><bdi dir="ltr">${s.tunnel_port}</bdi></dd></dl></section>${window.SpeedboxTunnelCdn?.details(t)||''}<div class="tunnel-end-status">${[['iran','سرور ایران'],['foreign','سرور خارج']].map(([side,label])=>{const r=t.remote_status?.[side],m=r?.metrics;return `<section><h4>${label}</h4><p>${r?.error?esc(r.error):!r?'هنوز بررسی نشده':r.active?'سرویس روشن است':'سرویس متوقف است'}</p><dl><dt>وضعیت ارتباط</dt><dd>${m?.connected===true?'برقرار':m?.connected===false?'قطع':'تأیید نشده'}</dd><dt>دریافت / ارسال</dt><dd><bdi dir="ltr">${bytes(m?.bytes_in)} / ${bytes(m?.bytes_out)}</bdi></dd><dt>آخرین بررسی</dt><dd>${timeValue(r?.checked_at)}</dd></dl></section>`;}).join('')}</div><section class="tunnel-node-options"><header><h4>استفاده برای نود</h4><p>نود روی سرور خارج اجرا می‌شود؛ آدرس اتصال کاربران، سرور ایران است.</p></header><div class="tunnel-node-grid"><div class="field"><label for="tunnel-node-mapping">پورت موردنظر</label><select class="form-input" id="tunnel-node-mapping">${s.mappings.map((m,i)=>`<option value="${i}">${m.public_port} ← ${m.target_port}</option>`).join('')}</select></div><button type="button" class="button secondary" data-create-tunnel-node ${!t.foreign?.machine_id?'disabled':''}>ساخت نود جدید</button><div class="field"><label for="tunnel-existing-node">نود موجود روی سرور خارج</label><select class="form-input" id="tunnel-existing-node"><option value="">انتخاب کنید</option>${(t.nodes||[]).map(n=>`<option value="${n.id}">${esc(n.name)} — ${n.server_port}</option>`).join('')}</select></div><button type="button" class="button secondary" data-edit-tunnel-node>استفاده برای نود موجود</button></div><p class="tunnel-muted">فرم نود باز می‌شود؛ تغییرات پس از بررسی و ذخیرهٔ شما اعمال خواهند شد. تنظیمات TLS و دامنهٔ آن را هم بررسی کنید.</p></section></div>`,{kind:'tunnel'});
      const body=modalBody(),prefill=()=>{const m=s.mappings[Number(body.querySelector('#tunnel-node-mapping').value)];return {machine_id:t.foreign.machine_id,host:s.public_host,port:String(m.public_port),server_port:m.target_port};};
      body.querySelector('[data-create-tunnel-node]').onclick=safe(async()=>{await openNode(null,{...prefill(),name:t.name});});
      body.querySelector('[data-edit-tunnel-node]').onclick=safe(async()=>{const node=t.nodes.find(n=>n.id===Number(body.querySelector('#tunnel-existing-node').value));if(!node)throw Error('یک نود موجود انتخاب کنید.');const p=prefill();if(node.server_port!==p.server_port)throw Error('پورت مقصد تونل باید با پورت اجرای این نود برابر باشد.');await openNode(node,p);});
    }
    function showLogs(op){const result=op.result||{};openModal('گزارش دو سرور',`<div class="tunnel-log-columns">${[['iran','سرور ایران'],['foreign','سرور خارج']].map(([k,l])=>`<section><h4>${l}</h4><pre class="log-box" dir="ltr">${esc(result[k]?.text||result[k]?.error||'گزارشی دریافت نشد.')}</pre></section>`).join('')}</div>`);}
    return {load,dispose(){disposed=true;for(const pending of statusWaits)pending.finish();clearTimeout(timerDelete);actionMobile.removeEventListener('change',syncActionAccessibility);window.removeEventListener('resize',closeActionMenus);window.removeEventListener('scroll',closeActionMenusOnScroll,true);network?.dispose();maintenance=null;wizard=false;version++;clearTimeout(timer);clearTimeout(refreshTimer);}};
  }
  return {mount};
})();





