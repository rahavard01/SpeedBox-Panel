#!/usr/bin/env python3
"""Native WireGuard controller. Root-only stdin control; no HTTP listener.
Last committed quota/expiry policy continues to be enforced without the panel.
"""
import base64, contextlib, fcntl, hashlib, ipaddress, json, os, pathlib, re, signal, subprocess, sys, time
BASE = pathlib.Path('/var/lib/speedbox-wireguard')
OPT = pathlib.Path('/opt/speedbox-wireguard/host.py')

def run(*args, data=None, check=True):
    p = subprocess.run(args, input=data, text=True, capture_output=True, timeout=120)
    if check and p.returncode:
        raise RuntimeError('command failed: ' + args[0] + ': ' + p.stderr[-500:])
    return p.stdout.strip()

def atomic(path, value):
    temp = path.with_suffix('.tmp'); temp.write_text(json.dumps(value)); temp.chmod(0o600)
    with temp.open('r+') as f: os.fsync(f.fileno())
    os.replace(temp, path)
    fd = os.open(path.parent, os.O_DIRECTORY)
    try: os.fsync(fd)
    finally: os.close(fd)

def read(path, default=None):
    return json.loads(path.read_text()) if path.exists() else default

def key(value):
    if not isinstance(value, str) or len(base64.b64decode(value, validate=True)) != 32: raise ValueError('invalid key')
    return value

def validate_identity(p):
    if not re.fullmatch(r'[a-f0-9-]{36}',p['owner_id']): raise ValueError('invalid owner')
    if not re.fullmatch(r'sbw[1-9][0-9]{0,10}', p['interface']): raise ValueError('invalid interface')

RUNTIME = 3
CAPACITY = {20: 4000, 24: 250}
PRIVATE = tuple(map(ipaddress.ip_network, ('10.0.0.0/8','172.16.0.0/12','192.168.0.0/16')))


def client_net(cidr):
    net = ipaddress.ip_network(cidr, strict=True)
    if net.version != 4 or net.prefixlen not in CAPACITY or not any(net.subnet_of(r) for r in PRIVATE):
        raise ValueError('private IPv4 /20 or /24 required')
    return net


def validate(p):
    # PHP encodes an empty associative array as []; normalize before iteration.
    p['accounts']=p.get('accounts') or {}
    p['retired']=p.get('retired') or {}
    validate_identity(p)
    net = client_net(p['network'])
    if not 1024 <= int(p['listen_port']) <= 65535: raise ValueError('invalid port')
    if not 1280 <= int(p['mtu']) <= 1420: raise ValueError('invalid MTU')
    addresses, keys = set(), set()
    if len(p.get('peers', [])) > CAPACITY[net.prefixlen]: raise ValueError('subnet full')
    for peer in p.get('peers', []):
        addr = ipaddress.ip_address(peer['address'])
        if addr not in net or int(addr)-int(net.network_address) < 2 or addr == net.broadcast_address: raise ValueError('invalid peer address')
        if str(addr) in addresses or peer['public_key'] in keys: raise ValueError('duplicate peer')
        addresses.add(str(addr)); keys.add(key(peer['public_key'])); key(peer['preshared_key'])
        if not 0 < int(peer['user_id']) < 2**31: raise ValueError('invalid account')
    for account in p.get('accounts', {}).values():
        if 'speed_kbps' in account and (type(account['speed_kbps']) is not int or
                not 0 < account['speed_kbps'] <= int(account['speed_mbps']) * 1000):
            raise ValueError('invalid country rate')
        if int(account['ceiling']) < 0 or not 0 <= int(account.get('speed_mbps', 0)) <= 10000: raise ValueError('invalid quota/speed')
    return p

@contextlib.contextmanager
def locked(folder):
    with (folder/'lock').open('a') as f:
        fcntl.flock(f, fcntl.LOCK_EX); yield

