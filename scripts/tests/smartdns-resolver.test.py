import asyncio
import io
import sys
import tempfile
import time
import unittest
from pathlib import Path

import dns.edns
import dns.exception
import dns.flags
import dns.message
import dns.rcode
import dns.rrset

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
from smart_networks import Networks, build
from smart_policy import validate_resolver
from smart_resolver import InvalidResponse, SmartResolver, TransportFailure, ede_codes


def settings(evidence=()):
    return {'version': 1, 'site': 'iran', 'catalog_revision': 'test-1',
            'catalog': [{'id': 'first', 'address': '1.1.1.1', 'ecs': False},
                        {'id': 'second', 'address': '8.8.8.8', 'ecs': True}],
            'evidence': list(evidence), 'probe_name': 'example.com.', 'cache_entries': 2, 'cache_bytes': 65536}


def dns_reply(query, ttl=30, options=()):
    reply = dns.message.make_response(query)
    reply.use_edns(0, options=list(options))
    question = query.question[0]
    if question.rdtype == 28:
        reply.answer.append(dns.rrset.from_text(question.name, ttl, 'IN', 'AAAA', '2001:db8::2'))
    elif question.rdtype == 1:
        reply.answer.append(dns.rrset.from_text(question.name, ttl, 'IN', 'A', '192.0.2.5'))
    return reply


