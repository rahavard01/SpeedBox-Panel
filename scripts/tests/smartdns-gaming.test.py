import asyncio
import sys
import tempfile
import time
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import dns.flags
import dns.message
import dns.rrset

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import host
import smart_gaming as gaming
from smart_proxy import CHUNK, Denied, proof
from smart_resolver import SmartResolver

KEY = 'a' * 64
DOMAIN = 'login.ea.com'
SOURCE = '1.2.3.4'
ORIGIN = '8.8.4.4'
ENTRY = '9.9.9.9'
ASN = 44244
LIMITS = {'rules': 16, 'streams': 4, 'user_streams': 1, 'day_bytes': 4 * 2 ** 20, 'user_bytes': 2 ** 20, 'rate': 2048 * 1024}


def policy(role='local', domain=DOMAIN, **rule_fields):
    end = int(time.time()) + 150
    rule = {'domain': domain, 'owner': 'ea', 'purpose': 'authentication', 'asn': ASN, 'network': gaming.network_scope(SOURCE, KEY),
            'targets': [ORIGIN], 'identity': '7' * 64, 'revision': 'b' * 32, 'key': 'c' * 64, 'until': end} | rule_fields
    fleet = {'version': 1, 'id': 'd' * 32, 'role': role, 'until': end, 'capacity': LIMITS.copy(), 'rules': [rule]}
    if role != 'egress':
        fleet |= {'listen': ENTRY, 'scope_key': KEY}
    return {'gaming_verified': {DOMAIN: {'identity': '7' * 64, 'owner': 'ea', 'category': 'authentication'}}, 'gaming_proxy': fleet, 'gaming_service': True, 'proxy_listener': True, 'valid_until': end, 'doh_host': 'doh.speedbox.example',
            'config': {'upstream': None}, 'relay_token_hash': 'f' * 64 if role == 'egress' else None}


