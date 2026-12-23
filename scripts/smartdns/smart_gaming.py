"""Exact-name Gaming policies and shared capacity for the existing TLS passthrough."""

import asyncio
import hashlib
import hmac
import ipaddress
import json
import re
import sqlite3
import ssl
import time
from collections import Counter, OrderedDict
from contextlib import closing, contextmanager
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from smart_proxy import (CHUNK, LEASE_SECONDS, NAME, REVISION, SECRET, Denied, Proxy, Relay, Standby, headers, ipv4)

PATH = '/speedbox-gaming-tls/'
RULES = json.loads(Path(__file__).with_name('gaming-domains.json').read_bytes())
DAY = 86400
BLOCK = 256 * 1024
PROBE_CONCURRENCY = 4
PROBE_INTERVAL = 10
PUBLISHER = re.compile(r'[a-z0-9][a-z0-9-]{0,47}', re.ASCII)


def suffix_of(name, suffix):
    return name == suffix or name.endswith('.' + suffix)


def approved_owner(domain, verified=None, identity=None):
    if (not isinstance(domain, str) or not NAME.fullmatch(domain)
            or (verified is not None and not isinstance(verified, dict))
            or domain.rsplit('.', 1)[-1] in ('local', 'internal', 'onion', 'test', 'example', 'invalid', 'arpa')
            or any(suffix_of(domain, root) for root in RULES['denied_suffixes'])):
        return None
    entry = (verified or {}).get(domain)
    if (isinstance(entry, dict) and isinstance(identity, str) and SECRET.fullmatch(identity)
            and entry.get('identity') == identity and isinstance(entry.get('owner'), str) and PUBLISHER.fullmatch(entry['owner'])
            and entry.get('category') in ('game', 'publisher', 'authentication', 'api', 'matchmaking', 'media', 'download')):
        return entry['owner']
    return None


def admitted_name(domain, owner, purpose, identity=None, verified=None):
    return (owner is not None and approved_owner(domain, verified, identity) == owner
            and purpose in RULES['purposes'] and verified[domain]['category'] == purpose
            and not set(re.split(r'[.-]', domain)).intersection(RULES['bulk_labels']))


def network_scope(source, key):
    try:
        address = ipaddress.IPv4Address(ipv4(source))
    except ValueError:
        return None
    return hmac.digest(key.encode('ascii'), b'network:' + address.packed[:3], 'sha256').hex()


