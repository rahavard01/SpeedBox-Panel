#!/usr/bin/env python3
"""OpenVPN supervisor and authenticated session reporting for SpeedBox."""
import contextlib
import fcntl
import hashlib
import http.client
import ipaddress
import sqlite3
import json
import os
import pathlib
import re
import shutil
import socket
import stat
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

ROOT = pathlib.Path('/var/lib/speedbox-openvpn')
UNITS = pathlib.Path('/etc/systemd/system')
SELF = '/opt/speedbox-openvpn/runtime-v2/host.py'
SYSTEM_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'


def run(*args, check=True):
    # OpenVPN invokes hooks with a restricted environment that may lack PATH.
    executable = shutil.which(args[0]) or shutil.which(args[0], path=SYSTEM_PATH)
    if executable is None:
        raise RuntimeError(f'OpenVPN: required host command {args[0]} was not found.')
    result = subprocess.run((executable, *args[1:]), text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            timeout=2 if args[0] == 'tc' else 90)
    if check and result.returncode != 0:
        raise RuntimeError(f'OpenVPN: {args[0]} {args[1]} failed. Check the host journal.')
    return result


def save(path, content):
    path = pathlib.Path(path)
    path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    if path.is_file() and path.read_text() == content:
        return False
    with tempfile.NamedTemporaryFile(mode='w', dir=path.parent, delete=False) as handle:
        handle.write(content)
        temp = handle.name
    os.chmod(temp, 0o600)
    os.replace(temp, path)
    return True


def install_packages(packages):
    missing = [package for command, package in packages.items() if not shutil.which(command)]
    if missing:
        if not shutil.which('apt-get'):
            raise RuntimeError('Install OpenVPN 2.6+, WireGuard tools if tunneling, iproute2 and iptables on the host.')
        run('apt-get', 'install', '-y', '--no-install-recommends', *missing)


def fw(table, chain, args, enable):
    rule = ('iptables', '-w', '-t', table)
    present = run(*rule, '-C', chain, *args, check=False).returncode == 0
    if enable and not present:
        run(*rule, '-I', chain, '1', *args)
    if not enable and present:
        run(*rule, '-D', chain, *args)


def routing():
    save('/etc/sysctl.d/90-speedbox-openvpn.conf', 'net.ipv4.ip_forward=1\n')
    run('sysctl', '-w', 'net.ipv4.ip_forward=1')


def names(node):
    node = int(node)
    if not 0 < node < 1000000000:
        raise ValueError('Invalid OpenVPN node ID')
    return ROOT / str(node), f'sbov{node}', f'sbow{node}', f'speedbox-openvpn-{node}'


def ownership(path, owner):
    token = str(uuid.UUID(owner))
    if path.exists() and path.read_text() != token:
        raise RuntimeError('OpenVPN resources belong to another instance.')
    return token


def restrict_network(network, prefix):
    addr = ipaddress.IPv4Network(network)
    if not addr.is_private or addr.prefixlen != prefix:
        raise ValueError('Invalid OpenVPN private network')
    return addr


def client_network(value):
    network = ipaddress.IPv4Network(value)
    if network.prefixlen not in (20, 24) or not any(network.subnet_of(ipaddress.IPv4Network(block))
            for block in ('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16')):
        raise ValueError('Invalid OpenVPN client network')
    return network


def check_network(network, own):
    for link in json.loads(run('ip', '-j', '-4', 'address', 'show').stdout):
        if link['ifname'] == own:
            continue
        for addr in link.get('addr_info', []):
            if ipaddress.IPv4Network(f'{addr["local"]}/{addr["prefixlen"]}', strict=False).overlaps(network):
                raise RuntimeError('OpenVPN network overlaps an existing interface.')


    # Check static routes as well as interface addresses before adding a wide pool.
    if network.prefixlen == 20:
        for route in json.loads(run('ip', '-j', '-4', 'route', 'show', 'table', 'all').stdout):
            dst = route.get('dst')
            if dst and dst != 'default' and route.get('dev') != own:
                subnet = ipaddress.IPv4Network(dst, strict=False)
                if subnet.prefixlen and subnet.overlaps(network):
                    raise RuntimeError('OpenVPN network overlaps an existing route.')


def check_port(port, protocol):
    out = run('ss', '-H', '-l'+('t' if protocol == 'tcp' else 'u'), f'sport = :{port}').stdout
    if out.strip():
        raise RuntimeError(f'OpenVPN {protocol.upper()} port {port} is already in use.')


def tunnel_rules(policy, enabled):
    _, _, interface, _ = names(policy['id'])
    networks = list(restrict_network(policy['link_network'], 30).hosts())
    source, target = map(str, networks)
    port = str(policy['port'])
    protocol = policy['protocol']
    tag = ['-m', 'comment', '--comment', interface]
    fw('filter', 'INPUT', ['-p', 'udp', '--dport', str(policy['link_port']), *tag, '-j', 'ACCEPT'], enabled)
    if policy['side'] == 'entry':
        forward = ['-o', interface, '-d', target, '-p', protocol, '--dport', port]
        fw('nat', 'PREROUTING', ['!', '-i', interface, '-m', 'addrtype', '--dst-type', 'LOCAL',
                               '-p', protocol, '--dport', port, *tag, '-j', 'DNAT', '--to-destination', f'{target}:{port}'], enabled)
        fw('nat', 'POSTROUTING', [*forward, *tag, '-j', 'SNAT', '--to-source', source], enabled)
        fw('filter', 'FORWARD', [*forward, *tag, '-j', 'ACCEPT'], enabled)
        fw('filter', 'FORWARD', ['-i', interface, '-s', target, '-m', 'conntrack', '--ctstate', 'ESTABLISHED,RELATED',
                                 *tag, '-j', 'ACCEPT'], enabled)


