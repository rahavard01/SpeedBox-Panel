#!/usr/bin/env python3
"""Provision SpeedBox-owned Outline listeners and collect per-key counters."""

import contextlib
import fcntl
import grp
import hashlib
import http.client
import json
import os
import platform
import re
import resource
import shutil
import socket
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
from pathlib import Path

VERSION = '1.9.2'
ARTIFACTS = {
    'x86_64': '6166cb676334e9f8a3296621d6a29b0e0cce36e4b0a72600b3309b07a21f5b8c',
    'aarch64': '2c1a7b6230263be398c779df4b7fb4e76427c23a0c351b6e67750e7d9a860c26',
}
BASE = Path('/var/lib/speedbox-outline')
BIN = Path('/opt/speedbox-outline') / ('outline-ss-server-' + VERSION)
OLD_ENGINE = BIN.parent / 'speedbox-outline-sb1'
ENGINE = BIN.parent / 'speedbox-outline-sb2'
ENGINE_VERSION = 'sb2'
METRICS_LIMIT = 64 * 1024 * 1024
LINE_LIMIT = 64 * 1024
SOCKET_TARGET = 131072
UNITS = Path('/etc/systemd/system')
GROUP = 'speedbox-outline'
OWNER = re.compile(r'[a-f0-9]{32}', re.ASCII)
KEY = re.compile(r'[A-Za-z0-9_-]{32,80}', re.ASCII)
COUNTER = re.compile(r'^shadowsocks_data_bytes\{([^}]*)\}\s+([0-9]+(?:\.[0-9]+)?(?:e[+-]?\d+)?)$', re.IGNORECASE)
LABEL = re.compile(r'([a-z_]+)="([^"]*)"')


def run(*args, check=True, timeout=20):
    return subprocess.run(args, check=check, timeout=timeout, capture_output=True, text=True)


