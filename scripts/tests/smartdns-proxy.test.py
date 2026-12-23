import asyncio
import hashlib
import json
import socket
import ssl
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import AsyncMock, Mock, patch

import dns.flags
import dns.message
import dns.rcode
import dns.rrset

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import host
import smart_proxy as tls

DOMAIN = 'login.pilot.example.com'


def plan(**changes):
    return {'generation': 'e' * 32, 'pilot': 'c' * 32, 'revision': 'a' * 32, 'role': 'local', 'subject': 34, 'targets': ['8.8.4.4'], 'key': 'b' * 64, 'listen': '9.9.9.9', 'source': '8.8.8.8',
            'domain': DOMAIN, 'asn': 44244, 'until': int(time.time()) + 120} | changes


def authority(query):
    reply = dns.message.make_response(query)
    reply.flags |= dns.flags.AD
    if query.question[0].rdtype == 1:
        reply.answer.extend([dns.rrset.from_text(DOMAIN + '.', 12, 'IN', 'CNAME', 'login.cdn.example.com.'),
                             dns.rrset.from_text('login.cdn.example.com.', 10, 'IN', 'A', '8.8.4.4')])
    return reply


def context(directory):
    key, cert = directory / 'key.pem', directory / 'cert.pem'
    subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                    '-subj', f'/CN={DOMAIN}', '-addext', f'subjectAltName=DNS:{DOMAIN}', '-noenc',
                    '-keyout', str(key), '-out', str(cert), '-days', '1'], check=True, capture_output=True)
    server = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    server.load_cert_chain(str(cert), str(key))
    return server, ssl.create_default_context(cafile=str(cert))