def manage_link(policy, action):
    root, _, iface, _ = names(policy['id'])
    record = root / 'link.json'
    owner_path = root / 'link-owner'
    owner = ownership(owner_path, policy['owner'])
    conf = pathlib.Path('/etc/wireguard') / f'{iface}.conf'
    service = f'wg-quick@{iface}.service'
    if action == 'check_link':
        peer = str(list(restrict_network(policy['link_network'],30).hosts())[1])
        run('ping','-I',iface,'-c','1','-W','3',peer,check=False)
        handshakes = run('wg','show',iface,'latest-handshakes').stdout.split()
        if len(handshakes) != 2 or handshakes[0] != policy['peer'] or int(handshakes[1]) < time.time()-60:
            raise RuntimeError('OpenVPN site tunnel handshake failed.')
        return
    if action != 'install_link':
        if not owner_path.exists():
            return
        run('systemctl', 'disable', '--now', service, check=conf.exists())
        if record.is_file():
            tunnel_rules(json.loads(record.read_text()), False)
        if action == 'remove_link':
            for path in (conf, record, owner_path):
                path.unlink(missing_ok=True)
        return
    network = restrict_network(policy['link_network'], 30)
    side = policy['side']
    host = policy['foreign_host']
    if side not in ('entry', 'exit') or not re.fullmatch(r'[A-Za-z0-9.\-]+', host):
        raise ValueError('Invalid OpenVPN tunnel destination')
    if not all(re.fullmatch(r'[0-9A-Za-z+/]{43}=', policy[key]) for key in ('key', 'peer')):
        raise ValueError('Invalid OpenVPN tunnel key')
    install_packages({'wg-quick': 'wireguard-tools', 'iptables':'iptables', 'ss':'iproute2', 'ping':'iputils-ping'})
    check_network(network, iface)
    if not conf.exists():
        check_port(policy['link_port'], 'udp')
        if side == 'entry':
            check_port(policy['port'], policy['protocol'])
    elif not owner_path.exists():
        raise RuntimeError('OpenVPN tunnel interface is already owned by another service.')
    routing()
    save(owner_path, owner)
    save(record, json.dumps(policy))
    a, b = network.hosts()
    local, peer = (a, b) if side == 'entry' else (b, a)
    endpoint = f'Endpoint = {host}:{policy["link_port"]}\n' if side == 'entry' else ''
    changed = save(conf, f'''[Interface]
Address = {local}/30
ListenPort = {policy["link_port"]}
PrivateKey = {policy["key"]}
PostUp = /usr/bin/python3 {SELF} link {policy["id"]} start
PostDown = /usr/bin/python3 {SELF} link {policy["id"]} stop

[Peer]
PublicKey = {policy["peer"]}
AllowedIPs = {peer}/32
{endpoint}PersistentKeepalive = 25
''')
    if changed and run('systemctl', 'is-active', service, check=False).returncode == 0:
        run('systemctl', 'restart', service)
    run('systemctl', 'enable', '--now', service)


def vpn_rules(policy, enabled):
    _, iface, link, _ = names(policy['id'])
    network = str(client_network(policy['network']))
    tag = ['-m', 'comment', '--comment', iface]
    args = ['-p', policy['protocol'], '--dport', str(policy['port'])]
    if policy.get('link_network'):
        args = ['-i', link, *args]
    fw('filter', 'INPUT', [*args, *tag, '-j', 'ACCEPT'], enabled)
    fw('filter', 'INPUT', ['-i', iface, *tag, '-j', 'DROP'], enabled)
    fw('filter', 'FORWARD', ['-i', iface, '-s', network, *tag, '-j', 'ACCEPT'], enabled)
    fw('filter', 'FORWARD', ['-o', iface, '-d', network, '-m', 'conntrack', '--ctstate', 'ESTABLISHED,RELATED',
                            *tag, '-j', 'ACCEPT'], enabled)
    fw('nat', 'POSTROUTING', ['-s', network, '!', '-o', iface, *tag, '-j', 'MASQUERADE'], enabled)


def manage(policy, action):
    root, iface, _, unit = names(policy['id'])
    owner_path = root / 'vpn-owner'
    owner = ownership(owner_path, policy['owner'])
    service = f'{unit}.service'
    timer = f'{unit}-poll.timer'
    poll = f'{unit}-poll.service'
    close_report = f'{unit}-close-report.service'
    handoff = f'{unit}-handoff.service'
    if action != 'install':
        if not owner_path.exists():
            return
        for name in (timer, service):
            if (UNITS / name).exists():
                run('systemctl', 'disable', '--now', name)
        for name in (handoff, close_report):
            if (UNITS / name).exists():
                run('systemctl', 'stop', name)
        if (root/'policy.json').is_file():
            stopped = json.loads((root/'policy.json').read_text())
            if (UNITS / poll).exists():
                run('systemctl', 'stop', poll)
            # A committed removal drops the node ID and its authenticated callback.
            # Online retirement still needs the ordinary final accounting handshake.
            if action != 'remove' or policy.get('detached') is not True:
                drain(root, stopped)
        if action == 'remove':
            for name in (service, timer, poll, close_report, handoff):
                (UNITS / name).unlink(missing_ok=True)
            for name in ('session.key', 'verify-session.sh', 'handoff.lock'):
                (root / name).unlink(missing_ok=True)
            for name in ('vpn-owner','policy.json','server.conf','ca.pem','cert.pem','key.pem','tls.key','sessions.json','state.lock','runtime.sqlite','runtime.sqlite-journal','sync.lock','events.log','events.log.1','status.tsv','management.sock'):
                (root / name).unlink(missing_ok=True)
            run('systemctl', 'daemon-reload')
        return
    callback = urllib.parse.urlparse(policy['callback'])
    if callback.scheme != 'https' or not callback.hostname or callback.username or callback.password or callback.fragment:
        raise ValueError('OpenVPN runtime requires the HTTPS panel URL.')
    install_packages({'openvpn':'openvpn','iptables':'iptables','ss':'iproute2','tc':'iproute2'})
    version = run('openvpn', '--version').stdout.split()
    if version[0] != 'OpenVPN' or tuple(map(int, version[1].split('.')[:2])) < (2, 6):
        raise RuntimeError('OpenVPN 2.6 or later is required.')
    network = client_network(policy['network'])
    check_network(network, iface)
    running = run('systemctl','is-active',service,check=False).returncode == 0
    if not running:
        check_port(policy['port'], policy['protocol'])
    elif not owner_path.exists():
        raise RuntimeError('OpenVPN service is already occupied.')
    # Check the panel protocol before changing a running configuration.
    send(policy, [])
    routing()
    old = root / 'server.conf'
    if running and old.is_file() and '/opt/speedbox-openvpn/host.py' in old.read_text():
        # Finish the v1 disconnect hooks before importing the old accounting queue.
        for name in (timer, poll, service, close_report):
            if (UNITS / name).exists():
                run('systemctl', 'stop', name)
        running = False
    save(owner_path, owner)
    changes = [save(root / 'policy.json', json.dumps({k: policy[k] for k in
        ('id','network','protocol','port','link_network','token','callback')}, sort_keys=True))]
    for name, key in [('ca.pem','ca'),('cert.pem','cert'),('key.pem','key'),('tls.key','tls_key')]:
        changes.append(save(root / name, policy[key]))
    changes.append(save(root / 'session.key', policy['session_key']))
    # OpenVPN checks the HMAC and normalizes its empty-user compatibility case.
    # No password login. The certificate and normal client-connect policy are mandatory.
    save(root / 'verify-session.sh', '''case "$session_state" in
    Initial|Authenticated|AuthenticatedEmptyUser) test -z "$username" ;;
    *) exit 1 ;;
esac
''')
    proto = 'tcp-server' if policy['protocol'] == 'tcp' else 'udp'
    bind = f'local {list(restrict_network(policy["link_network"],30).hosts())[1]}\n' if policy['link_network'] else ''
    dns = '\n'.join(f'push "dhcp-option DNS {ipaddress.IPv4Address(ip)}"' for ip in policy['dns'])
    exit_notify = 'push "explicit-exit-notify 1"\n' if proto == 'udp' else ''
    # Keep legacy configuration byte-identical to avoid a restart on sync.
    capacity = f'max-clients {MAX_CLIENTS}\n' if network.prefixlen == 20 else ''
    descriptors = 'LimitNOFILE=16384\n' if network.prefixlen == 20 else ''
    changes.append(save(root / 'server.conf', f'''port {int(policy["port"])}
{bind}proto {proto}
dev {iface}
dev-type tun
disable-dco
topology subnet
server {network.network_address} {network.netmask}
{capacity}ca {root}/ca.pem
cert {root}/cert.pem
key {root}/key.pem
tls-crypt {root}/tls.key
dh none
remote-cert-tls client
verify-client-cert require
auth-user-pass-optional
auth-gen-token 0 3600 external-auth
auth-gen-token-secret {root}/session.key
auth-user-pass-verify "/bin/sh {root}/verify-session.sh" via-file
# OpenVPN 3 needs a non-empty username to return a token on certificate-only profiles.
push "auth-token-user c3BlZWRib3g="
duplicate-cn
tls-version-min 1.2
keepalive 5 15
persist-key
persist-tun
push "redirect-gateway def1"
{exit_notify}{dns}
script-security 2
client-connect "/usr/bin/python3 {SELF} connect {policy['id']}"
client-disconnect "/usr/bin/python3 {SELF} disconnect {policy['id']}"
# Runtime v2 uses the live management socket. Retain the status file for diagnostics.
status {root}/status.tsv 2
status-version 3
management {root}/management.sock unix
management-client-user root
verb 3
'''))
    changes.append(save(UNITS / service, f'''[Unit]
Description=SpeedBox OpenVPN {policy['id']}
After=network-online.target
Wants=network-online.target
[Service]
{descriptors}WorkingDirectory={root}
ExecStartPre=/usr/bin/python3 {SELF} firewall {policy['id']} start
ExecStart=/usr/sbin/openvpn --config {root}/server.conf
ExecStopPost=/usr/bin/python3 {SELF} firewall {policy['id']} stop
Restart=on-failure
RestartSec=5
[Install]
WantedBy=multi-user.target
'''))
    save(UNITS / poll, f'''[Unit]
Description=SpeedBox OpenVPN session accounting {policy['id']}
[Service]
Type=oneshot
TimeoutStartSec=16
ExecStart=/usr/bin/python3 {SELF} poll {policy['id']}
''')
    save(UNITS / close_report, f'''[Unit]
Description=SpeedBox OpenVPN immediate disconnect report {policy['id']}
[Service]
Type=oneshot
TimeoutStartSec=16
ExecStart=/usr/bin/python3 {SELF} report_closes {policy['id']}
''')
    save(UNITS / handoff, f'''[Unit]
Description=SpeedBox OpenVPN verified reconnect {policy['id']}
[Service]
Type=oneshot
TimeoutStartSec=8
ExecStart=/usr/bin/python3 {SELF} handoff {policy['id']}
''')
    save(UNITS / timer, f'''[Unit]
Description=SpeedBox OpenVPN session polling {policy['id']}
[Timer]
OnBootSec=4s
OnUnitInactiveSec=5s
AccuracySec=1s
Unit={poll}
[Install]
WantedBy=timers.target
''')
    run('systemctl', 'daemon-reload')
    if running and any(changes):
        run('systemctl','restart',service)
    run('systemctl', 'enable', '--now', service, timer)
    for _ in range(20):
        if (root/'management.sock').is_socket() and run('systemctl','is-active',service,check=False).returncode == 0:
            try:
                with management(root):
                    pass
            except (OSError, ValueError):
                time.sleep(.25)
                continue
            send(policy, [])
            break
        time.sleep(.25)
    else:
        raise RuntimeError('OpenVPN listener did not become ready.')