def validate(spec, policy, now):
    role, until, limits, rules = (spec[key] for key in ('role', 'until', 'capacity', 'rules'))
    bounds = {'rules': (1, 64), 'streams': (1, 48), 'user_streams': (1, 8),
              'day_bytes': (4 * 1048576, 8192 * 1048576), 'user_bytes': (1048576, 512 * 1048576),
              'rate': (32 * 1024, 16384 * 1024)}
    if 'rule_streams' in limits:
        bounds['rule_streams'] = (1, min(24, limits['streams']))
    fields = {'version', 'id', 'role', 'until', 'capacity', 'rules'}
    installed_role = 'ingress' if policy.get('relay_upstream') else 'egress' if policy.get('relay_token_hash') else 'local'
    if role in ('local', 'ingress'):
        fields |= {'listen', 'scope_key'}
    qa = policy.get('qa_target') if policy.get('qa_only') and not policy.get('gaming_service') else None
    if (set(spec) != fields or not (policy.get('gaming_service') or qa) or not policy.get('proxy_listener')
            or policy['config']['upstream'] is not None or spec['version'] != 1 or not REVISION.fullmatch(spec['id'])
            or role != installed_role or type(until) is not int or not now < until <= now + LEASE_SECONDS + 10
            or set(limits) != set(bounds) or not all(type(limits[key]) is int and low <= limits[key] <= high
                                                     for key, (low, high) in bounds.items())
            or limits['user_streams'] > limits['streams'] or limits['user_bytes'] > limits['day_bytes']
            or not isinstance(rules, list) or not 1 <= len(rules) <= limits['rules']):
        raise Denied('gaming_invalid_policy')
    if role != 'egress' and (not ipv4(spec['listen']) or policy.get('primary_dns_address', spec['listen']) != spec['listen']
                             or not SECRET.fullmatch(spec['scope_key'])):
        raise Denied('gaming_invalid_ingress')
    revisions = set()
    scopes = set()
    for rule in rules:
        domain, owner, purpose, asn, cohort = (rule[key] for key in ('domain', 'owner', 'purpose', 'asn', 'network'))
        scope = (domain, asn, cohort)
        valid_scope = (asn is None and cohort is None and not qa) or (
            type(asn) is int and 0 < asn <= 4294967295 and isinstance(cohort, str) and SECRET.fullmatch(cohort))
        fields = {'domain', 'owner', 'purpose', 'asn', 'network', 'targets', 'revision', 'key', 'until'}
        if 'identity' in rule:
            fields.add('identity')
        if qa:
            fields.add('participants')
            actors = rule.get('participants')
            admitted = (domain == qa['domain'] and NAME.fullmatch(domain) and not any(suffix_of(domain, root) for root in RULES['denied_suffixes'])
                        and qa['until'] > now and rule['until'] <= qa['until'] and owner == 'isolated-qa' and purpose == 'qa'
                        and set(rule['targets']).issubset(qa['targets']) and isinstance(actors, dict) and 1 <= len(actors) <= 2
                        and all(REVISION.fullmatch(actor) and REVISION.fullmatch(gen) and qa.get('actors', {}).get(actor) == gen
                                for actor, gen in actors.items()))
        else:
            admitted = admitted_name(domain, owner, purpose, rule.get('identity'), policy.get('gaming_verified'))
        if (set(rule) != fields or not admitted
                or domain == policy.get('doh_host')
                or not valid_scope
                or not REVISION.fullmatch(rule['revision']) or not SECRET.fullmatch(rule['key']) or scope in scopes
                or rule['revision'] in revisions or type(rule['until']) is not int or not 0 < rule['until'] <= until
                or not isinstance(rule['targets'], list) or not 1 <= len(rule['targets']) <= 3
                or len(set(rule['targets'])) != len(rule['targets'])):
            raise Denied('gaming_invalid_rule')
        if any(ipv4(address) in (spec.get('listen'), policy.get('primary_dns_address'), policy.get('secondary_dns_address')) for address in rule['targets']):
            raise Denied('gaming_invalid_target')
        scopes.add(scope)
        revisions.add(rule['revision'])


class TrafficUsage:
    """Persist bytes counted at the entry, separate from quota reservations."""

    def __init__(self, path, owner):
        self.path, self.owner = path, owner
        try:
            self.timezone = ZoneInfo('Asia/Tehran')
        except ZoneInfoNotFoundError:
            self.timezone = timezone(timedelta(hours=3, minutes=30))
        self.pending = Counter()
        self.days = None
        self.total = None
        self.last_day = None

    def day(self):
        return datetime.fromtimestamp(time.time(), self.timezone).date().toordinal()

    def record(self, size):
        self.pending[self.day()] += size

    def store(self, today, pending):
        with closing(sqlite3.connect(self.path, timeout=.3)) as db, db:
            db.execute('CREATE TABLE IF NOT EXISTS payload_usage (owner TEXT, day INTEGER, bytes INTEGER, '
                       'PRIMARY KEY(owner, day)) WITHOUT ROWID')
            db.executemany('INSERT INTO payload_usage VALUES (?, ?, ?) ON CONFLICT(owner,day) '
                           'DO UPDATE SET bytes=bytes+excluded.bytes',
                           ((self.owner, day, size) for day, size in pending.items()))
            days = dict(db.execute('SELECT day, bytes FROM payload_usage WHERE owner=? AND day BETWEEN ? AND ?',
                                   (self.owner, today - 30, today)))
            total = db.execute('SELECT COALESCE(SUM(bytes),0) FROM payload_usage WHERE owner=?',
                               (self.owner,)).fetchone()[0]
            return days, total

    async def flush(self):
        today = self.day()
        if not self.pending and self.last_day == today:
            return
        pending, self.pending = self.pending, Counter()
        try:
            self.days, self.total = await asyncio.to_thread(self.store, today, pending)
            self.last_day = today
        except (OSError, sqlite3.Error):
            self.pending.update(pending)

    def status(self):
        if self.days is None:
            return None
        today = self.day()
        return {'today': self.days.get(today, 0), 'total': self.total, 'as_of': date.fromordinal(today).isoformat(),
                'days': {date.fromordinal(day).isoformat(): size for day, size in self.days.items()},
                'seven_days': sum(size for day, size in self.days.items() if today - 6 <= day <= today)}


