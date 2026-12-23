#!/usr/bin/env python3
"""Manage a private Smart DNS resolver with plain DNS and optional HTTPS."""

import asyncio
import base64
import errno
import grp
import hashlib
import hmac
import ipaddress
import json
import os
import re
import shutil
import socket
import ssl
import struct
import subprocess
import sys
import tempfile
import time
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

import smart_lease

ROOT = Path('/etc/speedbox-smartdns')
ASN_STATE = Path('/var/lib/speedbox-smartdns')
POLICY = ROOT / 'policy.json'
UNIT = 'speedbox-smartdns.service'
UNIT_FILE = Path('/etc/systemd/system') / UNIT
OPERATION_LOCK = Path('/run/lock/speedbox-smartdns.lock')
GROUP = 'speedbox-dns'
HOST = re.compile(r'(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}', re.ASCII)
TOKEN = re.compile(r'[a-f0-9]{64}', re.ASCII)
REGISTRATION_NAME = re.compile(r'([0-9]{10})\.([a-f0-9]{32})\.([a-f0-9]{32})\.speedbox-ip\.invalid', re.ASCII)
REGISTRATION_LIFETIME = 600
DNS_UDP_DEFAULT = 512
DNS_UDP_LIMIT = 1232
ECS_LIMIT = {4: 24, 6: 56}
LEASE_FIELDS = ('access', 'valid_until', 'access_issued_at')
STATS = Path('/run/speedbox-smartdns/resolver.json')
STATUS_BYTES = 256 * 1024
MAINTENANCE_SECONDS = 20
PROXY_CHECK_SECONDS = 4


def public_ip(raw):
    address = ipaddress.ip_address(raw)
    if not address.is_global or address.is_multicast or getattr(address, 'ipv4_mapped', None):
        raise ValueError('A public unicast IP is required.')
    return str(address)


def validate(policy):
    smart_lease.validate(policy)
    if not re.fullmatch(r'[a-f0-9-]{36}', policy['owner']):
        raise ValueError('Invalid service owner.')
    if policy['doh_host'] and not HOST.fullmatch(policy['doh_host']):
        raise ValueError('Invalid HTTPS domain.')
    if type(policy['doh_port']) is not int or not 1 <= policy['doh_port'] <= 65535 or policy['doh_port'] == 53:
        raise ValueError('Invalid HTTPS port.')
    if any(key in policy and type(policy[key]) is not bool for key in ('profile_doh_443', 'profile_port_reserved')):
        raise ValueError('Invalid profile DoH listener setting.')
    primary = policy.get('primary_dns_address')
    alias = policy.get('secondary_dns_address')
    if primary:
        public_ip(primary)
    if alias:
        public_ip(alias)
        if primary and (alias == primary or (':' in alias) != (':' in primary)):
            raise ValueError('Invalid Smart DNS secondary address.')
    if 'registration_key' in policy and not TOKEN.fullmatch(policy['registration_key']):
        raise ValueError('Invalid DNS registration key.')
    if 'relay_token_hash' in policy and (not policy['doh_host'] or not TOKEN.fullmatch(policy['relay_token_hash'])):
        raise ValueError('Invalid Smart DNS relay credential.')
    if relay := policy.get('relay_upstream'):
        address = ipaddress.ip_address(relay['address'])
        if (not policy['doh_host'] or 'relay_token_hash' in policy or not HOST.fullmatch(relay['hostname'])
                or not TOKEN.fullmatch(relay['token']) or address.is_unspecified or address.is_multicast
                or getattr(address, 'ipv4_mapped', None)
                or type(relay['port']) is not int or not 1 <= relay['port'] <= 65535 or relay['port'] == 53):
            raise ValueError('Invalid Smart DNS tunnel upstream.')
    if (pilot := policy.get('pilot')) is not None:
        if (not isinstance(pilot, dict) or set(pilot) != {'route', 'ecs'}
                or type(pilot['ecs']) is not bool or pilot['route'] not in ('local', 'relay', 'origin')
                or (pilot['route'] == 'origin' and not policy.get('relay_token_hash'))
                or (pilot['route'] in ('local', 'relay') and not relay)):
            raise ValueError('Invalid Smart DNS pilot policy.')
    config = policy['config']
    if config['upstream'] is None:
        from smart_policy import validate_resolver

        if 'resolver' not in policy or config['upstream_port'] != 53 or policy.get('pilot'):
            raise ValueError('Invalid automatic upstream settings.')
        validate_resolver(policy['resolver'])
    else:
        upstream = ipaddress.ip_address(config['upstream'])
        if (upstream.is_unspecified or upstream.is_multicast or getattr(upstream, 'ipv4_mapped', None)
                or 'resolver' in policy):
            raise ValueError('A unicast upstream DNS address is required.')
    if type(config['upstream_port']) is not int or not 1 <= config['upstream_port'] <= 65535:
        raise ValueError('Invalid upstream DNS port.')
    domains = set()
    for row in config['domains']:
        domain = row['domain']
        if not HOST.fullmatch(domain) or domain in domains:
            raise ValueError('Invalid or duplicate service domain.')
        if ipaddress.ip_address(public_ip(row['address'])).version != 4:
            raise ValueError('The gateway must use a public IPv4 address.')
        domains.add(domain)
    for grant in policy['access']:
        if grant['ip'] is not None:
            public_ip(grant['ip'])
        if 'bound_token_hash' in grant and (not grant['ip'] or grant['token_hash'] is not None
                or not isinstance(grant['bound_token_hash'], str) or not TOKEN.fullmatch(grant['bound_token_hash'])):
            raise ValueError('Invalid network-bound DoH grant.')
        if grant['token_hash'] is not None and not TOKEN.fullmatch(grant['token_hash']):
            raise ValueError('Invalid DoH policy.')
        if type(grant['expires']) is not int:
            raise ValueError('Invalid DNS access expiry.')
        if 'subject' in grant and (type(grant['subject']) is not int or grant['subject'] <= 0):
            raise ValueError('Invalid DNS grant subject.')
    if type(policy['valid_until']) is not int or not 0 < policy['valid_until'] - time.time() <= 240:
        raise ValueError('Invalid policy refresh deadline. Check the host clock.')
    if 'access_issued_at' in policy and (type(policy['access_issued_at']) is not int or policy['access_issued_at'] <= 0):
        raise ValueError('Invalid policy revision.')


def run(*argv, check=True, timeout=60):
    return subprocess.run(argv, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=check, timeout=timeout)


def write(path, data, group):
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.write-', delete=False) as handle:
        temporary = Path(handle.name)
        try:
            handle.write(data)
            handle.flush()
            os.fsync(handle.fileno())
            os.chmod(temporary, 0o640)
            os.chown(temporary, 0, group)
            os.replace(temporary, path)
            directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
        finally:
            temporary.unlink(missing_ok=True)


def apply_lease_fields(destination, source):
    destination.update({key: source[key] for key in LEASE_FIELDS})
    for key in ('dns_lease', 'gaming_exit_grants'):
        if key in source:
            destination[key] = source[key]
        else:
            destination.pop(key, None)


def persist_policy(policy, group, previous, *, resume=False):
    # The receipt advances before the policy. An interrupted or reordered delivery
    # cannot authorize the superseded set, including after a service restart.
    smart_lease.publish(policy, POLICY, write, group, floor=(previous or {}).get('access_issued_at', 0), resume=resume)
    write(POLICY, config_bytes(policy), group)


def install_requirements():
    try:
        checked = run('bash', str(Path(__file__).with_name('runtime-prerequisites.sh')), 'smartdns-host',
                      sys.executable, check=False, timeout=145)
    except subprocess.TimeoutExpired as error:
        raise ValueError('Runtime prerequisite (smartdns-host): Package check or installation timed out.') from error
    if checked.returncode:
        lines = checked.stderr.decode('utf-8', 'replace').splitlines()
        detail = next((line[:260] for line in reversed(lines) if line.startswith('Runtime prerequisite (smartdns-host):')), None)
        raise ValueError(detail or 'Runtime prerequisite (smartdns-host): Package check or installation failed.')
    try:
        return grp.getgrnam(GROUP).gr_gid
    except KeyError:
        run('groupadd', '--system', GROUP)
        return grp.getgrnam(GROUP).gr_gid


def config_bytes(policy):
    return json.dumps(policy, sort_keys=True, separators=(',', ':')).encode()


ACME_LIVE = Path('/etc/letsencrypt/live')


def certificate_files(hostname, managed, fallback=None):
    if not managed and fallback:
        try:
            return certificate_files(hostname, None)
        except (OSError, ValueError, subprocess.SubprocessError):
            return certificate_files(hostname, fallback)
    files = ('fullchain.pem', 'privkey.pem')
    if managed:
        material = (managed['cert_content'].encode(), managed['key_content'].encode())
    else:
        source = ACME_LIVE / hostname
        material = tuple((source / name).read_bytes() for name in files)
    if len(material[0]) > 131072 or len(material[1]) > 65536:
        raise ValueError('Invalid DoH certificate size.')
    with tempfile.TemporaryDirectory(dir=ROOT) as directory:
        cert, key = (Path(directory) / name for name in files)
        cert.write_bytes(material[0])
        key.write_bytes(material[1])
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(str(cert), str(key))
        run('openssl', 'x509', '-in', str(cert), '-noout', '-checkend', '0')
        start = run('openssl', 'x509', '-in', str(cert), '-noout', '-startdate').stdout.decode().strip()
        if ssl.cert_time_to_seconds(start.removeprefix('notBefore=')) > time.time():
            raise ValueError('The HTTPS certificate is not yet valid.')
        valid = run('openssl', 'x509', '-in', str(cert), '-noout', '-checkhost', hostname, check=False)
        if valid.returncode or b'does match certificate' not in valid.stdout:
            raise ValueError('The HTTPS certificate does not match the DoH hostname.')
    return dict(zip(files, material))


def listen_addresses():
    interfaces = json.loads(run('ip', '-j', 'address', 'show', 'up', 'scope', 'global').stdout)
    addresses = set()
    for interface in interfaces:
        for entry in interface.get('addr_info', []):
            local = entry.get('local')
            if not local:
                continue
            address = ipaddress.ip_address(local)
            if not (address.is_loopback or address.is_link_local or address.is_multicast or address.is_unspecified):
                addresses.add(str(address))
    if not addresses:
        raise ValueError('No non-loopback DNS listener address is assigned to the server.')
    return sorted(addresses)


def configured_binds(policy, previous):
    assigned = set(listen_addresses())
    primary, alias = policy.get('primary_dns_address'), policy.get('secondary_dns_address')
    if alias:
        # Pin the validated pair across a temporary interface loss and restarts.
        # An edited pair must first pass a fresh ownership check on this host.
        known = bool(primary and previous and previous.get('owner') == policy['owner']
                     and previous.get('primary_dns_address') == primary and previous.get('secondary_dns_address') == alias)
        if public_ip(alias) not in assigned and not (known and primary in assigned):
            raise ValueError('secondary_dns_address_not_assigned')
        if primary and primary not in assigned and not (known and alias in assigned):
            raise ValueError('primary_dns_address_not_assigned')
        if primary:
            assigned.update((primary, alias))
    return sorted(assigned)


