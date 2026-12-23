#!/usr/bin/env python3
"""Bounded, authenticated engine tests. No global routes, firewall or sysctl edits."""
import contextlib,hmac,ipaddress,json,os,re,shutil,socket,statistics,struct,subprocess,sys,threading,time,urllib.request
from pathlib import Path
ROOT=Path('/var/lib/speedbox-network-tests')
GOST=Path('/opt/speedbox-network')
sys.path.insert(0,str(Path(__file__).resolve().parent))
import wat
SAMPLES=20
BULK=8*1024*1024
PACKETS=256

def run(args,check=True):
 return subprocess.run(args,text=True,capture_output=True,timeout=12,check=check)
def identity(value):
 if not isinstance(value,str) or not re.fullmatch('[a-f0-9]{32}',value):raise ValueError('invalid test identity')
 return value
def folder(value):return ROOT/identity(value)
def atomic(path,value):
 path.parent.mkdir(parents=True,exist_ok=True,mode=0o700);tmp=path.with_suffix('.tmp');tmp.write_text(json.dumps(value));tmp.chmod(0o600);tmp.replace(path)
def read(path):return json.loads(path.read_text())
def validate(c):
 identity(c['id'])
 if c['engine'] not in ('gost','gre','wattunnel') or c['side'] not in ('iran','foreign'):raise ValueError('invalid engine or side')
 if not re.fullmatch('[a-f0-9]{64}',c['token']):raise ValueError('invalid test token')
 family=6 if c['ip_family']=='ipv6' else 4 if c['ip_family']=='ipv4' else 0
 if not family or ipaddress.ip_address(c['peer_host']).version!=family:raise ValueError('invalid peer address family')
 if c['engine']=='gost':
  if c['version'] not in ('2.11.5','3.0.0','3.3.3') or c['transport'] not in ('tcp','grpc') or (c['transport']=='grpc' and c['version'] not in ('3.0.0','3.3.3')):raise ValueError('invalid GOST method')
  if c['transport']=='grpc' and (type(c.get('backend_port')) is not int or not 33000<=c['backend_port']<=60000 or c['backend_port'] in c.get('reserved_ports',[])):raise ValueError('invalid private grpc echo port')
 elif c['engine']=='wattunnel':
  if c['version']!=wat.VERSION or c['transport'] not in wat.CARRIERS or type(c.get('reverse')) is not bool:raise ValueError('invalid WatTunnel method')
  if c['transport']=='icmp' and family!=4:raise ValueError('ICMP is IPv4 only')
  if c['transport']=='udp' and c['reverse']:raise ValueError('UDP cannot reverse')
  if ipaddress.ip_address(c['local_endpoint']).version!=family:raise ValueError('invalid Iran endpoint')
  if type(c.get('backend_port')) is not int or not 33000<=c['backend_port']<=60000:raise ValueError('invalid test backend port')
 else:
  if c['transport'] not in ('gre','gretap','ip6gre','ip6gretap') or c['transport'].startswith('ip6')!=(family==6):raise ValueError('invalid GRE method')
  if ipaddress.ip_address(c['local_endpoint']).version!=family:raise ValueError('invalid local address')
  for key in ('inner_iran','inner_foreign'):
   if ipaddress.ip_address(c[key]).version!=4:raise ValueError('invalid test subnet')
  a=ipaddress.ip_address(c['inner_iran']);b=ipaddress.ip_address(c['inner_foreign']);block=ipaddress.ip_network('10.253.0.0/16')
  if a==b or a not in block or b not in block or int(a)//4!=int(b)//4 or not 1<=int(c['gre_key'])<=4294967295:raise ValueError('invalid test key or subnet')
 if c['side']=='iran' and not (c['engine']=='wattunnel' and c['reverse']) and not 1<=int(c['peer_port'])<=65535:raise ValueError('invalid peer port')
 return c