class Capacity:
    """One pool for all rules, with disk reservations off the event loop."""

    def __init__(self, path, traffic=None):
        self.path = path
        self.traffic = traffic
        self.scope = None
        self.day = -1
        self.limits = None
        self.reserved = self.available = self.sent = self.pending = self.streams = 0
        self.active = Counter()
        self.credit = OrderedDict()
        self.exhausted = set()
        self.error = None
        self.lock = asyncio.Lock()
        self.next_byte = 0

    def configure(self, scope, limits):
        if self.scope != scope:
            self.day = -1
            self.scope = scope
        if self.limits != limits:
            # Old reservations remain charged; outstanding credits must respect new limits.
            self.day = -1
            self.limits = limits
        if self.day == -1:
            self.credit.clear()
            self.exhausted.clear()
            self.available = 0

    def available_actor(self, actor):
        record = self.credit.get(actor)
        return actor not in self.exhausted or (record is not None and record[1] >= CHUNK)

    def remaining(self):
        if self.day != int(time.time()) // DAY or self.error or not self.limits:
            return 0
        return max(0, self.limits['day_bytes'] - self.reserved) + self.available

    def begin(self):
        if self.pending >= min(64, max(16, self.limits['streams'] * 3)):
            return False
        self.pending += 1
        return True

    def claim(self, actor):
        if (not actor or self.streams >= self.limits['streams'] or self.active[actor] >= self.limits['user_streams']
                or not self.available_actor(actor)):
            return False
        self.streams += 1
        self.active[actor] += 1
        return True

    def release(self, actor):
        self.streams -= 1
        self.active[actor] -= 1
        if not self.active[actor]:
            del self.active[actor]

    def _store(self, scope, day, actor=None, need=0, limits=None):
        with closing(sqlite3.connect(self.path, timeout=.3)) as db, db:
            db.execute('CREATE TABLE IF NOT EXISTS usage (day INTEGER, scope TEXT, actor TEXT, bytes INTEGER, '
                       'PRIMARY KEY(day, scope, actor)) WITHOUT ROWID')
            db.execute('BEGIN IMMEDIATE')
            if actor is None:
                db.execute('DELETE FROM usage WHERE day < ?', (day - 1,))

            def used(tag):
                row = db.execute('SELECT bytes FROM usage WHERE day=? AND scope=? AND actor=?', (day, scope, tag)).fetchone()
                return row[0] if row else 0

            total = used('')
            if actor is None:
                exhausted = {row[0] for row in db.execute('SELECT actor FROM usage WHERE day=? AND scope=? AND actor<>? AND bytes>=?',
                                                         (day, scope, '', limits['user_bytes']))}
                return total, exhausted
            own = used(actor)
            grant = max(0, min(BLOCK, limits['day_bytes'] - total, limits['user_bytes'] - own))
            if grant < need:
                return total, own, 0
            db.executemany('INSERT INTO usage VALUES (?, ?, ?, ?) ON CONFLICT(day, scope, actor) DO UPDATE SET bytes=excluded.bytes',
                           ((day, scope, '', total + grant), (day, scope, actor, own + grant)))
            return total + grant, own + grant, grant

    async def refresh(self):
        day = int(time.time()) // DAY
        if self.day == day and self.error is None:
            return
        async with self.lock:
            if self.day == day and self.error is None:
                return
            scope, limits = self.scope, self.limits
            try:
                reserved, exhausted = await asyncio.to_thread(self._store, scope, day, limits=limits)
                if scope == self.scope and limits == self.limits:
                    self.reserved, self.day, self.error = reserved, day, None
                    self.exhausted = exhausted
                    self.credit.clear()
                    self.available = 0
            except (OSError, sqlite3.Error):
                self.error = 'gaming_quota_storage_unavailable'

    async def take(self, actor, size):
        async with self.lock:
            day = self.day
            if self.error or day != int(time.time()) // DAY:
                return False
            now = time.monotonic()
            rate = self.limits['rate']
            scheduled = max(now - .10, self.next_byte) + size / rate
            delay = max(0, scheduled - now)
            if delay > 3:
                return False
            own, before = self.credit.get(actor, (0, 0))
            credit = before
            if size > credit:
                scope, limits = self.scope, self.limits
                try:
                    total, own, amount = await asyncio.to_thread(self._store, scope, day, actor, size - credit, limits)
                except (OSError, sqlite3.Error):
                    self.error = 'gaming_quota_storage_unavailable'
                    return False
                if scope != self.scope or limits != self.limits:
                    return False
                self.reserved = total
                credit += amount
            if own >= self.limits['user_bytes']:
                self.exhausted.add(actor)
            allowed = credit >= size
            after = credit - size if allowed else credit
            self.available += after - before
            self.credit[actor] = (own, after)
            self.credit.move_to_end(actor)
            if len(self.credit) > 256:
                _, (_, evicted) = self.credit.popitem(last=False)
                self.available -= evicted
            if not allowed:
                return False
            self.next_byte = scheduled
        if delay:
            await asyncio.sleep(delay)
        self.sent += size
        if self.traffic:
            self.traffic.record(size)
        return True