def apply(policy, previous):
    validate_gaming_policy(policy)
    validate(policy)
    validate_proxy_policy(policy)
    policy['binds'] = configured_binds(policy, previous)
    if policy['config']['upstream_port'] == 53 and policy['config']['upstream'] in policy['binds']:
        raise ValueError('Upstream DNS cannot point to this listener.')
    if any(row['address'] in policy['binds'] for row in policy.get('resolver', {}).get('catalog', [])):
        raise ValueError('The resolver catalog points to a local DNS listener.')
    policy['helper_hash'] = hashlib.sha256(Path(__file__).read_bytes()).hexdigest()
    group = install_requirements()
    ROOT.mkdir(mode=0o750, exist_ok=True)
    os.chown(ROOT, 0, group)
    os.chmod(ROOT, 0o750)
    unit_text = f'''[Unit]
Description=SpeedBox Smart DNS
After=network-online.target
Wants=network-online.target

[Service]
Type=notify
NotifyAccess=main
ExecStart={sys.executable} {Path(__file__).resolve()} serve
User=speedbox-smartdns
DynamicUser=yes
SupplementaryGroups={GROUP}
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
NoNewPrivileges=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=strict
RuntimeDirectory=speedbox-smartdns
RuntimeDirectoryMode=0750
StateDirectory=speedbox-smartdns
StateDirectoryMode=0750
TimeoutStartSec=12
Restart=on-failure
RestartSec=3

[Install]
WantedBy=multi-user.target
'''.encode()
    originals = {}
    changed = not previous or any(previous.get(name) != policy.get(name)
                                  for name in ('binds', 'primary_dns_address', 'secondary_dns_address', 'doh_port', 'doh_host', 'registration_key', 'helper_hash', 'profile_doh_443', 'profile_port_reserved', 'proxy_listener', 'gaming_service', 'qa_only'))
    changed = changed or bool(previous.get('relay_upstream')) != bool(policy.get('relay_upstream'))
    certificate = policy.pop('certificate', None)
    fallback = policy.pop('certificate_fallback', None)
    source_pending = policy.pop('certificate_source_pending', False)
    policy.pop('tls_certificate_pending', None)
    material = {}
    if policy['doh_host']:
        try:
            if source_pending and not fallback:
                raise ValueError('Certificate source unavailable.')
            material = certificate_files(policy['doh_host'], fallback if source_pending else certificate,
                                         None if source_pending else fallback)
        except (OSError, ValueError, subprocess.SubprocessError):
            source_pending = True
            # Only retain a still-valid installed pair for this owner and hostname.
            try:
                if not previous or any(previous.get(k) != policy[k] for k in ('owner', 'doh_host')):
                    raise ValueError('No previous certificate for this endpoint.')
                installed = {'cert_content': (ROOT / 'fullchain.pem').read_text(), 'key_content': (ROOT / 'privkey.pem').read_text()}
                material = certificate_files(policy['doh_host'], installed)
            except (OSError, ValueError, subprocess.SubprocessError):
                policy['tls_certificate_pending'] = True
    current_unit = UNIT_FILE.read_bytes() if UNIT_FILE.exists() else None
    try:
        for name, desired in material.items():
            target = ROOT / name
            originals[target] = target.read_bytes() if target.exists() else None
            if originals[target] != desired:
                # All HTTPS sockets adopt a validated replacement context on reconcile.
                write(target, desired, group)
        if current_unit != unit_text:
            write(UNIT_FILE, unit_text, 0)
            run('systemctl', 'daemon-reload')
            changed = True
        persist_policy(policy, group, previous, resume=True)
        if changed:
            run('systemctl', 'restart', UNIT)
            run('systemctl', 'enable', UNIT)
        elif run('systemctl', 'is-active', '--quiet', UNIT, check=False).returncode:
            run('systemctl', 'enable', '--now', UNIT)
    except (subprocess.SubprocessError, OSError, ValueError):
        for path, data in originals.items():
            if data is None:
                path.unlink(missing_ok=True)
            else:
                write(path, data, group)
        if previous:
            restored = previous.copy()
            if policy.get('dns_lease') and policy.get('access_issued_at', 0) > previous.get('access_issued_at', 0):
                try:
                    smart_lease.stamp_for(policy, POLICY)
                except (OSError, ValueError, TypeError, KeyError):
                    pass  # The new entitlement transaction was never accepted.
                else:
                    scope = ('binds', 'primary_dns_address', 'secondary_dns_address', 'doh_host', 'doh_port', 'registration_key',
                             'relay_token_hash', 'relay_upstream', 'profile_doh_443', 'profile_port_reserved', 'gaming_service', 'qa_only')
                    apply_lease_fields(restored, policy)
                    if any(previous.get(k) != policy.get(k) for k in scope):
                        # The old listener cannot use a different endpoint's grants.
                        # Also deny a rolled-back legacy executable which cannot read receipts.
                        smart_lease.suspend(POLICY, policy['owner'], policy['access_issued_at'], write, group)
                        restored.update(access=[], valid_until=0, gaming_exit_grants={})
                        restored.pop('relay_token_hash', None)
            write(POLICY, config_bytes(restored), group)
        else:
            POLICY.unlink(missing_ok=True)
        if current_unit is None:
            run('systemctl', 'disable', '--now', UNIT, check=False)
            UNIT_FILE.unlink(missing_ok=True)
        elif current_unit != unit_text:
            write(UNIT_FILE, current_unit, 0)
        run('systemctl', 'daemon-reload')
        if previous:
            run('systemctl', 'restart', UNIT, check=False)
        raise
    prune_releases(Path(__file__).resolve().parent, current_unit)
    return source_pending


def prune_releases(active, old_unit, root=Path('/opt/speedbox-smartdns')):
    # Only packaged, root-owned release directories, after a successful start.
    # Keep the active unit, the previous unit, two recent versions and one week of rollback.
    if active.parent != root or not root.is_dir():
        return
    try:
        versions = sorted((p for p in root.iterdir() if re.fullmatch(r'release-[a-f0-9]{64}', p.name)
                           and not p.is_symlink() and p.is_dir() and p.stat().st_uid == root.stat().st_uid),
                          key=lambda p: p.stat().st_mtime, reverse=True)
        for path in versions[2:]:
            if path != active and str(path).encode() + b'/' not in (old_unit or b'') and path.stat().st_mtime < time.time() - 7 * 86400:
                shutil.rmtree(path)
    except OSError:
        pass  # Cleanup is independent of service activation.


def authorize_asn(owner):
    current = json.loads(POLICY.read_bytes()) if POLICY.exists() else {}
    if not current.get('resolver') or current.get('owner') != owner:
        raise ValueError('asn_owner_or_mode_mismatch')


def installed_asn():
    from contextlib import closing
    from smart_networks import Networks

    with closing(Networks(ASN_STATE / 'asn.sqlite3')) as networks:
        return networks.status()


def install_asn(policy):
    import fcntl
    from smart_networks import verified_install, verify_source_date

    owner = policy['owner']
    authorize_asn(owner)
    upload = policy['upload']
    if not re.fullmatch(r'/tmp/speedbox-asn\.[A-Za-z0-9]{8}/asn\.sqlite3\.gz', upload):
        raise ValueError('invalid_asn_upload_path')
    manifest = policy['manifest']
    # Hashing and decompression happen before taking the policy/lease lock.
    with verified_install(ASN_STATE, upload, manifest) as staged:
        with OPERATION_LOCK.open('a', encoding='utf-8') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            authorize_asn(owner)
            previous = installed_asn()
            if previous['state'] == 'ready' and previous['version'] == manifest['version']:
                return {'version': previous['version'], 'updated': False}
            if previous['state'] == 'ready' and previous['source_modified_at'] > manifest['source_modified_at']:
                raise ValueError('asn_source_regressed')
            verify_source_date(manifest['source_modified_at'])
            os.replace(staged, ASN_STATE / 'asn.sqlite3')
    return {'version': manifest['version'], 'updated': True}


def diagnostic_operation(action, policy, previous):
    from smart_discovery import SESSION, read_report, validate_session

    if not previous or not previous.get('resolver'):
        raise ValueError('diagnostic_resolver_unavailable')
    control = ROOT / 'diagnostic.json'
    session = policy['session']
    now = int(time.time())
    if not SESSION.fullmatch(session):
        raise ValueError('invalid_diagnostic_session_id')
    active = json.loads(control.read_bytes()) if control.exists() else None
    if action == 'diagnostic_write':
        config = policy['configuration'] | {'session': session}
        validate_session(config, previous, now)
        if previous.get('gaming_service') and (variant := config['variant']):
            from smart_gaming import approved_owner

            target = variant.get('target') or ''
            claim = config.get('gaming_claim')
            if claim is not None and not isinstance(claim, dict):
                raise ValueError('invalid_diagnostic_gaming_target')
            if not approved_owner(target, {target: claim} if claim else None, claim.get('identity') if claim else None):
                raise ValueError('invalid_diagnostic_gaming_target')
        if active and active['expires'] > now:
            if active['session'] != session:
                raise ValueError('diagnostic_already_running_on_host')
            if ({'force_direct': False} | active | {'phase': config['phase']}) != ({'force_direct': False} | config):
                raise ValueError('diagnostic_scope_is_immutable')
        write(control, config_bytes(config), ROOT.stat().st_gid)
        return {'session': session, 'phase': config['phase']}
    if action == 'diagnostic_stop' and active and active['session'] == session:
        control.unlink(missing_ok=True)
    return {'report': read_report(STATS.parent, session, now)}


def validate_proxy_policy(policy):
    from smart_proxy import Denied, REVISION, validate as validate_proxy

    proxy = policy.get('tls_proxy')
    if not proxy:
        return
    policy.pop('proxy_error', None)
    try:
        if policy['config']['upstream'] is not None or not policy.get('proxy_listener'):
            raise Denied('proxy_requires_automatic_resolver')
        if not policy.get('gaming_service') and not policy.get('qa_only'):
            raise Denied('proxy_requires_qa_or_gaming')
        if policy.get('qa_only'):
            guard = policy.get('qa_guard') or {}
            if (policy.get('qa_target') or guard.get('domain') != proxy['domain']
                    or guard.get('until', 0) < proxy['until'] or not set(proxy['targets']).issubset(guard.get('targets', ()))):
                raise Denied('proxy_outside_qa_scope')
        if policy.get('gaming_service') and not proxy.get('gaming_trial'):
            raise Denied('proxy_canary_requires_separate_service')
        validate_proxy(proxy, time.time(), policy.get('gaming_verified'))
        if proxy.get('listen') and policy.get('primary_dns_address', proxy['listen']) != proxy['listen']:
            raise Denied('proxy_host_topology_mismatch')
        if any(address in (policy.get('primary_dns_address'), policy.get('secondary_dns_address')) for address in proxy['targets']):
            raise Denied('proxy_local_destination')
        if proxy['domain'] == policy['doh_host'] or (proxy['role'] == 'ingress' and not policy.get('relay_upstream')) or (
                proxy['role'] == 'egress' and not policy.get('relay_token_hash')):
            raise Denied('proxy_host_topology_mismatch')
    except (KeyError, ValueError, TypeError) as error:
        # An optional HTTPS policy must never prevent renewal of the DNS service.
        policy.pop('tls_proxy', None)
        pilot = proxy.get('pilot', '') if isinstance(proxy, dict) else ''
        if isinstance(pilot, str) and REVISION.fullmatch(pilot):
            policy['proxy_error'] = {'pilot': pilot, 'code': str(error) if isinstance(error, Denied) else 'proxy_invalid_policy'}


