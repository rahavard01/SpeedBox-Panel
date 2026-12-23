#!/usr/bin/env python3
"""Paired source-identity adapter around existing tunnel operations.

The native engine owns its carrier; this worker owns only the endpoint adapter.
Original public/node ports stay in panel settings. Its private carrier mapping
and the endpoint service are snapshotted and rolled back together.
"""
import asyncio
import copy
import fcntl
import hashlib
import hmac
import ipaddress
import json
import os
import re
import socket
import struct
import subprocess
import shutil
import sys
import tempfile
import time
from pathlib import Path

ROOT=Path('/var/lib/speedbox-origin')
ETC=Path('/etc/speedbox-origin')
RUN=Path('/run/speedbox-origin')
UNITS=Path('/etc/systemd/system')
BINARY='/opt/speedbox-origin/tunnel-origin'
BACKPACK='/opt/speedbox-backpack/backpack'
BACKPACK_CONFIG=Path('/etc/speedbox-backpack')
BROKER='/run/speedbox-origin/broker.sock'
ID=re.compile(r'^sb-[a-f0-9]{32}$')
MARKER='# Managed by SpeedBox: authenticated tunnel origin\n'
PROXY_SIGNATURE = b'\r\n\r\n\0\r\nQUIT\n'

def private_directory(path):
    path.mkdir(parents=True,exist_ok=True,mode=0o700)
    if path.is_symlink() or (path.stat().st_mode&0o777)!=0o700 or path.stat().st_uid!=os.geteuid():
        raise RuntimeError('origin directory is not private: '+str(path))

def own_unit(identifier):
    unit=paths(identifier)['unit']
    if unit.is_symlink() or (unit.exists() and not unit.read_text().startswith(MARKER)):
        raise RuntimeError('refusing to change an unmanaged origin service')

def command(args,timeout=25,check=True,data=None):
    r=subprocess.run(args,input=data,text=True,capture_output=True,timeout=timeout)
    if check and r.returncode: raise RuntimeError((r.stderr or r.stdout or 'origin operation failed')[-1200:])
    return r

def atomic(path,data):
    path.parent.mkdir(parents=True,exist_ok=True,mode=0o700)
    fd,name=tempfile.mkstemp(prefix='.',dir=path.parent)
    try:
        with os.fdopen(fd,'w') as f:
            f.write(data if isinstance(data,str) else json.dumps(data,sort_keys=True));f.flush();os.fsync(f.fileno())
        os.chmod(name,0o600);os.replace(name,path)
    finally:
        if os.path.exists(name):os.unlink(name)

def read(path,default=None):
    try:return json.loads(path.read_text())
    except FileNotFoundError:return default

def paths(identifier):
    if not ID.fullmatch(str(identifier)):raise ValueError('invalid origin owner')
    return {'state':ROOT/(identifier+'.json'),'config':ETC/(identifier+'.json'),
            'unit':UNITS/('speedbox-origin-'+identifier+'.service'),'ready':RUN/(identifier+'.ready')}

def validate(plan):
    if not isinstance(plan,dict) or plan.get('version')!=2 or plan.get('side') not in ('iran','foreign'):raise ValueError('invalid identity plan')
    if type(plan.get('port')) is not int or not 1024<=plan['port']<=65535:raise ValueError('invalid identity relay port')
    if not re.fullmatch(r'[a-f0-9]{64}',str(plan.get('secret',''))):raise ValueError('invalid identity credential')
    if not isinstance(plan.get('entries'),list) or not (0 if plan.get('health_only') else 1)<=len(plan['entries'])<=256:raise ValueError('invalid identity mapping count')
    if plan.get('health_only') and plan['entries']:raise ValueError('health-only endpoint cannot forward node traffic')
    if plan.get('tcp_security','tls') not in ('tls','hmac-stream-v1'):raise ValueError('invalid identity TCP security mode')
    if plan.get('mode', 'origin') not in ('origin', 'proxy-v2', 'routed'):
        raise ValueError('invalid identity mode')
    if plan.get('mode') == 'proxy-v2' and (not plan.get('tcp') or plan.get('health_only')
            or (plan.get('udp') and not plan.get('gost_proxy'))):
        raise ValueError('invalid private TCP PROXY plan')
    if 'proxy_receiver' in plan and (plan['proxy_receiver'] != 'go' or plan.get('mode') != 'proxy-v2'
                                    or plan.get('udp') or plan.get('gost_proxy')):
        raise ValueError('invalid compiled Backpack receiver plan')
    if plan.get('proxy_wireguard'):
        validate_wireguard_proxy(plan['side'], plan['proxy_wireguard'])
        if plan.get('mode') != 'proxy-v2':
            raise ValueError('WireGuard guard requires private PROXY mode')
    if plan.get('gost_proxy'):
        gost = plan['gost_proxy']
        if plan.get('mode') != 'proxy-v2' or gost['transport'] not in ('tcp','grpc'):
            raise ValueError('invalid GOST identity mode')
        if gost.get('peer_guard'):
            peer_endpoints(gost['foreign'], gost['iran'], gost['carrier_port'])
        else:
            for side in ('iran','foreign'):
                validate_wireguard_proxy(side, {'address':gost[side], 'port':gost['carrier_port'], 'protocol':'tcp'})
    if plan.get('mode') == 'routed':
        route = plan['routed']
        if (plan.get('health_only') or not (plan.get('tcp') or plan.get('udp')) or plan.get('allowed')
                or not re.fullmatch(r'|sbp[0-9a-f]{11}', route['interface'])
                or not 100000 <= route['table'] < 266000
                or not 0xB0000000 <= route['mark'] < 0xB0020000
                or route['iran'] == route['foreign']):
            raise ValueError('invalid routed identity plan')
        for side in ('iran', 'foreign'):
            if not ipaddress.IPv4Address(route[side]).is_private:
                raise ValueError('invalid routed identity address')
    used=set()
    for row in plan['entries']:
        for key in ('public_port','target_port'):
            if type(row.get(key)) is not int or not 1<=row[key]<=65535:raise ValueError('invalid identity mapping')
        if row['public_port'] in used or plan['port'] in (row['public_port'],row['target_port']):raise ValueError('overlapping identity mapping')
        used.add(row['public_port'])
    return plan

