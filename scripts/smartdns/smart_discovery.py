"""Short-lived DNS observations for one authorized test subject."""

import asyncio
import hashlib
import ipaddress
import json
import os
import re
import tempfile
import time
from pathlib import Path

SESSION = re.compile(r'[a-f0-9]{32}', re.ASCII)
SELECTOR = re.compile(r'[a-f0-9]{64}', re.ASCII)
PHASES = ('idle', 'store', 'images', 'video', 'ea-login', 'gameplay', 'download', 'feature')
TYPES = ('A', 'AAAA', 'HTTPS', 'SVCB', 'CNAME')
MAX_SECONDS = 1200
RETAIN_SECONDS = 3600
MAX_ROWS = 256
MAX_REPORT_BYTES = 768 * 1024
PUBLIC_NAME = re.compile(r'(?=.{1,180}$)(?:[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,30}', re.ASCII)
PRIVATE_LABELS = {'local', 'localhost', 'lan', 'home', 'invalid', 'test', 'example', 'internal', 'onion', 'arpa'}
OPAQUE_LABEL = re.compile(r'(?:^[a-f0-9]{16,}$|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}|[0-9]{8,})', re.ASCII)


def name(text):
    text = text.rstrip('.').lower()
    if not PUBLIC_NAME.fullmatch(text) or text.split('.')[-1] in PRIVATE_LABELS:
        return None
    if any(OPAQUE_LABEL.search(label) for label in text.split('.')):
        return None
    return text


def address_selector(address):
    return hashlib.sha256(ipaddress.ip_address(address).packed).hexdigest()


def verified(entry, now):
    return (entry and isinstance(entry.get('generation'), str) and SESSION.fullmatch(entry['generation'])
            and min(entry['expires'], entry.get('verified_until', 0)) > now)


def selector(identifier, generation):
    return hashlib.sha256((identifier + '|' + generation).encode('ascii')).hexdigest()


def diagnostic_grant(policy, session, now):
    if policy.get('valid_until', 0) <= now or not policy.get('resolver'):
        return None
    entries = policy.get('access', ())
    for entry in entries:
        if entry.get('subject') != session['subject'] or not entry.get('ip') or not verified(entry, now):
            continue
        identifier = entry.get('token_hash') if session['transport'] == 'doh' else address_selector(entry['ip'])
        if not identifier or selector(identifier, entry['generation']) != session['selector']:
            continue
        if any(other is not entry and other.get('ip') == entry['ip'] and other['expires'] > now for other in entries):
            return None
        return entry
    return None


def qualifies(policy, session, now):
    return diagnostic_grant(policy, session, now) is not None


def validate_session(data, policy, now):
    if (not SESSION.fullmatch(data.get('session', '')) or not SELECTOR.fullmatch(data.get('selector', ''))
            or type(data.get('subject')) is not int or data['subject'] <= 0
            or data.get('phase') not in PHASES or data.get('transport') not in ('ip', 'doh')
            or type(data.get('force_direct', False)) is not bool
            or type(data.get('expires')) is not int or not now < data['expires'] <= now + MAX_SECONDS):
        raise ValueError('invalid_diagnostic_session')
    target = data.get('observe_name')
    if target is not None and (not isinstance(target, str) or name(target) != target or data.get('variant') is not None or data.get('force_direct')):
        raise ValueError('invalid_diagnostic_target')
    if not qualifies(policy, data, now):
        raise ValueError('diagnostic_grant_missing_or_shared')
    variant = data.get('variant')
    if variant is None:
        return
    catalog = {row['id']: row for row in policy['resolver']['catalog']}
    provider = catalog.get(variant.get('resolver'))
    if (provider is None or variant.get('route') not in ('local', 'remote')
            or (variant['route'] == 'remote' and not policy.get('relay_upstream'))
            or type(variant.get('ecs')) is not bool or (variant['ecs'] and not provider['ecs'])):
        raise ValueError('invalid_diagnostic_variant')
    target = variant.get('target')
    if target is not None and (name(target) != target or variant.get('type') not in TYPES):
        raise ValueError('invalid_diagnostic_target')


