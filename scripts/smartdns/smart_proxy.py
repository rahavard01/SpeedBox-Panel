"""Dedicated, lease-bound TCP/443 relay for one reviewed Smart DNS pilot."""

import asyncio
import fcntl
import hmac
import ipaddress
import json
import os
import re
import socket
import ssl
import subprocess
import tempfile
import time
from collections import Counter, OrderedDict
from contextlib import contextmanager
from pathlib import Path

ROOT = Path('/etc/speedbox-smartdns-proxy')
UNIT = 'speedbox-smartdns-proxy.service'
UNIT_FILE = Path('/etc/systemd/system') / UNIT
LOCK = Path('/run/lock/speedbox-smartdns-proxy.lock')
GROUP = 'speedbox-dns-proxy'
PATH = '/speedbox-tls-pilot/'
PROTOCOL = 'speedbox-tls/1'
CLOCK_SKEW = 20
PORT = 443
CHUNK = 16384
MAX_HELLO = 49152
MAX_PENDING = 24
MAX_STREAMS = 6
MAX_SECONDS = 600
LEASE_SECONDS = 150
IDLE_SECONDS = 20
QUOTA_BYTES = 64 * 1024 * 1024
STREAM_BYTES = 16 * 1024 * 1024
DNS_TTL = 15
TARGET_CHECK_SECONDS = 12
NAME = re.compile(r'(?=.{3,180}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}', re.ASCII)
REVISION = re.compile(r'[a-f0-9]{32}', re.ASCII)
SECRET = re.compile(r'[a-f0-9]{64}', re.ASCII)
OWNER = re.compile(r'[a-f0-9-]{36}', re.ASCII)
NONPUBLIC = tuple(map(ipaddress.IPv4Network, ('0.0.0.0/8', '192.0.0.0/24', '192.88.99.0/24', '168.63.129.16/32', '224.0.0.0/3')))


class Denied(ValueError):
    pass


def ipv4(value):
    address = ipaddress.IPv4Address(value)
    if str(address) != value or not address.is_global or address.is_reserved or any(address in net for net in NONPUBLIC):
        raise Denied('proxy_non_public_ipv4')
    return value


def validate(plan, now, verified=None):
    role = plan.get('role')
    fields = {'pilot', 'revision', 'role', 'domain', 'key', 'until'}
    if role in ('local', 'ingress'):
        fields |= {'listen', 'source', 'asn', 'subject'}
    fields.add('targets')
    if not REVISION.fullmatch(plan.get('generation', '')):
        raise Denied('proxy_grant_generation_missing')
    fields.add('generation')
    if 'gaming_trial' in plan:
        from smart_gaming import admitted_name

        fields.add('gaming_trial')
        if not admitted_name(plan['domain'], verified=verified, **plan['gaming_trial']):
            raise Denied('proxy_gaming_trial_denied')
    if (role not in ('local', 'ingress', 'egress') or set(plan) != fields
            or not REVISION.fullmatch(plan['pilot']) or not REVISION.fullmatch(plan['revision'])
            or not NAME.fullmatch(plan['domain']) or not SECRET.fullmatch(plan['key'])
            or plan['domain'].rsplit('.', 1)[-1] in ('local', 'internal', 'onion', 'test', 'invalid', 'arpa')
            or type(plan['until']) is not int or not now < plan['until'] <= now + LEASE_SECONDS + 10):
        raise Denied('proxy_invalid_policy')
    if role in ('local', 'ingress'):
        if (ipv4(plan['source']) == ipv4(plan['listen']) or type(plan['subject']) is not int or plan['subject'] <= 0
                or type(plan['asn']) is not int or not 0 < plan['asn'] <= 4294967295):
            raise Denied('proxy_invalid_grant')
    if role in ('local', 'ingress', 'egress'):
        targets = plan['targets']
        if not isinstance(targets, list) or not 1 <= len(targets) <= 3 or len(set(targets)) != len(targets):
            raise Denied('proxy_invalid_destination_policy')
        for address in targets:
            if ipv4(address) in (plan.get('source'), plan.get('listen')):
                raise Denied('proxy_local_destination')


class Cursor:
    def __init__(self, data):
        self.data = memoryview(data)
        self.pos = 0

    def take(self, n):
        end = self.pos + n
        if end > len(self.data):
            raise Denied('proxy_malformed_hello')
        value = self.data[self.pos:end]
        self.pos = end
        return value

    def number(self, n):
        return int.from_bytes(self.take(n), 'big')

    def block(self, n):
        return self.take(self.number(n))

    def done(self):
        return self.pos == len(self.data)