def transform(backend,request,plan):
    """Only managed-node mappings pass through the authenticated adapter."""
    r=copy.deepcopy(request);r.pop('origin_plan',None)
    p=validate(plan);number=p['port'];owned={v['public_port'] for v in p['entries']}
    if backend=='backpack':
        if r.get('action')=='apply':
            if p.get('mode') == 'proxy-v2':
                if r.get('swapped') or r.get('udp') or r.get('cdn') or r.get('kind') != 'reverse':
                    raise ValueError('incompatible private PROXY tunnel')
                if p['side'] == 'iran':
                    r['native_proxy'] = True
                    r['ports'] = ','.join([*(f"{row['public_port']}={number}" for row in p['entries']),
                                           f'127.0.0.1:{number}=127.0.0.1:{number}'])
                if p.get('proxy_wireguard'):
                    r['proxy_wireguard'] = {**p['proxy_wireguard'], 'side':p['side']}
                return r
            keep=[]
            for value in r['ports'].split(','):
                left=value.split('=',1)[0]
                if int(left) not in owned:keep.append(value)
            r['ports']=','.join([*keep,f'{number}={number}'])
        return r
    cfg=r['config'];cfg.pop('origin_plan',None);s=cfg['settings'];keep=[]
    if p.get('gost_proxy'):
        if cfg['engine'] != 'gost' or s['version'] != '3.3.3' or s['protocol'] not in ('tcp','both'):
            raise ValueError('incompatible GOST private PROXY tunnel')
        cfg['gost_proxy'] = {**p['gost_proxy'], 'receiver':number, 'public_ports':sorted(owned), 'udp':bool(p.get('udp'))}
        return r
    for m in s['mappings']:
        start=m['public_port'];end=m.get('public_end',start);cursor=start
        while cursor<=end:
            if cursor in owned:cursor+=1;continue
            first=cursor
            while cursor+1<=end and cursor+1 not in owned:cursor+=1
            offset=first-start;row=copy.deepcopy(m)
            row.update(public_port=first,public_end=cursor,target_port=m['target_port']+offset,target_end=m['target_port']+cursor-start)
            for d in row.get('destinations',[]):d['port']+=offset
            keep.append(row);cursor+=1
    keep.append({'public_port':number,'public_end':number,'target_port':number,'target_end':number,'destinations':[],**({'origin_relay':True} if cfg['engine']=='gost' else {})})
    s['mappings']=keep
    if cfg['engine']=='gost':cfg['health_probe']=2
    if cfg['engine']=='gre':cfg['origin_mark']=(int(cfg['subnet'])<<12)+4095
    return r

def install_backpack_gre(request):
    name = request['name']
    role, carrier = request['role'], request['transport']
    if not ID.fullmatch(name) or request.get('kind') != 'direct' or request.get('swapped') or role not in ('iran', 'kharej'):
        raise ValueError('invalid managed Backpack GRE link')
    endpoints = request['kernel_gre']
    local, remote = (ipaddress.ip_address(endpoints[key]) for key in ('local', 'remote'))
    inner = ipaddress.ip_interface(request['local_ip'])
    peer = ipaddress.ip_address(request['peer_ip'])
    gre_key = endpoints['key']
    if (carrier != ('ip6gre' if local.version == 6 else 'gre') or local.version != remote.version
            or local == remote or local.is_unspecified or remote.is_unspecified
            or local.is_multicast or remote.is_multicast
            or inner.version != 4 or inner.network.prefixlen != 30 or peer not in inner.network
            or peer in (inner.ip, inner.network.network_address, inner.network.broadcast_address)
            or type(gre_key) is not int or not 0 < gre_key <= 4294967295):
        raise ValueError('invalid Backpack GRE addresses or key')
    mappings = request['ports'].split(',') if role == 'iran' else []
    if role == 'iran' and (not 1 <= len(mappings) <= 256 or any(
            not re.fullmatch(r'[0-9]{1,5}=[0-9]{1,5}', item)
            or not all(1 <= int(port) <= 65535 for port in item.split('=')) for item in mappings)):
        raise ValueError('invalid Backpack GRE port mapping')

    links = json.loads(command(['ip', '-j', 'address', 'show']).stdout)
    if not any(ipaddress.ip_address(address['local']) == local for link in links
               for address in link.get('addr_info', [])):
        raise RuntimeError('the local GRE endpoint is not assigned to this server')
    command(['ip', '-6' if local.version == 6 else '-4', 'route', 'get', str(remote), 'from', str(local)])
    options = {'mode': 'dial' if role == 'iran' else 'listen', 'carrier': carrier, 'addr': str(remote),
               'gre_local': str(local), 'local_ip': str(inner), 'peer_ip': str(peer), 'gre_key': gre_key,
               'iface': 'sbp' + name[3:14], 'auto_mtu': False}
    if mappings:
        options.update(ports=mappings, accept_udp=bool(request.get('udp')))
    body = '[l3]\n' + ''.join(f'{key} = {json.dumps(value)}\n' for key, value in options.items())
    return install_backpack_config(request, body)


def install_backpack_config(request, body, guard=None):
    name = request['name']
    if not ID.fullmatch(name):
        raise ValueError('invalid Backpack configuration owner')
    config = BACKPACK_CONFIG / (name + '.toml')
    unit_name = 'speedbox-backpack-' + name + '.service'
    unit = UNITS / unit_name
    exec_start = f'ExecStart={BACKPACK} -c {config}'
    if config.is_symlink() or unit.is_symlink() or (unit.exists() and exec_start not in unit.read_text().splitlines()):
        raise RuntimeError('refusing to replace an unmanaged Backpack service')
    if BACKPACK_CONFIG.is_symlink() or (BACKPACK_CONFIG.exists() and
            (BACKPACK_CONFIG.stat().st_uid != os.geteuid() or BACKPACK_CONFIG.stat().st_mode & 0o022)):
        raise RuntimeError('Backpack configuration directory is not owned and secured')
    with tempfile.NamedTemporaryFile(mode='w', suffix='.toml') as candidate:
        candidate.write(body)
        candidate.flush()
        command([BACKPACK, 'check', '-c', candidate.name])

    # BackPack's existing paired snapshot also covers the swapped companion.
    companion = 'sb-' + hashlib.sha256(('speedbox-carrier:' + name).encode()).hexdigest()[:32]
    if (BACKPACK_CONFIG / (companion + '.toml')).exists():
        native('backpack', {'action': 'delete', 'name': companion})
    atomic(config, body)
    hooks = ''
    if guard:
        side, address, number, protocol = validate_wireguard_proxy(guard['side'], guard)
        helper = '/usr/bin/python3 /opt/speedbox-origin/host.py'
        hooks = (f'ExecStartPre={helper} protect-carrier {name} {side} {address} {number} {protocol}\n'
                 f'ExecStopPost={helper} unprotect-carrier {name}\n')
    atomic(unit, f'[Unit]\nDescription=Backpack Tunnel ({name})\nAfter=network.target\n\n'
           f'[Service]\nType=simple\n{hooks}{exec_start}\nRestart=always\nRestartSec=3\nLimitNOFILE=1048576\n\n'
           '[Install]\nWantedBy=multi-user.target\n')
    unit.chmod(0o644)
    command(['systemctl', 'daemon-reload'])
    if request.get('enabled', True):
        command(['systemctl', 'enable', unit_name])
        command(['systemctl', 'restart', unit_name])
    else:
        command(['systemctl', 'disable', '--now', unit_name])
    return native('backpack', {**request, 'action': 'status'})