def load_ledger(folder, previous=None, *, importing=False):
    path = folder/'ledger.json'
    state = read(path)
    if state is None and previous is not None and not path.exists():
        # The daemon still holds the last committed totals under the same lock.
        atomic(path, previous)
        state = read(path)
    if previous is not None and state != previous:
        # Only this daemon writes totals while the service is running. An older
        # externally restored file must never constitute a new grant.
        raise RuntimeError('WireGuard ledger changed outside accounting; review required')
    if not isinstance(state, dict) or not isinstance(state.get('peers'), dict):
        raise RuntimeError('WireGuard ledger unavailable; refusing quota reset')
    if previous is not None:
        return state
    for pub, entry in state['peers'].items():
        key(pub)
        if importing:
            # Older stopped destinations may only have cumulative totals.
            # Never infer missing counters for a live interface.
            for field in ('last_rx', 'last_tx', 'handshake'):
                entry.setdefault(field, 0)
        if any(type(entry.get(k)) is not int or entry[k] < 0 for k in ('rx','tx','last_rx','last_tx','handshake')):
            raise RuntimeError('invalid WireGuard ledger')
        if entry['rx'] < entry['last_rx'] or entry['tx'] < entry['last_tx']:
            raise RuntimeError('inconsistent WireGuard totals')
    return state


def kernel_sample(iface):
    # A successful dump always has an interface line even with zero peers.
    lines = run('wg', 'show', iface, 'dump').splitlines()
    if not lines or len(lines[0].split('\t')) != 4:
        raise RuntimeError('incomplete WireGuard interface sample')
    rows = {}
    for line in lines[1:]:
        cols = line.split('\t')
        if len(cols) != 8 or cols[0] in rows:
            raise RuntimeError('invalid WireGuard peer sample')
        values = (int(cols[5]), int(cols[6]), int(cols[4]))
        if min(values) < 0:
            raise RuntimeError('invalid WireGuard counters')
        rows[key(cols[0])] = values
    return lines[0].split('\t')[1], rows


def snapshot(folder, iface, current=None, previous=None, expected=None):
    ledger = load_ledger(folder, previous)
    public, rows = kernel_sample(iface)
    if expected is not None and public != expected:
        raise RuntimeError('interface ownership key mismatch')
    dirty = False
    for pub, (rx,tx,handshake) in rows.items():
        state = ledger['peers'].get(pub)
        if state is None:
            state = ledger['peers'][pub] = {'rx':0,'tx':0,'last_rx':0,'last_tx':0,'handshake':0}
            dirty = True
        if rx < state['last_rx'] or tx < state['last_tx']:
            raise RuntimeError('WireGuard counters regressed; review required')
        if (rx,tx,handshake) != (state['last_rx'], state['last_tx'], state['handshake']):
            state['rx'] += rx-state['last_rx']
            state['tx'] += tx-state['last_tx']
            state.update(last_rx=rx, last_tx=tx, handshake=handshake)
            dirty = True
    if dirty:
        atomic(folder/'ledger.json', ledger)
    if current is not None:
        current.update(rows)
    return ledger


def account_usage(p, ledger):
    usage = {}
    for peer in p.get('peers', []):
        s = ledger['peers'].get(peer['public_key'], {})
        uid = str(peer['user_id']); usage[uid] = usage.get(uid, 0)+s.get('rx',0)+s.get('tx',0)
    for pub,uid in (p.get('retired') or {}).items():
        state=ledger['peers'].get(pub,{})
        usage[str(uid)]=usage.get(str(uid),0)+state.get('rx',0)+state.get('tx',0)
    return usage


def wanted(p, ledger, now=None):
    now = now or time.time()
    usage = account_usage(p, ledger)
    eligible = set()
    for peer in p.get('peers', []):
        a = p.get('accounts', {}).get(str(peer['user_id']), {})
        if (p['enabled'] and peer['enabled'] and a.get('enabled')
                and (not a.get('expires_at') or int(a['expires_at']) > now)
                and usage.get(str(peer['user_id']),0) < int(a['ceiling'])):
            eligible.add(peer['public_key'])
    return eligible

def firewall(p, enable=True):
    iface = p['interface']; chain = 'SBW'+iface[3:]; net = p['network']
    if enable:
        # Reject overlapping unmanaged routes/interfaces before creating anything.
        run('iptables','-w','-N',chain,check=False)
        for args in [('-A',chain,'-i',iface,'-j','ACCEPT'), ('-A',chain,'-o',iface,'-m','conntrack','--ctstate','ESTABLISHED,RELATED','-j','ACCEPT')]:
            if subprocess.run(['iptables','-w','-C',*args[1:]],capture_output=True).returncode: run('iptables','-w',*args)
        checks = [('filter','FORWARD',['-j',chain]), ('filter','INPUT',['-p','udp','--dport',str(p['listen_port']),'-m','comment','--comment',iface,'-j','ACCEPT']),
                  ('nat','POSTROUTING',['-s',net,'!','-o',iface,'-m','comment','--comment',iface,'-j','MASQUERADE'])]
        for table, ch, args in checks:
            if subprocess.run(['iptables','-w','-t',table,'-C',ch,*args],capture_output=True).returncode: run('iptables','-w','-t',table,'-I',ch,'1',*args)
    else:
        for table,ch,args in [('filter','FORWARD',['-j',chain]),('filter','INPUT',['-p','udp','--dport',str(p['listen_port']),'-m','comment','--comment',iface,'-j','ACCEPT']),('nat','POSTROUTING',['-s',net,'!','-o',iface,'-m','comment','--comment',iface,'-j','MASQUERADE'])]: run('iptables','-w','-t',table,'-D',ch,*args,check=False)
        run('iptables','-w','-F',chain,check=False); run('iptables','-w','-X',chain,check=False)

