"""Real DNS, HTTPS and TLS streams over isolated loopback listeners."""

import asyncio
import copy
import base64
import hashlib
import hmac
import io
import json
import os
import secrets
import shutil
import socket
import ssl
import statistics
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

import dns.asyncquery
import dns.message
import dns.rrset

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import host
import smart_gaming as gaming
import smart_proxy as proxy
from smart_networks import build
from smart_relay import RelayPool

PILOT = 'app.shared-pilot.example.com'
DOH = 'dns.shared-pilot.example.com'
ORIGIN = '8.8.4.4'
ENTRY = '9.9.9.9'
TOKEN = 'f' * 64
RELAY = 'e' * 64
ASN = 44244
LOCAL = '127.0.0.1'
FRONTS = ('127.64.1.10', '127.64.1.11')
GAMES = ('login.ea.com', 'api.playstation.net')
GAMING_USERS = (LOCAL, '127.0.1.2', '127.0.0.5')
NEW_GAME = 'session.fresh-gaming.net'
ALLOCATED_PORTS = set()


def pair(directory, name, extra=()):
    key, cert = directory / 'privkey.pem', directory / 'fullchain.pem'
    subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
        '-subj', f'/CN={name}', '-addext', 'subjectAltName=' + ','.join('DNS:' + item for item in (name,) + extra), '-noenc',
        '-keyout', str(key), '-out', str(cert), '-days', '1'], check=True, capture_output=True)
    return key, cert


def free_port():
    for _ in range(64):
        # Keep declared listeners outside Linux's normal ephemeral client range.
        # A released ephemeral probe can otherwise become an outbound port before the child starts.
        port = 16000 + secrets.randbelow(12000)
        if port in ALLOCATED_PORTS:
            continue
        with socket.socket() as tcp, socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as udp:
            try:
                tcp.bind(('0.0.0.0', port))
                udp.bind(('0.0.0.0', port))
            except OSError:
                continue
            ALLOCATED_PORTS.add(port)
            return port
    raise RuntimeError('could not reserve a distinct TCP and UDP test port')


def common(role):
    end = int(time.time()) + 150
    plan = {'generation': 'c' * 32, 'role': role, 'pilot': 'a' * 32, 'revision': 'b' * 32, 'domain': PILOT, 'key': 'c' * 64, 'until': end}
    if role != 'egress':
        plan |= {'listen': ENTRY, 'source': LOCAL, 'subject': 13, 'asn': ASN}
    plan['targets'] = [ORIGIN]
    return {'qa_only': True, 'qa_guard': {'domain': PILOT, 'targets': [ORIGIN], 'until': end}, 'proxy_listener': True, 'tls_proxy': plan, 'valid_until': end, 'access': [{'subject': 13, 'ip': LOCAL,
        'expires': end, 'verified_until': end, 'generation': 'c' * 32, 'token_hash': hashlib.sha256(TOKEN.encode()).hexdigest()}],
        'registration_key': 'd' * 64, 'config': {'upstream': None, 'upstream_port': 53, 'domains': []},
        'doh_host': DOH, 'resolver': {'site': role, 'catalog_revision': 'bench-1',
        'catalog': [{'id': 'fixture', 'address': '1.1.1.1', 'ecs': False}], 'probe_name': 'example.com.',
        'cache_entries': 4096, 'cache_bytes': 8 * 1024 * 1024, 'evidence': []}}


def gaming_config(role):
    data = common(role)
    del data['tls_proxy'], data['qa_only']
    end = data['valid_until']
    scope = 'a' * 64
    rules = []
    for index, (name, owner, purpose, prefix) in enumerate(zip(GAMES, ('ea', 'playstation'), ('authentication', 'api'), (b'\x7f\x00\x00', b'\x7f\x00\x01'))):
        rules.append({'domain': name, 'owner': owner, 'purpose': purpose, 'asn': ASN + index,
                      'network': hmac.digest(scope.encode(), b'network:' + prefix, 'sha256').hex(),
                      'targets': [ORIGIN], 'revision': str(index + 1) * 32, 'key': 'e' * 64, 'until': end})
    fleet = {'version': 1, 'id': 'b' * 32, 'role': role, 'until': end, 'rules': rules,
             'capacity': {'rules': 16, 'streams': 12, 'user_streams': 3, 'day_bytes': 8 * 1024 * 1024,
                          'user_bytes': 2 * 1024 * 1024, 'rate': 2 * 1024 * 1024}}
    if role != 'egress':
        fleet |= {'listen': ENTRY, 'scope_key': scope}
    verified = {}
    for index, rule in enumerate(rules):
        rule['identity'] = f'{index + 1:064x}'
        verified[rule['domain']] = {'identity': rule['identity'], 'owner': rule['owner'], 'category': rule['purpose']}
    data['gaming_verified'] = verified
    data |= {'gaming_service': True, 'gaming_proxy': fleet, 'access': [{'subject': 31 + i, 'ip': ip, 'expires': end, 'verified_until': end, 'generation': f'{i:032x}',
             'token_hash': hashlib.sha256((TOKEN if i == 0 else f'{7 + i:x}' * 64).encode()).hexdigest()}
            for i, ip in enumerate(GAMING_USERS + ('127.0.2.2',))]}
    if role == 'egress':
        data['gaming_exit_grants'] = exit_grants(data['access'])
    return data


def exit_grants(entries):
    key = ('a' * 64).encode()
    return {hmac.digest(key, f"actor:{entry['subject']}".encode(), 'sha256').hex()[:32]:
            {'generation': entry['generation'], 'expires': entry['verified_until'],
             'network': hmac.digest(key, b'network:' + socket.inet_aton(entry['ip'])[:3], 'sha256').hex()}
            for entry in entries}


async def child(directory, dns_port, pilot_port, origin_port):
    """Keep test destinations and timing controlled while running the installed protocol code."""
    original = asyncio.open_connection

    async def local_connect(address=None, port=None, **kwargs):
        if address == ORIGIN and port == 443:
            address, port = LOCAL, origin_port
        return await original(address, port, **kwargs)

    async def upstream(question, address, **kwargs):
        reply = dns.message.make_response(question)
        if question.question[0].name.to_text() == 'same-cache.example.':
            with (directory / 'cache-witness').open('a') as log:
                log.write('query\n')
        if question.question[0].rdtype == 1:
            reply.answer.append(dns.rrset.from_text(question.question[0].name, 30, 'IN', 'A', ORIGIN))
        return reply, False

    asyncio.open_connection = local_connect
    dns.asyncquery.udp_with_fallback = upstream
    host.public_ip = lambda source: source  # Test loopback registration uses the real peer address.
    host.PROXY_CHECK_SECONDS = .15
    host.STATS = directory / 'resolver.json'
    proxy.TARGET_CHECK_SECONDS = .15
    gaming.PROBE_INTERVAL = .15
    original_public = gaming.ipv4
    gaming.ipv4 = lambda value: value if value.startswith('127.') else original_public(value)
    policy = directory / 'policy.json'
    data = json.loads(policy.read_bytes())
    addresses = data.get('binds', [LOCAL])
    if len(addresses) > 1 or data.get('profile_doh_443'):
        host.MAINTENANCE_SECONDS = .2
    await host.serve(policy, dns_port, [(socket.AF_INET6 if ':' in ip else socket.AF_INET, ip) for ip in addresses], pilot_port=pilot_port)