def native(backend,request):
    if backend=='backpack':
        if request.get('action') == 'apply' and request.get('kernel_gre') is not None:
            return install_backpack_gre(request)
        guard = request.get('proxy_wireguard')
        if request.get('action') == 'apply' and (request.get('native_proxy') or guard):
            payload = {**request, 'action': 'render'}
            payload.pop('native_proxy', None)
            payload.pop('proxy_wireguard', None)
            body = native('backpack', payload)['data']['main']
            if request.get('native_proxy'):
                if not re.search(r'(?m)^\[server\]$', body):
                    raise RuntimeError('Backpack did not render the private PROXY ingress')
                if re.search(r'(?m)^proxy_protocol\s*=', body):
                    body = re.sub(r'(?m)^proxy_protocol\s*=.*$', 'proxy_protocol = true', body, count=1)
                else:
                    body = re.sub(r'(?m)^\[server\]$', '[server]\nproxy_protocol = true', body, count=1)
                if guard:
                    _, address, number, _ = validate_wireguard_proxy(guard['side'], guard)
                    body, changed = re.subn(r'(?m)^bind_addr\s*=.*$', f'bind_addr = "{address}:{number}"', body, count=1)
                    if changed != 1:
                        raise RuntimeError('Backpack did not render its WireGuard address')
            return install_backpack_config(request, body, guard)
        r=subprocess.run([BACKPACK,'speedbox-json','-'],input=json.dumps(request),capture_output=True,text=True,timeout=140)
    else:
        with tempfile.NamedTemporaryFile(mode='w',prefix='speedbox-native-',suffix='.json') as f:
            json.dump(request,f);f.flush();r=subprocess.run(['python3','/opt/speedbox-network/host.py',f.name],capture_output=True,text=True,timeout=170)
    try:answer=json.loads(r.stdout)
    except ValueError:raise RuntimeError('native tunnel did not return structured output')
    if r.returncode or answer.get('ok') is not True:raise RuntimeError(answer.get('error','native tunnel failed'))
    return answer

def config_for(plan,identifier):
    p=validate(plan);tcp=bool(p.get('tcp',True));udp=bool(p.get('udp',False))
    c={'tcp_security':p.get('tcp_security','tls'),'role':'ingress' if p['side']=='iran' else 'egress','secret':p['secret'],'tcp':tcp,'udp':udp,'ready_file':str(paths(identifier)['ready'])}
    if p['side']=='iran':
        c.update(backend=p.get('backend',f"127.0.0.1:{p['port']}"),routes=[{'listen':f":{v['public_port']}",'target':v['target_port']} for v in p['entries']],allowed=p.get('allowed',[]),mark=int(p.get('mark',0)))
        if p.get('health_only'):c['routes']=[{'listen':'127.0.0.1:0','target':1}]
    else:
        c.update(listen=f":{p['port']}",targets=sorted({v['target_port'] for v in p['entries']}))
        if p.get('health_only'):c.update(role='health',targets=[1])
    return c

def active(identifier):return command(['systemctl','is-active','--quiet',paths(identifier)['unit'].name],check=False).returncode==0
def boot_enabled(identifier):
    p=paths(identifier)
    return p['unit'].exists() and command(['systemctl','is-enabled','--quiet',p['unit'].name],check=False).returncode==0
def stop(identifier):
    own_unit(identifier)
    p=paths(identifier)
    saved=read(p['state'])
    if saved and saved['plan'].get('mode') == 'routed':
        routed_remove(identifier, saved['plan'])
        atomic(p['state'], {**saved, 'routed_active':False})
    if p['unit'].exists():command(['systemctl','stop',p['unit'].name],timeout=35)
    p['ready'].unlink(missing_ok=True)


async def proxy_header(reader):
    fixed = await asyncio.wait_for(reader.readexactly(16), 3)
    command_byte, family, length = struct.unpack('!BBH', fixed[12:])
    address_size = {0x11: 4, 0x21: 16}.get(family)
    if fixed[:12] != PROXY_SIGNATURE or command_byte != 0x21 or not address_size:
        raise ValueError('invalid TCP PROXY header')
    if not 2 * address_size + 4 <= length <= 512:
        raise ValueError('invalid TCP PROXY header length')
    body = await asyncio.wait_for(reader.readexactly(length), 3)
    ip = ipaddress.ip_address(body[:address_size])
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    _, target = struct.unpack_from('!HH', body, 2 * address_size)
    return ip, target


def proxy_probe_mac(plan, nonce):
    return hmac.digest(bytes.fromhex(plan['secret']), b'speedbox-private-proxy\0' + nonce, 'sha256')

def check_proxy_probe(plan, timeout):
    nonce = os.urandom(32)
    stage = 'connect to local carrier'
    try:
        with socket.create_connection(('127.0.0.1', plan['port']), timeout=timeout) as stream:
            stage = 'send challenge'
            stream.sendall(nonce)
            stage = 'receive reply from foreign receiver'
            with stream.makefile('rb') as reply:
                data = reply.read(32)
    except OSError as error:
        raise RuntimeError(f'private PROXY probe: {stage}: {error}') from error
    if not hmac.compare_digest(data, proxy_probe_mac(plan, nonce)):
        raise RuntimeError(f'private PROXY probe: invalid or incomplete reply ({len(data)} bytes)')


def proxy_stage_table(identifier):
    paths(identifier)
    return 'sb_stage_' + identifier[3:]


def owns_proxy_stage(rows, identifier, table):
    for row in rows:
        obj = row.get('table', {})
        if obj.get('family') == 'inet' and obj.get('name') == table and obj.get('comment') == identifier:
            return True
        obj = row.get('chain', {})
        if (obj.get('family') == 'inet' and obj.get('table') == table
                and obj.get('name') == 'owner_' + identifier[3:] and 'hook' not in obj):
            return True
    return False


def matches_legacy_proxy_stage(listing, table):
    # Some nft versions omit table comments. Recognize the exact layout
    # installed by the earlier release, including an already expired set.
    return re.fullmatch(
        rf'table inet {re.escape(table)}\s*\{{\s*'
        r'set staged_ports\s*\{\s*type inet_service;?\s*flags timeout;?\s*'
        r'(?:elements\s*=\s*\{\s*(?:[0-9]+ timeout [0-9a-z]+(?: expires [0-9a-z]+)?'
        r'(?:\s*,\s*[0-9]+ timeout [0-9a-z]+(?: expires [0-9a-z]+)?)*)?\s*\};?\s*)?\}\s*'
        r'chain gate\s*\{\s*type filter hook input priority (?:-6|filter\s*-\s*6);\s*policy accept;\s*'
        r'(?:meta )?iifname != "lo" tcp dport @staged_ports reject with tcp reset;?\s*\}\s*\}\s*',
        listing) is not None


def proxy_stage_remove(identifier):
    if not shutil.which('nft'):
        return
    table = proxy_stage_table(identifier)
    existing = command(['nft', '-j', 'list', 'table', 'inet', table], check=False)
    if existing.returncode:
        return
    if not owns_proxy_stage(json.loads(existing.stdout)['nftables'], identifier, table):
        listing = command(['nft', '-n', 'list', 'table', 'inet', table]).stdout
        comment = rf'^table inet {re.escape(table)}\s*\{{\s*comment "{re.escape(identifier)}";?(?:\s|$)'
        if not re.match(comment, listing) and not matches_legacy_proxy_stage(listing, table):
            raise RuntimeError('refusing to remove an unmanaged PROXY staging table')
    command(['nft', 'delete', 'table', 'inet', table])