def query_variant(config, question):
    from dns.rdatatype import to_text

    variant = config.get('variant')
    if variant and (not variant.get('target') or (
            variant['target'] == name(question.name.to_text()) and variant['type'] == to_text(question.rdtype))):
        return variant
    return None


def force_direct(config, question):
    if not config or not config.get('force_direct'):
        return False
    variant = config.get('variant') or {}
    return not variant.get('target') or query_variant(config, question) is not None


def report_path(runtime, session):
    if not SESSION.fullmatch(session):
        raise ValueError('invalid_diagnostic_session_id')
    return runtime / f'diagnostic-{session}.json'


def read_report(runtime, session, now):
    try:
        with report_path(runtime, session).open('rb') as handle:
            payload = handle.read(MAX_REPORT_BYTES + 1)
    except FileNotFoundError:
        return {'session': session, 'items': [], 'dropped': 0}
    if len(payload) > MAX_REPORT_BYTES:
        raise ValueError('diagnostic_report_too_large')
    result = json.loads(payload)
    if result['expires'] + RETAIN_SECONDS <= now:
        return {'session': session, 'items': [], 'dropped': 0}
    return result


def answers(reply, question):
    from dns.rdatatype import A, AAAA, CNAME

    if reply is None:
        return [], [], None
    # Only extract the chain rooted at the question, ignoring unrelated additional data.
    target = question.name
    chain, addresses, ttls, visited = [], [], [], set()
    for _ in range(8):
        if target in visited:
            break
        visited.add(target)
        alias = None
        for rrset in reply.answer:
            if rrset.name != target:
                continue
            ttls.append(rrset.ttl)
            if rrset.rdtype == CNAME and len(rrset) == 1:
                alias = rrset[0].target
            if rrset.rdtype in (A, AAAA):
                for record in rrset:
                    ip = ipaddress.ip_address(record.address)
                    if len(addresses) == 4:
                        break
                    if (ip.is_global and not ip.is_multicast and not getattr(ip, 'ipv4_mapped', None)
                            and ip.compressed not in addresses):
                        addresses.append(ip.compressed)
        if alias is None:
            break
        if label := name(alias.to_text()):
            chain.append(label)
        target = alias
    return chain, addresses, min(ttls) if ttls else None


