#!/usr/bin/env python3
import base64, copy, importlib.util, pathlib, tempfile, time, unittest
from unittest.mock import patch
spec=importlib.util.spec_from_file_location('host',pathlib.Path(__file__).parents[1]/'wireguard/host.py');host=importlib.util.module_from_spec(spec);spec.loader.exec_module(host)
K=base64.b64encode(bytes(range(32))).decode();K2=base64.b64encode(bytes(range(1,33))).decode()
def policy():
 return {'owner_id':'11111111-1111-1111-1111-111111111111','interface':'sbw1','network':'10.87.1.0/24','listen_port':51820,'mtu':1380,'enabled':True,'lease_until':1200,'accounts':{'1':{'enabled':True,'expires_at':1100,'ceiling':1000,'speed_mbps':10}},'peers':[{'user_id':1,'public_key':K,'preshared_key':K2,'address':'10.87.1.2','enabled':True}]}
class Native(unittest.TestCase):
 def test_validated_private_network_and_key(self):
  self.assertEqual(host.validate(policy())['interface'],'sbw1')
  for field,value in [('interface','wg0;rm -rf /'),('network','8.8.8.0/24'),('network','10.87.1.0/8'),('listen_port',22),('mtu',9000)]:
   p=policy();p[field]=value
   with self.assertRaises((ValueError,KeyError)):host.validate(p)
 def test_empty_php_policy_can_start_before_first_account(self):
  p=policy();p['peers']=[];p['accounts']=[];p['retired']=[];host.validate(p)
  with patch.object(host,'run',return_value=''):host.shaping(p)
  self.assertEqual(host.wanted(p,{'peers':{}},1000),set())
 def test_duplicate_or_escaped_peer_cannot_claim_addresses(self):
  for value in ['10.87.1.1','10.87.2.2','10.87.1.255']:
   p=policy();p['peers'][0]['address']=value
   with self.assertRaises(ValueError):host.validate(p)
  p=policy();p['peers'].append(copy.deepcopy(p['peers'][0]))
  with self.assertRaises(ValueError):host.validate(p)
 def test_quota_expiry_ban_and_disable_enforced_without_panel(self):
  ledger={'peers':{K:{'rx':500,'tx':499}}};p=policy()
  self.assertEqual(host.wanted(p,ledger,1000),{K})
  self.assertEqual(host.wanted(p,ledger,1100),set())
  p['accounts']['1']['expires_at']=0
  self.assertEqual(host.wanted(p,ledger,1200),{K})
  for target in ['enabled','peer','account','quota']:
   q=copy.deepcopy(p)
   if target=='enabled':q['enabled']=False
   if target=='peer':q['peers'][0]['enabled']=False
   if target=='account':q['accounts']['1']['enabled']=False
   if target=='quota':q['accounts']['1']['ceiling']=999
   self.assertEqual(host.wanted(q,ledger,1000),set())
 def test_multi_peer_and_rotated_keys_share_one_quota(self):
  p=policy();p['retired']={K2:1};ledger={'peers':{K:{'rx':400,'tx':100},K2:{'rx':500,'tx':0}}}
  self.assertEqual(host.wanted(p,ledger,1000),set())
  p['accounts']['1']['ceiling']=2000
  self.assertEqual(host.wanted(p,ledger,1000),{K})
 def test_presence_reads_live_handshakes_without_reading_private_keys_or_replaying_ledger(self):
  with tempfile.TemporaryDirectory() as d:
   root=pathlib.Path(d);folder=root/'sbw1';folder.mkdir()
   p=policy()
   host.atomic(folder/'policy.json',p)
   request={'action':'report_online','policy':{'interface':p['interface'],'owner_id':p['owner_id']}}
   now=int(time.time())
   with patch.object(host,'BASE',root),patch.object(host,'time') as clock,patch.object(host,'run',side_effect=['active',f'{K}\t{now}\n{K2}\t{now-181}',f'{K}\t100\t200\n{K2}\t400\t500']) as run:
    clock.time.return_value=now
    self.assertEqual(host.control(request),{'online':{K:now}})
    self.assertEqual(run.call_args.args,('wg','show','sbw1','transfer'))
   for received, expected in ((401,{K2:now+60}),(400,{})):
    with patch.object(host,'BASE',root),patch.object(host,'time') as clock,patch.object(host,'run',side_effect=['active',f'{K}\t{now}\n{K2}\t{now-181}',f'{K}\t100\t300\n{K2}\t{received}\t600']):
     clock.time.return_value=now+60
     self.assertEqual(host.control(request),{'online':expected})
   with patch.object(host,'BASE',root),patch.object(host,'run',return_value='inactive') as run:
    self.assertEqual(host.control(request),{'online':{}})
    run.assert_called_once()
   with patch.object(host,'BASE',root),patch.object(host,'run',return_value='') as run:
    with self.assertRaisesRegex(RuntimeError,'state is unavailable'):
     host.control(request)
    run.assert_called_once()
   request['policy']['owner_id']='c'*36
   with patch.object(host,'BASE',root),patch.object(host,'run') as run:
    with self.assertRaisesRegex(RuntimeError,'ownership'):
     host.control(request)
    run.assert_not_called()
 def test_one_missing_keepalive_preview_and_idle_expiry(self):
  with tempfile.TemporaryDirectory() as d:
   root=pathlib.Path(d);folder=root/'sbw1';folder.mkdir()
   p=policy();p['retired']={K2:1};host.atomic(folder/'policy.json',p)
   ledger={'peers':{k:dict(rx=n,tx=10,last_rx=0,last_tx=0,handshake=0) for k,n in [(K,60),(K2,20)]}}
   host.atomic(folder/'ledger.json',ledger)
   for elapsed,rx,expected in [(0,1,True),(45,1,True),(50,2,True),(105,2,True),(110,2,False)]:
    with patch.object(host,'BASE',root),patch.object(host.time,'time',return_value=1000+elapsed),patch.object(host,'run',side_effect=['active',f'{K} 1000',f'{K} {rx} {elapsed}']) as run:
     result=host.report_online(p|{'include_usage':True})
     self.assertEqual(bool(result['online']),expected)
     self.assertEqual(result['sampled_at'],1000+elapsed)
     self.assertEqual(result['usage'],{'1':100})
     self.assertEqual(run.call_count,3)
     self.assertEqual(host.read(folder/'ledger.json'),ledger)
   (folder/'ledger.json').unlink()
   with patch.object(host,'BASE',root),patch.object(host.time,'time',return_value=1115),patch.object(host,'run',side_effect=['active',f'{K} 1000',f'{K} 3 200']):
    result=host.report_online(p|{'include_usage':True})
    self.assertEqual(result['online'],{K:1115})
    self.assertNotIn('usage',result)
    self.assertFalse((folder/'ledger.json').exists())
 def test_durable_delta_no_double_charge_and_restart(self):
  with tempfile.TemporaryDirectory() as d:
   folder=pathlib.Path(d);host.atomic(folder/'ledger.json',{'peers':{}});dump=lambda rx,tx:f'private\tpublic\t51820\toff\n{K}\tpsk\t(endpoint)\t10.87.1.2/32\t1000\t{rx}\t{tx}\t0'
   with patch.object(host,'run',return_value=dump(100,200)):
    self.assertEqual(host.snapshot(folder,'sbw1')['peers'][K]['rx'],100)
    self.assertEqual(host.snapshot(folder,'sbw1')['peers'][K]['rx'],100)
   with patch.object(host,'run',return_value=dump(150,240)):
    state=host.snapshot(folder,'sbw1');self.assertEqual(state['peers'][K]['tx'],240)
   # Graceful stop snapshots and clears the current kernel epoch, retaining totals.
   with patch.object(host,'run',return_value=''):host.configure_peers(folder,policy()|{'enabled':False},state,{K})
   with patch.object(host,'run',return_value=dump(10,20)):
    state=host.snapshot(folder,'sbw1');self.assertEqual((state['peers'][K]['rx'],state['peers'][K]['tx']),(160,260))
   with patch.object(host,'run',return_value=dump(0,0)):
    with self.assertRaisesRegex(RuntimeError,'regressed'):host.snapshot(folder,'sbw1')
 def test_transfer_keeps_key_and_monotonic_totals_on_replay(self):
  with tempfile.TemporaryDirectory() as d:
   root=pathlib.Path(d);folder=root/'sbw1';folder.mkdir()
   p=policy()|{'enabled':False}
   host.atomic(folder/'policy.json',p)
   (folder/'private.key').write_text(K)
   host.atomic(folder/'ledger.json',{'peers':{K2:{'rx':60,'tx':50}}})
   req={'action':'move_prepare','policy':p,'transfer':{'private':K,'peers':{K2:{'rx':40,'tx':70}}}}
   with patch.object(host,'BASE',root),patch.object(host,'run',return_value=K2):
    host.control(req)
    result=host.control(req)
    self.assertEqual(result['public_key'],K2)
    self.assertEqual(result['peers'][K2],{'rx':60,'tx':70,'last_rx':0,'last_tx':0,'handshake':0})
    self.assertEqual((folder/'private.key').read_text(),K)
 def test_fractional_country_rate_stays_metered_in_both_directions(self):
  p=policy()
  p['accounts']['1'].update(speed_mbps=1,speed_kbps=333)
  with patch.object(host,'run') as run:
   plan=host.shaping(host.validate(p))
   self.assertEqual(2,run.call_args.kwargs['data'].count('rate 333kbit ceil 333kbit'))
   p['accounts']['1']['speed_kbps']=1000
   host.shaping(p,plan)
   self.assertEqual(2,run.call_args.kwargs['data'].count('rate 1mbit ceil 1mbit'))
  for bad in (0,1001,False,-1):
   p['accounts']['1']['speed_kbps']=bad
   with self.assertRaises(ValueError):host.validate(p)

 def test_only_managed_interface_is_shaped_both_directions(self):
  p=policy()
  with patch.object(host,'run') as run:
   plan=host.shaping(p)
   batch=run.call_args.kwargs['data']
   self.assertIn('dev sbw1 parent 1: protocol ip pref 2 u32 match ip dst 10.87.1.2/32',batch)
   self.assertIn('dev sbi1 parent 1: protocol ip pref 2 u32 match ip src 10.87.1.2/32',batch)
   self.assertNotIn('eth0',batch)
   run.reset_mock()
   host.shaping(p,plan)
   run.assert_not_called()
   p['accounts']['1']['speed_mbps']=8
   plan=host.shaping(p,plan)
   self.assertEqual(run.call_count,1)
   self.assertEqual(run.call_args.kwargs['data'].count('rate 8mbit'),2)
   self.assertNotIn('filter',run.call_args.kwargs['data'])
   run.reset_mock()
   p['accounts']['1']['speed_mbps']=0
   self.assertEqual(host.shaping(p,plan),{})
   self.assertEqual(run.call_count,3)
   run.reset_mock()
   host.shaping(p)
   run.assert_not_called()