class SmartResolverTest(unittest.IsolatedAsyncioTestCase):
    def setUp(self):
        self.at = 1000
        self.calls = []
        self.failure = None
        self.delay = 0

    async def exchange(self, candidate, query, address):
        self.calls.append((candidate, query, address))
        if self.delay:
            await asyncio.sleep(self.delay)
        if self.failure is not None:
            outcome = self.failure(candidate, query)
            if outcome is not None:
                return outcome
        return dns_reply(query)

    def resolver(self, profile=(), asn=None, remote=False):
        def subnet(option, source, active, trusted):
            return option if option and not option.srclen else dns.edns.ECSOption(source, 24 if active else 0)

        return SmartResolver(settings(profile), self.exchange, lambda source: asn, subnet, remote=remote, clock=lambda: self.at)

    async def test_transport_failure_uses_one_backup_and_backoff(self):
        engine = self.resolver()

        def interrupted(candidate, query):
            if candidate.resolver == 'first':
                raise dns.exception.Timeout

        self.failure = interrupted
        for name in ('one', 'two'):
            result, _ = await engine.resolve(dns.message.make_query(f'{name}.example.com.', 'A'), None, '9.1.2.3')
            self.assertEqual(result.rcode(), dns.rcode.NOERROR)
            self.assertTrue(engine.last['failover'])
        self.assertEqual([c.resolver for c, _, _ in self.calls], ['first', 'second'] * 2)
        await engine.resolve(dns.message.make_query('three.example.com.', 'A'), None, '9.1.2.3')
        self.assertEqual([c.resolver for c, _, _ in self.calls[4:]], ['second'])
        self.at += 6
        self.failure = None
        await engine.resolve(dns.message.make_query('four.example.com.', 'A'), None, '9.1.2.3')
        self.assertEqual(self.calls[-1][0].resolver, 'first')

    async def test_independent_transport_fallback_cache_and_recovery(self):
        spec = settings() | {'cache_entries': 10}
        spec['catalog'].insert(1, {'id': 'same-provider', 'provider': 'first', 'address': '1.0.0.1', 'ecs': False})
        for blocked, expected in [
                (lambda c: c.resolver == 'first', ('remote', 'second')),
                (lambda c: c.resolver in ('first', 'same-provider'), ('remote', 'second')),
                (lambda c: c.route == 'local', ('remote', 'second')),
                (lambda c: c.route == 'remote', ('local', 'first'))]:
            engine = SmartResolver(spec, self.exchange, lambda _: None, lambda *args: None, remote=True, clock=lambda: self.at)
            self.failure = None
            warm = dns.message.make_query('warm.example.net', 'A')
            await engine.resolve(warm, None, '9.1.2.3')
            def outage(candidate, query):
                if blocked(candidate):
                    raise TransportFailure()
            self.failure = outage
            self.calls.clear()
            await engine.resolve(dns.message.make_query('cold.example.net', 'A'), None, '9.1.2.3')
            self.assertLessEqual(len(self.calls), 2)
            self.assertEqual((self.calls[-1][0].route, self.calls[-1][0].resolver), expected)
            await engine.resolve(dns.message.make_query('other.example.net', 'A'), None, '9.1.2.3')
            self.calls.clear()
            await engine.resolve(warm, None, '9.1.2.3')
            self.assertEqual(self.calls, [])
            self.assertEqual(engine.last['answer_source'], 'cache')
            self.failure = None
            self.at += 7
            await engine.resolve(dns.message.make_query('recovered.example.net', 'A'), None, '9.1.2.3')
            self.assertEqual(self.calls[-1][0].route, 'local')

    async def test_negative_and_security_replies_never_retry_other_resolvers(self):
        for rcode, error, kind in ((dns.rcode.NXDOMAIN, None, 'nxdomain'), (dns.rcode.SERVFAIL, None, 'servfail'),
                                  (dns.rcode.SERVFAIL, 6, 'dnssec'), (dns.rcode.REFUSED, 18, 'policy')):
            def reply(candidate, query):
                result = dns.message.make_response(query)
                options = [] if error is None else [dns.edns.GenericOption(15, error.to_bytes(2, 'big'))]
                result.use_edns(0, options=options)
                result.set_rcode(rcode)
                return result

            self.failure = reply
            engine = self.resolver()
            before = len(self.calls)
            result, _ = await engine.resolve(dns.message.make_query('security.example.com.', 'A'), None, '9.1.2.3')
            self.assertEqual(result.rcode(), rcode)
            self.assertEqual(engine.counters[kind], 1)
            self.assertEqual(len(self.calls), before + 1)
        def wrong(candidate, query):
            reply = dns_reply(query)
            reply.id ^= 1
            return reply

        self.failure = wrong
        engine = self.resolver()
        before = len(self.calls)
        with self.assertRaises(InvalidResponse):
            await engine.resolve(dns.message.make_query('wrong.example.com.', 'A'), None, '9.1.2.3')
        self.assertEqual(len(self.calls), before + 1)
        self.assertFalse(engine.cache.entries)

    async def test_temporary_servfail_has_an_independent_short_lifetime(self):
        engine = self.resolver()
        name = 'temporary.example.com.'
        original = dns.message.make_query(name, 'A')

        def temporary(candidate, query):
            reply = dns.message.make_response(query)
            reply.set_rcode(dns.rcode.SERVFAIL)
            return reply

        self.failure = temporary
        await engine.resolve(original, None, '9.1.2.3')
        repeated, _ = await engine.resolve(original, None, '9.1.2.3')
        self.assertEqual(repeated.rcode(), dns.rcode.SERVFAIL)
        self.assertEqual(engine.last['answer_source'], 'temporary')
        self.assertFalse(engine.cache.entries)
        self.assertEqual(len(self.calls), 1)
        self.assertEqual(engine.health['local', 'first'].servfails, 1)
        self.assertEqual(engine.health['local', 'first'].successes, 0)
        await engine.resolve(dns.message.make_query(name, 'AAAA'), None, '9.1.2.3')
        self.at += 5
        self.failure = None
        recovered, _ = await engine.resolve(original, None, '9.1.2.3')
        self.assertEqual(recovered.rcode(), dns.rcode.NOERROR)
        self.assertEqual(engine.last['answer_source'], 'upstream')
        self.assertEqual(len(self.calls), 3)

        def bogus(candidate, query):
            response = temporary(candidate, query)
            response.use_edns(0, options=[dns.edns.GenericOption(15, b'\x00\x06')])
            return response

        self.failure = bogus
        qsec = dns.message.make_query('bogus.example.com.', 'A', want_dnssec=True)
        await engine.resolve(qsec, None, '9.1.2.3')
        still_bogus, _ = await engine.resolve(qsec, None, '9.1.2.3')
        self.assertEqual(ede_codes(still_bogus), {6})
        self.assertEqual(len(self.calls), 4)

    async def test_ttl_and_negative_cache_segmentation(self):
        engine = self.resolver()
        qname = 'cache.example.com.'
        q4 = dns.message.make_query(qname, 'A')
        q6 = dns.message.make_query(qname, 'AAAA')
        await engine.resolve(q4, None, '9.1.2.3')
        self.at += 5
        answer, _ = await engine.resolve(q4, None, '9.1.2.3')
        self.assertEqual(answer.answer[0].ttl, 25)
        await engine.resolve(q6, None, '9.1.2.3')
        q4.flags |= dns.flags.CD
        await engine.resolve(q4, None, '9.1.2.3')
        self.assertEqual(len(self.calls), 3)
        self.assertEqual(len(engine.cache.entries), 2)
        self.at += 31
        await engine.resolve(q4, None, '9.1.2.3')
        self.assertEqual(len(self.calls), 4)

        def negative(candidate, query):
            answer = dns.message.make_response(query)
            answer.set_rcode(dns.rcode.NXDOMAIN if query.question[0].rdtype == 1 else dns.rcode.NOERROR)
            answer.authority.append(dns.rrset.from_text('example.com.', 150, 'IN', 'SOA',
                'ns.example.com. dns.example.com. 1 5 5 5 16'))
            return answer

        self.failure = negative
        engine = self.resolver()
        fresh, _ = await engine.resolve(q4, None, '9.1.2.3')
        self.assertEqual(fresh.authority[0].ttl, 16)
        await engine.resolve(q6, None, '9.1.2.3')
        self.at += 10
        nx, _ = await engine.resolve(q4, None, '9.1.2.3')
        nodata, _ = await engine.resolve(q6, None, '9.1.2.3')
        self.assertEqual(nx.authority[0].ttl, 6)
        self.assertEqual(nx.rcode(), dns.rcode.NXDOMAIN)
        self.assertEqual(nodata.rcode(), dns.rcode.NOERROR)
        self.assertEqual(nodata.authority[0].ttl, 6)
        self.at += 7
        await engine.resolve(q6, None, '9.1.2.3')
        self.assertEqual(len(self.calls), 7)

    async def test_negative_cache_uses_terminal_zone_alias_ttl_and_ecs(self):
        evidence = [{'asn': 64496, 'suffix': 'example.com.', 'type': 'A', 'route': 'local', 'resolver': 'second',
                     'ecs': True, 'expires': int(time.time()) + 120, 'attempts': 20, 'successes': 19}]
        for code in (dns.rcode.NXDOMAIN, dns.rcode.NOERROR):
            self.calls.clear()
            engine = self.resolver(evidence, asn=64496)
            query = dns.message.make_query('app.example.com.', 'A')
            def negative(candidate, question):
                response = dns.message.make_response(question)
                response.set_rcode(code)
                first = 'app.example.com.'
                # Deliberately return the chain in reverse wire order.
                response.answer.extend([dns.rrset.from_text('via.example.net.', 7, 'IN', 'CNAME', 'last.cdn.example.org.'),
                                        dns.rrset.from_text(first, 30, 'IN', 'CNAME', 'via.example.net.')])
                response.authority.append(dns.rrset.from_text('cdn.example.org.', 50, 'IN', 'SOA',
                    'ns.example.org. hostmaster.example.org. 1 2 3 4 12'))
                opt = question.options[0]
                response.use_edns(0, options=[dns.edns.ECSOption(opt.address, opt.srclen, 16)])
                return response
            self.failure = negative
            fresh, _ = await engine.resolve(query, None, '8.45.12.1')
            self.assertEqual(fresh.authority[0].ttl, 12)
            self.at += 3
            hit, _ = await engine.resolve(query, None, '8.45.82.1')
            self.assertEqual((hit.rcode(), hit.answer[0].ttl, hit.authority[0].ttl), (code, 4, 9))
            self.assertEqual(len(self.calls), 1)
            await engine.resolve(query, None, '8.46.12.1')
            self.assertEqual(len(self.calls), 2)
            self.at += 5
            await engine.resolve(query, None, '8.45.12.1')
            self.assertEqual(len(self.calls), 3)

    def test_negative_cache_rejects_cycles_unrelated_soa_and_contradictory_answers(self):
        from smart_resolver import lifetime

        query = dns.message.make_query('app.example.com.', 'A')
        def age(target, zone, extra=(), minimum=8):
            response = dns.message.make_response(query)
            response.set_rcode(dns.rcode.NXDOMAIN)
            response.answer = [dns.rrset.from_text('app.example.com.', 30, 'IN', 'CNAME', target), *extra]
            response.authority = [dns.rrset.from_text(zone, 12, 'IN', 'SOA', f'ns.example. h.example. 1 2 3 4 {minimum}')]
            return lifetime(response)
        self.assertEqual(age('app.example.com.', 'example.com.'), 0)
        self.assertEqual(age('app.other.net.', 'example.com.'), 0)
        self.assertEqual(age('app.other.net.', 'other.net.', [dns.rrset.from_text('app.other.net.', 30, 'IN', 'A', '192.0.2.1')]), 0)
        self.assertEqual(age('app.other.net.', 'other.net.', minimum=0), 0)
        self.assertEqual(age('app.other.net.', 'other.net.'), 8)

    async def test_scoped_ecs_only_shares_within_compatible_prefix(self):
        evidence = [{'asn': 64496, 'suffix': 'example.com.', 'type': 'A', 'route': 'local', 'resolver': 'second',
                     'ecs': True, 'expires': int(time.time()) + 60, 'attempts': 20, 'successes': 19}]
        engine = self.resolver(evidence, asn=64496)

        def scoped(candidate, query):
            option, = query.options
            return dns_reply(query, options=[dns.edns.ECSOption(option.address, option.srclen, min(16, option.srclen))])

        self.failure = scoped
        query = dns.message.make_query('cdn.example.com.', 'A')
        await engine.resolve(query, None, '8.45.12.21')
        answer, subnet = await engine.resolve(query, None, '8.45.88.35')
        self.assertEqual(len(self.calls), 1)
        self.assertEqual(engine.last['answer_source'], 'cache')
        self.assertEqual(answer.options[0].addrdata, subnet.addrdata)
        self.assertEqual(answer.options[0].scopelen, 16)
        await engine.resolve(query, None, '8.46.12.21')
        await engine.resolve(query, dns.edns.ECSOption('0.0.0.0', 0), '8.45.12.21')
        self.assertEqual(len(self.calls), 3)

        def mismatched(candidate, query):
            return dns_reply(query, options=[dns.edns.ECSOption('8.51.62.0', 24)])

        self.failure = mismatched
        bad = dns.message.make_query('mismatch.example.com.', 'A')
        for _ in range(2):
            with self.assertRaises(InvalidResponse):
                await engine.resolve(bad, None, '8.45.12.21')
        self.assertEqual(len(self.calls), 5)

    async def test_every_waiter_owns_its_rrsets_and_cache_preserves_all_sections(self):
        engine = self.resolver()
        self.delay = .01
        observed = []
        def complete(candidate, request):
            result = dns_reply(request)
            result.authority.append(dns.rrset.from_text('example.com.', 70, 'IN', 'NS', 'ns.example.com.'))
            result.additional.append(dns.rrset.from_text('ns.example.com.', 80, 'IN', 'A', '192.0.2.4'))
            observed.append(result)
            return result
        self.failure = complete
        query = dns.message.make_query('same.example.com', 'A')
        first, second = await asyncio.gather(*(engine.resolve(query, None, '9.1.2.3') for _ in range(2)))
        for section in first[0].sections[1:]:
            section[0].ttl = 0
            section[0].clear()
            section.clear()
        cached, _ = await engine.resolve(query, None, '9.1.2.3')
        for reply in [observed[0], second[0], cached]:
            self.assertEqual([section[0].ttl for section in reply.sections[1:]], [30, 70, 80])
            self.assertTrue(all(len(section[0]) == 1 for section in reply.sections[1:]))
        self.assertEqual(len(observed), 1)

    async def test_coalescing_and_ttl_zero(self):
        engine = self.resolver()
        self.delay = .02
        query = dns.message.make_query('shared.example.com.', 'A')
        await asyncio.gather(*(engine.resolve(query, None, '9.1.2.3') for _ in range(25)))
        self.assertEqual(len(self.calls), 1)
        self.assertEqual(engine.counters['coalesced'], 24)
        self.assertFalse(engine.pending)
        query = dns.message.make_query('temporary.example.com.', 'A')
        self.failure = lambda candidate, request: dns_reply(request, ttl=0)
        for _ in range(2):
            await engine.resolve(query, None, '9.1.2.3')
        self.assertEqual(len(self.calls), 3)

    async def test_reviewed_rules_use_network_priority_verified_hosts_and_wall_clock_expiry(self):
        expires = int(time.time()) + 60
        common = {'asn': 64496, 'suffix': 'sample.net', 'type': 'A', 'route': 'local', 'resolver': 'second',
                  'ecs': False, 'expires': expires, 'attempts': 20, 'successes': 20}
        broad = common | {'rule_id': 1, 'match': 'suffix', 'apex': False, 'verified_names': ['one.sample.net', 'two.sample.net']}
        exact = common | {'rule_id': 2, 'match': 'exact', 'suffix': 'one.sample.net', 'resolver': 'first'}
        other = common | {'rule_id': 3, 'match': 'wildcard', 'asn': 64497, 'verified_names': ['one.sample.net']}
        validate_resolver(settings([broad, exact, other]))
        engine = self.resolver([broad, exact, other], asn=64496)
        one, two, close, uncovered = [dns.message.make_query(name, 'A') for name in
            ('one.sample.net', 'two.sample.net', 'onesample.net', 'nested.two.sample.net')]
        self.assertEqual(engine.preference(one, 64496)[0].rule, 2)
        self.assertEqual(engine.preference(two, 64496)[0].rule, 1)
        self.assertEqual(engine.preference(one, 64497)[0].rule, 3)
        for query, asn in ((one, None), (two, 64497), (close, 64496), (uncovered, 64496)):
            self.assertEqual(engine.preference(query, asn)[0].rule, 0)
        await engine.resolve(one, None, '9.1.2.3')
        exact['expires'] = expires - 180
        self.assertEqual(engine.preference(one, 64496)[0].rule, 1)
        broad['expires'] = expires - 180
        await engine.resolve(one, None, '9.1.2.3')
        self.assertEqual([call[0].rule for call in self.calls], [2, 0])

    async def test_diagnostic_pin_does_not_punish_ordinary_health_or_share_its_cache(self):
        engine = self.resolver()
        variant = {'route': 'local', 'resolver': 'first', 'ecs': False}
        query = dns.message.make_query('lab.sample.net', 'A')
        trace = {}
        def timeout(*_):
            raise dns.exception.Timeout

        self.failure = timeout
        for _ in range(3):
            with self.assertRaisesRegex(TransportFailure, 'automatic_dns_unavailable'):
                await engine.resolve(query, None, '9.1.2.3', variant=variant, trace=trace)
        self.assertEqual(engine.health[('local', 'first')].failures, 0)
        self.assertEqual(len(self.calls), 3)
        self.failure = None
        await engine.resolve(query, None, '9.1.2.3', variant=variant, trace=trace)
        await engine.resolve(query, None, '9.1.2.3', variant=variant, trace=trace)
        self.assertEqual(trace['answer_source'], 'cache')
        await engine.resolve(query, None, '9.1.2.3')
        self.assertEqual(engine.last['answer_source'], 'upstream')
        self.assertEqual(len(self.calls), 5)

    async def test_health_review_has_minimum_samples_and_hysteresis(self):
        engine = self.resolver()
        first = engine.health['local', 'first']
        second = engine.health['local', 'second']
        for _ in range(8):
            first.success(125)
        for _ in range(7):
            second.success(45)
        self.at += 120
        engine.review()
        self.assertEqual(engine.order[0], 'first')
        second.success(45)
        engine.review()
        self.assertEqual(engine.order[0], 'first')
        self.at += 181
        engine.review()
        self.assertEqual(engine.order[0], 'first')
        self.assertEqual(engine.challenger, 'second')
        self.at += 181
        engine.review()
        self.assertEqual(engine.order[0], 'first')
        second.success(44)
        self.at += 181
        engine.review()
        self.assertEqual(engine.order[0], 'second')
        for _ in range(24):
            first.success(2)
        self.at += 181
        engine.review()
        self.assertEqual(engine.order[0], 'second')
        self.assertEqual(engine.counters['resolver_promotions'], 1)
        await engine.probe()
        self.assertEqual(self.calls[-1][1].question[0].name.to_text(), 'example.com.')
        self.assertFalse(self.calls[-1][1].options)


