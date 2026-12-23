"""Bounded forwarding, scoped DNS caching and resolver selection for Smart DNS."""

import asyncio
import ipaddress
import time
from collections import Counter, OrderedDict, deque
from copy import copy
from dataclasses import dataclass, field
from smart_policy import MATCH_ORDER, matches

import dns.edns
import dns.exception
import dns.flags
import dns.message
import dns.rcode
import dns.rdatatype

DNSSEC_ERRORS = {5, 6, 7, 8, 9, 10, 11, 12, 25, 27}
POLICY_ERRORS = {15, 16, 17, 18, 20}
TEMPORARY_SECONDS = 5
TEMPORARY_LIMIT = 256


class TransportFailure(Exception):
    """A DNS exchange did not complete, as opposed to a negative DNS result."""


class InvalidResponse(Exception):
    """The peer returned a response which cannot be trusted or represented."""


def ecs_options(message):
    return [option for option in message.options if isinstance(option, dns.edns.ECSOption)]


def network_key(option, scope=None):
    if option is None:
        return None
    length = option.srclen if scope is None else scope
    network = ipaddress.ip_network((ipaddress.ip_address(option.address), length), strict=False)
    # A nonzero request answered with scope /0 must not share with an explicit ECS opt-out.
    return (option.family, bool(option.srclen), length, int(network.network_address))


def matching_ecs(reply, sent_ecs):
    options = ecs_options(reply)
    if not options:
        return None
    if sent_ecs is None or len(options) != 1:
        raise InvalidResponse('Unexpected response subnet.')
    option = options[0]
    if (option.family, option.srclen, option.addrdata) != (sent_ecs.family, sent_ecs.srclen, sent_ecs.addrdata):
        raise InvalidResponse('Mismatched response subnet.')
    return option


def answer_cache_scope(reply, sent_ecs):
    option = matching_ecs(reply, sent_ecs)
    if option and option.scopelen > option.srclen:
        raise InvalidResponse('Unusable response subnet scope.')
    return network_key(sent_ecs, option.scopelen if option else None)


def negative_authority(reply):
    """Identify a proof of nonexistence for the terminal name of this question."""
    if len(reply.question) != 1:
        return True, None
    question = reply.question[0]
    name = question.name
    if len(reply.answer) == 1 and reply.rcode() == dns.rcode.NOERROR:
        rr = reply.answer[0]
        if rr.name == name and rr.rdclass == question.rdclass and rr.rdtype == question.rdtype and len(rr):
            return False, None
    aliases = {}
    answers = set()
    for rrset in reply.answer:
        if rrset.rdclass != question.rdclass:
            continue
        if rrset.rdtype == question.rdtype or question.rdtype == dns.rdatatype.ANY:
            answers.add(rrset.name)
        if rrset.rdtype == dns.rdatatype.CNAME:
            if len(rrset) != 1 or rrset.name in aliases:
                return True, None
            aliases[rrset.name] = rrset[0].target
    visited = set()
    while name in aliases and question.rdtype not in (dns.rdatatype.CNAME, dns.rdatatype.ANY):
        if name in visited or len(visited) >= 32 or name in answers:
            return True, None
        visited.add(name)
        name = aliases[name]
    if name in answers:
        return (reply.rcode() == dns.rcode.NXDOMAIN), None
    zones = (rr for rr in reply.authority if rr.rdtype == dns.rdatatype.SOA and rr.rdclass == question.rdclass
             and len(rr) == 1 and name.is_subdomain(rr.name))
    return True, max(zones, key=lambda rr: len(rr.name), default=None)


def lifetime(reply):
    if reply.flags & dns.flags.TC or reply.rcode() not in (dns.rcode.NOERROR, dns.rcode.NXDOMAIN):
        return 0
    negative, soa = negative_authority(reply)
    if negative and soa is None:
        return 0
    return min([min(3600, soa[0].minimum) if soa is not None else 3600] + [rrset.ttl for section in (reply.answer, reply.authority, reply.additional) for rrset in section])


def independent_reply(message):
    result = copy(message)
    result.sections = [[rrset.copy() for rrset in section] for section in message.sections]
    result.index = None
    return result