def iface(c):return 'sbt'+c['id'][:11]
def alias(c):return 'speedbox-probe:'+c['id']
def owned_legacy_gre(c,link):
 # Recovery of the old alias-less probe requires the saved complete config
 # and a match of type, endpoints, key, address and the sole /32 test route.
 try:
  validate(c)
  if link.get('ifalias'):return False
  info=link.get('linkinfo',{});data=info.get('info_data',{})
  local=c['local_endpoint'] if c['side']=='iran' else c['peer_host']
  peer=c['peer_host'] if c['side']=='iran' else c['local_endpoint']
  own=c['inner_'+c['side']];other=c['inner_foreign' if c['side']=='iran' else 'inner_iran']
  def key(v):
   if isinstance(v,str) and '.' in v:return int(ipaddress.IPv4Address(v))
   return int(v)
  if info.get('info_kind')!=c['transport'] or str(data.get('local'))!=local or str(data.get('remote'))!=peer:return False
  if key(data.get('ikey',data.get('key')))!=int(c['gre_key']) or key(data.get('okey',data.get('key')))!=int(c['gre_key']):return False
  addresses=json.loads(run(['ip','-j','address','show','dev',iface(c)]).stdout)
  addrs=[a for row in addresses for a in row.get('addr_info',[]) if a.get('family')=='inet']
  if len(addrs)!=1 or addrs[0].get('local')!=own or addrs[0].get('prefixlen')!=32:return False
  routes=json.loads(run(['ip','-j','route','show','dev',iface(c)]).stdout)
  return len(routes)==1 and str(routes[0].get('dst','')).removesuffix('/32')==other and routes[0].get('prefsrc')==own
 except (ValueError,KeyError,TypeError,OSError,subprocess.SubprocessError):return False

def cleanup(c):
 if c['engine']!='gre':return
 answer=run(['ip','-j','-d','link','show','dev',iface(c)],False)
 if answer.returncode:return
 links=json.loads(answer.stdout)
 if not links or (links[0].get('ifalias')!=alias(c) and not owned_legacy_gre(c,links[0])):raise RuntimeError('test interface ownership differs; interface kept')
 run(['ip','link','delete','dev',iface(c)])

def setup_gre(c):
 name=iface(c);local=c['local_endpoint'] if c['side']=='iran' else c['peer_host'];peer=c['peer_host'] if c['side']=='iran' else c['local_endpoint']
 own=c['inner_'+c['side']];other=c['inner_foreign' if c['side']=='iran' else 'inner_iran']
 if run(['ip','link','show','dev',name],False).returncode==0:raise RuntimeError('test interface already exists')
 for address in (own,other):
  # Refuse a pre-existing specific route. Never replace a host's route.
  found=run(['ip','-j','route','show','match',address+'/32'])
  if any(row.get('dst','default')!='default' for row in json.loads(found.stdout)):raise RuntimeError('test address overlaps an existing route')
 args=['ip','link','add',name,'type',c['transport'],'local',local,'remote',peer,'key',str(c['gre_key'])]
 args+=['hoplimit','64','encaplimit','4'] if c['transport'].startswith('ip6') else ['ttl','64']
 run(args)
 try:
  run(['ip','link','set','dev',name,'alias',alias(c)])
  links=json.loads(run(['ip','-j','link','show','dev',name]).stdout)
  if not links or links[0].get('ifalias')!=alias(c):raise RuntimeError('temporary interface ownership was not recorded')
  run(['ip','link','set','dev',name,'mtu','1400'])
  run(['ip','address','add',own+'/32','dev',name])
  run(['ip','link','set','dev',name,'up'])
  run(['ip','route','add',other+'/32','dev',name,'src',own])
 except BaseException:
  cleanup(c);raise

def line(sock):
 buf=bytearray()
 while len(buf)<2048:
  b=sock.recv(1)
  if not b:raise ConnectionError('short test response')
  if b==b'\n':return json.loads(buf)
  buf.extend(b)
 raise ValueError('test header too long')
def send(sock,value):sock.sendall(json.dumps(value).encode()+b'\n')
def exact(sock,size):
 buf=bytearray()
 while len(buf)<size:
  data=sock.recv(size-len(buf))
  if not data:raise ConnectionError('short test frame')
  buf.extend(data)
 return bytes(buf)

