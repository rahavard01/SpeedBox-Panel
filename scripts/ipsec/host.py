#!/usr/bin/env python3
"""Manage a SpeedBox-owned strongSwan, FreeRADIUS and PPP gateway."""
import contextlib
import fcntl
import grp
import hashlib
import ipaddress
import json
import os
import re
import shutil
import signal
import socket
import sqlite3
import stat
import subprocess
import sys
import tempfile
import time
from pathlib import Path

import l2tp_gateway
import radius
import strongswan

ROOT = radius.ROOT
ETC = Path(l2tp_gateway.CONFIG)
SCRIPTS = Path(l2tp_gateway.SCRIPT)
UNITS = Path('/etc/systemd/system')
LOCK = Path('/run/lock/speedbox-ipsec.lock')
RADIUS_CONF = ROOT / 'freeradius'
SWAN = ETC / 'swanctl'
VICI = 'unix:///run/speedbox-ipsec/charon.vici'
IKE = 'speedbox-ipsec.service'
AUTH = 'speedbox-ipsec-radius.service'
RELAY = 'speedbox-l2tp-relay.service'
PPP = 'speedbox-xl2tpd.service'
SWEEP = 'speedbox-ipsec-sweep'
OWNER = re.compile(r'[a-f0-9]{32}', re.ASCII)
HASH = re.compile(r'[a-f0-9]{32}', re.ASCII)
CERTIFICATE_PEM = re.compile(r'-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----', re.S)
CHAIN_FILENAME = re.compile(r'speedbox-chain(?:-[0-9]{4})?\.pem', re.ASCII)
CERTIFICATES = Path('/etc/letsencrypt/live')
LOOPBACK_XFRM_OVERRIDE = Path('/run/speedbox-ipsec-loopback-xfrm')
APPARMOR_ENABLED = Path('/sys/module/apparmor/parameters/enabled')
SWANCTL_PROFILE = Path('/etc/apparmor.d/usr.sbin.swanctl')


def run(*args, timeout=15, check=True):
    return subprocess.run(args, capture_output=True, text=True, check=check, timeout=timeout)


def atomic(path, content, mode=0o600, group=None):
    data = content.encode() if isinstance(content, str) else content
    if path.is_file() and path.read_bytes() == data:
        return False
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as target:
        temporary = Path(target.name)
        try:
            target.write(data)
            target.flush()
            os.fsync(target.fileno())
            os.fchmod(target.fileno(), mode)
            if group is not None:
                os.fchown(target.fileno(), 0, group)
            temporary.replace(path)
        finally:
            temporary.unlink(missing_ok=True)
    return True


def configure_swanctl_apparmor():
    profile = SWANCTL_PROFILE
    if (not profile.is_file() or (profile.parent / 'disable' / profile.name).is_symlink()
            or not APPARMOR_ENABLED.is_file() or APPARMOR_ENABLED.read_text().strip() != 'Y'):
        return

    include = f'local/{profile.name}'
    if not re.search(rf'^\s*#?include\s+(?:if\s+exists\s+)?<{re.escape(include)}>', profile.read_text(), re.M):
        raise ValueError('The swanctl AppArmor profile is missing its local include.')

    local = (profile.parent / include).resolve()
    local.parent.mkdir(exist_ok=True)
    existed = local.is_file()
    previous = local.read_bytes() if existed else b''
    rules = (
        '# SpeedBox IPsec\n'
        f'{ETC}/strongswan.conf r,\n'
        f'{SWAN}/ r,\n'
        f'{SWAN}/** r,\n'
        f'{VICI.removeprefix("unix://")} rw,\n'
    ).encode()
    if rules in previous:
        return

    mode = stat.S_IMODE(local.stat().st_mode) if existed else 0o644
    atomic(local, previous + (b'\n' if previous else b'') + rules, mode)
    try:
        run('apparmor_parser', '-r', '-T', str(profile))
    except (OSError, subprocess.SubprocessError) as error:
        if existed:
            atomic(local, previous, mode)
        else:
            local.unlink()
        raise ValueError('Could not reload the swanctl AppArmor profile.') from error


@contextlib.contextmanager
def lock():
    with LOCK.open('a') as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        yield


def validate(policy):
    config = strongswan.render(policy)
    if not strongswan.SECRET.fullmatch(policy['radius_secret']):
        raise ValueError('Invalid RADIUS secret.')
    if policy.get('policy_version') != 2 and (type(policy.get('valid_until')) is not int
            or not 0 < policy['valid_until'] - time.time() <= 300):
        raise ValueError('Invalid IPsec policy deadline. Check the host clock.')
    if policy.get('ikev2') and policy.get('l2tp'):
        if ipaddress.IPv4Network(policy['ikev2']['network']).overlaps(ipaddress.IPv4Network(policy['l2tp']['network'])):
            raise ValueError('IKEv2 and L2TP address pools overlap.')
        if strongswan.bindings(policy['ikev2']) != strongswan.bindings(policy['l2tp']):
            raise ValueError('IKEv2 and L2TP must share the configured gateway address.')
    seen = {}
    usernames = set()
    for row in policy['accounts']:
        identity = row['id']
        if (type(identity) is not int or not 0 < identity < 10**18 or identity in seen or not HASH.fullmatch(row['hash'])
                or not radius.account_protocols(row)
                or any(protocol not in ('ikev2', 'l2tp') or not policy.get(protocol)
                       for protocol in radius.account_protocols(row))):
            raise ValueError('Invalid IPsec account identity.')
        for field in ('quota', 'limit', 'up', 'down', 'speed'):
            if type(row[field]) is not int or not 0 <= row[field] < 2**63:
                raise ValueError('Invalid IPsec account limit.')
        if 'speed_kbps' in row and (type(row['speed_kbps']) is not int or
                not 0 < row['speed_kbps'] <= row['speed'] * 1000):
            raise ValueError('Invalid IPsec country rate.')
        if row['expires'] is not None and type(row['expires']) is not int:
            raise ValueError('Invalid IPsec expiry.')
        if type(row['banned']) is not bool:
            raise ValueError('Invalid IPsec account state.')
        username = row.get('username', 'sb-' + str(identity))
        if not re.fullmatch(r'[^\s\x00-\x1f\x7f]{1,253}', username) or username in usernames:
            raise ValueError('IPsec account usernames must be unique on the gateway.')
        usernames.add(username)
        seen[identity] = row
    return config, seen