def atom(path, content, gid=0, mode=0o640):
    fd, file = tempfile.mkstemp(prefix='.write-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(content)
            stream.flush()
            os.fsync(stream.fileno())
        os.chown(file, 0, gid)
        os.chmod(file, mode)
        os.replace(file, path)
    finally:
        Path(file).unlink(missing_ok=True)


def write_json(path, value, gid=0):
    content = json.dumps(value, separators=(',', ':'), sort_keys=True).encode()
    if path.is_file() and path.stat().st_gid == gid and path.read_bytes() == content:
        return
    atom(path, content, gid)


def read_json(path, fallback=None):
    return json.loads(path.read_bytes()) if path.exists() else fallback


def current_policy(policy, now):
    # The old lease remains in force until the first successful v2 publication.
    return policy.get('policy_version') == 2 or policy.get('valid_until', 0) > now


def validate(policy):
    if not OWNER.fullmatch(policy['owner']):
        raise ValueError('Invalid Outline owner.')
    if type(policy['port']) is not int or not 1 <= policy['port'] <= 65535:
        raise ValueError('Invalid Outline port.')
    if policy.get('policy_version') != 2 and (type(policy.get('valid_until')) is not int
            or not 0 < policy['valid_until'] - time.time() <= 240):
        raise ValueError('Invalid Outline policy deadline. Check the host clock.')
    if not isinstance(policy['accounts'], dict):
        raise ValueError('Missing Outline account mapping.')
    seen = set()
    for key in policy['keys']:
        if (not KEY.fullmatch(key['id']) or not KEY.fullmatch(key['secret']) or key['id'] in seen
                or not re.fullmatch(r'[1-9][0-9]{0,19}', key['account'])
                or policy['accounts'].get(key['id']) != key['account']):
            raise ValueError('Invalid Outline key policy.')
        if type(key['expires']) is not int or type(key['budget']) is not int or key['budget'] < 0:
            raise ValueError('Invalid Outline key limit.')
        seen.add(key['id'])


def listen_config(port, keys):
    return {'services': [{
        'listeners': [{'type': protocol, 'address': f'[::]:{port}'} for protocol in ('tcp', 'udp')],
        'keys': [{'id': item['id'], 'cipher': 'chacha20-ietf-poly1305', 'secret': item['secret']} for item in keys],
    }]}


class Metrics(dict):
    # Keep legacy durations only for the old runtime during migration.
    def __init__(self):
        super().__init__()
        self.durations = {}
        self.key_count = None
        self.activity = {}
        self.version = self.digest = None


INFO = re.compile(r'^speedbox_outline_info\{version="([a-z0-9]+)",digest="([0-9a-f]{64})"\} 1$')
ACTIVITY = re.compile(r'^speedbox_activity\{access_key="([A-Za-z0-9_-]{32,80})"\} ([0-9]+)$')
DURATION = re.compile(r'^shadowsocks_tunnel_time_seconds\{access_key="([A-Za-z0-9_-]{32,80})"\}\s+([0-9.]+(?:e[+-]?\d+)?)$', re.I)


def parse_metrics(payload):
    totals = Metrics()
    for line in (payload.splitlines() if isinstance(payload, str) else payload):
        if line.startswith('shadowsocks_keys '):
            count = line.partition(' ')[2].strip()
            if totals.key_count is not None or not count.isdecimal():
                raise ValueError('Invalid Outline key count.')
            totals.key_count = int(count)
            continue
        if line.startswith('speedbox_'):
            if seen := ACTIVITY.fullmatch(line):
                totals.activity[seen[1]] = int(seen[2])
            elif info := INFO.fullmatch(line):
                totals.version, totals.digest = info.groups()
            elif line.startswith(('speedbox_activity{', 'speedbox_outline_info{')):
                raise ValueError('Invalid Outline activity sample.')
            continue
        if timer := DURATION.fullmatch(line):
            totals.durations[timer[1]] = float(timer[2])
            continue
        if not line.startswith('shadowsocks_data_bytes{'):
            continue
        match = COUNTER.fullmatch(line)
        if not match:
            raise ValueError('Invalid Outline traffic counter.')
        labels = dict(LABEL.findall(match[1]))
        key, direction = labels.get('access_key', ''), labels.get('dir')
        if not KEY.fullmatch(key) or direction not in ('c>p', 'c<p'):
            continue
        counters = totals.setdefault(key, {'up': 0, 'down': 0})
        field = 'up' if direction == 'c>p' else 'down'
        amount = int(match[2]) if match[2].isdigit() else float(match[2])
        if amount >= 1 << 63 or counters[field] + int(amount) >= 1 << 63:
            raise ValueError('Invalid Outline traffic total.')
        counters[field] += int(amount)
    return totals


def snapshot(current, generation, ledger, timestamp, changed=None):
    durations = getattr(current, 'durations', {})
    observed = getattr(current, 'activity', {})
    for key in current.keys() | durations.keys() | observed.keys():
        record = ledger.setdefault(key, {'up': 0, 'down': 0, 'raw': {}, 'generation': '', 'seen': 0})
        same = record['generation'] == generation
        if (same and record['raw'] == current.get(key, record['raw'])
                and (key not in durations or durations[key] == record.get('duration'))
                and (key not in observed or min(timestamp, observed[key]) == record['seen'])):
            continue
        if changed is not None:
            changed.add(key)
        activity = False
        if key in current:
            counters = current[key]
            for field in ('up', 'down'):
                before = record['raw'].get(field, 0) if same else 0
                if counters[field] < before:
                    raise ValueError('Outline counters decreased within the same process.')
                delta = counters[field] - before
                activity = activity or bool(delta)
                record[field] += delta
            record['raw'] = counters
        elif not same:
            record['raw'] = {}
        if key in durations:
            duration = durations[key]
            # Do not mark historical, idle keys online on the first upgrade.
            activity |= duration > (record.get('duration', duration) if same else 0)
            record['duration'] = duration
        elif not same:
            record.pop('duration', None)
        record['generation'] = generation
        if key in observed:
            record['seen'] = min(timestamp, observed[key])
        elif activity:
            record['seen'] = timestamp
    return ledger


def install_binary():
    if BIN.is_file():
        return
    arch = platform.machine()
    if arch not in ARTIFACTS:
        raise ValueError('Outline is available on Linux x86-64 and ARM64.')
    suffix = 'x86_64' if arch == 'x86_64' else 'arm64'
    filename = f'outline-ss-server_{VERSION}_linux_{suffix}.tar.gz'
    address = f'https://github.com/OutlineFoundation/tunnel-server/releases/download/v{VERSION}/{filename}'
    with urllib.request.urlopen(address, timeout=25) as remote:
        content = remote.read(16 * 1024 * 1024)
    if hashlib.sha256(content).hexdigest() != ARTIFACTS[arch]:
        raise ValueError('Outline release checksum mismatch.')
    with tempfile.TemporaryFile() as archive:
        archive.write(content)
        archive.seek(0)
        with tarfile.open(fileobj=archive, mode='r:gz') as bundle:
            member = bundle.getmember('outline-ss-server')
            if not member.isfile() or member.size > 24 * 1024 * 1024:
                raise ValueError('Unexpected Outline release binary.')
            with bundle.extractfile(member) as executable:
                atom(BIN, executable.read(), mode=0o755)


def make_paths(owner):
    path = BASE / owner
    unit = 'speedbox-outline-' + owner
    return path, unit


def metrics_port():
    temporary = socket.socket()
    with temporary:
        temporary.bind(('127.0.0.1', 0))
        return temporary.getsockname()[1]


def unit_status(unit):
    result = run('systemctl', 'is-active', unit + '.service', check=False)
    if result.returncode == 0:
        return True
    if result.returncode in (3, 4) and result.stdout.strip() in ('inactive', 'failed', 'unknown'):
        return False
    raise ValueError('Unconfirmed Outline service state.')


def metric_lines(document):
    # Bound both the whole response and individual allocations. Never publish a
    # prefix of a failed HTTP transfer, even if it ended at a line boundary.
    headers = getattr(document, 'headers', {})
    length = headers.get('Content-Length')
    if length is not None:
        if not length.isdecimal() or int(length) > METRICS_LIMIT:
            raise ValueError('Invalid Outline metrics size.')
        length = int(length)
    total = 0
    while True:
        line = document.readline(LINE_LIMIT + 1)
        if not line:
            break
        total += len(line)
        if total > METRICS_LIMIT or len(line) > LINE_LIMIT or not line.endswith(b'\n'):
            raise ValueError('Incomplete or oversized Outline metrics.')
        yield line.rstrip(b'\r\n').decode('utf-8')
    if not total or (length is not None and length != total):
        raise ValueError('Incomplete Outline metrics.')


def fetch_metrics(port):
    try:
        with urllib.request.build_opener(urllib.request.ProxyHandler({})).open(
            f'http://127.0.0.1:{port}/metrics', timeout=5
        ) as document:
            metrics = parse_metrics(metric_lines(document))
    except http.client.HTTPException as error:
        raise ValueError('Incomplete Outline metrics.') from error
    if metrics.key_count is None:
        raise ValueError('Missing Outline listener metrics.')
    return metrics


def sample(path, unit, policy, ledger):
    # Discard samples taken across an automatic process restart.
    def invocation():
        generation = run('systemctl', 'show', '--property=InvocationID', '--value', unit + '.service').stdout.strip()
        if not OWNER.fullmatch(generation):
            raise ValueError('Outline process generation could not be determined.')
        return generation

    generation = invocation()
    metrics = fetch_metrics(policy['metrics_port'])
    if generation != invocation():
        raise ValueError('Outline process changed during collection.')
    changed = set()
    snapshot(metrics, generation, ledger, int(time.time()), changed)
    if changed or not (path / 'ledger.json').exists():
        write_json(path / 'ledger.json', ledger, path.stat().st_gid)
    return metrics


def collect(path, unit, previous, *, running=None, receipt=None):
    if previous and previous.get('policy_version') == 2 and not (path / 'ledger.json').is_file():
        raise ValueError('Missing Outline usage ledger.')
    ledger = read_json(path / 'ledger.json', {})
    if previous and (unit_status(unit) if running is None else running):
        metrics = sample(path, unit, previous, ledger)
        if receipt is not None:
            receipt['digest'] = metrics.digest
    return ledger


def unit_files(path, unit):
    command = f'{sys.executable} {Path(__file__).resolve()}'
    service = f'''[Unit]
Description=SpeedBox Outline tunnel server
After=network-online.target
Wants=network-online.target

[Service]
ExecStart={command} serve {path.name}
DynamicUser=yes
SupplementaryGroups={GROUP}
AmbientCapabilities=CAP_NET_BIND_SERVICE
CapabilityBoundingSet=CAP_NET_BIND_SERVICE
ProtectSystem=strict
ProtectHome=yes
NoNewPrivileges=yes
PrivateTmp=yes
Restart=on-failure
RestartSec=2

[Install]
WantedBy=multi-user.target
'''
    sweep = f'''[Unit]
Description=Refresh Outline access and usage

[Service]
Type=oneshot
ExecStart={command} sweep {path.name}
'''
    timer = f'''[Unit]
Description=Track SpeedBox Outline usage

[Timer]
OnActiveSec=15s
OnUnitActiveSec=15s
AccuracySec=1s
Unit={unit}-sweep.service

[Install]
WantedBy=timers.target
'''
    updated = False
    for name, data in ((unit + '.service', service), (unit + '-sweep.service', sweep), (unit + '.timer', timer)):
        dest = UNITS / name
        content = data.encode()
        if not dest.exists() or dest.read_bytes() != content:
            atom(dest, content, mode=0o644)
            updated = True
    if updated:
        run('systemctl', 'daemon-reload')


def enabled_keys(policy, ledger):
    now = int(time.time())
    usage = {}
    for identity, account in policy['accounts'].items():
        stats = ledger.get(identity, {})
        usage[account] = usage.get(account, 0) + stats.get('up', 0) + stats.get('down', 0)
    return [key for key in policy['keys'] if key['expires'] > now and usage.get(key['account'], 0) < key['budget']]


def wait_for_keys(unit, policy, count, digest=None, version=ENGINE_VERSION):
    for _ in range(20):
        try:
            if unit_status(unit):
                metrics = fetch_metrics(policy['metrics_port'])
                if metrics.key_count == count and (digest is None or (
                        metrics.version == version and metrics.digest == digest)):
                    return metrics
        except (OSError, ValueError):
            pass
        time.sleep(0.2)
    raise ValueError('Outline did not confirm the requested configuration.')


def managed_update(path, unit, policy, desired, previous, running, gid, version=ENGINE_VERSION):
    marker, pending = path / ('runtime-' + version), path / 'reload-pending'
    fallback = OLD_ENGINE if (path / 'runtime-sb1').exists() else BIN
    config = path / 'listener.json'
    if running and marker.exists() and not pending.exists() and desired == previous:
        return
    count = len(desired['services'][0]['keys'])
    migrating = not marker.exists()
    if migrating:
        # Check before disturbing the old process. A timer alone never opts
        # another instance on this machine into a new runtime.
        candidate = path / 'candidate.json'
        try:
            write_json(candidate, desired, gid)
            run(str(ENGINE), '-check', '-config=' + str(candidate))
        finally:
            candidate.unlink(missing_ok=True)
    atom(pending, b'1', mode=0o600)
    write_json(config, desired, gid)
    digest = hashlib.sha256(config.read_bytes()).hexdigest()
    old_listeners = previous.get('services', [{}])[0].get('listeners')
    restart = migrating or old_listeners != desired['services'][0]['listeners']
    if migrating:
        atom(marker, b'1', gid)
    try:
        if restart or not running:
            run('systemctl', 'restart' if running else 'start', unit + '.service')
        else:
            run('systemctl', 'kill', '--kill-who=main', '--signal=HUP', unit + '.service')
        wait_for_keys(unit, policy, count, digest, version)
    except (OSError, ValueError, subprocess.SubprocessError):
        # On a failed upgrade restore the previous executable, with the new
        # access policy. Never restore expired or revoked keys.
        if migrating and fallback.is_file():
            marker.unlink(missing_ok=True)
            run('systemctl', 'restart', unit + '.service')
            wait_for_keys(unit, policy, count)
            pending.unlink(missing_ok=True)
        elif running and not restart:
            # A failed reload must not leave a revoked credential live.
            run('systemctl', 'restart', unit + '.service')
            wait_for_keys(unit, policy, count, digest, version)
            pending.unlink(missing_ok=True)
            return
        raise
    pending.unlink(missing_ok=True)


def update_listener(path, unit, policy, ledger, gid, *, upgrade=False):
    config = path / 'listener.json'
    pending = path / 'reload-pending'
    previous = read_json(config, {})
    active = enabled_keys(policy, ledger)
    desired = listen_config(policy['port'], active)
    running = unit_status(unit)
    if (path / 'runtime-sb2').exists() or (upgrade and ENGINE.is_file()):
        return managed_update(path, unit, policy, desired, previous, running, gid)
    if (path / 'runtime-sb1').exists():
        return managed_update(path, unit, policy, desired, previous, running, gid, 'sb1')
    retry = pending.exists()
    if desired == previous and running and not retry:
        # A handshake accepted before HUP may authenticate after our initial
        # check. Confirm continued activity before forcing a process restart.
        ids = {key['id'] for key in active}
        cutoff = time.time() - 35
        suspects = {key: row.get('duration', 0) for key, row in ledger.items()
                    if key not in ids and row.get('seen', 0) > cutoff and row.get('duration', 0)}
        if not suspects:
            return
        time.sleep(0.2)
        followup = sample(path, unit, policy, ledger)
        if not any(followup.durations.get(key, 0) > value for key, value in suspects.items()):
            return
        retry = True
    old = {key['id']: key['secret'] for server in previous.get('services', []) for key in server['keys']}
    new = {key['id']: key['secret'] for key in active}
    revoked = {key for key, secret in old.items() if new.get(key) != secret}
    # Persist intent before replacing the config. File equality alone does
    # not mean a previous HUP was received or the new policy became active.
    atom(pending, b'1', mode=0o600)

    def reload_keys(keys):
        write_json(config, listen_config(policy['port'], keys), gid)
        run('systemctl', 'kill', '--kill-who=main', '--signal=HUP', unit + '.service')
        return wait_for_keys(unit, policy, len(keys))

    restart = retry or not running
    if not restart and revoked:
        # Removing before adding also verifies a rotation with equal key counts.
        retained = [key for key in active if old.get(key['id']) == key['secret']]
        try:
            first = reload_keys(retained)
            time.sleep(0.2)
            second = sample(path, unit, policy, ledger)
            # HUP closes listeners but does not terminate an authenticated TCP
            # stream. Never keep a revoked stream alive to avoid a restart.
            restart = any(second.durations.get(k, 0) > first.durations.get(k, 0) for k in revoked)
            if second.key_count != len(retained):
                restart = True
        except (OSError, ValueError, subprocess.SubprocessError):
            restart = True
        if not restart and len(retained) == len(active):
            pending.unlink()
            return
    if restart:
        write_json(config, desired, gid)
        run('systemctl', 'restart' if running else 'start', unit + '.service')
        wait_for_keys(unit, policy, len(active))
    else:
        reload_keys(active)
    pending.unlink()


@contextlib.contextmanager
def locked(owner):
    if not OWNER.fullmatch(owner):
        raise ValueError('Invalid Outline service owner.')
    with open('/run/lock/speedbox-outline-' + owner + '.lock', 'a', encoding='utf-8') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        yield make_paths(owner)


def apply(path, unit, policy, previous, ledger):
    if not ENGINE.is_file():
        install_binary()
    try:
        gid = grp.getgrnam(GROUP).gr_gid
    except KeyError:
        run('groupadd', '--system', GROUP)
        gid = grp.getgrnam(GROUP).gr_gid
    path.mkdir(mode=0o750, parents=True, exist_ok=True)
    os.chown(path, 0, gid)
    baseline = policy.pop('baseline', {})
    for identity, totals in (baseline or {}).items():
        if not re.fullmatch(r'[a-f0-9]{32}', identity) or any(type(totals.get(field)) is not int or totals[field] < 0 for field in ('up', 'down')):
            raise ValueError('Invalid Outline recovery counters.')
        record = ledger.setdefault(identity, {'up': 0, 'down': 0, 'raw': {}, 'generation': '', 'seen': 0})
        for field in ('up', 'down'):
            record[field] = max(record[field], totals[field])
    write_json(path / 'ledger.json', ledger, gid)
    policy['metrics_port'] = int(previous['metrics_port']) if previous else metrics_port()
    if policy['metrics_port'] == policy['port']:
        raise ValueError('Outline listener conflicts with the local metrics port.')
    write_json(path / 'policy.json', policy, gid)
    unit_files(path, unit)
    (path / 'disabled').unlink(missing_ok=True)
    update_listener(path, unit, policy, ledger, gid, upgrade=True)
    # systemctl enable can issue daemon-reload. Only repeat on installation,
    # after a stop, or during a periodic check that the timer is healthy.
    stamp = path / 'enabled'
    if (not stamp.exists() or not 0 <= time.time() - stamp.stat().st_mtime < 900
            or run('systemctl', 'is-active', '--quiet', unit + '.timer', check=False).returncode):
        for suffix in ('.service', '.timer'):
            if run('systemctl', 'is-enabled', '--quiet', unit + suffix, check=False).returncode:
                run('systemctl', 'enable', unit + suffix)
        run('systemctl', 'start', unit + '.timer')
        stamp.touch()


def stop(unit, action, path, previous):
    if previous:
        # Fence a queued sweep and a future boot before disabling both units.
        atom(path / 'disabled', b'1', mode=0o644)
        (path / 'enabled').unlink(missing_ok=True)
        run('systemctl', 'disable', '--now', unit + '.timer', unit + '.service')
    if unit_status(unit):
        raise ValueError('Outline shutdown not confirmed.')
    if action == 'remove' and previous:
        for suffix in ('.service', '.timer', '-sweep.service'):
            (UNITS / (unit + suffix)).unlink(missing_ok=True)
        run('systemctl', 'daemon-reload')
        shutil.rmtree(path)


def activity_snapshot(policy, ledger):
    # All callers hold the owner lock. Preserve sample order even when two
    # SSH responses arrive out of order within the same second.
    stamp = time.time_ns()
    now = int(time.time())
    active = enabled_keys(policy, ledger) if policy else []
    online = {key['id']: seen for key in active
              if (seen := ledger.get(key['id'], {}).get('seen', 0)) > now - 20}
    return {'online': online, 'active_keys': len(active), 'sampled_at': now, 'sampled_ns': stamp}


def presence(path, unit, policy):
    if not policy or not current_policy(policy, time.time()) or (path / 'disabled').exists() or not unit_status(unit):
        return {**activity_snapshot(None, {}), 'usage': {}}
    ledger = collect(path, unit, policy, running=True)
    usage = {identity: row.get('up', 0) + row.get('down', 0) for identity, row in ledger.items()
             if identity in policy['accounts'] and (row.get('up') or row.get('down'))}
    return {**activity_snapshot(policy, ledger), 'usage': usage}


def report_online(path, unit, policy):
    return presence(path, unit, policy)['online']


def process(request):
    policy, action = request['policy'], request['action']
    owner = policy['owner']
    with locked(owner) as (path, unit):
        previous = read_json(path / 'policy.json')
        if action == 'report_online':
            return presence(path, unit, previous)
        activity = {}
        receipt = {}
        if action in ('stop', 'remove'):
            try:
                ledger = collect(path, unit, previous)
            finally:
                # A metrics failure must not prevent an explicit shutdown.
                stop(unit, action, path, previous)
        else:
            if action not in ('report', 'apply'):
                raise ValueError('Unknown Outline action.')
            if action == 'apply':
                validate(policy)
            running = bool(previous and unit_status(unit))
            ledger = collect(path, unit, previous, running=running, receipt=receipt)
            # Reuse the live sample before apply can change the listener.
            # Never infer presence from billing baselines or a stopped ledger.
            if running and current_policy(previous, time.time()) and not (path / 'disabled').exists():
                if action == 'report':
                    activity = activity_snapshot(previous, ledger)
                elif previous['port'] == policy['port']:
                    activity = activity_snapshot(policy, ledger)
            if action == 'apply':
                apply(path, unit, policy, previous, ledger)
                # Billing is read through report/stop. Do not retransmit all keys.
                return activity
        totals = {key: {field: stats[field] for field in ('up', 'down', 'seen')} for key, stats in ledger.items()}
        if action == 'report' and receipt.get('digest') and not (path / 'reload-pending').exists():
            # A policy file alone is not proof that the running engine revoked a key.
            candidates = set(policy.get('retired', ())) - previous['accounts'].keys()
            config = path / 'listener.json'
            if candidates and config.is_file():
                raw = config.read_bytes()
                if hashlib.sha256(raw).hexdigest() == receipt['digest']:
                    for service in json.loads(raw)['services']:
                        candidates.difference_update(item['id'] for item in service['keys'])
                    for identity in candidates & totals.keys():
                        totals[identity]['detached'] = True
                    # Explicitly confirm keys deleted before their first sync.
                    activity['absent'] = sorted(candidates - totals.keys())
        return {**activity, 'stopped': action in ('stop', 'remove'), 'metrics': totals}


def prepare_socket_limit():
    # Raise only this process's soft limit. Respect the host hard limit and
    # larger administrator settings. The engine inherits it across exec.
    soft, hard = resource.getrlimit(resource.RLIMIT_NOFILE)
    target = SOCKET_TARGET if hard == resource.RLIM_INFINITY else min(hard, SOCKET_TARGET)
    if soft != resource.RLIM_INFINITY and soft < target:
        resource.setrlimit(resource.RLIMIT_NOFILE, (target, hard))


def main():
    if len(sys.argv) == 3 and sys.argv[1] == 'serve':
        path, _ = make_paths(sys.argv[2])
        policy = read_json(path / 'policy.json')
        if (path / 'disabled').exists() or not current_policy(policy, time.time()):
            return
        if policy.get('policy_version') == 2:
            # After a reboot, never briefly serve expired or over-quota keys.
            # The root timer rebuilds a stale listener before starting it.
            ledger = read_json(path / 'ledger.json')
            if ledger is None or read_json(path / 'listener.json') != listen_config(policy['port'], enabled_keys(policy, ledger)):
                return
        binary = OLD_ENGINE if (path / 'runtime-sb1').exists() else BIN
        if (path / 'runtime-sb2').exists():
            binary = ENGINE
        prepare_socket_limit()
        os.execv(binary, [str(binary), '-replay_history=10000', f'-metrics=127.0.0.1:{policy["metrics_port"]}',
                      '-config=' + str(path / 'listener.json')])
    if len(sys.argv) == 3 and sys.argv[1] == 'sweep':
        with locked(sys.argv[2]) as (path, unit):
            policy = read_json(path / 'policy.json')
            if not policy or (path / 'disabled').exists():
                return
            if not current_policy(policy, time.time()):
                try:
                    collect(path, unit, policy)
                finally:
                    run('systemctl', 'stop', unit + '.service')
                return
            try:
                ledger = collect(path, unit, policy)
            except (OSError, ValueError, subprocess.SubprocessError):
                # An unavailable metrics endpoint must not postpone expiry.
                # Preserve the last confirmed counters, never substitute zeros.
                ledger = read_json(path / 'ledger.json')
                if ledger is None:
                    run('systemctl', 'stop', unit + '.service')
                    raise
                update_listener(path, unit, policy, ledger, grp.getgrnam(GROUP).gr_gid)
                raise
            if policy.get('policy_version') == 2 or unit_status(unit):
                update_listener(path, unit, policy, ledger, grp.getgrnam(GROUP).gr_gid)
        return
    try:
        data = process(json.load(sys.stdin))
        print(json.dumps({'ok': True, **data}))
    except (KeyError, ValueError, OSError, subprocess.SubprocessError) as error:
        message = str(error) if isinstance(error, ValueError) else 'Outline host operation failed.'
        print(json.dumps({'ok': False, 'error': message}))


if __name__ == '__main__':
    main()