class Echo:
 def __init__(self,host,token,port=0):
  self.token=token;family=socket.AF_INET6 if ':' in host else socket.AF_INET
  self.tcp=socket.socket(family);self.udp=socket.socket(family,socket.SOCK_DGRAM);self.udp.setsockopt(socket.SOL_SOCKET,socket.SO_RCVBUF,1048576)
  self.tcp.bind((host,port));self.port=self.tcp.getsockname()[1];self.udp.bind((host,self.port));self.tcp.listen(4);self.tcp.settimeout(.5);self.udp.settimeout(.5)
  self.closed=False;self.slots=threading.BoundedSemaphore(4);self.uploads={}
 def authorized(self,q):return isinstance(q.get('token'),str) and hmac.compare_digest(q['token'],self.token)
 def tcp_client(self,conn):
  try:
   with conn:
    conn.settimeout(5);q=line(conn)
    if not self.authorized(q):return
    mode=q.get('op')
    if mode=='echo':send(conn,{'seq':q.get('seq')})
    elif mode=='download':
     data=b'x'*32768
     for _ in range(BULK//len(data)):conn.sendall(data)
    elif mode in ('upload-frames','upload-sample'):
     n=0
     while True:
      size=struct.unpack('!I',exact(conn,4))[0]
      if size==0:break
      if size>32768 or n+size>BULK:raise ValueError('invalid upload frame size')
      data=exact(conn,size)
      if data!=b'x'*size:raise ValueError('upload frame integrity failed')
      n+=len(data)
      if mode=='upload-sample':send(conn,{'bytes':n})
     send(conn,{'bytes':n,'done':True})
  except (OSError,ValueError):pass
  finally:self.slots.release()
 def tcp_loop(self):
  while not self.closed:
   try:
    conn,_=self.tcp.accept()
    if not self.slots.acquire(False):conn.close();continue
    threading.Thread(target=self.tcp_client,args=(conn,),daemon=True).start()
   except socket.timeout:continue
   except OSError:break
 def udp_loop(self):
  while not self.closed:
   try:
    data,addr=self.udp.recvfrom(4096);q=json.loads(data)
    if not self.authorized(q):continue
    nonce=q.get('nonce','')
    if not re.fullmatch('[a-f0-9]{16}',nonce):continue
    mode=q.get('op');key=nonce
    if mode=='echo':self.udp.sendto(json.dumps({'nonce':nonce,'seq':q.get('seq')}).encode(),addr)
    elif mode=='download':
     i=q.get('i')
     if isinstance(i,int) and 0<=i<PACKETS:self.udp.sendto(json.dumps({'nonce':nonce,'i':i,'data':'x'*1000}).encode(),addr)
    elif mode=='upload':
     if key not in self.uploads:
      if len(self.uploads)>=8:self.uploads.clear()
      self.uploads[key]={'seen':set(),'first':time.monotonic(),'last':time.monotonic()}
     state=self.uploads[key];i=q.get('i')
     if isinstance(i,int) and 0<=i<PACKETS and q.get('data')=='x'*1000:
      state['seen'].add(i);state['last']=time.monotonic();self.udp.sendto(json.dumps({'nonce':nonce,'ack':i}).encode(),addr)
    elif mode=='report':
     state=self.uploads.get(key);answer={'nonce':nonce,'bytes':len(state['seen'])*1000 if state else 0,'seconds':max(.001,state['last']-state['first']) if state else 1};self.udp.sendto(json.dumps(answer).encode(),addr)
   except socket.timeout:continue
   except (OSError,ValueError,TypeError):continue
 def start(self):
  for target in (self.tcp_loop,self.udp_loop):threading.Thread(target=target,daemon=True).start()
 def close(self):self.closed=True;self.tcp.close();self.udp.close()

def tcp_request(host,port,token,mode,seq=0,timeout=4):
 conn=socket.create_connection((host,port),timeout=max(.01,min(1.5,timeout)))
 try:
  conn.settimeout(max(.01,timeout));send(conn,{'token':token,'op':mode,'seq':seq});return conn
 except BaseException:
  conn.close();raise

def tcp_upload(host,port,token,deadline):
 # Drain cumulative receiver acknowledgements while the sender fills the pipe.
 # Count only bytes verified at the far end, including on a partial transfer.
 started=time.monotonic();acknowledged=0;last_ack=None;sent=0
 conn=None;sender=None
 try:
  conn=tcp_request(host,port,token,'upload-sample',timeout=deadline-started)
  def write():
   nonlocal sent
   try:
    chunk=b'x'*32768
    while sent<BULK and time.monotonic()<deadline:
     data=chunk[:min(len(chunk),BULK-sent)]
     conn.sendall(struct.pack('!I',len(data))+data);sent+=len(data)
    conn.sendall(struct.pack('!I',0))
   except OSError:pass
  sender=threading.Thread(target=write,daemon=True);sender.start()
  while time.monotonic()<deadline:
   conn.settimeout(max(.01,deadline-time.monotonic()))
   q=line(conn);n=q.get('bytes')
   if type(n) is not int or not acknowledged<=n<=BULK:raise ValueError('invalid upload acknowledgement')
   if n>acknowledged:acknowledged=n;last_ack=time.monotonic()
   if q.get('done'):break
 except (OSError,ValueError):pass
 finally:
  if conn:
   with contextlib.suppress(OSError):conn.shutdown(socket.SHUT_RDWR)
   conn.close()
  if sender:sender.join(timeout=.1)
 return acknowledged,(acknowledged*8/max(.001,last_ack-started)/1e6 if last_ack else None)


def measure_protocol(host,port,token,proto,budget_seconds=30,progress=None):
 started=time.monotonic();deadline=started+max(.01,min(float(budget_seconds),30))
 echo_deadline=min(deadline,started+max(.01,min(10,float(budget_seconds)/3))) if proto=='tcp' else deadline
 timings=[];udp=None;nonce=os.urandom(8).hex()
 tried=0;download=upload=None;download_bytes=upload_bytes=0
 def snapshot(phase='echo',status='testing'):
  value={'status':status,'ok':len(timings),'tried':tried,'total':SAMPLES,'phase':phase,
   'rtt':round(statistics.mean(timings),2) if timings else None,
   'jitter':round(statistics.pstdev(timings),2) if len(timings)>1 else None,
   'download':round(download,3) if download is not None else None,'upload':round(upload,3) if upload is not None else None}
  if progress:progress(value)
  return value
 if proto=='udp':udp=socket.socket(socket.AF_INET6 if ':' in host else socket.AF_INET,socket.SOCK_DGRAM);udp.setsockopt(socket.SOL_SOCKET,socket.SO_RCVBUF,1048576);udp.settimeout(1.5);udp.connect((host,port))
 def request(op,**extra):udp.send(json.dumps({'token':token,'nonce':nonce,'op':op,**extra}).encode())
 def response(required=None,expected=None):
  end=min(deadline,time.monotonic()+1.5)
  while time.monotonic()<end:
   udp.settimeout(max(.01,end-time.monotonic()))
   q=json.loads(udp.recv(4096))
   if q.get('nonce')==nonce and (required is None or required in q and (expected is None or q[required]==expected)):return q
  raise TimeoutError('no authenticated UDP reply')
 try:
  for seq in range(SAMPLES):
   if time.monotonic()>=echo_deadline:break
   if not timings and tried>=3 and time.monotonic()-started>=6:break
   tried+=1
   start=time.monotonic()
   try:
    if udp:request('echo',seq=seq);answer=response('seq',seq)
    else:
     with tcp_request(host,port,token,'echo',seq,timeout=min(1.5,max(.01,echo_deadline-time.monotonic()))) as conn:answer=line(conn)
    if answer.get('seq')==seq:timings.append((time.monotonic()-start)*1000)
   except (OSError,ValueError):pass
   snapshot()
   time.sleep(min(.1,max(0,echo_deadline-time.monotonic())))
  if timings and time.monotonic()<deadline:
   snapshot('download')
   try:
    if udp:
     nonce=os.urandom(8).hex();seen=set();start=time.monotonic()
     for base in range(0,PACKETS,16):
      if time.monotonic()>=deadline:break
      window=range(base,min(PACKETS,base+16))
      for i in window:request('download',i=i)
      for _ in window:
       if time.monotonic()>=deadline:break
       try:q=response('data')
       except (OSError,ValueError):break
       if q.get('data')=='x'*1000 and isinstance(q.get('i'),int) and 0<=q['i']<PACKETS:seen.add(q['i'])
     elapsed=time.monotonic()-start;download_bytes=len(seen)*1000;download=download_bytes*8/max(.001,elapsed)/1e6
     snapshot('upload')
     nonce=os.urandom(8).hex()
     for base in range(0,PACKETS,16):
      if time.monotonic()>=deadline:break
      window=range(base,min(PACKETS,base+16))
      for i in window:request('upload',i=i,data='x'*1000)
      for _ in window:
       if time.monotonic()>=deadline:break
       try:response('ack')
       except (OSError,ValueError):break
     request('report');q=response('bytes');upload_bytes=min(PACKETS*1000,max(0,int(q.get('bytes',0))));upload=upload_bytes*8/max(.001,float(q.get('seconds',1)))/1e6
    else:
     # Reserve at least half the remaining time for upload; neither direction
     # depends on the other succeeding. Keep the entire protocol within 30s.
     start=time.monotonic();end=min(deadline,start+min(9,(deadline-start)/2))
     try:
      with tcp_request(host,port,token,'download',timeout=end-start) as conn:
       while download_bytes<BULK and time.monotonic()<end:
        conn.settimeout(max(.01,end-time.monotonic()))
        buf=conn.recv(min(65536,BULK-download_bytes))
        if not buf:break
        download_bytes+=len(buf)
     except (OSError,ValueError):pass
     if download_bytes:download=download_bytes*8/max(.001,time.monotonic()-start)/1e6
     snapshot('upload')
     if time.monotonic()<deadline:
      upload_bytes,upload=tcp_upload(host,port,token,min(deadline,time.monotonic()+10))
   except (OSError,ValueError):pass
  ok=len(timings);expected=PACKETS*1000 if udp else BULK
  bulk_ok=(download_bytes==expected and upload_bytes==expected) if udp else (download is not None and upload is not None)
  status='ok' if ok==SAMPLES and bulk_ok else 'unstable' if ok>0 else 'down'
  return {**snapshot('done',status),'download_complete':download_bytes==expected,'upload_complete':upload_bytes==expected,'download_bytes':download_bytes,'upload_bytes':upload_bytes,'loss_percent':round(100*(1-ok/max(1,tried)),2),'bulk_loss_percent':round(100*(1-min(download_bytes,upload_bytes)/expected),2) if udp else None}
 finally:
  if udp:udp.close()

def measure(c,state,progress=None):
 host='127.0.0.1' if c['engine'] in ('gost','wattunnel') else c['inner_foreign'];port=state['port']
 results={}
 for proto in ('tcp','udp'):
  def update(value):
   results[proto]=value
   if progress:progress(dict(results))
  results[proto]=measure_protocol(host,port,c['token'],proto,progress=update)
 return results

def measure_worker(c):
 base=folder(c['id']);started=time.time()
 def update(protocols):atomic(base/'measurement.json',{'state':'running','protocols':protocols,'started':started,'updated':time.time()})
 try:
  protocols=measure(c,read(base/'state.json'),update)
  atomic(base/'measurement.json',{'state':'completed','protocols':protocols,'started':started,'updated':time.time()})
 except Exception as error:
  atomic(base/'measurement.json',{'state':'failed','error':str(error)[:400],'started':started,'updated':time.time()});raise

def free_wat_port(c,excluded):
 for _ in range(60):
  with socket.socket() as tcp,socket.socket(type=socket.SOCK_DGRAM) as udp:
   tcp.bind(('127.0.0.1',0));port=tcp.getsockname()[1]
   if port in excluded or port in c.get('reserved_ports',[]) or not 32768<=port<=65500:continue
   try:udp.bind(('127.0.0.1',port))
   except OSError:continue
   return port
 raise RuntimeError('no free WatTunnel test port')

def serve_wat(c):
 base=folder(c['id']);echo=None;proc=None
 try:
  if c['backend_port'] in c.get('reserved_ports',[]):raise ValueError('temporary backend overlaps reserved port')
  metrics=free_wat_port(c,{c['backend_port'],c.get('peer_port')})
  forward=free_wat_port(c,{metrics,c['backend_port'],c.get('peer_port')})
  listener=(c['side']=='iran')==c['reverse']
  transport=free_wat_port(c,{metrics,c['backend_port'],forward}) if listener else c['peer_port']
  s={'version':wat.VERSION,'transport':c['transport'],'ip_family':c['ip_family'],'reverse':c['reverse'],
     'peer_host':c['peer_host'],'local_endpoint':c['local_endpoint'],'protocol':'both','tunnel_port':transport,
     'metrics_port':metrics,'mtu':0,'conns':4,'sessions':1,'lanes':4,'icmp_type':'echo','fec':'off','max_mbps':0,
     'tcp_cc':'system','path':'/wat','sni':'','tls_pin':'','fingerprint':'go','host_header':'','tls_small_ch':False,
     'tls_frag':0,'hedge':False,'ping_every':2,'udp_idle':60,'monitor':True,'monitor_interval':15,'restart_hours':0,
     'mappings':[{'public_port':forward,'public_end':forward,'target_port':c['backend_port'],'target_end':c['backend_port']}]}
  engine={'id':'sb-'+c['id'],'engine':'wattunnel','settings':s,'subnet':metrics,'side':c['side'],'secret':c['token']}
  wat.validate(engine)
  key=base/'credential';key.write_text(c['token']+'\n');key.chmod(0o600)
  args=wat.arguments(engine,key)
  if c['side']=='iran':args[args.index('-bind')+1]='127.0.0.1'
  if c['side']=='foreign':
   echo=Echo('127.0.0.1',c['token'],c['backend_port']);echo.start()
  proc=subprocess.Popen([str(GOST/('wattun-'+wat.VERSION)),*args],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  time.sleep(.25)
  if proc.poll() is not None:raise RuntimeError('temporary WatTunnel process exited')
  if not listener:
   # The first host can only announce its listener. The dialing second host
   # waits for authenticated engine liveness before the measured samples start.
   opener=urllib.request.build_opener(urllib.request.ProxyHandler({}));ready=False;end=time.monotonic()+8
   while time.monotonic()<end:
    if proc.poll() is not None:raise RuntimeError('temporary WatTunnel process exited')
    try:
     with opener.open('http://127.0.0.1:'+str(metrics)+'/stats',timeout=.5) as reply:ready=bool(json.load(reply).get('alive'))
    except (OSError,ValueError):pass
    if ready:break
    time.sleep(.05)
   if not ready:raise RuntimeError('temporary WatTunnel handshake did not complete')
  atomic(base/'state.json',{'state':'ready','port':forward if c['side']=='iran' else transport,'peer_port':transport})
  deadline=time.monotonic()+200
  while time.monotonic()<deadline:
   if proc.poll() is not None:raise RuntimeError('temporary WatTunnel process stopped')
   time.sleep(.25)
 except BaseException as error:
  atomic(base/'state.json',{'state':'failed','error':str(error)[:400]});raise
 finally:
  if echo:echo.close()
  if proc and proc.poll() is None:
   proc.terminate()
   with contextlib.suppress(subprocess.TimeoutExpired):proc.wait(timeout=3)


def serve(c):
 validate(c)
 if c['engine']=='wattunnel':return serve_wat(c)
 base=folder(c['id']);echo=None;proc=None
 try:
  if c['engine']=='gre':setup_gre(c)
  if c['side']=='foreign':
   grpc=c['engine']=='gost' and c['transport']=='grpc'
   host=c['inner_foreign'] if c['engine']=='gre' else '127.0.0.1' if grpc else '::' if c['ip_family']=='ipv6' else '0.0.0.0';echo=None
   for _ in range(30):
    candidate=Echo(host,c['token'],c['backend_port'] if grpc else 0)
    if candidate.port not in c.get('reserved_ports',[]):echo=candidate;break
    candidate.close()
   if echo is None:raise RuntimeError('no unreserved temporary test port available')
   echo.start();port=echo.port
   if grpc:
    with socket.socket(socket.AF_INET6 if c['ip_family']=='ipv6' else socket.AF_INET) as guard:
     guard.bind(('::' if c['ip_family']=='ipv6' else '0.0.0.0',0));port=guard.getsockname()[1]
    if port in c.get('reserved_ports',[]):raise RuntimeError('temporary grpc port is reserved')
    address=('['+c['peer_host']+']') if ':' in c['peer_host'] else c['peer_host']
    proc=subprocess.Popen([str(GOST/('gost-'+c['version'])),'-L=relay+grpc://sb:'+c['token']+'@:'+str(port)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    time.sleep(.15)
    if proc.poll() is not None:raise RuntimeError('temporary grpc relay exited')
  elif c['engine']=='gost':
   for _ in range(30):
    with socket.socket() as guard,socket.socket(type=socket.SOCK_DGRAM) as datagram:
     guard.bind(('127.0.0.1',0));port=guard.getsockname()[1]
     try:datagram.bind(('127.0.0.1',port))
     except OSError:continue
     if port not in c.get('reserved_ports',[]):break
   else:raise RuntimeError('no unreserved temporary test port available')
   peer='['+c['peer_host']+']' if ':' in c['peer_host'] else c['peer_host']
   target='127.0.0.1:'+str(c['backend_port']) if c['transport']=='grpc' else peer+':'+str(c['peer_port'])
   args=[str(GOST/('gost-'+c['version']))]+['-L='+proto+'://127.0.0.1:'+str(port)+'/'+target for proto in ('tcp','udp')]
   if c['transport']=='grpc':args+=['-F=relay+grpc://sb:'+c['token']+'@'+peer+':'+str(c['peer_port'])]
   proc=subprocess.Popen(args,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
   deadline=time.monotonic()+8
   while time.monotonic()<deadline:
    if proc.poll() is not None:raise RuntimeError('temporary GOST process exited')
    try:
     with socket.create_connection(('127.0.0.1',port),.2):break
    except OSError:time.sleep(.05)
   else:raise RuntimeError('temporary GOST listener did not start')
  else:port=c['peer_port']
  atomic(base/'state.json',{'state':'ready','port':port})
  deadline=time.monotonic()+200
  while time.monotonic()<deadline:
   if proc and proc.poll() is not None:raise RuntimeError('temporary GOST process stopped')
   time.sleep(.5)
 except BaseException as error:
  atomic(base/'state.json',{'state':'failed','error':str(error)[:400]});raise
 finally:
  if echo:echo.close()
  if proc and proc.poll() is None:
   proc.terminate()
   with contextlib.suppress(subprocess.TimeoutExpired):proc.wait(timeout=3)
  cleanup(c)

def dispatch(q):
 if q.get('action')=='recover':
  recovered=[];kept=[]
  for path in ROOT.glob('*/config.json'):
   try:
    c=validate(read(path))
    if path!=folder(c['id'])/'config.json' or c['engine']!='gre':continue
    active=run(['systemctl','is-active','--quiet','speedbox-net-test-'+c['id']+'.service'],False)
    if active.returncode==0:continue
    cleanup(c);shutil.rmtree(path.parent);recovered.append(c['id'])
   except (ValueError,KeyError,RuntimeError,OSError,subprocess.SubprocessError):kept.append(path.parent.name)
  return {'recovered':len(recovered),'kept':kept}
 test_id=identity(q['id']);base=folder(test_id);config_path=base/'config.json';unit='speedbox-net-test-'+test_id
 action=q['action']
 if action=='start':
  c=validate(q['config'])
  if c['id']!=test_id:raise ValueError('test identity mismatch')
  if base.exists():raise RuntimeError('test already started; cleanup required')
  atomic(config_path,c)
  helper=str(Path(__file__).resolve())
  run(['systemd-run','--quiet','--collect','--unit='+unit,'--property=RuntimeMaxSec=220','--property=TimeoutStopSec=8','--property=KillMode=control-group','--property=ExecStopPost=/usr/bin/python3 '+helper+' cleanup '+str(config_path),'/usr/bin/python3',helper,'serve',str(config_path)])
  for _ in range(120):
   if (base/'state.json').exists():
    state=read(base/'state.json')
    if state.get('state')=='failed':raise RuntimeError(state.get('error','test startup failed'))
    return state
   time.sleep(.1)
  raise RuntimeError('temporary test did not become ready')
 if action=='stop':
  measure_unit='speedbox-net-measure-'+test_id+'.service'
  run(['systemctl','stop',measure_unit],False)
  if run(['systemctl','is-active','--quiet',measure_unit],False).returncode==0:raise RuntimeError('test measurement is still running')
  result=run(['systemctl','stop',unit+'.service'],False)
  if config_path.exists():cleanup(validate(read(config_path)))
  elif q.get('engine')=='gre':cleanup({'id':test_id,'engine':'gre'})
  active=run(['systemctl','is-active','--quiet',unit+'.service'],False)
  if active.returncode==0:raise RuntimeError('temporary test is still running')
  shutil.rmtree(base,ignore_errors=True)
  return {'stopped':True}
 if action in ('measure-start','measure-state'):
  c=validate(read(config_path))
  if c['side']!='iran':raise ValueError('measurement must originate in Iran')
  path=base/'measurement.json'
  if action=='measure-start' and not path.exists():
   atomic(path,{'state':'starting','protocols':{},'started':time.time(),'updated':time.time()})
   try:run(['systemd-run','--quiet','--collect','--unit=speedbox-net-measure-'+test_id,'--property=RuntimeMaxSec=75','--property=TimeoutStopSec=5','--property=KillMode=control-group','/usr/bin/python3',str(Path(__file__).resolve()),'measure-worker',str(config_path)])
   except BaseException:
    atomic(path,{'state':'failed','error':'measurement could not start'});raise
  state=read(path)
  if state.get('state') in ('starting','running') and time.time()-state.get('started',0)>80:
   return {**state,'state':'failed','error':'measurement time budget exceeded'}
  if state.get('state') in ('starting','running') and time.time()-state.get('started',time.time())>3:
   if run(['systemctl','is-active','--quiet','speedbox-net-measure-'+test_id+'.service'],False).returncode:
    state=read(path)
    if state.get('state') in ('starting','running'):return {**state,'state':'failed','error':'measurement worker stopped'}
  return state
 if action=='measure':
  c=validate(read(config_path))
  if c['side']!='iran':raise ValueError('measurement must originate in Iran')
  return measure(c,read(base/'state.json'))
 raise ValueError('unsupported test action')

if __name__=='__main__':
 os.umask(0o077)
 try:
  if len(sys.argv)==3 and sys.argv[1] in ('serve','cleanup','measure-worker'):
   path=Path(sys.argv[2]);c=validate(read(path))
   if path!=folder(c['id'])/'config.json':raise ValueError('invalid test config path')
   if sys.argv[1]=='serve':serve(c)
   elif sys.argv[1]=='measure-worker':measure_worker(c)
   else:cleanup(c);shutil.rmtree(folder(c['id']),ignore_errors=True)
  else:
   if os.geteuid()!=0:raise RuntimeError('root or passwordless sudo required')
   request=json.load(sys.stdin) if sys.argv[1]=='-' else read(Path(sys.argv[1]))
   answer=dispatch(request);print(json.dumps({'ok':True,'data':answer}))
 except Exception as error:
  print(json.dumps({'ok':False,'error':str(error)[:500]}));sys.exit(1)