def hello_name(data, *, allow_ech=False):
    hello = Cursor(data)
    hello.take(34)  # ClientHello version and random.
    hello.block(1)
    ciphers = hello.block(2)
    compression = hello.block(1)
    if not ciphers or len(ciphers) % 2 or not compression:
        raise Denied('proxy_malformed_hello')
    extensions = Cursor(hello.block(2))
    if not hello.done():
        raise Denied('proxy_malformed_hello')
    seen = set()
    hostname = None
    while not extensions.done():
        kind = extensions.number(2)
        value = extensions.block(2)
        if kind in seen:
            raise Denied('proxy_malformed_hello')
        seen.add(kind)
        if kind == 0xfe0d and not allow_ech:
            raise Denied('proxy_ech')
        if kind == 0:
            names = Cursor(value)
            entries = Cursor(names.block(2))
            if not names.done() or entries.number(1) != 0:
                raise Denied('proxy_invalid_sni')
            try:
                hostname = bytes(entries.block(2)).decode('ascii').lower()
            except UnicodeError as error:
                raise Denied('proxy_invalid_sni') from error
            if not entries.done() or not NAME.fullmatch(hostname):
                raise Denied('proxy_invalid_sni')
    if not hostname:
        raise Denied('proxy_no_sni')
    return hostname


async def client_hello(reader, first):
    records = bytearray()
    handshake = bytearray()
    for _ in range(8):
        header = first + await reader.readexactly(4)
        length = int.from_bytes(header[3:], 'big')
        if header[:2] != b'\x16\x03' or header[2] > 3 or not 0 < length <= CHUNK or len(records) + length + 5 > MAX_HELLO:
            raise Denied('proxy_invalid_tls_record')
        block = await reader.readexactly(length)
        records.extend(header)
        records.extend(block)
        handshake.extend(block)
        if len(handshake) >= 4:
            size = int.from_bytes(handshake[1:4], 'big')
            if handshake[0] != 1 or not 38 <= size <= MAX_HELLO - 4:
                raise Denied('proxy_invalid_handshake')
            if len(handshake) >= size + 4:
                return hello_name(handshake[4:size + 4]), records
        first = await reader.readexactly(1)
    raise Denied('proxy_hello_record_limit')


def peek_server_name(data):
    """Inspect complete TLS records, keeping the original bytes in the socket."""
    handshake = bytearray()
    cursor = 0
    for _ in range(8):
        if cursor + 5 > len(data):
            break
        header = data[cursor:cursor + 5]
        length = int.from_bytes(header[3:], 'big')
        end = cursor + 5 + length
        if header[:2] != b'\x16\x03' or header[2] > 3 or not 0 < length <= CHUNK or end > MAX_HELLO:
            raise Denied('proxy_invalid_tls_record')
        if end > len(data):
            break
        handshake.extend(data[cursor + 5:end])
        cursor = end
        if len(handshake) < 4:
            continue
        size = int.from_bytes(handshake[1:4], 'big')
        if handshake[0] != 1 or not 38 <= size <= MAX_HELLO - 4:
            raise Denied('proxy_invalid_handshake')
        if len(handshake) >= size + 4:
            return hello_name(handshake[4:size + 4], allow_ech=True)
    if len(data) >= MAX_HELLO:
        raise Denied('proxy_hello_record_limit')
    return None


def proof(plan, kind, timestamp, nonce, actor=None):
    # The receiver also enforces its locally configured lease and hostname.
    message = ':'.join((kind, plan['revision'], plan['domain'], str(timestamp), nonce))
    if actor is not None:
        message += ':' + actor
    return hmac.digest(bytes.fromhex(plan['key']), message.encode('ascii'), 'sha256').hex()


async def close(writer):
    writer.close()
    try:
        await asyncio.wait_for(writer.wait_closed(), 0.4)
    except (OSError, asyncio.TimeoutError):
        writer.transport.abort()


class Standby:
    """One already authenticated transport from a successful scheduled health check."""
    def __init__(self):
        self.slot = self.timer = None
        self.opened = self.reused = self.retried = 0

    def close(self):
        if self.timer:
            self.timer.cancel()
        if self.slot:
            self.slot[2].close()
        self.timer = self.slot = None

    def offer(self, key, reader, writer):
        if self.slot:
            return
        self.slot = (key, reader, writer)
        self.timer = asyncio.get_running_loop().call_later(5, self.close)

    def take(self, key):
        if not self.slot or self.slot[0] != key:
            return None
        _, reader, writer = self.slot
        self.timer.cancel()
        self.timer = self.slot = None
        if reader.at_eof() or writer.is_closing():
            writer.close()
            return None
        self.reused += 1
        return reader, writer