def validate_gaming_policy(policy):
    if not policy.get('gaming_service') and 'gaming_proxy' not in policy:
        return
    from smart_gaming import SECRET, approved_owner, validate as validate_gaming

    resolver = policy.get('resolver')
    if policy.get('gaming_service') and isinstance(resolver, dict) and isinstance(resolver.get('evidence'), list):
        key = resolver.get('network_key')
        if not isinstance(key, str) or not SECRET.fullmatch(key):
            resolver.pop('network_key', None)
        resolver['evidence'] = [row for row in resolver['evidence'] if isinstance(row, dict) and row.get('match') == 'exact'
                               and isinstance(row.get('suffix'), str) and approved_owner(row['suffix'], policy.get('gaming_verified'), row.get('identity'))
                               and ('network' not in row or ('network_key' in resolver and isinstance(row['network'], str)
                                                            and SECRET.fullmatch(row['network'])))]
    plan = policy.get('gaming_proxy')
    policy.pop('gaming_error', None)
    if plan is not None:
        try:
            validate_gaming(plan, policy, time.time())
        except (KeyError, TypeError, ValueError) as error:
            policy.pop('gaming_proxy', None)
            policy['gaming_error'] = str(error) if str(error).startswith('gaming_') else 'gaming_invalid_policy'


def binding_identity(policy, helper_hash):
    addresses = [policy[key] for key in ('primary_dns_address', 'secondary_dns_address') if policy.get(key)]
    return [policy.get('owner'), helper_hash, policy.get('doh_host'), policy.get('doh_port'),
            policy.get('profile_doh_443'), policy.get('profile_port_reserved'), *addresses]


def publish_summary(summary, recent, grants):
    from smart_proxy import atomic

    now = summary['updated_at']
    # Only authorized replies enter recent. Drop expired and retired identities
    # here, outside the query path, including after a registration changes.
    if recent:
        active = {row.get('activity_key') for row in grants}
        for key, stamp in list(recent.items()):
            if key not in active or not now - 180 < stamp <= now:
                del recent[key]
    path = STATS.with_name('activity.json')
    # Keep the small inline format. Large snapshots must never displace status
    # or the lease acknowledgement. The digest binds the two atomic files.
    inline = json.dumps(dict(summary, activity=recent), separators=(',', ':')).encode()
    if len(inline) <= STATUS_BYTES:
        atomic(STATS, inline)
        try:
            path.unlink(missing_ok=True)
        except OSError:
            pass
        return
    status = config_bytes(summary)
    try:
        activity = json.dumps(recent, separators=(',', ':')).encode()
        tagged = config_bytes(dict(summary, activity_sha256=hashlib.sha256(activity).hexdigest()))
        if len(tagged) <= STATUS_BYTES:
            atomic(path, activity)
            status = tagged
    except OSError:
        pass
    atomic(STATS, status)


def read_activity(previous, digest):
    # One 24-hex tag and epoch per issued grant, plus JSON punctuation.
    limit = 2 + 48 * len(previous.get('access', []))
    try:
        with STATS.with_name('activity.json').open('rb') as handle:
            raw = handle.read(limit + 1)
        if len(raw) <= limit and hashlib.sha256(raw).hexdigest() == digest:
            return json.loads(raw)
    except (OSError, ValueError):
        pass
    return None


def binding_report(previous):
    try:
        if STATS.stat().st_size > STATUS_BYTES:
            return None
        state = json.loads(STATS.read_bytes())
        if (time.time() - 45 <= state['updated_at'] <= time.time() + 2
                and state.get('network_binding') == binding_identity(previous, previous['helper_hash'])):
            if 'activity_sha256' in state:
                state['activity'] = read_activity(previous, state['activity_sha256'])
            return state
        return None
    except (OSError, KeyError, TypeError, ValueError):
        return None


def engine_status(previous):
    try:
        if STATS.stat().st_size > STATUS_BYTES:
            raise ValueError('oversized status')
        data = json.loads(STATS.read_bytes())
        now = int(time.time())
        fields = ('updated_at', 'management', 'selection', 'health', 'recent_transport_failures', 'counts', 'cache', 'relay',
                  'asn', 'resources', 'active_rules', 'rules_revision', 'catalog_revision', 'ingress_listeners', 'https_listeners', 'profile_443')
        return {'resolver': {key: data.get(key) for key in fields},
                'state': 'ready' if now - 45 <= data['updated_at'] <= now + 2 else 'stale',
                'lease_remaining': max(0, previous['valid_until'] - now)}
    except (KeyError, TypeError, OSError, ValueError):
        return {'state': 'unavailable'}


def process_resources():
    with open('/proc/self/statm', encoding='ascii') as stats:
        resident_pages = int(stats.read().split()[1])
    return {'rss_bytes': resident_pages * os.sysconf('SC_PAGE_SIZE'), 'cpu_seconds': round(time.process_time(), 3),
            'file_descriptors': len(os.listdir('/proc/self/fd'))}


def gaming_status(previous):
    if not previous or not (previous.get('gaming_service') or previous.get('qa_only')):
        return {'gaming': {'state': 'disabled'}}
    live = bool(previous.get('gaming_proxy'))
    try:
        status = json.loads((STATS.parent / 'gaming-tls.json').read_bytes())
        if status['updated_at'] > time.time() - 12:
            if live:
                return {'gaming': status}
            return {'gaming': {key: status[key] for key in ('entry_traffic_bytes', 'updated_at') if key in status}
                    | {'state': previous.get('gaming_error', 'waiting_for_evidence')}}
    except (OSError, KeyError, ValueError):
        pass
    return {'gaming': {'state': 'checking' if live else previous.get('gaming_error', 'waiting_for_evidence')}}


def connection_status(previous, domain):
    if not previous or not isinstance(domain, str) or not HOST.fullmatch(domain):
        raise ValueError('Invalid connection check.')
    # The probe uses the host's resolver. Only public IPv4 destinations may receive a TLS handshake.
    try:
        found = subprocess.run(['getent', 'ahostsv4', domain + '.'], capture_output=True, timeout=2, check=False)
    except (OSError, subprocess.TimeoutExpired):
        return {'dns': 'unavailable', 'tls': 'unavailable'}
    from smart_proxy import ipv4, verified_tls

    targets = []
    for line in found.stdout.decode('ascii', errors='ignore').splitlines():
        try:
            target = ipv4(line.split()[0])
        except (IndexError, ValueError):
            continue
        if target not in targets:
            targets.append(target)
    state = {'dns': 'ready' if targets else 'unavailable', 'tls': 'unavailable'}
    if targets:
        try:
            state['tls_ms'] = asyncio.run(verified_tls(targets[0], domain))
            state['tls'] = 'ready'
        except (TimeoutError, OSError):
            pass
    return state


def keep_proxy_revocations(policy, previous):
    now = time.time()
    revoked = {key: until for key, until in previous.get('proxy_revocations', {}).items() if until > now}
    if revoked:
        policy['proxy_revocations'] = revoked
    else:
        policy.pop('proxy_revocations', None)
    plan = policy.get('tls_proxy')
    if isinstance(plan, dict):
        pilot, until = plan.get('pilot'), plan.get('until')
        if (isinstance(pilot, str) and pilot in revoked) or (type(until) is int and until <= now):
            policy.pop('tls_proxy', None)


def proxy_operation(action, request, previous):
    from smart_proxy import LEASE_SECONDS, REVISION

    pilot = request['pilot']
    if not REVISION.fullmatch(pilot):
        raise ValueError('proxy_invalid_pilot')
    if action == 'proxy_revoke':
        if previous:
            revoked = previous.setdefault('proxy_revocations', {})
            revoked[pilot] = int(time.time()) + LEASE_SECONDS + 10
            previous['proxy_revocations'] = dict(sorted(revoked.items(), key=lambda pair: pair[1])[-16:])
            keep_proxy_revocations(previous, previous)
            write(POLICY, config_bytes(previous), ROOT.stat().st_gid)
        return {'state': 'stopped'}
    error = previous.get('proxy_error', {}) if previous else {}
    if error.get('pilot') == pilot:
        return {'proxy': {'state': error['code']}}
    if not previous or (previous.get('tls_proxy') or {}).get('pilot') != pilot:
        return {'proxy': {'state': 'waiting_for_policy'}}
    try:
        status = json.loads((STATS.parent / 'tls-pilot.json').read_bytes())
    except (OSError, ValueError):
        status = {}
    return {'proxy': status if status.get('pilot') == pilot and status.get('updated_at', 0) > time.time() - 15
            else {'state': 'checking'}}


