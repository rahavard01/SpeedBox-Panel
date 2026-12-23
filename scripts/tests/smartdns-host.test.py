import asyncio
import base64
import hashlib
import hmac
import importlib.util
import io
import json
import socket
import ssl
import sys
import subprocess
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

import dns.asyncquery
import dns.message
import dns.rdataset
import dns.rcode
import dns.rrset

SOURCE = Path(__file__).resolve().parents[1] / 'smartdns' / 'host.py'
sys.path.insert(0, str(SOURCE.parent))
SPEC = importlib.util.spec_from_file_location('speedbox_smartdns', SOURCE)
HOST = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(HOST)


class SmartDnsResolver(unittest.IsolatedAsyncioTestCase):
    def test_large_activity_is_private_bounded_and_independent_of_status(self):
        now = int(time.time())
        grants = [{'activity_key': f'{i:024x}'} for i in range(10001)]
        previous = {'helper_hash': 'test', 'valid_until': now + 100, 'access': grants}
        summary = {'updated_at': now, 'network_binding': HOST.binding_identity(previous, 'test')}
        recent = {row['activity_key']: now - 1 for row in grants}
        recent['f' * 24] = now  # retired grant
        recent[grants[-1]['activity_key']] = now - 180
        with tempfile.TemporaryDirectory() as directory, patch.object(HOST, 'STATS', Path(directory) / 'resolver.json'):
            HOST.publish_summary(summary, recent, grants)
            snapshot = Path(directory) / 'activity.json'
            self.assertGreater(snapshot.stat().st_size, HOST.STATUS_BYTES)
            self.assertNotIn('activity', json.loads(HOST.STATS.read_bytes()))
            report = HOST.binding_report(previous)
            self.assertEqual(10000, len(report['activity']))
            self.assertEqual(now - 1, report['activity'][grants[9999]['activity_key']])
            self.assertNotIn('f' * 24, report['activity'])
            self.assertIsNone(HOST.binding_report(dict(previous, access=[]))['activity'])
            snapshot.write_bytes(b'{}')
            self.assertIsNone(HOST.binding_report(previous)['activity'])
            self.assertEqual('ready', HOST.engine_status(previous)['state'])
            snapshot.unlink()
            self.assertIsNone(HOST.binding_report(previous)['activity'])
            HOST.publish_summary(summary, recent, grants[:1])
            self.assertFalse(snapshot.exists())
            self.assertEqual({grants[0]['activity_key']: now - 1}, HOST.binding_report(previous)['activity'])

    def test_profile_probe_is_scoped_to_one_question_one_host_and_a_fresh_lease(self):
        now = int(time.time())
        key = 'd' * 64
        name = 'doh.example.test'
        policy = {'registration_key': key, 'doh_host': name, 'valid_until': now + 180}
        nonce = 'b' * 32
        challenge = f'{now}.{nonce}'
        def token(stamp, purpose='request'):
            return hmac.digest(key.encode(), f'{purpose}|doh443-v1|{name}|{stamp}'.encode(), 'sha256').hex()
        question = dns.message.make_query('profile.invalid.', 'TXT')
        question.id, question.flags = int(nonce[:4], 16), 0
        query = question.to_wire()
        answer = dns.message.from_wire(HOST.profile_check(challenge, token(challenge), query, policy))
        self.assertEqual(answer.answer[0].ttl, 0)
        self.assertEqual(answer.answer[0][0].strings, (token(challenge, 'answer').encode(),))
        for when, credential, packet, settings in [
                (challenge, token(challenge), dns.message.make_query('example.com.', 'A').to_wire(), policy),
                (challenge, token(challenge, 'answer'), query, policy),
                (challenge, token(challenge), query, policy | {'doh_host': 'other.example.test'}),
                (challenge, token(challenge), query, policy | {'valid_until': now}),
                (f'{now - 60}.{nonce}', token(f'{now - 60}.{nonce}'), query, policy)]:
            self.assertIsNone(HOST.profile_check(when, credential, packet, settings))

    def test_refresh_lease_is_atomic_and_stale_applies_cannot_restore_revoked_access(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            policy_path = root / 'policy.json'
            current = {
                'owner': 'a' * 36, 'doh_host': None, 'doh_port': 443,
                'access': [{'ip': '8.30.12.13', 'expires': int(time.time()) + 90, 'token_hash': None}],
                'config': {'upstream': '9.9.9.9', 'upstream_port': 53, 'domains': []},
                'valid_until': int(time.time()) + 30, 'access_issued_at': 10,
            }
            fresh = {'access': [], 'valid_until': int(time.time()) + 180, 'access_issued_at': 20}
            policy_path.write_text(json.dumps(current))

            def operation(action, policy):
                message = json.dumps({'action': action, 'policy': policy})
                with patch.object(HOST.sys, 'stdin', io.StringIO(message)):
                    return HOST.handle_operation()

            with patch.object(HOST, 'ROOT', root), patch.object(HOST, 'POLICY', policy_path), \
                    patch.object(HOST, 'UNIT_FILE', root / 'unit'), patch.object(HOST, 'OPERATION_LOCK', root / 'lock'), \
                    patch.object(HOST, 'write', side_effect=lambda path, data, group: path.write_bytes(data)), \
                    patch.object(HOST, 'apply') as apply, patch.object(HOST, 'run') as run:
                self.assertEqual(operation('refresh_access', {'owner': current['owner'], **fresh,
                    'config': {'upstream': '8.8.4.4'}}), {'refreshed': True})
                self.assertEqual(json.loads(policy_path.read_text()), current | fresh)
                self.assertFalse(HOST.AccessPolicy(policy_path).allows('8.30.12.13', None))
                self.assertEqual(operation('refresh_access', current), {'refreshed': False})
                with self.assertRaisesRegex(ValueError, 'owned by another'):
                    operation('refresh_access', {'owner': 'b' * 36, **fresh})
                operation('apply', current)
                self.assertEqual(apply.call_args.args[0], current | fresh)
                run.assert_not_called()
                policy_path.unlink()
                self.assertEqual(operation('refresh_access', {'owner': current['owner'], **fresh}), {'refreshed': False})
                self.assertFalse(policy_path.exists())

    def test_listener_uses_assigned_addresses_without_resolved_stubs(self):
        routes = [{'addr_info': [{'local': ip} for ip in ('127.0.0.53', '127.0.0.54', '10.10.1.2', '::1', 'fe80::1', '2001:db8::2')]}]
        with patch.object(HOST, 'run', return_value=Mock(stdout=json.dumps(routes))):
            self.assertEqual(HOST.listen_addresses(), ['10.10.1.2', '2001:db8::2'])

    def test_listener_skips_records_without_a_local_address(self):
        interfaces = [
            {'addr_info': [{'family': 'inet6', 'peer': '2001:db8::1'}, {'local': None}]},
            {'addr_info': [{'family': 'inet', 'local': '10.10.1.2'}]},
        ]
        with patch.object(HOST, 'run', return_value=Mock(stdout=json.dumps(interfaces))):
            self.assertEqual(HOST.listen_addresses(), ['10.10.1.2'])

        with patch.object(HOST, 'run', return_value=Mock(stdout=json.dumps(interfaces[:1]))):
            with self.assertRaisesRegex(ValueError, 'No non-loopback DNS listener address'):
                HOST.listen_addresses()

    def test_secondary_dns_address_must_be_assigned_to_the_resolver(self):
        policy = {
            'owner': 'a' * 36, 'doh_host': None, 'doh_port': 443,
            'secondary_dns_address': '193.151.150.55', 'valid_until': int(time.time()) + 180,
            'config': {'upstream': '1.1.1.1', 'upstream_port': 53, 'domains': []}, 'access': [],
        }
        with patch.object(HOST, 'listen_addresses', return_value=['193.151.150.51']):
            with self.assertRaisesRegex(ValueError, 'secondary_dns_address_not_assigned'):
                HOST.apply(policy, None)

    def test_dual_ingress_requires_two_assigned_ips_and_preserves_a_known_pair_during_outage(self):
        primary, alias = '93.184.215.14', '93.184.215.15'
        policy = {'owner': 'a' * 36, 'primary_dns_address': primary, 'secondary_dns_address': alias}
        for available, missing in (([alias], 'primary'), ([primary], 'secondary')):
            with self.subTest(missing=missing), patch.object(HOST, 'listen_addresses', return_value=available):
                with self.assertRaisesRegex(ValueError, missing + '_dns_address_not_assigned'):
                    HOST.configured_binds(policy, None)
                self.assertEqual(HOST.configured_binds(policy, policy), [primary, alias])
        with patch.object(HOST, 'listen_addresses', return_value=[alias]):
            with self.assertRaises(ValueError):
                HOST.configured_binds(policy, policy | {'owner': 'b' * 36})
        self.assertEqual(HOST.proxy_bindings(primary, alias, {'10.0.1.3'}), {})
        self.assertEqual(HOST.proxy_bindings(primary, None, {'10.0.1.3'}), {'10.0.1.3': primary})
        self.assertEqual(HOST.proxy_bindings(primary, None, {alias}), {})

    def test_first_apply_with_unavailable_certificate_persists_dns_policy(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            policy = {'owner': 'a' * 36, 'doh_host': 'example.test', 'doh_port': 2083, 'access': [],
                      'valid_until': int(time.time()) + 180, 'certificate_source_pending': True,
                      'config': {'upstream': '8.8.8.8', 'upstream_port': 53, 'domains': []}}
            with patch.object(HOST, 'ROOT', root), patch.object(HOST, 'POLICY', root / 'policy.json'), \
                    patch.object(HOST, 'UNIT_FILE', root / 'unit'), patch.object(HOST, 'install_requirements', return_value=0), \
                    patch.object(HOST, 'listen_addresses', return_value=['192.0.2.1']), patch.object(HOST.os, 'chown'), \
                    patch.object(HOST, 'write', side_effect=lambda path, data, group: path.write_bytes(data)), patch.object(HOST, 'run') as run:
                self.assertTrue(HOST.apply(policy, None))
                saved = json.loads((root / 'policy.json').read_bytes())
                self.assertTrue(saved['tls_certificate_pending'])
                self.assertNotIn('certificate_source_pending', saved)
                self.assertEqual(saved['binds'], ['192.0.2.1'])
                run.assert_any_call('systemctl', 'restart', HOST.UNIT)

    def test_failed_release_restart_restores_previous_unit_and_policy(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            policy_path = root / 'policy.json'
            unit_path = root / 'unit'
            previous = {'owner': 'a' * 36, 'doh_host': None, 'doh_port': 443, 'access': [],
                        'valid_until': int(time.time()) + 180, 'binds': ['192.0.2.2'],
                        'config': {'upstream': '8.8.8.8', 'upstream_port': 53, 'domains': []}}
            old_unit = b'ExecStart=/usr/bin/python3 /opt/speedbox-smartdns/host.py serve\n'
            policy_path.write_bytes(HOST.config_bytes(previous))
            unit_path.write_bytes(old_unit)
            restarted_with = []

            def systemctl(*args, **kwargs):
                if args[:2] == ('systemctl', 'restart'):
                    restarted_with.append(unit_path.read_bytes())
                    if len(restarted_with) == 1:
                        raise subprocess.CalledProcessError(1, args)

            current = previous | {'config': previous['config'] | {'upstream': '1.1.1.1'}}
            with patch.object(HOST, 'ROOT', root), patch.object(HOST, 'POLICY', policy_path), \
                    patch.object(HOST, 'UNIT_FILE', unit_path), patch.object(HOST, 'listen_addresses', return_value=previous['binds']), \
                    patch.object(HOST, 'install_requirements', return_value=0), patch.object(HOST.os, 'chown'), \
                    patch.object(HOST, 'write', side_effect=lambda path, data, group: path.write_bytes(data)), \
                    patch.object(HOST, 'run', side_effect=systemctl):
                with self.assertRaises(subprocess.CalledProcessError):
                    HOST.apply(current, previous)

            self.assertEqual(json.loads(policy_path.read_bytes()), previous)
            self.assertEqual(unit_path.read_bytes(), old_unit)
            self.assertEqual(len(restarted_with), 2)
            self.assertIn(str(SOURCE).encode(), restarted_with[0])
            self.assertEqual(restarted_with[1], old_unit)

    async def test_plain_dns_authorization_updates_without_restart(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            path = root / 'policy.json'
            token = 'a' * 64
            policy = {
                'doh_host': None, 'doh_port': 443, 'valid_until': int(time.time()) + 180,
                'config': {'upstream': '1.1.1.1', 'upstream_port': 53,
                           'domains': [{'domain': 'example.org', 'address': '192.0.2.20'}]},
                'access': [{'ip': '127.0.0.1', 'expires': int(time.time()) + 60,
                            'token_hash': hashlib.sha256(token.encode()).hexdigest()}],
            }

            def publish():
                new = root / 'pending.json'
                new.write_text(json.dumps(policy))
                new.replace(path)

            publish()
            with socket.socket() as free:
                free.bind(('127.0.0.1', 0))
                port = free.getsockname()[1]
            resolver = asyncio.create_task(HOST.serve(path, port, [
                (socket.AF_INET, '127.0.0.1'), (socket.AF_INET, '127.0.0.2'),
            ]))
            self.addAsyncCleanup(self.stop, resolver)
            question = dns.message.make_query('example.org', 'A')
            for index in range(20):
                try:
                    answer = await dns.asyncquery.tcp(question, '127.0.0.1', port=port, timeout=0.1)
                    break
                except ConnectionRefusedError:
                    if index == 19:
                        await resolver
                    await asyncio.sleep(0.01)
            self.assertEqual(answer.answer[0][0].address, '192.0.2.20')
            resolver_policy = HOST.AccessPolicy(path)
            self.assertFalse(resolver_policy.allows('203.0.113.101', token))
            self.assertTrue(resolver_policy.allows('127.0.0.1', token))
            self.assertFalse(resolver_policy.allows('203.0.113.101', 'b'*64))

            answer = await dns.asyncquery.udp(question, '127.0.0.1', port=port, timeout=0.5)
            self.assertEqual(answer.answer[0][0].address, '192.0.2.20')
            alternate = await dns.asyncquery.udp(question, '127.0.0.2', port=port, source='127.0.0.1', timeout=0.5)
            self.assertEqual(alternate.answer[0][0].address, '192.0.2.20')
            question = dns.message.make_query('example.org', 'AAAA')
            answer = await dns.asyncquery.udp(question, '127.0.0.1', port=port, timeout=0.5)
            self.assertEqual(answer.rcode(), dns.rcode.NOERROR)
            self.assertEqual(answer.answer, [])

            async def upstream(query, *args, **kwargs):
                reply = dns.message.make_response(query)
                if query.question[0].rdtype == dns.rdatatype.TXT:
                    large_record = ' '.join(f'"{letter * 230}"' for letter in 'abc')
                    reply.answer.append(dns.rrset.from_text(query.question[0].name, 30, 'IN', 'TXT', large_record))
                else:
                    reply.answer.append(dns.rrset.from_text(query.question[0].name, 30, 'IN', 'A', '192.0.2.21'))
                return reply, False

            serialize = dns.rdataset.Rdataset.to_wire

            def legacy_serialize(records, *args, **kwargs):
                if 'prefer_truncation' in kwargs:
                    raise TypeError("Rdataset.to_wire() got an unexpected keyword argument 'prefer_truncation'")
                return serialize(records, *args, **kwargs)

            with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=upstream), \
                    patch.object(dns.rdataset.Rdataset, 'to_wire', legacy_serialize):
                query = dns.message.make_query('example.com', 'A')
                reply = await dns.asyncquery.udp(query, '127.0.0.1', port=port, timeout=0.5)
                self.assertEqual(reply.answer[0][0].address, '192.0.2.21')

                query = dns.message.make_query('example.com', 'TXT')
                reply = await dns.asyncquery.udp(query, '127.0.0.1', port=port, timeout=0.5)
                self.assertTrue(reply.flags & dns.flags.TC)
                self.assertEqual(reply.answer, [])
                reply = await dns.asyncquery.tcp(query, '127.0.0.1', port=port, timeout=0.5)
                self.assertEqual(len(reply.answer[0][0].strings), 3)

            policy['access'][0]['ip'] = '127.0.0.2'
            publish()
            with self.assertRaises(dns.exception.Timeout):
                await dns.asyncquery.udp(question, '127.0.0.1', port=port, timeout=0.1)
            self.assertFalse(resolver_policy.allows('127.0.0.1', None))
            self.assertTrue(resolver_policy.allows('127.0.0.2', None))
            policy['valid_until'] = int(time.time()) - 1
            publish()
            self.assertFalse(resolver_policy.allows('127.0.0.2', None))
            self.assertFalse(resolver_policy.allows('203.0.113.101', token))

    async def test_registration_txt_is_bound_to_the_source_and_requires_a_valid_query(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'policy.json'
            key = 'a' * 64
            expires = int(time.time()) + 600
            account = 'b' * 32
            signature = hmac.new(key.encode(), f'query:{expires}:{account}'.encode(), 'sha256').hexdigest()[:32]
            name = f'{expires}.{account}.{signature}.speedbox-ip.invalid.'
            path.write_text(json.dumps({
                'doh_host': None, 'doh_port': 443, 'valid_until': int(time.time()) + 180,
                'registration_key': key, 'config': {'domains': []}, 'access': [],
            }))
            with socket.socket() as free:
                free.bind(('127.0.0.1', 0))
                port = free.getsockname()[1]
            resolver = asyncio.create_task(HOST.serve(path, port, [(socket.AF_INET, '127.0.0.1')]))
            self.addAsyncCleanup(self.stop, resolver)

            async def query(question):
                return await dns.asyncquery.udp(question, '127.0.0.1', port=port, timeout=0.15)

            with patch.object(HOST, 'public_ip', return_value='21.22.23.24') as public_ip:
                question = dns.message.make_query(name, 'TXT')
                for attempt in range(10):
                    try:
                        answer = await query(question)
                        break
                    except dns.exception.Timeout:
                        if attempt == 9:
                            raise
                proof = hmac.new(key.encode(), f'proof:{expires}:{account}:21.22.23.24'.encode(), 'sha256').hexdigest()
                self.assertEqual(answer.answer[0][0].strings[0].decode(), f'sbip1:{expires}:21.22.23.24:{proof}')
                self.assertEqual(answer.answer[0].ttl, 0)
                public_ip.assert_called_once_with('127.0.0.1')
                with self.assertRaises(dns.exception.Timeout):
                    await query(dns.message.make_query(name.replace(account, 'c' * 32), 'TXT'))
                with self.assertRaises(dns.exception.Timeout):
                    await query(dns.message.make_query(name, 'A'))
            with self.assertRaises(dns.exception.Timeout):
                await query(question)

    async def test_ingress_checks_client_before_forwarding_to_private_upstream(self):
        class Upstream(asyncio.DatagramProtocol):
            def connection_made(self, transport):
                self.transport = transport
                self.queries = []

            def datagram_received(self, packet, peer):
                question = dns.message.from_wire(packet)
                self.queries.append(question.question[0].name)
                answer = dns.message.make_response(question)
                answer.answer.append(dns.rrset.from_text(question.question[0].name, 30, 'IN', 'A', '192.0.2.21'))
                self.transport.sendto(answer.to_wire(), peer)

        loop = asyncio.get_running_loop()
        tunnel, upstream = await loop.create_datagram_endpoint(Upstream, local_addr=('127.0.0.8', 0))
        self.addCleanup(tunnel.close)
        question = dns.message.make_query('through-tunnel.example.test', 'A')
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            routes = [('127.0.0.1', '127.0.0.4', '21.22.23.24'), ('127.0.0.2', '127.0.0.3', '192.0.2.21')]
            for listener, client, expected in routes:
                path = root / f'{listener}.json'
                policy = {
                    'owner': 'a' * 36, 'doh_host': None, 'doh_port': 443, 'valid_until': int(time.time()) + 180,
                    'config': {'upstream': '127.0.0.8', 'upstream_port': tunnel.get_extra_info('sockname')[1], 'domains': []},
                    'access': [{'ip': client, 'expires': int(time.time()) + 90, 'token_hash': None}],
                }
                if listener == routes[0][0]:
                    policy['config']['domains'] = [{'domain': question.question[0].name.to_text(omit_final_dot=True), 'address': expected}]
                # Loopback client addresses stand in for the public addresses in a panel lease.
                validated_policy = policy | {'access': []}
                HOST.validate(validated_policy)
                path.write_text(json.dumps(policy))
                with socket.socket() as free:
                    free.bind((listener, 0))
                    port = free.getsockname()[1]
                resolver = asyncio.create_task(HOST.serve(path, port, [(socket.AF_INET, listener)]))
                try:
                    for index in range(20):
                        try:
                            answer = await dns.asyncquery.tcp(question, listener, port=port, source=client, timeout=0.2)
                            break
                        except ConnectionRefusedError:
                            if index == 19:
                                raise
                            await asyncio.sleep(0.01)
                    self.assertEqual(answer.answer[0][0].address, expected)
                    answer = await dns.asyncquery.udp(question, listener, port=port, source=client, timeout=0.2)
                    self.assertEqual(answer.answer[0][0].address, expected)
                    before = len(upstream.queries)
                    with self.assertRaises(dns.exception.Timeout):
                        await dns.asyncquery.udp(question, listener, port=port, source='127.0.0.5', timeout=0.15)
                    self.assertEqual(len(upstream.queries), before)
                finally:
                    await self.stop(resolver)
            self.assertEqual(upstream.queries, [question.question[0].name] * 2)

    async def test_tunnel_ingress_authorizes_original_client_before_relaying_to_loopback_peer(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            cert, key = root / 'fullchain.pem', root / 'privkey.pem'
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                            '-subj', '/CN=origin.example.test', '-addext', 'subjectAltName=DNS:origin.example.test',
                            '-noenc', '-keyout', str(key), '-out', str(cert), '-days', '1'], check=True, capture_output=True)
            with socket.socket() as a, socket.socket() as b, socket.socket() as c:
                for sock in (a, b, c):
                    sock.bind(('127.0.0.1', 0))
                origin_port, edge_port, dns_port = (sock.getsockname()[1] for sock in (a, b, c))
            token = 'a' * 64
            config = {'upstream': '127.0.0.1', 'upstream_port': 53, 'domains': []}
            origin = {
                'owner': 'a' * 36, 'doh_host': 'origin.example.test', 'doh_port': origin_port,
                'config': config | {'domains': [{'domain': 'example.org', 'address': '21.22.23.24'}]},
                'access': [], 'relay_token_hash': hashlib.sha256(token.encode()).hexdigest(),
                'valid_until': int(time.time()) + 180,
            }
            edge = {
                'owner': 'b' * 36, 'doh_host': 'origin.example.test', 'doh_port': edge_port,
                'config': config, 'access': [],
                'relay_upstream': {'address': '127.0.0.1', 'port': origin_port,
                                   'hostname': 'origin.example.test', 'token': token},
                'valid_until': int(time.time()) + 180,
            }
            origin_path = root / 'origin.json'
            edge_path = root / 'edge.json'
            for path, policy in ((origin_path, origin), (edge_path, edge)):
                HOST.validate(policy)
                path.write_text(json.dumps(policy))
            edge['access'] = [{'ip': '127.0.0.2', 'expires': int(time.time()) + 90, 'token_hash': None}]
            edge_path.write_text(json.dumps(edge))
            trust = ssl.create_default_context(cafile=str(cert))
            self.assertFalse(HOST.AccessPolicy(origin_path).allows('127.0.0.1', None))
            self.assertFalse(HOST.AccessPolicy(origin_path).allows('127.0.0.1', 'b' * 64))
            with patch.object(HOST.ssl, 'create_default_context', return_value=trust):
                resolvers = [
                    asyncio.create_task(HOST.serve(origin_path, 0, [(socket.AF_INET, '127.0.0.1')])),
                    asyncio.create_task(HOST.serve(edge_path, dns_port, [(socket.AF_INET, '127.0.0.1')])),
                ]
                query = dns.message.make_query('example.org', 'A')
                try:
                    for attempt in range(25):
                        try:
                            answer = await dns.asyncquery.tcp(query, '127.0.0.1', port=dns_port,
                                                              source='127.0.0.2', timeout=1)
                            break
                        except ConnectionRefusedError:
                            if attempt == 24:
                                raise
                            await asyncio.sleep(0.01)
                    self.assertEqual(answer.answer[0][0].address, '21.22.23.24')
                    answer = await dns.asyncquery.udp(query, '127.0.0.1', port=dns_port, source='127.0.0.2', timeout=1)
                    self.assertEqual(answer.answer[0][0].address, '21.22.23.24')
                    with self.assertRaises(dns.exception.Timeout):
                        await dns.asyncquery.udp(query, '127.0.0.1', port=dns_port, source='127.0.0.3', timeout=0.15)
                    with self.assertRaisesRegex(ValueError, '^relay_tls_certificate$'):
                        await HOST.relay_query(query, edge['relay_upstream'] | {'hostname': 'wrong.example.test'}, trust)
                    with self.assertRaisesRegex(ValueError, '^relay_http_403$'):
                        await HOST.relay_query(query, edge['relay_upstream'] | {'token': 'b' * 64}, trust)
                    edge['relay_upstream']['token'] = 'b' * 64
                    pending = edge_path.with_suffix('.pending')
                    pending.write_text(json.dumps(edge))
                    pending.replace(edge_path)
                    answer = await dns.asyncquery.udp(query, '127.0.0.1', port=dns_port, source='127.0.0.2', timeout=1)
                    self.assertEqual(answer.rcode(), dns.rcode.SERVFAIL)
                finally:
                    for resolver in resolvers:
                        await self.stop(resolver)

    async def test_doh_requires_account_token_even_when_plain_dns_is_enabled(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            cert, key = root / 'fullchain.pem', root / 'privkey.pem'
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                            '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost', '-noenc',
                            '-keyout', str(key), '-out', str(cert), '-days', '1'], check=True, capture_output=True)
            certificate = {'cert_content': cert.read_text(), 'key_content': key.read_text()}
            with patch.object(HOST, 'ROOT', root):
                self.assertEqual(HOST.certificate_files('localhost', certificate)['fullchain.pem'], cert.read_bytes())
                with self.assertRaisesRegex(ValueError, 'does not match'):
                    HOST.certificate_files('other.example.test', certificate)
            with socket.socket() as free:
                free.bind(('127.0.0.1', 0))
                doh_port = free.getsockname()[1]
            policy_path = root / 'policy.json'
            secret = 'a' * 64
            registration_key = 'b' * 64
            policy_path.write_text(json.dumps({
                'doh_host': 'localhost', 'doh_port': doh_port, 'valid_until': int(time.time()) + 180,
                'registration_key': registration_key,
                'config': {'upstream': '1.1.1.1', 'upstream_port': 53, 'domains': [{'domain': 'example.org', 'address': '192.0.2.20'}]},
                'access': [{'ip': '127.0.0.1', 'expires': int(time.time()) + 60,
                            'token_hash': hashlib.sha256(secret.encode()).hexdigest()}],
            }))
            resolver = asyncio.create_task(HOST.serve(policy_path, 0, [(socket.AF_INET, '127.0.0.1')]))
            self.addAsyncCleanup(self.stop, resolver)
            context = ssl.create_default_context(cafile=str(cert))

            async def exchange(token, method):
                for index in range(25):
                    try:
                        reader, writer = await asyncio.open_connection('127.0.0.1', doh_port, ssl=context, server_hostname='localhost')
                        break
                    except ConnectionRefusedError:
                        if index == 24:
                            await resolver
                        await asyncio.sleep(0.01)
                payload = dns.message.make_query('example.org', 'A').to_wire()
                if token.startswith('/register-ip/'):
                    writer.write(f'GET {token} HTTP/1.1\r\nHost: localhost\r\nOrigin: https://panel.example\r\n\r\n'.encode())
                elif method == 'GET':
                    query = base64.urlsafe_b64encode(payload).decode().rstrip('=')
                    writer.write(f'GET /dns-query/{token}?dns={query} HTTP/1.1\r\nHost: localhost\r\n\r\n'.encode())
                else:
                    writer.write((f'POST /dns-query/{token} HTTP/1.1\r\nHost: localhost\r\n'
                                  f'Content-Type: application/dns-message\r\nContent-Length: {len(payload)}\r\n\r\n').encode() + payload)
                await writer.drain()
                response = await asyncio.wait_for(reader.read(), timeout=1)
                writer.close()
                await writer.wait_closed()
                return response.split(b'\r\n\r\n', 1)

            for method in ('GET', 'POST'):
                header, payload = await exchange(secret, method)
                self.assertTrue(header.startswith(b'HTTP/1.1 200'))
                self.assertEqual(dns.message.from_wire(payload).answer[0][0].address, '192.0.2.20')
            header, payload = await exchange('c' * 64, 'GET')
            self.assertTrue(header.startswith(b'HTTP/1.1 403'))
            self.assertFalse(payload)
            expires = int(time.time()) + 600
            account = 'c' * 32
            tag = hmac.new(registration_key.encode(), f'query:{expires}:{account}'.encode(), 'sha256').hexdigest()[:32]
            path = f'/register-ip/{expires}.{account}.{tag}.speedbox-ip.invalid'
            with patch.object(HOST, 'public_ip', return_value='21.22.23.24'):
                header, payload = await exchange(path, 'GET')
                self.assertTrue(header.startswith(b'HTTP/1.1 200'))
                self.assertIn(b'Access-Control-Allow-Origin: *', header)
                self.assertTrue(payload.startswith(f'sbip1:{expires}:21.22.23.24:'.encode()))
                header, payload = await exchange(path.replace(tag, '0' * 32), 'GET')
                self.assertTrue(header.startswith(b'HTTP/1.1 403'))
                self.assertFalse(payload)

    @staticmethod
    async def stop(task):
        task.cancel()
        try:
            await task
        except asyncio.CancelledError:
            pass


if __name__ == '__main__':
    unittest.main()