def active(unit):
    return run('systemctl', 'is-active', '--quiet', unit, check=False).returncode == 0


def install(policy):
    packages = {'charon-systemd': '/usr/sbin/charon-systemd', 'strongswan-swanctl': '/usr/sbin/swanctl',
                'freeradius': '/usr/sbin/freeradius', 'iptables': '/usr/sbin/iptables'}
    if policy.get('ikev2'):
        packages['libcharon-extra-plugins'] = '/usr/lib/ipsec/plugins/libstrongswan-eap-radius.so'
        packages['libstrongswan-standard-plugins'] = '/usr/lib/ipsec/plugins/libstrongswan-openssl.so'
    if policy.get('l2tp'):
        packages.update({'xl2tpd': '/usr/sbin/xl2tpd', 'ppp': '/usr/sbin/pppd',
                         'libradcli4': '/etc/radcli/dictionary.microsoft'})
    needed = [package for package, binary in packages.items() if not Path(binary).is_file()]
    if not needed:
        return

    vendor = {'charon-systemd': 'strongswan.service', 'freeradius': 'freeradius.service', 'xl2tpd': 'xl2tpd.service'}
    masked = []
    try:
        for package in needed:
            unit = vendor.get(package)
            if not unit:
                continue
            state = run('systemctl', 'is-enabled', unit, check=False).stdout.strip()
            if state.startswith('masked'):
                continue
            run('systemctl', 'mask', '--runtime', unit)
            masked.append(unit)
        run('apt-get', '-qq', 'update', timeout=50)
        run('apt-get', '-qy', 'install', '--no-install-recommends', *needed, timeout=95)
    finally:
        for unit in masked:
            run('systemctl', 'disable', unit, check=False)
            run('systemctl', 'unmask', '--runtime', unit)


def prepare_certificates(hostname, material=None):
    directory = CERTIFICATES / hostname
    if material is not None:
        certificates = CERTIFICATE_PEM.findall(material['cert_content'])
        if not certificates or len(material['cert_content']) > 131072 or len(material['key_content']) > 65536:
            raise ValueError('Invalid managed IKEv2 certificate.')
        with tempfile.TemporaryDirectory() as temp:
            temporary = Path(temp)
            (temporary / 'cert.pem').write_text(certificates[0] + '\n')
            (temporary / 'chain.pem').write_text('\n'.join(certificates[1:]) + '\n' if len(certificates) > 1 else '')
            (temporary / 'privkey.pem').write_text(material['key_content'])
            return install_certificate(temporary, hostname)
    return install_certificate(directory, hostname)


def install_certificate(directory, hostname):
    leaf, chain, key = (directory / name for name in ('cert.pem', 'chain.pem', 'privkey.pem'))
    leaf_data, chain_data, key_data = leaf.read_bytes(), chain.read_bytes(), key.read_bytes()
    if max(map(len, (leaf_data, chain_data, key_data))) > 131072:
        raise ValueError('An IKEv2 certificate file is too large.')
    intermediates = CERTIFICATE_PEM.findall(chain_data.decode('ascii'))
    if chain_data.strip() and not intermediates:
        raise ValueError('The IKEv2 certificate chain does not contain any PEM certificates.')
    run('openssl', 'x509', '-in', str(leaf), '-noout', '-checkend', '0', '-checkhost', hostname)
    # openssl checkhost reports a hostname mismatch on stdout without a nonzero exit status.
    trust = ['-untrusted', str(chain)] if intermediates else []
    check = run('openssl', 'verify', *trust, '-verify_hostname', hostname, '-purpose', 'sslserver', str(leaf))
    if ': OK' not in check.stdout:
        raise ValueError('The IKEv2 domain certificate did not validate.')
    certificate_key = run('openssl', 'x509', '-in', str(leaf), '-noout', '-pubkey').stdout
    private_key = run('openssl', 'pkey', '-in', str(key), '-pubout').stdout
    if certificate_key != private_key:
        raise ValueError('The IKEv2 certificate and private key do not match.')
    # strongSwan 5.9 loads only one CA certificate per file from x509ca.
    ca_dir = SWAN / 'x509ca'
    ca_files = {ca_dir / f'speedbox-chain-{index:04d}.pem': certificate + '\n'
                for index, certificate in enumerate(intermediates, start=1)}
    credentials = {
        SWAN / 'x509/speedbox-ikev2.pem': leaf_data,
        SWAN / 'private/speedbox-ikev2.pem': key_data,
        **ca_files,
    }
    changed = False
    for target, data in credentials.items():
        target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        changed |= atomic(target, data)
    for stale in installed_chain_files():
        if stale not in ca_files:
            stale.unlink()
            changed = True
    return changed


def installed_chain_files():
    return sorted(path for path in (SWAN / 'x509ca').glob('speedbox-chain*.pem')
                  if CHAIN_FILENAME.fullmatch(path.name) and path.is_file())


def ports():
    path = ROOT / 'radius-ports.json'
    if path.exists():
        return json.loads(path.read_bytes())
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as auth, socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as accounting:
        auth.bind(('127.0.0.1', 0))
        accounting.bind(('127.0.0.1', 0))
        numbers = [sock.getsockname()[1] for sock in (auth, accounting)]
    atomic(path, json.dumps(numbers))
    return numbers