def proxy_stage_ingress(identifier, plan):
    if not shutil.which('nft'):
        return
    table = proxy_stage_table(identifier)
    ports = ', '.join(f'{row["public_port"]} timeout 3m' for row in plan['entries'])
    rules = (f'table inet {table} {{\ncomment "{identifier}";\n'
             f'chain owner_{identifier[3:]} {{}}\n'
             f'set staged_ports {{ type inet_service; flags timeout; elements = {{ {ports} }}; }}\n'
             'chain gate { type filter hook input priority -6; policy accept;\n'
             'iifname != "lo" tcp dport @staged_ports reject with tcp reset\n'
             '}\n}\n')
    proxy_stage_remove(identifier)
    command(['nft', '-c', '-f', '-'], data=rules)
    command(['nft', '-f', '-'], data=rules)

def proxy_udp_files(identifier):
    p = paths(identifier)
    return p['config'].with_suffix('.udp.json'), p['ready'].with_suffix('.udp-ready')


def proxy_go_file(identifier):
    return paths(identifier)['config'].with_suffix('.proxy.json')


def prepare_backpack_proxy(identifier):
    p = paths(identifier)
    plan = validate(read(p['config']))
    if plan.get('proxy_receiver') != 'go' or plan['side'] != 'foreign':
        raise ValueError('invalid compiled Backpack receiver plan')
    protect_proxy_listener(identifier, plan['port'])
    flag = RUN / (identifier + '.pending')
    if plan.get('staged'):
        atomic(flag, {'pending': True})
    else:
        flag.unlink(missing_ok=True)


def validate_wireguard_proxy(side, values):
    ip = ipaddress.IPv4Address(values['address'])
    number, protocol = values['port'], values['protocol']
    if (side not in ('iran', 'foreign') or not ip.is_private or ip.is_loopback or ip.is_link_local
            or ip.is_unspecified or type(number) is not int or not 1 <= number <= 65535
            or protocol not in ('tcp', 'udp')):
        raise ValueError('invalid WireGuard PROXY carrier')
    return side, str(ip), number, protocol


def carrier_table(identifier):
    paths(identifier)
    return 'sb_carrier_' + identifier[3:]


def unprotect_carrier(identifier, family='ip'):
    table = carrier_table(identifier)
    status = command(['nft', '-j', 'list', 'table', family, table], check=False)
    if status.returncode != 0:
        return
    if not any(item.get('table', {}).get('comment') == identifier for item in json.loads(status.stdout)['nftables']):
        raise RuntimeError('refusing to alter an unmanaged carrier table')
    command(['nft', 'delete', 'table', family, table])


def protect_carrier(identifier, side, values):
    side, address, number, protocol = validate_wireguard_proxy(side, values)
    links = json.loads(command(['ip', '-4', '-j', '-details', 'address', 'show']).stdout)
    eligible = [link for link in links if link.get('linkinfo', {}).get('info_kind') == 'wireguard'
                and 'UP' in link.get('flags', [])]
    if side == 'iran':
        name = next((link['ifname'] for link in eligible
                    if any(item.get('local') == address for item in link.get('addr_info', []))), None)
    else:
        routes = json.loads(command(['ip', '-4', '-j', 'route', 'get', address]).stdout)
        name = routes[0].get('dev') if routes else None
        if not any(link['ifname'] == name for link in eligible):
            name = None
    if not name or not re.fullmatch(r'[A-Za-z0-9_.:-]{1,15}', name):
        raise RuntimeError('private carrier address is not on an active WireGuard interface')
    chain, device = ('input', 'iifname') if side == 'iran' else ('output', 'oifname')
    table = carrier_table(identifier)
    source = values.get('expected_source')
    source_rule = ''
    if source:
        source = str(ipaddress.IPv4Address(source))
        if side == 'foreign' and routes[0].get('prefsrc') != source:
            raise RuntimeError('WireGuard carrier does not select the configured source')
        source_rule = f'ip daddr {address} {protocol} dport {number} ip saddr != {source} drop\n'
    rules = (f'table ip {table} {{\ncomment "{identifier}";\n'
             f'chain protect {{ type filter hook {chain} priority -5; policy accept;\n'
             f'ip daddr {address} {protocol} dport {number} {device} != "{name}" drop\n'
             + source_rule +
             '}\n}\n')
    unprotect_carrier(identifier)
    command(['nft', '-c', '-f', '-'], data=rules)
    command(['nft', '-f', '-'], data=rules)


def peer_endpoints(address, source, port):
    local, peer = ipaddress.ip_address(address), ipaddress.ip_address(source)
    if (local.version != peer.version or local == peer or type(port) is not int or not 1 <= port <= 65535
            or any(ip.is_unspecified or ip.is_multicast or ip.is_loopback or ip.is_link_local
                   for ip in (local, peer))):
        raise ValueError('invalid GOST peer addresses')
    return 'ip' if local.version == 4 else 'ip6', str(local), str(peer)


def protect_peer(identifier, address, source, port):
    family, local, peer = peer_endpoints(address, source, port)
    table = carrier_table(identifier)
    rules = (f'table {family} {table} {{\ncomment "{identifier}";\n'
             f'chain protect {{ type filter hook input priority -5; policy accept;\n'
             f'{family} daddr {local} tcp dport {port} {family} saddr != {peer} drop\n'
             '}\n}\n')
    unprotect_carrier(identifier, family)
    command(['nft', '-c', '-f', '-'], data=rules)
    command(['nft', '-f', '-'], data=rules)


def protect_proxy_listener(identifier, port):
    table = 'sb_origin_' + identifier[3:]
    rules = (
        f'add table ip {table}\n'
        f'flush table ip {table}\n'
        f'add chain ip {table} input {{ type filter hook input priority -5; policy accept; }}\n'
        f'add rule ip {table} input iifname != "lo" ip daddr 127.0.0.1 tcp dport {port} drop\n'
        f'add chain ip {table} local {{ type filter hook output priority -5; policy accept; }}\n'
        f'add rule ip {table} local ip daddr 127.0.0.1 tcp dport {port} meta skuid != 0 reject with tcp reset\n'
    )
    # The carrier runs as root. Other local users must not be able to present
    # a forged header to the node broker through this listener.
    command(['nft', '-f', '-'], data=rules)