NETWORK_ERRORS = (OSError, ValueError, KeyError, TypeError, http.client.HTTPException)
TC_ERRORS = (OSError, RuntimeError, subprocess.SubprocessError)
MAX_CLIENTS = 4000
MAX_QUEUE = 2 * MAX_CLIENTS
REPORT_SIZE = 300


def notice(root, reason, sid=''):
    # Only fixed reason codes and short one-way correlation tags, never client addresses or keys.
    tag = hashlib.sha256(sid.encode()).hexdigest()[:12] if sid else '-'
    with contextlib.suppress(OSError):
        path = root / 'events.log'
        if path.exists() and path.stat().st_size >= 262144:
            path.replace(root / 'events.log.1')
        with path.open('a') as log:
            log.write(f'{int(time.time())} {reason} {tag}\n')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def send(policy, events):
    if len(events) > REPORT_SIZE:
        raise ValueError('Oversized OpenVPN report')
    req = urllib.request.Request(policy['callback'], json.dumps({'events': events}).encode(), {
        'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': 'Bearer ' + policy['token'],
    }, method='POST')
    timeout = 2 if any(ev['kind'] == 'connect' for ev in events) else 5
    with urllib.request.build_opener(NoRedirect).open(req, timeout=timeout) as answer:
        response = json.load(answer)
        if not isinstance(response, dict) or response.get('runtime') != 2 or not isinstance(response.get('data'), dict):
            raise ValueError('Invalid runtime response')
        return response['data']


@contextlib.contextmanager
def ledger(root):
    # Every hook and timer has its own connection. Never hold a transaction across HTTP or management I/O.
    path = root / 'runtime.sqlite'
    db = sqlite3.connect(str(path), timeout=4, isolation_level=None)
    try:
        os.chmod(path, 0o600)
        db.execute('PRAGMA synchronous=FULL')
        db.execute('BEGIN IMMEDIATE')
        db.execute('CREATE TABLE IF NOT EXISTS grants (sid TEXT PRIMARY KEY, cn TEXT, phase TEXT, body TEXT, due INTEGER)')
        db.execute('CREATE INDEX IF NOT EXISTS by_due ON grants(phase,due)')
        db.execute("CREATE UNIQUE INDEX IF NOT EXISTS live ON grants(cn) WHERE phase!='close'")
        db.execute('CREATE TABLE IF NOT EXISTS handoffs (ticket TEXT PRIMARY KEY, cn TEXT, body TEXT)')
        db.execute('CREATE TABLE IF NOT EXISTS filters (vip TEXT PRIMARY KEY, rate INTEGER)')
        db.execute('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value INTEGER)')
        legacy = root / 'sessions.json'
        if legacy.is_file() and not db.execute("SELECT 1 FROM meta WHERE key='converted'").fetchone():
            data = json.loads(legacy.read_text())
            for cn, sid in data.get('connections', {}).items():
                save_grant(db, grant(cn, sid, 'active'))
            for sid, event in data.get('closed', {}).items():
                item = grant(event['identity'], sid, 'close')
                item.update(up=event['up'], down=event['down'])
                save_grant(db, item)
            db.execute("INSERT INTO meta VALUES ('converted',1)")
        yield db
        db.commit()
    finally:
        db.close()


def grant(cn, sid, phase):
    return dict(cn=cn, sid=sid, phase=phase, serial=0, up=0, down=0, base_up=0, base_down=0,
                vip=None, cid=None, since=None, nonce=uuid.uuid4().hex, changed=int(time.time()), misses=0)