class GamingPolicy(unittest.TestCase):
    def test_every_role_rejects_non_gaming_unknown_shared_and_private_targets(self):
        blocked = ['auth.instagram.com', 'login.youtube.com', 'login.telegram.org', 'auth.cloudfront.net', 'auth.unknown.example',
                   'login.ea.com.cloudflare.net', 'login.origin.com.download.example', '*.ea.com', 'download.auth.ea.com']
        for role in ('local', 'ingress', 'egress'):
            for name in [DOMAIN] + blocked:
                config = policy(role, name) | ({'relay_upstream': {'address': '127.0.0.1'}} if role == 'ingress' else {})
                if name == DOMAIN:
                    gaming.validate(config['gaming_proxy'], config, time.time())
                else:
                    with self.subTest(role=role, name=name), self.assertRaises(Denied):
                        gaming.validate(config['gaming_proxy'], config, time.time())
            for address in ['168.63.129.16', '169.254.169.254', '10.1.1.1', '127.2.3.4', '::1', '224.1.1.1']:
                config = policy(role, targets=[address]) | ({'relay_upstream': {'address': '127.0.0.1'}} if role == 'ingress' else {})
                with self.subTest(role=role, address=address), self.assertRaises(ValueError):
                    gaming.validate(config['gaming_proxy'], config, time.time())

    def test_service_wide_rule_requires_a_live_grant_but_no_network_classification(self):
        now = int(time.time())
        grants = {
            SOURCE: {'generation': '1' * 32, 'expires': now + 60, 'subject': 1},
            '4.2.2.1': {'generation': '2' * 32, 'expires': now + 60, 'subject': 2},
        }
        with tempfile.TemporaryDirectory() as tmp:
            data = policy(asn=None, network=None)
            fleet = gaming.Gaming(lambda: data, grants.get, lambda ip: ASN if ip == SOURCE else None, Path(tmp), None)
            fleet.refresh()
            route = next(iter(fleet.routes.values()))
            plan = route.policy()
            self.assertEqual(fleet.names[DOMAIN][(None, None)], plan['revision'])
            self.assertIsNotNone(fleet.authorize(plan, SOURCE))
            self.assertIsNotNone(fleet.authorize(plan, '4.2.2.1'))
            self.assertIsNone(fleet.authorize(plan, '1.1.1.1'))
            fleet.listener = route.listener = True
            asyncio.run(fleet.capacity.refresh())
            route.samples[ORIGIN] = {'passes': 2, 'checked': time.monotonic()}
            self.assertIsNotNone(fleet.route(SOURCE, DOMAIN))
            self.assertIsNotNone(fleet.route('4.2.2.1', DOMAIN))
            self.assertIsNone(fleet.route('4.2.2.1', 'elsewhere.example'))
            self.assertIsNone(fleet.route('1.1.1.1', DOMAIN))

            data = policy(role='egress', asn=None, network=None)
            data['gaming_exit_grants'] = {'a' * 32: {'generation': 'b' * 32, 'network': 'c' * 64, 'expires': now + 60}}
            egress = gaming.Gaming(lambda: data, lambda _: None, lambda _: None, Path(tmp), None)
            egress.refresh()
            route = next(iter(egress.routes.values()))
            plan = route.policy()
            self.assertTrue(route.exit_permit(plan, 'a' * 32, ('b' * 32, now + 20, (ORIGIN,))))
            self.assertFalse(route.exit_permit(plan, 'a' * 32, ('d' * 32, now + 20, (ORIGIN,))))

    def test_entry_traffic_is_persistent_by_tehran_day_and_excludes_other_hosts(self):
        async def check(path):
            usage = gaming.TrafficUsage(path, 'entry')
            day = 739961
            with patch.object(usage, 'day', return_value=day):
                usage.record(100)
                await usage.flush()
                self.assertEqual(usage.status()['today'], 100)
                self.assertEqual(usage.status()['total'], 100)
            restarted = gaming.TrafficUsage(path, 'entry')
            with patch.object(restarted, 'day', return_value=day + 1):
                restarted.record(250)
                await restarted.flush()
                self.assertEqual(restarted.status()['today'], 250)
                self.assertEqual(restarted.status()['total'], 350)
                with patch.object(restarted, 'store', side_effect=OSError):
                    restarted.record(50)
                    await restarted.flush()
                await restarted.flush()
                self.assertEqual(restarted.status()['today'], 300)
                self.assertEqual(restarted.status()['total'], 400)
            with patch.object(restarted, 'day', return_value=day + 7):
                await restarted.flush()
                self.assertEqual(restarted.status()['today'], 0)
                self.assertEqual(restarted.status()['seven_days'], 300)
                self.assertEqual(restarted.status()['total'], 400)
                foreign = gaming.TrafficUsage(path, 'another-entry')
                with patch.object(foreign, 'day', return_value=day + 7):
                    await foreign.flush()
                    self.assertEqual(foreign.status()['total'], 0)
            with patch.object(restarted, 'day', return_value=day + 35):
                await restarted.flush()
                self.assertEqual(restarted.status()['days'], {})
                self.assertEqual(restarted.status()['total'], 400)

        with tempfile.TemporaryDirectory() as tmp:
            asyncio.run(check(Path(tmp) / 'traffic.sqlite3'))

    def test_dns_permit_tracks_the_current_rrset_grant_and_egress_boot(self):
        config = policy(role='egress', targets=[ORIGIN, '1.1.1.1'])
        rule = config['gaming_proxy']['rules'][0]
        actor, generation = '1' * 32, '2' * 32
        now = int(time.time())
        config['gaming_exit_grants'] = {actor: {'generation': generation, 'network': rule['network'], 'expires': now + 30}}
        with tempfile.TemporaryDirectory() as tmp:
            fleet = gaming.Gaming(lambda: config, lambda _: None, lambda _: ASN, Path(tmp), None)
            fleet.refresh()
            route = fleet.routes[rule['revision']]
            permit = (generation, now + 10, ('1.1.1.1',))
            self.assertTrue(route.exit_permit(rule, actor, permit))
            self.assertFalse(route.exit_permit(rule, '3' * 32, permit))
            route.samples = {ip: {'passes': 2, 'checked': time.monotonic()} for ip in rule['targets']}
            self.assertEqual(route.destination(rule, permit[2]), '1.1.1.1')
            self.assertIsNone(route.destination(rule, ('4.4.4.4',)))
            self.assertFalse(route.exit_permit(rule, actor, (generation, now - 1, permit[2])))
            config['gaming_exit_grants'][actor]['generation'] = '4' * 32
            self.assertFalse(route.exit_permit(rule, actor, permit))
            other = gaming.Gaming(lambda: config, lambda _: None, lambda _: ASN, Path(tmp), None)
            other.refresh()
            self.assertNotEqual(route.relay.boot, other.routes[rule['revision']].relay.boot)
            self.assertFalse(other.routes[rule['revision']].permits)

    def test_established_authority_rechecks_generation_rule_target_and_management_expiry(self):
        import copy

        for role in ('local', 'ingress', 'egress'):
            for change in ('revoked', 'policy', 'target', 'expired', 'capacity'):
                with self.subTest(role=role, change=change), tempfile.TemporaryDirectory() as tmp:
                    data = policy(role)
                    if role == 'ingress':
                        data['relay_upstream'] = {'address': '127.0.0.1'}
                    start = int(time.time())
                    grant = {'generation': 'f' * 32, 'expires': start + 150, 'verified_until': start + 150, 'subject': 31}
                    fleet = gaming.Gaming(lambda: data, lambda _: grant, lambda _: ASN, Path(tmp), None)
                    fleet.refresh()
                    route = next(iter(fleet.routes.values()))
                    plan = route.policy()
                    actor = '1' * 32 if role == 'egress' else fleet.actor(grant)
                    data['gaming_exit_grants'] = {actor: {'generation': grant['generation'], 'network': plan['network'], 'expires': start + 149}}
                    route.samples[ORIGIN] = {'passes': 2, 'checked': time.monotonic()}
                    permit = (grant['generation'], start + 14, (ORIGIN,))
                    source = None if role == 'egress' else SOURCE
                    target = None if role == 'ingress' else ORIGIN
                    with route.stream_authority(plan, source, actor, permit, target) as valid:
                        with patch('time.time', return_value=start + 61):
                            self.assertTrue(valid())
                            self.assertFalse(route.exit_permit(plan, actor, permit))
                            data = copy.deepcopy(data)
                            if change == 'revoked':
                                grant['generation'] = '0' * 32
                                data['gaming_exit_grants'].clear()
                            elif change == 'policy':
                                data['gaming_proxy']['rules'][0]['revision'] = '9' * 32
                            elif change == 'target':
                                if role == 'egress':
                                    data['gaming_proxy']['rules'][0]['targets'] = ['1.1.1.1']
                                else:
                                    route.narrow_sessions(source, {'1.1.1.1'})
                                    route.narrow_sessions(source, {ORIGIN})
                            elif change == 'expired':
                                data['valid_until'] = start + 60
                            else:
                                fleet.capacity.active[actor] = LIMITS['user_streams'] + 1
                            self.assertFalse(valid())
                    self.assertFalse(route.sessions)

    def test_unsigned_unknown_and_alias_dns_answers_keep_ordinary_destination(self):
        config = policy()
        plan = config['gaming_proxy']['rules'][0]
        route = SimpleNamespace(dns_target_changed=False, permits={}, issue=lambda source, plan, targets, ttl: (int(time.time()) + ttl if targets.intersection(plan['targets']) else False))
        gateway = type('Gateway', (), {'config': config['gaming_proxy'], 'route': lambda *args: (route, plan)})()
        query = dns.message.make_query(DOMAIN, 'A')
        reply = dns.message.make_response(query)
        cases = [
            ([dns.rrset.from_text(DOMAIN + '.', 30, 'IN', 'A', ORIGIN)], True),
            ([dns.rrset.from_text(DOMAIN + '.', 30, 'IN', 'A', '1.1.1.1')], False),
            ([dns.rrset.from_text(DOMAIN + '.', 30, 'IN', 'A', ORIGIN, '192.168.1.2')], False),
            ([dns.rrset.from_text(DOMAIN + '.', 30, 'IN', 'CNAME', 'shared.cloudfront.net.'),
              dns.rrset.from_text('shared.cloudfront.net.', 30, 'IN', 'A', ORIGIN)], False),
        ]
        for answer, expected in cases:
            reply.answer = answer
            self.assertEqual(host.gaming_answer(query, reply, DOMAIN, SOURCE, None, gateway, config['gaming_proxy']['listen']), expected)
            self.assertEqual(route.dns_target_changed, not expected)
        query.flags |= dns.flags.CD
        reply.answer = cases[0][0]
        self.assertFalse(host.gaming_answer(query, reply, DOMAIN, SOURCE, None, gateway, config['gaming_proxy']['listen']))
        self.assertEqual(reply.answer[0][0].address, ORIGIN)

    def test_registry_authority_is_exact_and_cannot_open_other_transports_or_non_gaming_names(self):
        name, identity = 'session.fresh-gaming.net', '5' * 64
        claim = {'owner': 'fresh-gaming', 'category': 'authentication', 'identity': identity}
        config = policy(domain=name, owner='fresh-gaming', identity=identity)
        fleet = config['gaming_proxy']
        with self.assertRaises(Denied):
            gaming.validate(fleet, config, time.time())
        config['gaming_verified'] = {name: claim}
        gaming.validate(fleet, config, time.time())
        for supplied in ({name: claim | {'identity': '1' * 64}}, {name: claim | {'category': 'game'}},
                         {'child.' + name: claim}, ['untrusted'], {name: claim | {'owner': None}}):
            with self.assertRaises(Denied):
                gaming.validate(fleet, config | {'gaming_verified': supplied}, time.time())
        for changed in (fleet | {'port': 9339}, fleet | {'transport': 'udp'},
                        fleet | {'capacity': fleet['capacity'] | {'rule_streams': 20}}):
            with self.assertRaises(Denied):
                gaming.validate(changed, config, time.time())
        external = 'auth.instagram.com'
        prohibited = policy(domain=external, owner='fresh-gaming', identity=identity) | {'gaming_verified': {external: claim}}
        with self.assertRaises(Denied):
            gaming.validate(prohibited['gaming_proxy'], prohibited, time.time())

    def test_gaming_resolver_only_applies_a_known_exact_name_in_the_measured_network(self):
        now = int(time.time())
        sample = {'identity': '7' * 64, 'route': 'local', 'resolver': 'qualified', 'ecs': False, 'network': gaming.network_scope(SOURCE, KEY),
                  'asn': ASN, 'suffix': DOMAIN, 'match': 'exact', 'type': 'A', 'attempts': 20, 'successes': 20, 'expires': now + 60}
        catalog = [{'id': 'default'}, {'id': 'qualified'}]
        settings = {'cache_entries': 10, 'cache_bytes': 65536, 'catalog': catalog, 'network_key': KEY,
                    'evidence': [sample, sample | {'suffix': 'login.telegram.org'}, sample | {'match': 'wildcard'}]}
        config = policy() | {'resolver': settings}
        host.validate_gaming_policy(config)
        self.assertEqual(config['resolver']['evidence'], [sample])
        resolver = SmartResolver(settings, None, None, None, scope=lambda ip: gaming.network_scope(ip, KEY))
        good = dns.message.make_query(DOMAIN, 'A')
        self.assertEqual(resolver.preference(good, ASN, SOURCE)[0].resolver, 'qualified')
        self.assertEqual(resolver.preference(good, ASN, '1.2.4.4')[0].resolver, 'default')
        self.assertEqual(resolver.preference(good, ASN + 1, SOURCE)[0].resolver, 'default')
        self.assertEqual(resolver.preference(dns.message.make_query('login.telegram.org', 'A'), ASN, SOURCE)[0].resolver, 'default')

    def test_proof_authenticates_an_opaque_subscriber_and_rejects_cross_scope_replay(self):
        relay = gaming.GamingRelay(None)
        local = policy()['gaming_proxy']['rules'][0]
        stamp = int(time.time())
        nonce = '8' * 32
        actor = '1' * 32
        header = f'{local["revision"]}:{stamp}:{nonce}:{proof(local, "stream", stamp, nonce, actor)}'
        with self.assertRaises(Denied):
            relay.admit(local, 'stream', header, '2' * 32)
        with self.assertRaises(Denied):
            relay.admit(local | {'domain': 'api.ea.com'}, 'stream', header, actor)
        relay.admit(local, 'stream', header, actor)
        with self.assertRaises(Denied):
            relay.admit(local, 'stream', header, actor)


