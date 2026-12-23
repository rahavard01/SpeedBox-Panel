#!/usr/bin/env python3
"""Bridge decrypted L2TP to xl2tpd without collapsing distinct IPsec SAs."""
import argparse
from collections import OrderedDict
from contextlib import ExitStack
import errno
import ipaddress
import selectors
import socket
import struct
import time

from strongswan import INGRESS_PATHS, bindings

# Linux UAPI. SO_RCVMARK carries the post-decryption XFRM mark as SO_MARK.
SO_RCVMARK = getattr(socket, 'SO_RCVMARK', 75)
SO_MARK = getattr(socket, 'SO_MARK', 36)
MARK = struct.Struct('=I')
MAX_PACKET = 65507
RECEIVE_BATCH = 32
RECOVERABLE_IO = {
    errno.EAGAIN, errno.ENETDOWN, errno.ENETUNREACH, errno.EHOSTUNREACH,
    errno.EMFILE, errno.ENFILE, errno.EADDRNOTAVAIL, errno.ECONNREFUSED, errno.ENOBUFS, errno.EMSGSIZE,
}


def read_mark(ancillary, flags):
    if flags & (socket.MSG_TRUNC | socket.MSG_CTRUNC):
        return 0
    for level, kind, data in ancillary:
        if (level, kind) == (socket.SOL_SOCKET, SO_MARK) and len(data) == MARK.size:
            return MARK.unpack(data)[0]
    return 0


class L2tpRelay:
    def __init__(self, listeners, backend, *, limit=8192, backends=1, idle=300, clock=time.monotonic):
        if not ipaddress.IPv4Address(backend[0]).is_loopback:
            raise ValueError('The xl2tpd listener must be private to this host.')
        if not 1 <= limit <= 8192 or idle <= 0:
            raise ValueError('Invalid relay bounds.')
        if not 1 <= backends <= 16 or backend[1] + backends - 1 > 65535:
            raise ValueError('Invalid private backend range.')
        self.loads = {(backend[0], backend[1] + i): 0 for i in range(backends)}
        self.selector = selectors.DefaultSelector()
        for listener in listeners:
            self.selector.register(listener, selectors.EVENT_READ, None)
        self.limit = limit
        self.idle = idle
        self.clock = clock
        self.flows = OrderedDict()

    def close(self):
        for flow in tuple(self.flows):
            self.expire(flow)
        self.selector.close()

    def expire(self, flow):
        channel, _, backend = self.flows.pop(flow)
        self.loads[backend] -= 1
        self.selector.unregister(channel)
        channel.close()

    def prune(self):
        now = self.clock()
        while self.flows:
            flow = next(iter(self.flows))
            if now - self.flows[flow][1] < self.idle:
                break
            self.expire(flow)

    def forward(self, listener, payload, peer, mark):
        if not payload or not mark:
            return
        # Windows can reuse the exact same peer tuple for concurrent L2TP sessions.
        # Each SA gets its own connected local socket, including the first SCCRQ.
        flow = (listener, peer, mark)
        if flow in self.flows:
            channel, _, backend = self.flows[flow]
        else:
            if len(self.flows) >= self.limit:
                self.prune()
                if len(self.flows) >= self.limit:
                    return
            backend = min(self.loads, key=self.loads.get)
            channel = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
            try:
                channel.setblocking(False)
                channel.connect(backend)
                self.selector.register(channel, selectors.EVENT_READ, flow)
            except BaseException:
                channel.close()
                raise
            self.loads[backend] += 1
        self.flows[flow] = (channel, self.clock(), backend)
        self.flows.move_to_end(flow)
        channel.send(payload)

    def receive(self, listener):
        payload, ancillary, flags, peer = listener.recvmsg(MAX_PACKET, socket.CMSG_SPACE(MARK.size))
        self.forward(listener, payload, peer, read_mark(ancillary, flags))

    def reply(self, channel, flow):
        payload = channel.recv(MAX_PACKET)
        listener, peer, mark = flow
        if payload:
            self.flows[flow] = (channel, self.clock(), self.flows[flow][2])
            self.flows.move_to_end(flow)
            # Per-message mark. A missing/expired SA is rejected by the outbound
            # IPsec policy firewall, even if a plain route to the peer still exists.
            try:
                listener.sendmsg([payload], [(socket.SOL_SOCKET, SO_MARK, MARK.pack(mark))], 0, peer)
            except PermissionError as error:
                if error.errno != errno.EPERM:
                    raise

    def poll(self, timeout=1):
        self.prune()
        for event, _ in self.selector.select(timeout):
            if event.data is not None and event.fileobj.fileno() < 0:
                continue  # Expired during another listener's receive batch.
            for _ in range(RECEIVE_BATCH):
                try:
                    if event.data is None:
                        self.receive(event.fileobj)
                    else:
                        self.reply(event.fileobj, event.data)
                except OSError as error:
                    if error.errno not in RECOVERABLE_IO:
                        raise
                    break


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--listen', action='append', required=True)
    parser.add_argument('--path', choices=INGRESS_PATHS)
    parser.add_argument('--backend-port', required=True, type=int)
    parser.add_argument('--backends', type=int, choices=range(1, 17), default=1)
    args = parser.parse_args()
    try:
        section = {'listen': args.listen[0], 'path': args.path} if args.path and len(args.listen) == 1 else {
            'listeners': args.listen,
        }
        addresses = [str(ipaddress.IPv4Address(value)) for value, _ in bindings(section)]
    except ValueError as error:
        parser.error(str(error))
    if not 1024 <= args.backend_port <= 65535 or args.backend_port == 1701:
        parser.error('A separate high backend port is required.')
    with ExitStack() as stack:
        listeners = []
        for address in addresses:
            listener = stack.enter_context(socket.socket(socket.AF_INET, socket.SOCK_DGRAM))
            listener.setsockopt(socket.SOL_SOCKET, SO_RCVMARK, 1)
            listener.bind((address, 1701))
            listener.setblocking(False)
            listeners.append(listener)
        relay = L2tpRelay(listeners, ('127.0.0.1', args.backend_port), backends=args.backends)
        try:
            while True:
                relay.poll()
        finally:
            relay.close()


if __name__ == '__main__':
    main()