def radius_configuration(secret, group, auth_port, acct_port):
    stock = Path('/etc/freeradius/3.0')
    if not RADIUS_CONF.exists():
        shutil.copytree(stock, RADIUS_CONF, symlinks=True)
        for category in ('mods-enabled', 'sites-enabled'):
            shutil.rmtree(RADIUS_CONF / category)
            (RADIUS_CONF / category).mkdir(mode=0o750)
    for directory in [RADIUS_CONF, RADIUS_CONF / 'mods-enabled', RADIUS_CONF / 'sites-enabled']:
        os.chown(directory, 0, group)
        directory.chmod(0o750)
    for module in ('always', 'mschap'):
        destination = RADIUS_CONF / 'mods-enabled' / module
        if not destination.is_symlink():
            destination.symlink_to('../mods-available/' + module)
    config = (stock / 'radiusd.conf').read_text()
    config = re.sub(r'(?m)^\s*run_dir\s*=.*$', 'run_dir = /run/speedbox-ipsec-radius', config)
    config = re.sub(r'(?m)^\s*pidfile\s*=.*$', 'pidfile = /run/speedbox-ipsec-radius/radius.pid', config)
    config = re.sub(r'(?m)^\s*proxy_requests\s*=.*$', 'proxy_requests = no', config)
    files = {
        'radiusd.conf': config,
        'clients.conf': 'client speedbox_local {\n ipaddr = 127.0.0.1\n secret = ' + secret
            + '\n require_message_authenticator = no\n limit_proxy_state = yes\n}\n',
        'mods-enabled/eap': 'eap {\n default_eap_type = mschapv2\n timer_expire = 30\n mschapv2 {\n }\n}\n',
        'mods-enabled/speedbox': ''.join(f"""exec speedbox_{action} {{
    wait = yes
    input_pairs = request
    {output}
    shell_escape = no
    program = "/usr/bin/python3 {SCRIPTS}/radius.py {action}"
}}
""" for action, output in (('authorize', 'output_pairs = control'), ('admit', 'output_pairs = reply'), ('accounting', ''))),
        'sites-enabled/speedbox': f"""server speedbox_ipsec {{
    listen {{
        ipaddr = 127.0.0.1
        port = {auth_port}
        type = auth
    }}
    listen {{
        ipaddr = 127.0.0.1
        port = {acct_port}
        type = acct
    }}
    authorize {{
        speedbox_authorize
        if (!ok && !updated) {{
            reject
        }}
        if (&NAS-Identifier == "speedbox-ikev2") {{
            eap
        }}
        else {{
            mschap
        }}
    }}
    authenticate {{
        Auth-Type MS-CHAP {{
            mschap
        }}
        eap
    }}
    post-auth {{
        speedbox_admit
        if (!ok && !updated) {{
            reject
        }}
    }}
    accounting {{
        speedbox_accounting
        if (fail) {{
            do_not_respond
        }}
    }}
}}
""",
    }
    changed = [atomic(RADIUS_CONF / name, content, 0o640, group) for name, content in files.items()]
    return any(changed)


def ppp_radius(secret, auth_port, acct_port):
    upstream = Path('/etc/radcli')
    dictionary = (upstream / 'dictionary').read_bytes() + b'\n' + (upstream / 'dictionary.microsoft').read_bytes()
    # pppd 2.4.9 bundles radiusclient, which spells the IPv4 type ipaddr.
    dictionary = re.sub(rb'(?m)^([ \t]*ATTRIBUTE[ \t]+\S+[ \t]+\d+[ \t]+)ipv4addr\b',
                        rb'\g<1>ipaddr', dictionary)
    changed = atomic(ETC / 'radius-dictionary', dictionary)
    changed |= atomic(ETC / 'radius-port-map', '# NAS-Port comes from the PPP interface number.\n')
    changed |= atomic(ETC / 'radius-servers', f'127.0.0.1 {secret}\n')
    changed |= atomic(ETC / 'radiusclient.conf', f'authserver 127.0.0.1:{auth_port}\nacctserver 127.0.0.1:{acct_port}\n'
           f'servers {ETC}/radius-servers\ndictionary {ETC}/radius-dictionary\n'
           f'mapfile {ETC}/radius-port-map\nseqfile {l2tp_gateway.STATE}/radius.seq\n'
           'nologin /etc/nologin\nlogin_tries 4\nlogin_timeout 60\nradius_timeout 3\nradius_retries 2\n')
    return changed


def write_units(wide=False):
    units = {
        AUTH: f"""[Unit]
Description=SpeedBox IPsec RADIUS
[Service]
Type=exec
RuntimeDirectory=speedbox-ipsec-radius
ExecStart=/usr/sbin/freeradius -f -d {RADIUS_CONF}
Restart=on-failure
""",
        IKE: f"""[Unit]
Description=SpeedBox IPsec gateway
Wants=network-online.target
Requires={AUTH}
After=network-online.target {AUTH}
[Service]
Type=notify
Environment=STRONGSWAN_CONF={ETC}/strongswan.conf
RuntimeDirectory=speedbox-ipsec
ExecStartPre=/usr/bin/python3 {SCRIPTS}/host.py firewall
ExecStart=/usr/sbin/charon-systemd
ExecStartPost=/usr/sbin/swanctl --load-all --noprompt --file {SWAN}/swanctl.conf --uri {VICI}
Restart=on-failure
[Install]
WantedBy=multi-user.target
""",
        SWEEP + '.service': f"""[Unit]
Description=Enforce SpeedBox IPsec account policy
[Service]
Type=oneshot
ExecStart=/usr/bin/python3 {SCRIPTS}/host.py sweep
""",
        SWEEP + '.timer': f"""[Unit]
Description=Refresh SpeedBox IPsec sessions
[Timer]
OnActiveSec=15s
OnUnitActiveSec=15s
AccuracySec=2s
Unit={SWEEP}.service
[Install]
WantedBy=timers.target
""",
    }
    changed = False
    for name, text in units.items():
        if wide and name in (AUTH, IKE):
            text = text.replace('[Service]\n', '[Service]\nLimitNOFILE=16384\nTasksMax=4096\n')
        changed |= atomic(UNITS / name, text, 0o644)
    return changed