class PolicyTest(unittest.TestCase):
    def test_destination_policy_rejects_private_local_non_v4_and_missing_scope(self):
        raw = plan()
        tls.validate(raw, time.time())
        for invalid in ('::ffff:8.8.8.8', '127.0.0.1', '10.1.2.3', '169.254.169.254', '168.63.129.16', '100.64.1.1', '9.9.9.9', '8.8.8.8'):
            with self.subTest(invalid=invalid), self.assertRaises(ValueError):
                tls.validate(raw | {'targets': [invalid]}, time.time())
        with self.assertRaises(ValueError):
            tls.validate(plan(subject=1, asn=0), time.time())

    def test_sibling_front_can_only_narrow_an_existing_current_dns_permit(self):
        gateway = tls.Proxy(lambda: {}, None)
        source, old, keep = '8.8.8.8', '8.8.4.4', '9.9.9.9'
        until = int(time.time()) + 8
        gateway.restrict_permit(source, ({old}, 30))
        self.assertNotIn(source, gateway.permits)
        gateway.permits[source] = ('revision', 'generation', until, (old, keep))
        gateway.restrict_permit(source, ({keep}, 60))
        self.assertEqual(gateway.permits[source], ('revision', 'generation', until, (keep,)))
        gateway.restrict_permit(source, ({keep}, 2))
        self.assertLess(gateway.permits[source][2], until)
        gateway.restrict_permit(source, ({old}, 20))
        self.assertNotIn(source, gateway.permits)

    def test_proxy_rewrite_respects_lease_asn_qtype_dnssec_and_cache_independence(self):
        secret = 'f' * 64
        proxy = plan(subject=34)
        gateway = Mock(ready=Mock(return_value=True), permits={}, issue=Mock(return_value=int(time.time()) + 10))
        grant = {'ip': '8.8.8.8', 'expires': int(time.time()) + 300, 'subject': 34, 'generation': 'e' * 32, 'verified_until': int(time.time()) + 100,
                 'token_hash': hashlib.sha256(secret.encode()).hexdigest()}
        policy = {'access': [grant], 'valid_until': grant['expires'], 'tls_proxy': proxy}
        query = dns.message.make_query(DOMAIN, 'A')
        for delta in [dict(source='8.8.4.4'), dict(token='c' * 64), dict(asn=23),
                      dict(policy=policy | {'access': [grant, grant | {'subject': 35}]}),
                      dict(policy=policy | {'valid_until': 0}), dict(query=dns.message.make_query(DOMAIN, 'AAAA')),
                      dict(query=dns.message.make_query('unknown.sample.net', 'A')),
                      dict(query=dns.message.make_query(DOMAIN, 'A', want_dnssec=True))]:
            v = dict(query=query, policy=policy, source='8.8.8.8', token=None, asn=44244) | delta
            result = authority(v['query'])
            original = result.to_wire()
            self.assertFalse(host.pilot_answer(v['query'], result, v['policy'], v['source'], v['token'], gateway, lambda _: v['asn'], proxy['listen']))
            self.assertEqual(result.to_wire(), original)
        query.flags |= dns.flags.CD
        self.assertFalse(host.pilot_answer(query, authority(query), policy, grant['ip'], None, gateway, lambda _: 44244, proxy['listen']))
        query.flags &= ~dns.flags.CD
        rejected = authority(query)
        rejected.set_rcode(dns.rcode.NXDOMAIN)
        self.assertFalse(host.pilot_answer(query, rejected, policy, grant['ip'], None, gateway, lambda _: 44244, proxy['listen']))
        result = authority(query)
        self.assertFalse(host.pilot_answer(query, result, policy, grant['ip'], secret, gateway, lambda _: 44244, proxy['listen']))
        result.answer = [dns.rrset.from_text(DOMAIN + '.', 10, 'IN', 'A', '8.8.4.4')]
        self.assertTrue(host.pilot_answer(query, result, policy, grant['ip'], secret, gateway, lambda _: 44244, proxy['listen']))
        self.assertEqual(result.answer[0][0].address, proxy['listen'])
        self.assertLessEqual(result.answer[0].ttl, 10)
        self.assertFalse(result.flags & dns.flags.AD)
        self.assertFalse(result.options)
        gateway.ready.return_value = False
        direct = authority(query)
        self.assertFalse(host.pilot_answer(query, direct, policy, grant['ip'], None, gateway, lambda _: 44244, proxy['listen']))
        self.assertEqual(direct.answer[-1][0].address, '8.8.4.4')

    def test_quota_persists_across_restart_and_only_renews_for_new_revision(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / 'quota.json'
            budget = tls.Quota(path)
            budget.select('a')
            self.assertTrue(budget.take(16384))
            self.assertEqual(budget.remaining(), tls.QUOTA_BYTES - 16384)
            resumed = tls.Quota(path)
            resumed.select('a')
            self.assertEqual(resumed.remaining(), tls.QUOTA_BYTES - 512 * 1024)
            self.assertFalse(resumed.take(tls.QUOTA_BYTES))
            resumed.select('b')
            self.assertEqual(resumed.remaining(), tls.QUOTA_BYTES)

    def test_revocation_refuses_a_stale_policy_update(self):
        raw = plan()
        prior = {'proxy_revocations': {raw['pilot']: time.time() + 150}}
        proposed = {'tls_proxy': raw, 'other_dns': True}
        host.keep_proxy_revocations(proposed, prior)
        self.assertNotIn('tls_proxy', proposed)
        self.assertTrue(proposed['other_dns'])
        renewed = {'tls_proxy': raw | {'pilot': 'b' * 32}}
        host.keep_proxy_revocations(renewed, prior)
        self.assertIn('tls_proxy', renewed)

    def test_legacy_retirement_uses_the_exact_owner_and_unit(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            raw = {'owner': 'b' * 36, 'revision': 'a' * 32}
            (root / 'policy.json').write_text(json.dumps(raw))
            (root / 'unit').write_text('[Service]\nExecStart=/usr/bin/python3 -IB /opt/speedbox-smartdns/release-'
                                      + 'a' * 64 + '/smart_proxy.py serve\n')
            with patch.multiple(tls, ROOT=root, LOCK=root / 'lock', UNIT_FILE=root / 'unit'), \
                    patch.object(tls.subprocess, 'run') as run:
                with self.assertRaisesRegex(tls.Denied, 'proxy_owner_conflict'):
                    tls.retire_standalone(raw | {'owner': 'c' * 36, 'revision': 'b' * 32})
                run.assert_not_called()
                tls.retire_standalone(raw)
                self.assertTrue(json.loads((root / 'policy.json').read_bytes())['revoked'])
                self.assertEqual(run.call_args.args[0], ['systemctl', 'stop', tls.UNIT])


class RelayTest(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.origin_context, self.client_context = context(self.root)
        self.tls_visits = 0

        async def server(reader, writer):
            self.tls_visits += 1
            if payload := await reader.read(8192):
                writer.write(payload[::-1])
                await writer.drain()
            await tls.close(writer)

        self.origin = await asyncio.start_server(server, '127.0.0.1', 0, ssl=self.origin_context)
        self.addAsyncCleanup(self.origin.wait_closed)
        self.addCleanup(self.origin.close)
        self.plan = plan(listen='127.0.0.1', source='127.0.0.1', targets=['127.0.0.1'])
        self.proxy = tls.Proxy(lambda: {'tls_proxy': self.plan, 'valid_until': self.plan['until']}, tls.Quota(self.root/'quota'),
                               port=self.origin.sockets[0].getsockname()[1], context=self.client_context,
                               grant=lambda ip: {'generation': 'e' * 32, 'expires': self.plan['until'], 'verified_until': self.plan['until']})
        self.proxy.listener = True
        self.listener = await asyncio.start_server(self.proxy.forward, '127.0.0.1', 0, family=socket.AF_INET)
        self.addAsyncCleanup(self.listener.wait_closed)
        self.addCleanup(self.listener.close)
        self.port = self.listener.sockets[0].getsockname()[1]

    async def asyncTearDown(self):
        self.origin.close()
        self.listener.close()

    async def test_stale_standby_retries_once_with_fresh_proof_before_client_payload(self):
        boot = 'f' * 32
        actor = 'd' * 32
        pool = tls.Standby()
        relay = tls.Relay(self.client_context, pool)
        relay.remote_boot = boot
        fresh = []
        async def peer(reader, writer):
            try:
                lines = (await reader.readuntil(b'\r\n\r\n')).decode().split('\r\n')
                fields = tls.headers(lines)
                _, stamp, nonce, _ = fields[relay.header.lower()].split(':')
                fresh.append(nonce)
                binding = actor + '|' + fields['x-speedbox-permit']
                tag = tls.proof(self.plan, 'response-stream', int(stamp), nonce, binding)
                signature = tls.hmac.digest(bytes.fromhex(tag), boot.encode(), 'sha256').hex()
                writer.write((f'HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: {relay.protocol}\r\n'
                              f'{relay.header}: {signature}\r\nX-Speedbox-Boot: {boot}\r\n\r\n').encode())
                await writer.drain()
            finally:
                await tls.close(writer)
        server = await asyncio.start_server(peer, '127.0.0.1', 0, ssl=self.origin_context)
        async with server:
            upstream = dict(address='127.0.0.1', port=server.sockets[0].getsockname()[1], hostname=DOMAIN)
            key = (upstream['address'], upstream['port'], DOMAIN, self.plan['revision'], boot)
            reader, writer = Mock(), Mock()
            reader.at_eof.return_value = writer.is_closing.return_value = False
            reader.readuntil = AsyncMock(side_effect=asyncio.IncompleteReadError(b'', 1))
            writer.wait_closed = AsyncMock()
            writer.drain = AsyncMock()
            permit = ('e' * 32, int(time.time()) + 15, ['127.0.0.1'])
            pool.offer(key, reader, writer)
            _, connected = await relay.open(upstream, self.plan, 'stream', actor, permit)
            await tls.close(connected)
            self.assertEqual((pool.retried, pool.opened, len(fresh)), (1, 1, 1))
            self.assertNotIn(fresh[0], writer.write.call_args.args[0].decode())
            reader.readuntil = AsyncMock(return_value=b'HTTP/1.1 403 Forbidden\r\n\r\n')
            pool.offer(key, reader, writer)
            with self.assertRaises(tls.Denied):
                await relay.open(upstream, self.plan, 'stream', actor, permit)
            self.assertEqual((pool.retried, pool.opened), (1, 1))

    async def make_ready(self):
        await self.proxy.measure()
        self.assertIsNone(self.proxy.destination(self.plan))
        self.proxy.samples['127.0.0.1']['after'] = 0
        await self.proxy.measure()
        self.assertEqual(self.proxy.destination(self.plan), '127.0.0.1')

    async def test_tls_passthrough_admission_readiness_and_fallback(self):
        await self.make_ready()
        self.assertTrue(self.proxy.ready(self.plan))
        self.assertTrue(self.proxy.issue('127.0.0.1', self.plan, self.plan['targets'], 15))
        visits = self.tls_visits
        with self.assertRaises((OSError, asyncio.TimeoutError)):
            await asyncio.wait_for(asyncio.open_connection('127.0.0.1', self.port, local_addr=('127.0.0.2', 0),
                ssl=self.client_context, server_hostname=DOMAIN), 3)
        with self.assertRaises((OSError, asyncio.TimeoutError)):
            await asyncio.wait_for(asyncio.open_connection('127.0.0.1', self.port,
                ssl=self.client_context, server_hostname='other.sample.net'), 3)
        self.assertEqual(self.tls_visits, visits)
        reader, writer = await asyncio.open_connection('127.0.0.1', self.port, ssl=self.client_context, server_hostname=DOMAIN)
        self.assertEqual(writer.get_extra_info('ssl_object').getpeercert()['subjectAltName'], (('DNS', DOMAIN),))
        writer.write(b'request+reply')
        await writer.drain()
        self.assertEqual(await reader.readexactly(13), b'ylper+tseuqer')
        await tls.close(writer)
        self.assertEqual(self.proxy.counts['forwarded'], 1)
        self.proxy.samples.clear()
        self.assertFalse(self.proxy.ready(self.plan))
        self.assertEqual(self.proxy.counts['proxy_access_denied'], 1)
        self.assertEqual(self.proxy.counts['proxy_name_denied'], 1)

    async def test_fragmented_client_hello_has_a_single_routing_name(self):
        outgoing, incoming = ssl.MemoryBIO(), ssl.MemoryBIO()
        conn = self.client_context.wrap_bio(incoming, outgoing, server_side=False, server_hostname=DOMAIN)
        with self.assertRaises(ssl.SSLWantReadError):
            conn.do_handshake()
        record = outgoing.read()
        hello = record[5:]
        parts = [hello[:7], hello[7:43], hello[43:]]
        packet = b''.join(record[:3] + len(block).to_bytes(2, 'big') + block for block in parts)
        reader = asyncio.StreamReader()
        reader.feed_data(packet[1:])
        reader.feed_eof()
        name, captured = await tls.client_hello(reader, packet[:1])
        self.assertEqual(name, DOMAIN)
        self.assertEqual(captured, packet)
        self.assertGreaterEqual(len(captured), len(record))


if __name__ == '__main__':
    unittest.main()