async def proxy_relay(reader, writer, plan, pending):
    broker = backend = raw = None
    pumps = []
    try:
        gost = plan.get('gost_proxy')
        if gost and gost.get('peer_guard') and gost['transport'] == 'tcp':
            peer = writer.get_extra_info('peername')
            if not peer or ipaddress.ip_address(peer[0]) != ipaddress.ip_address(gost['iran']):
                return
        ip, original_port = await proxy_header(reader)
        if original_port == plan['port'] and ip.is_loopback:
            nonce = await asyncio.wait_for(reader.readexactly(32), 3)
            writer.write(proxy_probe_mac(plan, nonce))
            await writer.drain()
            return
        target = next((row['target_port'] for row in plan['entries'] if row['public_port'] == original_port), None)
        if pending.exists() or target is None or ip.is_loopback or ip.is_unspecified or ip.is_multicast:
            return

        raw = socket.socket()
        raw.setblocking(False)
        raw.bind(('127.0.0.1', 0))
        broker_reader, broker = await asyncio.wait_for(
            asyncio.open_unix_connection(BROKER), 3)
        identity = {'version': 1, 'source_port': raw.getsockname()[1],
                    'target_port': target, 'original_ip': str(ip)}
        broker.write(json.dumps(identity).encode() + b'\n')
        await asyncio.wait_for(broker.drain(), 3)
        if await asyncio.wait_for(broker_reader.readline(), 3) != b'OK\n':
            return
        await asyncio.wait_for(asyncio.get_running_loop().sock_connect(raw, ('127.0.0.1', target)), 4)
        downstream, backend = await asyncio.open_connection(sock=raw)
        raw = None

        async def copy_stream(source, destination):
            while data := await source.read(65536):
                destination.write(data)
                await destination.drain()
            if destination.can_write_eof():
                destination.write_eof()

        pumps = [asyncio.create_task(copy_stream(reader, backend)), asyncio.create_task(copy_stream(downstream, writer))]
        await asyncio.gather(*pumps)
    except (OSError, asyncio.TimeoutError, asyncio.IncompleteReadError, ValueError):
        pass
    finally:
        for task in pumps:
            if not task.done():
                task.cancel()
        if pumps:
            await asyncio.gather(*pumps, return_exceptions=True)
        if raw is not None:
            raw.close()
        for connection in (backend, writer, broker):
            if connection is not None:
                connection.close()
                try:
                    await connection.wait_closed()
                except OSError:
                    pass


async def proxy_serve(identifier):
    p = paths(identifier)
    plan = validate(read(p['config']))
    if plan.get('mode') != 'proxy-v2' or plan['side'] != 'foreign':
        raise ValueError('invalid private PROXY receiver plan')
    protect_proxy_listener(identifier, plan['port'])
    pending = RUN / (identifier + '.pending')
    if plan.get('staged'):
        atomic(pending, {'pending': True})
    else:
        pending.unlink(missing_ok=True)
    async def relay(reader, writer):
        await proxy_relay(reader, writer, plan, pending)
    gost = plan.get('gost_proxy')
    address = gost['foreign'] if gost and gost['transport']=='tcp' else '127.0.0.1'
    async with await asyncio.start_server(relay, address, plan['port']) as listener:
        if not plan.get('udp'):
            atomic(p['ready'], {'pid': os.getpid()})
            await listener.serve_forever()
            return
        path, ready = proxy_udp_files(identifier)
        ready.unlink(missing_ok=True)
        udp = await asyncio.create_subprocess_exec(BINARY, str(path))
        try:
            for _ in range(40):
                if udp.returncode is not None:
                    raise RuntimeError('GOST UDP Origin receiver stopped')
                if read(ready,{}).get('pid') == udp.pid:
                    break
                await asyncio.sleep(.075)
            else:
                raise RuntimeError('GOST UDP Origin receiver is not ready')
            atomic(p['ready'], {'pid': os.getpid()})
            await udp.wait()
            raise RuntimeError('GOST UDP Origin receiver stopped')
        finally:
            if udp.returncode is None:
                udp.terminate()
                await udp.wait()


def install(identifier,plan,enabled=True,service_state=None):
    own_unit(identifier)
    p=paths(identifier);proxy=plan.get('mode')=='proxy-v2'
    proxy_udp=proxy and bool(plan.get('udp'))
    intended=enabled
    c=plan if proxy else config_for(plan,identifier)
    pending=bool(enabled and plan.get('staged') and plan['side']=='iran' and not plan.get('health_only'))
    if pending and (not proxy or proxy_udp):enabled=False
    for directory in (ROOT,ETC,RUN):private_directory(directory)
    atomic(p['config'],c)
    udp_file, udp_ready = proxy_udp_files(identifier)
    if proxy_udp:
        udp_config=config_for({**plan,'tcp':False},identifier)
        if plan['side']=='foreign':udp_config['ready_file']=str(udp_ready)
        atomic(udp_file,udp_config)
    else:
        udp_file.unlink(missing_ok=True)
    flag=RUN/(identifier+'.pending')
    if proxy and plan.get('staged') and plan['side']=='foreign':
        # Persist the activation gate across reboots by deriving it from the
        # stored plan when the receiver starts.
        atomic(flag, {'pending': True})
    else:
        flag.unlink(missing_ok=True)
    if (plan.get('health_only') or (proxy and not proxy_udp)) and plan['side']=='iran':
        stop(identifier)
        if p['unit'].exists():
            command(['systemctl','disable',p['unit'].name],check=False);p['unit'].unlink();command(['systemctl','daemon-reload'])
        atomic(p['state'],{'plan':plan,'enabled':enabled,'pending':pending if proxy else False})
        return
    receiver = proxy and plan['side']=='foreign'
    compiled = receiver and plan.get('proxy_receiver') == 'go'
    start = (f'/usr/bin/python3 /opt/speedbox-origin/host.py proxy-serve {identifier}' if receiver
             else BINARY+' '+str(udp_file if proxy_udp else p['config']))
    start_key = 'ExecStart='
    if compiled:
        config = proxy_go_file(identifier)
        atomic(config, {'role':'proxy','tcp':True,'secret':plan['secret'],
                        'listen':f"127.0.0.1:{plan['port']}",'ready_file':str(p['ready']),
                        'proxy':{'probe_port':plan['port'],'routes':plan['entries'],'pending_file':str(flag)}})
        start = (f'/usr/bin/python3 /opt/speedbox-origin/host.py prepare-backpack-proxy {identifier}'
                 f'\nExecStart={BINARY} {config}')
        start_key = 'ExecStartPre='
    else:
        proxy_go_file(identifier).unlink(missing_ok=True)
    cleanup = f'\nExecStopPost=-/usr/sbin/nft delete table ip sb_origin_{identifier[3:]}' if receiver else ''
    if receiver and (gost := plan.get('gost_proxy')) and gost['transport'] == 'tcp':
        helper = '/usr/bin/python3 /opt/speedbox-origin/host.py'
        if gost.get('peer_guard'):
            guard = f'{helper} protect-peer {identifier} {gost["foreign"]} {gost["iran"]} {plan["port"]}'
            cleanup += f'\nExecStopPost={helper} unprotect-peer {identifier} {gost["foreign"]}'
        else:
            guard = f'{helper} protect-carrier {identifier} iran {gost["foreign"]} {plan["port"]} tcp {gost["iran"]}'
            cleanup += f'\nExecStopPost={helper} unprotect-carrier {identifier}'
        start = f'{guard}\nExecStart={start}'
        start_key = 'ExecStartPre='
    after = 'network-online.target'
    if plan.get('mode') == 'routed':
        engine = 'backpack' if plan['routed']['interface'] else 'network'
        after += f' speedbox-{engine}-{identifier}.service'
        runner = '/usr/bin/python3 /opt/speedbox-origin/host.py'
        cleanup = (f'\nExecStartPost=-{runner} route-recover {identifier}'
                   f'\nExecStopPost=-{runner} route-clean {identifier}')
    unit=MARKER+'[Unit]\nDescription=SpeedBox authenticated tunnel source identity\nAfter='+after+'\nWants=network-online.target\n[Service]\nType=simple\n'+start_key+start+cleanup+'\nRestart=on-failure\nRestartSec=2\nTimeoutStopSec=15\nLimitNOFILE=1048576\nUMask=0077\n[Install]\nWantedBy=multi-user.target\n'
    atomic(p['unit'],unit);os.chmod(p['unit'],0o644);command(['systemctl','daemon-reload'])
    boot=enabled if service_state is None else service_state['enabled']
    running=enabled if service_state is None else service_state['active']
    command(['systemctl','enable' if boot else 'disable',p['unit'].name])
    if running:
        p['ready'].unlink(missing_ok=True);command(['systemctl','restart',p['unit'].name])
        for _ in range(100 if receiver else 40):
            status=command(['systemctl','show','--property=MainPID','--value',p['unit'].name],check=False).stdout.strip()
            if status.isdigit() and int(status)>0 and read(p['ready'],{}).get('pid')==int(status):break
            time.sleep(.1)
        else:raise RuntimeError('origin endpoint did not become ready; inspect its service log')
    else:stop(identifier)
    atomic(p['state'],{'plan':plan,'enabled':intended if proxy else enabled,'pending':pending})