def save_grant(db, item):
    db.execute('INSERT INTO grants VALUES (?,?,?,?,?) ON CONFLICT(sid) DO UPDATE SET '
               'phase=excluded.phase,body=excluded.body,due=excluded.due',
               (item['sid'], item['cn'], item['phase'], json.dumps(item, separators=(',', ':')), item.get('sync_at', 0)))


def lookup(db, sid):
    row = db.execute('SELECT body FROM grants WHERE sid=?', (sid,)).fetchone()
    return json.loads(row[0]) if row else None


def current(db, cn):
    row = db.execute("SELECT body FROM grants WHERE cn=? AND phase!='close'", (cn,)).fetchone()
    return json.loads(row[0]) if row else None


def sample(db, item, kind=None):
    item['serial'] += 1
    save_grant(db, item)
    ev = dict(kind=kind or item['phase'], identity=item['cn'], session=item['sid'],
              up=item['up'], down=item['down'], serial=item['serial'])
    for key in ('generation', 'ceiling'):
        if key in item:
            ev[key] = item[key]
    return ev


def denial(reply):
    if not isinstance(reply, dict) or reply.get('allowed') is not False:
        return None
    reason = reply.get('reason')
    if reason in ('closed', 'unknown', 'unavailable', 'rotated', 'banned', 'device', 'expired',
                  'quota', 'quota_reserved', 'stale', 'duplicate', 'capacity', 'upgrading'):
        return reason
    return None


def policy_fields(reply):
    keys = ('ceiling', 'expires', 'speed_kbps', 'generation', 'device_limit')
    if not isinstance(reply, dict) or reply.get('allowed') is not True:
        return None
    if not all(type(reply.get(k)) is int and reply[k] >= 0 for k in keys):
        return None
    return {k: reply[k] for k in keys}


def invalid(item):
    if item.get('denied'):
        return item['denied']
    if 'ceiling' not in item:
        return 'unsynced'
    if item['expires'] and item['expires'] <= time.time():
        return 'expired'
    if item['up'] + item['down'] >= item['ceiling']:
        return 'quota'
    return None


def filter_id(vip, wide):
    address = int(ipaddress.IPv4Address(vip))
    return 1 + (address & 4095) if wide else 1000 + (address & 255)


def installed_filters(raw, wide):
    for rule in json.loads(raw):
        if rule.get('kind') != 'flower':
            continue
        if not wide:
            yield int(rule['pref'])
        elif int(rule['pref']) == 1000:
            handle = rule.get('options', {}).get('handle', rule.get('handle'))
            if handle is not None:
                yield int(str(handle), 0)


def limit(interface, vip, speed, wide=False):
    slot = filter_id(vip, wide)
    # Same flower mask and priority on /20, with one explicit handle per IP.
    # Keep legacy priority-based rules intact on already running /24 listeners.
    pref = '1000' if wide else str(slot)
    handle = ('handle', f'0x{slot:x}') if wide else ()
    if speed:
        run('tc', 'qdisc', 'add', 'dev', interface, 'clsact', check=False)
    for direction, field in [('ingress', 'src_ip'), ('egress', 'dst_ip')]:
        opts = ('dev', interface, direction, 'protocol', 'ip', 'pref', pref)
        if speed:
            run('tc', 'filter', 'replace', *opts, *handle, 'flower', field, vip, 'action', 'police',
                'rate', f'{speed}kbit', 'burst', '256k', 'conform-exceed', 'drop')
        else:
            key = (*handle, 'flower') if wide else ()
            result = run('tc', 'filter', 'del', *opts, *key, check=False)
            if result.returncode:
                raw = run('tc', '-j', 'filter', 'show', *opts)
                try:
                    if slot not in installed_filters(raw.stdout, wide):
                        continue
                except (KeyError, TypeError, ValueError, AttributeError):
                    pass
                raise RuntimeError('OpenVPN stale traffic policy.')


def shape(db, iface, vip, speed, wide=False):
    old = db.execute('SELECT rate FROM filters WHERE vip=?', (vip,)).fetchone()
    if (old[0] if old else 0) == speed:
        return
    # A partial failure may already have changed one direction. Mark it for retry/cleanup.
    db.execute('INSERT OR REPLACE INTO filters VALUES (?,-1)', (vip,))
    limit(iface, vip, speed, wide)
    if speed:
        db.execute("INSERT OR IGNORE INTO meta VALUES ('audit',?)", (int(time.time())+60,))
        db.execute('UPDATE filters SET rate=? WHERE vip=?', (speed, vip))
    else:
        db.execute('DELETE FROM filters WHERE vip=?', (vip,))


def close_item(db, item):
    item.update(phase='close', changed=int(time.time()))
    save_grant(db, item)


def finish(db, item, up=0, down=0):
    counters(item, up, down)
    phase = 'close' if invalid(item) else 'idle'
    item.update(phase=phase, changed=int(time.time()), sync_at=0)
    if item.get('session_tag') and db.execute('SELECT 1 FROM handoffs WHERE cn=? LIMIT 1', (item['cn'],)).fetchone():
        # TCP can close before the reconnect arrives. Don't immediately transfer the
        # just-vacated slot to a different client already queued with a copy.
        item['prefer_until'] = time.time() + 3
    save_grant(db, item)


def counters(item, up, down):
    item['up'] = max(item['up'], item['base_up'] + int(up))
    item['down'] = max(item['down'], item['base_down'] + int(down))


def peer_tag():
    addr = os.getenv('trusted_ip') or os.getenv('trusted_ip6')
    if not addr or not os.getenv('trusted_port'):
        return None
    return hashlib.sha256(f"{addr}:{os.environ['trusted_port']}".encode()).hexdigest()


class ProfileBusy(PermissionError):
    """The authenticated certificate still has a previous tunnel or remote owner."""


class Snapshot(dict):
    def __init__(self):
        super().__init__()
        self.pending = {}
        self.peers = {}


def status_peer(address):
    # IPv4 and newer bracketed IPv6 endpoints carry a port. OpenVPN 2.6
    # can also display native IPv6 without a port in the management status.
    try:
        if address.count(':') > 1 and not address.startswith('['):
            return hashlib.sha256(str(ipaddress.IPv6Address(address)).encode()).hexdigest()
        ip, _, port = address.rpartition(':')
        if not ip or not port.isdecimal():
            return None
        return hashlib.sha256(f"{ip.strip('[]')}:{port}".encode()).hexdigest()
    except ValueError:
        return None


def pending_cid(rows, entry):
    pending = getattr(rows, 'pending', {})
    for tag in (entry['peer'], entry.get('ip6')):
        if tag:
            key = (entry['cn'], entry['since'], tag)
            if key in pending:
                return pending[key]
    return None