class NetworkTableTest(unittest.TestCase):
    def test_local_asn_lookup_and_reject_overlapping_snapshot(self):
        validate_resolver(settings())
        bad = settings()
        bad['catalog'][1]['address'] = '127.0.0.1'
        with self.assertRaises(ValueError):
            validate_resolver(bad)
        with tempfile.TemporaryDirectory() as temp:
            file = Path(temp) / 'asn.sqlite3'
            rows = (b'8.1.2.0\t8.1.2.255\t64496\tZZ\tExample operator\n'
                    b'2001:db8::\t2001:db8::ffff\t64497\tZZ\tExample IPv6\n')
            provenance = {'source_modified_at': int(time.time()), 'archive_sha256': 'a' * 64}
            build(io.BytesIO(rows), file, time.monotonic() + 1, minimum_rows=2, **provenance)
            networks = Networks(file)
            self.addCleanup(networks.close)
            self.assertEqual(networks.lookup('8.1.2.30'), (64496, 'Example operator'))
            self.assertEqual(networks.lookup('2001:db8::32'), (64497, 'Example IPv6'))
            self.assertIsNone(networks.lookup('8.1.3.0'))
            with self.assertRaisesRegex(ValueError, 'Invalid ASN snapshot range'):
                build(io.BytesIO(rows + rows), Path(temp) / 'bad.sqlite3', time.monotonic() + 1,
                      minimum_rows=2, **provenance)


if __name__ == '__main__':
    unittest.main()