class GamingRelay(Relay):
    path = PATH
    protocol = 'speedbox-gaming-tls/1'
    header = 'X-Speedbox-Gaming'
    health_age = 38


class GamingRoute(Proxy):
    def __init__(self, fleet, revision):
        super().__init__(fleet.read_policy, fleet.capacity, capacity=fleet.capacity, context=fleet.context,
                         relay=GamingRelay(fleet.tls, fleet.standby), authorize=fleet.authorize, observe=fleet.observe, grant=fleet.grant)
        self.fleet = fleet
        self.revision = revision
        self.blocked = fleet.blocked
        self.next_probe = 0
        self.failures = 0
        self.dns_target_changed = False
        self.sessions = {}

    def stream_limit(self):
        return self.fleet.capacity.limits.get('rule_streams', super().stream_limit())

    def policy(self):
        self.fleet.refresh()
        data = self.fleet.plans.get(self.revision)
        return data if data and data['until'] > time.time() else None

    def exit_permit(self, plan, actor, permit):
        grants = self.fleet.read_policy().get('gaming_exit_grants')
        grant = grants.get(actor) if isinstance(grants, dict) else None
        return (super().exit_permit(plan, actor, permit) and isinstance(grant, dict)
                and (not plan.get('participants') or plan['participants'].get(actor) == permit[0])
                and grant.get('generation') == permit[0] and (plan['network'] is None or grant.get('network') == plan['network'])
                and grant.get('expires', 0) >= permit[1])

    def narrow_sessions(self, source, targets):
        # A new DNS observation may only narrow an already connected socket.
        for session in self.sessions.values():
            if session['source'] == source and not session['targets'].issubset(targets):
                session['revoked'] = True

    @contextmanager
    def stream_authority(self, plan, source, actor, permit, target):
        # The TCP peer is pinned for the lifetime of the socket. No expired
        # DNS permit is renewed or made available to a new connection.
        targets = frozenset((target,) if target else permit[2])
        session = {'source': source, 'targets': targets, 'revoked': False}
        key = object()
        self.sessions[key] = session
        generation = permit[0]
        scope = self.fleet.config['id']
        fields = ('role', 'revision', 'domain', 'identity', 'owner', 'purpose', 'key', 'asn', 'network')

        def allowed():
            current = self.policy()
            limits = self.capacity.limits
            if (session['revoked'] or not current or self.fleet.routes.get(self.revision) is not self
                    or self.fleet.config['id'] != scope or self.capacity.streams > limits['streams']
                    or self.capacity.active[actor] > limits['user_streams'] or self.streams > self.stream_limit()
                    or any(current.get(k) != plan.get(k) for k in fields)
                    or not targets.issubset(current['targets']) or targets.intersection(self.blocked)
                    or (target and not self.destination(current, targets))):
                return False
            if current['role'] == 'egress':
                grant = self.fleet.data.get('gaming_exit_grants', {}).get(actor) or {}
                return (grant.get('generation') == generation and (current['network'] is None or grant.get('network') == current['network'])
                        and grant.get('expires', 0) > time.time() and ('participants' not in current
                            or current['participants'].get(actor) == generation))
            grant = self.grant(source)
            return bool(grant and grant.get('generation') == generation and self.authorize(current, source) == actor)

        try:
            yield allowed
        finally:
            self.sessions.pop(key, None)

    async def probe(self):
        await self.measure()
        plan = self.policy()
        if plan and (self.relay.passes or self.destination(plan) or any(row['passes'] for row in self.samples.values())):
            self.failures = 0
        else:
            self.failures = min(self.failures + 1, 3)
        self.next_probe = time.monotonic() + min(40, PROBE_INTERVAL * 2 ** self.failures)


