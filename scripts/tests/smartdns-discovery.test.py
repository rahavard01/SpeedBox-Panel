import hashlib
import json
import os
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

import dns.message
import dns.rrset

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import smart_discovery as discovery


class DiagnosticDiscoveryTest(unittest.IsolatedAsyncioTestCase):
    def setUp(self):
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.folder = Path(scratch.name)
        self.control = self.folder / 'control.json'
        self.now = int(time.time())
        self.ip = '9.8.7.6'
        self.session = {'session': 'a' * 32, 'transport': 'ip', 'phase': 'video', 'subject': 9,
                        'selector': discovery.selector(discovery.address_selector(self.ip), "a" * 32), 'expires': self.now + 90,
                        'variant': {'route': 'local', 'resolver': 'test', 'ecs': False,
                                    'target': 'video.sample.net', 'type': 'A'}}
        self.policy = {'valid_until': self.now + 100, 'access': [{'ip': self.ip, 'subject': 9, 'generation': 'a' * 32, 'verified_until': self.now + 100, 'expires': self.now + 100}],
                       'resolver': {'catalog': [{'id': 'test', 'ecs': False}]}}
        self.control.write_text(json.dumps(self.session))
        self.engine = discovery.Discovery(self.control, self.folder)

    async def test_only_authorized_test_subject_and_exact_variant(self):
        session = self.engine.select(self.policy, self.ip, None)
        self.assertIsNotNone(session)
        self.assertIsNone(self.engine.select(self.policy, '8.8.4.4', None))
        self.assertIsNone(self.engine.select(self.policy, self.ip, 'some-token'))
        other = {'ip': self.ip, 'subject': 27, 'expires': self.now + 20}
        self.assertIsNone(self.engine.select(self.policy | {'access': [*self.policy['access'], other]}, self.ip, None))
        self.assertIsNone(self.engine.select(self.policy | {'access': [other]}, self.ip, None))
        self.assertIsNone(self.engine.select(self.policy | {'valid_until': self.now - 1}, self.ip, None))
        discovery.validate_session(session, self.policy, self.now)
        for domain, kind, included in [('Video.Sample.NET', 'A', True), ('video.sample.net', 'AAAA', False),
                                      ('child.video.sample.net', 'A', False), ('api.sample.net', 'A', False)]:
            question = dns.message.make_query(domain, kind).question[0]
            self.assertEqual(discovery.query_variant(session, question) is not None, included)
            self.assertEqual(discovery.force_direct(session | {'force_direct': True}, question), included)
            self.assertFalse(discovery.force_direct(session, question))
        with self.assertRaisesRegex(ValueError, 'invalid_diagnostic_target'):
            discovery.validate_session(session | {'variant': None, 'observe_name': 'video.sample.net', 'force_direct': True}, self.policy, self.now)
        with self.assertRaisesRegex(ValueError, 'invalid_diagnostic_target'):
            discovery.validate_session(session | {'variant': session['variant'] | {'target': 'secret.local'}}, self.policy, self.now)
        with self.assertRaisesRegex(ValueError, 'invalid_diagnostic_variant'):
            discovery.validate_session(session | {'variant': session['variant'] | {'ecs': True}}, self.policy, self.now)

    async def test_passive_filter_records_only_the_chosen_name_without_a_resolver_variant(self):
        config = self.session | {'observe_name': 'unattributed.sample.net', 'variant': None}
        self.control.write_text(json.dumps(config))
        current = self.engine.select(self.policy, self.ip, None)
        discovery.validate_session(current, self.policy, self.now)
        for name in ('ordinary.sample.net', config['observe_name']):
            query = dns.message.make_query(name, 'A')
            self.assertIsNone(discovery.query_variant(current, query.question[0]))
            self.engine.record(current, query, dns.message.make_response(query), {}, 0, 64500)
        self.assertEqual([row['name'] for row in self.engine.items.values()], [config['observe_name']])

    async def test_cname_chain_deduplication_and_private_fields(self):
        query = dns.message.make_query('video.sample.net', 'A')
        reply = dns.message.make_response(query)
        reply.answer.extend([
            dns.rrset.from_text('video.sample.net.', 85, 'IN', 'CNAME', 'aabbccddeeff001122.shared.net.'),
            dns.rrset.from_text('aabbccddeeff001122.shared.net.', 83, 'IN', 'CNAME', 'edge.shared.net.'),
            dns.rrset.from_text('edge.shared.net.', 30, 'IN', 'A', '8.8.8.8', '192.168.2.4'),
            dns.rrset.from_text('unrelated.sample.net.', 9, 'IN', 'A', '1.1.1.1'),
        ])
        trace = {'resolver': 'test', 'route': 'local', 'ecs': False, 'answer_source': 'cache'}
        config = self.engine.select(self.policy, self.ip, None)
        for _ in range(2):
            self.engine.record(config, query, reply, trace, 0, 64500)
        for secret in ['file.home', 'internal.local', '93546765.sample.net', 'aabbccddeeff001122.sample.net']:
            self.engine.record(config, dns.message.make_query(secret, 'A'), None, trace, 2, 64500)
        self.engine.flush()
        report = discovery.read_report(self.folder, config['session'], self.now)
        self.assertEqual(len(report['items']), 1)
        self.assertEqual(report['items'][0]['cnames'], ['edge.shared.net'])
        self.assertEqual(report['items'][0]['destinations'], ['8.8.8.8'])
        self.assertEqual(report['items'][0]['ttl'], 30)
        self.assertEqual(report['items'][0]['count'], 2)
        self.assertEqual(report['items'][0]['cache_hits'], 2)
        self.assertEqual(report['items'][0]['rcodes'], {'0': 2})
        for forbidden in [self.ip, config['selector'], '192.168.2.4', 'unrelated.sample.net', 'subject', 'aabbccddeeff001122']:
            self.assertNotIn(forbidden, json.dumps(report))
        stored = discovery.report_path(self.folder, config['session'])
        self.assertEqual(stored.stat().st_mode & 0o077, 0)
        self.assertEqual(discovery.read_report(self.folder, config['session'], self.now + 3700)['items'], [])
        st = time.time() - 3601
        os.utime(stored, (st, st))
        self.engine.prune()
        self.assertFalse(stored.exists())

    async def test_doh_capture_requires_the_exact_test_token_and_current_subject(self):
        token = 'c' * 64
        selector = hashlib.sha256(token.encode()).hexdigest()
        self.control.write_text(json.dumps(self.session | {'transport': 'doh', 'selector': discovery.selector(selector, 'a' * 32)}))
        entry = self.policy['access'][0] | {'token_hash': selector}
        policy = self.policy | {'access': [entry]}
        self.assertIsNone(self.engine.select(policy, self.ip, 'd' * 64))
        self.assertIsNone(self.engine.select(policy, self.ip, None))
        self.assertIsNone(self.engine.select(policy, '1.2.3.4', token))
        config = self.engine.select(policy, self.ip, token)
        self.assertEqual(config['subject'], self.session['subject'])
        self.engine.record(config, dns.message.make_query('public.sample.net', 'A'), None, {}, 0, None)
        self.assertIsNone(self.engine.select(policy | {'access': [entry | {'subject': 10}]}, self.ip, token))
        self.engine.record(config, dns.message.make_query('after-revoke.sample.net', 'A'), None, {}, 0, None)
        self.engine.flush()
        raw = discovery.report_path(self.folder, self.session['session']).read_text()
        self.assertNotIn(token, raw)
        self.assertNotIn(selector, raw)
        self.assertNotIn('after-revoke', raw)

    async def test_only_the_matching_ip_phase_and_name_can_confirm_the_tls_path(self):
        domain = 'video.sample.net'
        config = self.engine.select(self.policy, self.ip, None)
        query = dns.message.make_query(domain, 'A')
        trace = {'resolver': 'test', 'route': 'local', 'ecs': False, 'proxy': True}
        self.engine.record(config, query, None, trace, 0, 64500)
        row = next(iter(self.engine.items.values()))
        self.engine.confirmed_proxy(self.policy, '8.8.4.4', domain)
        self.engine.confirmed_proxy(self.policy, self.ip, 'unknown.sample.net')
        self.assertFalse(row['proxy_path'])
        self.engine.confirmed_proxy(self.policy, self.ip, domain)
        self.engine.record(config, query, None, trace, 0, 64500)
        self.engine.flush()
        report = discovery.read_report(self.folder, config['session'], self.now)
        self.assertTrue(report['items'][0]['proxy_path'])

    async def test_maximum_rows_marking_and_revocation(self):
        trace = {'resolver': 'test', 'route': 'local'}
        first = self.engine.select(self.policy, self.ip, None)
        self.engine.record(first, dns.message.make_query('name.sample.net', 'A'), None, trace, 2, None)
        replacement = self.control.with_suffix('.new')
        replacement.write_text(json.dumps(self.session | {'phase': 'ea-login'}))
        replacement.replace(self.control)
        self.engine.checked = -10
        second = self.engine.select(self.policy, self.ip, None)
        self.assertEqual(second['phase'], 'ea-login')
        with patch.object(discovery, 'MAX_ROWS', 2):
            self.engine.record(second, dns.message.make_query('name.sample.net', 'A'), None, trace, 3, None)
            self.engine.record(second, dns.message.make_query('third.sample.net', 'A'), None, trace, 3, None)
        self.control.unlink()
        self.engine.checked = -10
        self.assertIsNone(self.engine.select(self.policy, self.ip, None))
        report = discovery.read_report(self.folder, first['session'], self.now)
        self.assertEqual([item['phase'] for item in report['items']], ['video', 'ea-login'])
        self.assertEqual(report['dropped'], 1)
        self.engine.record(second, dns.message.make_query('late.sample.net', 'A'), None, trace, 3, None)
        self.assertEqual(len(self.engine.items), 2)


if __name__ == '__main__':
    unittest.main()
