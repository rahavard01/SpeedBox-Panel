"""TLS dispatch without consuming a DoH ClientHello or replacing its peer."""

import asyncio
import socket
from collections.abc import Callable

from smart_proxy import Denied, MAX_HELLO, peek_server_name


MAX_HANDSHAKES = 256


async def server_name(connection):
    loop = asyncio.get_running_loop()
    readable = loop.create_future()

    def notify():
        if not readable.done():
            readable.set_result(None)

    loop.add_reader(connection, notify)
    try:
        await readable
    finally:
        loop.remove_reader(connection)
    previous = b''
    delay = .002
    while True:
        data = connection.recv(MAX_HELLO, socket.MSG_PEEK)
        if not data:
            raise Denied('proxy_empty_hello')
        if data != previous:
            name = peek_server_name(data)
            if name is not None:
                return name
            previous = data
        await asyncio.sleep(delay)
        delay = min(.025, delay * 2)


class TlsListener:
    def __init__(self, address, port, ssl_context, doh: Callable, eligible: Callable, select: Callable, *, pending=None):
        family = socket.AF_INET6 if ':' in address else socket.AF_INET
        # asyncio enables TCP_NODELAY on accepted streams only when their
        # protocol is explicitly TCP. DoH writes are small and latency-sensitive.
        self.socket = socket.socket(family, socket.SOCK_STREAM, socket.IPPROTO_TCP)
        self.accepting = set()
        self.pending = pending if pending is not None else self.accepting
        self.tls, self.doh, self.eligible, self.select = ssl_context, doh, eligible, select
        try:
            if family == socket.AF_INET6:
                self.socket.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
            self.socket.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
            self.socket.setblocking(False)
            self.socket.bind((address, port))
            self.socket.listen(128)
        except OSError:
            self.socket.close()
            raise

    async def serve_forever(self):
        loop = asyncio.get_running_loop()
        try:
            while True:
                connection, peer = await loop.sock_accept(self.socket)
                if len(self.pending) >= MAX_HANDSHAKES:
                    connection.close()
                    continue
                task = asyncio.create_task(self.accept(connection, peer[0]))
                self.accepting.add(task)
                task.add_done_callback(self.accepting.discard)
                if self.pending is not self.accepting:
                    self.pending.add(task)
                    task.add_done_callback(self.pending.discard)
        finally:
            self.socket.close()
            for task in self.accepting:
                task.cancel()
            await asyncio.gather(*self.accepting, return_exceptions=True)

    async def accept(self, connection, source):
        owned = True
        try:
            callback = None
            local = connection.getsockname()[0]
            if self.eligible is not None and self.eligible(source, local):
                try:
                    domain = await asyncio.wait_for(server_name(connection), 1.5)
                    callback = self.select(source, domain, local)
                except (Denied, OSError, asyncio.TimeoutError):
                    pass
            use_proxy = callback is not None
            callback = callback or self.doh
            if callback is None:
                return
            raw = asyncio.StreamReader(limit=32768 if use_proxy else 12288)
            protocol = asyncio.StreamReaderProtocol(raw, client_connected_cb=callback)
            parameters = {} if use_proxy else {'ssl': self.tls, 'ssl_handshake_timeout': 5}
            await asyncio.get_running_loop().connect_accepted_socket(lambda: protocol, connection, **parameters)
            owned = False
        except (OSError, ValueError, asyncio.TimeoutError):
            pass
        finally:
            if owned:
                connection.close()