def handle_operation():
    import fcntl

    request = json.load(sys.stdin)
    policy, action = request['policy'], request['action']
    if action == 'proxy_retire_standalone':
        from smart_proxy import retire_standalone

        retire_standalone(policy)
        return {'state': 'stopped'}
    if action == 'install_asn':
        return install_asn(policy)
    if action == 'asn_status':
        authorize_asn(policy['owner'])
        return {'asn': installed_asn()}
    with OPERATION_LOCK.open('a', encoding='utf-8') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        repairing = False
        try:
            previous = json.loads(POLICY.read_bytes()) if POLICY.exists() else None
            if previous is None and (ROOT / smart_lease.SEAL).exists():
                raise ValueError('missing_stored_policy')
            if previous is not None and (not isinstance(previous, dict) or 'owner' not in previous):
                raise ValueError('invalid_stored_policy')
        except (ValueError, UnicodeError):
            # A lease-only message has no listener configuration. The next scheduled full
            # apply can reconstruct a damaged policy only for the root receipt's owner.
            if action not in ('apply', 'stop', 'remove'):
                raise
            stamp = smart_lease.load_seal(ROOT)
            if stamp['owner'] != policy['owner']:
                raise ValueError('ordinary_lease_repair_identity')
            if action == 'apply':
                if policy.get('access_issued_at', 0) <= stamp['revision']:
                    raise ValueError('ordinary_lease_repair_revision')
                previous, repairing = None, True
            else:
                previous = {'owner': stamp['owner']}
        if previous and previous['owner'] != policy['owner']:
            raise ValueError('This resolver is owned by another SpeedBox service.')
        if action != 'refresh_access' and not previous and not repairing and UNIT_FILE.exists():
            raise ValueError('A conflicting Smart DNS unit already exists.')
        if action in ('diagnostic_write', 'diagnostic_read', 'diagnostic_stop'):
            return diagnostic_operation(action, policy, previous)
        if action in ('proxy_status', 'proxy_revoke'):
            return proxy_operation(action, policy, previous)
        if action == 'engine_status':
            return {'engine': engine_status(previous)}
        if action == 'connection_status':
            return {'connection': connection_status(previous, policy.get('domain'))}
        if action == 'gaming_status':
            return gaming_status(previous)
        if action == 'apply':
            managed = bool(policy.get('certificate'))
            if (previous and type(policy.get('access_issued_at')) is int
                    and previous.get('access_issued_at', 0) > policy['access_issued_at']):
                apply_lease_fields(policy, previous)
            keep_proxy_revocations(policy, previous or {})
            if apply(policy, previous):
                return {'certificate_state': 'source_pending'}
            if policy['doh_host'] and not managed:
                return {'certificate': {
                    'cert_content': (ROOT / 'fullchain.pem').read_text(),
                    'key_content': (ROOT / 'privkey.pem').read_text(),
                }}
        elif action == 'refresh_access':
            if not previous or policy['access_issued_at'] <= previous.get('access_issued_at', 0):
                return {'refreshed': False}
            refreshed = previous.copy()
            apply_lease_fields(refreshed, policy)
            keep_proxy_revocations(refreshed, previous)
            validate_gaming_policy(refreshed)
            validate(refreshed)
            validate_proxy_policy(refreshed)
            persist_policy(refreshed, ROOT.stat().st_gid, previous)
            if ('dns_lease' in refreshed and previous.get('helper_hash') ==
                    hashlib.sha256(Path(__file__).read_bytes()).hexdigest()):
                result = {'refreshed': True, 'ordinary_until': refreshed['dns_lease']['until']}
                if report := binding_report(previous):
                    result['doh_network_binding'] = 1
                    # Only the private refresh RPC receives the opaque activity map.
                    if isinstance(report.get('activity'), dict):
                        result['activity'] = {'at': report['updated_at'], 'seen': report['activity']}
                    if previous.get('profile_doh_443') and isinstance(report.get('profile_443'), dict):
                        result['profile_443'] = report['profile_443'] | {'checked_at': report['updated_at']}
                    if previous.get('primary_dns_address'):
                        addresses = [previous[key] for key in ('primary_dns_address', 'secondary_dns_address') if previous.get(key)]
                        fronts = report.get('ingress_listeners')
                        has_doh = isinstance(fronts, dict) and any(isinstance(entry := fronts.get(ip), dict)
                                                                  and entry.get('doh') is True for ip in addresses)
                        result['ingress_addresses'] = addresses if len(addresses) == 1 or has_doh else []
                return result
            return {'refreshed': True}
        elif action == 'check_relay':
            import dns.message
            import dns.rcode

            if not previous or not previous.get('relay_upstream'):
                raise ValueError('relay_missing')
            if spec := previous.get('resolver'):
                reply = asyncio.run(check_smart_relay(spec, previous['relay_upstream']))
            else:
                query = dns.message.make_query('example.com.', 'A')
                pilot = (previous.get('pilot') or {}).get('route') == 'relay'
                reply = asyncio.run(relay_query(query, previous['relay_upstream'], ssl.create_default_context(),
                    timeout=12, pilot=pilot))
            if reply.rcode() != dns.rcode.NOERROR or not reply.answer:
                raise ValueError('relay_dns_upstream')
        elif action in ('stop', 'remove'):
            if previous:
                try:
                    if action == 'stop' and ('dns_lease' in previous or (ROOT / smart_lease.SEAL).exists()):
                        smart_lease.suspend(POLICY, previous['owner'], policy.get('access_issued_at', 0), write, ROOT.stat().st_gid)
                finally:
                    run('systemctl', 'disable', '--now', UNIT)
                if action == 'remove':
                    UNIT_FILE.unlink(missing_ok=True)
                    run('systemctl', 'daemon-reload')
                    shutil.rmtree(ROOT)
        else:
            raise ValueError('Unknown Smart DNS operation.')