def rate_plan(p):
    # One pair of classes per account, shared by all of its device addresses.
    groups = {}
    base = int(client_net(p['network']).network_address)
    for peer in p['peers']:
        if not peer['enabled']: continue
        uid = str(peer['user_id'])
        account = p['accounts'].get(uid, {})
        speed = account.get('speed_kbps', int(account.get('speed_mbps', 0)) * 1000)
        if speed:
            groups.setdefault(uid, (speed, set()))[1].add(int(ipaddress.IPv4Address(peer['address'])) - base)
    return groups


def clear_rates(iface):
    # Only the private interface and its dedicated redirect device are touched.
    for args in [('tc','qdisc','del','dev',iface,'ingress'),
                 ('tc','qdisc','del','dev',iface,'root'),
                 ('ip','link','delete','sbi'+iface[3:])]:
        with contextlib.suppress(OSError, subprocess.SubprocessError):
            run(*args, check=False)


def shaping(p, previous=None, plan=None):
    iface = p['interface']
    ifb = 'sbi'+iface[3:]
    if plan is None: plan = rate_plan(p)
    previous = previous or {}
    if plan == previous:
        return plan
    if not plan:
        clear_rates(iface)
        return {}
    if not previous:
        run('modprobe','ifb')
        run('ip','link','add',ifb,'type','ifb',check=False)
        run('ip','link','set',ifb,'up')
    # All fields are validated interface names, addresses or integers. Use a
    # batch so changing thousands of accounts still spawns one tc process.
    commands = []
    net = client_net(p['network'])
    # One flower mask for the entire /20: full address lookups share a hash
    # table instead of walking thousands of separate u32 priorities per packet.
    wide = net.prefixlen == 20
    for dev, direction in ((iface,'dst'), (ifb,'src')):
        if not previous:
            commands.extend([
                f'qdisc replace dev {dev} root handle 1: htb default 1',
                f'class replace dev {dev} parent 1: classid 1:1 htb rate 10gbit',
            ])
        # Offset 0 and 1 are reserved. tc parses class IDs as hexadecimal.
        for uid, (speed, slots) in previous.items():
            new_slots = plan.get(uid, (0,set()))[1]
            same_class = new_slots and min(slots) == min(new_slots)
            for slot in sorted(slots - new_slots if same_class else slots):
                rule = f'pref 2 handle 0x{slot:x} flower' if wide else f'pref {slot}'
                commands.append(f'filter del dev {dev} parent 1: protocol ip {rule}')
            if not same_class:
                commands.append(f'class del dev {dev} classid 1:{min(slots):x}')
        for uid, (speed, slots) in plan.items():
            old_speed, old_slots = previous.get(uid, (0,set()))
            same_class = old_slots and min(slots) == min(old_slots)
            classid = f'1:{min(slots):x}'
            if not same_class or speed != old_speed:
                rate = f'{speed}kbit' if speed % 1000 else f'{speed // 1000}mbit'
                commands.append(f'class replace dev {dev} parent 1: classid {classid} htb rate {rate} ceil {rate}')
            for slot in sorted(slots - old_slots if same_class else slots):
                address = net.network_address + slot
                if wide:
                    rule = f'pref 2 handle 0x{slot:x} flower {direction}_ip {address}/32 classid {classid}'
                else:
                    rule = f'pref {slot} u32 match ip {direction} {address}/32 flowid {classid}'
                commands.append(f'filter add dev {dev} parent 1: protocol ip {rule}')
    if not previous:
        commands.extend([
            f'qdisc replace dev {iface} handle ffff: ingress',
            f'filter replace dev {iface} parent ffff: protocol ip pref 1 u32 match u32 0 0 action mirred egress redirect dev {ifb}',
        ])
    if commands:
        run('tc','-batch','-',data='\n'.join(commands)+'\n')
    return plan