@contextlib.contextmanager
def result_file(path, expected=None):
    # Open only the original OpenVPN-created file, never create, truncate or follow links.
    path = pathlib.Path(path)
    if not path.is_absolute() or not re.fullmatch(r'openvpn_ccr_[a-fA-F0-9]+\.tmp', path.name):
        raise PermissionError('Invalid OpenVPN deferred result path.')
    fd = os.open(path, os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        info = os.fstat(fd)
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_nlink != 1
                or info.st_mode & 0o077):
            raise PermissionError('Invalid OpenVPN deferred result file.')
        key = [info.st_dev, info.st_ino]
        if expected is None:
            valid = info.st_size == 0
        else:
            valid = expected == key and os.pread(fd, 2, 0) == b'2'
        if not valid:
            raise PermissionError('Expired OpenVPN deferred result file.')
        yield fd, key
    finally:
        os.close(fd)


def session_tag():
    # Only the daemon's session ID, never credentials, IPs or client-supplied IV_* hints.
    value = os.getenv('session_id', '')
    if (os.getenv('session_state') in ('Initial', 'Authenticated', 'AuthenticatedEmptyUser')
            and re.fullmatch(r'[A-Za-z0-9+/]{16}', value)):
        return hashlib.sha256(value.encode()).hexdigest()


def wake(policy, task):
    # Hooks run synchronously in OpenVPN. Only a separate, non-blocking job can read status.
    with contextlib.suppress(*TC_ERRORS):
        run('systemctl', 'start', '--no-block', f"{names(policy['id'])[3]}-{task}.service", check=False)


def defer_handoff(root, policy, cn, vip, started, peer):
    path = os.getenv('client_connect_deferred_file')
    if not path or not started or not peer:
        raise ProfileBusy('OpenVPN profile already in use.')
    with result_file(path) as (fd, key), ledger(root) as db:
        # A second network change may cancel an earlier pending request between polls.
        if db.execute('SELECT COUNT(*) FROM handoffs WHERE cn=?', (cn,)).fetchone()[0] >= 2:
            raise ProfileBusy('OpenVPN reconnect already pending.')
        ip6 = os.getenv('trusted_ip6')
        tag = session_tag()
        old = current(db, cn)
        resume = (tag and os.getenv('session_state') in ('Authenticated', 'AuthenticatedEmptyUser')
                  and old and old['phase'] == 'active' and old.get('session_tag') == tag)
        entry = dict(ticket=uuid.uuid4().hex, cn=cn, vip=vip, since=started, peer=peer, path=path, key=key,
                     ip6=status_peer(ip6) if ip6 else None, deadline=time.monotonic()+42, cid=None,
                     session_tag=tag, predecessor=old['nonce'] if resume else None)
        db.execute('INSERT INTO handoffs VALUES (?,?,?)', (entry['ticket'], cn, json.dumps(entry)))
        os.pwrite(fd, b'2', 0)
    notice(root, 'handoff_wait', cn)
    if resume:
        wake(policy, 'handoff')


def try_handoff(root, policy, rows, entry, budget):
    """Return None while waiting or the final OpenVPN script result byte."""
    cn = entry['cn']
    if time.monotonic() >= entry['deadline']:
        notice(root, 'handoff_timeout', cn)
        return b'0'
    if rows is None:
        return None
    cid = pending_cid(rows, entry)
    if cid is None or entry['cid'] not in (None, cid):
        notice(root, 'handoff_cancelled', cn)
        return b'0'
    with ledger(root) as db:
        if entry['cid'] is None:
            entry['cid'] = cid
            db.execute('UPDATE handoffs SET body=? WHERE ticket=?', (json.dumps(entry), entry['ticket']))
        old = current(db, cn)
    # Even a successful client-kill reply is not confirmation of disconnection.
    if (old and old['phase'] != 'idle') or any(name == cn for name, _ in rows):
        return None
    if old and prefer_previous(old, entry.get('session_tag')):
        return None
    if not budget or time.monotonic() >= budget[-1]:
        return None
    budget.pop()
    try:
        sid = admit(root, policy, cn, entry['vip'], entry['since'], entry['peer'], cid, entry.get('session_tag'))
    except ProfileBusy:
        # Another exit still owns the grant. Rotate work fairly.
        with ledger(root) as db:
            db.execute('INSERT OR REPLACE INTO handoffs VALUES (?,?,?)',
                       (entry['ticket'], cn, json.dumps(entry)))
        return None
    except (OSError, RuntimeError, ValueError, sqlite3.Error):
        notice(root, 'handoff_denied', cn)
        return b'0'
    notice(root, 'handoff_ready', sid)
    return b'1'