def remove(identifier):
    p=paths(identifier);stop(identifier)
    (RUN/(identifier+'.pending')).unlink(missing_ok=True)
    if p['unit'].exists():command(['systemctl','disable',p['unit'].name],check=False)
    for key in ('state','config','unit'):p[key].unlink(missing_ok=True)
    for path in proxy_udp_files(identifier):path.unlink(missing_ok=True)
    proxy_go_file(identifier).unlink(missing_ok=True)
    command(['systemctl','daemon-reload'])

def preflight(identifier,plan):
    validate(plan);p=paths(identifier);saved=read(p['state'],{})
    # Restarting an existing carrier must not depend on the node being online.
    # Each flow still registers before backend connect and fails closed if the
    # broker is down; the adapter recovers automatically when the node returns.
    if saved.get('plan',{}).get('port')==plan['port']:return
    if plan['side']=='foreign' and not plan.get('health_only'):
        verify_broker()
    for family,host in ((socket.AF_INET,'0.0.0.0'),(socket.AF_INET6,'::')):
        for kind in (socket.SOCK_STREAM,socket.SOCK_DGRAM):
            try:
                with socket.socket(family,kind) as c:
                    if family==socket.AF_INET6:c.setsockopt(socket.IPPROTO_IPV6,socket.IPV6_V6ONLY,1)
                    c.bind((host,plan['port']))
            except OSError as e:
                if family==socket.AF_INET6 and e.errno in (97,99):continue
                raise

def verify_broker():
    with socket.socket(socket.AF_UNIX,socket.SOCK_STREAM) as c:
        c.settimeout(3);c.connect(BROKER);c.sendall(b'{"operation":"ping","version":1}\n')
        with c.makefile('rb') as reply:
            if reply.readline(32)!=b'ORIGIN1\n':raise RuntimeError('node origin broker is unavailable')


def route_table(identifier):
    return 'sb_routed_' + identifier[3:]


def route_interface(identifier, plan):
    route = plan['routed']
    local = route[plan['side']]
    links = json.loads(command(['ip', '-4', '-j', 'address', 'show']).stdout)
    for link in links:
        interface = link['ifname']
        expected = interface == route['interface'] if route['interface'] else link.get('ifalias') == 'speedbox:'+identifier
        if (expected and re.fullmatch(r'[A-Za-z0-9_-]{1,15}', interface) and 'UP' in link['flags']
                and any(a.get('local') == local for a in link.get('addr_info', []))):
            return interface
    raise RuntimeError('the owned routed tunnel interface is not ready')


def routed_rules(identifier, plan, interface):
    route = plan['routed']
    output = [f'table ip {route_table(identifier)} {{', f'comment "{identifier}";']
    protocols = [name for name in ('tcp', 'udp') if plan.get(name)]
    remote = route['foreign']
    if plan['side'] == 'iran':
        output.append('chain redirect { type nat hook prerouting priority -109; policy accept;')
        for entry in plan['entries']:
            for protocol in protocols:
                output.append(f'iifname != "{interface}" fib daddr type local {protocol} dport {entry["public_port"]} dnat to {remote}:{entry["target_port"]}')
        return '\n'.join(output + ['}', '}', ''])
    output.extend(['chain identify { type filter hook prerouting priority -151; policy accept;'])
    ports = sorted({entry['target_port'] for entry in plan['entries']} | {plan['port']})
    for protocol in protocols:
        wanted = ', '.join(map(str, ports))
        output.append(f'iifname != "{interface}" ip daddr {remote} {protocol} dport {{ {wanted} }} drop')
        output.append(f'iifname "{interface}" ip daddr {remote} {protocol} dport {{ {wanted} }} ct direction original ct mark set {route["mark"]}')
    output.extend(['}', 'chain reply { type route hook output priority -151; policy accept;',
                   f'ct direction reply ct mark {route["mark"]} meta mark set {route["mark"]}', '}', '}', ''])
    return '\n'.join(output)


def routed_remove(identifier, plan):
    table = route_table(identifier)
    try:
        current = command(['nft', '-j', 'list', 'table', 'ip', table], check=False)
    except FileNotFoundError:
        if read(paths(identifier)['state'], {}).get('routed_active'):
            raise
        return
    if current.returncode != 0:
        return
    owned = any(x.get('table', {}).get('comment') == identifier for x in json.loads(current.stdout)['nftables'])
    if not owned:
        raise RuntimeError('refusing to alter an unmanaged routing table')
    command(['nft', 'delete', 'table', 'ip', table])
    if plan['side'] == 'foreign':
        route = plan['routed']
        command(['ip', '-4', 'rule', 'del', 'fwmark', str(route['mark']), 'lookup', str(route['table'])], check=False)
        command(['ip', '-4', 'route', 'flush', 'table', str(route['table'])])