def configure_peers(folder, p, ledger, existing, blocked=()):
    iface = p['interface']
    active = wanted(p, ledger)
    if blocked:
        active.difference_update(peer['public_key'] for peer in p['peers'] if str(peer['user_id']) in blocked)
    remove = sorted(existing-active)
    missing = active-existing
    add = [peer for peer in p['peers'] if peer['public_key'] in missing] if missing else []
    for offset in range(0,len(remove),128):
        batch = remove[offset:offset+128]
        run('wg','set',iface,*(arg for pub in batch for arg in ('peer',pub,'remove')))
        for pub in batch:
            ledger['peers'][pub].update(last_rx=0,last_tx=0)
    if remove:
        # Commit counter resets before any subsequent addition can fail.
        atomic(folder/'ledger.json',ledger)
    for offset in range(0,len(add),256):
        batch = add[offset:offset+256]
        if len(batch) == 1:
            peer = batch[0]
            secret = folder/'peer.psk'
            secret.write_text(peer['preshared_key']+'\n')
            secret.chmod(0o600)
            try:
                run('wg','set',iface,'peer',peer['public_key'],'preshared-key',str(secret),'allowed-ips',peer['address']+'/32')
            finally:
                secret.unlink(missing_ok=True)
        else:
            # addconf is additive. Never flush keys or reset live sessions.
            config = ''.join('[Peer]\nPublicKey = {public_key}\nPresharedKey = {preshared_key}\nAllowedIPs = {address}/32\n'.format(**peer) for peer in batch)
            try:
                run('wg','addconf',iface,'/dev/stdin',data=config)
            except RuntimeError:
                raise RuntimeError('WireGuard batch apply failed') from None
        for peer in batch:
            ledger['peers'].setdefault(peer['public_key'],{'rx':0,'tx':0,'handshake':0}).update(last_rx=0,last_tx=0)
    if add:
        atomic(folder/'ledger.json',ledger)


class Rates:
    def __init__(self):
        self.applied = {}
        self.failed = None
        self.retry = 0

    def reconcile(self, folder, p, ledger, existing):
        target = rate_plan(p)
        if self.failed == target and time.monotonic() < self.retry:
            configure_peers(folder, p, ledger, existing, target)
            return True
        try:
            self.applied = shaping(p, self.applied, target)
            self.failed = None
        except (OSError, RuntimeError, subprocess.SubprocessError):
            # A batch can be partially applied. Withdraw capped peers before
            # clearing partial rules. Keep all eligible unmetered peers online.
            configure_peers(folder, p, ledger, existing, target)
            self.applied = {}
            self.failed = target
            self.retry = time.monotonic() + 30
            print('WireGuard rate enforcement failed; capped accounts suspended', file=sys.stderr, flush=True)
            with contextlib.suppress(OSError, RuntimeError, subprocess.SubprocessError):
                clear_rates(p['interface'])
            return True
        configure_peers(folder, p, ledger, existing)
        return False


def fingerprint(policy):
    # Same key order as the producer. PHP encodes empty maps as [].
    wire = {k: v for k,v in policy.items() if k != 'issued_at'}
    for field in ('accounts','retired'):
        if not wire.get(field): wire[field] = []
    return hashlib.sha256(json.dumps(wire,separators=(',',':')).encode()).hexdigest()


def policy_hash(p):
    return hashlib.sha256(json.dumps(p, sort_keys=True).encode()).hexdigest()


def publish(folder, p, error, digest=None):
    # Counters have a single durable source. Touch only the small liveness file
    # when the applied policy and rate status have not changed.
    path = folder/'report.json'
    metadata = {'runtime':RUNTIME, 'policy_hash':digest or policy_hash(p), 'shaping_error':error}
    try:
        old = read(path)
    except ValueError:
        old = None
    if old == metadata:
        os.utime(path, None)
    else:
        atomic(path, metadata)