def configure_swan(policy, config, auth_port, acct_port):
    SWAN.mkdir(mode=0o700, parents=True, exist_ok=True)
    changed = atomic(SWAN / 'swanctl.conf', config)
    crypto_config = ''
    if ike := policy.get('ikev2'):
        changed |= prepare_certificates(ike['hostname'], ike.get('certificate'))
        # Managed ACME certificates use ECDSA, which the default GMP backend cannot load.
        crypto_config = '\n          openssl { load = yes }'
    radius_config = f"""eap-radius {{
              nas_identifier = speedbox-ikev2
              accounting = yes
              accounting_interval = 30s
              servers {{
                  speedbox {{
                      address = 127.0.0.1
                      auth_port = {auth_port}
                      acct_port = {acct_port}
                      secret = {policy['radius_secret']}
                  }}
              }}
          }}""" if ike else 'eap-radius { load = no }'
    changed |= atomic(ETC / 'strongswan.conf', f"""charon {{
      load_modular = yes
      plugins {{
          include /etc/strongswan.d/charon/*.conf
          # The L2TP relay uses XFRM input marks and applies the matching
          # output mark per packet, even for clients sharing one UDP tuple.
          connmark {{ load = no }}
          forecast {{ load = no }}
          vici {{ socket = {VICI} }}{crypto_config}
          {radius_config}
      }}
}}
charon-systemd : charon {{
}}
""")
    return changed


def firewall_rule(operation, table, chain, rule):
    cmd = ['iptables', '-w', '5', '-t', table]
    result = run(*cmd, '-C', chain, *rule, check=False)
    if result.returncode not in (0, 1):
        result.check_returncode()
    if operation == 'add' and result.returncode != 0:
        run(*cmd, '-I', chain, '1', *rule)
    if operation == 'remove' and result.returncode == 0:
        run(*cmd, '-D', chain, *rule)


def configure_loopback_xfrm(routing):
    key = 'net.ipv4.conf.lo.disable_xfrm'
    uses_loopback = any(('127.0.0.1', 'port-relay') in strongswan.bindings(section)
                        for section in routing.values())
    if not uses_loopback:
        if LOOPBACK_XFRM_OVERRIDE.is_file():
            run('sysctl', '-w', f'{key}=1')
            LOOPBACK_XFRM_OVERRIDE.unlink()
        return

    # Linux skips outbound XFRM on loopback by default. In this ingress
    # mode both VPN data replies and L2TP control replies route through lo.
    if run('sysctl', '-n', 'net.ipv4.conf.all.disable_xfrm').stdout.strip() != '0':
        raise ValueError('The port relay requires IPv4 XFRM. The host disabled it globally.')
    if run('sysctl', '-n', key).stdout.strip() == '1':
        # Only restore the setting if SpeedBox needed to change it this boot.
        atomic(LOOPBACK_XFRM_OVERRIDE, '1\n')
        run('sysctl', '-w', f'{key}=0')


def vpn_rules(policy, operation):
    tag = ['-m', 'comment', '--comment', 'speedbox-ipsec']
    section = next(policy[key] for key in ('ikev2', 'l2tp') if key in policy)
    rules = [('filter', 'INPUT', ['-d', listen, '-p', 'udp', '-m', 'multiport',
                                  '--dports', '500,4500', *tag, '-j', 'ACCEPT'])
             for listen, _ in strongswan.bindings(section)]
    for kind, section in [(key, policy[key]) for key in ('ikev2', 'l2tp') if key in policy]:
        network = section['network']
        rules.append(('nat', 'POSTROUTING', ['-s', network, '!', '-d', network, *tag, '-j', 'MASQUERADE']))
        for direction in ('in', 'out'):
            match = ['-m', 'policy', '--dir', direction, '--pol', 'ipsec'] if kind == 'ikev2' else [
                '-i' if direction == 'in' else '-o', 'ppp+']
            state = ['-m', 'conntrack', '--ctstate', 'RELATED,ESTABLISHED'] if direction == 'out' else []
            rules.append(('filter', 'FORWARD', ['-s' if direction == 'in' else '-d', network, *match, *state, *tag, '-j', 'ACCEPT']))
    for table, chain, rule in rules:
        firewall_rule(operation, table, chain, rule)


def swanctl(*options, check=True):
    return run('/usr/sbin/swanctl', *options, '--uri', VICI, check=check)


def ppp_pid(port, framed):
    if not port.isdecimal() or len(port) > 10 or not framed:
        return None
    interface = 'ppp' + port
    current = run('ip', '-j', '-4', 'address', 'show', 'dev', interface, check=False)
    if current.returncode:
        return None
    targets = json.loads(current.stdout)
    if not any(str(info.get('address') or info.get('peer') or '').split('/')[0] == framed
               for target in targets for info in target.get('addr_info', [])):
        return None
    try:
        pid = int(Path(f'/run/{interface}.pid').read_text().splitlines()[0])
        command = Path(f'/proc/{pid}/cmdline').read_bytes().split(b'\0')
        if pid > 1 and Path(os.fsdecode(command[0])).name == 'pppd' and os.fsencode(ETC / 'options.l2tpd') in command:
            return pid
    except (FileNotFoundError, IndexError, ValueError):
        pass
    return None