@contextlib.contextmanager
def handoff_lock(root):
    with (root / 'handoff.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            yield False
            return
        yield True


def pending_entries(db):
    return [json.loads(row[0]) for row in db.execute('SELECT body FROM handoffs ORDER BY rowid')]


def prefer_previous(item, tag):
    remaining = item.get('prefer_until', 0) - time.time()
    return item.get('session_tag') and tag != item['session_tag'] and 0 < remaining <= 3


def complete_handoffs(root, policy, rows, waiting, deadline):
    with handoff_lock(root) as acquired:
        if not acquired:
            return
        tickets = {e['ticket'] for e in waiting}
        with ledger(root) as db:
            latest = pending_entries(db)
        # A copied profile queued earlier must not win a slot released for a proven reconnect.
        reserved = {e['cn'] for e in latest if e.get('predecessor')}
        ready = [e for e in latest if e['ticket'] in tickets and
                 (e.get('predecessor') or e['cn'] not in reserved)]
        finalize_handoffs(root, policy, rows, ready, deadline)


def finalize_handoffs(root, policy, rows, waiting, deadline):
    budget = [deadline] * 2
    for entry in waiting:
        try:
            with result_file(entry['path'], entry['key']) as (fd, _):
                outcome = try_handoff(root, policy, rows, entry, budget)
                if outcome is None:
                    continue
                os.pwrite(fd, outcome, 0)
        except OSError:
            notice(root, 'handoff_cancelled', entry['cn'])
        with ledger(root) as db:
            db.execute('DELETE FROM handoffs WHERE ticket=?', (entry['ticket'],))


def same_peer(item):
    peer = peer_tag()
    if not peer or not item.get('peer') or item['peer'] == peer:
        return True
    seen = item.get('seen_peer')
    return bool(seen and seen in (peer, status_peer(os.getenv('trusted_ip6') or '')))


def hook(root, policy, action):
    cn = str(uuid.UUID(os.environ['common_name']))
    vip = str(ipaddress.IPv4Address(os.environ['ifconfig_pool_remote_ip']))
    started = int(os.environ['time_unix']) if os.getenv('time_unix') else None
    if action == 'disconnect':
        with ledger(root) as db:
            item = current(db, cn)
            if not item or item['phase'] != 'active' or item['vip'] not in (None, vip):
                return
            if ((started is not None and item['since'] is not None and item['since'] != started)
                    or not same_peer(item)):
                notice(root, 'stale_disconnect', item['sid'])
                return
            finish(db, item, os.getenv('bytes_received', 0), os.getenv('bytes_sent', 0))
            notice(root, 'disconnect', item['sid'])
            offline = db.execute("SELECT value FROM meta WHERE key='retry'").fetchone()
            waiting = db.execute('SELECT 1 FROM handoffs WHERE cn=? LIMIT 1', (cn,)).fetchone()
        if waiting or not offline or offline[0] <= time.time():
            wake(policy, 'close-report')
        return

    try:
        admit(root, policy, cn, vip, started, peer_tag(), tag=session_tag())
    except ProfileBusy:
        defer_handoff(root, policy, cn, vip, started, peer_tag())


def admit(root, policy, cn, vip, started, peer, cid=None, tag=None):
    with ledger(root) as db:
        item = current(db, cn)
        retry = db.execute("SELECT value FROM meta WHERE key='retry'").fetchone()
        offline = retry and retry[0] > time.time()
        if not item and offline:
            notice(root, 'no_local_grant')
            raise PermissionError('OpenVPN admission awaits panel recovery.')
        if item and item['phase'] != 'idle':
            notice(root, 'duplicate', item['sid'])
            raise ProfileBusy('OpenVPN profile already in use.')
        if cid is None and item and (prefer_previous(item, tag) or any(
                e['cn'] == cn and e.get('predecessor') == item['nonce'] for e in pending_entries(db))):
            raise ProfileBusy('OpenVPN reconnect in progress.')
        if item and invalid(item):
            close_item(db, item)
            item = None
        batch = []
        resuming = item is not None
        if item is None:
            if db.execute("SELECT COUNT(*) FROM grants WHERE phase='close'").fetchone()[0] >= MAX_QUEUE:
                raise PermissionError('OpenVPN accounting queue full.')
            # Only settle this profile's predecessor. Never wait for other clients' reports.
            for (body,) in db.execute("SELECT body FROM grants WHERE cn=? AND phase='close' LIMIT 8", (cn,)).fetchall():
                batch.append(sample(db, json.loads(body)))
            item = grant(cn, str(uuid.uuid4()), 'pending')
            batch.append(sample(db, item, 'connect'))
        else:
            # Continue the previously authorised allocation. Each actual tunnel starts at zero.
            item.update(base_up=item['up'], base_down=item['down'], nonce=uuid.uuid4().hex,
                        phase='pending', changed=int(time.time()), cid=None, since=None, misses=0)
            if offline:
                save_grant(db, item)
            else:
                # Recheck bans and rotations when reachable. An explicit denial always wins.
                batch.append(sample(db, item, 'connect'))
    sid = item['sid']
    reply = None
    if batch:
        try:
            results = send(policy, batch)
            reply = results.get(sid)
            with ledger(root) as db:
                for ev in batch[:-1]:
                    acknowledge_close(db, ev, results.get(ev['session']))
        except NETWORK_ERRORS:
            notice(root, 'admission_unconfirmed', sid)
    failure = None
    with ledger(root) as db:
        item = lookup(db, sid)
        if not item or item['phase'] != 'pending':
            raise PermissionError('OpenVPN admission superseded.')
        if batch:
            item.update(policy_fields(reply) or {})
        failure = denial(reply) or invalid(item)
        if not failure:
            try:
                shape(db, names(policy['id'])[1], vip, item['speed_kbps'], policy.get('network', '').endswith('/20'))
            except TC_ERRORS:
                failure = 'speed_failed'
        if failure:
            if denial(reply) and not resuming:
                db.execute('DELETE FROM grants WHERE sid=?', (sid,))
            else:
                close_item(db, item)
        else:
            item.pop('prefer_until', None)
            item.update(phase='active', vip=vip, peer=peer, seen_peer=None, since=started, cid=cid,
                        session_tag=tag, changed=int(time.time()))
            save_grant(db, item)
    notice(root, failure or ('reconnect' if resuming else 'connect'), sid)
    if failure == 'duplicate' and not resuming:
        raise ProfileBusy('Another node owns this profile.')
    if failure == 'speed_failed':
        raise RuntimeError('OpenVPN could not apply the device traffic policy.')
    if failure:
        raise PermissionError('OpenVPN account is unavailable.')
    return sid


def acknowledge_close(db, ev, reply):
    if denial(reply) in ('closed', 'unknown'):
        db.execute("DELETE FROM grants WHERE sid=? AND phase='close'", (ev['session'],))


def status_rows(lines):
    rows = Snapshot()
    header = False
    for line in lines:
        p = line.split('\t')
        if p[:2] == ['HEADER', 'CLIENT_LIST']:
            header = True
        if p[0] != 'CLIENT_LIST':
            continue
        if len(p) < 11:
            raise ValueError('Incomplete status')
        if p[1] == 'UNDEF':
            continue
        if not p[3]:
            # Deferred clients have a CID but no reporting address until final approval.
            tag = status_peer(p[2])
            if p[1] and tag:
                key = (p[1], int(p[8]), tag)
                rows.pending[key] = None if key in rows.pending else int(p[10])
            continue
        key = (str(uuid.UUID(p[1])), str(ipaddress.IPv4Address(p[3])))
        if key in rows:
            raise ValueError('Ambiguous status')
        rows.peers[key] = status_peer(p[2])
        rows[key] = dict(up=int(p[5]), down=int(p[6]), since=int(p[8]), cid=int(p[10]))
    if not header or not lines or lines[-1] != 'END':
        raise ValueError('Incomplete management snapshot')
    return rows


@contextlib.contextmanager
def management(root):
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as sock:
        sock.settimeout(2)
        sock.connect(str(root / 'management.sock'))
        with sock.makefile('rb') as reader:
            sock.sendall(b'status 3\n')
            lines = []
            # Clients, routing entries, deferred handoffs and headers. Never use
            # a truncated snapshot as evidence that a session disappeared.
            for _ in range(4 * MAX_CLIENTS + 256):
                raw = reader.readline(8192)
                if not raw or not raw.endswith(b'\n'):
                    break
                lines.append(raw.decode().rstrip('\r\n'))
                if lines[-1] == 'END':
                    break
            yield status_rows(lines), sock, reader


def begin_handoffs(root):
    """Request retirement of an exact predecessor. Never admit here or wait inside a hook."""
    with handoff_lock(root) as acquired:
        if not acquired:
            return
        with ledger(root) as db:
            waiting = [e for e in pending_entries(db) if e.get('predecessor') and not e.get('retiring')]
        if not waiting:
            return
        try:
            with management(root) as (rows, sock, reader):
                requested = set()
                for entry in waiting:
                    cn = entry['cn']
                    cid = pending_cid(rows, entry)
                    if cn in requested or cid is None or entry['cid'] not in (None, cid):
                        continue
                    try:
                        with result_file(entry['path'], entry['key']), ledger(root) as db:
                            old = current(db, cn)
                            if (not old or old['phase'] != 'active' or invalid(old)
                                    or old['nonce'] != entry['predecessor'] or not entry.get('session_tag')
                                    or old.get('session_tag') != entry['session_tag']
                                    or time.monotonic() >= entry['deadline']):
                                continue
                            key = (cn, old['vip'])
                            row = rows.get(key)
                            if (not row or row['cid'] == cid or row['since'] != old['since']
                                    or old['cid'] not in (None, row['cid'])
                                    or (old['cid'] is None and rows.peers.get(key) != old['peer'])):
                                continue
                            entry.update(cid=cid, retiring=True)
                            if not db.execute('UPDATE handoffs SET body=? WHERE ticket=?',
                                              (json.dumps(entry), entry['ticket'])).rowcount:
                                continue
                    except OSError:
                        continue
                    # The daemon may run client-disconnect synchronously. Release SQLite first.
                    requested.add(cn)
                    sock.sendall(f"client-kill {int(row['cid'])}\n".encode())
                    if reader.readline(4096).startswith(b'SUCCESS:'):
                        notice(root, 'handoff_verified', old['sid'])
        except (OSError, ValueError):
            notice(root, 'handoff_deferred')


def report_closes(root, policy):
    # React to the actual disconnect, including during panel backoff. Only retry
    # local idle grants here. Remote ownership retries stay on the ordinary timer.
    with ledger(root) as db:
        waiting = [e for e in pending_entries(db) if (current(db, e['cn']) or {}).get('phase') == 'idle']
    if waiting:
        try:
            with management(root) as (rows, _, __):
                pass
        except (OSError, ValueError):
            notice(root, 'handoff_deferred')
        else:
            complete_handoffs(root, policy, rows, waiting, time.monotonic() + 3)
    synchronize(root, policy, immediate=True)


def terminate_invalid(root, invalidated):
    # Share one fresh snapshot across this wave of expirations. CIDs are
    # daemon-local, so never reconnect and reuse the previous snapshot.
    if not invalidated:
        return
    try:
        with management(root) as (rows, sock, reader):
            for item in invalidated:
                row = rows.get((item['cn'], item['vip']))
                if not row or (row['cid'], row['since']) != (item['cid'], item['since']):
                    continue
                with ledger(root) as db:
                    live = lookup(db, item['sid'])
                    if not live or live['nonce'] != item['nonce'] or live['phase'] != 'active' or not invalid(live):
                        continue
                sock.sendall(f"client-kill {int(row['cid'])}\n".encode())
                stopped = reader.readline(4096).startswith(b'SUCCESS:')
                notice(root, invalid(live) if stopped else 'termination_deferred', item['sid'])
    except (OSError, ValueError, sqlite3.Error):
        notice(root, 'termination_deferred')


def observe(root):
    with ledger(root) as db:
        waiting = pending_entries(db)
        before = {sid: json.loads(body)['nonce'] for sid, body in db.execute(
            "SELECT sid,body FROM grants WHERE phase='active'")}
    try:
        with management(root) as (rows, _, __):
            pass
    except (OSError, ValueError):
        notice(root, 'status_unavailable')
        return None, waiting
    with ledger(root) as db:
        for sid, nonce in before.items():
            item = lookup(db, sid)
            if not item or item['phase'] != 'active' or item['nonce'] != nonce:
                continue
            if item['vip'] is None:  # One-time import of a running legacy hook.
                candidates = [ip for cn, ip in rows if cn == item['cn']]
                if len(candidates) == 1:
                    item['vip'] = candidates[0]
            row = rows.get((item['cn'], item['vip']))
            if row is None:
                item['misses'] += 1
                if item['misses'] >= 2:
                    finish(db, item)
                    notice(root, 'session_gone', sid)
                    continue
            elif item['cid'] in (None, row['cid']) and item['since'] in (None, row['since']):
                item.update(cid=row['cid'], since=row['since'], misses=0)
                # UDP may keep the same authenticated tunnel while its public endpoint floats.
                item['seen_peer'] = getattr(rows, 'peers', {}).get((item['cn'], item['vip']))
                counters(item, row['up'], row['down'])
            else:
                notice(root, 'stale_status', sid)
                continue
            save_grant(db, item)
    return rows, waiting


def prepare(db, immediate):
    now = int(time.time())
    for (body,) in db.execute("SELECT body FROM grants WHERE phase='pending'").fetchall():
        item = json.loads(body)
        if item['changed'] < now - 30:
            close_item(db, item)
    # Never enqueue all idle certificates. Give both kinds of final reports
    # space on every cycle, even when all client addresses are occupied.
    closes = db.execute("SELECT rowid,sid,phase FROM grants WHERE phase='close' ORDER BY rowid LIMIT 150").fetchall()
    idle = db.execute("SELECT rowid,sid,phase FROM grants WHERE phase='idle' AND due<=? "
                      "AND cn NOT IN (SELECT cn FROM handoffs) ORDER BY due,rowid LIMIT 150", (now,)).fetchall()
    if immediate:
        return closes + idle
    cursor = db.execute("SELECT value FROM meta WHERE key='reported'").fetchone()
    active = db.execute("SELECT rowid,sid,phase FROM grants WHERE phase='active' ORDER BY rowid<=?,rowid",
                        (cursor[0] if cursor else 0,)).fetchall()
    # Share the first request even during a burst of disconnects.
    return closes[:50] + idle[:50] + active[:200] + closes[50:] + idle[50:] + active[200:]


def sample_batch(db, pending):
    events = []
    for _, sid, phase in pending:
        item = lookup(db, sid)
        if not item or item['phase'] != phase:
            continue
        if phase == 'idle' and db.execute('SELECT 1 FROM handoffs WHERE cn=?', (item['cn'],)).fetchone():
            continue
        events.append(sample(db, item, 'usage' if phase == 'active' else phase))
    return events


def reconcile(root, batch, results):
    with ledger(root) as db:
        for ev in batch:
            sid = ev['session']
            item = lookup(db, sid)
            if not item or item['serial'] != ev['serial']:
                continue
            reply = results.get(sid)
            if ev['kind'] == 'close':
                acknowledge_close(db, ev, reply)
                continue
            if item['phase'] == 'close':
                continue
            fields = policy_fields(reply)
            reason = denial(reply)
            if reason:
                item['denied'] = reason
                notice(root, reason, sid)
            elif fields:
                item.update(fields)
            else:
                notice(root, 'incomplete_reply', sid)
                continue
            if item['phase'] == 'idle':
                if invalid(item) or (ev['kind'] == 'idle' and reply.get('release') is True):
                    close_item(db, item)
                    continue
                item['sync_at'] = int(time.time()) + 30 if ev['kind'] == 'idle' else 0
            save_grant(db, item)


def synchronize(root, policy, immediate=False):
    with (root / 'sync.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        with ledger(root) as db:
            retry = db.execute("SELECT value FROM meta WHERE key='retry'").fetchone()
            if retry and retry[0] > time.time():
                return
            pending = prepare(db, immediate)
        if immediate and not pending:
            return
        # Leave time for enforcing local expiry/quota and mobile handoffs. The
        # cursor advances only after an acknowledged request. Counters are cumulative.
        deadline = time.monotonic() + 6
        try:
            for start in range(0, max(1, len(pending)), REPORT_SIZE):
                if start and time.monotonic() >= deadline:
                    notice(root, 'sync_deferred')
                    break
                part = pending[start:start + REPORT_SIZE]
                with ledger(root) as db:
                    batch = sample_batch(db, part)
                reconcile(root, batch, send(policy, batch))
                with ledger(root) as db:
                    db.execute("DELETE FROM meta WHERE key IN ('retry','backoff')")
                    last = next((row for row, _, phase in reversed(part) if phase == 'active'), None)
                    if last is not None:
                        db.execute("INSERT OR REPLACE INTO meta VALUES ('reported',?)", (last,))
                    follow = [sample(db, item) for ev in batch if ev['kind'] == 'idle'
                              for item in [lookup(db, ev['session'])] if item and item['phase'] == 'close']
                if follow and time.monotonic() < deadline:
                    reconcile(root, follow, send(policy, follow))
            if retry:
                notice(root, 'sync_recovered')
        except NETWORK_ERRORS:
            with ledger(root) as db:
                last = db.execute("SELECT value FROM meta WHERE key='backoff'").fetchone()
                delay = min(30, last[0] * 2 if last else 5)
                db.execute("INSERT OR REPLACE INTO meta VALUES ('backoff',?)", (delay,))
                db.execute("INSERT OR REPLACE INTO meta VALUES ('retry',?)", (int(time.time()) + delay,))
            notice(root, 'sync_unavailable')


def audit_filters(root, iface, wide):
    # Check the kernel for externally removed filters in two reads per minute, only on capped hosts.
    with ledger(root) as db:
        due = db.execute("SELECT value FROM meta WHERE key='audit'").fetchone()
        if due and due[0] > time.time():
            return
        installed = dict(db.execute('SELECT vip,rate FROM filters WHERE rate>0'))
        if not installed:
            return
        db.execute("INSERT OR REPLACE INTO meta VALUES ('audit',?)", (int(time.time())+60,))
    try:
        found = []
        for direction in ('ingress', 'egress'):
            raw = run('tc', '-j', 'filter', 'show', 'dev', iface, direction)
            found.append(set(installed_filters(raw.stdout, wide)))
    except TC_ERRORS + (TypeError, KeyError, ValueError, AttributeError):
        notice(root, 'filter_check_failed')
        return
    present = found[0].intersection(found[1])
    with ledger(root) as db:
        for vip, rate in installed.items():
            if filter_id(vip, wide) not in present:
                db.execute('UPDATE filters SET rate=-1 WHERE vip=? AND rate=?', (vip, rate))


def enforce(root, iface, wide=False):
    audit_filters(root, iface, wide)
    with ledger(root) as db:
        rates = dict(db.execute('SELECT vip,rate FROM filters'))
        active = [json.loads(row[0]) for row in db.execute("SELECT body FROM grants WHERE phase='active'")]
    invalidated = []
    for item in active:
        if not item['vip']:
            continue
        sid = item['sid']
        reason = invalid(item)
        if reason == 'unsynced':  # Legacy sessions during a rolling upgrade.
            continue
        if not reason and (rates.get(item['vip'], 0) != item['speed_kbps'] or item.get('failures')):
            with ledger(root) as db:
                live = lookup(db, sid)
                if not live or live['nonce'] != item['nonce'] or live['phase'] != 'active':
                    continue
                try:
                    if live.get('speed_kbps') != item['speed_kbps'] or invalid(live):
                        continue
                    item = live
                    shape(db, iface, item['vip'], item['speed_kbps'], wide)
                    if item.pop('failures', None):
                        save_grant(db, item)
                except TC_ERRORS:
                    notice(root, 'speed_retry', sid)
                    item['failures'] = item.get('failures', 0) + 1
                    if item['failures'] >= 3:
                        reason = item['denied'] = 'speed_failed'
                    save_grant(db, item)
        if reason and item['cid'] is not None:
            invalidated.append(item)
    terminate_invalid(root, invalidated)


def poll(root, iface, policy):
    deadline = time.monotonic() + 10  # reserve time for the regular timer to finish
    rows, waiting = observe(root)
    try:
        synchronize(root, policy)
    finally:
        enforce(root, iface, policy.get('network', '').endswith('/20'))
    if waiting:
        complete_handoffs(root, policy, rows, waiting, deadline)
        # A concurrent start of a systemd oneshot can be coalesced with the previous job.
        if (rows is not None and time.monotonic() < deadline
                and any(e.get('predecessor') and not e.get('retiring') for e in waiting)):
            begin_handoffs(root)


def reset_listener(root):
    # Called only after the previous OpenVPN process has stopped.
    with ledger(root) as db:
        for (body,) in db.execute("SELECT body FROM grants WHERE phase IN ('active','pending')").fetchall():
            finish(db, json.loads(body))
        db.execute('DELETE FROM filters')
        db.execute('DELETE FROM handoffs')


def drain(root, policy):
    with (root / 'sync.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        with ledger(root) as db:
            for (body,) in db.execute("SELECT body FROM grants WHERE phase!='close'").fetchall():
                close_item(db, json.loads(body))
        while True:
            with ledger(root) as db:
                # Drain the entire retirement backlog without the normal polling budget.
                pending = db.execute("SELECT rowid,sid,phase FROM grants WHERE phase='close' LIMIT ?",
                                     (REPORT_SIZE,)).fetchall()
                batch = sample_batch(db, pending)
            if not batch:
                return
            reconcile(root, batch, send(policy, batch))
            with ledger(root) as db:
                if any(lookup(db, ev['session']) for ev in batch):
                    raise RuntimeError('OpenVPN accounting not acknowledged. Retry after panel recovery.')


def main():
    if len(sys.argv) > 1:
        action = sys.argv[1]
        root, iface, _, _ = names(sys.argv[2])
        if action == 'link':
            tunnel_rules(json.loads((root/'link.json').read_text()),sys.argv[3] == 'start')
            return
        policy = json.loads((root/'policy.json').read_text())
        if action == 'firewall':
            if sys.argv[3] == 'start':
                reset_listener(root)
            vpn_rules(policy,sys.argv[3] == 'start')
        elif action == 'poll':
            poll(root,iface,policy)
        elif action == 'report_closes':
            report_closes(root, policy)
        elif action == 'handoff':
            begin_handoffs(root)
        elif action in ('connect','disconnect'):
            hook(root,policy,action)
        else:
            raise ValueError('Invalid OpenVPN helper action')
        return
    payload = json.load(sys.stdin)
    policy, action = payload['policy'],payload['action']
    if not 1 <= int(policy['port']) <= 65535 or policy['protocol'] not in ('tcp','udp'):
        raise ValueError('Invalid OpenVPN listener')
    if action in ('install_link','check_link','stop_link','remove_link'):
        manage_link(policy,action)
    elif action in ('install','stop','remove'):
        manage(policy,action)
    else:
        raise ValueError('Invalid OpenVPN control action')
    print(json.dumps({'ok':True}))


if __name__ == '__main__':
    try:
        main()
    except (OSError,ValueError,KeyError,RuntimeError,sqlite3.Error,subprocess.SubprocessError) as error:
        # Preserve local service errors without ever serializing tokens or config input.
        message = str(error) if isinstance(error,(RuntimeError,PermissionError)) else 'OpenVPN host operation failed.'
        if len(sys.argv) == 1:
            print(json.dumps({'ok':False,'error':message}))
        else:
            print(message,file=sys.stderr)
            sys.exit(1)