def routed_install(identifier, plan):
    interface = route_interface(identifier, plan)
    route = plan['routed']
    if plan['side'] == 'iran':
        if Path('/proc/sys/net/ipv4/ip_forward').read_text().strip() != '1':
            raise RuntimeError('IPv4 forwarding is disabled on the ingress host')
    routed_remove(identifier, plan)
    rules = routed_rules(identifier, plan, interface)
    command(['nft', '-c', '-f', '-'], data=rules)
    if plan['side'] == 'iran':
        command(['nft', '-f', '-'], data=rules)
        return
    current = command(['ip', '-4', '-j', 'route', 'show', 'table', str(route['table'])], check=False)
    if current.returncode == 0 and json.loads(current.stdout):
        raise RuntimeError('the reserved return route table is already occupied')
    listeners = command(['ss', '-H', '-ltn']).stdout.splitlines()
    targets = {int(row[3].rsplit(':',1)[1]) for line in listeners if len(row := line.split()) >= 5
               and row[3].rsplit(':',1)[0] in ('0.0.0.0','*',route['foreign'])}
    if plan.get('tcp') and not set(plan.get('probe_targets', [])).issubset(targets):
        raise RuntimeError('a managed TCP port does not listen on the routed address')
    command(['sysctl', '-w', f'net.ipv4.conf.{interface}.rp_filter=2'])
    command(['ip', '-4', 'route', 'add', 'table', str(route['table']), 'default', 'via', route['iran'],
             'dev', interface, 'onlink'])
    added = False
    try:
        command(['ip', '-4', 'rule', 'add', 'priority', '11000', 'fwmark', str(route['mark']), 'lookup', str(route['table'])])
        added = True
        command(['nft', '-f', '-'], data=rules)
    except Exception:
        if added:
            command(['ip', '-4', 'rule', 'del', 'fwmark', str(route['mark']), 'lookup', str(route['table'])], check=False)
        command(['ip', '-4', 'route', 'flush', 'table', str(route['table'])])
        raise


def routed_probe(identifier, plan):
    route = plan['routed']
    interface = route_interface(identifier, plan)
    found = json.loads(command(['ip', '-4', '-j', 'route', 'get', route['foreign']]).stdout)
    if not found or found[0].get('dev') != interface:
        raise RuntimeError('private origin address did not route over the tunnel')
    config = {**config_for(plan, identifier), 'backend': f'{route["foreign"]}:{plan["port"]}'}
    with tempfile.NamedTemporaryFile(mode='w', dir=RUN) as probe:
        json.dump(config, probe)
        probe.flush()
        command([BINARY, 'probe', probe.name], timeout=15)


def recover_route(identifier, starting):
    p = paths(identifier)
    state = read(p['state'])
    if not state or not state.get('routed_active') or state['plan'].get('mode') != 'routed':
        return
    plan = validate(state['plan'])
    if not starting:
        routed_remove(identifier, plan)
        return
    if plan['side'] == 'iran':
        routed_probe(identifier, plan)
    routed_install(identifier, plan)


def dispatch(backend,request):
    if backend not in ('backpack','network'):raise ValueError('invalid origin backend')
    identifier=request.get('name') if backend=='backpack' else request.get('config',{}).get('id')
    if not identifier or not ID.fullmatch(str(identifier)):return native(backend,request)
    own_unit(identifier)
    p=paths(identifier);saved=read(p['state']);action=request.get('action');cfg=request.get('config',{})
    explicit=('origin_plan' in request) if backend=='backpack' else ('origin_plan' in cfg)
    plan=(request.get('origin_plan') if backend=='backpack' else cfg.get('origin_plan')) if explicit else (saved or {}).get('plan')
    if plan:validate(plan)
    if action in ('origin-route-enable', 'origin-route-disable'):
        if not saved or saved['plan'].get('mode') != 'routed':
            raise RuntimeError('routed origin mode is not installed')
        if action == 'origin-route-disable':
            routed_remove(identifier, saved['plan'])
        else:
            if not saved.get('enabled') or saved.get('pending'):
                raise RuntimeError('ordinary Origin fallback must be active first')
            if saved['plan']['side'] == 'iran':
                routed_probe(identifier, saved['plan'])
            routed_install(identifier, saved['plan'])
        atomic(p['state'], {**saved, 'routed_active': action == 'origin-route-enable'})
        return {'ok':True,'data':{'active':action == 'origin-route-enable'}}
    if action=='origin-probe':
        if not saved or saved['plan']['side']!='iran':raise RuntimeError('origin ingress configuration is missing')
        # An active unit can still be completing its carrier handshake. Keep
        # ingress staged until an authenticated round trip actually succeeds.
        last='';deadline=time.monotonic()+45
        while time.monotonic()<deadline:
            remaining=deadline-time.monotonic()
            if remaining<=0:break
            try:
                if saved['plan'].get('mode') == 'proxy-v2':
                    check_proxy_probe(saved['plan'], min(8, remaining))
                    if saved['plan'].get('udp'):
                        command([BINARY,'probe',str(proxy_udp_files(identifier)[0])],timeout=min(10,remaining))
                else:
                    command([BINARY,'probe',str(p['config'])],timeout=min(15,remaining))
                return {'ok':True,'data':{'ready':True}}
            except (OSError,RuntimeError,subprocess.TimeoutExpired) as e:last=str(e)
            time.sleep(min(.5,max(0,deadline-time.monotonic())))
        raise RuntimeError('authenticated origin carrier probe failed; check the relay port and both endpoint logs: '+last[-700:])
    if action=='origin-activate':
        if saved and saved['plan'].get('mode') == 'proxy-v2':
            plan = saved['plan']
            if not saved.get('enabled', False):
                raise RuntimeError('private PROXY is disabled')
            if plan['side'] == 'foreign':
                if not active(identifier):
                    raise RuntimeError('private PROXY receiver is not running')
                verify_broker()
            elif backend == 'backpack':
                proxy_stage_remove(identifier)
            plan = {**plan, 'staged': False}
            if plan['side'] == 'iran' and plan.get('udp'):
                install(identifier,plan,True)
            atomic(p['config'], plan)
            atomic(p['state'], {**saved, 'plan': plan, 'pending': False})
            (RUN/(identifier+'.pending')).unlink(missing_ok=True)
            return {'ok':True,'data':{'active':True}}
        if not saved or saved['plan']['side']!='iran':raise RuntimeError('origin ingress is not staged')
        if saved.get('pending'):
            ready=copy.deepcopy(saved['plan']);ready['staged']=False;install(identifier,ready,True)
        return {'ok':True,'data':{'active':True if saved['plan'].get('health_only') else active(identifier)}}
    revision=str(request.get('revision',''))
    snapshot=ROOT/'backups'/revision/(identifier+'.json') if re.fullmatch(r'[a-f0-9]{16,64}',revision) else None
    if action in ('snapshot','prepare'):
        if snapshot is None:raise ValueError('origin snapshot revision missing')
        if not snapshot.exists():atomic(snapshot,{'state':saved,'enabled':boot_enabled(identifier),'active':(saved.get('enabled',False) if saved and saved['plan'].get('health_only') and saved['plan']['side']=='iran' else active(identifier) if saved else False)})
        if plan and request.get('operation') not in ('stop','delete'):preflight(identifier,plan)
        return native(backend,transform(backend,request,plan) if plan else request)
    if action=='rollback':
        before=read(snapshot) if snapshot else None
        if before is None:raise RuntimeError('origin rollback snapshot missing')
        stop(identifier)
        if saved and saved['plan'].get('proxy_wireguard'):
            command(['systemctl', 'stop', f'speedbox-backpack-{identifier}.service'])
        answer=native(backend,request)
        if before['state']:
            state=before['state']
            install(identifier,state['plan'],state.get('enabled',False),service_state={'active':before['active'],'enabled':before.get('enabled',state.get('enabled',False))})
            if state.get('routed_active'):
                routed_install(identifier, state['plan'])
            atomic(p['state'],state)
        else:remove(identifier)
        if backend == 'backpack':
            proxy_stage_remove(identifier)
        return answer
    if action=='commit':
        answer=native(backend,request)
        if snapshot:snapshot.unlink(missing_ok=True)
        return answer
    if action in ('apply','reapply','start','stop','restart','delete'):
        if backend == 'backpack':
            proxy_stage_remove(identifier)
        if saved:stop(identifier)
        if action == 'apply' and saved and saved['plan'].get('proxy_wireguard'):
            command(['systemctl', 'stop', f'speedbox-backpack-{identifier}.service'])
        if plan and action not in ('stop','delete'):preflight(identifier,plan)
        transformed=transform(backend,request,plan) if plan else copy.deepcopy(request)
        transformed.pop('origin_plan',None)
        if 'config' in transformed:transformed['config'].pop('origin_plan',None)
        enabled=action!='stop' and (request.get('config',{}).get('enabled',True) if backend=='network' else request.get('enabled',True))
        receiver_first=(backend=='backpack' and enabled and plan
                        and action in ('apply','start','restart','reapply')
                        and plan.get('mode')=='proxy-v2' and plan['side']=='foreign')
        if receiver_first:
            # Start the staged private backend before the carrier can dial it.
            install(identifier,plan,enabled)
        if (backend=='backpack' and enabled and plan and plan.get('mode')=='proxy-v2'
                and plan['side']=='iran' and plan.get('staged')):
            # Keep reconnecting users off the shared carrier pool until the
            # reserved loopback port has completed its authenticated probe.
            proxy_stage_ingress(identifier,plan)
        answer=native(backend,transformed)
        if action=='delete' or not plan:
            if saved:remove(identifier)
        elif not receiver_first:
            install(identifier,plan,enabled)
        return answer
    answer=native(backend,request)
    if saved and action=='status':
        virtual=(saved['plan'].get('health_only') or saved['plan'].get('mode')=='proxy-v2') and saved['plan']['side']=='iran'
        healthy=(not saved.get('enabled',True)) or virtual or (active(identifier) and read(p['ready'],{}).get('pid')==int(command(['systemctl','show','--property=MainPID','--value',p['unit'].name],check=False).stdout.strip() or 0))
        answer['data']['source_identity']=healthy
        answer['data']['origin_endpoint']=healthy
        if saved['plan'].get('mode') == 'proxy-v2':
            answer['data']['source_identity_mode'] = 'proxy-v2'
            if saved['plan']['side'] == 'foreign':
                answer['data']['source_identity_receiver'] = saved['plan'].get('proxy_receiver', 'python')
        if saved['plan'].get('mode') == 'routed':
            routed = saved.get('routed_active') and command(
                ['nft', 'list', 'table', 'ip', route_table(identifier)], check=False).returncode == 0
            answer['data']['source_identity_mode'] = 'routed' if routed else 'origin'
        if not healthy:
            if 'connected' in answer['data']:answer['data']['connected']=False
        if saved['plan']['side']=='foreign' and saved.get('enabled',True) and saved['plan'].get('tcp',True):
            targets={}
            managed={m['target_port'] for m in saved['plan']['entries']}
            wanted=set(saved['plan'].get('probe_targets',managed))
            # Native BackPack status also checks original node ports. Disabled
            # managed nodes remain protected but must not become false outages.
            native_targets=answer['data'].get('targets',{})
            for number in managed-wanted:
                native_targets.pop(str(number),None)
            for number in sorted(wanted):
                try:
                    with socket.create_connection(('127.0.0.1',number),timeout=.3):targets[str(number)]=True
                except OSError:targets[str(number)]=False
            answer['data']['source_identity_targets']=targets
            if False in targets.values() and 'connected' in answer['data']:answer['data']['connected']=False
    if saved and action=='logs':
        text=command(['journalctl','-u',p['unit'].name,'-n','40','--no-pager','-o','cat'],check=False).stdout
        answer['data']['text']=answer['data'].get('text','')+'\nSource identity:\n'+text[-6000:]
    return answer