def rate_rules(rates, operation):
    for address, (protocol, speed) in rates:
        for direction, identifier in (('in', 'i'), ('out', 'o')):
            identity = f'sbi{int(ipaddress.IPv4Address(address)):08x}{identifier}'
            source = ['-s' if direction == 'in' else '-d', address]
            match = ['-m', 'policy', '--dir', direction, '--pol', 'ipsec'] if protocol == 'ikev2' else [
                '-i' if direction == 'in' else '-o', 'ppp+']
            rule = source + match + ['-m', 'hashlimit', '--hashlimit-above', f'{speed}b/s',
                '--hashlimit-burst', f'{speed}b', '--hashlimit-mode', 'srcip' if direction == 'in' else 'dstip',
                '--hashlimit-name', identity, '-j', 'DROP']
            firewall_rule(operation, 'mangle', 'FORWARD', rule)


def sync_rates(rates, routing):
    current = set()
    pools = {name: ipaddress.IPv4Network(section['network']) for name, section in routing.items() if section.get('network')}
    for address, (protocol, speed) in rates.items():
        if speed and protocol in pools and ipaddress.IPv4Address(address) in pools[protocol]:
            current.add((address, (protocol, speed)))
    path = ROOT / 'rates.json'
    state = json.loads(path.read_bytes()) if path.exists() else {'rules': [], 'pending': False}
    # Before per-country rates this journal stored whole Mbps.
    factor = 1 if state.get('unit') == 'bytes_per_sec' else 125000
    previous = {(addr, (proto, rate * factor)) for addr, (proto, rate) in state['rules']}
    # The journal survives a reboot while kernel rules do not.
    boot = Path('/proc/sys/kernel/random/boot_id').read_text().strip()
    recover = state['pending'] or (previous and state.get('boot') != boot)
    if current == previous and not recover:
        return
    # Record every rule that might remain installed if a command fails midway.
    atomic(path, json.dumps({'unit': 'bytes_per_sec', 'rules': sorted(previous | current), 'pending': True}))
    rate_rules(sorted(previous - current), 'remove')
    # A pending journal means a previous apply may have stopped halfway.
    rate_rules(sorted(current if recover else current - previous), 'add')
    atomic(path, json.dumps({'unit': 'bytes_per_sec', 'rules': sorted(current), 'pending': False, 'boot': boot}))


def release_l2tp_guard(routing):
    if section := routing.get('l2tp'):
        for listen, path in strongswan.bindings(section):
            for chain, rule in l2tp_gateway.firewall_rules(listen, path):
                firewall_rule('remove', 'filter', chain, rule)


def native_sessions(protocol):
    # A failed or partial listing must never free a slot. The IKE identifier
    # changes on rekey, so a matching assigned address also protects the lease.
    if protocol == 'ikev2':
        raw = swanctl('--list-sas', '--ike', 'speedbox-ikev2', '--raw').stdout
        live = {}
        # A successful query with no SAs can produce zero event lines.
        for line in raw.splitlines():
            if not line.strip() or re.fullmatch(r'list-sas reply \{\s*\}', line):
                continue
            match = re.match(r'^list-sa event \{speedbox-ikev2 \{uniqueid=(\d+) version=2 ', line)
            if not match or not line.endswith('}}'):
                raise ValueError('Incomplete IKE inventory')
            addresses = re.search(r'\bremote-vips=\[([^\]]*)\]', line)
            live[match[1]] = {str(ipaddress.IPv4Interface(ip).ip) for ip in addresses[1].split()} if addresses else set()
        return live
    links = json.loads(run('ip', '-j', '-4', 'address', 'show').stdout)
    if not isinstance(links, list) or not any(link.get('ifname') == 'lo' for link in links):
        raise ValueError('Incomplete interface inventory')
    return {link['ifname'][3:]: {str(info.get('peer') or info.get('address') or '').split('/')[0]
            for info in link['addr_info']} - {''} for link in links if re.fullmatch(r'ppp[0-9]+', link['ifname'])}


def reconcile_sessions(now):
    # Do not keep a SQLite write lock while talking to charon or the kernel.
    with contextlib.closing(sqlite3.connect(radius.DB.as_uri() + '?mode=ro', uri=True, timeout=3)) as db:
        candidates = db.execute("""SELECT s.protocol,s.session,s.port,s.framed_ip,s.seen,a.checked
            FROM sessions s LEFT JOIN absent a USING(protocol,session) WHERE s.active=1 AND s.seen<=?""", (now - 6,)).fetchall()
    if not candidates:
        return
    inventory = {}
    for protocol in {row[0] for row in candidates}:
        try:
            inventory[protocol] = native_sessions(protocol)
        except (OSError, ValueError, TypeError, KeyError, AttributeError, subprocess.SubprocessError):
            continue
    ike = inventory.get('ikev2', {})
    uncertain = any(not ips for ips in ike.values())
    assigned = {ip for ips in ike.values() for ip in ips}
    with radius.transaction() as db:
        for protocol, sid, port, address, seen, checked in candidates:
            if protocol not in inventory:
                continue
            live = inventory[protocol]
            found = port in live and (protocol == 'ikev2' or not address or not live[port] or address in live[port])
            if found:
                # A reordered interim packet or new port owner must not be modified.
                if seen <= now - 60 and address and address in live[port]:
                    db.execute("""UPDATE sessions SET seen=? WHERE protocol=? AND session=?
                        AND active=1 AND seen=? AND port=? AND framed_ip=?""", (now, protocol, sid, seen, port, address))
                if checked is not None:
                    db.execute('DELETE FROM absent WHERE protocol=? AND session=?', (protocol, sid))
                continue
            if protocol == 'ikev2' and live and (not address or uncertain or address in assigned):
                if checked is not None:
                    db.execute('DELETE FROM absent WHERE protocol=? AND session=?', (protocol, sid))
                continue
            # Require two independent observations of the same inactive session.
            absent = db.execute('SELECT seen,checked FROM absent WHERE protocol=? AND session=?', (protocol, sid)).fetchone()
            if not absent or absent[0] != seen or now - absent[1] > 45:
                db.execute('INSERT OR REPLACE INTO absent VALUES (?,?,?,?)', (protocol, sid, seen, now))
            elif now - absent[1] >= 5:
                db.execute("""UPDATE sessions SET active=0 WHERE protocol=? AND session=?
                    AND seen=? AND active=1 AND port=? AND framed_ip=?""", (protocol, sid, seen, port, address))
                db.execute('DELETE FROM absent WHERE protocol=? AND session=?', (protocol, sid))


