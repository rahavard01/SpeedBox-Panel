import errno
import socket
import sys
import unittest
from pathlib import Path
from unittest.mock import Mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'ipsec'))
import l2tp_relay as RELAY


class L2tpRelay(unittest.TestCase):
    def setUp(self):
        self.listener = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.listener.bind(('127.0.0.1', 0))
        self.listener.setblocking(False)
        self.addCleanup(self.listener.close)
        self.backend = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.backend.bind(('127.0.0.1', 0))
        self.backend.settimeout(0.5)
        self.addCleanup(self.backend.close)
        self.time = 100
        self.relay = RELAY.L2tpRelay([self.listener], self.backend.getsockname(), limit=2, idle=5, clock=lambda: self.time)
        self.addCleanup(self.relay.close)
        # Windows uses 1701 both as source and destination inside IPsec.
        self.peer = ('192.0.2.1', 1701)
        self.ingress = Mock()

    def test_shared_ip_and_source_port_have_distinct_backend_and_reply_paths(self):
        self.relay.forward(self.ingress, b'first SCCRQ', self.peer, 101)
        self.relay.forward(self.ingress, b'second SCCRQ', self.peer, 102)
        request1, first = self.backend.recvfrom(4096)
        request2, second = self.backend.recvfrom(4096)
        self.assertNotEqual(first, second)
        self.assertEqual((request1, request2), (b'first SCCRQ', b'second SCCRQ'))

        # Reply in the opposite order so a last-client-wins bug fails the test.
        self.backend.sendto(b'second SCCRP', second)
        self.backend.sendto(b'first SCCRP', first)
        self.relay.poll()
        sent = {call.args[0][0]: RELAY.MARK.unpack(call.args[1][0][2])[0]
                for call in self.ingress.sendmsg.call_args_list}
        self.assertEqual(sent, {b'first SCCRP': 101, b'second SCCRP': 102})
        self.assertTrue(all(call.args[3] == self.peer for call in self.ingress.sendmsg.call_args_list))

        self.relay.forward(self.ingress, b'first data', self.peer, 101)
        self.assertEqual(self.backend.recvfrom(4096), (b'first data', first))

    def test_invalid_marks_and_capacity_are_fail_closed(self):
        for flag in (socket.MSG_TRUNC, socket.MSG_CTRUNC):
            self.assertEqual(RELAY.read_mark([(socket.SOL_SOCKET, RELAY.SO_MARK, RELAY.MARK.pack(10))], flag), 0)
        self.assertEqual(RELAY.read_mark([], 0), 0)
        self.assertEqual(RELAY.read_mark([(socket.SOL_SOCKET, RELAY.SO_MARK, b'bad')], 0), 0)
        self.relay.forward(self.ingress, b'unprotected', self.peer, 0)
        self.assertEqual(self.relay.flows, {})
        for mark in (1, 2, 3):
            self.relay.forward(self.ingress, b'protected', self.peer, mark)
        self.assertEqual(set(self.relay.flows), {(self.ingress, self.peer, 1), (self.ingress, self.peer, 2)})
        self.time += 6
        self.relay.poll(0)
        self.assertEqual(self.relay.flows, {})

    def test_busy_flow_survives_idle_expiry_even_when_relay_is_full(self):
        self.relay.forward(self.ingress, b'a', self.peer, 1)
        self.relay.forward(self.ingress, b'b', self.peer, 2)
        self.time += 4
        self.relay.forward(self.ingress, b'c', self.peer, 1)
        self.time += 2
        self.relay.forward(self.ingress, b'd', self.peer, 3)
        self.assertEqual([flow[2] for flow in self.relay.flows], [1, 3])
        self.assertEqual(sum(self.relay.loads.values()), 2)

    def test_new_flows_balance_and_repeat_packets_remain_pinned(self):
        relay = RELAY.L2tpRelay([self.listener], ('127.0.0.1', 21701), backends=16)
        self.addCleanup(relay.close)
        with unittest.mock.patch.object(RELAY.socket, 'socket') as sock, unittest.mock.patch.object(relay, 'selector'):
            for i in range(1, 4001):
                relay.forward(self.ingress, b'data', self.peer, i)
            self.assertEqual(list(relay.loads.values()), [250] * 16)
            relay.forward(self.ingress, b'more', self.peer, 1)
            self.assertEqual(sock.call_count, 4000)
            relay.close()
            self.assertEqual(sum(relay.loads.values()), 0)

    def test_reply_blocked_for_one_sa_leaves_other_sas_running(self):
        self.relay.forward(self.ingress, b'first', self.peer, 101)
        self.relay.forward(self.ingress, b'second', self.peer, 102)
        _, first = self.backend.recvfrom(4096)
        _, second = self.backend.recvfrom(4096)
        self.ingress.sendmsg.side_effect = [PermissionError(errno.EPERM, 'denied'), 1]
        self.backend.sendto(b'closed SA reply', first)
        self.relay.poll()
        self.backend.sendto(b'active SA reply', second)
        self.relay.poll()
        sent = [(call.args[0][0], RELAY.MARK.unpack(call.args[1][0][2])[0])
                for call in self.ingress.sendmsg.call_args_list]
        self.assertEqual(sent, [(b'closed SA reply', 101), (b'active SA reply', 102)])

    def test_reply_uses_the_same_address_when_peer_and_mark_match(self):
        other = Mock()
        self.relay.forward(self.ingress, b'direct', self.peer, 101)
        self.relay.forward(other, b'via tunnel', self.peer, 101)
        _, direct = self.backend.recvfrom(4096)
        _, tunneled = self.backend.recvfrom(4096)

        self.assertNotEqual(direct, tunneled)
        self.backend.sendto(b'tunnel reply', tunneled)
        self.backend.sendto(b'direct reply', direct)
        self.relay.poll()
        self.assertEqual(self.ingress.sendmsg.call_args.args[0], [b'direct reply'])
        self.assertEqual(other.sendmsg.call_args.args[0], [b'tunnel reply'])

    def test_kernel_supports_receiving_the_udp_packet_mark(self):
        self.listener.setsockopt(socket.SOL_SOCKET, RELAY.SO_RCVMARK, 1)
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sender:
            sender.sendto(b'plain', self.listener.getsockname())
        _, ancillary, flags, _ = self.listener.recvmsg(4096, socket.CMSG_SPACE(RELAY.MARK.size))
        self.assertEqual(RELAY.read_mark(ancillary, flags), 0)
        self.assertIn((socket.SOL_SOCKET, RELAY.SO_MARK, RELAY.MARK.pack(0)), ancillary)


if __name__ == '__main__':
    unittest.main()