def main():
    os.umask(0o077)
    if os.geteuid()!=0:raise RuntimeError('origin endpoint management requires root')
    if len(sys.argv) == 3 and sys.argv[1] == 'proxy-serve':
        for directory in (ETC, RUN):private_directory(directory)
        asyncio.run(proxy_serve(sys.argv[2]))
        return
    if len(sys.argv) == 3 and sys.argv[1] == 'prepare-backpack-proxy':
        for directory in (ETC, RUN):private_directory(directory)
        prepare_backpack_proxy(sys.argv[2])
        return
    if len(sys.argv) == 3 and sys.argv[1] == 'probe-private-proxy':
        plan = validate(read(paths(sys.argv[2])['config']))
        if plan.get('mode') != 'proxy-v2' or plan['side'] != 'iran':
            raise RuntimeError('private PROXY ingress is missing')
        check_proxy_probe(plan, 3)
        return
    if len(sys.argv) == 3 and sys.argv[1] in ('route-recover', 'route-clean'):
        recover_route(sys.argv[2], sys.argv[1] == 'route-recover')
        return
    if len(sys.argv) == 6 and sys.argv[1] == 'protect-peer':
        _, _, identifier, address, source, port = sys.argv
        protect_peer(identifier, address, source, int(port))
        return
    if len(sys.argv) == 4 and sys.argv[1] == 'unprotect-peer':
        family = 'ip' if ipaddress.ip_address(sys.argv[3]).version == 4 else 'ip6'
        unprotect_carrier(sys.argv[2], family)
        return
    if len(sys.argv) in (7, 8) and sys.argv[1] == 'protect-carrier':
        _, _, identifier, side, address, number, protocol, *extra = sys.argv
        protect_carrier(identifier, side, {'address':address, 'port':int(number), 'protocol':protocol,
                                          'expected_source':extra[0] if extra else None})
        return
    if len(sys.argv) == 3 and sys.argv[1] == 'unprotect-carrier':
        unprotect_carrier(sys.argv[2])
        return
    request=json.load(sys.stdin) if sys.argv[2]=='-' else json.loads(Path(sys.argv[2]).read_text())
    for directory in (ROOT,ETC,RUN):private_directory(directory)
    with open(ROOT/'worker.lock','a') as f:
        fcntl.flock(f,fcntl.LOCK_EX);answer=dispatch(sys.argv[1],request)
    print(json.dumps(answer,ensure_ascii=False))

if __name__=='__main__':
    try:main()
    except Exception as e:print(json.dumps({'ok':False,'error':str(e)[:1200]},ensure_ascii=False));sys.exit(1)