class Runtime(unittest.TestCase):
 def setUp(self):
  temp=tempfile.TemporaryDirectory()
  self.addCleanup(temp.cleanup)
  self.root=pathlib.Path(temp.name)
  self.folder=self.root/'sbw1'
  self.folder.mkdir()
  base=patch.object(host,'BASE',self.root)
  base.start()
  self.addCleanup(base.stop)
  self.p=host.validate(policy())
  self.p['accounts']['1'].update(expires_at=0,speed_mbps=0)
  host.atomic(self.folder/'policy.json',self.p)
  host.atomic(self.folder/'ledger.json',{'peers':{}})
  (self.folder/'private.key').write_text(K)

 def dump(self,rx=5,addr='192.0.2.1:50000'):
  return f'private\t{K2}\t51820\toff\n{K}\tpsk\t{addr}\t10.87.1.2/32\t1000\t{rx}\t10\t0'

 def sample(self,output,previous=None):
  with patch.object(host,'run',return_value=output):
   return host.snapshot(self.folder,'sbw1',previous=previous,expected=K2)

 def test_no_duplicate_writes_or_peer_changes_on_idle_and_roaming(self):
  ledger=self.sample(self.dump())
  host.publish(self.folder,self.p,False)
  with patch.object(host,'run',return_value=self.dump(addr='198.51.100.2:41001')) as run, patch.object(host,'atomic') as save:
   existing=set()
   ledger=host.snapshot(self.folder,'sbw1',existing,ledger,K2)
   self.assertFalse(host.Rates().reconcile(self.folder,self.p,ledger,existing))
   host.publish(self.folder,self.p,False)
   run.assert_called_once_with('wg','show','sbw1','dump')
   save.assert_not_called()

 def test_unavailable_or_partial_sample_never_becomes_an_empty_report(self):
  ledger=self.sample(self.dump())
  for output in ('',self.dump()+'\ntruncated',self.dump(3),self.dump().replace(K2,K)):
   with self.assertRaises((ValueError,RuntimeError)):
    self.sample(output,ledger)
   self.assertEqual(host.load_ledger(self.folder),ledger)

 def test_missing_ledger_is_restored_only_by_live_daemon(self):
  ledger=self.sample(self.dump(100))
  (self.folder/'ledger.json').unlink()
  with self.assertRaisesRegex(RuntimeError,'ledger unavailable'):
   self.sample(self.dump(105))
  restored=self.sample(self.dump(105),ledger)
  self.assertEqual(restored['peers'][K]['rx'],105)
  host.atomic(self.folder/'ledger.json',{'peers':{}})
  with self.assertRaisesRegex(RuntimeError,'outside accounting'):
   self.sample(self.dump(106),restored)

 def test_partial_tc_failure_isolated_and_retried_without_quota_reset(self):
  p=self.p
  p['accounts']['2']=dict(p['accounts']['1'],speed_mbps=8)
  p['peers'].append(dict(p['peers'][0],user_id=2,public_key=K2,address='10.87.1.3'))
  ledger=self.sample(self.dump()+'\n'+self.dump(60).splitlines()[1].replace(K,K2))
  rates=host.Rates()
  commands=[]
  def run(*args,**kwargs):
   commands.append(args)
   if args[0]=='tc' and '-batch' in args:raise RuntimeError('tc error')
   return ''
  with patch.object(host,'run',side_effect=run):
   self.assertTrue(rates.reconcile(self.folder,p,ledger,{K,K2}))
   self.assertIn(('wg','set','sbw1','peer',K2,'remove'),commands)
   self.assertNotIn(('wg','set','sbw1','peer',K,'remove'),commands)
   self.assertNotIn(('ip','link','delete','sbw1'),commands)
   self.assertEqual(host.load_ledger(self.folder)['peers'][K2]['rx'],60)
   commands.clear()
   self.assertTrue(rates.reconcile(self.folder,p,ledger,{K}))
   self.assertEqual(commands,[])
  with patch.object(host,'run') as run:
   rates.retry=0
   self.assertFalse(rates.reconcile(self.folder,p,ledger,{K}))
   self.assertEqual(run.call_args.args[:5],('wg','set','sbw1','peer',K2))
   self.assertEqual(ledger['peers'][K2]['rx'],60)

 def test_no_ifb_dependency_in_daemon_and_single_bad_read_retries(self):
  commands=[]
  shutdown=[]
  dumps=iter(['',self.dump(),self.dump(10)])
  def run(*args,**kwargs):
   commands.append(args)
   if args[0] in ('tc','modprobe'):raise AssertionError(args)
   if args[-1]=='pubkey':return K2
   if args[-1]=='dump':return next(dumps)
   if args[:2]==('ip','-j'):return '[]'
   return ''
  def sleep(delay):
   if delay==.5:shutdown[0]()
  with patch.object(host,'run',side_effect=run),patch.object(host,'firewall'),patch.object(host.signal,'signal',side_effect=lambda _,cb:shutdown.append(cb)),patch.object(host.time,'sleep',side_effect=sleep):
   host.daemon('sbw1')
  self.assertEqual(host.load_ledger(self.folder)['peers'][K]['rx'],10)
  self.assertEqual(host.read(self.folder/'report.json')['runtime'],3)
  self.assertEqual(commands.count(('ip','link','delete','sbw1')),1)

 def test_presence_files_can_be_removed_but_unknown_state_is_protected(self):
  for name in ('presence.json','presence.tmp','unrelated'):
   (self.folder/name).write_text('{}')
  with patch.object(host,'run',return_value=''),patch.object(host,'firewall'):
   with self.assertRaisesRegex(RuntimeError,'unexpected'):
    host.remove_instance(self.p)
   (self.folder/'unrelated').unlink()
   self.assertTrue(host.remove_instance(self.p)['removed'])
   self.assertFalse(self.folder.exists())

 def test_upgrade_only_on_explicit_request_and_only_once(self):
  p=self.p
  p['issued_at']=1
  p['accounts']['1'].update(speed_mbps=1,speed_kbps=500)
  host.atomic(self.folder/'policy.json',p)
  host.atomic(self.folder/'report.json',{'runtime':2,'policy_hash':host.policy_hash(p),'taken':int(time.time())})
  commands=[]
  def run(*args,**kwargs):
   commands.append(args)
   if args[0]=='wg':return K2
   if args[1]=='restart':host.publish(self.folder,p,False)
   return 'enabled' if args[1]=='is-enabled' else 'active'
  request={'action':'sync','policy':dict(p,issued_at=2)}
  with patch.object(host,'run',side_effect=run):
   self.assertTrue(host.control(request)['rate_upgrade_required'])
   self.assertNotIn('restart',[a[1] for a in commands])
   for _ in range(2):host.control(dict(request,upgrade=True))
   self.assertEqual([a[1] for a in commands].count('restart'),1)
   self.assertEqual(host.read(self.folder/'policy.json')['issued_at'],1)

 def test_link_keeps_firewall_checks_without_reapplying_healthy_services(self):
  spec=importlib.util.spec_from_file_location('wg_site',pathlib.Path(__file__).parents[1]/'wireguard/site.py')
  site=importlib.util.module_from_spec(spec)
  spec.loader.exec_module(site)
  p=dict(owner_id=self.p['owner_id'],interface='sbe1',side='iran',network='10.250.1.0/30',
         private_key=K,public_key=K2,peer_key=K,preshared_key=K2,port=51821,client_port=51820,
         target_port=51820,foreign_host='vpn.example.test')
  (self.root/'sbe1').mkdir()
  (self.root/'sbe1.conf').write_text(site.configuration(p))
  (self.root/'sysctl').write_text('net.ipv4.ip_forward=1\n')
  (self.root/'forward').write_text('1\n')
  site.atomic(self.root/'sbe1'/'policy.json',p)
  with patch.multiple(site,BASE=self.root,CONF=self.root,SYSCTL=self.root/'sysctl',FORWARDING=self.root/'forward'),patch.object(site.shutil,'which',return_value='wg'),patch.object(site,'run',side_effect=[K2,'ActiveState=active\nUnitFileState=enabled',self.dump().replace('1000',str(int(time.time())))]) as run,patch.object(site,'routes') as routes:
   self.assertTrue(site.control({'action':'apply','policy':p})['healthy'])
   routes.assert_called_once_with(p,True)
   self.assertEqual(run.call_count,3)