class Discovery:
    def __init__(self, config, runtime):
        self.config, self.runtime = Path(config), Path(runtime)
        self.active = None
        self.session = None
        self.signature = None
        self.checked = 0
        self.policy = None
        self.granted = False
        self.items = {}
        self.dropped = 0
        self.pending = None

    def poll(self):
        now = time.monotonic()
        if now < self.checked + 1:
            return
        self.checked = now
        try:
            stat = self.config.stat()
            signature = (stat.st_ino, stat.st_mtime_ns)
            if signature == self.signature:
                return
            config = json.loads(self.config.read_bytes())
        except (OSError, ValueError):
            self.flush()
            self.signature = self.active = None
            return
        if config['session'] != self.session:
            self.flush()
            self.session = config['session']
            report = read_report(self.runtime, self.session, time.time())
            self.items = {self.key(item): item for item in report['items']}
            self.dropped = report['dropped']
        self.signature, self.active, self.policy = signature, config, None

    def select(self, policy, source, token):
        self.poll()
        config = self.active
        now = time.time() if config else 0
        if not config or config['expires'] <= now:
            return None
        if self.policy is not policy:
            self.policy = policy
            self.granted = diagnostic_grant(policy, config, now)
        entry = self.granted
        if (not verified(entry, now) or policy['valid_until'] <= now or source != entry['ip']
                or bool(token) != (config['transport'] == 'doh')):
            return None
        if token and hashlib.sha256(token.encode()).hexdigest() != entry.get('token_hash'):
            return None
        return config

    @staticmethod
    def key(item):
        return tuple(item.get(key) for key in ('phase', 'name', 'type', 'resolver', 'route', 'ecs', 'asn', 'proxy'))

    def record(self, config, query, reply, trace, rcode, asn, elapsed_ms=0):
        import dns.rdatatype

        self.poll()
        if (not self.active or not verified(self.granted, time.time()) or not self.policy or self.policy['valid_until'] <= time.time()
                or self.session != config['session'] or config['expires'] <= time.time()):
            return
        question = query.question[0]
        qtype = dns.rdatatype.to_text(question.rdtype)
        domain = name(question.name.to_text())
        if not domain or qtype not in TYPES or (config.get('observe_name') and domain != config['observe_name']):
            return
        item = {'phase': config['phase'], 'name': domain, 'type': qtype, 'asn': asn,
                'resolver': trace.get('resolver'), 'route': trace.get('route'), 'ecs': trace.get('ecs', False),
                'proxy': trace.get('proxy', False)}
        identity = self.key(item)
        old = self.items.get(identity)
        if not old and len(self.items) >= MAX_ROWS:
            self.dropped += 1
        else:
            chain, destinations, ttl = answers(reply, question)
            counts = dict(old['rcodes']) if old else {}
            counts[str(rcode)] = counts.get(str(rcode), 0) + 1
            count = (old['count'] if old else 0) + 1
            average = old.get('dns_ms', 0) if old else 0
            history = list(old.get('destination_history', [])) if old else []
            changed = old and (set(old['destinations']) != set(destinations) or old['cnames'] != chain)
            if changed:
                history = (history + [{'at': int(time.time()), 'digest': hashlib.sha256(
                    repr([old['cnames'], sorted(old['destinations'])]).encode()).hexdigest()[:16]}])[-4:]
            observed = int(time.time())
            self.items[identity] = item | {'destination_history': history, 'first_seen_at': old['first_seen_at'] if old else observed,
                'last_seen_at': observed, 'cnames': chain, 'destinations': destinations, 'ttl': ttl, 'rcodes': counts,
                'count': count, 'dns_ms': round(average + (elapsed_ms - average) / count, 3),
                'cache_hits': (old['cache_hits'] if old else 0) + int(trace.get('answer_source') == 'cache'),
                'proxy_path': bool(old and not changed and old.get('proxy_path'))}
        self.schedule_flush()

    def confirmed_proxy(self, policy, source, domain):
        config = self.select(policy, source, None)
        if not config or config.get('force_direct'):
            return
        variant = config.get('variant')
        if not variant or variant.get('target') != domain:
            return
        for row in self.items.values():
            if (row['proxy'] and row['phase'] == config['phase'] and row['name'] == domain and row['type'] == 'A'
                    and all(row[key] == variant[key] for key in ('resolver', 'route', 'ecs'))):
                row['proxy_path'] = True
                self.schedule_flush()

    def schedule_flush(self):
        if self.pending is None:
            self.pending = asyncio.get_running_loop().call_later(1, self.flush)

    def flush(self):
        if self.pending is None:
            return
        self.pending.cancel()
        self.pending = None
        if not self.session or not self.active:
            return
        try:
            with tempfile.NamedTemporaryFile(dir=self.runtime, prefix='.diagnostic-', delete=False) as handle:
                temp = Path(handle.name)
                try:
                    value = {'session': self.session, 'expires': self.active['expires'],
                             'items': list(self.items.values()), 'dropped': self.dropped}
                    handle.write(json.dumps(value, separators=(',', ':')).encode())
                    handle.flush()
                    os.replace(temp, report_path(self.runtime, self.session))
                finally:
                    temp.unlink(missing_ok=True)
        except OSError:
            pass

    def prune(self):
        now = time.time()
        if self.active and self.active['expires'] <= now:
            self.flush()
            self.items.clear()
        for path in self.runtime.glob('diagnostic-*.json'):
            try:
                if path.stat().st_mtime + RETAIN_SECONDS <= now:
                    path.unlink(missing_ok=True)
            except OSError:
                continue