class Relay:
    """Independent HTTPS connections over the existing managed TCP mapping."""

    path = PATH
    protocol = PROTOCOL
    header = 'X-Speedbox-Pilot'
    health_age = 12

    def __init__(self, tls, standby=None):
        self.tls = tls
        self.standby = standby
        self.timings = {}
        self.passes = 0
        self.checked = 0
        self.identity = None
        self.nonces = {}
        self.boot = os.urandom(16).hex()
        self.remote_boot = None
        self.failure = None

    def record(self, name, started):
        elapsed = (time.monotonic() - started) * 1000
        count, total = self.timings.get(name, (0, 0))
        self.timings[name] = (count + 1, total + elapsed)

    def ready(self, plan):
        return (self.identity == plan['revision'] and self.passes >= 2
                and time.monotonic() - self.checked <= self.health_age)

    def admit(self, plan, operation, header, actor=None):
        revision, stamp, nonce, tag = header.split(':')
        if (revision != plan['revision'] or not re.fullmatch(r'[0-9]{10}', stamp)
                or not REVISION.fullmatch(nonce) or not SECRET.fullmatch(tag)):
            raise Denied('proxy_relay_unauthorized')
        now, timestamp = int(time.time()), int(stamp)
        if abs(now - timestamp) > CLOCK_SKEW or not hmac.compare_digest(tag, proof(plan, operation, timestamp, nonce, actor)):
            raise Denied('proxy_relay_unauthorized')
        self.nonces = {item: until for item, until in self.nonces.items() if until >= now}
        if nonce in self.nonces or len(self.nonces) >= 512:
            raise Denied('proxy_relay_replay_or_busy')
        self.nonces[nonce] = timestamp + CLOCK_SKEW
        return proof(plan, 'response-' + operation, timestamp, nonce, actor)

    async def check(self, upstream, plan):
        if self.identity != plan['revision']:
            self.identity, self.passes = plan['revision'], 0
        try:
            _, writer = await self.open(upstream, plan, 'health')
            self.passes = min(2, self.passes + 1)
            self.checked = time.monotonic()
            self.failure = None
            if not self.standby or not self.standby.slot or self.standby.slot[2] is not writer:
                await close(writer)
        except (ValueError, OSError, asyncio.TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError) as error:
            self.passes = 0
            if isinstance(error, Denied) and str(error) == 'proxy_relay_exit_unready':
                self.failure = 'exit_unready'
            elif isinstance(error, asyncio.TimeoutError):
                self.failure = 'tunnel_timeout'
            elif isinstance(error, ssl.SSLError):
                self.failure = 'tunnel_tls_failed'
            elif isinstance(error, OSError):
                self.failure = 'tunnel_tcp_unavailable'
            else:
                self.failure = 'tunnel_protocol_rejected'

    async def open(self, upstream, plan, operation, actor=None, permit=None):
        claim = ''
        if operation == 'stream':
            if not self.remote_boot or permit is None:
                raise Denied('proxy_dns_grant_missing')
            generation, expires, targets = permit
            claim = '|'.join([self.remote_boot, generation, str(expires), ','.join(targets)])
        binding = (actor or '') + '|' + claim if claim else actor
        key = (upstream['address'], upstream['port'], upstream['hostname'], plan['revision'], self.remote_boot)

        async def exchange(pair=None):
            stamp, nonce = int(time.time()), os.urandom(16).hex()
            tag = proof(plan, operation, stamp, nonce, binding)
            if pair:
                reader, writer = pair
            else:
                address = ipaddress.ip_address(upstream['address'])
                sock = socket.socket(socket.AF_INET if address.version == 4 else socket.AF_INET6, socket.SOCK_STREAM)
                sock.setblocking(False)
                try:
                    started = time.monotonic()
                    await asyncio.get_running_loop().sock_connect(sock, (str(address), upstream['port']))
                    self.record('mapping_tcp_ms', started)
                    started = time.monotonic()
                    reader, writer = await asyncio.open_connection(sock=sock, ssl=self.tls,
                        server_hostname=upstream['hostname'], ssl_handshake_timeout=3, limit=32768)
                    self.record('mapping_tls_ms', started)
                    if self.standby:
                        self.standby.opened += 1
                except BaseException:
                    sock.close()
                    raise
            request_standby = operation == 'health' and self.standby and not self.standby.slot
            started = time.monotonic()
            try:
                request = (f'POST {self.path}{operation} HTTP/1.1\r\nHost: {upstream["hostname"]}\r\n'
                           f'{self.header}: {plan["revision"]}:{stamp}:{nonce}:{tag}\r\n'
                           + ('X-Speedbox-Standby: 1\r\n' if request_standby else '')
                           + (f'X-Speedbox-Permit: {claim}\r\n' if claim else '')
                           + (f'X-Speedbox-Actor: {actor}\r\n' if actor else '')
                           + f'Connection: {"Upgrade" if operation == "stream" else "keep-alive" if request_standby else "close"}\r\n'
                           + (f'Upgrade: {self.protocol}\r\n' if operation == 'stream' else '') + 'Content-Length: 0\r\n\r\n')
                writer.write(request.encode('ascii'))
                await writer.drain()
                lines = (await reader.readuntil(b'\r\n\r\n')).decode('ascii').split('\r\n')
                fields = headers(lines)
                code = '101' if operation == 'stream' else '204'
                boot = fields.get('x-speedbox-boot', '')
                if not REVISION.fullmatch(boot):
                    raise Denied('proxy_relay_unavailable')
                expected = proof(plan, 'response-' + operation, stamp, nonce, binding)
                signed = hmac.compare_digest(fields.get(self.header.lower(), ''), hmac.digest(bytes.fromhex(expected), boot.encode(), 'sha256').hex())
                if lines[0].startswith('HTTP/1.1 503 ') and signed:
                    raise Denied('proxy_relay_exit_unready')
                if (not lines[0].startswith('HTTP/1.1 ' + code + ' ')
                        or 'transfer-encoding' in fields or fields.get('content-length', '0') != '0'
                        or not signed
                        or (operation == 'stream' and (fields.get('upgrade') != self.protocol or fields.get('connection', '').lower() != 'upgrade'))):
                    raise Denied('proxy_relay_unavailable')
                self.record(operation + '_auth_roundtrip_ms', started)
                self.remote_boot = boot
                if request_standby and fields.get('connection', '').lower() == 'keep-alive':
                    self.standby.offer(key[:-1] + (boot,), reader, writer)
                return reader, writer
            except BaseException:
                await close(writer)
                raise

        async def connect():
            cached = self.standby.take(key) if self.standby and operation == 'stream' else None
            if cached:
                try:
                    return await asyncio.wait_for(exchange(cached), 1.25)
                except (EOFError, OSError, asyncio.TimeoutError):
                    # Only transport failure before any device bytes were sent.
                    # Refusals and invalid authenticated responses propagate.
                    self.standby.retried += 1
            return await exchange()

        return await asyncio.wait_for(connect(), 3)