class AnswerCache:
    def __init__(self, max_entries, max_bytes, clock=time.monotonic):
        self.entries = OrderedDict()
        self.scopes = {1: set(), 2: set()}
        self.max_entries = max_entries
        self.max_bytes = max_bytes
        self.bytes = 0
        self.clock = clock

    def get(self, key, option):
        fields = [network_key(option)]
        if option and option.srclen:
            fields.extend(network_key(option, length) for length in sorted(self.scopes[option.family], reverse=True)
                          if length < option.srclen)
        for scope in fields:
            identity = (key, scope)
            hit = self.entries.get(identity)
            if not hit:
                continue
            packet, stored, ttl, _ = hit
            elapsed = self.clock() - stored
            if elapsed >= ttl:
                self.discard(identity)
                continue
            self.entries.move_to_end(identity)
            reply = dns.message.from_wire(packet)
            if option and ecs_options(reply):
                # Echo only the current authorized subnet, retaining the verified response scope.
                reply.use_edns(0, reply.ednsflags, reply.payload,
                    options=[dns.edns.ECSOption(option.address, option.srclen, scope[2])])
            for section in (reply.answer, reply.authority, reply.additional):
                for rrset in section:
                    rrset.ttl = max(0, int(rrset.ttl - elapsed))
            return reply
        return None

    def put(self, key, option, reply):
        ttl = lifetime(reply)
        if not ttl or failure_kind(reply) in ('dnssec', 'policy'):
            return
        try:
            scope = answer_cache_scope(reply, option)
            packet = reply.to_wire(max_size=65535)
        except (InvalidResponse, dns.exception.DNSException, ValueError):
            return
        size = len(packet) + len(key[3].to_wire()) + 512
        if size > min(65536, self.max_bytes):
            return
        identity = (key, scope)
        self.discard(identity)
        while len(self.entries) >= self.max_entries or self.bytes + size > self.max_bytes:
            self.discard(next(iter(self.entries)))
        self.entries[identity] = (packet, self.clock(), ttl, size)
        self.bytes += size
        if scope:
            self.scopes[scope[0]].add(scope[2])

    def discard(self, identity):
        if item := self.entries.pop(identity, None):
            self.bytes -= item[3]


@dataclass(frozen=True)
class Candidate:
    route: str
    resolver: str
    reason: str = 'bootstrap'
    ecs: bool = False
    rule: int = 0


@dataclass
class Health:
    successes: int = 0
    failures: int = 0
    servfails: int = 0
    other_dns_errors: int = 0
    streak: int = 0
    retry_after: float = 0
    latency_ms: float = 0
    recent: deque = field(default_factory=lambda: deque(maxlen=24))

    def success(self, latency):
        self.successes += 1
        self.recent.append(True)
        self.latency_ms = self.latency_ms * .8 + latency * .2 if self.latency_ms else latency

    def failure(self, now):
        self.failures += 1
        self.recent.append(False)
        self.streak = min(10, self.streak + 1)
        if self.streak >= 2:
            self.retry_after = now + min(120, 5 * 2 ** (self.streak - 2))

    def rate(self):
        return sum(self.recent) / len(self.recent) if len(self.recent) >= 8 else None


def ede_codes(reply):
    codes = {int.from_bytes(option.data[:2], 'big') for option in reply.options
             if int(option.otype) == 15 and len(getattr(option, 'data', b'')) >= 2}
    codes.update(int(option.code) for option in reply.options if int(option.otype) == 15 and hasattr(option, 'code'))
    return codes


def failure_kind(reply):
    codes = ede_codes(reply)
    if codes & DNSSEC_ERRORS:
        return 'dnssec'
    if codes & POLICY_ERRORS or reply.rcode() == dns.rcode.REFUSED:
        return 'policy'
    return {dns.rcode.SERVFAIL: 'servfail', dns.rcode.NXDOMAIN: 'nxdomain', dns.rcode.NOERROR: 'answer'}.get(
        reply.rcode(), 'dns_error')