def enforce(rotated=(), sweep=False):
    policy = radius.read_policy()
    now = int(time.time())
    if not radius.current_policy(policy, now):
        run('systemctl', 'stop', RELAY, IKE)
        sync_rates({}, {})
        return
    if sweep and policy.get('policy_version') == 2:
        reconcile_sessions(now)
    with radius.transaction() as db:
        closed = radius.expired_sessions(db, policy, now)
        ids = tuple(rotated)
        for offset in range(0, len(ids), 500):
            batch = ids[offset:offset + 500]
            placeholders = ','.join('?' for _ in batch)
            closed += [dict(session) for session in db.execute(
                f'SELECT * FROM sessions WHERE active = 1 AND user_id IN ({placeholders})', batch)]
        rates = radius.session_rates(db, policy, now)
    for session in closed:
        port = session['port']
        if session['protocol'] == 'ikev2' and port.isdecimal():
            swanctl('--terminate', '--ike-id', port, '--timeout', '2', check=False)
        elif session['protocol'] == 'l2tp':
            if pid := ppp_pid(port, session['framed_ip']):
                try:
                    os.kill(pid, signal.SIGTERM)
                except ProcessLookupError:
                    pass
    sync_rates(rates, json.loads((ROOT / 'routing.json').read_bytes()))


def resolve_ingress(policy):
    protocols = [kind for kind in ('ikev2', 'l2tp') if policy.get(kind)]
    if not protocols or any('listen' in policy[kind] for kind in protocols):
        return policy  # Accept pending requests from a panel using the old policy.
    links = json.loads(run('ip', '-j', '-4', 'address', 'show', 'scope', 'global').stdout)
    addresses = set()
    for link in links:
        # PPP interfaces appear and disappear with each authenticated L2TP session.
        if link['ifname'].startswith('ppp'):
            continue
        for info in link.get('addr_info', []):
            value = ipaddress.IPv4Address(info['local'])
            if not (value.is_link_local or value.is_loopback or value.is_multicast or value.is_unspecified):
                addresses.add(value)
    if not addresses:
        raise ValueError('IPsec requires an assigned IPv4 address for direct connections.')
    listeners = [*map(str, sorted(addresses)), '127.0.0.1']
    return policy | {kind: dict(policy[kind], listeners=listeners) for kind in protocols}


def publish_accounts(policy, accounts, group):
    with radius.transaction() as db:
        radius.update_baseline(db, accounts)
    before = radius.read_policy()['accounts']
    rotated = {identity for identity, account in accounts.items()
               if (prior := before.get(str(identity))) and prior['hash'] != account['hash']}
    validity = {'policy_version': 2} if policy.get('policy_version') == 2 else {'valid_until': policy['valid_until']}
    capacity = {kind: 4000 for kind in ('ikev2', 'l2tp') if (policy.get(kind) or {}).get('network', '').endswith('/20')}
    document = {**validity, 'capacity': capacity, 'accounts': accounts,
                'usernames': {row.get('username', 'sb-' + str(uid)): uid for uid, row in accounts.items()}}
    changed = atomic(radius.POLICY, json.dumps(document), 0o640, group)
    if changed or not radius.POLICY.with_suffix('.sqlite3').exists():
        radius.index_policy(document, group)
    return rotated


def check_new_pools(policy, history):
    # Panel allocation cannot see networks installed outside the panel.
    previous = json.loads(history.read_bytes()) if history.exists() else {}
    pools = [ipaddress.IPv4Network(policy[kind]['network']) for kind in ('l2tp', 'ikev2')
             if policy.get(kind) and policy[kind].get('network', '').endswith('/20')
             and previous.get(kind, {}).get('network') != policy[kind]['network']]
    if not pools:
        return
    routes = json.loads(run('ip', '-j', '-4', 'route', 'show', 'table', 'main').stdout)
    for route in routes:
        dst = route.get('dst', 'default')
        if dst in ('default', '0.0.0.0/0'):
            continue
        network = ipaddress.IPv4Network(dst, strict=False)
        if any(pool.overlaps(network) for pool in pools):
            raise ValueError('The new IPsec pool overlaps an existing host route.')