class Gaming:
    path = PATH

    def __init__(self, read_policy, grant, network, state_directory, tls, observe=None, usage_owner=None):
        self.read_policy, self.grant, self.network, self.tls = read_policy, grant, network, tls
        self.context = tls
        self.standby = Standby()
        self.standby_reader = None
        self.observe = observe
        usage_path = state_directory / 'gaming-usage.sqlite3'
        self.traffic = TrafficUsage(usage_path, usage_owner) if usage_owner else None
        self.capacity = Capacity(usage_path, self.traffic)
        self.blocked = set()
        self.routes, self.plans, self.names = {}, {}, {}
        self.data = self.config = None
        self.gateway_counts = Counter()
        self.listener = False
        self.listener_error = None
        self.checks = {}

    def refresh(self):
        try:
            data = self.read_policy()
            if data is self.data:
                if self.config and min(self.config['until'], data['valid_until']) <= time.time():
                    self.config = None
                    self.plans.clear()
                    self.names.clear()
                return self.config
            self.data = data
            spec = data.get('gaming_proxy')
            if not spec:
                raise Denied('gaming_no_policy')
            now = time.time()
            validate(spec, data, now)
            if data['valid_until'] <= now:
                raise Denied('gaming_expired')
        except (OSError, KeyError, TypeError, ValueError):
            self.config = None
            self.plans.clear()
            self.names.clear()
            return None
        self.capacity.configure(spec['id'], spec['capacity'])
        self.config = spec
        self.plans = {rule['revision']: rule | {'role': spec['role']} for rule in spec['rules']}
        self.routes = {revision: self.routes.get(revision) or GamingRoute(self, revision) for revision in self.plans}
        self.names = {}
        if spec['role'] != 'egress':
            for rule in spec['rules']:
                self.names.setdefault(rule['domain'], {})[rule['asn'], rule['network']] = rule['revision']
        return self.config

    def scope(self, source, grant):
        if not self.config or not grant or grant['expires'] <= time.time():
            return None
        cohort = network_scope(source, self.config['scope_key'])
        if not cohort:
            return None
        return self.network(source), cohort

    def authorize(self, plan, source):
        spec = self.refresh()
        if not spec or spec['role'] == 'egress' or plan['revision'] not in self.plans or source in plan['targets']:
            return None
        grant = self.grant(source)
        if not grant or (plan['network'] is not None and self.scope(source, grant) != (plan['asn'], plan['network'])):
            return None
        actor = self.actor(grant)
        if 'participants' in plan and plan['participants'].get(actor) != grant.get('generation'):
            return None
        return actor

    def actor(self, grant):
        return hmac.digest(self.config['scope_key'].encode('ascii'), f"actor:{grant['subject']}".encode(), 'sha256').hex()[:32]

    def enabled_for(self, source):
        return bool(self.refresh() and self.names and self.grant(source))

    def route(self, source, domain, token=None):
        spec = self.refresh()
        scopes = self.names.get(domain)
        if not spec or not scopes or not self.listener:
            return None
        grant = self.grant(source)
        if token and (not grant or grant.get('token_hash') != hashlib.sha256(token.encode()).hexdigest()):
            self.gateway_counts['grant_invalid'] += 1
            return None
        if not grant:
            self.gateway_counts['grant_invalid'] += 1
            return None
        revision = scopes.get((None, None)) or scopes.get(self.scope(source, grant))
        node = self.routes.get(revision)
        if not node or not (plan := node.policy()) or not node.ready(plan):
            return None
        if 'participants' in plan and plan['participants'].get(self.actor(grant)) != grant.get('generation'):
            return None
        if source in plan['targets'] or not self.capacity.available_actor(self.actor(grant)):
            self.gateway_counts['capacity_or_quota'] += 1
            return None
        return node, plan

    def observe_sessions(self, source, domain, observed):
        for revision in self.names.get(domain, {}).values():
            self.routes[revision].narrow_sessions(source, observed[0] if observed and observed[1] > 0 else ())

    def restrict_permits(self, source, domain, observed):
        for revision in self.names.get(domain, {}).values():
            self.routes[revision].restrict_permit(source, observed)

    def callback(self, source, domain):
        match = self.route(source, domain)
        return match[0].forward if match else None

    def listen(self):
        spec = self.refresh()
        return spec.get('listen') if spec else None

    async def accept_relay(self, reader, writer, operation, lines):
        self.refresh()
        try:
            fields = headers(lines)
            claim = fields.get(GamingRelay.header.lower(), '')
            revision = claim.split(':', 1)[0]
            route = self.routes.get(revision)
            if not self.config or self.config['role'] != 'egress' or not route or revision not in self.plans:
                raise Denied('gaming_relay_denied')
        except ValueError:
            self.gateway_counts['relay_rejected'] += 1
            writer.write(b'HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')
            await asyncio.wait_for(writer.drain(), 1)
            return
        park = (operation == 'health' and fields.get('x-speedbox-standby') == '1'
                and fields.get('connection', '').lower() == 'keep-alive' and self.standby_reader is None)
        if not park:
            await route.accept_relay(reader, writer, operation, lines)
            return
        self.standby_reader = reader
        try:
            if not await route.accept_relay(reader, writer, operation, lines, standby=True):
                return
            raw = await asyncio.wait_for(reader.readuntil(b'\r\n\r\n'), 7)
            if len(raw) > 2048:
                return
            follow = raw.decode('ascii').split('\r\n')
            if follow[0] != f'POST {self.path}stream HTTP/1.1':
                return
        finally:
            self.standby_reader = None
        # The fresh signed stream is checked on the same route, including the actor,
        # exact DNS permit, exit boot nonce, limits, and the original ClientHello.
        await route.accept_relay(reader, writer, 'stream', follow)

    async def maintain(self):
        spec = self.refresh()
        if not spec or (not self.listener and spec['role'] != 'egress'):
            return
        await self.capacity.refresh()
        for revision, job in list(self.checks.items()):
            if job.done():
                if not job.cancelled() and job.exception():
                    self.gateway_counts['probe_failed'] += 1
                del self.checks[revision]
        if self.capacity.remaining() < CHUNK:
            return
        if self.context is None and spec['role'] != 'ingress':
            self.context = ssl.create_default_context()
        now = time.monotonic()
        due = sorted(self.routes.values(), key=lambda route: route.next_probe)
        slots = min(8, max(PROBE_CONCURRENCY, (len(due) + 7) // 8))
        for route in due:
            if len(self.checks) >= slots or route.next_probe > now:
                break
            if route.revision in self.checks or not route.policy():
                continue
            route.listener = self.listener
            route.context = self.context
            self.checks[route.revision] = asyncio.create_task(route.probe())

    async def close(self):
        self.standby.close()
        for task in self.checks.values():
            task.cancel()
        await asyncio.gather(*self.checks.values(), return_exceptions=True)
        if self.traffic:
            await self.traffic.flush()

    def status(self):
        spec = self.refresh()
        state = self.listener_error or self.capacity.error or ('checking' if spec else 'waiting_for_evidence')
        ready_domains = set()
        ready = 0
        counts = self.gateway_counts.copy()
        reasons = Counter()
        changed = set()
        timings = {}
        for route in self.routes.values():
            if plan := route.policy():
                if route.dns_target_changed:
                    changed.add(plan['domain'])
                if route.ready(plan):
                    ready += 1
                    ready_domains.add(plan['domain'])
                elif self.capacity.remaining() < CHUNK:
                    reasons['quota_or_storage_unavailable'] += 1
                elif route.relay.failure:
                    reasons[route.relay.failure] += 1
                elif route.counts['destination_tls_failed'] and not route.destination(plan):
                    reasons['destination_tls_failed'] += 1
                else:
                    reasons['checking'] += 1
                counts.update(route.counts)
                for stage, (samples, total) in route.relay.timings.items():
                    n, ms = timings.get(stage, (0, 0))
                    timings[stage] = (n + samples, ms + total)
        return {'state': 'ready' if ready and not self.listener_error else state,
                'role': spec['role'] if spec else None, 'ready': ready, 'ready_domains': sorted(ready_domains), 'rules': len(self.plans),
                'connections': self.capacity.streams, 'stream_limit': spec['capacity']['streams'] if spec else None,
                'capacity_ready': bool(spec and self.capacity.remaining() >= CHUNK), 'counts': dict(counts), 'pending_reasons': dict(reasons),
                'recheck_dns_targets': sorted(changed), 'transport_timings': {
                    key: {'samples': count, 'mean_ms': round(total / count, 3)} for key, (count, total) in timings.items()},
                'relay_new_tls': self.standby.opened, 'relay_reused_tls': self.standby.reused, 'relay_standby_retries': self.standby.retried,
                'entry_payload_bytes': self.capacity.sent if spec and spec['role'] != 'egress' else None,
                'entry_traffic_bytes': self.traffic.status() if self.traffic else None,
                'host_daily_reserved_bytes': self.capacity.reserved if spec else 0}