def daemon(iface):
    folder=BASE/iface
    p=validate(read(folder/'policy.json'))
    # Recover after a killed daemon only when the kernel interface proves
    # possession of this installation's private key. Never adopt another WG.
    expected=run('wg','pubkey',data=(folder/'private.key').read_text())
    ledger = load_ledger(folder)
    if run('ip','link','show',iface,check=False):
        actual=run('wg','show',iface,'public-key',check=False)
        if not actual or actual!=expected: raise RuntimeError('unowned interface already exists')
        with locked(folder):
            ledger=snapshot(folder,iface)
            run('ip','link','delete',iface)
            for entry in ledger['peers'].values(): entry.update(last_rx=0,last_tx=0)
            atomic(folder/'ledger.json',ledger)
        run('ip','link','delete','sbi'+iface[3:],check=False)
    if run('ss','-H','-uln','sport = :'+str(p['listen_port'])): raise RuntimeError('UDP listen port is already occupied')
    for route in json.loads(run('ip','-j','route','show')):
        dst=route.get('dst','default')
        if dst!='default' and ipaddress.ip_network(dst,strict=False).overlaps(ipaddress.ip_network(p['network'])): raise RuntimeError('network overlaps an existing route')
    stop=[False]
    for sig in [signal.SIGTERM,signal.SIGINT]: signal.signal(sig,lambda *_:stop.__setitem__(0,True))
    created=False
    try:
        run('ip','link','add',iface,'type','wireguard'); created=True
        run('wg','set',iface,'private-key',str(folder/'private.key'),'listen-port',str(p['listen_port']))
        network=ipaddress.ip_network(p['network']); run('ip','address','add',str(network.network_address+1)+'/'+str(network.prefixlen),'dev',iface)
        run('ip','link','set','dev',iface,'mtu',str(p['mtu']),'up')
        with locked(folder):
            ledger = load_ledger(folder)
            for entry in ledger['peers'].values(): entry.update(last_rx=0,last_tx=0)
            atomic(folder/'ledger.json',ledger)
        firewall(p)
        rates = Rates()
        revision = None
        while not stop[0]:
            with locked(folder):
                stat = (folder/'policy.json').stat()
                current = stat.st_ino, stat.st_mtime_ns, stat.st_size
                if current != revision:
                    p = validate(read(folder/'policy.json'))
                    revision = current
                    digest = policy_hash(p)
                    tracked = {peer['public_key'] for peer in p['peers']} | set(p['retired'])
                existing = set()
                try:
                    ledger = snapshot(folder, iface, existing, ledger, expected)
                except (RuntimeError, OSError, subprocess.SubprocessError, ValueError):
                    # Retry a transient read once; never reconcile from an empty
                    # or partial sample. A persistent failure must fail closed.
                    time.sleep(.2)
                    ledger = snapshot(folder, iface, existing, ledger, expected)
                error = rates.reconcile(folder, p, ledger, existing)
                # An address is only removed from the published policy after
                # final ingestion. Keep rotated keys while referenced.
                obsolete = ledger['peers'].keys() - tracked - existing
                if obsolete:
                    for pub in obsolete: del ledger['peers'][pub]
                    atomic(folder/'ledger.json',ledger)
                publish(folder, p, error, digest)
            for _ in range(10):
                if stop[0]: break
                time.sleep(.5)
    finally:
        if created:
            try:
                with locked(folder):
                    try:
                        snapshot(folder,iface,previous=ledger,expected=expected)
                    finally:
                        run('ip','link','delete',iface,check=False)
            finally:
                firewall(p,False)
                run('ip','link','delete','sbi'+iface[3:],check=False)