class WideNetwork(unittest.TestCase):
 def wide(self,n):
  p=policy()
  p.update(network='10.87.0.0/20',peers=[],accounts={},retired={})
  for i in range(n):
   k=base64.b64encode((i+1).to_bytes(32,'big')).decode()
   p['peers'].append(dict(user_id=i+1,address=str(host.ipaddress.ip_address('10.87.0.2')+i),public_key=k,preshared_key=K2,enabled=True))
   p['accounts'][str(i+1)]=dict(enabled=True,expires_at=0,ceiling=10000,speed_mbps=5)
  return p

 def test_wide_pool_limits_and_batched_restart(self):
  p=self.wide(4001)
  with self.assertRaisesRegex(ValueError,'full'): host.validate(p)
  p['peers'].pop()
  host.validate(p)
  with tempfile.TemporaryDirectory() as root,patch.object(host,'run') as run:
   ledger={'peers':{}}
   folder=pathlib.Path(root)
   host.configure_peers(folder,p,ledger,set())
   self.assertEqual(run.call_count,16)
   self.assertEqual(sum(c.kwargs['data'].count('[Peer]') for c in run.call_args_list),4000)
   for c in run.call_args_list:
    self.assertEqual(c.args,('wg','addconf','sbw1','/dev/stdin'))
   self.assertEqual(len(host.load_ledger(folder)['peers']),4000)
   run.reset_mock()
   host.configure_peers(folder,p,ledger,set(ledger['peers']))
   run.assert_not_called()
   p['enabled']=False
   host.configure_peers(folder,p,ledger,set(ledger['peers']))
   self.assertEqual(run.call_count,32)
   self.assertEqual(sum(c.args.count('remove') for c in run.call_args_list),4000)

 def test_identical_suffixes_and_shared_devices_use_distinct_full_address_filters(self):
  p=self.wide(3)
  p['peers'][1]['address']='10.87.1.2'
  p['peers'][2].update(address='10.87.15.254',user_id=1)
  with patch.object(host,'run') as run:
   plan=host.shaping(p)
   batch=run.call_args.kwargs['data']
   self.assertEqual(plan,{'1':(5000,{2,4094}),'2':(5000,{258})})
   self.assertEqual(4,batch.count('rate 5mbit ceil 5mbit'))
   for direction in ('src','dst'):
    for ip,cls in [('10.87.0.2','2'),('10.87.1.2','102'),('10.87.15.254','2')]:
     self.assertIn(f'{direction}_ip {ip}/32 classid 1:{cls}\n',batch)
   run.reset_mock()
   host.shaping(p,plan)
   run.assert_not_called()
   p['accounts']['2']['speed_mbps']=0
   host.shaping(p,plan)
   self.assertEqual(run.call_args.kwargs['data'].count('handle 0x102 flower'),2)

 def test_wide_preflight_checks_entire_route(self):
  p=self.wide(1)
  with patch.object(host,'run',side_effect=['','[{"dst":"10.87.13.0/24"}]']):
   result=host.control(dict(policy=p,action='preflight',candidates=[p['network'],'10.87.16.0/20']))
  self.assertEqual(result['networks'],['10.87.16.0/20'])

 def test_policy_reuse_and_explicit_revoke_require_host_confirmation(self):
  p=self.wide(1)
  p['peers'][0]['enabled']=False
  pub=p['peers'][0]['public_key']
  def run(*args,**kwargs):
   if args[0]=='wg':return K2
   return 'enabled' if args[1]=='is-enabled' else 'active'
  with tempfile.TemporaryDirectory() as d,patch.object(host,'BASE',pathlib.Path(d)),patch.object(host,'run',side_effect=run):
   folder=host.BASE/'sbw1'
   folder.mkdir()
   (folder/'private.key').write_text(K)
   host.atomic(folder/'policy.json',p)
   host.atomic(folder/'ledger.json',{'peers':{pub:dict(rx=10,tx=5,last_rx=0,last_tx=0,handshake=0)}})
   host.publish(folder,p,False)
   header={k:v for k,v in p.items() if k not in ['accounts','peers','retired']}
   report=host.control(dict(action='status',policy=header))
   request=dict(action='sync',policy=header,reuse=report['fingerprint'],compact=True)
   self.assertNotIn('peers',host.control(request))
   request['verify_absent']=[pub]
   with patch.object(host,'kernel_sample',return_value=(K2,{pub:(0,0,0)})):
    with self.assertRaisesRegex(RuntimeError,'revocation'):host.control(request)
   with patch.object(host,'kernel_sample',return_value=(K2,{})):
    result=host.control(request)
    self.assertTrue(result['revoked'])
    self.assertEqual(result['peers'][pub],{'rx':10,'tx':5})
   host.atomic(folder/'policy.json',dict(p,enabled=False))
   with self.assertRaisesRegex(RuntimeError,'changed'):host.control(request)

if __name__=='__main__':unittest.main()