def headers(lines):
    pairs = [(key.strip().lower(), value.strip()) for key, value in (line.split(':', 1) for line in lines[1:] if line)]
    fields = dict(pairs)
    if len(fields) != len(pairs):
        raise Denied('proxy_relay_invalid_headers')
    return fields


def atomic(path, payload, group=None, *, durable=False):
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.proxy-', delete=False) as handle:
        temporary = Path(handle.name)
        try:
            handle.write(payload)
            handle.flush()
            if group is not None:
                os.chmod(temporary, 0o640)
                os.chown(temporary, 0, group)
            if durable:
                os.fsync(handle.fileno())
            os.replace(temporary, path)
            if durable:
                directory = os.open(path.parent, os.O_DIRECTORY)
                try:
                    os.fsync(directory)
                finally:
                    os.close(directory)
        finally:
            temporary.unlink(missing_ok=True)


class Quota:
    """Reserve bounded blocks before sending, preserving quota on process restart."""

    def __init__(self, path):
        self.path, self.revision = path, None
        self.reserved = self.available = 0
        self.writer = asyncio.Lock()

    def select(self, revision):
        if self.revision == revision:
            return
        self.revision, self.available = revision, 0
        try:
            data = json.loads(self.path.read_bytes())
            self.reserved = int(data['reserved']) if data['revision'] == revision else 0
            if not 0 <= self.reserved <= QUOTA_BYTES:
                raise ValueError('proxy_quota_invalid')
        except FileNotFoundError:
            self.reserved = 0
        except (ValueError, OSError, KeyError, TypeError):
            self.reserved = QUOTA_BYTES

    def reservation(self, reserved):
        return json.dumps({'revision': self.revision, 'reserved': reserved}).encode()

    async def charge(self, size):
        async with self.writer:
            if size <= self.available:
                self.available -= size
                return True
            block = min(512 * 1024, QUOTA_BYTES - self.reserved)
            if size > self.available + block:
                return False
            revision = self.revision
            reserved = self.reserved + block
            await asyncio.to_thread(atomic, self.path, self.reservation(reserved), durable=True)
            if revision != self.revision:
                return False
            self.reserved = reserved
            self.available += block - size
            return True

    def take(self, size):
        if size > self.available:
            block = min(512 * 1024, QUOTA_BYTES - self.reserved)
            if size > self.available + block:
                return False
            reserved = self.reserved + block
            atomic(self.path, self.reservation(reserved), durable=True)
            self.reserved, self.available = reserved, self.available + block
        self.available -= size
        return True

    def remaining(self):
        return QUOTA_BYTES - self.reserved + self.available