class SmartResolver:
    def __init__(self, policy, exchange, network, make_ecs, *, remote=False, clock=time.monotonic, scope=None):
        self.policy = policy
        self.catalog = {row['id']: row for row in policy['catalog']}
        self.exchange = exchange
        self.lookup_network = network
        self.network_scope = scope
        self.make_ecs = make_ecs
        self.remote = remote
        self.clock = clock
        self.cache = AnswerCache(policy['cache_entries'], policy['cache_bytes'], clock)
        self.temporary = OrderedDict()
        self.pending = {}
        self.health = {(route, name): Health() for route in (('local', 'remote') if remote else ('local',))
                       for name in self.catalog}
        self.failed_at = {}
        self.counters = Counter()
        self.last = {}
        self.probe_index = 0
        self.order = list(self.catalog)
        self.review_after = clock() + 120
        self.hold_until = 0
        self.challenger = None
        self.challenger_samples = 0

    def preference(self, query, asn, source=None):
        question = query.question[0]
        name = question.name.to_text(omit_final_dot=True).lower()
        kind = dns.rdatatype.to_text(question.rdtype)
        now = time.time()
        eligible = []
        scope = None
        looked_up = False
        if asn:
            for row in self.policy['evidence']:
                suffix = row['suffix'].lower().rstrip('.')
                if (row['asn'] == asn and row['expires'] > now and row['successes'] * 10 >= row['attempts'] * 9
                        and row['type'] in ('*', kind) and matches(name, suffix, row.get('match', 'suffix'), row.get('apex', True))
                        and (not row.get('verified_names') or name in row['verified_names'])
                        and (row['route'] == 'local' or self.remote)):
                    if row.get('network'):
                        if not looked_up:
                            scope = self.network_scope(source) if self.network_scope and source else None
                            looked_up = True
                        if row['network'] != scope:
                            continue
                    eligible.append(row)
        eligible.sort(key=lambda x: (not x.get('network'), MATCH_ORDER[x.get('match', 'suffix')], -len(x['suffix'].rstrip('.')),
                                    x['type'] == '*', not x.get('rule_id'), -x['successes'] / x['attempts'], -x['attempts']))
        wanted = [Candidate(row['route'], row['resolver'], 'reviewed-network-evidence', row['ecs'], row.get('rule_id', 0))
                  for row in eligible]
        wanted.extend(Candidate('local', name, 'dns-health' if name != next(iter(self.catalog)) and name == self.order[0]
                                else 'bootstrap') for name in self.order)
        if self.remote:
            wanted.extend(Candidate('remote', name, 'foreign-transport-fallback') for name in self.catalog)
        seen = set()
        ordered = []
        for candidate in wanted:
            pair = (candidate.route, candidate.resolver)
            if pair not in seen:
                ordered.append(candidate)
            seen.add(pair)
        return ordered

    def provider(self, candidate):
        return self.catalog[candidate.resolver].get('provider', candidate.resolver)

    def cooling(self, candidate):
        if self.health[candidate.route, candidate.resolver].retry_after > self.clock():
            return True
        threshold = self.clock() - TEMPORARY_SECONDS
        failures = [name for (route, name), at in self.failed_at.items()
                    if route == candidate.route and at > threshold]
        providers = [self.catalog[name].get('provider', name) for name in failures]
        return len(set(providers)) >= 2 or providers.count(self.provider(candidate)) >= 2

    def attempt_order(self, candidates):
        # An alternate site and provider avoid a shared local transport failure.
        first, *others = candidates
        backup = sorted(others, key=lambda c: (c.route == first.route, self.provider(c) == self.provider(first)))
        return [first, *backup]

    async def resolve(self, query, option, source, *, relay_resolver=None, variant=None, trace=None):
        asn = self.lookup_network(source) if (self.policy['evidence'] or trace is not None) and not relay_resolver else None
        if trace is not None:
            trace['asn'] = asn
        if relay_resolver:
            candidates = [Candidate('local', relay_resolver, 'authenticated-relay', True)]
        elif variant:
            if (variant['route'], variant['resolver']) not in self.health:
                raise TransportFailure('diagnostic_variant_unavailable')
            candidates = [Candidate(variant['route'], variant['resolver'], 'diagnostic-variant', variant['ecs'])]
        else:
            candidates = self.preference(query, asn, source)
        attempts = 1 if relay_resolver or variant else 2
        pinned = bool(relay_resolver or variant)
        cooled = set() if pinned or not self.failed_at else {candidate for candidate in candidates if self.cooling(candidate)}
        available = [candidate for candidate in candidates if candidate not in cooled]
        # Consult a cooled route's own compatible cache before making another exchange.
        # A higher priority live evidence rule always gets first choice.
        preferred = candidates.index(available[0]) if available else len(candidates)
        early = [c for position, c in enumerate(candidates) if c in cooled
                 and (position < preferred or (available and c.rule == available[0].rule))]
        ordered = early + (self.attempt_order(available) if available else []) + [c for c in candidates if c in cooled and c not in early]
        index = 0
        for candidate in ordered:
            provider = self.catalog[candidate.resolver]
            ecs = self.make_ecs(option, source, candidate.ecs, bool(relay_resolver)) if provider['ecs'] else None
            if trace is not None:
                trace.update(resolver=candidate.resolver, route=candidate.route, ecs=bool(ecs and ecs.srclen))
            try:
                if candidate in cooled or index >= attempts:
                    reply = self.cache.get(self.cache_key(query, candidate), ecs)
                    if reply is None:
                        continue
                    self.counters['cache_hit'] += 1
                    source_kind = 'cache'
                else:
                    reply, source_kind = await self.forward(query, candidate, ecs)
            except TransportFailure:
                self.counters['transport_failure'] += 1
                index += 1
                continue
            except InvalidResponse:
                self.counters['invalid_response'] += 1
                self.last = {'resolver': candidate.resolver, 'route': candidate.route, 'site': self.policy['site'],
                             'reason': 'invalid-reply', 'failover': bool(index)}
                raise
            self.last = {'resolver': candidate.resolver, 'route': candidate.route, 'site': self.policy['site'],
                         'resolved_at': 'foreign' if candidate.route == 'remote' else self.policy['site'],
                         'ecs': bool(ecs and ecs.srclen), 'answer_source': source_kind, 'reason': candidate.reason,
                         'confidence': 'measured-network' if candidate.reason == 'reviewed-network-evidence' else 'dns-only',
                         'failover': bool(index)}
            if trace is not None:
                trace.update(self.last)
            self.counters[failure_kind(reply)] += 1
            if index:
                self.counters['failover'] += 1
            return reply, ecs
        self.last = {'site': self.policy['site'], 'reason': 'transport-unavailable', 'failover': len(candidates) > 1,
                     'resolver': candidates[0].resolver if candidates else None,
                     'route': candidates[0].route if candidates else None, 'ecs': False, 'answer_source': None}
        raise TransportFailure('automatic_dns_unavailable')

    def cache_key(self, query, candidate):
        question = query.question[0]
        return (self.policy['catalog_revision'], candidate.route, candidate.resolver, question.name.canonicalize(),
               question.rdclass, question.rdtype, query.flags & (dns.flags.CD | dns.flags.RD), bool(query.ednsflags & dns.flags.DO),
               self.policy.get('rules_revision', 0), candidate.rule, candidate.reason == 'diagnostic-variant')

    async def forward(self, query, candidate, option):
        key = self.cache_key(query, candidate)
        if cached := self.cache.get(key, option):
            self.counters['cache_hit'] += 1
            return cached, 'cache'
        self.counters['cache_miss'] += 1
        identity = (key, network_key(option))
        if item := self.temporary.get(identity):
            expires, codes = item
            if expires > self.clock():
                reply = dns.message.make_response(query)
                reply.set_rcode(dns.rcode.SERVFAIL)
                if codes:
                    reply.use_edns(0, options=[dns.edns.GenericOption(15, code.to_bytes(2, 'big')) for code in codes])
                self.counters['temporary_hit'] += 1
                return reply, 'temporary'
            del self.temporary[identity]
        if identity in self.pending:
            self.counters['coalesced'] += 1
        else:
            self.pending[identity] = asyncio.create_task(self.fetch(key, identity, candidate, query, option))
            self.pending[identity].add_done_callback(lambda task: task.exception() if not task.cancelled() else None)
        reply = await asyncio.shield(self.pending[identity])
        return independent_reply(reply), 'upstream'

    async def fetch(self, key, identity, candidate, request, option):
        try:
            reply = await self.exchange_once(candidate, request, option)
            if reply.rcode() == dns.rcode.SERVFAIL and failure_kind(reply) in ('servfail', 'dnssec'):
                self.temporary[identity] = (self.clock() + TEMPORARY_SECONDS, tuple(sorted(ede_codes(reply)))[:4])
                if len(self.temporary) > TEMPORARY_LIMIT:
                    self.temporary.popitem(last=False)
            else:
                self.cache.put(key, option, reply)
            return reply
        finally:
            self.pending.pop(identity, None)

    async def exchange_once(self, candidate, request, option, *, probe=False):
        question = request.question[0]
        query = dns.message.make_query(question.name, question.rdtype, question.rdclass, use_edns=0, payload=1232,
            want_dnssec=bool(request.ednsflags & dns.flags.DO), options=[option] if option is not None else None)
        query.flags = request.flags & (dns.flags.RD | dns.flags.CD)
        health = None if candidate.reason == 'diagnostic-variant' else self.health[(candidate.route, candidate.resolver)]
        start = self.clock()
        self.counters['upstream_remote' if candidate.route == 'remote' else 'upstream_local'] += 1
        try:
            reply = await self.exchange(candidate, query, self.catalog[candidate.resolver]['address'])
        except (dns.exception.Timeout, asyncio.TimeoutError, OSError, TransportFailure) as error:
            if health is not None:
                health.failure(self.clock())
                self.failed_at[candidate.route, candidate.resolver] = self.clock()
            raise TransportFailure('dns_transport_failure') from error
        except dns.exception.DNSException as error:
            raise InvalidResponse('Malformed upstream response.') from error
        if not query.is_response(reply) or reply.flags & dns.flags.TC or reply.rcode() >= 16:
            raise InvalidResponse('Unusable DNS response.')
        matching_ecs(reply, option)
        kind = failure_kind(reply)
        if health is not None:
            self.failed_at.pop((candidate.route, candidate.resolver), None)
            health.streak = 0
            health.retry_after = 0
            if kind == 'servfail':
                health.servfails += 1
            if kind == 'dns_error':
                health.other_dns_errors += 1
            if kind in ('answer', 'nxdomain'):
                health.success((self.clock() - start) * 1000)
            elif probe or kind in ('servfail', 'dns_error'):
                # A valid error is not a transport outage. Policy errors are name-specific.
                health.recent.append(False)
        if kind in ('answer', 'nxdomain'):
            _, soa = negative_authority(reply)
            if soa is not None and soa.ttl > soa[0].minimum:
                adjusted = soa.copy()
                adjusted.ttl = soa[0].minimum
                reply = copy(reply)
                reply.sections = list(reply.sections)
                reply.authority = [adjusted if item is soa else item for item in reply.authority]
                reply.index = None
        return reply

    async def probe(self):
        pairs = list(self.health)
        # Recover one backed-off path, otherwise take one sample per interval.
        now = self.clock()
        eligible = [pair for pair in pairs if self.health[pair].retry_after <= now]
        if not eligible:
            return
        route, name = eligible[self.probe_index % len(eligible)]
        self.probe_index += 1
        self.counters['probes'] += 1
        request = dns.message.make_query(self.policy['probe_name'], 'A')
        try:
            await self.exchange_once(Candidate(route, name), request, None, probe=True)
        except (TransportFailure, InvalidResponse, dns.exception.DNSException, ValueError):
            pass
        self.review()

    def review(self):
        now = self.clock()
        if now < max(self.review_after, self.hold_until):
            return
        self.review_after = now + 180
        current = self.health['local', self.order[0]]
        rate = current.rate()
        previous = self.challenger
        self.challenger = None
        if rate is None:
            return
        for name in self.order[1:]:
            candidate = self.health['local', name]
            recent = candidate.rate()
            if recent is None or candidate.retry_after > now or recent < .9:
                continue
            if (recent - rate >= .2 or (recent >= rate
                    and current.latency_ms > max(candidate.latency_ms * 1.75, candidate.latency_ms + 40))):
                if name == previous and candidate.successes > self.challenger_samples:
                    self.order.remove(name)
                    self.order.insert(0, name)
                    self.hold_until = now + 600
                    self.counters['resolver_promotions'] += 1
                else:
                    self.challenger = name
                    self.challenger_samples = candidate.successes
                break

    def stats(self):
        while self.temporary and next(iter(self.temporary.values()))[0] <= self.clock():
            self.temporary.popitem(last=False)
        domains = {}
        for (route, resolver), last_failure in self.failed_at.items():
            if last_failure > self.clock() - TEMPORARY_SECONDS:
                provider = self.catalog[resolver].get('provider', resolver)
                peers = domains.setdefault(route, {})
                peers[provider] = peers.get(provider, 0) + 1
        wall = time.time()
        return {'active_rules': sum(row['expires'] > wall for row in self.policy['evidence']),
                'recent_transport_failures': domains, 'catalog_revision': self.policy['catalog_revision'], 'rules_revision': self.policy.get('rules_revision', 0),
                'last': self.last, 'counts': dict(self.counters),
                'selection': {'preferred': self.order[0], 'challenger': self.challenger,
                              'cooldown_seconds': max(0, int(self.hold_until - self.clock()))},
                'cache': {'entries': len(self.cache.entries), 'bytes_budget_used': self.cache.bytes,
                          'temporary_entries': len(self.temporary)},
                'health': {f'{route}/{resolver}': {'successes': health.successes, 'transport_failures': health.failures,
                            'servfails': health.servfails, 'other_dns_errors': health.other_dns_errors, 'dns_success_rate': health.rate(),
                            'backoff_seconds': max(0, int(health.retry_after - self.clock())),
                            'dns_exchange_ms': round(health.latency_ms, 2)} for (route, resolver), health in self.health.items()}}