def apply(policy):
    policy = resolve_ingress(policy)
    config, accounts = validate(policy)
    if policy.get('l2tp'):
        # pppd 2.4.9's bundled radiusclient truncates secrets to 48 bytes.
        # FreeRADIUS, pppd and strongSwan must use the same loopback secret.
        policy = dict(policy, radius_secret=policy['radius_secret'][:48])
    for unit in ('strongswan.service', 'strongswan-starter.service', 'xl2tpd.service'):
        if active(unit):
            raise ValueError('An existing IPsec or L2TP daemon owns the host ports.')
    applied = ROOT / 'applied.sha256'
    pending = ROOT / 'apply-pending.json'
    retry = pending.exists()
    retry_static = retry and json.loads(pending.read_bytes()).get('static', False)
    signature = hashlib.sha256(json.dumps({k: v for k, v in policy.items() if k not in
        ('accounts', 'valid_until')}, sort_keys=True).encode() + str(SCRIPTS.resolve()).encode()).hexdigest()
    if (not retry and applied.exists() and applied.read_text() == signature
            and 0 <= time.time() - applied.stat().st_mtime < 900
            and radius.DB.is_file() and radius.POLICY.is_file() and (ROOT / 'routing.json').is_file()
            and all(active(unit) for unit in [AUTH, IKE, SWEEP + '.timer'] + ([RELAY, PPP] if policy.get('l2tp') else []))):
        enforce(publish_accounts(policy, accounts, grp.getgrnam('freerad').gr_gid))
        return
    check_new_pools(policy, ROOT / 'routing.json')
    install(policy)
    configure_swanctl_apparmor()
    group = grp.getgrnam('freerad').gr_gid
    ROOT.mkdir(mode=0o750, parents=True, exist_ok=True)
    os.chown(ROOT, 0, group)
    ROOT.chmod(0o750)
    ETC.mkdir(mode=0o700, parents=True, exist_ok=True)
    radius.DB.parent.mkdir(mode=0o2770, exist_ok=True)
    os.chown(radius.DB.parent, 0, group)
    radius.DB.parent.chmod(0o2770)
    radius.initialize()
    os.chown(radius.DB, 0, group)
    radius.DB.chmod(0o660)
    auth_port, acct_port = ports()
    radius_changed = radius_configuration(policy['radius_secret'], group, auth_port, acct_port)
    wide = any((policy.get(kind) or {}).get('network', '').endswith('/20') for kind in ('l2tp', 'ikev2'))
    units_changed = write_units(wide)
    l2tp_changed = False
    if section := policy.get('l2tp'):
        l2tp_changed = ppp_radius(policy['radius_secret'], auth_port, acct_port)
        for filename, content in l2tp_gateway.render(section).items():
            changed = atomic(Path(filename), content, 0o644 if filename.endswith('.service') else 0o600)
            if filename.endswith('.service'):
                units_changed |= changed
            l2tp_changed |= changed
    static_file = ETC / 'strongswan.conf'
    old_static = static_file.read_bytes() if static_file.exists() else None
    swan_changed = configure_swan(policy, config, auth_port, acct_port)
    # Retry a failed reload even when files were already replaced.
    atomic(pending, json.dumps({'static': retry_static or old_static != static_file.read_bytes()}))
    rules = {key: policy[key] for key in ('ikev2', 'l2tp') if key in policy}
    # Secrets belong to the service configuration, not the routing snapshot.
    rules = {key: {field: value[field] for field in ('listen', 'network', 'path', 'listeners') if field in value}
             for key, value in rules.items()}
    history = ROOT / 'routing.json'
    previous = json.loads(history.read_bytes()) if history.exists() else {}
    if previous and previous != rules:
        if active(RELAY):
            run('systemctl', 'stop', RELAY)
        if active(IKE):
            run('systemctl', 'stop', IKE)
        vpn_rules(previous, 'remove')
        release_l2tp_guard(previous)
        sync_rates({}, {})
    atomic(history, json.dumps(rules))
    rotated = publish_accounts(policy, accounts, group)
    run('sysctl', '-w', 'net.ipv4.ip_forward=1')
    atomic(Path('/etc/sysctl.d/90-speedbox-ipsec.conf'), 'net.ipv4.ip_forward=1\n', 0o644)
    configure_loopback_xfrm(rules)
    if not section or not section.get('network', '').endswith('/20'):
        for worker in extra_workers():
            run('systemctl', 'stop', worker)
            (UNITS / worker).unlink()
            (ETC / worker.removeprefix('speedbox-').replace('.service', '.conf')).unlink(missing_ok=True)
            units_changed = True
    if units_changed or retry:
        run('systemctl', 'daemon-reload')
    if radius_changed or not active(AUTH):
        run('/usr/sbin/freeradius', '-XC', '-d', str(RADIUS_CONF), timeout=20)
        run('systemctl', 'restart', AUTH)
    if not active(IKE):
        run('systemctl', 'start', IKE, timeout=30)
    elif old_static != static_file.read_bytes() or retry_static:
        run('systemctl', 'restart', IKE, timeout=30)
    elif swan_changed or retry:
        # Certificates, credentials, DNS and connection policies are reloadable.
        swanctl('--load-all', '--noprompt', '--file', str(SWAN / 'swanctl.conf'))
    if section:
        run('systemctl', 'restart' if l2tp_changed else 'start', RELAY, timeout=25)
    elif active(RELAY):
        run('systemctl', 'stop', RELAY)
    run('systemctl', 'enable', IKE, SWEEP + '.timer', *([RELAY] if section else []))
    run('systemctl', 'start', SWEEP + '.timer')
    enforce(rotated)
    atomic(applied, signature)
    applied.touch()
    pending.unlink(missing_ok=True)


def extra_workers():
    return [f'speedbox-xl2tpd-{i}.service' for i in range(1, 16)
            if (UNITS / f'speedbox-xl2tpd-{i}.service').is_file()]


def verify_stopped():
    # A transport/systemd error is not proof of shutdown. Include transitional
    # states and refuse cutover while a managed gateway could still start.
    for unit in (IKE, RELAY, PPP, *extra_workers()):
        state = run('systemctl', 'is-active', unit, check=False)
        if state.returncode not in (3, 4) or state.stdout.strip() not in ('inactive', 'failed', 'unknown'):
            raise ValueError('IPsec shutdown incomplete.')