class SharedTLS(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.processes = []
        self.servers = []
        self.addAsyncCleanup(self.shutdown)
        directory = self.root / 'destination'
        directory.mkdir()
        names = GAMES + (NEW_GAME,) if self._testMethodName.startswith('test_operational') else ()
        key, self.destination_cert = pair(directory, PILOT, names)
        origin_ssl = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        origin_ssl.load_cert_chain(str(self.destination_cert), str(key))
        self.received = []

        async def echo(reader, writer):
            if data := await reader.read(4096):
                self.received.append(data)
                writer.write(data[::-1])
                await writer.drain()
            await proxy.close(writer)

        origin = await asyncio.start_server(echo, LOCAL, 0, ssl=origin_ssl)
        self.servers.append(origin)
        self.origin_port = origin.sockets[0].getsockname()[1]
        self.device = ssl.create_default_context(cafile=str(self.destination_cert))

    async def shutdown(self):
        for process in self.processes:
            if process.returncode is None:
                process.terminate()
            await process.wait()
        for server in self.servers:
            server.close()
            await server.wait_closed()

    async def engine(self, role, doh_port, pilot_port, *, ready_ip=LOCAL, dns_port=None, **changes):
        directory = self.root / role
        directory.mkdir()
        _, cert = pair(directory, DOH)
        ca = directory / 'ca.pem'
        ca.write_bytes(cert.read_bytes() + self.destination_cert.read_bytes() + changes.pop('egress_cert', b''))
        policy = (gaming_config(role) if changes.pop('gaming_mode', False) else common(role)) | {'doh_port': doh_port} | changes
        if policy.get('profile_doh_443'):
            for grant in policy['access']:
                if grant.get('token_hash'):
                    grant['bound_token_hash'], grant['token_hash'] = grant['token_hash'], None
        if policy.get('qa_target'):
            policy.pop('tls_proxy', None)
        (directory / 'policy.json').write_text(json.dumps(policy))
        build(io.BytesIO(b'127.0.0.0\t127.0.0.255\t44244\tZZ\tLab\n127.0.1.0\t127.0.1.255\t44245\tZZ\tLab\n127.0.2.0\t127.0.2.255\t44244\tZZ\tLab\n'), directory / 'asn.sqlite3',
            time.monotonic() + 3, minimum_rows=1, source_modified_at=int(time.time()), archive_sha256='a' * 64)
        return await self.start_engine(directory, dns_port or free_port(), pilot_port, ready_ip)

    async def start_engine(self, directory, dns_port, pilot_port, ready_ip):
        ca = directory / 'ca.pem'
        log = directory / 'stderr.log'
        with log.open('wb') as stderr:
            process = await asyncio.create_subprocess_exec(sys.executable, __file__, '--child', str(directory), str(dns_port),
                str(pilot_port), str(self.origin_port), stderr=stderr, env=os.environ | {
                'RUNTIME_DIRECTORY': str(directory), 'STATE_DIRECTORY': str(directory), 'SSL_CERT_FILE': str(ca)})
        self.processes.append(process)
        for _ in range(75):
            if process.returncode is not None:
                self.fail(log.read_text())
            try:
                await self.dns_query(dns_port, 'unrelated.example.com', destination=ready_ip)
            except (OSError, dns.exception.Timeout):
                await asyncio.sleep(.02)
            else:
                return dns_port, directory, ssl.create_default_context(cafile=str(ca))
        self.fail(log.read_text())

    async def dns_query(self, port, domain=PILOT, addr=LOCAL, *, destination=LOCAL, tcp=False):
        exchange = dns.asyncquery.tcp if tcp else dns.asyncquery.udp
        response = await exchange(dns.message.make_query(domain, 'A'), destination, port=port, timeout=.15, source=addr)
        return response.answer[0][0].address

    async def poll(self, read, expected):
        current = None
        for _ in range(70):
            try:
                current = await read()
            except (FileNotFoundError, ValueError):
                pass
            if current == expected:
                return
            await asyncio.sleep(.05)
        self.fail(f'Expected {expected}, observed {current}')

    async def api(self, port, context, path, method='GET', fields=None, *, destination=LOCAL, source=LOCAL, body=b''):
        reader, writer = await asyncio.open_connection(destination, port, ssl=context, server_hostname=DOH, local_addr=(source, 0))
        try:
            extra = ''.join(f'{key}: {value}\r\n' for key, value in (fields or {}).items())
            writer.write((f'{method} {path} HTTP/1.1\r\nHost: {DOH}\r\n{extra}\r\n').encode() + body)
            await writer.drain()
            raw = await asyncio.wait_for(reader.read(), 3)
            return raw.split(b'\r\n\r\n', 1)
        finally:
            await proxy.close(writer)

    async def verify_live_tls(self, port, addr=LOCAL, payload=b'speedbox', name=PILOT, *, destination=LOCAL):
        started = time.perf_counter()
        reader, writer = await asyncio.open_connection(destination, port, ssl=self.device, server_hostname=name, local_addr=(addr, 0))
        try:
            self.assertIn(('DNS', name), writer.get_extra_info('ssl_object').getpeercert()['subjectAltName'])
            writer.write(payload)
            await writer.drain()
            self.assertEqual(await asyncio.wait_for(reader.readexactly(len(payload)), 3), payload[::-1])
            return (time.perf_counter() - started) * 1000
        finally:
            await proxy.close(writer)

    def dual_policy(self, role):
        data = gaming_config(role)
        data['primary_dns_address'], data['secondary_dns_address'] = FRONTS
        data['binds'] = [*FRONTS, LOCAL]  # An assigned management address is not a third proxy entrance.
        data['gaming_proxy']['listen'] = FRONTS[0]
        data['gaming_proxy']['capacity']['user_streams'] = 1
        for row in data['access']:
            row['bound_token_hash'], row['token_hash'] = row['token_hash'], None
        return data

    async def test_small_doh_writes_use_tcp_nodelay_on_the_shared_listener(self):
        from tls_listener import TlsListener

        ready = asyncio.get_running_loop().create_future()
        async def receive(reader, writer):
            stream = writer.get_extra_info('socket')
            ready.set_result(stream.getsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY))
            await proxy.close(writer)

        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(self.destination_cert, self.destination_cert.with_name('privkey.pem'))
        front = TlsListener(LOCAL, 0, tls, receive, lambda *args: False, lambda *args: None)
        task = asyncio.create_task(front.serve_forever())
        try:
            _, writer = await asyncio.open_connection(LOCAL, front.socket.getsockname()[1], ssl=self.device, server_hostname=PILOT)
            self.assertEqual(await asyncio.wait_for(ready, 2), 1)
            await proxy.close(writer)
        finally:
            task.cancel()
            await asyncio.gather(task, return_exceptions=True)

    def profile_ports(self):
        return (443, 2083) if os.getenv('SPEEDBOX_TEST_PROFILE_PORTS') == '1' else (free_port(), free_port())

    async def profile_stats(self, root):
        return json.loads((root / 'resolver.json').read_bytes())['profile_443']['addresses']

    async def check_php_probe(self, directory, ip, key, success=True, certificate=None, port=443):
        client = Path(__file__).with_name('smartdns-profile-probe-client.php')
        process = await asyncio.create_subprocess_exec('php', '-d', 'openssl.cafile=' + str(certificate or directory / 'ca.pem'),
            str(client), DOH, ip, key, str(port))
        self.assertEqual(await process.wait(), 0 if success else 1)

    async def test_profile_custom_https_without_gaming_checks_both_ports_and_alpn(self):
        standard, custom = self.profile_ports()
        dns_port, directory, ca = await self.engine('direct', custom, standard, primary_dns_address=FRONTS[0],
            binds=[FRONTS[0]], ready_ip=FRONTS[0], profile_doh_443=True, tls_proxy=None, proxy_listener=False)
        await self.poll(lambda: self.profile_stats(directory), [FRONTS[0]])
        query = dns.message.make_query('normal.example.', 'A').to_wire()
        path = f'/dns-query/{TOKEN}'
        headers = {'Content-Type': 'application/dns-message', 'Content-Length': len(query)}
        for port in (standard, custom):
            for offers in (['http/1.1'], ['h2', 'http/1.1']):
                ca.set_alpn_protocols(offers)
                reader, writer = await asyncio.open_connection(FRONTS[0], port, ssl=ca, server_hostname=DOH)
                try:
                    self.assertEqual(writer.get_extra_info('ssl_object').selected_alpn_protocol(), 'http/1.1')
                    writer.write((f'POST {path} HTTP/1.1\r\nHost: {DOH}\r\nContent-Type: application/dns-message\r\n'
                                  f'Content-Length: {len(query)}\r\n\r\n').encode() + query)
                    head, body = (await reader.read()).split(b'\r\n\r\n')
                    self.assertIn(b'200 OK', head)
                    self.assertEqual(dns.message.from_wire(body).answer[0][0].address, ORIGIN)
                finally:
                    await proxy.close(writer)
        ca.set_alpn_protocols(['h2'])
        _, writer = await asyncio.open_connection(FRONTS[0], standard, ssl=ca, server_hostname=DOH)
        self.assertIsNone(writer.get_extra_info('ssl_object').selected_alpn_protocol())
        await proxy.close(writer)
        ca.set_alpn_protocols(['http/1.1'])
        head, _ = await self.api(standard, ca, path, 'POST', headers, destination=FRONTS[0], source='127.0.0.8', body=query)
        self.assertIn(b'403 Forbidden', head)
        self.assertEqual(await self.dns_query(dns_port, destination=FRONTS[0]), ORIGIN)
        self.assertEqual(await self.dns_query(dns_port, destination=FRONTS[0], tcp=True), ORIGIN)
        stamp = int(time.time()) + 30
        subject = '1' * 32
        mac = hmac.digest(b'd' * 64, f'query:{stamp}:{subject}'.encode(), 'sha256').hex()[:32]
        for port in (standard, custom):
            _, proof = await self.api(port, ca, f'/register-ip/{stamp}.{subject}.{mac}.speedbox-ip.invalid', destination=FRONTS[0])
            self.assertIn(f':{LOCAL}:'.encode(), proof)
        if standard == 443:
            await self.check_php_probe(directory, FRONTS[0], 'd' * 64)
            await self.check_php_probe(directory, FRONTS[0], 'e' * 64, False)
            await self.check_php_probe(directory, FRONTS[0], 'd' * 64, False, self.destination_cert)

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI required for the cross-language DoH transaction')
    async def test_profile_panel_verifies_live_dns_reply_and_certificate_on_both_addresses(self):
        standard, custom = self.profile_ports()
        _, root, ca = await self.engine('panel', custom, standard, primary_dns_address=FRONTS[0],
            secondary_dns_address=FRONTS[1], binds=list(FRONTS), ready_ip=FRONTS[0], profile_doh_443=True,
            tls_proxy=None, proxy_listener=False)
        for ip in FRONTS:
            await self.check_php_probe(root, ip, 'd' * 64, port=standard)
            await self.check_php_probe(root, ip, 'e' * 64, False, port=standard)
            await self.check_php_probe(root, ip, 'd' * 64, False, certificate=self.destination_cert, port=standard)

    async def test_profile_conflict_withholds_alias_and_recovers_without_interfering(self):
        standard, custom = self.profile_ports()

        async def original(reader, writer):
            writer.write(b'existing service')
            await proxy.close(writer)

        reserved = await asyncio.start_server(original, FRONTS[0], standard)
        self.servers.append(reserved)
        dns_port, root, ca = await self.engine('entry', custom, standard, profile_doh_443=True, tls_proxy=None,
            proxy_listener=False, binds=list(FRONTS), primary_dns_address=FRONTS[0], secondary_dns_address=FRONTS[1], ready_ip=FRONTS[0])
        await self.poll(lambda: self.profile_stats(root), [FRONTS[1]])
        self.assertEqual(json.loads((root / 'resolver.json').read_bytes())['profile_443']['errors'][FRONTS[0]], 'proxy_port_443_in_use')
        reader, writer = await asyncio.open_connection(FRONTS[0], standard)
        self.assertEqual(await reader.read(), b'existing service')
        await proxy.close(writer)
        wire = dns.message.make_query('cache.example.', 'A').to_wire()
        url = '/dns-query/' + TOKEN + '?dns=' + base64.urlsafe_b64encode(wire).decode().rstrip('=')
        for ip, port in [(FRONTS[0], custom), (FRONTS[1], custom), (FRONTS[1], standard)]:
            headers, body = await self.api(port, ca, url, destination=ip)
            self.assertIn(b'200 OK', headers)
            self.assertEqual(dns.message.from_wire(body).answer[0][0].address, ORIGIN)
            self.assertEqual(await self.dns_query(dns_port, destination=ip), ORIGIN)
        reserved.close()
        await reserved.wait_closed()
        await self.poll(lambda: self.profile_stats(root), list(FRONTS))
        if standard == 443:
            for ip in FRONTS:
                await self.check_php_probe(root, ip, 'd' * 64)

    async def test_profile_single_tunnel_keeps_internal_relay_on_existing_mapping(self):
        standard, custom = self.profile_ports()
        exit_port = free_port()
        _, outer, relay_ca = await self.engine('egress', exit_port, standard, profile_doh_443=False,
            proxy_listener=False, tls_proxy=None, relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        with self.assertRaises(ConnectionRefusedError):
            await asyncio.open_connection(LOCAL, standard)
        mapping, (_, traffic) = await self.mapping(exit_port)
        peer = {'address': LOCAL, 'port': mapping.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
        _, entry, ca = await self.engine('ingress', custom, standard, profile_doh_443=True, tls_proxy=None,
            proxy_listener=False, relay_upstream=peer, egress_cert=(outer / 'fullchain.pem').read_bytes(),
            primary_dns_address=FRONTS[0], binds=[FRONTS[0]], ready_ip=FRONTS[0])
        await self.poll(lambda: self.profile_stats(entry), [FRONTS[0]])
        query = dns.message.make_query('normal.example.', 'A')
        url = '/dns-query/' + TOKEN + '?dns=' + base64.urlsafe_b64encode(query.to_wire()).decode().rstrip('=')
        for port in (custom, standard):
            headers, body = await self.api(port, ca, url, destination=FRONTS[0])
            self.assertIn(b'200 OK', headers)
            self.assertEqual(dns.message.from_wire(body).answer[0][0].address, ORIGIN)
        pool = RelayPool(peer, relay_ca)
        try:
            self.assertEqual((await pool.request('fixture', query)).answer[0][0].address, ORIGIN)
        finally:
            pool.close()
        self.assertTrue(all(traffic))
        if standard == 443:
            await self.check_php_probe(entry, FRONTS[0], 'd' * 64)

    async def test_profile_native_443_conflict_preserves_dns_and_recovers(self):
        standard, _ = self.profile_ports()
        existing = await asyncio.start_server(lambda r, w: w.close(), FRONTS[0], standard)
        self.servers.append(existing)
        dns_port, root, ca = await self.engine('native', standard, standard, tls_proxy=None, proxy_listener=False,
            profile_doh_443=True, primary_dns_address=FRONTS[0], binds=[FRONTS[0]], ready_ip=FRONTS[0])
        await self.poll(lambda: self.profile_stats(root), [])
        self.assertEqual(await self.dns_query(dns_port, destination=FRONTS[0], tcp=True), ORIGIN)
        existing.close()
        await existing.wait_closed()
        await self.poll(lambda: self.profile_stats(root), [FRONTS[0]])
        if standard == 443:
            await self.check_php_probe(root, FRONTS[0], 'd' * 64)

    async def test_profile_port_reservation_is_honoured_even_with_no_listening_process(self):
        standard, custom = self.profile_ports()
        _, root, ca = await self.engine('reserved', custom, standard, tls_proxy=None, profile_doh_443=True,
            profile_port_reserved=True, primary_dns_address=FRONTS[0], binds=[FRONTS[0]], ready_ip=FRONTS[0])
        await self.poll(lambda: self.profile_stats(root), [])
        with self.assertRaises(ConnectionRefusedError):
            await asyncio.open_connection(FRONTS[0], standard)
        self.assertEqual(json.loads((root / 'resolver.json').read_bytes())['profile_443']['errors'][FRONTS[0]], 'profile_port_443_reserved')

    async def test_profile_ipv6_custom_port_keeps_native_certificate_and_ipv4_dns(self):
        if not socket.has_ipv6:
            self.skipTest('IPv6 socket support required')
        standard, custom = self.profile_ports()
        dns_port, root, ca = await self.engine('ipv6', custom, standard, tls_proxy=None, profile_doh_443=True,
            primary_dns_address='::1', binds=[LOCAL, '::1'], ready_ip=LOCAL)
        await self.poll(lambda: self.profile_stats(root), ['::1'])
        self.assertEqual(await self.dns_query(dns_port), ORIGIN)
        if standard == 443:
            await self.check_php_probe(root, '::1', 'd' * 64)

    async def test_activity_is_scoped_to_successful_client_replies_including_cached_answers(self):
        port = free_port()
        policy = self.dual_policy('local')
        for n, row in enumerate(policy['access']):
            row['activity_key'] = f'{n:024x}'
        dns_port, root, ca = await self.engine('local', port, port, profile_doh_443=True, **policy)
        name = 'same-cache.example'
        await self.dns_query(dns_port, name, destination=FRONTS[0])
        await self.dns_query(dns_port, name, GAMING_USERS[1], destination=FRONTS[1], tcp=True)
        wire = dns.message.make_query(name, 'A').to_wire()
        encoded = base64.urlsafe_b64encode(wire).decode().rstrip('=')
        path = '/dns-query/' + '9' * 64 + '?dns=' + encoded
        status, _ = await self.api(port, ca, path, source=GAMING_USERS[2], destination=FRONTS[1])
        self.assertIn(b'200 OK', status)
        status, _ = await self.api(port, ca, path, source='127.0.2.2', destination=FRONTS[1])
        self.assertIn(b'403 Forbidden', status)
        denied = await dns.asyncquery.udp(dns.message.make_query(name, 'ANY'), FRONTS[0],
                                          port=dns_port, source='127.0.2.2', timeout=1)
        self.assertEqual(denied.rcode(), dns.rcode.REFUSED)
        async def keys():
            return sorted(json.loads((root / 'resolver.json').read_bytes())['activity'])
        await self.poll(keys, [f'{n:024x}' for n in range(3)])
        self.assertEqual((root / 'cache-witness').read_text().splitlines(), ['query'])
        with patch.object(host, 'STATS', root / 'resolver.json'):
            self.assertNotIn('activity', host.engine_status(policy)['resolver'])

    async def test_operational_dual_fronts_share_cache_identity_capacity_and_certificate(self):
        port = free_port()
        dns_port, root, ca = await self.engine('local', port, port, profile_doh_443=True, **self.dual_policy('local'))
        name = GAMES[0]
        wire = dns.message.make_query(name, 'A').to_wire()
        encoded = base64.urlsafe_b64encode(wire).decode().rstrip('=')
        headers = {'Content-Type': 'application/dns-message', 'Content-Length': len(wire)}
        for ip in FRONTS:
            await self.poll(lambda: self.dns_query(dns_port, name, destination=ip), ip)
            self.assertEqual(await self.dns_query(dns_port, name, destination=ip, tcp=True), ip)
            for method in ('GET', 'POST'):
                path = f'/dns-query/{TOKEN}' + (f'?dns={encoded}' if method == 'GET' else '')
                status, body = await self.api(port, ca, path, method, headers if method == 'POST' else {},
                                              destination=ip, body=wire if method == 'POST' else b'')
                self.assertIn(b'200 OK', status)
                self.assertEqual(dns.message.from_wire(body).answer[0][0].address, ip)
            await self.verify_live_tls(port, name=name, destination=ip)
            status, _ = await self.api(port, ca, f'/dns-query/{TOKEN}?dns={encoded}', destination=ip, source=GAMING_USERS[1])
            self.assertIn(b'403 Forbidden', status)
            self.assertEqual(await self.dns_query(dns_port, 'api.telegram.org', destination=ip), ORIGIN)
        self.assertEqual(await self.dns_query(dns_port, name), ORIGIN)
        for ip in FRONTS:
            self.assertEqual(await self.dns_query(dns_port, 'same-cache.example', destination=ip), ORIGIN)
        self.assertEqual((root / 'cache-witness').read_text().splitlines(), ['query'])
        # One live stream occupies this subject's slot even across distinct sockets.
        await self.poll(lambda: self.dns_query(dns_port, name, destination=FRONTS[0]), FRONTS[0])
        _, held = await asyncio.open_connection(FRONTS[0], port, ssl=self.device, server_hostname=name)
        try:
            self.assertEqual(await self.dns_query(dns_port, name, destination=FRONTS[1]), FRONTS[1])
            with self.assertRaises((OSError, asyncio.IncompleteReadError)):
                await self.verify_live_tls(port, name=name, destination=FRONTS[1])
        finally:
            await proxy.close(held)
        await self.poll(lambda: self.dns_query(dns_port, name, destination=FRONTS[1]), FRONTS[1])
        await self.verify_live_tls(port, name=name, destination=FRONTS[1])
        info = json.loads((root / 'gaming-tls.json').read_bytes())
        self.assertEqual(info['listener_addresses'], list(FRONTS))
        # A new network may reach the signed registration endpoint, never the old DoH grant.
        stamp, account = int(time.time()) + 60, '1' * 32
        sig = hmac.digest(b'd' * 64, f'query:{stamp}:{account}'.encode(), 'sha256').hex()[:32]
        path = f'/register-ip/{stamp}.{account}.{sig}.speedbox-ip.invalid'
        status, proof = await self.api(port, ca, path, destination=FRONTS[1], source=GAMING_USERS[1])
        self.assertIn(b'200 OK', status)
        expected = hmac.digest(b'd' * 64, f'proof:{stamp}:{account}:{GAMING_USERS[1]}'.encode(), 'sha256').hex()
        self.assertEqual(proof.decode(), f'sbip1:{stamp}:{GAMING_USERS[1]}:{expected}')
        txt = dns.message.make_query(path.split('/')[-1] + '.', 'TXT')
        for ip in FRONTS:
            result = await dns.asyncquery.udp(txt, ip, port=dns_port, source=GAMING_USERS[1], timeout=1)
            self.assertEqual(result.answer[0][0].strings[0], proof)
        with self.assertRaises(dns.exception.Timeout):
            await dns.asyncquery.udp(txt, LOCAL, port=dns_port, source=GAMING_USERS[1], timeout=.15)

    async def test_operational_secondary_survives_missing_primary_and_recovers_without_restart(self):
        port, dns_port = free_port(), free_port()
        occupied = []
        try:
            for kind, number in ((socket.SOCK_DGRAM, dns_port), (socket.SOCK_STREAM, dns_port), (socket.SOCK_STREAM, port)):
                sock = socket.socket(socket.AF_INET, kind)
                sock.bind((FRONTS[0], number))
                occupied.append(sock)
            _, root, ca = await self.engine('local', port, port, dns_port=dns_port, ready_ip=FRONTS[1], **self.dual_policy('local'))
            pid = self.processes[-1].pid
            async def listeners():
                return json.loads((root / 'resolver.json').read_bytes()).get('ingress_listeners')
            await self.poll(listeners, {FRONTS[0]: {'dns': False, 'doh': False, 'gaming': False},
                                        FRONTS[1]: {'dns': True, 'doh': True, 'gaming': True}})
            with self.assertRaises(OSError):
                await asyncio.open_connection(FRONTS[0], port)
            with self.assertRaises((dns.exception.Timeout, OSError)):
                await self.dns_query(dns_port, destination=FRONTS[0])
            await self.poll(lambda: self.dns_query(dns_port, GAMES[0], destination=FRONTS[1]), FRONTS[1])
            self.assertEqual(await self.dns_query(dns_port, GAMES[0], destination=FRONTS[1], tcp=True), FRONTS[1])
            await self.verify_live_tls(port, name=GAMES[0], destination=FRONTS[1])
            payload = base64.urlsafe_b64encode(dns.message.make_query(GAMES[0], 'A').to_wire()).decode().rstrip('=')
            status, body = await self.api(port, ca, f'/dns-query/{TOKEN}?dns={payload}', destination=FRONTS[1])
            self.assertIn(b'200 OK', status)
            self.assertEqual(dns.message.from_wire(body).answer[0][0].address, FRONTS[1])
        finally:
            for sock in occupied:
                sock.close()
        for _ in range(40):
            try:
                if await self.dns_query(dns_port, GAMES[0], destination=FRONTS[0]) == FRONTS[0]:
                    break
            except (OSError, dns.exception.Timeout):
                pass
            await asyncio.sleep(.05)
        await self.verify_live_tls(port, name=GAMES[0], destination=FRONTS[0])
        self.assertEqual(self.processes[-1].pid, pid)
        self.assertIsNone(self.processes[-1].returncode)

    async def test_operational_unready_tls_front_keeps_ordinary_dns_while_alias_proxies(self):
        port = free_port()
        with socket.socket() as busy:
            busy.bind((FRONTS[0], port))
            dns_port, root, _ = await self.engine('local', 0, port, **(self.dual_policy('local') | {'doh_host': None}))
            await self.poll(lambda: self.dns_query(dns_port, GAMES[0], destination=FRONTS[1]), FRONTS[1])
            self.assertEqual(await self.dns_query(dns_port, GAMES[0], destination=FRONTS[0]), ORIGIN)
            await self.verify_live_tls(port, name=GAMES[0], destination=FRONTS[1])
            status = json.loads((root / 'gaming-tls.json').read_bytes())
            self.assertEqual(status['listener_errors'], {FRONTS[0]: 'proxy_port_443_in_use'})
        await self.poll(lambda: self.dns_query(dns_port, GAMES[0], destination=FRONTS[0]), FRONTS[0])

    async def test_operational_client_loses_primary_path_while_both_host_listeners_stay_up(self):
        public, device_tls, device_dns = free_port(), free_port(), free_port()
        dns_port, _, ca = await self.engine('local', public, public, **self.dual_policy('local'))
        paths = []
        for ip in FRONTS:
            # Switchable links in the isolated device network. The engine still sees
            # the original receiving IP and the single registered test network.
            paths.append([await self.mapping(target, destination=ip, source=LOCAL, bind=ip, port=port)
                          for target, port in ((public, device_tls), (dns_port, device_dns))])
            await self.poll(lambda: self.dns_query(device_dns, GAMES[0], destination=ip, tcp=True), ip)
            await self.verify_live_tls(device_tls, name=GAMES[0], destination=ip)
        for server, _ in paths[0]:
            server.close()
            await server.wait_closed()
        for port in (device_tls, device_dns):
            with self.assertRaises(OSError):
                await asyncio.open_connection(FRONTS[0], port)
        self.assertEqual(await self.dns_query(device_dns, GAMES[0], destination=FRONTS[1], tcp=True), FRONTS[1])
        wire = dns.message.make_query(GAMES[0], 'A').to_wire()
        status, body = await self.api(device_tls, ca, '/dns-query/' + TOKEN, 'POST',
            {'Content-Type': 'application/dns-message', 'Content-Length': len(wire)}, body=wire, destination=FRONTS[1])
        self.assertIn(b'200 OK', status)
        self.assertEqual(dns.message.from_wire(body).answer[0][0].address, FRONTS[1])
        await self.verify_live_tls(device_tls, name=GAMES[0], destination=FRONTS[1])
        self.assertEqual(len(self.processes), 1)
        self.assertIsNone(self.processes[0].returncode)

    async def test_operational_one_hostname_two_a_records_and_certificate_rotation(self):
        port = free_port()
        dns_port, root, ca = await self.engine('local', port, port, **self.dual_policy('local'))
        class Authority(asyncio.DatagramProtocol):
            def connection_made(self, transport):
                self.transport = transport

            def datagram_received(self, data, peer):
                q = dns.message.from_wire(data)
                answer = dns.message.make_response(q)
                answer.answer.append(dns.rrset.from_text(DOH + '.', 60, 'IN', 'A', *FRONTS))
                self.transport.sendto(answer.to_wire(), peer)

        ns, _ = await asyncio.get_running_loop().create_datagram_endpoint(Authority, local_addr=(LOCAL, 0))
        try:
            response = await dns.asyncquery.udp(dns.message.make_query(DOH, 'A'), LOCAL, port=ns.get_extra_info('sockname')[1], timeout=2)
            addresses = sorted(r.address for r in response.answer[0])
        finally:
            ns.close()
        self.assertEqual(addresses, list(FRONTS))

        async def certificates():
            leaves = []
            for address in addresses:
                _, writer = await asyncio.open_connection(address, port, ssl=ca, server_hostname=DOH)
                leaves.append(writer.get_extra_info('ssl_object').getpeercert(binary_form=True))
                await proxy.close(writer)
            self.assertEqual(leaves[0], leaves[1])
            return leaves[0]

        previous = await certificates()
        # Offline issuer fixture. Keep the same trust anchor and FQDN across renewal.
        leaf, key, csr = (root / n for n in ('renewed.pem', 'renewed.key', 'renewal.csr'))
        ext = root / 'leaf.ext'
        ext.write_text(f'subjectAltName=DNS:{DOH}\nbasicConstraints=CA:FALSE\n')
        subprocess.run(['openssl', 'req', '-new', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                        '-noenc', '-keyout', key, '-out', csr, '-subj', f'/CN={DOH}'], check=True, capture_output=True)
        subprocess.run(['openssl', 'x509', '-req', '-in', csr, '-CA', root / 'fullchain.pem', '-CAkey', root / 'privkey.pem',
                        '-set_serial', '24', '-days', '1', '-extfile', ext, '-out', leaf], check=True, capture_output=True)
        with patch.object(host, 'ROOT', root):
            material = host.certificate_files(DOH, {'cert_content': leaf.read_text(), 'key_content': key.read_text()})
        process = self.processes[-1]
        process.terminate()
        await process.wait()
        for filename, data in material.items():
            (root / filename).write_bytes(data)
        await self.start_engine(root, dns_port, port, FRONTS[1])
        self.assertNotEqual(previous, await certificates())

    async def test_operational_two_ingress_addresses_share_the_existing_egress_mapping(self):
        shared, dns_https = self.profile_ports()
        exit_port = free_port()
        _, outer, _ = await self.engine('egress', exit_port, exit_port, gaming_mode=True,
            relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        mapping, (_, traffic) = await self.mapping(exit_port)
        peer = {'address': LOCAL, 'port': mapping.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
        dns_port, _, ca = await self.engine('ingress', dns_https, shared, relay_upstream=peer,
            profile_doh_443=True, egress_cert=(outer / 'fullchain.pem').read_bytes(), **self.dual_policy('ingress'))
        for ip in FRONTS:
            await self.poll(lambda: self.dns_query(dns_port, GAMES[0], destination=ip), ip)
            packet = base64.urlsafe_b64encode(dns.message.make_query(GAMES[0], 'A').to_wire()).decode().rstrip('=')
            for port in (dns_https, shared):
                status, body = await self.api(port, ca, f'/dns-query/{TOKEN}?dns={packet}', destination=ip)
                self.assertIn(b'200 OK', status)
                self.assertEqual(dns.message.from_wire(body).answer[0][0].address, ip)
            await self.verify_live_tls(shared, payload=ip.encode(), name=GAMES[0], destination=ip)
        self.assertTrue(all(traffic))
        self.assertEqual(self.received, [i.encode() for i in FRONTS])

    async def test_existing_certificate_rotation_reaches_alias_custom_and_relay_without_restart(self):
        standard, custom = self.profile_ports()
        _, entry, trusted = await self.engine('issuer', custom, standard, binds=list(FRONTS),
            primary_dns_address=FRONTS[0], secondary_dns_address=FRONTS[1], ready_ip=FRONTS[0],
            profile_doh_443=True, tls_proxy=None, proxy_listener=False)
        mapping_port = free_port()
        _, output, remote_trust = await self.engine('egress', mapping_port, free_port(), tls_proxy=None,
            proxy_listener=False, relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        remote_trust.load_verify_locations(cafile=str(entry / 'fullchain.pem'))
        async def serial(ip, port, trust):
            _, writer = await asyncio.open_connection(ip, port, ssl=trust, server_hostname=DOH)
            try:
                return int(writer.get_extra_info('ssl_object').getpeercert()['serialNumber'], 16)
            finally:
                await proxy.close(writer)

        endpoints = [(ip, port, trusted) for ip in FRONTS for port in (standard, custom)] + [(LOCAL, mapping_port, remote_trust)]
        before = [await serial(*item) for item in endpoints]
        self.assertEqual(len(set(before)), 2)
        live = self.root / 'acme' / DOH
        live.mkdir(parents=True)
        key, csr, chain = (live / n for n in ('privkey.pem', 'request', 'fullchain.pem'))
        extension = live / 'extensions'
        extension.write_text(f'subjectAltName=DNS:{DOH}\nbasicConstraints=CA:FALSE\n')
        subprocess.run(['openssl', 'req', '-new', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                        '-noenc', '-keyout', key, '-out', csr, '-subj', f'/CN={DOH}'], check=True, capture_output=True)
        subprocess.run(['openssl', 'x509', '-req', '-in', csr, '-CA', entry / 'fullchain.pem', '-CAkey', entry / 'privkey.pem',
                        '-set_serial', '651', '-days', '1', '-extfile', extension, '-out', chain], check=True, capture_output=True)
        old = {'cert_content': (entry / 'fullchain.pem').read_text(), 'key_content': (entry / 'privkey.pem').read_text()}
        with patch.object(host, 'ROOT', entry), patch.object(host, 'ACME_LIVE', live.parent):
            selected = host.certificate_files(DOH, None, old)
            self.assertEqual(selected['fullchain.pem'], chain.read_bytes())
            published = {'cert_content': selected['fullchain.pem'].decode(), 'key_content': selected['privkey.pem'].decode()}
            remote = host.certificate_files(DOH, published)
            chain.unlink()
            self.assertEqual(host.certificate_files(DOH, None, old)['fullchain.pem'], old['cert_content'].encode())
        pids = [p.pid for p in self.processes]
        for directory, pair_data in ((entry, selected), (output, remote)):
            for name, payload in pair_data.items():
                temp = directory / (name + '.next')
                temp.write_bytes(payload)
                temp.replace(directory / name)
        for item in endpoints:
            deadline = time.monotonic() + host.MAINTENANCE_SECONDS + 3
            while await serial(*item) != 651:
                self.assertLess(time.monotonic(), deadline, f'Certificate not renewed on {item[:2]}')
                await asyncio.sleep(.15)
        self.assertEqual(pids, [p.pid for p in self.processes if p.returncode is None])

    async def test_custom_and_shared_listeners_bound_handshakes_in_the_same_pool(self):
        import tls_listener

        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(self.destination_cert, self.destination_cert.with_name('privkey.pem'))
        async def reply(reader, writer):
            writer.write(b'ok')
            await writer.drain()
            await proxy.close(writer)

        pending = set()
        with patch.object(tls_listener, 'MAX_HANDSHAKES', 1):
            fronts = [tls_listener.TlsListener(LOCAL, 0, tls, reply, eligible, None, pending=pending)
                      for eligible in (None, lambda *_: False)]
            ports = [front.socket.getsockname()[1] for front in fronts]
            tasks = [asyncio.create_task(front.serve_forever()) for front in fronts]
            try:
                _, first = await asyncio.open_connection(LOCAL, ports[0])
                await asyncio.sleep(.05)
                self.assertEqual(len(pending), 1)
                with self.assertRaises((OSError, EOFError)):
                    await asyncio.open_connection(LOCAL, ports[1], ssl=self.device, server_hostname=PILOT)
                first.close()
                await first.wait_closed()
                for _ in range(40):
                    if not pending:
                        break
                    await asyncio.sleep(.025)
                reader, writer = await asyncio.open_connection(LOCAL, ports[1], ssl=self.device, server_hostname=PILOT)
                self.assertEqual(await reader.read(2), b'ok')
                await proxy.close(writer)
            finally:
                for task in tasks:
                    task.cancel()
                await asyncio.gather(*tasks, return_exceptions=True)

    async def test_certificate_pending_keeps_dns_and_recovers_both_https_ports_in_place(self):
        custom, standard = free_port(), free_port()
        port, root, ca = await self.engine('single', custom, standard, primary_dns_address=FRONTS[0],
            binds=[FRONTS[0]], ready_ip=FRONTS[0], profile_doh_443=True, tls_certificate_pending=True,
            tls_proxy=None, proxy_listener=False)
        pid = self.processes[-1].pid
        async def state():
            rows = json.loads((root / 'resolver.json').read_bytes())['https_listeners']
            return {r['port']: r['error'] for r in rows if r['address'] in ('0.0.0.0', FRONTS[0])}
        await self.poll(state, {p: 'https_certificate_unavailable' for p in (custom, standard)})
        for tcp in (False, True):
            self.assertEqual(await self.dns_query(port, 'ordinary.example', destination=FRONTS[0], tcp=tcp), ORIGIN)
        policy = json.loads((root / 'policy.json').read_bytes())
        del policy['tls_certificate_pending']
        temp = root / 'policy.new'
        temp.write_text(json.dumps(policy))
        temp.replace(root / 'policy.json')
        await self.poll(state, {p: None for p in (custom, standard)})
        encoded = base64.urlsafe_b64encode(dns.message.make_query('ordinary.example', 'A').to_wire()).decode().rstrip('=')
        for endpoint in (standard, custom):
            self.assertIn(b'200 OK', (await self.api(endpoint, ca, f'/dns-query/{TOKEN}?dns={encoded}', destination=FRONTS[0]))[0])
        self.assertEqual(self.processes[-1].pid, pid)

    async def test_custom_port_collision_and_recovery_preserve_udp_tcp_and_standard_doh(self):
        standard, custom = self.profile_ports()
        async def owner(reader, writer):
            writer.write(b'already owned')
            await writer.drain()
            await proxy.close(writer)

        other = await asyncio.start_server(owner, '0.0.0.0', custom)
        self.servers.append(other)
        port, root, ca = await self.engine('single', custom, standard, primary_dns_address=FRONTS[0],
            binds=[FRONTS[0]], ready_ip=FRONTS[0], profile_doh_443=True, tls_proxy=None, proxy_listener=False)
        pid = self.processes[-1].pid
        encoded = base64.urlsafe_b64encode(dns.message.make_query('ordinary.example', 'A').to_wire()).decode().rstrip('=')
        path = f'/dns-query/{TOKEN}?dns={encoded}'
        async def ready():
            entries = json.loads((root / 'resolver.json').read_bytes())['https_listeners']
            return next(row for row in entries if row['address'] == '0.0.0.0' and row['port'] == custom)
        expected = {'address': '0.0.0.0', 'port': custom, 'role': 'doh'}
        await self.poll(ready, expected | {'ready': False, 'error': 'doh_port_in_use'})
        for tcp in (False, True):
            self.assertEqual(await self.dns_query(port, 'ordinary.example', destination=FRONTS[0], tcp=tcp), ORIGIN)
        self.assertIn(b'200 OK', (await self.api(standard, ca, path, destination=FRONTS[0]))[0])
        reader, writer = await asyncio.open_connection(FRONTS[0], custom)
        self.assertEqual(await reader.read(), b'already owned')
        await proxy.close(writer)
        other.close()
        await other.wait_closed()
        await self.poll(ready, expected | {'ready': True, 'error': None})
        self.assertIn(b'200 OK', (await self.api(custom, ca, path, destination=FRONTS[0]))[0])
        self.assertEqual(self.processes[-1].pid, pid)

    async def test_operational_established_streams_outlive_admission_and_revoke_at_both_roles(self):
        async def echo(reader, writer):
            try:
                while data := await reader.read(64):
                    writer.write(data)
                    await writer.drain()
            except OSError:
                pass
            finally:
                writer.close()

        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        ctx.load_cert_chain(self.destination_cert, self.destination_cert.with_name('privkey.pem'))
        origin = await asyncio.start_server(echo, LOCAL, 0, ssl=ctx)
        self.servers.append(origin)
        self.origin_port = origin.sockets[0].getsockname()[1]
        local, inside, outside = free_port(), free_port(), free_port()
        dns_local, direct, _ = await self.engine('local', local, local, gaming_mode=True)
        _, exit_root, _ = await self.engine('egress', outside, outside, gaming_mode=True,
            relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        mapping, _ = await self.mapping(outside)
        peer = {'address': LOCAL, 'port': mapping.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
        dns_edge, _, _ = await self.engine('ingress', inside, inside, gaming_mode=True, relay_upstream=peer,
            egress_cert=(exit_root / 'fullchain.pem').read_bytes())
        pairs = []
        try:
            for dns_port, port in ((dns_local, local), (dns_edge, inside)):
                await self.poll(lambda: self.dns_query(dns_port, GAMES[0]), ENTRY)
                pairs.append(await asyncio.open_connection(LOCAL, port, ssl=self.device, server_hostname=GAMES[0]))
            start = time.monotonic()
            while True:
                for reader, writer in pairs:
                    writer.write(b'active')
                    await writer.drain()
                    self.assertEqual(await asyncio.wait_for(reader.readexactly(6), 3), b'active')
                if time.monotonic() - start > 61:
                    break
                await asyncio.sleep(2)
            for directory, field, empty in ((direct, 'access', []), (exit_root, 'gaming_exit_grants', {})):
                path = directory / 'policy.json'
                data = json.loads(path.read_bytes())
                data[field] = empty
                tmp = path.with_suffix('.new')
                tmp.write_text(json.dumps(data))
                tmp.replace(path)
            for reader, _ in pairs:
                self.assertEqual(await asyncio.wait_for(reader.read(1), 4), b'')
        finally:
            for _, writer in pairs:
                await proxy.close(writer)

    async def test_one_server_shared_https_preserves_doh_dns_registration_and_destination_certificate(self):
        public = free_port()
        dns_port, _, context = await self.engine('local', public, public)
        await self.poll(lambda: self.dns_query(dns_port), ENTRY)
        self.assertEqual(await self.dns_query(dns_port, 'ordinary.example.com'), ORIGIN)
        query = base64.urlsafe_b64encode(dns.message.make_query(PILOT, 'A').to_wire()).decode().rstrip('=')
        status, body = await self.api(public, context, f'/dns-query/{TOKEN}?dns={query}')
        self.assertIn(b'200 OK', status)
        self.assertEqual(dns.message.from_wire(body).answer[0][0].address, ENTRY)
        stamp = int(time.time()) + 10
        account = '1' * 32
        signature = hmac.new(b'd' * 64, f'query:{stamp}:{account}'.encode(), 'sha256').hexdigest()[:32]
        _, proof = await self.api(public, context, f'/register-ip/{stamp}.{account}.{signature}.speedbox-ip.invalid')
        self.assertIn(f':{LOCAL}:'.encode(), proof)
        await self.verify_live_tls(public)
        with self.assertRaises((OSError, ssl.SSLError)):
            await self.verify_live_tls(public, '127.0.0.2')
        self.assertEqual(self.received, [b'speedbox'])

    async def test_two_hosts_reuse_the_same_mapping_for_dns_and_proxy_and_recover_from_outage(self):
        egress_port, ingress_port = free_port(), free_port()
        _, egress, egress_context = await self.engine('egress', egress_port, egress_port,
            relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        peers = []
        wire = [0, 0]

        async def bridge(reader, writer):
            remote, target = await asyncio.open_connection(LOCAL, egress_port, local_addr=('127.0.0.3', 0))
            peers.append(target.get_extra_info('sockname')[0])

            async def copy(source, destination, direction):
                while part := await source.read(16384):
                    wire[direction] += len(part)
                    destination.write(part)
                    await destination.drain()

            tasks = [asyncio.create_task(copy(reader, target, 0)), asyncio.create_task(copy(remote, writer, 1))]
            try:
                await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
            finally:
                for task in tasks:
                    task.cancel()
                await asyncio.gather(*tasks, return_exceptions=True)
                await proxy.close(target)
                await proxy.close(writer)

        mapping = await asyncio.start_server(bridge, LOCAL, 0)
        self.servers.append(mapping)
        peer = {'address': LOCAL, 'port': mapping.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
        dns_port, directory, _ = await self.engine('ingress', ingress_port, ingress_port, relay_upstream=peer,
            egress_cert=(egress / 'fullchain.pem').read_bytes())
        await self.poll(lambda: self.dns_query(dns_port), ENTRY)
        pool = RelayPool(peer, egress_context)
        try:
            for _ in range(2):
                packet = dns.message.make_query('ordinary.example.com', 'A')
                self.assertEqual((await pool.request('fixture', packet)).answer[0][0].address, ORIGIN)
            self.assertEqual(pool.reused, 1)
            await self.verify_live_tls(ingress_port, payload=b'over managed mapping')
        finally:
            pool.close()
        async def forwarded():
            return json.loads((egress / 'tls-pilot.json').read_bytes())['counts'].get('forwarded', 0)

        await self.poll(forwarded, 1)
        self.assertEqual(self.received, [b'over managed mapping'])
        self.assertEqual(set(peers), {'127.0.0.3'})
        status, _ = await self.api(egress_port, egress_context, proxy.PATH + 'stream', 'POST',
            {'X-Speedbox-Pilot': RELAY, 'Content-Length': '0', 'Connection': 'Upgrade', 'Upgrade': proxy.PROTOCOL})
        self.assertIn(b'403 Forbidden', status)
        plan = common('egress')['tls_proxy']
        stamp, nonce = int(time.time()), 'f' * 32
        signed = f'{plan["revision"]}:{stamp}:{nonce}:{proxy.proof(plan, "health", stamp, nonce)}'
        fields = {'X-Speedbox-Pilot': signed, 'Content-Length': '0'}
        status, _ = await self.api(egress_port, egress_context, proxy.PATH + 'health', 'POST', fields)
        self.assertIn(b'204 No Content', status)
        replay, _ = await self.api(egress_port, egress_context, proxy.PATH + 'health', 'POST', fields)
        self.assertIn(b'403 Forbidden', replay)
        if count := int(os.environ.get('SPEEDBOX_TEST_TLS_LOAD', '0')):
            await self.measure_tunnel(ingress_port, count, wire)
        mapping.close()
        await mapping.wait_closed()
        await self.poll(lambda: self.dns_query(dns_port), ORIGIN)
        self.assertEqual(await self.dns_query(dns_port, 'ordinary.example.com'), ORIGIN)
        recovered = await asyncio.start_server(bridge, LOCAL, peer['port'])
        self.servers.append(recovered)
        await self.poll(lambda: self.dns_query(dns_port), ENTRY)
        await self.verify_live_tls(ingress_port, payload=b'recovered')
        config = directory / 'policy.json'
        value = json.loads(config.read_bytes())
        del value['tls_proxy']
        proxy.atomic(config, json.dumps(value).encode())
        await self.poll(lambda: self.dns_query(dns_port), ORIGIN)

    async def measure_tunnel(self, port, count, wire, profiles=((LOCAL, PILOT),)):
        semaphore = asyncio.Semaphore(4)
        payload = b'SpeedBox local TLS benchmark ' * 64

        per_user = {address: asyncio.Semaphore(2 if len(profiles) > 1 else 4) for address, _ in profiles}

        async def request(index):
            address, name = profiles[index % len(profiles)]
            async with semaphore:
                async with per_user[address]:
                    return await self.verify_live_tls(port, addr=address, payload=payload, name=name)

        def resources():
            ticks = os.sysconf('SC_CLK_TCK')
            cpu, rss = 0, 0
            for process in self.processes:
                directory = Path('/proc') / str(process.pid)
                fields = (directory / 'stat').read_text().split(') ', 1)[1].split()
                cpu += (int(fields[11]) + int(fields[12])) / ticks
                rss += int(next(line.split()[1] for line in (directory / 'status').read_text().splitlines() if line.startswith('VmRSS:')))
            return cpu, rss / 1024

        loop = asyncio.get_running_loop()
        debug = loop.get_debug()
        loop.set_debug(False)
        try:
            before, _ = resources()
            traffic = wire.copy()
            outcomes = sorted(await asyncio.gather(*(request(index) for index in range(count))))
            after, rss = resources()
        finally:
            loop.set_debug(debug)
        print(json.dumps({'tunnel_tls_connections': len(outcomes), 'concurrency': 4,
            'p50_ms': round(statistics.median(outcomes), 2), 'p95_ms': round(outcomes[(len(outcomes) * 95 - 1) // 100], 2),
            'two_dns_processes_cpu_s': round(after - before, 3), 'two_dns_processes_rss_mib': round(rss, 2),
            'mapping_tx_bytes': wire[0] - traffic[0], 'mapping_rx_bytes': wire[1] - traffic[1]}), flush=True)

    async def test_isolated_qa_runs_two_proven_subscribers_through_the_operational_tls_engine(self):
        port, exit_port = free_port(), free_port()
        def qa(role):
            data = gaming_config(role)
            data.pop('gaming_service')
            data.pop('gaming_verified')
            data['qa_only'] = True
            data['gaming_proxy']['rules'] = data['gaming_proxy']['rules'][:1]
            rule = data['gaming_proxy']['rules'][0]
            rule.pop('identity')
            grant = exit_grants([data['access'][0], data['access'][2]])
            actors = {actor: value['generation'] for actor, value in grant.items()}
            rule.update(domain=PILOT, owner='isolated-qa', purpose='qa', participants=actors)
            data['qa_target'] = {'domain': PILOT, 'targets': [ORIGIN], 'until': rule['until'], 'actors': actors}
            return data
        _, exit_dir, _ = await self.engine('egress', exit_port, exit_port,
            **qa('egress'), relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        mapped, _ = await self.mapping(exit_port)
        peer = {'address': LOCAL, 'port': mapped.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
        endpoint, entry_dir, _ = await self.engine('ingress', port, port, **qa('ingress'),
            relay_upstream=peer, egress_cert=(exit_dir / 'fullchain.pem').read_bytes())
        for addr in (GAMING_USERS[0], GAMING_USERS[2]):
            await self.poll(lambda: self.dns_query(endpoint, PILOT, addr), ENTRY)
        await asyncio.gather(*(self.verify_live_tls(port, addr, b'qa', PILOT) for addr in (GAMING_USERS[0], GAMING_USERS[2])))
        self.assertEqual(await self.dns_query(endpoint, PILOT, GAMING_USERS[1]), ORIGIN)
        for directory in (exit_dir, entry_dir):
            config = json.loads((directory / 'policy.json').read_bytes())
            config['access'][0]['verified_until'] = 0
            if directory == exit_dir:
                config['gaming_exit_grants'] = exit_grants(config['access'])
            proxy.atomic(directory / 'policy.json', json.dumps(config).encode())
        await self.poll(lambda: self.dns_query(endpoint, PILOT, GAMING_USERS[0]), ORIGIN)
        self.assertEqual(await self.dns_query(endpoint, PILOT, GAMING_USERS[2]), ENTRY)
        await self.verify_live_tls(port, GAMING_USERS[2], b'second', PILOT)

    async def test_operational_gaming_shares_doh_and_keeps_subscriber_networks_separate(self):
        public = free_port()
        dns_port, _, context = await self.engine('local', public, public, gaming_mode=True)
        await self.poll(lambda: self.dns_query(dns_port, GAMES[0]), ENTRY)
        await self.poll(lambda: self.dns_query(dns_port, GAMES[1], GAMING_USERS[1]), ENTRY)
        first, second, third = GAMING_USERS
        self.assertEqual(await self.dns_query(dns_port, GAMES[1], first), ORIGIN)
        self.assertEqual(await self.dns_query(dns_port, GAMES[0], '127.0.2.2'), ORIGIN)
        for name in ['auth.instagram.com', 'login.youtube.com', 'api.telegram.org', 'auth.cloudfront.net', 'ordinary.example.com']:
            self.assertEqual(await self.dns_query(dns_port, name), ORIGIN)
        self.assertEqual(await self.dns_query(dns_port, GAMES[0], third), ENTRY)
        await asyncio.gather(self.verify_live_tls(public, first, b'first', GAMES[0]),
                             self.verify_live_tls(public, second, b'second', GAMES[1]),
                             self.verify_live_tls(public, third, b'third', GAMES[0]))
        with self.assertRaises((OSError, ssl.SSLError, asyncio.IncompleteReadError)):
            await self.verify_live_tls(public, '127.0.0.8', b'unauthorized', GAMES[0])
        with self.assertRaises((OSError, ssl.SSLError, asyncio.IncompleteReadError)):
            await self.verify_live_tls(public, first, b'wrong domain', GAMES[1])
        self.assertCountEqual(self.received, [b'first', b'second', b'third'])
        encoded = base64.urlsafe_b64encode(dns.message.make_query(GAMES[0], 'A').to_wire()).decode().rstrip('=')
        _, own = await self.api(public, context, f'/dns-query/{TOKEN}?dns={encoded}')
        status, other = await self.api(public, context, f'/dns-query/{"8" * 64}?dns={encoded}')
        self.assertEqual(dns.message.from_wire(own).answer[0][0].address, ENTRY)
        self.assertIn(b'403 Forbidden', status)
        self.assertEqual(b'', other)

    async def test_operational_capacity_accepts_balanced_profile_and_a_reviewed_new_publisher(self):
        await self.capacity_pressure(tunneled=False)

    async def test_operational_capacity_balanced_profile_keeps_tunnel_admission_bounded(self):
        await self.capacity_pressure(tunneled=True)

    async def capacity_pressure(self, tunneled):
        port = free_port()
        role = 'ingress' if tunneled else 'local'
        settings = gaming_config(role)
        fleet = settings['gaming_proxy']
        fleet['capacity'].update(day_bytes=1024 * 1024 * 1024, user_bytes=64 * 1024 * 1024, user_streams=2)
        fresh_id = '1' * 64
        fleet['rules'][1].update(domain=NEW_GAME, owner='fresh-gaming', purpose='authentication', identity=fresh_id)
        settings['gaming_verified'] |= {NEW_GAME: {'owner': 'fresh-gaming', 'category': 'authentication', 'identity': fresh_id}}
        profiles = [[(f'127.0.{part}.{10 + i}', name) for i in range(13)] for part, name in enumerate((GAMES[0], NEW_GAME))]
        settings['access'] += [{'ip': address, 'subject': subject + 80, 'expires': fleet['until'], 'verified_until': fleet['until'], 'generation': f'{subject:032x}',
                               'token_hash': hashlib.sha256(str(subject).encode()).hexdigest()}
                              for subject, (address, _) in enumerate(profiles[0] + profiles[1])]
        egress = None
        if tunneled:
            outside = copy.deepcopy(settings)
            outside['gaming_exit_grants'] = exit_grants(settings['access'])
            outside['relay_token_hash'] = hashlib.sha256(RELAY.encode()).hexdigest()
            outside['gaming_proxy'].update(role='egress')
            del outside['gaming_proxy']['scope_key'], outside['gaming_proxy']['listen']
            outer_port = free_port()
            _, egress, _ = await self.engine('egress', outer_port, outer_port, **outside)
            mapping, _ = await self.mapping(outer_port)
            settings['relay_upstream'] = {'address': LOCAL, 'port': mapping.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
            settings['egress_cert'] = (egress / 'fullchain.pem').read_bytes()
        dns_port, directory, _ = await self.engine(role, port, port, **settings)
        for group in profiles:
            address, name = group[0]
            await self.poll(lambda: self.dns_query(dns_port, name, address), ENTRY)
        active = directory / 'gaming-tls.json'

        async def connections():
            return json.loads(active.read_bytes())['connections']

        async def connect(address, name):
            await self.dns_query(dns_port, name, address)
            start = time.perf_counter()
            reader, writer = await asyncio.open_connection(LOCAL, port, ssl=self.device, server_hostname=name, local_addr=(address, 0))
            return reader, writer, (time.perf_counter() - start) * 1000

        def sample():
            cpu = rss = 0
            for engine in self.processes:
                process = Path('/proc') / str(engine.pid)
                stat = (process / 'stat').read_text().split(') ', 1)[1].split()
                state = (process / 'status').read_text().splitlines()
                cpu += int(stat[11]) + int(stat[12])
                rss += int(next(row.split()[1] for row in state if row.startswith('VmRSS:')))
            return cpu / os.sysconf('SC_CLK_TCK'), rss / 1024

        async def exercise(per_route):
            before, _ = sample()
            sessions = await asyncio.gather(*(connect(*profile) for group in profiles for profile in group[:per_route]))
            try:
                await self.poll(connections, per_route * 2)
                after, rss = sample()
                with self.assertRaises((OSError, ssl.SSLError)):
                    await connect(*profiles[0][-1])
                self.assertEqual(await self.dns_query(dns_port, 'ordinary.example.com', profiles[0][0][0]), ORIGIN)
                for number, (reader, writer, _) in enumerate(sessions):
                    payload = f'speedbox-{number}'.encode()
                    writer.write(payload)
                    await writer.drain()
                    self.assertEqual(await asyncio.wait_for(reader.readexactly(len(payload)), 3), payload[::-1])
                samples = sorted(latency for _, _, latency in sessions)
                if os.environ.get('SPEEDBOX_TEST_CAPACITY_REPORT'):
                    print(json.dumps({'mode': role, 'simultaneous_tls': len(samples), 'p95_handshake_ms': round(samples[(len(samples)*95-1)//100], 2),
                                      'engine_cpu_s': round(after - before, 2), 'engine_rss_mib': round(rss, 2)}), flush=True)
            finally:
                await asyncio.gather(*(proxy.close(writer) for _, writer, _ in sessions))
            await self.poll(connections, 0)

        await exercise(6)
        for node in (egress, directory):
            if not node:
                continue
            policy = node / 'policy.json'
            deployed = json.loads(policy.read_bytes())
            deployed['gaming_proxy']['capacity'].update(rules=32, streams=24, user_streams=4, rule_streams=12,
                                                        day_bytes=2147483648, user_bytes=134217728, rate=4194304)
            proxy.atomic(policy, json.dumps(deployed).encode())
        # Both processes reload asynchronously. A grant on the ingress does not
        # attest that the egress has finished reloading the new quota ledger.
        for node in filter(None, (egress, directory)):
            async def expanded():
                state = json.loads((node / 'gaming-tls.json').read_bytes())
                return (state.get('stream_limit'), state.get('capacity_ready'), state.get('connections'))
            await self.poll(expanded, (24, True, 0))
        address, name = profiles[1][0]
        await self.poll(lambda: self.dns_query(dns_port, name, address), ENTRY)
        await exercise(12)

    async def mapping(self, egress_port, *, destination=LOCAL, source='127.0.2.10', bind=LOCAL, port=0):
        wire = [0, 0]

        async def bridge(reader, writer):
            remote, target = await asyncio.open_connection(destination, egress_port, local_addr=(source, 0))

            async def copy(incoming, outgoing, direction):
                while part := await incoming.read(16384):
                    wire[direction] += len(part)
                    outgoing.write(part)
                    await outgoing.drain()

            tasks = [asyncio.create_task(copy(reader, target, 0)), asyncio.create_task(copy(remote, writer, 1))]
            try:
                await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
            finally:
                for task in tasks:
                    task.cancel()
                await asyncio.gather(*tasks, return_exceptions=True)
                await proxy.close(target)
                await proxy.close(writer)

        mapping = await asyncio.start_server(bridge, bind, port)
        self.servers.append(mapping)
        return mapping, (bridge, wire)

    async def test_operational_gaming_uses_two_hosts_and_existing_mapping_without_counting_twice(self):
        egress_port, ingress_port = free_port(), free_port()
        _, egress, egress_context = await self.engine('egress', egress_port, egress_port, gaming_mode=True,
            relay_token_hash=hashlib.sha256(RELAY.encode()).hexdigest())
        mapping, (bridge, wire) = await self.mapping(egress_port)
        peer = {'address': LOCAL, 'port': mapping.sockets[0].getsockname()[1], 'hostname': DOH, 'token': RELAY}
        dns_port, directory, _ = await self.engine('ingress', ingress_port, ingress_port, gaming_mode=True, relay_upstream=peer,
            egress_cert=(egress / 'fullchain.pem').read_bytes())
        profiles = tuple(zip(GAMING_USERS, (GAMES[0], GAMES[1], GAMES[0])))
        for address, name in profiles:
            await self.poll(lambda: self.dns_query(dns_port, name, address), ENTRY)
        relay_pool = RelayPool(peer, egress_context)
        try:
            await asyncio.gather(*(self.verify_live_tls(ingress_port, adr, name.encode(), name) for adr, name in profiles),
                relay_pool.request('fixture', dns.message.make_query('ordinary.example.com', 'A')))
        finally:
            relay_pool.close()
        async def forwarded():
            return json.loads((egress / 'gaming-tls.json').read_bytes())['counts'].get('forwarded', 0)

        await self.poll(forwarded, 3)

        async def charged():
            return json.loads((directory / 'gaming-tls.json').read_bytes())['entry_payload_bytes'] > 0

        await self.poll(charged, True)
        self.assertIsNone(json.loads((egress / 'gaming-tls.json').read_bytes())['entry_payload_bytes'])
        rule = gaming_config('egress')['gaming_proxy']['rules'][0]
        stamp, nonce = int(time.time()), '4' * 32
        tag = proxy.proof(rule, 'health', stamp, nonce)
        fields = {'X-Speedbox-Gaming': f'{rule["revision"]}:{stamp}:{nonce}:{tag}', 'Content-Length': '0'}
        status, _ = await self.api(egress_port, egress_context, gaming.PATH + 'health', 'POST', fields)
        self.assertIn(b'204 No Content', status)
        status, _ = await self.api(egress_port, egress_context, gaming.PATH + 'health', 'POST', fields)
        self.assertIn(b'403 Forbidden', status)
        status, _ = await self.api(egress_port, egress_context, gaming.PATH + 'health', 'POST', fields | {'X-Speedbox-Gaming': RELAY})
        self.assertIn(b'403 Forbidden', status)
        if count := int(os.environ.get('SPEEDBOX_TEST_GAMING_LOAD', '0')):
            await self.measure_tunnel(ingress_port, count, wire, profiles)
        mapping.close()
        await mapping.wait_closed()
        await self.poll(lambda: self.dns_query(dns_port, GAMES[0]), ORIGIN)
        self.assertEqual(await self.dns_query(dns_port, 'api.telegram.org'), ORIGIN)
        recovered = await asyncio.start_server(bridge, LOCAL, peer['port'])
        self.servers.append(recovered)
        await self.poll(lambda: self.dns_query(dns_port, GAMES[0]), ENTRY)
        settings = directory / 'policy.json'
        config = json.loads(settings.read_bytes())
        config.pop('gaming_proxy')
        proxy.atomic(settings, json.dumps(config).encode())
        await self.poll(lambda: self.dns_query(dns_port, GAMES[0]), ORIGIN)

    async def test_one_health_connection_is_bound_to_mapping_revision_and_boot_then_consumed(self):
        from unittest.mock import Mock
        pool = proxy.Standby()
        a = ('127.0.0.1', 14000, 'lab.example', 'revision', 'exit-boot')
        reader, writer = Mock(), Mock()
        reader.at_eof.return_value = writer.is_closing.return_value = False
        pool.offer(a, reader, writer)
        self.addCleanup(pool.close)
        for pos in range(len(a)):
            other = tuple(None if i == pos else v for i, v in enumerate(a))
            self.assertIsNone(pool.take(other))
        pool.offer(('other',), Mock(), Mock())
        self.assertEqual(pool.take(a), (reader, writer))
        self.assertIsNone(pool.take(a))
        self.assertEqual(pool.reused, 1)
        reader.at_eof.return_value = True
        pool.offer(a, reader, writer)
        self.assertIsNone(pool.take(a))
        writer.close.assert_called_once()

    async def test_conflicting_443_listener_keeps_dns_and_retries_without_taking_the_other_listener(self):
        async def other(reader, writer):
            writer.write(b'existing application')
            await writer.drain()
            await proxy.close(writer)

        reserved = await asyncio.start_server(other, LOCAL, 0)
        self.servers.append(reserved)
        port = reserved.sockets[0].getsockname()[1]
        dns_port, directory, _ = await self.engine('local', 0, port, doh_host=None)

        async def state():
            return json.loads((directory / 'tls-pilot.json').read_bytes())['state']

        await self.poll(state, 'proxy_port_443_in_use')
        self.assertEqual(await self.dns_query(dns_port), ORIGIN)
        reader, writer = await asyncio.open_connection(LOCAL, port)
        self.assertEqual(await reader.read(), b'existing application')
        await proxy.close(writer)
        reserved.close()
        await reserved.wait_closed()
        await self.poll(lambda: self.dns_query(dns_port), ENTRY)
        await self.verify_live_tls(port)


if __name__ == '__main__':
    if sys.argv[1:2] == ['--child']:
        asyncio.run(child(Path(sys.argv[2]), *map(int, sys.argv[3:6])))
    else:
        unittest.main()