class AccessPolicy:
    def __init__(self, path, *, state_dir=None, clock=None):
        self.path = path
        self.seal_path = path.parent / smart_lease.SEAL
        self.guard_path = (state_dir or path.parent) / smart_lease.GUARD
        self.clock = clock
        self.signature = self.raw = self.data = self.ordinary = None
        self.receipt_error = None
        self.ips, self.tokens, self.domains, self.grants = {}, {}, {}, {}

    def load(self, data):
        self.receipt_error = None
        if 'dns_lease' in data or self.clock or self.seal_path.exists() or self.guard_path.exists() or (self.path.parent / smart_lease.KEY).exists():
            try:
                stamp = smart_lease.stamp_for(data, self.path)
                if not self.clock:
                    self.clock = smart_lease.LeaseClock(self.guard_path)
                self.clock.attach(stamp)
            except (OSError, ValueError, KeyError, TypeError):
                self.receipt_error = 'receipt_invalid'
                if self.raw is not None:
                    return
        # Authenticate the original receipt before expanding the versioned wire
        # field for the existing diagnostic and Gaming selectors.
        if any('bound_token_hash' in row for row in data['access']):
            data = dict(data, access=[dict(row, token_hash=row['bound_token_hash']) if 'bound_token_hash' in row else row
                                      for row in data['access']])
        self.ips = {}
        self.activity_keys = {}
        # A secret selects one registration. Another subscriber's authorized address
        # and a copied token must never combine into a grant.
        self.tokens = {}
        for row in data['access']:
            if row['ip']:
                ip = str(ipaddress.ip_address(row['ip']))
                if ip != row['ip']:
                    row = dict(row, ip=ip)
                self.ips[ip] = max(self.ips.get(ip, 0), row['expires'])
                key = row.get('activity_key')
                self.activity_keys[ip] = (key if ip not in self.activity_keys and isinstance(key, str)
                                          and re.fullmatch('[a-f0-9]{24}', key) else None)
            digest = row['token_hash']
            if digest:
                self.tokens[digest] = None if digest in self.tokens else row
        self.grants = {}
        if data.get('gaming_service') or data.get('qa_only') or data.get('tls_proxy'):
            for row in data['access']:
                if row['ip']:
                    self.grants[row['ip']] = None if row['ip'] in self.grants else row
        self.domains = {row['domain']: row['address'] for row in data['config']['domains']}
        self.raw = data
        self.ordinary = data.copy()
        self.ordinary.update(access=[], valid_until=0, gaming_exit_grants={})
        for key in ('gaming_proxy', 'tls_proxy', 'qa_guard', 'qa_target', 'registration_key', 'pilot'):
            self.ordinary.pop(key, None)

    def read(self):
        signature = None
        try:
            stat = self.path.stat()
            try:
                seal = self.seal_path.stat()
                sealed = (seal.st_ino, seal.st_mtime_ns)
            except FileNotFoundError:
                sealed = None
            signature = (stat.st_ino, stat.st_mtime_ns, sealed)
            if signature != self.signature:
                self.load(json.loads(self.path.read_bytes()))
                self.signature = signature
        except (OSError, ValueError, TypeError, KeyError):
            if self.raw is None:
                raise  # No authenticated listener configuration exists in this process.
            self.receipt_error = 'receipt_invalid'
            self.signature = signature
        self.now = None
        if not self.receipt_error:
            self.now = self.clock.now(self.raw['dns_lease']['until']) if self.clock else time.time()
        self.data = self.raw if self.now is not None and self.now < self.raw['valid_until'] else self.ordinary
        return self.data

    def ordinary_remaining(self):
        if self.now is None:
            return 0
        return max(0, self.raw.get('dns_lease', {}).get('until', self.raw['valid_until']) - self.now)

    def status(self):
        self.read()
        revision = self.raw.get('access_issued_at', 0)
        remaining = self.ordinary_remaining()
        state = self.receipt_error
        if not state and self.clock and self.now is None:
            state = self.clock.reason or 'clock_untrusted'
        if not state:
            state = ('renewed' if self.data is self.raw else 'ordinary_only' if remaining else 'expired')
        accepted = self.clock.stamp['wall'] if self.clock and self.clock.stamp and not self.receipt_error else None
        return {'state': state, 'last_issued_at': revision // 1_000_000, 'last_accepted_at': int(accepted) if accepted else None,
                'revision': revision,
                'ordinary_until': self.raw.get('dns_lease', {}).get('until', self.raw['valid_until']),
                'renewal_overdue': bool(revision and time.time() - revision // 1_000_000 > 90),
                'ordinary_seconds_remaining': int(remaining), 'short_seconds_remaining':
                max(0, int(self.raw['valid_until'] - self.now)) if self.now is not None else 0}

    def activity_key(self, address, token):
        # Called only after authorization. A token can disambiguate a shared source.
        if token is None:
            return self.activity_keys.get(address)
        row = self.tokens.get(hashlib.sha256(token.encode()).hexdigest())
        key = row.get('activity_key') if row else None
        if isinstance(key, str) and re.fullmatch('[a-f0-9]{24}', key):
            return key

    def allows(self, address, token):
        self.read()
        if not self.ordinary_remaining():
            return False
        if token is not None:
            if not TOKEN.fullmatch(token):
                return False
            digest = hashlib.sha256(token.encode()).hexdigest()
            grant = self.tokens.get(digest)
            return bool(address and grant and grant['ip'] == address and grant['expires'] > self.now)
        return self.ips.get(address, 0) > self.now

    def allows_relay(self, token, *, pilot=False):
        data = self.read()
        if (not token or not TOKEN.fullmatch(token) or not self.ordinary_remaining()
                or (pilot and data is self.ordinary)):
            return False
        return hmac.compare_digest(hashlib.sha256(token.encode()).hexdigest(), data.get('relay_token_hash', ''))

    def grant(self, source):
        from smart_discovery import verified
        policy = self.read()
        grant = self.grants.get(source)
        now = time.time()
        return grant if policy['valid_until'] > now and verified(grant, now) else None


def proxy_access(policy, plan, source, network, token=None):
    now = time.time()
    if (plan.get('source') != source or policy['valid_until'] <= now or plan['until'] <= now
            or network(source) != plan['asn']):
        return False
    grants = [entry for entry in policy['access'] if entry['ip'] == source and entry['expires'] > now]
    if {entry.get('subject') for entry in grants} != {plan['subject']}:
        return False
    from smart_discovery import verified
    if (len(grants) != 1 or not verified(grants[0], now)
            or (plan.get('generation') and grants[0]['generation'] != plan['generation'])):
        return False
    return not token or grants[0].get('token_hash') == hashlib.sha256(token.encode()).hexdigest()


def eligible_proxy_answer(query, result):
    import dns.flags
    import dns.rcode
    import dns.rdatatype

    return (query.question[0].rdtype == dns.rdatatype.A and not query.flags & (dns.flags.CD | dns.flags.AD)
            and not query.ednsflags & dns.flags.DO and result.rcode() == dns.rcode.NOERROR)


def rewrite_proxy_answer(query, result, address, until, ttl):
    import dns.flags
    import dns.rrset
    from smart_proxy import DNS_TTL

    ttl = int(min(DNS_TTL, ttl, until - time.time()))
    if ttl <= 0:
        return False
    result.answer = [dns.rrset.from_text(query.question[0].name, ttl, 'IN', 'A', address)]
    result.authority = []
    result.additional = []
    result.flags &= ~dns.flags.AD
    return True


def current_proxy_targets(query, result):
    from dns.rdatatype import A
    from smart_proxy import ipv4

    if not eligible_proxy_answer(query, result) or len(result.answer) != 1:
        return None
    record = result.answer[0]
    if record.rdtype != A or record.name != query.question[0].name:
        return None
    try:
        return {ipv4(item.address) for item in record}, record.ttl
    except ValueError:
        return None


def issue_answer(query, result, source, gateway, plan, listen):
    gateway.permits.pop(source, None)
    observed = current_proxy_targets(query, result)
    if not observed:
        return False
    targets, ttl = observed
    expires = gateway.issue(source, plan, targets, ttl)
    return bool(expires and rewrite_proxy_answer(query, result, listen, expires, ttl))


def pilot_answer(query, result, policy, source, token, gateway, network, listen):
    plan = policy.get('tls_proxy')
    if (not plan or plan.get('source') != source or query.question[0].rdtype != 1
            or query.question[0].name.to_text(omit_final_dot=True).lower() != plan['domain']):
        return False
    if not gateway.ready(plan) or not proxy_access(policy, plan, source, network, token):
        gateway.permits.pop(source, None)
        return False
    return issue_answer(query, result, source, gateway, plan, listen)


def gaming_answer(query, result, name, source, token, gaming, listen):
    if query.question[0].rdtype != 1:
        return False
    match = gaming.route(source, name, token)
    if not match:
        return False
    route, plan = match
    issued = issue_answer(query, result, source, route, plan, listen)
    route.dns_target_changed = not issued
    return issued


def profile_check(challenge, token, payload, policy):
    # This private readiness transaction can only answer one fixed TXT question.
    # Its request and reply MACs are distinct from each other and from every grant.
    if not re.fullmatch(r'[0-9]{10}\.[0-9a-f]{32}', challenge):
        return None
    key = policy.get('registration_key')
    stamp, nonce = challenge.split('.')
    if not key or policy['valid_until'] <= time.time() or abs(time.time() - int(stamp)) > 30:
        return None
    scope = ('doh443-v1|' + policy['doh_host'] + '|' + challenge).encode('ascii')
    secret = key.encode('ascii')
    if not hmac.compare_digest(token, hmac.digest(secret, b'request|' + scope, 'sha256').hex()):
        return None
    ident = int(nonce[:4], 16)
    question = b'\x07profile\x07invalid\x00\x00\x10\x00\x01'
    if payload != struct.pack('!6H', ident, 0, 1, 0, 0, 0) + question:
        return None
    proof = hmac.digest(secret, b'answer|' + scope, 'sha256').hex().encode('ascii')
    return (struct.pack('!6H', ident, 0x8000, 1, 1, 0, 0) + question +
            struct.pack('!3HIHB', 0xc00c, 16, 1, 0, len(proof) + 1, len(proof)) + proof)


def registration_proof(host, source, policy):
    match = REGISTRATION_NAME.fullmatch(host)
    key = policy.get('registration_key')
    now = int(time.time())
    if not match or not key or policy['valid_until'] <= now:
        return None
    expires, account, signature = match.groups()
    if not now <= int(expires) <= now + REGISTRATION_LIFETIME:
        return None
    expected = hmac.new(key.encode(), f'query:{expires}:{account}'.encode(), 'sha256').hexdigest()[:32]
    if not hmac.compare_digest(expected, signature):
        return None
    address = public_ip(source)
    proof = hmac.new(key.encode(), f'proof:{expires}:{account}:{address}'.encode(), 'sha256').hexdigest()
    return f'sbip1:{expires}:{address}:{proof}'


async def check_smart_relay(spec, peer):
    import dns.message
    from smart_relay import RelayPool
    from smart_resolver import InvalidResponse, TransportFailure

    pool = RelayPool(peer, ssl.create_default_context())
    try:
        return await pool.request(spec['catalog'][0]['id'], dns.message.make_query(spec['probe_name'], 'A', use_edns=0))
    except (InvalidResponse, TransportFailure) as error:
        detail = {'foreign_upstream_transport': 'relay_dns_upstream', 'relay_transport': 'relay_tcp',
                  'relay_request_refused': 'relay_http_403', 'relay_tls_certificate': 'relay_tls_certificate'}
        raise ValueError(detail.get(str(error), 'relay_http')) from error
    finally:
        pool.close()


async def relay_query(query, upstream, tls, timeout=4, *, pilot=False):
    import dns.message

    packet = query.to_wire()
    stage = 'tcp'
    writer = None
    connection = socket.socket(socket.AF_INET6 if ':' in upstream['address'] else socket.AF_INET, socket.SOCK_STREAM)
    connection.setblocking(False)

    async def exchange():
        nonlocal stage, writer
        await asyncio.get_running_loop().sock_connect(connection, (upstream['address'], upstream['port']))
        stage = 'tls'
        reader, writer = await asyncio.open_connection(sock=connection, ssl=tls,
            server_hostname=upstream['hostname'], limit=8192)
        stage = 'http'
        endpoint = 'relay-dns' if pilot else 'dns-query'
        request = (
            f'POST /{endpoint}/{upstream["token"]} HTTP/1.1\r\nHost: {upstream["hostname"]}\r\n'
            'Content-Type: application/dns-message\r\nConnection: close\r\n'
            f'Content-Length: {len(packet)}\r\n\r\n'
        ).encode('ascii')
        writer.write(request + packet)
        await writer.drain()
        lines = (await reader.readuntil(b'\r\n\r\n')).decode('ascii').split('\r\n')
        if lines[0].startswith('HTTP/1.1 403 '):
            raise ValueError('relay_http_403')
        if not lines[0].startswith('HTTP/1.1 200 '):
            raise ValueError('relay_http')
        headers = dict((key.lower(), value.strip()) for key, value in
                       (line.split(':', 1) for line in lines[1:] if line))
        length = int(headers.get('content-length', '0'))
        if (not 12 <= length <= 65535 or 'transfer-encoding' in headers
                or headers.get('content-type') != 'application/dns-message'):
            raise ValueError('relay_http')
        response = dns.message.from_wire(await reader.readexactly(length))
        if not query.is_response(response):
            raise ValueError('relay_http')
        return response
    try:
        return await asyncio.wait_for(exchange(), timeout)
    except ssl.SSLCertVerificationError as error:
        raise ValueError('relay_tls_certificate') from error
    except (OSError, asyncio.TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError, dns.exception.DNSException) as error:
        raise ValueError('relay_' + stage) from error
    except ValueError as error:
        if str(error) == 'relay_http_403':
            raise
        raise ValueError('relay_' + stage) from error
    finally:
        if writer is not None:
            writer.close()
        else:
            connection.close()


def request_ecs(query):
    from dns.edns import ECSOption
    from dns.exception import FormError

    options = [option for option in query.options if isinstance(option, ECSOption)]
    if len(options) > 1 or (options and options[0].scopelen):
        raise FormError('Invalid ECS query option.')
    return options[0] if options else None


def upstream_ecs(option, source, pilot, relay):
    from dns.edns import ECSOption
    from dns.exception import FormError

    if relay:
        if option is None or not option.srclen:
            return option
        if relay != 'pilot':
            return None
        address = ipaddress.ip_address(option.address)
        try:
            public_ip(option.address)
            network = ipaddress.ip_network((address, option.srclen), strict=True)
        except ValueError as error:
            raise FormError('Invalid relay ECS prefix.') from error
        if option.srclen > ECS_LIMIT[address.version]:
            raise FormError('Unsupported relay ECS prefix length.')
        if pilot['ecs']:
            return option
        return ECSOption(str(ipaddress.ip_network((network.network_address, 0), strict=False).network_address), 0)

    address = ipaddress.ip_address(source)
    empty_prefix = str(ipaddress.ip_network((address, 0), strict=False).network_address)
    if option is not None and option.srclen == 0:
        return ECSOption(empty_prefix, 0)
    if not pilot or pilot['route'] == 'origin':
        return None
    if not pilot['ecs']:
        return ECSOption(empty_prefix, 0)
    try:
        address = ipaddress.ip_address(public_ip(source))
    except ValueError:
        return ECSOption(empty_prefix, 0)
    length = min(ECS_LIMIT[address.version], option.srclen) if option else ECS_LIMIT[address.version]
    network = ipaddress.ip_network((address, length), strict=False)
    return ECSOption(str(network.network_address), length)


def response_ecs(response, expected):
    from dns.edns import ECSOption

    if expected is None:
        return ()
    options = [option for option in response.options if isinstance(option, ECSOption)]
    if len(options) == 1:
        option = options[0]
        if (option.family, option.srclen, option.addrdata) == (expected.family, expected.srclen, expected.addrdata):
            return (option,)
    return ()


def proxy_bindings(primary, secondary, local_ipv4):
    if not primary or ':' in primary:
        return {}
    result = {address: address for address in (primary, secondary) if address in local_ipv4}
    # A legacy single-address installation may use 1:1 NAT. Never infer an alias
    # from a second interface or a different public address.
    if not result and not secondary and len(local_ipv4) == 1:
        local = next(iter(local_ipv4))
        if ipaddress.IPv4Address(local).is_private:
            result[local] = primary
    return result


async def serve(policy_path=POLICY, dns_port=53, binds=None, *, pilot_port=443):
    import dns.asyncquery
    import dns.flags
    import dns.message
    import dns.name
    import dns.opcode
    import dns.rcode
    import dns.rdataclass
    import dns.rdatatype
    import dns.rrset
    from smart_networks import Networks
    from smart_discovery import Discovery, force_direct, query_variant
    from smart_policy import IDS
    from smart_relay import PATH as SMART_RELAY_PATH, REQUESTS_PER_CONNECTION, SERVER_IDLE_SECONDS, RelayPool
    from smart_resolver import InvalidResponse, SmartResolver, TransportFailure, ede_codes
    from smart_proxy import PATH as TLS_PROXY_PATH, Proxy, Quota, Relay
    from tls_listener import TlsListener

    access = AccessPolicy(policy_path, state_dir=Path(os.environ.get('STATE_DIRECTORY') or policy_path.parent))
    boot = access.read()
    # One entry per active grant. Never write per query or include domains/IPs.
    recent = {}
    runtime_binding = binding_identity(boot, hashlib.sha256(Path(__file__).read_bytes()).hexdigest())
    relay_tls = ssl.create_default_context() if boot.get('relay_upstream') else None
    inflight = 0
    max_inflight = 256
    exchanges = set()
    resolver = None
    resolver_policy = None
    previous_data = None
    pool = None
    state_dir = os.environ.get('STATE_DIRECTORY')
    runtime_dir = os.environ.get('RUNTIME_DIRECTORY')
    networks = Networks(Path(state_dir or policy_path.parent) / 'asn.sqlite3')
    discovery = Discovery(policy_path.parent / 'diagnostic.json', runtime_dir) if runtime_dir else None
    def lookup(source):
        match = networks.lookup(source)
        return match[0] if match else None

    def observe_proxy(source, domain):
        if discovery:
            try:
                discovery.confirmed_proxy(access.read(), source, domain)
            except (OSError, KeyError, ValueError, TypeError):
                pass

    gateway = Proxy(access.read, Quota(Path(state_dir or policy_path.parent) / 'tls-pilot-quota.json'),
                    context=relay_tls, relay=Relay(relay_tls), grant=access.grant,
                    observe=observe_proxy if discovery else None,
                    authorize=lambda plan, source: proxy_access(access.read(), plan, source, lookup))
    gaming = None
    if boot.get('gaming_service') or boot.get('qa_only'):
        from smart_gaming import Gaming

        gaming = Gaming(access.read, access.grant, lookup, Path(state_dir or policy_path.parent), relay_tls,
                        observe=observe_proxy if discovery else None,
                        usage_owner=boot.get('owner') if not boot.get('relay_token_hash') else None)

    # Socket destination -> public address, published only after a successful bind.
    advertised = {}
    configured_bindings = {}
    def select_tls(source, domain, local):
        if local not in advertised:
            return None
        if gateway.select(source) == domain:
            return gateway.forward
        if gaming and (selected := gaming.callback(source, domain)):
            return selected
        return None

    def eligible_tls(source, local):
        return local in advertised and bool((gaming and gaming.enabled_for(source)) or gateway.select(source))

    def resolver_for(data):
        nonlocal resolver, resolver_policy, previous_data, pool
        if data is previous_data:
            return resolver
        previous_data = data
        spec = data.get('resolver')
        settings = (spec, data.get('relay_upstream'))
        if settings == resolver_policy:
            return resolver
        resolver_policy = settings
        if pool:
            pool.close()
        pool = RelayPool(settings[1], relay_tls) if spec and settings[1] and relay_tls else None
        active_pool = pool

        async def exchange(candidate, query, address):
            if candidate.route == 'remote':
                return await active_pool.request(candidate.resolver, query)
            response, _ = await asyncio.wait_for(dns.asyncquery.udp_with_fallback(query, address, port=53,
                timeout=1.35), 1.6)
            return response

        def make_ecs(option, source, enabled, trusted):
            if trusted:
                return upstream_ecs(option, source, {'ecs': True}, 'pilot')
            return upstream_ecs(option, source, {'route': 'local', 'ecs': enabled}, None)

        scoped = None
        if spec and (scope_key := spec.get('network_key')) and data.get('gaming_service'):
            from smart_gaming import network_scope

            scoped = lambda source: network_scope(source, scope_key)
        resolver = SmartResolver(spec, exchange, lookup, make_ecs, remote=pool is not None, scope=scoped) if spec else None
        return resolver

    async def maintenance():
        while True:
            await asyncio.sleep(MAINTENANCE_SECONDS)
            try:
                data = access.read()
                current = resolver_for(data)
                if pool:
                    pool.prune()
                if discovery:
                    discovery.prune()
                management = access.status()
                if current and management['ordinary_seconds_remaining']:
                    await current.probe()
                if runtime_dir:
                    asn = networks.status()
                    proxy = data.get('tls_proxy')
                    summary = (current.stats() if current else {}) | {'updated_at': int(time.time()), 'management': management, 'network_binding': runtime_binding,
                        'access_seconds_remaining': management['short_seconds_remaining'],
                        'access_warning': management['short_seconds_remaining'] < 75, 'resources': process_resources(),
                        'tls_proxy': {'revision': proxy['revision'], 'ready': gateway.ready(proxy)} if proxy else None,
                        'relay': pool.stats() if pool else None, 'asn_snapshot': asn['state'] == 'ready', 'asn': asn}
                    if profile:
                        summary['profile_443'] = {'host': boot['doh_host'], 'addresses': list(profile_ready),
                                                  'errors': dict(failures)}
                    summary['https_listeners'] = list(https_status)
                    if ingress_ips:
                        dns_addresses = {configured_bindings.get(bind, bind) for bind in dns_ready}
                        summary['ingress_listeners'] = {ip: {'dns': ip in dns_addresses, 'doh': ip in doh_ready,
                                                            'gaming': ip in advertised.values()} for ip in ingress_ips}
                    publish_summary(summary, recent, access.raw['access'])
            except (OSError, ValueError):
                continue

    def wire(result, query, udp):
        max_size = min(DNS_UDP_LIMIT, max(DNS_UDP_DEFAULT, query.payload)) if udp else 65535
        try:
            return result.to_wire(max_size=max_size)
        except dns.exception.TooBig:
            result.answer = []
            result.authority = []
            result.additional = []
            if udp:
                result.flags |= dns.flags.TC
            else:
                result.set_rcode(dns.rcode.SERVFAIL)
            return result.to_wire(max_size=max_size)

    def client_reply(result, query, udp, key):
        payload = wire(result, query, udp)
        if key and result.rcode() == dns.rcode.NOERROR and not result.flags & dns.flags.TC:
            recent[key] = int(time.time())
        return payload

    def response_for(query, recursion_available=True):
        result = dns.message.make_response(query, recursion_available=recursion_available, our_payload=DNS_UDP_LIMIT)
        result.flags |= query.flags & dns.flags.CD
        if query.edns >= 0:
            result.use_edns(0, query.ednsflags & dns.flags.DO, DNS_UDP_LIMIT)
        return result

    async def answer(payload, source, token=None, udp=False, relay=None, relay_resolver=None, *, local=None):
        nonlocal inflight
        if len(payload) < 12 or inflight >= max_inflight:
            return None
        inflight += 1
        try:
            # IPv4 peername is already a canonical numeric kernel address.
            if ':' in source:
                peer_ip = ipaddress.ip_address(source)
                source = str(peer_ip.ipv4_mapped or peer_ip)
            allowed = access.allows_relay(token, pilot=relay == 'pilot') if relay else access.allows(source, token)
            policy = access.data
            if relay == 'pilot' and (policy.get('pilot') or {}).get('route') != 'origin':
                return None
            if relay == 'smart' and (not allowed or not policy.get('resolver') or relay_resolver not in {
                    row['id'] for row in policy['resolver']['catalog']}):
                return None
            if policy.get('resolver') and relay in ('pilot', 'legacy'):
                return None
            try:
                query = dns.message.from_wire(payload, ignore_trailing=False)
            except dns.exception.DNSException:
                ident, flags = struct.unpack_from('!HH', payload)
                if not allowed or flags & dns.flags.QR:
                    return None
                header = dns.message.Message(ident)
                header.flags = dns.flags.QR | (flags & (dns.flags.RD | dns.flags.CD))
                header.set_opcode(dns.opcode.from_flags(flags))
                header.set_rcode(dns.rcode.FORMERR)
                return header.to_wire()
            if query.flags & dns.flags.QR:
                return None
            if len(query.question) != 1:
                if not allowed:
                    return None
                result = response_for(query)
                result.question.clear()
                result.set_rcode(dns.rcode.FORMERR)
                return wire(result, query, udp)
            question = query.question[0]
            host = question.name.to_text(omit_final_dot=True).lower()
            if host.endswith('.speedbox-ip.invalid'):
                if (token is not None or (dual and local not in ingress_ips) or query.opcode() != dns.opcode.QUERY
                        or question.rdclass != dns.rdataclass.IN or question.rdtype != dns.rdatatype.TXT):
                    return None
                proof = registration_proof(host, source, policy)
                if not proof:
                    return None
                result = response_for(query, recursion_available=False)
                if query.edns > 0:
                    result.set_rcode(dns.rcode.BADVERS)
                else:
                    result.answer.append(dns.rrset.from_text(question.name, 0, 'IN', 'TXT', f'"{proof}"'))
                return wire(result, query, udp)
            if not allowed:
                return None
            result = response_for(query)
            if query.edns > 0:
                result.set_rcode(dns.rcode.BADVERS)
                return wire(result, query, udp)
            if (query.opcode() != dns.opcode.QUERY or question.rdclass != dns.rdataclass.IN
                    or question.rdtype in (dns.rdatatype.AXFR, dns.rdatatype.IXFR, dns.rdatatype.ANY)):
                result.set_rcode(dns.rcode.REFUSED)
                return wire(result, query, udp)
            activity = access.activity_key(source, token) if runtime_dir and not relay else None
            route = access.domains.get(host)
            if route and question.rdtype in (dns.rdatatype.A, dns.rdatatype.AAAA, dns.rdatatype.HTTPS, dns.rdatatype.SVCB):
                if question.rdtype == dns.rdatatype.A:
                    result.answer.append(dns.rrset.from_text(question.name, 30, 'IN', 'A', route))
                return client_reply(result, query, udp, activity)

            pilot = policy.get('pilot')
            capture = None
            trace = None
            reply = None
            rewritten = False
            if discovery and not relay and policy.get('resolver'):
                try:
                    capture = discovery.select(policy, source, token)
                except (OSError, ValueError, KeyError, TypeError):
                    pass
                if capture:
                    trace = {}
                    capture_start = time.monotonic()
            try:
                incoming_ecs = request_ecs(query)
                current = resolver_for(policy)
                if current:
                    reply, outgoing_ecs = await current.resolve(query, incoming_ecs, source, relay_resolver=relay_resolver,
                                                               variant=query_variant(capture, question) if capture else None, trace=trace)
                else:
                    outgoing_ecs = upstream_ecs(incoming_ecs, source, pilot, relay)
                    upstream_question = dns.message.make_query(question.name, question.rdtype, question.rdclass,
                        use_edns=0, want_dnssec=bool(query.ednsflags & dns.flags.DO), payload=DNS_UDP_LIMIT,
                        options=[outgoing_ecs] if outgoing_ecs else None)
                    upstream_question.flags = query.flags & (dns.flags.RD | dns.flags.CD)
                    config = policy['config']
                    upstream = policy.get('relay_upstream')
                    if upstream and (not pilot or pilot['route'] != 'local'):
                        if relay_tls is None:
                            raise ValueError('Smart DNS relay TLS context is not ready.')
                        reply = await relay_query(upstream_question, upstream, relay_tls, pilot=bool(pilot))
                    else:
                        try:
                            reply, _ = await dns.asyncquery.udp_with_fallback(upstream_question, config['upstream'],
                                port=config['upstream_port'], timeout=3)
                        except dns.exception.FormError as error:
                            raise InvalidResponse('Malformed upstream response.') from error
                    if not upstream_question.is_response(reply) or reply.flags & dns.flags.TC or reply.rcode() >= 16:
                        raise InvalidResponse('Unusable DNS response.')
            except dns.exception.FormError:
                # Only a locally detected malformed question is sent as FORMERR.
                result.set_rcode(dns.rcode.FORMERR)
            except TransportFailure:
                if relay == 'smart':
                    raise
                result.set_rcode(dns.rcode.SERVFAIL)
            except (InvalidResponse, dns.exception.DNSException, OSError, ValueError,
                    asyncio.IncompleteReadError, asyncio.LimitOverrunError):
                result.set_rcode(dns.rcode.SERVFAIL)
            else:
                result.set_rcode(reply.rcode())
                # Each device owns its envelope and mutable RRsets. RDATA is immutable.
                if current is None:
                    from smart_resolver import independent_reply
                    reply = independent_reply(reply)
                result.answer, result.authority, result.additional = reply.answer, reply.authority, reply.additional
                # Never assert local validation from an upstream AD bit.
                options = response_ecs(reply, incoming_ecs) if incoming_ecs is not None and incoming_ecs == outgoing_ecs else ()
                if relay == 'smart' and query.edns >= 0:
                    # Only relay the numeric reason over the authenticated internal hop.
                    options += tuple(dns.edns.GenericOption(15, code.to_bytes(2, 'big')) for code in sorted(ede_codes(reply))[:4])
                if relay in ('smart', 'pilot') and options:
                    result.use_edns(0, query.ednsflags & dns.flags.DO, DNS_UDP_LIMIT,
                        options=options)
                if (not relay and gaming and gaming.capacity.streams and question.rdtype == dns.rdatatype.A
                        and host in gaming.names):
                    gaming.observe_sessions(source, host, current_proxy_targets(query, result))
                if not relay and (policy.get('gaming_proxy') or policy.get('tls_proxy')) and (listen := advertised.get(local)) and not force_direct(capture, question):
                    try:
                        if policy.get('tls_proxy'):
                            rewritten = pilot_answer(query, result, access.read(), source, token, gateway, lookup, listen)
                        if not rewritten and gateway.select(source) != host:
                            rewritten = bool(gaming and gaming_answer(query, result, host, source, token, gaming, listen))
                    except (ValueError, KeyError, OSError, dns.exception.DNSException):
                        pass  # The gateway is optional. DNS continues with the ordinary answer.
                    if rewritten and trace is not None:
                        trace['proxy'] = True
            if not relay and not rewritten and question.rdtype == dns.rdatatype.A:
                pilot_match = (policy.get('tls_proxy') or {}).get('domain') == host
                if (gaming and host in gaming.names) or pilot_match:
                    # A temporarily unavailable front cannot mint a grant or extend a
                    # sibling's grant. A changed DNS answer can still narrow or revoke it.
                    observed = None
                    if local in configured_bindings and local not in advertised and not force_direct(capture, question):
                        observed = current_proxy_targets(query, result)
                    if gaming:
                        gaming.restrict_permits(source, host, observed)
                    if pilot_match:
                        gateway.restrict_permit(source, observed)
            if 'dns_lease' in policy:
                permitted = access.allows_relay(token, pilot=relay == 'pilot') if relay else access.allows(source, token)
                if not permitted or (rewritten and access.data is not policy):
                    return None
            if capture and trace is not None:
                try:
                    if discovery.select(access.read(), source, token) != capture:
                        return wire(result, query, udp)
                    discovery.record(capture, query, result if rewritten else reply if result.rcode() == dns.rcode.NOERROR else None,
                                     trace, result.rcode(), trace.get('asn'), (time.monotonic() - capture_start) * 1000)
                except (OSError, ValueError, KeyError, TypeError, dns.exception.DNSException):
                    pass
            # Keep the original registration key across awaits. A response begun
            # before an IP handoff must never credit the next subscriber.
            return client_reply(result, query, udp, activity)
        except (dns.exception.DNSException, OSError, ValueError):
            return None
        finally:
            inflight -= 1

    class Datagram(asyncio.DatagramProtocol):
        def connection_made(self, transport):
            self.transport = transport
            self.local = transport.get_extra_info('sockname')[0]

        def datagram_received(self, payload, peer):
            if len(exchanges) >= max_inflight:
                return
            async def exchange():
                result = await answer(payload, peer[0], udp=True, local=self.local)
                if result:
                    self.transport.sendto(result, peer)
            task = asyncio.create_task(exchange())
            exchanges.add(task)
            task.add_done_callback(exchanges.discard)

    open_clients = 0

    async def stream(reader, writer, doh=False):
        nonlocal open_clients
        if open_clients >= max_inflight:
            writer.close()
            return
        open_clients += 1
        try:
            peer = writer.get_extra_info('peername')[0]
            local = writer.get_extra_info('sockname')[0]
            if local.startswith('::ffff:'):
                local = str(ipaddress.IPv6Address(local).ipv4_mapped)
            if doh:
                await http(reader, writer, peer, local)
            else:
                await asyncio.wait_for(plain_stream(reader, writer, peer, local), 8)
        except (OSError, ValueError, asyncio.TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError):
            pass
        finally:
            open_clients -= 1
            writer.close()

    async def plain_stream(reader, writer, peer, local):
        for _ in range(24):
            length = struct.unpack('!H', await reader.readexactly(2))[0]
            response = await answer(await reader.readexactly(length), peer, local=local)
            if response is None:
                return
            writer.write(struct.pack('!H', len(response)) + response)
            await writer.drain()

    async def http(reader, writer, peer, local):
        deadline = asyncio.get_running_loop().time() + 8
        for index in range(REQUESTS_PER_CONNECTION):
            header = await asyncio.wait_for(reader.readuntil(b'\r\n\r\n'), SERVER_IDLE_SECONDS if index else 8)
            lines = header.decode('ascii').split('\r\n')
            method, target, version = lines[0].split(' ')
            path = urlsplit(target).path
            profile_port = profile and writer.get_extra_info('sockname')[1] == pilot_port
            public_only = profile_port and boot['doh_port'] != pilot_port
            if public_only and not path.startswith(('/dns-query/', '/register-ip/')):
                return
            if gaming and path.startswith(gaming.path):
                if not index and method == 'POST' and version == 'HTTP/1.1' and target == path and len(header) <= 2048:
                    await gaming.accept_relay(reader, writer, path.removeprefix(gaming.path), lines)
                return
            if path.startswith(TLS_PROXY_PATH):
                if not index and method == 'POST' and version == 'HTTP/1.1' and target == path and len(header) <= 2048:
                    await gateway.accept_relay(reader, writer, path.removeprefix(TLS_PROXY_PATH), lines)
                return
            if not path.startswith(SMART_RELAY_PATH):
                if not index:
                    await asyncio.wait_for(legacy_http(reader, writer, peer, local, lines, profile_port, public_only), deadline - asyncio.get_running_loop().time())
                return
            keep = await asyncio.wait_for(smart_http(reader, writer, peer, method, path, version, lines,
                index + 1 < REQUESTS_PER_CONNECTION), 4)
            if not keep:
                return

    async def smart_http(reader, writer, peer, method, path, version, lines, can_keep):
        token, _, resolver_id = path.removeprefix(SMART_RELAY_PATH).partition('/')
        pairs = [(key.strip().lower(), value.strip().lower()) for key, value in
                 (line.split(':', 1) for line in lines[1:] if line)]
        fields = dict(pairs)
        size = int(fields.get('content-length', '0'))
        result = None
        status = '403 Forbidden'
        if (method == 'POST' and version == 'HTTP/1.1' and TOKEN.fullmatch(token) and IDS.fullmatch(resolver_id)
                and len(pairs) == len(fields) and 12 <= size <= 65535
                and fields.get('content-type') == 'application/dns-message' and 'transfer-encoding' not in fields
                and access.allows_relay(token)):
            try:
                result = await answer(await reader.readexactly(size), peer, token, relay='smart', relay_resolver=resolver_id)
                if result is not None:
                    status = '200 OK'
            except TransportFailure:
                status = '503 Service Unavailable'
        keep = can_keep and result is not None and fields.get('connection') == 'keep-alive'
        response = result or b''
        connection = 'keep-alive' if keep else 'close'
        writer.write((f'HTTP/1.1 {status}\r\nConnection: {connection}\r\nCache-Control: private, no-store\r\n'
                      f'Content-Type: application/dns-message\r\nContent-Length: {len(response)}\r\n\r\n').encode() + response)
        await writer.drain()
        return keep

    async def legacy_http(reader, writer, peer, local, lines, profile_port, public_only):
        method, target, version = lines[0].split(' ')
        target = urlsplit(target)
        if method == 'GET' and version in ('HTTP/1.0', 'HTTP/1.1') and target.path.startswith('/register-ip/'):
            try:
                proof = (registration_proof(target.path.removeprefix('/register-ip/'), peer, access.read())
                         if not dual or local in ingress_ips else None)
            except ValueError:
                proof = None
            response = proof.encode('ascii') if proof else b''
            status = '200 OK' if proof else '403 Forbidden'
            writer.write((f'HTTP/1.1 {status}\r\nConnection: close\r\nCache-Control: no-store\r\n'
                          'Access-Control-Allow-Origin: *\r\nContent-Type: text/plain; charset=utf-8\r\n'
                          f'Content-Length: {len(response)}\r\n\r\n').encode() + response)
            await writer.drain()
            return
        dedicated_relay = target.path.startswith('/relay-dns/')
        prefix = '/relay-dns/' if dedicated_relay else '/dns-query/'
        token = target.path.removeprefix(prefix)
        headers = dict((key.strip().lower(), value.strip().lower()) for key, value in (line.split(':', 1) for line in lines[1:] if line))
        result = None
        if version in ('HTTP/1.0', 'HTTP/1.1') and target.path == prefix + token and TOKEN.fullmatch(token):
            if method == 'GET' and not dedicated_relay:
                encoded = parse_qs(target.query, max_num_fields=1).get('dns', [''])[0]
                if re.fullmatch(r'[A-Za-z0-9_-]{1,8192}', encoded):
                    payload = base64.urlsafe_b64decode(encoded + '=' * (-len(encoded) % 4))
                    result = await answer(payload, peer, token, local=local)
            elif method == 'POST' and headers.get('content-type') == 'application/dns-message' and not headers.get('transfer-encoding'):
                length = int(headers.get('content-length', '0'))
                if 12 <= length <= 65535:
                    payload = await reader.readexactly(length)
                    if profile_port and not dedicated_relay and 'x-speedbox-profile-check' in headers:
                        result = profile_check(headers['x-speedbox-profile-check'], token, payload, access.read())
                    elif dedicated_relay:
                        result = await answer(payload, peer, token, relay='pilot', local=local)
                    else:
                        relay = 'legacy' if not public_only and access.allows_relay(token) else None
                        result = await answer(payload, peer, token, relay=relay, local=local)
        status = '200 OK' if result is not None else '403 Forbidden'
        response = result or b''
        writer.write((f'HTTP/1.1 {status}\r\nConnection: close\r\nCache-Control: private, no-store\r\n'
                      f'Content-Type: application/dns-message\r\nContent-Length: {len(response)}\r\n\r\n').encode() + response)
        await writer.drain()

    loop = asyncio.get_running_loop()
    datagrams = []
    servers = []
    endpoints = binds if binds is not None else [
        (socket.AF_INET if ipaddress.ip_address(address).version == 4 else socket.AF_INET6, address)
        for address in (boot.get('binds') or listen_addresses())
    ]
    primary = boot.get('primary_dns_address')
    secondary = boot.get('secondary_dns_address')
    dual = bool(primary and secondary)
    ingress_ips = tuple(address for address in (primary, secondary) if address)
    endpoints = dict.fromkeys(endpoints)
    if dual:
        for address in ingress_ips:
            family = socket.AF_INET6 if ':' in address else socket.AF_INET
            endpoints[family, address] = None
    local_ipv4 = {address for family, address in endpoints if family == socket.AF_INET}
    local_targets = {address for _, address in endpoints} | {a for a in (primary, secondary) if a}
    gateway.blocked.update(local_targets)
    if gaming:
        gaming.blocked.update(local_targets)
    unavailable = (errno.EADDRINUSE, errno.EADDRNOTAVAIL, errno.EAFNOSUPPORT, errno.EPROTONOSUPPORT)
    pending_endpoints = []
    dns_ready, doh_ready = set(), set()

    async def open_dns(family, bind):
        datagram = socket.socket(family, socket.SOCK_DGRAM)
        try:
            if family == socket.AF_INET6:
                datagram.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
            datagram.bind((bind, dns_port))
            server = await asyncio.start_server(stream, bind, dns_port, family=family)
            try:
                datagrams.append(await loop.create_datagram_endpoint(Datagram, sock=datagram))
            except BaseException:
                server.close()
                await server.wait_closed()
                raise
            servers.append(server)
            dns_ready.add(bind)
        except BaseException:
            datagram.close()
            raise

    async def start_endpoint(op, family, bind):
        try:
            await op(family, bind)
            return True
        except OSError as error:
            if not dual or error.errno not in unavailable:
                raise
            return False

    async def start_or_retry(op, family, bind):
        if not await start_endpoint(op, family, bind):
            pending_endpoints.append((op, family, bind))

    for family, bind in endpoints:
        if family != socket.AF_INET6 or socket.has_ipv6:
            await start_or_retry(open_dns, family, bind)

    profile = bool(boot.get('profile_doh_443') and boot['doh_host'] and ingress_ips)
    # Old policies can share their configured HTTPS port until the next panel apply.
    legacy_shared = bool('profile_doh_443' not in boot and boot.get('proxy_listener') and not boot.get('relay_token_hash')
                         and boot['doh_host'] and boot['doh_port'] == pilot_port)
    native_shared = legacy_shared or (profile and boot['doh_port'] == pilot_port)
    profile_ready = ()

    tls = tls_signature = None
    next_certificate_check = 0
    doh = (lambda reader, writer: stream(reader, writer, True)) if boot['doh_host'] else None
    # The legacy relay may arrive on a private mapping. Keep wildcard listeners
    # separate by family so a conflict cannot take down their healthy siblings.
    public_pair = dual and not boot.get('relay_token_hash')
    custom_binds = set()
    if doh and not native_shared:
        if public_pair:
            custom_binds.update(ingress_ips)
            custom_binds.add('0.0.0.0' if ':' in primary else '::')
        else:
            custom_binds.update(('0.0.0.0', '::'))
        if not socket.has_ipv6:
            custom_binds = {bind for bind in custom_binds if ':' not in bind}
    custom = {}
    custom_errors = {}
    https_status = []

    async def recover_endpoints():
        while pending_endpoints:
            await asyncio.sleep(PROXY_CHECK_SECONDS)
            for item in pending_endpoints.copy():
                if await start_endpoint(*item):
                    pending_endpoints.remove(item)

    listeners = {}
    accepting = set()
    failures = {}

    async def sync_fronts():
        nonlocal profile_ready, tls, tls_signature, next_certificate_check
        plan = gateway.policy()
        gaming_address = gaming.listen() if gaming else None
        policy_address = gaming_address or (plan or {}).get('listen')
        bindings = proxy_bindings(primary or policy_address, secondary, local_ipv4)
        configured_bindings.clear()
        configured_bindings.update(bindings)
        # Gaming supports configured IPv4 destinations only. Ordinary HTTPS
        # also supports an explicitly assigned IPv6 ingress.
        profile_binds = dict(bindings) if profile else {}
        if profile and ':' in primary:
            profile_binds = {ip: ip for ip in ingress_ips if (socket.AF_INET6, ip) in endpoints}
        target_binds = set(profile_binds)
        if legacy_shared or policy_address:
            target_binds.update(bindings)
        if profile and native_shared:
            # Preserve native HTTPS on the other family and existing local
            # addresses used by direct links or a private tunnel mapping.
            if not dual:
                family = socket.AF_INET6 if ':' in primary else socket.AF_INET
                target_binds.update(address for kind, address in endpoints if kind == family)
                target_binds.add('::1' if family == socket.AF_INET6 else '127.0.0.1')
            if ':' not in primary and socket.has_ipv6:
                target_binds.add('::')
            elif ':' in primary:
                target_binds.add('0.0.0.0')
        if legacy_shared and not dual:
            target_binds = {'0.0.0.0'}
            if socket.has_ipv6:
                target_binds.add('::')
        elif legacy_shared and dual:
            target_binds.update(ingress_ips)
            if socket.has_ipv6 and ':' not in primary:
                target_binds.add('::')
        if boot.get('profile_port_reserved'):
            target_binds.clear()

        if doh and access.read().get('tls_certificate_pending'):
            tls = tls_signature = None
            next_certificate_check = 0
        elif doh and time.monotonic() >= next_certificate_check:
            next_certificate_check = time.monotonic() + PROXY_CHECK_SECONDS
            try:
                cert, key = (policy_path.parent / name for name in ('fullchain.pem', 'privkey.pem'))
                signature = tuple((st.st_ino, st.st_mtime_ns) for st in (cert.stat(), key.stat()))
                if signature != tls_signature:
                    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                    context.minimum_version = ssl.TLSVersion.TLSv1_2
                    context.set_alpn_protocols(['http/1.1'])
                    context.load_cert_chain(cert, key)
                    tls, tls_signature = context, signature
                    for listener, _ in (*custom.values(), *listeners.values()):
                        if listener.doh:
                            listener.tls = tls
            except (OSError, ValueError):
                pass  # Keep the last successfully loaded pair through a partial replacement.

        for sockets, desired, port, errors in ((custom, custom_binds, boot['doh_port'], custom_errors),
                                               (listeners, target_binds, pilot_port, failures)):
            for bind, (listener, task) in tuple(sockets.items()):
                if bind not in desired or task.done() or (listener.doh and tls is None):
                    task.cancel()
                    await asyncio.gather(task, return_exceptions=True)
                    del sockets[bind]
            errors.clear()
            for bind in sorted(desired - sockets.keys()):
                shared = sockets is listeners
                with_https = not shared or native_shared or bind in profile_binds
                if with_https and tls is None:
                    errors[bind] = 'https_certificate_unavailable'
                    continue
                try:
                    listener = TlsListener(bind, port, tls if with_https else None, doh if with_https else None,
                                           eligible_tls if shared else None, select_tls if shared else None, pending=accepting)
                    sockets[bind] = listener, asyncio.create_task(listener.serve_forever())
                except OSError as error:
                    if error.errno == errno.EADDRINUSE:
                        errors[bind] = 'proxy_port_443_in_use' if shared else 'doh_port_in_use'
                    else:
                        errors[bind] = 'proxy_listener_unavailable' if shared else 'doh_listener_unavailable'
        if boot.get('profile_port_reserved'):
            failures.update(dict.fromkeys(ingress_ips, 'profile_port_443_reserved'))

        def listening(sockets, bind):
            return bind in sockets or ('::' if ':' in bind else '0.0.0.0') in sockets

        ready = {bind: ip for bind, ip in bindings.items() if listening(listeners, bind)}
        profile_ready = tuple(ip for ip in ingress_ips if any(
            public == ip and listening(listeners, bind) for bind, public in profile_binds.items()))
        doh_ready.clear()
        for ip in ingress_ips:
            local = next((bind for bind, public in bindings.items() if public == ip), ip)
            if listening(listeners if native_shared else custom, local):
                doh_ready.add(ip)
        https_status[:] = [
            {'address': bind, 'port': port, 'role': role, 'ready': bind in sockets, 'error': errors.get(bind)}
            for sockets, errors, port, role in ((custom, custom_errors, boot['doh_port'], 'doh'),
                                                (listeners, failures, pilot_port, 'shared'))
            for bind in sorted(sockets.keys() | errors.keys())]
        advertised.clear()
        if policy_address and (not primary or primary == policy_address):
            advertised.update(ready)
        gateway.listener = bool(advertised)
        gateway.listener_error = (next(iter(failures.values()), 'proxy_ipv4_bind_unavailable')
                                  if policy_address and not advertised else None)
        if gaming:
            gaming.listener = bool(gaming_address and advertised)
            gaming.listener_error = gateway.listener_error if gaming_address else None
        return plan

    async def proxy_maintenance():
        next_review = next_status = 0
        try:
            while True:
                plan = await sync_fronts()
                try:
                    now = time.monotonic()
                    if gaming:
                        await gaming.maintain()
                    if plan and (gateway.listener or plan['role'] == 'egress') and now >= next_review:
                        next_review = now + PROXY_CHECK_SECONDS
                        await gateway.measure()
                    if runtime_dir and now >= next_status:
                        from smart_proxy import atomic

                        next_status = now + PROXY_CHECK_SECONDS
                        fronts = {'listener_addresses': sorted(advertised.values()), 'listener_errors': failures,
                                  'updated_at': int(time.time())}
                        if plan:
                            atomic(Path(runtime_dir) / 'tls-pilot.json', config_bytes(gateway.status() | fronts))
                        if gaming:
                            if gaming.traffic:
                                await gaming.traffic.flush()
                            atomic(Path(runtime_dir) / 'gaming-tls.json', config_bytes(gaming.status() | fronts))
                except (OSError, ValueError, KeyError, TypeError, asyncio.TimeoutError):
                    pass
                delay = min(1, PROXY_CHECK_SECONDS) if gaming else PROXY_CHECK_SECONDS
                if not boot.get('proxy_listener') and not custom_errors and (not failures or boot.get('profile_port_reserved')):
                    delay = MAINTENANCE_SECONDS
                await asyncio.sleep(delay)
        finally:
            advertised.clear()
            tasks = [task for _, task in (*custom.values(), *listeners.values())]
            for task in tasks:
                task.cancel()
            await asyncio.gather(*tasks, return_exceptions=True)
            if gaming:
                await gaming.close()
    manage_fronts = doh or profile or boot.get('proxy_listener')
    if manage_fronts:
        await sync_fronts()
    if address := os.environ.get('NOTIFY_SOCKET'):
        with socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM) as notification:
            notification.sendto(b'READY=1', '\0' + address[1:] if address.startswith('@') else address)
    background = asyncio.create_task(maintenance()) if runtime_dir or state_dir else None
    proxy_task = asyncio.create_task(proxy_maintenance()) if manage_fronts else None
    recovery = asyncio.create_task(recover_endpoints()) if pending_endpoints else None
    try:
        await asyncio.Future()
    finally:
        for server in servers:
            server.close()
        await asyncio.gather(*(server.wait_closed() for server in servers))
        tasks = [task for task in (background, proxy_task, recovery) if task]
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
        if pool:
            pool.close()
        if discovery:
            discovery.flush()
        networks.close()
        for transport, _ in datagrams:
            transport.close()


if __name__ == '__main__':
    if sys.argv[1:] == ['serve']:
        asyncio.run(serve())
    else:
        try:
            print(json.dumps({'ok': True, **(handle_operation() or {})}))
        except (KeyError, ValueError, OSError, subprocess.SubprocessError) as error:
            # Never serialize input, paths containing credentials, or command stderr.
            message = str(error) if isinstance(error, ValueError) else 'Smart DNS host operation failed.'
            print(json.dumps({'ok': False, 'error': message}))