def remove_instance(p):
    iface=p['interface'];folder=BASE/iface;service='speedbox-wireguard@'+iface
    if BASE.is_symlink() or folder.is_symlink():raise RuntimeError('symlinks forbidden')
    if not folder.exists():
        if run('ip','link','show',iface,check=False):raise RuntimeError('unowned interface exists')
        if run('systemctl','is-active',service,check=False) in ['active','activating','deactivating'] or run('systemctl','is-enabled',service,check=False)=='enabled':raise RuntimeError('unowned service exists')
        return {'removed':True}
    allowed={'presence.json','presence.tmp','policy.json','private.key','peer.psk','ledger.json','report.json','lock','policy.tmp','ledger.tmp','report.tmp'}
    if any(child.is_symlink() or child.name not in allowed or not child.is_file() for child in folder.iterdir()):raise RuntimeError('unexpected managed state files')
    old=read(folder/'policy.json',{})
    if old.get('owner_id')!=p['owner_id'] or old.get('interface')!=iface:raise RuntimeError('unowned instance')
    actual=run('wg','show',iface,'public-key',check=False)
    if actual:
        if not (folder/'private.key').is_file():raise RuntimeError('ownership key missing')
        if run('wg','pubkey',data=(folder/'private.key').read_text())!=actual:raise RuntimeError('interface ownership key mismatch')
    # Never hold the ledger lock while stopping: the daemon takes it on exit.
    if run('systemctl','show','--property=LoadState','--value',service,check=False)!='not-found':
        run('systemctl','disable','--now',service)
    if run('systemctl','is-active',service,check=False) in ['active','activating','deactivating']:raise RuntimeError('native service is still running')
    with locked(folder):
        actual=run('wg','show',iface,'public-key',check=False)
        if run('ip','link','show',iface,check=False):
            if not actual or not (folder/'private.key').exists() or run('wg','pubkey',data=(folder/'private.key').read_text())!=actual:raise RuntimeError('unowned interface remains')
            run('ip','link','delete',iface)
        firewall(old,False)
        if run('ip','link','show','sbi'+iface[3:],check=False):run('ip','link','delete','sbi'+iface[3:])
        saved=run('iptables-save')
        if 'SBW'+iface[3:] in saved or re.search(r'--comment ["\']?'+re.escape(iface)+r'(?:["\']?\s|$)',saved):raise RuntimeError('owned firewall rules remain')
        # Shared helper, systemd template and forwarding sysctl belong to all instances.
        for child in folder.iterdir():
            if child.name not in ['policy.json','lock']:child.unlink()
        (folder/'policy.json').unlink()
    (folder/'lock').unlink(missing_ok=True);folder.rmdir()
    return {'removed':True}

def report_online(policy):
    validate_identity(policy)
    iface = policy['interface']
    folder = BASE / iface
    if BASE.is_symlink() or folder.is_symlink():
        raise RuntimeError('symlinks forbidden')
    stored = read(folder / 'policy.json', {})
    if any(stored.get(field) != policy[field] for field in ('owner_id', 'interface')):
        raise RuntimeError('WireGuard instance ownership could not be verified')
    state = run('systemctl', 'is-active', 'speedbox-wireguard@' + iface, check=False)
    if state in ('inactive', 'failed', 'deactivating'):
        return {'online': {}}
    if state != 'active':
        raise RuntimeError('WireGuard service state is unavailable')
    activity_path = folder / 'presence.json'
    with locked(folder):
        stored = read(folder / 'policy.json', {})
        if any(stored.get(field) != policy[field] for field in ('owner_id', 'interface')):
            raise RuntimeError('WireGuard instance ownership changed')
        previous = read(activity_path, {})
        handshakes = {}
        for line in run('wg', 'show', iface, 'latest-handshakes').splitlines():
            peer, handshake = line.split()
            handshakes[key(peer)] = int(handshake)
        now = int(time.time())
        current = {}
        for line in run('wg', 'show', iface, 'transfer').splitlines():
            peer, received, _ = line.split()
            peer, received = key(peer), int(received)
            if peer not in handshakes or received < 0:
                raise RuntimeError('WireGuard peer counters changed during the presence report')
            old = previous.get(peer)
            seen = min(now, handshakes[peer])
            if old and received >= old['received']:
                seen = max(seen, min(now, old['seen']))
                if received > old['received']:
                    seen = now
            current[peer] = {'received': received, 'seen': seen}
        if set(current) != set(handshakes):
            raise RuntimeError('WireGuard peer list changed during the presence report')
        if current != previous:
            atomic(activity_path, current)
        result = {'online': {peer: item['seen'] for peer, item in current.items()
                             if item['seen'] > now - 60}}
        if policy.get('include_usage') is True:
            result['sampled_at'] = now
            # Reuse the daemon's committed snapshot. Never advance or repair
            # accounting from this read-only preview, even during a restart.
            try:
                totals = account_usage(stored, load_ledger(folder))
                result['usage'] = {uid: total for uid, total in totals.items() if total}
            except (OSError, ValueError, RuntimeError, KeyError, TypeError):
                pass  # An unavailable preview must not suppress live presence.
        return result


