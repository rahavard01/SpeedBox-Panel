import asyncio
import base64
import hashlib
import importlib.util
import json
import socket
import ssl
import sys
import struct
import subprocess
import tempfile
import time
import unittest
from contextlib import ExitStack
from pathlib import Path
from unittest.mock import patch

import dns.asyncquery
import dns.edns
import dns.exception
import dns.flags
import dns.message
import dns.rcode
import dns.rrset


sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
SPEC = importlib.util.spec_from_file_location('smartdns_host', Path(__file__).resolve().parents[1] / 'smartdns/host.py')
HOST = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(HOST)
LOOPBACK = '127.0.0.1'
USER = 'a' * 64
RELAY = 'b' * 64
HOSTNAME = 'dns.example.test'


def digest(token):
    return hashlib.sha256(token.encode()).hexdigest()


def free_ports(count):
    sockets = [socket.socket() for _ in range(count)]
    try:
        for sock in sockets:
            sock.bind((LOOPBACK, 0))
        return [sock.getsockname()[1] for sock in sockets]
    finally:
        for sock in sockets:
            sock.close()


class SmartDnsProtocolTest(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.upstream_calls = []
        mocks = ExitStack()
        self.addCleanup(mocks.close)
        cert = self.root / 'fullchain.pem'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                        '-subj', f'/CN={HOSTNAME}', '-addext', f'subjectAltName=DNS:{HOSTNAME}',
                        '-noenc', '-keyout', str(self.root / 'privkey.pem'), '-out', str(cert), '-days', '1'],
                       check=True, capture_output=True)
        self.tls = ssl.create_default_context(cafile=str(cert))
        mocks.enter_context(patch.object(HOST.ssl, 'create_default_context', return_value=self.tls))
        start_server = asyncio.start_server

        async def loopback_only(callback, address, port, **kwargs):
            return await start_server(callback, address or getattr(self, 'bind', LOOPBACK), port, **kwargs)

        mocks.enter_context(patch.object(asyncio, 'start_server', side_effect=loopback_only))

    async def start(self, *, config=None, pilot=None, origin=None, outbound=None, resolver=None, lease_age=None, bind=LOOPBACK):
        self.bind = bind
        dns_port, https_port = free_ports(2)
        expires = int(time.time()) + 120
        policy = {
            'doh_host': HOSTNAME, 'doh_port': https_port, 'valid_until': expires,
            'access': [{'ip': bind, 'expires': expires, 'token_hash': digest(USER)}],
            'config': config or {'upstream': LOOPBACK, 'upstream_port': 55353, 'domains': []},
        }
        if pilot:
            policy['pilot'] = pilot
        if origin:
            policy['relay_token_hash'] = digest(origin)
        if outbound:
            policy['relay_upstream'] = {'hostname': HOSTNAME, 'address': LOOPBACK, 'port': outbound, 'token': RELAY}
        if resolver:
            policy['resolver'] = resolver
        path = self.root / f'{dns_port}.json'
        if lease_age is None:
            path.write_text(json.dumps(policy))
        else:
            from smartdns_lease_fixture import signed_fixture
            path = signed_fixture(self.root, dns_port, policy, lease_age)
        task = asyncio.create_task(HOST.serve(path, dns_port, [(socket.AF_INET6 if ':' in bind else socket.AF_INET, bind)]))
        self.addAsyncCleanup(self.stop, task)
        for _ in range(40):
            if task.done():
                await task
            try:
                _, writer = await asyncio.open_connection(bind, dns_port)
                writer.close()
                await writer.wait_closed()
                return dns_port, https_port
            except ConnectionRefusedError:
                await asyncio.sleep(.01)
        self.fail('Smart DNS listener did not start.')

    @staticmethod
    async def stop(task):
        task.cancel()
        try:
            await task
        except asyncio.CancelledError:
            pass

    async def http(self, query, endpoint, *, token=USER, route='dns-query', method='POST', source=LOOPBACK, forwarded=None):
        reader, writer = await asyncio.open_connection(getattr(self, 'bind', LOOPBACK), endpoint, ssl=self.tls, server_hostname=HOSTNAME, local_addr=(source, 0))
        body = query.to_wire()
        path = f'/{route}/{token}'
        if method == 'GET':
            path += '?dns=' + base64.urlsafe_b64encode(body).decode().rstrip('=')
            body = b''
        try:
            claimed = f'X-Forwarded-For: {forwarded}\r\n' if forwarded else ''
            writer.write((f'{method} {path} HTTP/1.1\r\nHost: {HOSTNAME}\r\n{claimed}'
                          f'Content-Type: application/dns-message\r\nContent-Length: {len(body)}\r\n'
                          'Connection: close\r\n\r\n').encode() + body)
            await writer.drain()
            headers, response = (await asyncio.wait_for(reader.read(), 2)).split(b'\r\n\r\n', 1)
            return int(headers.split()[1]), dns.message.from_wire(response) if response else None
        finally:
            writer.close()
            await writer.wait_closed()

    async def test_same_network_required_for_warm_cache_and_doh_during_management_outage(self):
        for age in (0, 220):
            plain, tls = await self.start(lease_age=age, resolver=self.automatic_policy('local'),
                config={'upstream': None, 'upstream_port': 53, 'domains': []})
            q = dns.message.make_query('bound.example', 'A')
            before = len(self.upstream_calls)
            with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
                for method in ('GET', 'POST'):
                    self.assertEqual((await self.http(q, tls, method=method))[0], 200)
                    code, payload = await self.http(q, tls, method=method, source='127.0.0.2', forwarded=LOOPBACK)
                    self.assertEqual((code, payload), (403, None))
                    self.assertEqual((await self.http(q, tls, method=method))[0], 200)
                for exchange in (dns.asyncquery.tcp, dns.asyncquery.udp):
                    answer = await exchange(q, LOOPBACK, port=plain, source=LOOPBACK, timeout=1)
                    self.assertEqual(answer.answer[0][0].address, '192.0.2.8')
                    with self.assertRaises((EOFError, dns.exception.Timeout, asyncio.TimeoutError)):
                        await exchange(q, LOOPBACK, port=plain, source='127.0.0.2', timeout=.25)
            self.assertEqual(len([v for v in self.upstream_calls[before:] if v[2].question[0].name == q.question[0].name]), 1)

    async def test_native_ipv6_registration_serves_udp_tcp_and_private_https(self):
        try:
            with socket.socket(socket.AF_INET6) as check:
                check.bind(('::1', 0))
        except OSError:
            self.skipTest('IPv6 loopback not available on this kernel')
        plain, https = await self.start(lease_age=220, bind='::1', config={'upstream': LOOPBACK, 'upstream_port': 53,
            'domains': [{'domain': 'ipv6-client.example', 'address': '192.0.2.9'}]})
        query = dns.message.make_query('ipv6-client.example', 'A')
        for exchange in (dns.asyncquery.udp, dns.asyncquery.tcp):
            reply = await exchange(query, '::1', source='::1', port=plain, timeout=1)
            self.assertEqual(reply.answer[0][0].address, '192.0.2.9')
        code, reply = await self.http(query, https, source='::1')
        self.assertEqual((code, reply.answer[0][0].address), (200, '192.0.2.9'))
        self.assertEqual((await self.http(query, https, token='7' * 64, source='::1'))[0], 403)

    async def upstream(self, query, where, *, port, timeout):
        self.upstream_calls.append((where, port, query))
        reply = dns.message.make_response(query, recursion_available=True)
        reply.flags |= dns.flags.AD
        question = query.question[0]
        options = [dns.edns.GenericOption(65001, b'upstream-only')]
        if query.options:
            ecs = query.options[0]
            options += [dns.edns.ECSOption(ecs.address, ecs.srclen, ecs.srclen)]
        reply.use_edns(0, 0, 4096, options=options)
        kind = question.rdtype
        if kind in (dns.rdatatype.A, dns.rdatatype.AAAA):
            address = '192.0.2.8' if kind == dns.rdatatype.A else '2001:db8::8'
            reply.answer.append(dns.rrset.from_text(question.name, 23, 'IN', kind, address))
        return reply, False

    async def test_recovery_rechecks_subscription_before_returning_an_inflight_doh_reply(self):
        import smart_lease

        port, https = await self.start(lease_age=250)
        path = self.root / f'node-{port}' / 'policy.json'
        entered, finish = asyncio.Event(), asyncio.Event()

        async def slow(*args, **kwargs):
            entered.set()
            await finish.wait()
            return await self.upstream(*args, **kwargs)

        query = dns.message.make_query('recover.example.test.', 'A')
        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=slow):
            pending = asyncio.create_task(self.http(query, https))
            await asyncio.wait_for(entered.wait(), 2)
            data = json.loads(path.read_bytes())
            issued = time.time_ns() // 1000
            data.update(access=[], access_issued_at=issued, valid_until=issued // 1_000_000 + 180,
                        dns_lease={'version': 1, 'until': issued // 1_000_000 + 3600})
            smart_lease.publish(data, path, lambda dst, value, group: dst.write_bytes(value), 0)
            updated = path.with_suffix('.new')
            updated.write_text(json.dumps(data))
            updated.replace(path)
            finish.set()
            self.assertEqual((await pending)[0], 403)
            self.assertEqual((await self.http(query, https))[0], 403)
        self.assertEqual(len(self.upstream_calls), 1)

    async def test_offline_ordinary_dns_over_all_listeners_and_relay(self):
        origin = await self.start(origin=RELAY, lease_age=240)
        edge = await self.start(outbound=origin[1], lease_age=240)
        query = dns.message.make_query('offline.example.test.', 'A', use_edns=0)
        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            for plain, https in (origin, edge):
                for exchange in (dns.asyncquery.udp, dns.asyncquery.tcp):
                    reply = await exchange(query, LOOPBACK, port=plain, timeout=2)
                    self.assertEqual(reply.answer[0][0].address, '192.0.2.8')
                for method in ('GET', 'POST'):
                    code, reply = await self.http(query, https, method=method)
                    self.assertEqual((code, reply.rcode()), (200, dns.rcode.NOERROR))
                self.assertEqual((await self.http(query, https, token='f' * 64))[0], 403)
            self.assertEqual(len(self.upstream_calls), 8)

    async def test_edns_contract_for_direct_and_tunneled_udp_tcp_and_doh(self):
        origin = await self.start(origin=RELAY)
        ingress = await self.start(outbound=origin[1])
        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            for plain, https in (origin, ingress):
                for protocol in ('UDP', 'TCP', 'GET', 'POST'):
                    for kind in ('A', 'AAAA'):
                        for edns in (False, 0):
                            with self.subTest(plain=plain, protocol=protocol, kind=kind, edns=edns):
                                query = dns.message.make_query('cdn.example.test.', kind, use_edns=edns, payload=760)
                                if query.edns == 0:
                                    query.use_edns(0, dns.flags.DO, 760,
                                        options=[dns.edns.GenericOption(65000, b'device-only')])
                                query.flags |= dns.flags.CD
                                if protocol in ('GET', 'POST'):
                                    status, reply = await self.http(query, https, method=protocol)
                                    self.assertEqual(status, 200)
                                else:
                                    exchange = dns.asyncquery.udp if protocol == 'UDP' else dns.asyncquery.tcp
                                    reply = await exchange(query, LOOPBACK, port=plain, timeout=2)
                                self.assertEqual(reply.id, query.id)
                                self.assertEqual(reply.question, query.question)
                                self.assertEqual(reply.edns, query.edns)
                                self.assertFalse(reply.options)
                                self.assertEqual(reply.answer[0].ttl, 23)
                                self.assertTrue(reply.flags & dns.flags.CD)
                                self.assertFalse(reply.flags & dns.flags.AD)
                                sent = self.upstream_calls[-1][2]
                                self.assertFalse(sent.options)
                                self.assertEqual(sent.payload, HOST.DNS_UDP_LIMIT)
                                self.assertEqual(bool(sent.ednsflags & dns.flags.DO), query.edns == 0)

    async def test_opt_in_pilot_recomputes_ecs_and_controls_resolver_and_relay_roles(self):
        origin = await self.start(origin=RELAY, pilot={'route': 'origin', 'ecs': True})
        cases = [
            ('local', True, 24, 55354), ('relay', True, 24, 55353),
            ('local', False, 0, 55354), ('relay', False, 0, 55353),
        ]
        forged = dns.edns.ECSOption('198.51.100.222', 32)
        public_ip = HOST.public_ip

        def simulated_source(source):
            return '8.45.61.242' if source == LOOPBACK else public_ip(source)

        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream), \
                patch.object(HOST, 'public_ip', side_effect=simulated_source):
            for route, ecs, prefix, expected_port in cases:
                with self.subTest(route=route, ecs=ecs):
                    ingress = await self.start(outbound=origin[1], pilot={'route': route, 'ecs': ecs},
                        config={'upstream': LOOPBACK, 'upstream_port': 55354, 'domains': []})
                    for option in (None, forged):
                        query = dns.message.make_query('cdn.example.test.', 'AAAA',
                            use_edns=(0 if option else False), options=([option] if option else None))
                        reply = await dns.asyncquery.udp(query, LOOPBACK, port=ingress[0], timeout=2)
                        self.assertEqual(reply.edns, query.edns)
                        self.assertFalse(reply.options)
                        self.assertEqual(self.upstream_calls[-1][1], expected_port)
                        upstream_option, = self.upstream_calls[-1][2].options
                        self.assertEqual(upstream_option.srclen, prefix)
                        self.assertEqual(upstream_option.address, '8.45.61.0' if ecs else '0.0.0.0')

            query = dns.message.make_query('cdn.example.test.', 'A', options=[dns.edns.ECSOption('0.0.0.0', 0)])
            self.assertEqual((await self.http(query, origin[1], route='relay-dns'))[0], 403)
            self.assertEqual((await self.http(query, origin[1], token=RELAY, method='GET'))[0], 403)
            self.assertEqual((await self.http(query, origin[1], token=RELAY, route='relay-dns', method='GET'))[0], 403)
            status, response = await self.http(query, origin[1], token=RELAY, route='relay-dns')
            self.assertEqual(status, 200)
            self.assertEqual(response.options, (dns.edns.ECSOption('0.0.0.0', 0),))
            plain = dns.message.make_query('cdn.example.test.', 'A', use_edns=False)
            _, response = await self.http(plain, origin[1], token=RELAY, route='relay-dns')
            self.assertEqual(response.edns, -1)
            oversized = dns.message.make_query('cdn.example.test.', 'A', options=[dns.edns.ECSOption('8.45.61.242', 32)])
            _, response = await self.http(oversized, origin[1], token=RELAY, route='relay-dns')
            self.assertEqual(response.rcode(), dns.rcode.FORMERR)
            _, response = await self.http(oversized, origin[1], token=RELAY)
            self.assertEqual(response.rcode(), dns.rcode.NOERROR)
            self.assertFalse(self.upstream_calls[-1][2].options)

    async def test_ecs_opt_out_prefix_limits_and_ipv6_are_independent_of_transport(self):
        pilot = {'route': 'local', 'ecs': True}
        ipv6 = '2001:4860:dd:abcd::5'
        self.assertEqual(HOST.upstream_ecs(None, ipv6, pilot, None),
                         dns.edns.ECSOption('2001:4860:dd:ab00::', 56))
        short = dns.edns.ECSOption('2001:db8::', 44)
        self.assertEqual(HOST.upstream_ecs(short, ipv6, pilot, None),
                         dns.edns.ECSOption('2001:4860:d0::', 44))
        zero = dns.edns.ECSOption('::', 0)
        self.assertEqual(HOST.upstream_ecs(zero, ipv6, pilot, None), zero)
        self.assertIsNone(HOST.upstream_ecs(short, ipv6, None, None))
        self.assertEqual(HOST.upstream_ecs(None, '10.0.0.4', pilot, None), dns.edns.ECSOption('0.0.0.0', 0))
        forged_response = dns.message.Message()
        forged_response.use_edns(0, options=[dns.edns.ECSOption('2001:db8::', 56, 56)])
        self.assertEqual(HOST.response_ecs(forged_response, HOST.upstream_ecs(None, ipv6, pilot, None)), ())
        origin = await self.start(origin=RELAY, pilot={'route': 'origin', 'ecs': True})
        ingress = await self.start(outbound=origin[1], pilot={'route': 'relay', 'ecs': True})
        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            query = dns.message.make_query('cdn.example.test.', 'A', options=[dns.edns.ECSOption('0.0.0.0', 0)])
            _, response = await self.http(query, ingress[1])
            self.assertFalse(response.options)
            self.assertEqual(self.upstream_calls[-1][2].options, (dns.edns.ECSOption('0.0.0.0', 0),))

    async def test_dns_errors_passthrough_negative_answer_and_blocked_meta_queries(self):
        plain, https = await self.start()
        before = len(self.upstream_calls)
        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            badvers = dns.message.make_query('cdn.example.test.', 'A')
            badvers.use_edns(1)
            _, reply = await self.http(badvers, https)
            self.assertEqual(reply.rcode(), dns.rcode.BADVERS)
            self.assertEqual(reply.edns, 0)
            for kind in ('AXFR', 'IXFR', 'ANY'):
                query = dns.message.make_query('cdn.example.test.', kind, use_edns=False)
                reply = await dns.asyncquery.tcp(query, LOOPBACK, port=plain, timeout=2)
                self.assertEqual(reply.rcode(), dns.rcode.REFUSED)
                self.assertEqual(reply.edns, -1)
            self.assertEqual(len(self.upstream_calls), before)

        async def fail_or_negative(query, *args, **kwargs):
            name = query.question[0].name.to_text()
            if name.startswith('timeout'):
                raise dns.exception.Timeout
            reply = dns.message.make_response(query, recursion_available=True)
            if name.startswith('extended'):
                reply.set_rcode(dns.rcode.BADVERS)
            else:
                if name.startswith('missing'):
                    reply.set_rcode(dns.rcode.NXDOMAIN)
                reply.authority.append(dns.rrset.from_text('example.test.', 150, 'IN', 'SOA',
                    'ns.example.test. dns.example.test. 1 10 10 10 60'))
            return reply, False

        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=fail_or_negative):
            for name, rcode in [('extended', dns.rcode.SERVFAIL), ('timeout', dns.rcode.SERVFAIL),
                                ('missing', dns.rcode.NXDOMAIN), ('nodata', dns.rcode.NOERROR)]:
                for edns in (False, 0):
                    query = dns.message.make_query(f'{name}.example.test.', 'AAAA', use_edns=edns)
                    reply = await dns.asyncquery.udp(query, LOOPBACK, port=plain, timeout=2)
                    self.assertEqual(reply.rcode(), rcode)
                    self.assertEqual(reply.edns, query.edns)
                    if name in ('missing', 'nodata'):
                        self.assertEqual(reply.authority[0].ttl, 150)
                        self.assertEqual(reply.authority[0][0].minimum, 60)

    async def test_resource_records_and_dnssec_flags_survive_ipv4_only_forwarding(self):
        source, _ = await self.start()
        origin = 'cdn.example.test.'
        target = 'target.example.test.'
        cases = {
            'A': [dns.rrset.from_text(origin, 90, 'IN', 'CNAME', target),
                  dns.rrset.from_text(target, 80, 'IN', 'A', '192.0.2.5')],
            'AAAA': [dns.rrset.from_text(origin, 90, 'IN', 'AAAA', '2001:db8::5')],
            'HTTPS': [dns.rrset.from_text(origin, 90, 'IN', 'HTTPS', '1 . alpn=h2 ipv4hint=192.0.2.5')],
            'SVCB': [dns.rrset.from_text(origin, 90, 'IN', 'SVCB', '1 . alpn=h2')],
            'PTR': [dns.rrset.from_text(origin, 90, 'IN', 'PTR', target)],
            'DNSKEY': [dns.rrset.from_text(origin, 90, 'IN', 'DNSKEY', '256 3 15 AQIDBA==')],
        }

        async def upstream(query, *args, **kwargs):
            reply = dns.message.make_response(query)
            reply.flags |= dns.flags.AD
            self.assertTrue(query.ednsflags & dns.flags.DO)
            self.assertTrue(query.flags & dns.flags.CD)
            reply.answer = cases[dns.rdatatype.to_text(query.question[0].rdtype)]
            return reply, False

        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=upstream):
            for kind, records in cases.items():
                query = dns.message.make_query(origin, kind, want_dnssec=True)
                query.flags |= dns.flags.CD | dns.flags.AD
                reply = await dns.asyncquery.tcp(query, LOOPBACK, port=source, timeout=2)
                self.assertEqual(reply.answer, records)
                self.assertTrue(reply.ednsflags & dns.flags.DO)
                self.assertTrue(reply.flags & dns.flags.CD)
                self.assertFalse(reply.flags & dns.flags.AD)

    async def test_large_answer_retries_upstream_tcp_then_preserves_device_budget(self):
        class TruncatingUpstream(asyncio.DatagramProtocol):
            def connection_made(self, transport):
                self.transport = transport

            def datagram_received(self, payload, peer):
                query = dns.message.from_wire(payload)
                reply = dns.message.make_response(query)
                reply.flags |= dns.flags.TC
                self.transport.sendto(reply.to_wire(), peer)

        tcp_requests = []

        async def tcp_upstream(reader, writer):
            size, = struct.unpack('!H', await reader.readexactly(2))
            query = dns.message.from_wire(await reader.readexactly(size))
            tcp_requests.append(query)
            reply = dns.message.make_response(query)
            value = ' '.join(f'"{chr(65 + index) * 230}"' for index in range(4))
            reply.answer.append(dns.rrset.from_text(query.question[0].name, 90, 'IN', 'TXT', value))
            wire = reply.to_wire(max_size=65535)
            writer.write(struct.pack('!H', len(wire)) + wire)
            await writer.drain()
            writer.close()
            await writer.wait_closed()

        server = await asyncio.start_server(tcp_upstream, LOOPBACK, 0)
        self.addAsyncCleanup(server.wait_closed)
        self.addCleanup(server.close)
        upstream_port = server.sockets[0].getsockname()[1]
        udp, _ = await asyncio.get_running_loop().create_datagram_endpoint(TruncatingUpstream,
            local_addr=(LOOPBACK, upstream_port))
        self.addCleanup(udp.close)
        origin = await self.start(origin=RELAY, config={'upstream': LOOPBACK, 'upstream_port': upstream_port, 'domains': []})
        ingress = await self.start(outbound=origin[1])
        query = dns.message.make_query('large.example.test.', 'TXT', use_edns=False)
        for plain, https in (origin, ingress):
            reply = await dns.asyncquery.udp(query, LOOPBACK, port=plain, timeout=2, raise_on_truncation=False)
            self.assertTrue(reply.flags & dns.flags.TC)
            self.assertEqual(reply.edns, -1)
            reply = await dns.asyncquery.tcp(query, LOOPBACK, port=plain, timeout=2)
            self.assertFalse(reply.flags & dns.flags.TC)
            self.assertEqual(len(reply.answer[0][0].strings), 4)
            _, reply = await self.http(query, https)
            self.assertFalse(reply.flags & dns.flags.TC)
            self.assertEqual(reply.edns, -1)
            self.assertEqual(len(reply.answer[0][0].strings), 4)
        self.assertEqual(len(tcp_requests), 6)

    @staticmethod
    def automatic_policy(site, evidence=None):
        return {'version': 1, 'site': site, 'catalog_revision': 'test-1',
                'catalog': [{'id': 'alpha', 'address': '1.1.1.1', 'ecs': False},
                            {'id': 'bravo', 'address': '8.8.8.8', 'ecs': True}],
                'evidence': evidence or [], 'probe_name': 'example.com.',
                'cache_entries': 64, 'cache_bytes': 65536}

    async def test_automatic_cache_checks_access_and_rolls_back_to_pinned_resolver(self):
        config = {'upstream': None, 'upstream_port': 53, 'domains': []}
        plain, https = await self.start(config=config, resolver=self.automatic_policy('local'))
        path = self.root / f'{plain}.json'
        policy = json.loads(path.read_text())

        def replace(value):
            staging = path.with_suffix('.next')
            staging.write_text(json.dumps(value))
            staging.replace(path)

        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            for use_edns in (False, 0):
                query = dns.message.make_query('cdn.example.test.', 'A')
                query.use_edns(use_edns)
                status, answer = await self.http(query, https)
                self.assertEqual(status, 200)
                self.assertEqual(answer.id, query.id)
                self.assertEqual(answer.edns, query.edns)
                self.assertFalse(answer.options)
            self.assertEqual(len(self.upstream_calls), 1)
            self.assertEqual(self.upstream_calls[-1][:2], ('1.1.1.1', 53))

            replace(policy | {'access': []})
            self.assertEqual((await self.http(query, https))[0], 403)
            self.assertEqual(len(self.upstream_calls), 1)
            replace(policy | {'resolver': self.automatic_policy('local') | {'catalog_revision': 'test-2'}})
            self.assertEqual((await self.http(query, https))[0], 200)
            self.assertEqual(len(self.upstream_calls), 2)

            policy.pop('resolver')
            policy['config'] = config | {'upstream': '9.9.9.9', 'upstream_port': 5353}
            replace(policy)
            self.assertEqual((await self.http(query, https))[0], 200)
            self.assertEqual(self.upstream_calls[-1][:2], ('9.9.9.9', 5353))

    async def test_authenticated_smart_relay_reuses_tls_and_isolates_concurrent_replies(self):
        from smart_relay import POOL_SIZE, RelayPool
        from smart_resolver import InvalidResponse

        config = {'upstream': None, 'upstream_port': 53, 'domains': []}
        _, https = await self.start(config=config, origin=RELAY, resolver=self.automatic_policy('foreign'))
        peer = {'address': LOOPBACK, 'hostname': HOSTNAME, 'port': https, 'token': RELAY}
        client = RelayPool(peer, self.tls)
        wrong = RelayPool(peer | {'token': USER}, self.tls)
        wrong_name = RelayPool(peer | {'hostname': 'wrong.example.test'}, self.tls)
        self.addCleanup(client.close)
        self.addCleanup(wrong.close)
        self.addCleanup(wrong_name.close)

        def query(index):
            return dns.message.make_query(f'cdn{index}.example.test.', 'A')

        with patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            for index in range(6):
                request = query(index)
                self.assertTrue(request.is_response(await client.request('alpha', request)))
            self.assertEqual(client.handshakes, 1)
            self.assertEqual(client.reused, 5)
            requests = [query(index) for index in range(6, 22)]
            answers = await asyncio.gather(*(client.request('alpha', request) for request in requests))
            self.assertTrue(all(request.is_response(answer) for request, answer in zip(requests, answers)))
            self.assertLessEqual(client.handshakes, POOL_SIZE)
            self.assertEqual(len(self.upstream_calls), 22)
            with self.assertRaises(InvalidResponse):
                await wrong.request('alpha', query(23))
            with self.assertRaises(InvalidResponse):
                await client.request('unlisted', query(24))
            with self.assertRaisesRegex(InvalidResponse, 'relay_tls_certificate'):
                await wrong_name.request('alpha', query(25))
            self.assertEqual(len(self.upstream_calls), 22)
            self.assertEqual((await self.http(query(26), https, token=RELAY))[0], 403)
            with patch.object(HOST.ssl, 'create_default_context', return_value=self.tls):
                diagnostic = await HOST.check_smart_relay(self.automatic_policy('iran'), peer)
            self.assertEqual(diagnostic.rcode(), dns.rcode.NOERROR)
            self.assertEqual(self.upstream_calls[-1][2].question[0].name.to_text(), 'example.com.')

    async def test_reviewed_foreign_route_uses_catalog_and_survives_a_disconnected_tunnel(self):
        from smart_networks import Networks

        config = {'upstream': None, 'upstream_port': 53, 'domains': []}
        origin = await self.start(config=config, origin=RELAY, resolver=self.automatic_policy('foreign'))
        evidence = [{'asn': 64496, 'suffix': 'example.test.', 'type': 'A', 'resolver': 'bravo',
                     'route': 'remote', 'ecs': True, 'attempts': 20, 'successes': 19, 'expires': int(time.time()) + 60}]
        edge = await self.start(config=config, outbound=origin[1], resolver=self.automatic_policy('iran', evidence))
        old = HOST.public_ip

        def simulate_source(source):
            return '8.45.61.242' if source == LOOPBACK else old(source)

        with patch.object(Networks, 'lookup', return_value=(64496, 'Lab network')), \
                patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream), \
                patch.object(HOST, 'public_ip', side_effect=simulate_source):
            query = dns.message.make_query('qualified.example.test.', 'A')
            reply = await dns.asyncquery.udp(query, LOOPBACK, port=edge[0], timeout=2)
            self.assertEqual(reply.edns, -1)
            self.assertFalse(reply.options)
            selected = self.upstream_calls[-1]
            self.assertEqual(selected[:2], ('8.8.8.8', 53))
            self.assertEqual(selected[2].options, (dns.edns.ECSOption('8.45.61.0', 24),))

            unreachable, = free_ports(1)
            broken = await self.start(config=config, outbound=unreachable, resolver=self.automatic_policy('iran', evidence))
            before = len(self.upstream_calls)
            reply = await dns.asyncquery.udp(query, LOOPBACK, port=broken[0], timeout=3)
            self.assertEqual(reply.rcode(), dns.rcode.NOERROR)
            self.assertEqual(len(self.upstream_calls), before + 1)
            self.assertEqual(self.upstream_calls[-1][:2], ('1.1.1.1', 53))

    async def test_shared_large_reply_all_device_contracts_cold_and_warm(self):
        from smart_networks import Networks
        from smart_resolver import SmartResolver

        config = {'upstream': None, 'upstream_port': 53, 'domains': []}
        origin = await self.start(config=config, origin=RELAY, resolver=self.automatic_policy('foreign'))
        evidence = [{'asn': 64496, 'suffix': 'example.test.', 'type': '*', 'resolver': 'bravo',
                     'route': 'remote', 'ecs': False, 'attempts': 20, 'successes': 20, 'expires': int(time.time()) + 90}]
        edge = await self.start(config=config, outbound=origin[1], resolver=self.automatic_policy('iran', evidence))
        local = await self.start(config=config, resolver=self.automatic_policy('local'))
        gate = asyncio.Event()
        joined = asyncio.Event()
        forwards = 0
        calls = []
        original = SmartResolver.forward

        async def forward(engine, *args):
            nonlocal forwards
            if engine.policy['site'] != 'foreign':
                forwards += 1
                if forwards == 4:
                    joined.set()
            return await original(engine, *args)

        async def upstream(q, *args, **kwargs):
            calls.append(q.question[0].name)
            await gate.wait()
            ans = dns.message.make_response(q)
            name = q.question[0].name
            ans.answer.append(dns.rrset.from_text(name, 60, 'IN', 'TXT', *['"' + str(i) + 'x' * 170 + '"' for i in range(4)]))
            ans.authority.append(dns.rrset.from_text('example.test.', 61, 'IN', 'NS', 'ns.example.test.'))
            ans.additional.append(dns.rrset.from_text('ns.example.test.', 62, 'IN', 'A', '192.0.2.8'))
            return ans, False

        async def send(kind, endpoint, name):
            q = dns.message.make_query(name, 'TXT', use_edns=0 if kind != 'small' else False, payload=1232)
            if kind == 'doh':
                code, ans = await self.http(q, endpoint[1])
                self.assertEqual(code, 200)
            else:
                client = dns.asyncquery.tcp if kind == 'tcp' else dns.asyncquery.udp
                ans = await client(q, LOOPBACK, port=endpoint[0], timeout=3)
            self.assertEqual(ans.id, q.id)
            self.assertEqual(bool(ans.flags & dns.flags.TC), kind == 'small')
            self.assertEqual([len(section) for section in (ans.answer, ans.authority, ans.additional)],
                             [0, 0, 0] if kind == 'small' else [1, 1, 1])
            if kind != 'small':
                self.assertEqual(len(ans.answer[0]), 4)
                self.assertGreaterEqual(ans.authority[0].ttl, 58)

        with patch.object(Networks, 'lookup', return_value=(64496, 'lab')), patch.object(SmartResolver, 'forward', forward), patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=upstream):
            for endpoint in (local, edge):
                for first in ('small', 'large', 'tcp', 'doh'):
                    name = f'{first}-{endpoint[0]}.example.test.'
                    before = len(calls)
                    gate.clear()
                    joined.clear()
                    forwards = 0
                    kinds = [first] + [k for k in ('small', 'large', 'tcp', 'doh') if k != first]
                    jobs = [asyncio.create_task(send(first, endpoint, name))]
                    await asyncio.sleep(.015)
                    jobs.extend(asyncio.create_task(send(k, endpoint, name)) for k in kinds[1:])
                    try:
                        await asyncio.wait_for(joined.wait(), 2)
                    finally:
                        gate.set()
                        await asyncio.gather(*jobs)
                    await asyncio.gather(*(send(k, endpoint, name) for k in reversed(kinds)))
                    self.assertEqual(len(calls), before + 1)

    async def test_ipv4_dns_stays_available_with_a_corrupt_asn_snapshot_and_no_panel(self):
        import smart_networks

        (self.root / 'asn.sqlite3').write_bytes(b'corrupt SQLite file')
        stats_file = self.root / 'resolver.json'
        async def read_stats():
            while True:
                if stats_file.exists():
                    return json.loads(stats_file.read_bytes())
                await asyncio.sleep(.01)

        evidence = [{'asn': 64496, 'suffix': 'example.test.', 'type': 'A', 'resolver': 'bravo',
                     'route': 'local', 'ecs': True, 'attempts': 20, 'successes': 20, 'expires': int(time.time()) + 60}]
        with patch.dict(HOST.os.environ, {'STATE_DIRECTORY': str(self.root), 'RUNTIME_DIRECTORY': str(self.root)}), \
                patch.object(HOST, 'MAINTENANCE_SECONDS', .02), patch.object(HOST, 'STATS', stats_file), \
                patch.object(smart_networks, 'run_worker', side_effect=AssertionError('node download')) as worker, \
                patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=self.upstream):
            config = {'upstream': None, 'upstream_port': 53, 'domains': []}
            edge, _ = await self.start(config=config, resolver=self.automatic_policy('iran', evidence))
            request = dns.message.make_query('cdn.example.test.', 'A')
            reply = await dns.asyncquery.udp(request, LOOPBACK, port=edge, timeout=1)
            self.assertEqual(reply.rcode(), dns.rcode.NOERROR)
            self.assertEqual(reply.edns, -1)
            exchanges = [call for call in self.upstream_calls if call[2].question[0].name == request.question[0].name]
            self.assertEqual(exchanges[0][:2], ('1.1.1.1', 53))
            stats = await asyncio.wait_for(read_stats(), 2)
            self.assertFalse(stats['asn_snapshot'])
            self.assertEqual(stats['asn']['state'], 'invalid')
            worker.assert_not_called()


if __name__ == '__main__':
    unittest.main()