async def verified_tls(address, domain, port=PORT, *, context=None):
    start = time.monotonic()
    _, writer = await asyncio.wait_for(asyncio.open_connection(address, port, family=socket.AF_INET,
        flags=socket.AI_NUMERICHOST, ssl=context or ssl.create_default_context(), server_hostname=domain), 2.5)
    try:
        return round((time.monotonic() - start) * 1000, 1)
    finally:
        await close(writer)


class Proxy:
    def __init__(self, read_policy, quota, *, port=PORT, context=None, authorize=None, relay=None, blocked=(), capacity=None, observe=None, grant=None):
        self.read_policy, self.quota, self.port = read_policy, quota, port
        self.context = context
        self.authorize = authorize or (lambda plan, source: source == plan.get('source'))
        self.relay = relay
        self.capacity = capacity
        self.observe = observe
        self.grant = grant or (lambda source: None)
        self.permits = OrderedDict()
        self.blocked = set(blocked)
        self.revision = None
        self.listener = False
        self.listener_error = None
        self.pending = self.streams = 0
        self.samples, self.counts = {}, Counter()
        self.cooldown = 0
        self.incompatible = 0

    def policy(self):
        try:
            current = self.read_policy()
            plan = current.get('tls_proxy')
            if not plan or min(plan['until'], current['valid_until']) <= time.time():
                return None
            if self.revision != plan['revision']:
                self.revision = plan['revision']
                self.quota.select(plan['pilot'])
                self.samples.clear()
                self.permits.clear()
                self.cooldown = self.incompatible = 0
            return plan
        except (OSError, ValueError, KeyError, TypeError):
            return None

    def stream_limit(self):
        return MAX_STREAMS

    def issue(self, source, plan, targets, ttl):
        from smart_discovery import verified
        self.permits.pop(source, None)
        grant = self.grant(source)
        now = time.time()
        if (not verified(grant, now) or not self.authorize(plan, source)
                or (plan.get('generation') and grant['generation'] != plan['generation'])):
            return False
        eligible = tuple(ip for ip in plan['targets'] if ip in targets and ip not in self.blocked)
        expires = int(min(now + min(ttl, DNS_TTL), plan['until'], self.read_policy()['valid_until'],
                          grant['verified_until'], grant['expires']))
        if not eligible or expires <= now or (plan['role'] == 'local' and not self.destination(plan, eligible)):
            return False
        self.permits[source] = (plan['revision'], grant['generation'], expires, eligible)
        if len(self.permits) > 256:
            self.permits.popitem(last=False)
        return expires

    def restrict_permit(self, source, observed):
        previous = self.permits.get(source)
        if not previous:
            return
        if observed:
            targets, ttl = observed
            retained = tuple(address for address in previous[3] if address in targets)
            until = min(previous[2], int(time.time()) + ttl)
            if retained and until > time.time():
                self.permits[source] = (*previous[:2], until, retained)
                return
        self.permits.pop(source, None)

    def permitted(self, source, plan):
        record = self.permits.get(source)
        if record and record[0] == plan['revision'] and record[2] > time.time():
            grant = self.grant(source)
            if grant and grant.get('generation') == record[1] and grant.get('verified_until', 0) > time.time():
                return record[1:]
        self.permits.pop(source, None)
        return None

    def exit_permit(self, plan, actor, permit):
        return bool(permit and time.time() < permit[1] <= plan['until'] and set(permit[2]).issubset(plan['targets'])
                    and (not plan.get('generation') or plan['generation'] == permit[0]))

    def live_permit(self, plan, source, actor, permit):
        current = self.policy()
        if not current or current['revision'] != plan['revision'] or not permit or permit[1] <= time.time():
            return False
        if current['role'] == 'egress':
            return self.exit_permit(current, actor, permit)
        latest = self.permitted(source, current)
        granted = self.authorize(current, source)
        return (bool(granted) and (actor is None or granted == actor) and latest is not None
                and latest[0] == permit[0] and set(permit[2]).issubset(latest[2]))

    def destination(self, plan, allowed=None):
        for target in plan.get('targets', ()):
            sample = self.samples.get(target)
            if (allowed is None or target in allowed) and target not in self.blocked and sample and sample['passes'] >= 2 and time.monotonic() - sample['checked'] < 45:
                return target
        return None

    def ready(self, plan):
        if plan['revision'] != self.revision or self.quota.remaining() < CHUNK or time.monotonic() < self.cooldown:
            return False
        if plan['role'] == 'egress':
            return bool(self.destination(plan))
        return self.listener and (self.relay.ready(plan) if plan['role'] == 'ingress' else bool(self.destination(plan)))

    def select(self, source):
        plan = self.policy()
        if plan and plan['role'] != 'egress' and self.authorize(plan, source):
            return plan['domain']
        return None

    async def measure(self):
        plan = self.policy()
        if not plan or self.quota.remaining() < CHUNK:
            return
        if plan['role'] == 'ingress':
            await self.relay.check(self.read_policy()['relay_upstream'], plan)
            return
        if self.context is None:
            self.context = ssl.create_default_context()
        for address in plan['targets']:
            if address in self.blocked:
                continue
            sample = self.samples.setdefault(address, {'passes': 0, 'failures': 0, 'after': 0, 'checked': 0})
            now = time.monotonic()
            if sample['after'] > now:
                continue
            try:
                ms = await verified_tls(address, plan['domain'], self.port, context=self.context)
                sample.update(passes=min(2, sample['passes'] + 1), failures=0, checked=time.monotonic(),
                              after=now + TARGET_CHECK_SECONDS, tls_ms=ms)
            except (OSError, asyncio.TimeoutError):
                failures = min(4, sample['failures'] + 1)
                sample.update(passes=0, failures=failures, after=now + min(60, 6 * 2 ** failures))
                self.counts['destination_tls_failed'] += 1
            break  # Bound work even with several vetted destination addresses.

    @contextmanager
    def stream_authority(self, plan, source, actor, permit, target):
        # The legacy single-user canary keeps its short admission lifetime.
        yield lambda: self.live_permit(plan, source, actor, permit)

    async def forward(self, reader, writer, *, authorized=None, actor=None, permit=None):
        capacity = self.capacity
        if self.pending >= MAX_PENDING or (capacity and not capacity.begin()):
            await close(writer)
            return
        self.pending += 1
        peer = writer.get_extra_info('peername')
        remote_writer = None
        forwarding = False
        claimed = False
        try:
            plan = self.policy()
            if not plan or not self.ready(plan):
                return
            if plan['role'] == 'egress':
                if authorized != plan['revision'] or not self.exit_permit(plan, actor, permit):
                    raise Denied('proxy_relay_unauthorized')
            else:
                granted = self.authorize(plan, peer[0]) if peer else None
                if authorized or not granted:
                    raise Denied('proxy_access_denied')
                permit = self.permitted(peer[0], plan)
                if capacity:
                    actor = granted
            if self.streams >= self.stream_limit():
                raise Denied('proxy_concurrency')
            first = await asyncio.wait_for(reader.readexactly(1), 1.5)
            name, buffered = await asyncio.wait_for(client_hello(reader, first), 3)
            if name != plan['domain']:
                raise Denied('proxy_name_denied')
            current = self.policy()
            current_actor = self.authorize(current, peer[0]) if current and current['role'] != 'egress' else None
            if (not current or current['revision'] != plan['revision'] or not self.ready(current)
                    or (current['role'] != 'egress' and (not current_actor or (capacity and current_actor != actor)))):
                raise Denied('proxy_lease_expired')
            if current['role'] != 'egress':
                permit = self.permitted(peer[0], current)
            if not permit or permit[1] <= time.time():
                raise Denied('proxy_dns_grant_missing')
            if self.streams >= self.stream_limit() or (capacity and not capacity.claim(actor)):
                raise Denied('proxy_capacity')
            claimed = bool(capacity)
            self.streams += 1
            forwarding = True
            await self.charge(len(buffered), actor)
            if not self.live_permit(plan, peer[0], actor, permit):
                raise Denied('proxy_lease_expired')
            target = None
            if plan['role'] == 'ingress':
                remote_reader, remote_writer = await self.relay.open(self.read_policy()['relay_upstream'], plan, 'stream', actor, permit)
            else:
                target = self.destination(current, permit[2])
                if not target:
                    raise Denied('proxy_destination_changed')
                started = time.monotonic()
                remote_reader, remote_writer = await asyncio.wait_for(asyncio.open_connection(target, self.port,
                    family=socket.AF_INET, flags=socket.AI_NUMERICHOST, limit=2 * CHUNK), 2.5)
                if self.relay:
                    self.relay.record('destination_tcp_ms', started)
            writer.transport.set_write_buffer_limits(high=2 * CHUNK)
            remote_writer.transport.set_write_buffer_limits(high=2 * CHUNK)
            if not self.live_permit(plan, peer[0], actor, permit):
                raise Denied('proxy_dns_grant_missing')
            source = peer[0] if plan['role'] != 'egress' else None
            with self.stream_authority(plan, source, actor, permit, target) as still_allowed:
                remote_writer.write(buffered)
                await asyncio.wait_for(remote_writer.drain(), 3)
                self.counts['forwarded'] += 1
                self.incompatible = 0
                lifetime = MAX_SECONDS if capacity else min(MAX_SECONDS, max(0, permit[1] - time.time()))
                await asyncio.wait_for(self.stream(reader, writer, remote_reader, remote_writer, len(buffered),
                                                   actor, source, plan['domain'], still_allowed), lifetime)
        except Denied as error:
            self.counts[str(error)] += 1
            if str(error) in ('proxy_ech', 'proxy_no_sni'):
                self.incompatible += 1
                if self.incompatible >= 2:
                    self.cooldown, self.incompatible = time.monotonic() + 60, 0
        except (OSError, ValueError, asyncio.TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError):
            self.counts['stream_or_handshake_closed'] += 1
        finally:
            if forwarding:
                self.streams -= 1
            if capacity:
                if claimed:
                    capacity.release(actor)
                capacity.pending -= 1
            self.pending -= 1
            if remote_writer:
                await close(remote_writer)
            await close(writer)

    async def accept_relay(self, reader, writer, operation, lines, *, standby=False):
        plan = self.policy()
        try:
            fields = headers(lines)
            actor = fields.get('x-speedbox-actor')
            if (operation not in ('health', 'stream') or not plan or plan['role'] != 'egress'
                    or fields.get('content-length') != '0' or 'transfer-encoding' in fields
                    or (operation == 'stream' and (fields.get('upgrade') != self.relay.protocol or fields.get('connection', '').lower() != 'upgrade'))
                    or (self.capacity and operation == 'stream' and (not actor or not REVISION.fullmatch(actor)))
                    or (actor is not None and (not self.capacity or operation != 'stream'))):
                raise Denied('proxy_relay_unauthorized')
            permit = None
            binding = actor
            if operation == 'stream':
                claim = fields.get('x-speedbox-permit', '')
                epoch, generation, end, raw = claim.split('|')
                targets = tuple(raw.split(','))
                now = time.time()
                if (epoch != self.relay.boot or not REVISION.fullmatch(generation) or not re.fullmatch(r'[0-9]{10}', end)
                        or not now < int(end) <= min(plan['until'], now + DNS_TTL) or not 1 <= len(targets) <= 3
                        or not set(targets).issubset(plan['targets'])):
                    raise Denied('proxy_dns_grant_missing')
                permit = generation, int(end), targets
                if not self.exit_permit(plan, actor, permit):
                    raise Denied('proxy_dns_grant_missing')
                binding = (actor or '') + '|' + claim
            tag = self.relay.admit(plan, operation, fields.get(self.relay.header.lower(), ''), binding)
            tag = hmac.digest(bytes.fromhex(tag), self.relay.boot.encode(), 'sha256').hex()
        except ValueError:
            self.counts['relay_rejected'] += 1
            writer.write(b'HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')
            await asyncio.wait_for(writer.drain(), 1)
            return
        if not self.ready(plan) or (operation == 'stream' and (self.pending >= MAX_PENDING or self.streams >= self.stream_limit())):
            writer.write((f'HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\nX-Speedbox-Boot: {self.relay.boot}\r\n{self.relay.header}: {tag}\r\n\r\n').encode('ascii'))
            await asyncio.wait_for(writer.drain(), 1)
            return
        if operation == 'health':
            response = 'HTTP/1.1 204 No Content\r\nConnection: ' + ('keep-alive' if standby else 'close') + '\r\n'
        else:
            response = f'HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: {self.relay.protocol}\r\n'
        writer.write((response + f'X-Speedbox-Boot: {self.relay.boot}\r\n{self.relay.header}: {tag}\r\n\r\n').encode('ascii'))
        await asyncio.wait_for(writer.drain(), 1)
        if operation == 'stream':
            await self.forward(reader, writer, authorized=plan['revision'], actor=actor, permit=permit)
        return standby and operation == 'health'

    async def charge(self, size, actor):
        allowed = await self.capacity.take(actor, size) if self.capacity else await self.quota.charge(size)
        if not allowed:
            raise Denied('proxy_quota_limit')

    async def stream(self, incoming, client, outgoing, origin, sent, actor, source_ip, domain, still_allowed):
        last_activity = time.monotonic()
        recheck_at = 0
        observed = False

        def check():
            nonlocal recheck_at
            now = time.monotonic()
            if now >= recheck_at:
                if not still_allowed():
                    raise Denied('proxy_lease_expired')
                recheck_at = now + 1

        async def copy(source, target):
            nonlocal sent, last_activity, observed
            while True:
                try:
                    data = await asyncio.wait_for(source.read(CHUNK), IDLE_SECONDS)
                except asyncio.TimeoutError:
                    if time.monotonic() - last_activity >= IDLE_SECONDS:
                        raise
                    continue
                if not data:
                    if target.can_write_eof():
                        target.write_eof()
                    else:
                        # The authenticated TLS hop has no TCP half-close API.
                        target.close()
                    return
                if sent + len(data) > STREAM_BYTES:
                    raise Denied('proxy_quota_limit')
                sent += len(data)
                await self.charge(len(data), actor)
                check()
                last_activity = time.monotonic()
                target.write(data)
                await asyncio.wait_for(target.drain(), IDLE_SECONDS)
                if self.observe and source_ip and source is outgoing and not observed:
                    observed = True
                    self.observe(source_ip, domain)

        tasks = [asyncio.create_task(copy(incoming, origin)), asyncio.create_task(copy(outgoing, client))]
        try:
            pending = set(tasks)
            while pending:
                check()
                done, pending = await asyncio.wait(pending, timeout=1, return_when=asyncio.FIRST_COMPLETED)
                for task in done:
                    task.result()
        finally:
            for task in tasks:
                task.cancel()
            await asyncio.gather(*tasks, return_exceptions=True)

    def status(self):
        plan = self.policy()
        state = 'expired'
        if plan:
            if self.quota.remaining() < CHUNK:
                state = 'quota_exhausted'
            elif time.monotonic() < self.cooldown:
                state = 'cooldown'
            else:
                state = 'ready' if self.ready(plan) else self.listener_error or 'checking'
        return {'state': state,
                'pilot': plan['pilot'] if plan else None, 'role': plan['role'] if plan else None, 'counts': dict(self.counts),
                'bytes': QUOTA_BYTES - self.quota.remaining(), 'streams': self.streams,
                'destinations': [{key: sample[key] for key in ('passes', 'failures', 'tls_ms') if key in sample} for sample in self.samples.values()]}


def retire_standalone(plan):
    """Only stop the previous release's explicitly owned, standalone pilot."""
    if not OWNER.fullmatch(plan['owner']) or not REVISION.fullmatch(plan['revision']):
        raise Denied('proxy_invalid_owner')
    with LOCK.open('a') as handle:
        fcntl.flock(handle, fcntl.LOCK_EX)
        path = ROOT / 'policy.json'
        if not path.is_file():
            return
        previous = json.loads(path.read_bytes())
        if previous['owner'] != plan['owner'] or previous['revision'] != plan['revision']:
            raise Denied('proxy_owner_conflict')
        if UNIT_FILE.exists():
            unit = UNIT_FILE.read_text()
            if not re.search(r'^ExecStart=/usr/bin/python3 -IB /opt/speedbox-smartdns/release-[a-f0-9]{64}/smart_proxy\.py serve$', unit, re.M):
                raise Denied('proxy_legacy_unit_conflict')
            subprocess.run(['systemctl', 'stop', UNIT], check=True, capture_output=True, timeout=15)
        atomic(path, json.dumps({'owner': previous['owner'], 'revision': previous['revision'], 'revoked': True}).encode())