def control(request):
    action=request['action'];
    if action == 'report_online':
        return report_online(request['policy'])
    if action not in ['install','sync','status','preflight','remove','move_prepare','move_export','move_snapshot']: raise ValueError('invalid action')
    p=validate(request['policy']); iface=p['interface']; folder=BASE/iface
    moving=action=='move_prepare'
    if action=='remove':return remove_instance(p)
    if action in ('move_export','move_snapshot'):
        if folder.is_symlink() or read(folder/'policy.json',{}).get('owner_id') != p['owner_id']:
            raise RuntimeError('WireGuard source ownership could not be verified')
        service='speedbox-wireguard@'+iface
        if action=='move_export':
            run('systemctl','disable','--now',service)
        if action=='move_export' and run('systemctl','is-active',service,check=False) in ('active','activating','deactivating'):
            raise RuntimeError('WireGuard source is still running')
        with locked(folder):
            key=(folder/'private.key').read_text().strip()
            return {'private':key,'public_key':run('wg','pubkey',data=key+'\n'),'peers':load_ledger(folder)['peers']}
    if action=='preflight':
        owned=folder/'policy.json'
        own=owned.exists() and read(owned).get('owner_id')==p['owner_id']
        if not own and run('ss','-H','-uln','sport = :'+str(p['listen_port'])): raise RuntimeError('UDP listen port is already occupied')
        used=[]
        for route in json.loads(run('ip','-j','route','show')):
            if own and route.get('dev')==iface: continue
            if route.get('dst','default')!='default': used.append(ipaddress.ip_network(route['dst'],strict=False))
        candidates=[]
        for value in request.get('candidates',[p['network']]):
            net=client_net(value)
            if not any(net.overlaps(other) for other in used): candidates.append(str(net))
        return {'networks':candidates}
    BASE.mkdir(mode=0o700,parents=True,exist_ok=True)
    if BASE.is_symlink() or folder.is_symlink(): raise RuntimeError('symlinks forbidden')
    if action=='move_prepare':
        if p['enabled']:raise ValueError('WireGuard transfer must prepare an inactive instance')
        if folder.exists():
            if read(folder/'policy.json',{}).get('owner_id') != p['owner_id']:
                raise RuntimeError('WireGuard destination belongs to another service')
            if run('systemctl','is-active','speedbox-wireguard@'+iface,check=False) in ('active','activating','deactivating'):
                raise RuntimeError('WireGuard destination must be stopped before importing state')
        action='install'
    transfer = request.get('transfer') if moving else None
    if transfer is not None:
        key=transfer['private']
        if not re.fullmatch(r'[A-Za-z0-9+/]{43}=',key):
            raise ValueError('Invalid WireGuard transfer identity')
    if action=='install':
        if folder.exists():
            old=read(folder/'policy.json',{})
            if old.get('owner_id')!=p['owner_id'] or not (folder/'private.key').is_file(): raise RuntimeError('unowned or incomplete instance directory')
            action='sync'
    if action=='install':
        # Installation is explicit and occurs once, never on status polling.
        run('apt-get','update','-qq'); run('apt-get','install','-y','wireguard-tools','iproute2','iptables','kmod')
        folder.mkdir(mode=0o700)
        private=transfer['private'] if transfer is not None else run('wg','genkey'); (folder/'private.key').write_text(private+'\n'); (folder/'private.key').chmod(0o600)
        atomic(folder/'ledger.json',{'peers':{}}); atomic(folder/'policy.json',p)
        pathlib.Path('/etc/sysctl.d/90-speedbox-wireguard.conf').write_text('net.ipv4.ip_forward=1\n')
        run('sysctl','-w','net.ipv4.ip_forward=1')
        unit=pathlib.Path('/etc/systemd/system/speedbox-wireguard@.service')
        unit.write_text('[Unit]\nDescription=Speedbox native WireGuard %i\nAfter=network-online.target\nWants=network-online.target\n[Service]\nType=simple\nUMask=0077\nExecStart=/usr/bin/python3 /opt/speedbox-wireguard/host.py daemon %i\nRestart=on-failure\nRestartSec=10\nTimeoutStopSec=100\nNoNewPrivileges=true\nProtectHome=true\nPrivateTmp=true\n[Install]\nWantedBy=multi-user.target\n')
        run('systemctl','daemon-reload')
    if not (folder/'private.key').exists(): raise RuntimeError('managed state missing; refusing quota reset')
    with locked(folder):
        ledger = load_ledger(folder, importing=moving and transfer is not None)
        old=read(folder/'policy.json')
        if any(old.get(k)!=p.get(k) for k in (['owner_id','interface','network'] if moving else ['owner_id','interface','network','listen_port','mtu'])): raise RuntimeError('immutable interface settings changed')
        if transfer is not None:
            if (folder/'private.key').read_text().strip() != key:
                raise RuntimeError('WireGuard transfer identity differs from the installed identity')
            for peer, new in (transfer['peers'] or {}).items():
                if not re.fullmatch(r'[A-Za-z0-9+/]{43}=',peer):
                    raise ValueError('Invalid WireGuard transfer peer')
                old_entry=ledger['peers'].get(peer,{})
                ledger['peers'][peer]={field:max(int(old_entry.get(field,0)),int(new.get(field,0))) for field in ('rx','tx')}
                ledger['peers'][peer].update(last_rx=0,last_tx=0,handshake=0)
            atomic(folder/'ledger.json',ledger)
        if action == 'sync' and 'reuse' in request:
            if fingerprint(old) != request['reuse']:
                raise RuntimeError('WireGuard policy changed during sync')
            p = validate(old)
        if action in ['install','sync']:
            if 'issued_at' in old and dict(p, issued_at=old['issued_at']) == old:
                p = old
            if old != p:
                atomic(folder/'policy.json',p)
        try:
            report=read(folder/'report.json',{})
        except ValueError:
            report={}
        if action == 'status':
            report['fingerprint'] = fingerprint(old)
            report['peers'] = {pub:{'rx':row['rx'],'tx':row['tx']} for pub,row in ledger['peers'].items()}
        elif not request.get('compact'):
            report['peers']=ledger['peers']
        report['public_key']=run('wg','pubkey',data=(folder/'private.key').read_text())
        if request.get('backup_identity') is True:
            report['recovery_key'] = (folder/'private.key').read_text().strip()
    service='speedbox-wireguard@'+iface
    if action in ['install','sync']:
        if p['enabled']:
            active = run('systemctl','is-active',service,check=False) == 'active'
            upgrade = request.get('upgrade') is True and report.get('runtime') != RUNTIME
            starting = time.time_ns() if not active or upgrade else 0
            if not active or run('systemctl','is-enabled',service,check=False) != 'enabled':
                run('systemctl','enable','--now',service)
            if active and upgrade:
                # Only an explicit panel update may restart a legacy daemon.
                run('systemctl','restart',service)
            digest = policy_hash(p)
            for _ in range(480 if p['network'].endswith('/20') else 40):
                path = folder/'report.json'
                try:
                    fresh = read(path,{})
                except ValueError:
                    fresh = {}
                if (fresh.get('policy_hash') == digest
                        and path.stat().st_mtime_ns >= max(starting, time.time_ns()-10_000_000_000)
                        and (not upgrade or fresh.get('runtime') == RUNTIME)):
                    report['shaping_error'] = fresh.get('shaping_error',False)
                    report['runtime'] = fresh.get('runtime', 1)
                    if report['runtime'] < RUNTIME and any(
                            row.get('speed_kbps', 0) % 1000 for row in p.get('accounts', {}).values()):
                        report['rate_upgrade_required'] = True
                    break
                if run('systemctl','is-active',service,check=False)!='active': raise RuntimeError('native service failed; inspect systemd journal')
                time.sleep(.25)
            else: raise RuntimeError('native service did not publish a fresh report')
        else: run('systemctl','disable','--now',service)
    report['running']=run('systemctl','is-active',service,check=False)=='active'
    if action in ('sync','install') and bool(p['enabled']) != report['running']:
        raise RuntimeError('WireGuard service state did not converge')
    if action == 'sync' and request.get('verify_absent'):
        with locked(folder):
            if read(folder/'policy.json') != p:
                raise RuntimeError('policy changed during revocation')
            if report['running']:
                public, rows = kernel_sample(iface)
                if public != report['public_key'] or set(request['verify_absent']).intersection(rows):
                    raise RuntimeError('peer revocation not confirmed')
            elif any(link.get('ifname') == iface for link in json.loads(run('ip','-j','link','show'))):
                raise RuntimeError('inactive interface still present')
            report['peers'] = {pub:{'rx':row['rx'],'tx':row['tx']} for pub,row in load_ledger(folder)['peers'].items()}
            report['revoked'] = True
    return report

if __name__=='__main__':
    os.umask(0o077)
    if os.geteuid()!=0: raise SystemExit('root required')
    try:
        if len(sys.argv)==3 and sys.argv[1]=='daemon': daemon(sys.argv[2])
        else: print(json.dumps({'ok':True,'data':control(json.load(sys.stdin))}))
    except Exception as e:
        # Never include input, private keys or a subprocess command in errors.
        print(json.dumps({'ok':False,'error':str(e)})); sys.exit(1)