class GamingCapacity(unittest.IsolatedAsyncioTestCase):
    async def test_capacity_is_shared_and_day_reservations_survive_restart(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'game.db'
            capacity = gaming.Capacity(path)
            capacity.configure('service', LIMITS)
            await capacity.refresh()
            self.assertTrue(capacity.claim('first'))
            self.assertFalse(capacity.claim('first'))
            for index in range(3):
                self.assertTrue(capacity.claim(str(index)))
            self.assertFalse(capacity.claim('fifth'))
            capacity.release('first')
            self.assertTrue(capacity.claim('fifth'))
            for _ in range(LIMITS['user_bytes'] // CHUNK):
                self.assertTrue(await capacity.take('first', CHUNK))
            self.assertFalse(await capacity.take('first', CHUNK))
            after_restart = gaming.Capacity(path)
            after_restart.configure('service', LIMITS)
            await after_restart.refresh()
            self.assertFalse(after_restart.available_actor('first'))
            self.assertFalse(await after_restart.take('first', CHUNK))
            self.assertTrue(await after_restart.take('other', CHUNK))
            self.assertEqual(after_restart.sent, CHUNK)
            with patch.object(gaming.time, 'time', return_value=time.time() + gaming.DAY):
                await after_restart.refresh()
                self.assertTrue(await after_restart.take('first', CHUNK))

    async def test_storage_failure_disables_gaming_credit_and_recovers(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'usage'
            path.mkdir()
            capacity = gaming.Capacity(path)
            capacity.configure('service', LIMITS)
            await capacity.refresh()
            self.assertEqual(capacity.error, 'gaming_quota_storage_unavailable')
            self.assertFalse(await capacity.take('account', CHUNK))
            path.rmdir()
            await asyncio.gather(capacity.refresh(), capacity.refresh())
            self.assertTrue(await capacity.take('account', CHUNK))
            self.assertIsNone(capacity.error)

    async def test_rate_is_shared_and_does_not_block_other_engine_work(self):
        with tempfile.TemporaryDirectory() as directory:
            capacity = gaming.Capacity(Path(directory) / 'game.db')
            capacity.configure('service', LIMITS | {'rate': 32 * 1024})
            await capacity.refresh()
            started = time.monotonic()
            traffic = asyncio.create_task(capacity.take('test', CHUNK))
            await asyncio.sleep(.03)
            self.assertFalse(traffic.done())
            self.assertTrue(await traffic)
            self.assertGreaterEqual(time.monotonic() - started, .36)


if __name__ == '__main__':
    unittest.main()