def stop(remove):
    units = [unit for unit in (SWEEP + '.timer', RELAY, IKE, AUTH) if (UNITS / unit).is_file()]
    if units:
        # Keep RADIUS available until the gateways have sent final Stop counters.
        gateways = [unit for unit in units if unit != AUTH]
        if (UNITS / PPP).is_file():
            gateways.extend([PPP, *extra_workers()])
        if gateways:
            run('systemctl', 'stop', *gateways, timeout=90)
        if AUTH in units:
            run('systemctl', 'stop', AUTH)
        for unit in units:
            if unit != AUTH:
                run('systemctl', 'disable', unit)
    history = ROOT / 'routing.json'
    if history.exists():
        routing = json.loads(history.read_bytes())
        vpn_rules(routing, 'remove')
        release_l2tp_guard(routing)
    sync_rates({}, {})
    configure_loopback_xfrm({})
    if remove:
        for unit in (*units, PPP, *extra_workers(), SWEEP + '.service'):
            (UNITS / unit).unlink(missing_ok=True)
        run('systemctl', 'daemon-reload')
        for directory in (ETC, ROOT):
            if directory.exists():
                shutil.rmtree(directory)


def discover_address(preferred, endpoint):
    links = json.loads(run('ip', '-j', '-4', 'address', 'show', 'scope', 'global').stdout)
    addresses = {entry['local'] for link in links for entry in link.get('addr_info', []) if entry.get('local')}
    for name in (endpoint, preferred):
        if not name:
            continue
        try:
            matches = {address[4][0] for address in socket.getaddrinfo(name, None, socket.AF_INET, socket.SOCK_DGRAM)} & addresses
        except socket.gaierror:
            continue
        if len(matches) == 1:
            return strongswan.listen_address(matches.pop(), 'direct')
    result = run('ip', '-j', '-4', 'route', 'get', '1.1.1.1', check=False)
    if result.returncode == 0:
        routes = json.loads(result.stdout)
        for route in routes:
            source = route.get('prefsrc')
            if source in addresses:
                return strongswan.listen_address(source, 'direct')
    if len(addresses) == 1:
        return strongswan.listen_address(addresses.pop(), 'direct')
    return None


def process(message):
    action, policy = message['action'], message['policy']
    owner = policy['owner']
    if not OWNER.fullmatch(owner):
        raise ValueError('Invalid IPsec gateway owner.')
    if action == 'discover':
        return {'listen': discover_address(policy.get('host', ''), policy.get('endpoint', ''))}
    marker = ROOT / 'owner'
    if marker.exists() and marker.read_text() != owner:
        raise ValueError('Another panel owns this IPsec gateway.')
    if action == 'report_online':
        if not marker.is_file() or not radius.DB.is_file():
            raise ValueError('IPsec presence unavailable.')
        return radius.snapshot(radius.DB, int(time.time()), preview=True)
    if not marker.exists():
        if action == 'report':
            return {'accounts': {}}
        if action == 'stop':
            if any((UNITS / unit).exists() for unit in (IKE, RELAY, PPP, *extra_workers())):
                raise ValueError('Cannot confirm unowned IPsec stop.')
            verify_stopped()
            return {'stopped': True, 'accounts': {}}
        if action == 'remove':
            return {}
        ROOT.mkdir(mode=0o750, parents=True, exist_ok=True)
        atomic(marker, owner)
    if action == 'report':
        if not radius.DB.exists():
            return {'accounts': {}}
        report = radius.snapshot(radius.DB, int(time.time()))
        if radius.POLICY.is_file():
            published = radius.read_policy()['accounts']
            for uid, row in report['accounts'].items():
                if str(uid) not in published:
                    row['detached'] = True
        return report
    if action == 'apply':
        apply(policy)
        if policy.get('ikev2') and not policy['ikev2'].get('certificate'):
            leaf = (SWAN / 'x509/speedbox-ikev2.pem').read_text()
            chain = ''.join(path.read_text() for path in installed_chain_files())
            return {'certificate': {
                'cert_content': leaf.rstrip() + '\n' + chain,
                'key_content': (SWAN / 'private/speedbox-ikev2.pem').read_text(),
            }}
    elif action in ('stop', 'remove'):
        stop(action == 'remove')
        if action == 'stop':
            verify_stopped()
            if radius.DB.is_file():
                with radius.transaction() as db:
                    db.execute('UPDATE sessions SET active=0 WHERE active=1')
                    db.execute('DELETE FROM pending')
                    return {'stopped': True, 'accounts': radius.stats(db, int(time.time()))}
            return {'stopped': True, 'accounts': {}}
    else:
        raise ValueError('Unknown IPsec operation.')
    return {}


if __name__ == '__main__':
    try:
        # systemd's startup hook runs while the parent command waits for IKE to start.
        if sys.argv[1:] == ['firewall']:
            routing = json.loads((ROOT / 'routing.json').read_bytes())
            configure_loopback_xfrm(routing)
            vpn_rules(routing, 'add')
        elif sys.argv[1:] == ['sweep']:
            with lock():
                enforce(sweep=True)
        else:
            message = json.load(sys.stdin)
            # Reports are read-only SQLite snapshots. They need no deployment
            # lock and are fenced by owner and gateway identity in the panel.
            with (contextlib.nullcontext() if message.get('action') == 'report_online' else lock()):
                print(json.dumps({'ok': True, **process(message)}))
    except (OSError, ValueError, KeyError, TypeError, sqlite3.Error, subprocess.SubprocessError) as error:
        if len(sys.argv) > 1:
            print('SpeedBox IPsec service operation failed.', file=sys.stderr)
            sys.exit(1)
        message = str(error) if isinstance(error, ValueError) else 'IPsec host operation failed.'
        print(json.dumps({'ok': False, 'error': message}))
