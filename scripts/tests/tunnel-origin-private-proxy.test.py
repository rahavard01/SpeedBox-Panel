#!/usr/bin/env python3
import asyncio
import importlib.util
import ipaddress
import json
from pathlib import Path
import socket
import struct
from types import SimpleNamespace
import unittest
from unittest.mock import patch

SPEC = importlib.util.spec_from_file_location(
    'origin_host', Path(__file__).resolve().parents[1] / 'tunnel-origin/host.py')
HOST = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(HOST)


def header(source, target):
    src = ipaddress.ip_address(source)
    return (HOST.PROXY_SIGNATURE + struct.pack('!BBH', 0x21, 0x11 if src.version == 4 else 0x21,
                                               2 * len(src.packed) + 4)
            + src.packed * 2 + struct.pack('!HH', 42101, target))


def plan(target=32080):
    return dict(version=2, side='foreign', port=33099, secret='a'*64, mode='proxy-v2',
                tcp=True, udp=False, entries=[dict(public_port=32081, target_port=target)])


class PrivateProxy(unittest.IsolatedAsyncioTestCase):
    async def test_auth_health_and_report_original_source(self):
        registrations = []
        released = asyncio.Event()

        async def broker(reader, writer):
            registrations.append(json.loads(await reader.readline()))
            writer.write(b'OK\n')
            await writer.drain()
            await reader.read()
            released.set()
            writer.close()

        async def target(reader, writer):
            writer.write(await reader.readexactly(4))
            await writer.drain()
            writer.close()

        broker_server = await asyncio.start_server(broker, '127.0.0.1', 0)
        target_server = await asyncio.start_server(target, '127.0.0.1', 0)
        current = plan(target_server.sockets[0].getsockname()[1])
        class Gate:
            enabled = True
            def exists(self):
                return self.enabled
        pending = Gate()
        async def dial_broker(_):
            return await asyncio.open_connection('127.0.0.1', broker_server.sockets[0].getsockname()[1])

        with patch.object(HOST.asyncio, 'open_unix_connection', new=dial_broker):
            relay = await asyncio.start_server(
                lambda r, w: HOST.proxy_relay(r, w, current, pending), '127.0.0.1', 0)
            address = relay.sockets[0].getsockname()
            async with broker_server, target_server, relay:
                async def request(data, expected):
                    reader, writer = await asyncio.open_connection(*address)
                    try:
                        writer.write(data)
                        await writer.drain()
                        answer = await asyncio.wait_for(reader.read(32), 1)
                        self.assertEqual(answer, expected)
                    finally:
                        writer.close()
                        await writer.wait_closed()

                nonce = b'x' * 32
                await request(header('127.0.0.1', current['port']) + nonce,
                              HOST.proxy_probe_mac(current, nonce))
                await request(header('198.18.11.2', 32081) + b'ping', b'')
                self.assertEqual(registrations, [])
                pending.enabled = False
                await request(header('127.0.0.1', 32081) + b'ping', b'')
                await request(header('198.18.11.2', 32082) + b'ping', b'')
                self.assertEqual(registrations, [])
                await request(header('198.18.11.2', 32081) + b'ping', b'ping')
                self.assertEqual(registrations[0]['original_ip'], '198.18.11.2')
                self.assertEqual(registrations[0]['target_port'], current['entries'][0]['target_port'])
                await asyncio.wait_for(released.wait(), 1)

    async def test_reject_non_tcp_and_parse_ipv6(self):
        reader = asyncio.StreamReader()
        reader.feed_data(header('2001:db8::1', 4500))
        self.assertEqual(await HOST.proxy_header(reader), (ipaddress.ip_address('2001:db8::1'), 4500))
        reader = asyncio.StreamReader()
        reader.feed_data(HOST.PROXY_SIGNATURE + bytes([0x21, 0x12, 0, 12]) + bytes(12))
        with self.assertRaises(ValueError):
            await HOST.proxy_header(reader)

    def test_rewrite_only_tcp_ingress_and_keep_existing_origin(self):
        request = dict(action='apply', kind='reverse', ports='32081=32080', udp=False)
        chosen = {**plan(), 'side':'iran'}
        result = HOST.transform('backpack', request, chosen)
        self.assertTrue(result['native_proxy'])
        self.assertEqual(result['ports'], '32081=33099,127.0.0.1:33099=127.0.0.1:33099')
        self.assertEqual(HOST.transform('backpack', request, plan())['ports'], request['ports'])
        self.assertEqual(HOST.transform('backpack', request, {**chosen, 'mode':'origin'})['ports'], '33099=33099')

    def test_receiver_requires_loopback_and_a_privileged_local_sender(self):
        with patch.object(HOST, 'command') as nft:
            HOST.protect_proxy_listener('sb-'+'a'*32, 33099)
        args, kwargs = nft.call_args
        self.assertEqual(args[0], ['nft', '-f', '-'])
        self.assertIn('iifname != "lo" ip daddr 127.0.0.1 tcp dport 33099 drop', kwargs['data'])
        self.assertIn('ip daddr 127.0.0.1 tcp dport 33099 meta skuid != 0 reject', kwargs['data'])

    def test_public_gost_peer_guard_accepts_ipv4_and_ipv6(self):
        identifier='sb-'+'a'*32
        for family, local, peer in (('ip','192.0.2.2','192.0.2.1'),('ip6','2001:db8::2','2001:db8::1')):
            with patch.object(HOST,'unprotect_carrier'), patch.object(HOST,'command') as nft:
                HOST.protect_peer(identifier,local,peer,33099)
            self.assertEqual(nft.call_count,2)
            rules=nft.call_args.kwargs['data']
            self.assertIn(f'{family} daddr {local} tcp dport 33099 {family} saddr != {peer} drop',rules)

    def test_staging_keeps_the_probe_port_open_and_expires_public_gate(self):
        identifier='sb-'+'a'*32
        with patch.object(HOST.shutil,'which',return_value='/usr/sbin/nft'), \
                patch.object(HOST,'proxy_stage_remove'), patch.object(HOST,'command') as nft:
            HOST.proxy_stage_ingress(identifier,{**plan(),'side':'iran','staged':True})
        self.assertEqual(nft.call_count,2)
        rules=nft.call_args.kwargs['data']
        self.assertIn('32081 timeout 3m',rules)
        self.assertIn('chain owner_' + 'a'*32,rules)
        self.assertNotIn('33099',rules)
        self.assertIn('iifname != "lo" tcp dport @staged_ports',rules)

    def test_removes_legacy_staging_table_without_a_serialized_comment(self):
        identifier = 'sb-'+'a'*32
        table = HOST.proxy_stage_table(identifier)
        skeleton = f'table inet {table} {{\n' + '''
            set staged_ports {
                type inet_service
                flags timeout
                ELEMENTS
            }
            chain gate {
                type filter hook input priority filter - 6; policy accept;
                iifname != "lo" tcp dport @staged_ports reject with tcp reset
            }
        }'''
        json_listing = json.dumps({'nftables': [{'table': {'family':'inet', 'name':table}}]})
        with patch.object(HOST.shutil,'which',return_value='/usr/sbin/nft'), patch.object(HOST,'command') as nft:
            for elements in ('', 'elements = { 7335 timeout 3m expires 15s2ms }'):
                nft.side_effect = [SimpleNamespace(returncode=0,stdout=json_listing),
                                   SimpleNamespace(stdout=skeleton.replace('ELEMENTS', elements)), None]
                HOST.proxy_stage_remove(identifier)
                nft.assert_called_with(['nft','delete','table','inet',table])
            nft.side_effect = [SimpleNamespace(returncode=0,stdout=json_listing),
                               SimpleNamespace(stdout=skeleton.replace('ELEMENTS','').replace('priority filter - 6','priority 0'))]
            with self.assertRaisesRegex(RuntimeError,'unmanaged PROXY staging table'):
                HOST.proxy_stage_remove(identifier)

    def test_recognizes_the_owner_chain_without_a_table_comment(self):
        identifier = 'sb-'+'a'*32
        table = HOST.proxy_stage_table(identifier)
        rows = [{'chain': {'family':'inet', 'table':table, 'name':'owner_'+'a'*32}}]
        self.assertTrue(HOST.owns_proxy_stage(rows,identifier,table))
        self.assertFalse(HOST.owns_proxy_stage(rows,'sb-'+'b'*32,table))

    def test_probe_reports_whether_local_connect_or_foreign_reply_timed_out(self):
        with patch.object(HOST.socket,'create_connection',side_effect=TimeoutError('timed out')):
            with self.assertRaisesRegex(RuntimeError,'connect to local carrier'):
                HOST.check_proxy_probe(plan(),1)
        with patch.object(HOST.socket,'create_connection') as connection:
            conn=connection.return_value.__enter__.return_value
            conn.makefile.return_value.__enter__.return_value.read.side_effect=TimeoutError('timed out')
            with self.assertRaisesRegex(RuntimeError,'receive reply from foreign receiver'):
                HOST.check_proxy_probe(plan(),1)

    def test_routing_redirects_only_owned_ports_and_marks_only_the_return_direction(self):
        identifier = 'sb-'+'a'*32
        route = dict(interface='sbp'+'a'*11, iran='10.203.4.1', foreign='10.203.4.2',
                     table=100256, mark=0xB0000100)
        settings = {**plan(), 'mode':'routed', 'routed':route, 'udp':True}
        HOST.validate(settings)
        iran = HOST.routed_rules(identifier, {**settings, 'side':'iran'}, route['interface'])
        foreign = HOST.routed_rules(identifier, settings, route['interface'])
        self.assertIn('fib daddr type local tcp dport 32081 dnat to 10.203.4.2:32080', iran)
        self.assertIn('fib daddr type local udp dport 32081 dnat to 10.203.4.2:32080', iran)
        self.assertNotIn('snat', iran)
        self.assertNotIn('33099', iran)
        self.assertIn('tcp dport { 32080, 33099 } drop', foreign)
        self.assertIn(f'ct direction reply ct mark {route["mark"]} meta mark set {route["mark"]}', foreign)


if __name__ == '__main__':
    unittest.main()
