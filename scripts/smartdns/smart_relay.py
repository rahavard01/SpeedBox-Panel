"""Authenticated DNS-over-HTTPS lanes for a single managed relay peer."""

import asyncio
import ssl
import time

import dns.exception
import dns.message

from smart_resolver import InvalidResponse, TransportFailure

PATH = '/smart-resolve/'
POOL_SIZE = 8
IDLE_SECONDS = 12
SERVER_IDLE_SECONDS = 16
REQUESTS_PER_CONNECTION = 128


class RelayPool:
    def __init__(self, upstream, tls):
        self.peer = upstream
        self.tls = tls
        self.slots = asyncio.Semaphore(POOL_SIZE)
        self.idle = []
        self.closed = False
        self.handshakes = 0
        self.reused = 0
        self.bytes_tx = 0
        self.bytes_rx = 0

    def prune(self):
        now = time.monotonic()
        self.idle = [(reader, writer, deadline) for reader, writer, deadline in self.idle
                     if not self.discard(reader, writer, deadline, now)]

    @staticmethod
    def discard(reader, writer, deadline, now):
        if writer.is_closing() or reader.at_eof() or deadline <= now:
            writer.close()
            return True
        return False

    async def request(self, resolver, query, timeout=2.6):
        if self.closed:
            raise TransportFailure('relay_pool_closed')
        try:
            return await asyncio.wait_for(self.exchange(resolver, query), timeout)
        except ssl.SSLCertVerificationError as error:
            raise InvalidResponse('relay_tls_certificate') from error
        except (OSError, asyncio.TimeoutError, asyncio.IncompleteReadError) as error:
            raise TransportFailure('relay_transport') from error
        except (ValueError, asyncio.LimitOverrunError, dns.exception.DNSException) as error:
            raise InvalidResponse('relay_protocol') from error

    async def exchange(self, resolver, query):
        async with self.slots:
            if self.closed:
                raise TransportFailure('relay_pool_closed')
            self.prune()
            if self.idle:
                reader, writer, _ = self.idle.pop()
                self.reused += 1
            else:
                reader, writer = await asyncio.open_connection(self.peer['address'], self.peer['port'], ssl=self.tls,
                    server_hostname=self.peer['hostname'], limit=8192)
                self.handshakes += 1
            reusable = False
            try:
                packet = query.to_wire()
                header = (f'POST {PATH}{self.peer["token"]}/{resolver} HTTP/1.1\r\nHost: {self.peer["hostname"]}\r\n'
                          'Content-Type: application/dns-message\r\nConnection: keep-alive\r\n'
                          f'Content-Length: {len(packet)}\r\n\r\n').encode('ascii')
                writer.write(header + packet)
                await writer.drain()
                self.bytes_tx += len(header) + len(packet)
                raw = await reader.readuntil(b'\r\n\r\n')
                lines = raw.decode('ascii').split('\r\n')
                pairs = [(key.strip().lower(), value.strip()) for key, value in
                         (line.split(':', 1) for line in lines[1:] if line)]
                fields = dict(pairs)
                self.bytes_rx += len(raw)
                if 'transfer-encoding' in fields or len(fields) != len(pairs):
                    raise InvalidResponse('relay_protocol')
                if lines[0].startswith('HTTP/1.1 503 ') and fields.get('content-length') == '0':
                    raise TransportFailure('foreign_upstream_transport')
                if not lines[0].startswith('HTTP/1.1 200 '):
                    raise InvalidResponse('relay_request_refused')
                size = int(fields.get('content-length', '0'))
                if fields.get('content-type') != 'application/dns-message' or not 12 <= size <= 65535:
                    raise InvalidResponse('relay_protocol')
                data = await reader.readexactly(size)
                self.bytes_rx += len(data)
                answer = dns.message.from_wire(data)
                if not query.is_response(answer):
                    raise InvalidResponse('relay_wrong_response')
                reusable = fields.get('connection', '').lower() == 'keep-alive'
                return answer
            finally:
                if reusable and not self.closed and not writer.is_closing():
                    self.idle.append((reader, writer, time.monotonic() + IDLE_SECONDS))
                else:
                    writer.close()

    def close(self):
        self.closed = True
        for _, writer, _ in self.idle:
            writer.close()
        self.idle.clear()

    def stats(self):
        return {'handshakes': self.handshakes, 'reused': self.reused, 'idle': len(self.idle),
                'http_bytes_tx': self.bytes_tx, 'http_bytes_rx': self.bytes_rx}
