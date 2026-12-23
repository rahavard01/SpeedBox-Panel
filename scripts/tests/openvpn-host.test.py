#!/usr/bin/env python3
import contextlib
import importlib.util
import io
import json
import os
import pathlib
import socket
import tempfile
import unittest
import uuid
from unittest.mock import Mock, patch

source = pathlib.Path(__file__).resolve().parents[1] / 'openvpn' / 'host.py'
spec = importlib.util.spec_from_file_location('openvpn_host', source)
host = importlib.util.module_from_spec(spec)
spec.loader.exec_module(host)


class OpenVpnHostTests(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = pathlib.Path(directory.name)
        self.identity = str(uuid.uuid4())
        self.policy = {'id': 1}
        self.ip = '10.94.1.2'
        self.rows = {}
        self.messages = []
        self.reply = dict(allowed=True, speed_kbps=0, expires=0, generation=1, device_limit=1, ceiling=5000)
        self.command = Mock(return_value=Mock(returncode=0))
        env = dict(common_name=self.identity, ifconfig_pool_remote_ip=self.ip, trusted_ip='192.0.2.1', trusted_port='123')
        for obj in [patch.dict(os.environ, env, clear=True), patch.object(host, 'send', self.send),
                    patch.object(host, 'management', self.management), patch.object(host, 'run', self.command)]:
            obj.start()
            self.addCleanup(obj.stop)
        self.sock = Mock()

    @contextlib.contextmanager
    def management(self, root):
        yield self.rows, self.sock, io.BytesIO(b'SUCCESS: stopped\r\n')

    def send(self, _, batch):
        self.messages.append(batch)
        return {ev['session']: dict(allowed=False, reason='closed') if ev['kind'] == 'close'
                else self.reply for ev in batch}

    def test_only_detached_removal_skips_the_retired_callback(self):
        node = self.root / '1'
        node.mkdir()
        (node / 'vpn-owner').write_text(self.identity)
        (node / 'policy.json').write_text('{}')
        policy = dict(id=1, owner=self.identity, detached=True)
        with patch.object(host, 'ROOT', self.root), patch.object(host, 'UNITS', self.root), \
                patch.object(host, 'drain', side_effect=RuntimeError('offline')) as drain:
            with self.assertRaisesRegex(RuntimeError, 'offline'):
                host.manage(policy, 'stop')
            with self.assertRaisesRegex(RuntimeError, 'offline'):
                host.manage(dict(policy, detached=False), 'remove')
            with self.assertRaisesRegex(RuntimeError, 'another instance'):
                host.manage(dict(policy, owner=str(uuid.uuid4())), 'remove')
            self.assertTrue((node / 'vpn-owner').exists())
            host.manage(policy, 'remove')
            host.manage(policy, 'remove')
            self.assertFalse((node / 'vpn-owner').exists())
            self.assertEqual(2, drain.call_count)

    def client(self, cid=7, up=10, down=20):
        self.rows[self.identity, self.ip] = dict(cid=cid, since=123, up=up, down=down)

    def connect(self):
        host.hook(self.root, self.policy, 'connect')
        self.client()

    def disconnect(self):
        host.hook(self.root, self.policy, 'disconnect')

    def poll(self):
        host.poll(self.root, 'sbov1', self.policy)

    def current(self):
        with host.ledger(self.root) as db:
            return host.current(db, self.identity)

    def queued(self):
        with host.ledger(self.root) as db:
            return [json.loads(r[0]) for r in db.execute("SELECT body FROM grants WHERE phase='close'")]

    def test_admission_with_no_path_finds_tc_in_the_system_directory(self):
        tc = self.root / 'tc'
        tc.write_text('#!/bin/sh\nexit 0\n')
        tc.chmod(0o700)
        self.reply['speed_kbps'] = 1200
        with patch.object(host, 'SYSTEM_PATH', str(self.root)), patch.object(host, 'run', original_run):
            self.connect()
        self.assertEqual('active', self.current()['phase'])
        self.assertFalse(self.queued())

    def test_failed_shaping_queues_close_for_the_admitted_session(self):
        self.reply['speed_kbps'] = 1200
        with patch.object(host, 'limit', side_effect=FileNotFoundError('fixture')):
            with self.assertRaisesRegex(RuntimeError, 'device traffic policy'):
                self.connect()
        self.assertIsNone(self.current())
        self.assertEqual(self.messages[0][0]['session'], self.queued()[0]['sid'])

    def test_disconnect_starts_immediate_reporting_and_keeps_events_for_retry(self):
        self.connect()
        with patch.dict(os.environ, {'bytes_received': '20', 'bytes_sent': '31'}):
            self.disconnect()
        self.command.assert_called_once_with('systemctl', 'start', '--no-block',
                                             'speedbox-openvpn-1-close-report.service', check=False)
        with patch.object(host, 'send', side_effect=TimeoutError):
            host.synchronize(self.root, self.policy, True)
        self.assertEqual(31, self.current()['down'])
        with patch.object(host.time, 'time', return_value=host.time.time() + 7200):
            self.reply['release'] = True
            self.poll()
        self.assertIsNone(self.current())
        self.assertFalse(self.queued())
        self.assertEqual(('close', 20), (self.messages[-1][0]['kind'], self.messages[-1][0]['up']))

    def test_no_shaping_for_unlimited_and_only_delta_for_limited(self):
        self.connect()
        self.poll()
        self.poll()
        self.command.assert_not_called()
        self.reply['speed_kbps'] = 1200
        self.poll()
        self.poll()
        self.assertEqual(3, self.command.call_count)
        self.reply['speed_kbps'] = 0
        self.poll()
        self.poll()
        self.assertEqual(5, self.command.call_count)

    def test_temporary_filter_failure_retried_without_disconnecting_others(self):
        self.connect()
        self.reply['speed_kbps'] = 700
        with patch.object(host, 'limit', side_effect=RuntimeError):
            self.poll()
        self.poll()
        self.assertNotIn('failures', self.current())
        self.sock.sendall.assert_not_called()

    def test_snapshot_racing_first_connection_never_kills_it(self):
        @contextlib.contextmanager
        def new_client(root):
            self.connect()
            yield self.rows, self.sock, None
        with patch.object(host, 'management', new_client):
            self.poll()
        self.poll()
        self.sock.sendall.assert_not_called()
        self.assertEqual(7, self.current()['cid'])

    def test_confirmed_active_session_cannot_be_displaced(self):
        self.connect()
        sid = self.current()['sid']
        with self.assertRaises(PermissionError):
            self.connect()
        self.assertEqual(sid, self.current()['sid'])
        self.assertEqual(1, len(self.messages))

    def test_offline_reconnect_tracks_independent_counters_and_late_disconnect(self):
        self.connect()
        self.poll()
        before = self.current()
        with patch.object(host, 'send', side_effect=TimeoutError), patch.object(
                host.time, 'time', return_value=host.time.time() + 86400):
            self.poll()
            self.disconnect()
            with patch.dict(os.environ, {'trusted_port':'124'}):
                self.connect()
            self.disconnect()  # old peer
            self.client(cid=9, up=1, down=2)
            self.poll()
        after = self.current()
        self.assertNotEqual(before['nonce'], after['nonce'])
        self.assertEqual((11, 22, 9), (after['up'], after['down'], after['cid']))
        self.sock.sendall.assert_not_called()

    def test_outage_or_partial_response_is_not_a_denial(self):
        self.connect()
        for reply in ({}, {'allowed':False}, {'allowed':True}, {'retry':True}):
            self.reply = reply
            self.poll()
        with patch.object(host, 'send', side_effect=TimeoutError):
            self.poll()
        self.sock.sendall.assert_not_called()
        self.assertEqual('active', self.current()['phase'])

    def test_same_peer_and_vip_with_older_connection_timestamp_are_ignored(self):
        with patch.dict(os.environ, {'time_unix':'501'}):
            self.connect()
        self.client(up=4000)
        self.poll()
        self.assertEqual(0, self.current()['up'])
        with patch.dict(os.environ, {'time_unix':'123','bytes_received':'4500'}):
            self.disconnect()
        self.assertEqual('active', self.current()['phase'])
        self.rows[self.identity,self.ip].update(up=20, since=501)
        self.poll()
        self.assertEqual(20, self.current()['up'])

    def test_stale_kill_rechecks_cid_and_start_time(self):
        self.connect()
        def replace_client(_, events):
            self.client(cid=8)
            return {events[0]['session']: {'allowed':False, 'reason':'rotated'}}
        with patch.object(host, 'send', replace_client):
            self.poll()
        self.sock.sendall.assert_not_called()

    def test_denial_targets_only_current_cid_no_cn_kill(self):
        self.connect()
        self.reply = {'allowed':False, 'reason':'banned'}
        self.poll()
        self.sock.sendall.assert_called_once_with(b'client-kill 7\n')
        self.assertEqual('active', self.current()['phase'])
        self.disconnect()
        self.assertIsNone(self.current())
        self.assertEqual(1, len(self.queued()))
        self.assertNotIn(self.identity, (self.root/'events.log').read_text())

    def test_offline_expiry_and_quota_enforced(self):
        self.reply['expires'] = int(host.time.time()) + 300
        self.connect()
        with patch.object(host, 'send', side_effect=TimeoutError), patch.object(
                host.time, 'time', return_value=host.time.time() + 301):
            self.poll()
        self.sock.sendall.assert_called_once_with(b'client-kill 7\n')

    def test_offline_quota_enforced(self):
        self.connect()
        self.client(up=4980)
        with patch.object(host, 'send', side_effect=TimeoutError):
            self.poll()
        self.sock.sendall.assert_called_once_with(b'client-kill 7\n')

    def test_lost_admission_response_reconciled_before_only_own_retry(self):
        with patch.object(host, 'send', side_effect=TimeoutError):
            with self.assertRaises(PermissionError):
                self.connect()
        lost = self.queued()[0]
        with host.ledger(self.root) as db:
            host.save_grant(db, host.grant(str(uuid.uuid4()), str(uuid.uuid4()), 'close'))
        self.connect()
        self.assertEqual(['close','connect'], [ev['kind'] for ev in self.messages[-1]])
        self.assertEqual(lost['sid'], self.messages[-1][0]['session'])
        self.assertEqual(1, len(self.queued()))

    def test_incomplete_management_reads_do_not_close_sessions(self):
        self.connect()
        with patch.object(host, 'management', side_effect=OSError):
            self.poll()
            self.poll()
        self.assertEqual('active', self.current()['phase'])
        self.rows.clear()
        self.poll()
        self.assertEqual('active', self.current()['phase'])
        self.poll()
        self.assertEqual('idle', self.current()['phase'])

    def test_restart_preserves_totals_and_local_authorization(self):
        self.connect()
        self.poll()
        host.reset_listener(self.root)
        with patch.object(host, 'send', side_effect=TimeoutError):
            self.connect()
            self.poll()
        self.assertEqual((20,40), (self.current()['up'], self.current()['down']))

    def test_version_three_status_with_real_socket_pair_and_fragmented_input(self):
        left, right = socket.socketpair()
        with left, right:
            right.sendall(b'>INFO:test\r\nHEADER\tCLIENT_LIST\tCommon Name\r\n')
            right.sendall(f'CLIENT_LIST\t{self.identity}\t192.0.2.1:123\t{self.ip}\t\t120\t130\tdate\t321\tUNDEF\t0\t1\tAES\r\nEND\r\n'.encode())
            sock = Mock(wraps=left)
            sock.connect = Mock()
            with patch.object(socket, 'socket') as factory:
                factory.return_value.__enter__.return_value = sock
                with original_management(self.root) as (rows, _, __):
                    self.assertEqual(dict(cid=0,since=321,up=120,down=130), rows[self.identity,self.ip])
                self.assertEqual(b'status 3\n', right.recv(32))
        with self.assertRaises(ValueError):
            host.status_rows(['HEADER\tCLIENT_LIST'])

    def test_legacy_queue_imported_only_once(self):
        sid = str(uuid.uuid4())
        (self.root/'sessions.json').write_text(json.dumps({'closed':{sid:dict(identity=self.identity, up=33, down=0)}}))
        self.assertEqual(33, self.queued()[0]['up'])
        host.drain(self.root, self.policy)
        self.assertFalse(self.queued())

    def test_100_users_no_steady_state_tc_or_per_client_http(self):
        with host.ledger(self.root) as db:
            for n in range(100):
                item = host.grant(str(uuid.uuid4()), str(uuid.uuid4()), 'active')
                item.update(self.reply, vip=f'10.94.1.{n+2}')
                host.save_grant(db, item)
                self.rows[item['cn'], item['vip']] = dict(cid=n, since=100, up=1, down=1)
        self.poll()
        self.poll()
        self.assertEqual([100,100], list(map(len,self.messages)))
        self.command.assert_not_called()


    def test_idle_reconnect_cannot_override_a_panel_revocation(self):
        self.connect()
        self.disconnect()
        self.reply = {'allowed':False, 'reason':'rotated'}
        with self.assertRaises(PermissionError):
            self.connect()
        self.assertIsNone(self.current())
        self.assertEqual(1, len(self.queued()))

    def test_recover_missing_filters_and_clear_on_vip_reuse(self):
        self.reply['speed_kbps'] = 4000
        self.connect()
        self.command.return_value.stdout = '[]'
        with patch.object(host.time, 'time', return_value=host.time.time()+61):
            self.poll()
        self.assertEqual(8, self.command.call_count)
        self.disconnect()
        self.reply['speed_kbps'] = 0
        with patch.dict(os.environ, {'common_name':str(uuid.uuid4())}):
            host.hook(self.root, self.policy, 'connect')
        self.assertEqual('del', self.command.call_args.args[2])

    def test_unsynced_new_profile_cannot_use_offline_owner_slot(self):
        self.connect()
        with patch.object(host, 'send', side_effect=TimeoutError):
            self.poll()
            with patch.dict(os.environ, {'common_name':str(uuid.uuid4())}):
                with self.assertRaises(PermissionError):
                    host.hook(self.root, self.policy, 'connect')
        self.assertEqual('active', self.current()['phase'])

    def test_management_failure_does_not_allow_unchecked_cid_kill(self):
        self.connect()
        self.poll()
        self.reply = {'allowed':False, 'reason':'quota'}
        with patch.object(host,'management',side_effect=TimeoutError):
            self.poll()
        self.sock.sendall.assert_not_called()
        self.poll()
        self.sock.sendall.assert_called_once_with(b'client-kill 7\n')


    def mobile_request(self, peer='198.51.100.70', port=15430, since=124, vip='10.94.1.3'):
        result = self.root / f'openvpn_ccr_{uuid.uuid4().hex[:16]}.tmp'
        result.touch(mode=0o600)
        env = dict(trusted_ip=peer if ':' not in peer else '', trusted_ip6=peer if ':' in peer else '',
                   trusted_port=str(port), time_unix=str(since), ifconfig_pool_remote_ip=vip,
                   client_connect_deferred_file=str(result))
        with patch.dict(os.environ, env):
            host.hook(self.root, self.policy, 'connect')
        self.assertEqual('2', result.read_text())
        return result

    def snapshot(self, old=True, pending='198.51.100.70:15430', since=124, cid=8,
                 original='192.0.2.1:123', up=20, down=30):
        lines = ['HEADER\tCLIENT_LIST\tCommon Name']
        if old:
            lines.append(f'CLIENT_LIST\t{self.identity}\t{original}\t{self.ip}\t\t{up}\t{down}\tdate\t123\tUNDEF\t7\t1\tAES')
        if pending:
            lines.append(f'CLIENT_LIST\t{self.identity}\t{pending}\t\t\t12\t20\tdate\t{since}\tUNDEF\t{cid}\t1\tAES')
        self.rows = host.status_rows(lines + ['END'])

    def test_mobile_arrives_before_wifi_disconnect_waits_then_accounts_once(self):
        self.connect()
        self.poll()
        before = self.current()
        result = self.mobile_request()
        self.snapshot()
        self.poll()
        self.assertEqual('2', result.read_text())
        self.assertEqual(before['sid'], self.current()['sid'])
        with patch.dict(os.environ, {'bytes_received':'25','bytes_sent':'45'}):
            self.disconnect()
        self.snapshot(old=False)
        self.poll()
        self.assertEqual('1', result.read_text())
        after = self.current()
        self.assertEqual((8, '10.94.1.3', 25, 45), (after['cid'], after['vip'], after['up'], after['down']))
        self.assertNotEqual(before['nonce'], after['nonce'])
        self.disconnect()  # delayed event for wifi
        self.rows = {(self.identity, '10.94.1.3'): dict(cid=8, since=124, up=5, down=10)}
        self.poll()
        self.poll()
        self.assertEqual((30,55), (self.current()['up'],self.current()['down']))
        self.sock.sendall.assert_not_called()

    def test_live_first_device_is_never_evicted_or_billed_for_waiting_client(self):
        self.connect()
        self.poll()
        before = self.current()
        result = self.mobile_request()
        self.snapshot()
        self.poll()
        self.assertEqual(20, self.current()['up'])
        with patch.object(host.time, 'monotonic', return_value=host.time.monotonic()+44):
            self.poll()
        self.assertEqual('0', result.read_text())
        self.assertEqual(before['nonce'], self.current()['nonce'])
        self.assertEqual(['connect','usage','usage','usage'], [m[0]['kind'] for m in self.messages])
        self.sock.sendall.assert_not_called()

    def test_phone_call_short_interruption_same_tunnel_stays_connected(self):
        self.connect()
        self.snapshot(pending=None)
        self.poll()
        before = self.current()
        with patch.object(host.time, 'time', return_value=host.time.time()+10):
            self.poll()
        self.snapshot(pending=None, up=60, down=90)
        self.poll()
        self.assertEqual(before['nonce'], self.current()['nonce'])
        self.assertEqual(90,self.current()['down'])
        self.sock.sendall.assert_not_called()

    def test_phone_call_long_outage_and_missing_disconnect_on_same_address(self):
        self.connect()
        self.poll()
        result = self.mobile_request(peer='192.0.2.1', port=123)
        self.snapshot(old=False, pending='192.0.2.1:123')
        self.poll()
        self.assertEqual('2', result.read_text())
        self.poll()
        self.assertEqual('1', result.read_text())
        self.assertEqual(8, self.current()['cid'])
        self.assertEqual(10, self.current()['base_up'])

    def test_sim_change_ipv6_without_port_and_offline_panel(self):
        self.connect()
        self.poll()
        result = self.mobile_request(peer='2001:db8::1')
        self.snapshot(pending='2001:db8::1')
        with patch.object(host, 'send', side_effect=TimeoutError):
            self.poll()
            self.disconnect()
            self.snapshot(old=False, pending='2001:db8::1')
            self.poll()
        self.assertEqual('1',result.read_text())
        self.assertEqual(8, self.current()['cid'])

    def test_second_network_change_after_cancel_does_not_consume_first_request(self):
        self.connect()
        first = self.mobile_request()
        second = self.mobile_request(peer='203.0.113.5', port=213, since=125, vip='10.94.1.4')
        self.disconnect()
        self.snapshot(old=False, pending='203.0.113.5:213', cid=9, since=125)
        self.poll()
        self.assertEqual(('0','1'),(first.read_text(),second.read_text()))
        self.assertEqual('10.94.1.4', self.current()['vip'])

    def test_udp_float_on_sim_change_preserves_final_counters(self):
        self.connect()
        self.snapshot(original='203.0.113.5:213', pending=None)
        self.poll()
        with patch.dict(os.environ, dict(trusted_ip='203.0.113.5',trusted_port='213',
                                         time_unix='123',bytes_received='25',bytes_sent='45')):
            self.disconnect()
        self.assertEqual('idle',self.current()['phase'])
        self.assertEqual(45,self.current()['down'])

    def test_other_exit_must_release_before_handoff(self):
        allowed = self.reply
        self.reply = {'allowed':False, 'reason':'duplicate'}
        result = self.mobile_request()
        self.snapshot(old=False)
        self.poll()
        self.assertIsNone(self.current())
        self.assertEqual('2',result.read_text())
        self.reply = allowed
        self.poll()
        self.assertEqual('1',result.read_text())
        self.assertEqual(8, self.current()['cid'])

    def test_handoff_respects_ban_after_old_client_disconnect(self):
        self.connect()
        result = self.mobile_request()
        self.disconnect()
        self.snapshot(old=False)
        self.reply = {'allowed':False, 'reason':'banned'}
        self.poll()
        self.assertEqual('0', result.read_text())
        self.assertIsNone(self.current())

    def test_vanished_candidate_or_replaced_cid_never_approved(self):
        self.connect()
        result = self.mobile_request()
        self.snapshot()
        self.poll()
        self.disconnect()
        self.snapshot(old=False, cid=9)
        self.poll()
        self.assertEqual('0', result.read_text())
        self.assertEqual('idle', self.current()['phase'])

    def test_replaced_result_file_cannot_be_written_by_poller(self):
        self.connect()
        result = self.mobile_request()
        other = self.root / 'other'
        other.write_text('2')
        result.unlink()
        result.symlink_to(other)
        self.disconnect()
        self.snapshot(old=False)
        self.poll()
        self.assertEqual('2', other.read_text())
        self.assertEqual('idle', self.current()['phase'])

    def test_missing_status_cannot_authorize_or_drop_waiting_user(self):
        self.connect()
        result = self.mobile_request()
        with patch.object(host, 'management', side_effect=OSError):
            self.poll()
        self.assertEqual('2', result.read_text())
        self.disconnect()
        self.snapshot(old=False)
        self.poll()
        self.assertEqual('1', result.read_text())

    def token_connect(self):
        os.environ.update(session_state='Initial', session_id='a+b/012345678901', time_unix='123')
        self.connect()
        os.environ['session_state'] = 'AuthenticatedEmptyUser'

    def test_returning_session_retires_only_old_cid_and_waits_for_confirmed_close(self):
        self.token_connect()
        before = self.current()
        result = self.mobile_request()
        self.command.assert_called_once_with('systemctl', 'start', '--no-block',
                                             'speedbox-openvpn-1-handoff.service', check=False)
        self.snapshot()
        host.begin_handoffs(self.root)
        host.begin_handoffs(self.root)
        self.sock.sendall.assert_called_once_with(b'client-kill 7\n')
        self.assertEqual('2', result.read_text())
        self.assertEqual(1, len(self.messages))
        self.assertEqual(before['nonce'], self.current()['nonce'])
        with patch.dict(os.environ, bytes_received='67', bytes_sent='45'):
            self.disconnect()
        self.snapshot(old=False)
        host.report_closes(self.root, self.policy)
        self.assertEqual('1', result.read_text())
        after = self.current()
        self.assertEqual((8,67,45), (after['cid'], after['base_up'], after['base_down']))
        self.assertEqual(before['sid'], after['sid'])
        self.assertEqual(before['session_tag'], after['session_tag'])
        self.assertNotEqual(before['nonce'], after['nonce'])
        self.assertEqual(2, len(self.messages))
        self.assertNotIn(os.environ['session_id'], str(self.messages) + (self.root/'events.log').read_text())
        self.assertNotIn(before['session_tag'], str(self.messages))

    def test_another_session_same_certificate_or_missing_proof_cannot_retire_a_client(self):
        for state, tag in [('Initial','a+b/012345678901'), ('Authenticated','0123456789012345'),
                           ('Invalid','a+b/012345678901'), ('Expired','a+b/012345678901'), ('Authenticated','')]:
            with self.subTest(state=state), tempfile.TemporaryDirectory() as tmp:
                self.root = pathlib.Path(tmp)
                self.token_connect()
                with patch.dict(os.environ, session_state=state, session_id=tag):
                    result = self.mobile_request()
                self.snapshot()
                host.begin_handoffs(self.root)
                self.poll()
                self.assertEqual('2', result.read_text())
                self.sock.sendall.assert_not_called()
                self.command.assert_not_called()

    def test_pending_copy_cannot_win_tcp_close_before_token_returns(self):
        self.token_connect()
        with patch.dict(os.environ, session_state='Initial', session_id='bbbbbbbbbbbbbbbb'):
            result = self.mobile_request()
        self.disconnect()
        self.snapshot(old=False)
        host.report_closes(self.root, self.policy)
        self.poll()
        self.assertEqual('2', result.read_text())
        with patch.dict(os.environ, time_unix='125', trusted_port='9001'):
            host.hook(self.root,self.policy,'connect')
        self.assertEqual(125, self.current()['since'])
        self.sock.sendall.assert_not_called()

    def test_legacy_client_falls_back_after_brief_tcp_preference(self):
        self.token_connect()
        with patch.dict(os.environ, session_state='Initial', session_id='bbbbbbbbbbbbbbbb'):
            result = self.mobile_request()
        self.disconnect()
        self.snapshot(old=False)
        with patch.object(host.time, 'time', return_value=host.time.time()+4):
            self.poll()
        self.assertEqual('1', result.read_text())
        self.sock.sendall.assert_not_called()

    def test_stale_snapshot_of_earlier_copy_cannot_claim_a_verified_handoff(self):
        self.token_connect()
        with patch.dict(os.environ, session_state='Initial', session_id='bbbbbbbbbbbbbbbb'):
            copy = self.mobile_request()
        self.snapshot()
        rows, pending = host.observe(self.root)
        other = self.mobile_request(peer='203.0.113.5', port=213, since=125, vip='10.94.1.4')
        self.rows.pending[self.identity, 125, host.status_peer('203.0.113.5:213')] = 9
        host.begin_handoffs(self.root)
        self.disconnect()
        del rows[self.identity,self.ip]
        host.complete_handoffs(self.root, self.policy, rows, pending, host.time.monotonic()+10)
        self.assertEqual('2', copy.read_text())
        host.report_closes(self.root, self.policy)
        self.assertEqual(('2','1',9), (copy.read_text(),other.read_text(),self.current()['cid']))

    def test_stale_cid_nonce_or_missing_pending_file_blocks_retirement(self):
        self.token_connect()
        self.poll()
        result = self.mobile_request()
        self.snapshot()
        self.rows[self.identity,self.ip]['cid'] = 999
        host.begin_handoffs(self.root)
        self.snapshot(pending=None)
        host.begin_handoffs(self.root)
        self.snapshot()
        original = self.current()
        with host.ledger(self.root) as db:
            host.save_grant(db, dict(original, nonce='changed'))
        host.begin_handoffs(self.root)
        with host.ledger(self.root) as db:
            host.save_grant(db, original)
        result.unlink()
        host.begin_handoffs(self.root)
        self.sock.sendall.assert_not_called()

    def test_offline_verified_handoff_keeps_existing_grant_without_callback(self):
        self.token_connect()
        result = self.mobile_request()
        with host.ledger(self.root) as db:
            db.execute("INSERT INTO meta VALUES ('retry',?)", (int(host.time.time())+30,))
        self.snapshot()
        host.begin_handoffs(self.root)
        self.disconnect()
        self.command.assert_called_with('systemctl', 'start', '--no-block',
                                        'speedbox-openvpn-1-close-report.service', check=False)
        self.snapshot(old=False)
        host.report_closes(self.root, self.policy)
        self.assertEqual('1',result.read_text())
        self.assertEqual(1,len(self.messages))

    def test_handoff_worker_collision_and_socket_failure_use_normal_poll(self):
        self.token_connect()
        result = self.mobile_request()
        self.snapshot()
        with host.handoff_lock(self.root):
            host.begin_handoffs(self.root)
        with patch.object(host, 'management', side_effect=OSError):
            host.begin_handoffs(self.root)
        self.sock.sendall.assert_not_called()
        self.poll()
        self.sock.sendall.assert_called_once_with(b'client-kill 7\n')
        self.assertEqual('2',result.read_text())
        self.disconnect()
        self.snapshot(old=False)
        self.reply = {'allowed':False, 'reason':'banned'}
        host.report_closes(self.root,self.policy)
        self.assertEqual('0',result.read_text())
        self.assertIsNone(self.current())

    def test_no_extra_management_or_callback_on_ordinary_close(self):
        self.connect()
        self.disconnect()
        with patch.object(host,'management') as management:
            host.report_closes(self.root,self.policy)
            management.assert_not_called()
        self.assertEqual(['connect','idle'], [m[0]['kind'] for m in self.messages])

    def fill(self, size, phase='active'):
        with host.ledger(self.root) as db:
            for i in range(size):
                item = host.grant(str(uuid.uuid4()), str(uuid.uuid4()), phase)
                vip = str(host.ipaddress.IPv4Address('10.94.0.2') + i)
                item.update(self.reply, vip=vip)
                host.save_grant(db, item)
                if phase == 'active':
                    self.rows[item['cn'], vip] = dict(cid=i, since=100, up=1, down=2)

    def test_full_listener_reports_every_device_plus_queued_events(self):
        self.policy['network'] = '10.94.0.0/20'
        self.fill(4000)
        self.fill(70, 'close')
        self.fill(40, 'idle')
        self.poll()
        events = [ev for batch in self.messages for ev in batch]
        self.assertTrue(all(len(batch) <= 300 for batch in self.messages))
        self.assertEqual(4110, len({ev['session'] for ev in events}))
        self.assertEqual(4000, sum(ev['kind'] == 'usage' and ev['up'] == 1 and ev['down'] == 2 for ev in events))
        self.assertEqual({'usage','close','idle'}, {ev['kind'] for ev in self.messages[0]})
        self.assertFalse(self.queued())
        self.command.assert_not_called()

    def test_lost_second_request_preserves_queue_and_advances_past_acknowledged_clients(self):
        self.fill(700)
        self.fill(120, 'close')
        def interrupt(policy, events):
            if self.messages:
                raise TimeoutError()
            return self.send(policy, events)
        with patch.object(host, 'send', interrupt):
            host.synchronize(self.root, self.policy)
        previous = {ev['session'] for ev in self.messages[0] if ev['kind'] == 'usage'}
        self.assertEqual(20, len(self.queued()))
        host.synchronize(self.root, self.policy)
        self.assertEqual(1, len(self.messages))
        with patch.object(host.time, 'time', return_value=host.time.time()+60):
            host.synchronize(self.root, self.policy)
        self.assertFalse(previous.intersection(ev['session'] for ev in self.messages[1]))
        self.assertEqual(700, len({ev['session'] for batch in self.messages[1:] for ev in batch if ev['kind']=='usage'}))
        self.assertFalse(self.queued())

    def test_drain_settles_more_than_the_old_queue_limit(self):
        self.fill(4000, 'close')
        host.drain(self.root, self.policy)
        self.assertFalse(self.queued())
        self.assertEqual([300]*13 + [100], list(map(len, self.messages)))

    def test_full_management_snapshot_and_truncation(self):
        lines = ['HEADER\tCLIENT_LIST\tCommon Name']
        for i in range(4000):
            vip = host.ipaddress.IPv4Address('10.94.0.2') + i
            lines.append(f'CLIENT_LIST\t{uuid.uuid4()}\t192.0.2.1:123\t{vip}\t\t1\t2\tdate\t321\tUNDEF\t{i}')
        lines += ['ROUTING_TABLE\tfixture'] * 4000
        with patch.object(socket, 'socket') as factory:
            sock = factory.return_value.__enter__.return_value
            raw = ('\n'.join(lines)+'\n').encode()
            sock.makefile.return_value = io.BytesIO(raw+b'END\n')
            with original_management(self.root) as (rows, _, __):
                self.assertEqual(4000, len(rows))
            sock.makefile.return_value = io.BytesIO(raw)
            with self.assertRaises(ValueError), original_management(self.root):
                pass

    def test_flower_handles_and_audit_are_unique_across_the_subnet(self):
        ips = [str(host.ipaddress.IPv4Address('10.94.0.2')+i) for i in range(4092)]
        self.assertEqual(4092, len({host.filter_id(vip, True) for vip in ips}))
        a, b = ips[0], ips[256]
        for ip in (a,b):
            host.limit('sbov1', ip, 5000, True)
        calls = [c.args for c in self.command.call_args_list if c.args[1] == 'filter']
        self.assertEqual(['0x3','0x3','0x103','0x103'], [c[c.index('handle')+1] for c in calls])
        host.limit('sbov1', a, 0, True)
        self.assertEqual(('handle','0x3','flower'), self.command.call_args.args[-3:])
        with host.ledger(self.root) as db:
            db.executemany('INSERT INTO filters VALUES (?,5000)', [(a,),(b,)])
        self.command.return_value.stdout = json.dumps([dict(kind='flower',pref=1000,options={'handle':'0x103'})])
        host.audit_filters(self.root, 'sbov1', True)
        with host.ledger(self.root) as db:
            self.assertEqual({a:-1,b:5000},dict(db.execute('SELECT * FROM filters')))

    def test_route_overlap_is_rejected_before_install(self):
        self.command.side_effect = [Mock(stdout='[]'),Mock(stdout='[{"dev":"eth1","dst":"10.94.2.0/24"}]')]
        with self.assertRaisesRegex(RuntimeError, 'route'):
            host.check_network(host.client_network('10.94.0.0/20'), 'sbov1')
        for network in ('10.94.0.0/16','10.94.1.0/20','8.8.0.0/20','127.0.0.0/20'):
            with self.assertRaises(ValueError):
                host.client_network(network)

    def test_install_direct_udp_and_tunneled_tcp_hooks_are_isolated_and_idempotent(self):
        for proto, link in [('udp', None), ('tcp', '10.252.2.0/30')]:
            root = self.root / proto
            units = root / 'units'
            node = root / '1'
            units.mkdir(parents=True)
            node.mkdir()
            policy = dict(id=1, port=1194, network='10.94.0.0/20' if link else '10.94.1.0/24', protocol=proto, link_network=link,
                          token='fixture', callback='https://example.test/runtime', dns=['1.1.1.1'],
                          owner=str(uuid.uuid4()), key='key', cert='cert', ca='ca', tls_key='tls', session_key='fixture-session-key')
            (node / 'vpn-owner').write_text(policy['owner'])
            (node / 'server.conf').write_text('client-connect /opt/speedbox-openvpn/host.py')
            (units / 'speedbox-openvpn-1.service').touch()
            self.command.reset_mock()
            self.command.return_value.stdout = 'OpenVPN 2.6.14'
            with (patch.object(host, 'ROOT', root), patch.object(host, 'UNITS', units),
                  patch.object(host, 'install_packages'), patch.object(host, 'routing'),
                  patch.object(host, 'check_network'), patch.object(pathlib.Path, 'is_socket', return_value=True)):
                host.manage(policy, 'install')
                self.assertIn(('systemctl','stop','speedbox-openvpn-1.service'),
                              [c.args for c in self.command.call_args_list])
                conf = (node/'server.conf').read_text()
                self.assertIn('/opt/speedbox-openvpn/runtime-v2/host.py connect 1', conf)
                self.assertEqual(bool(link), 'max-clients 4000' in conf)
                self.assertIn('255.255.240.0' if link else '255.255.255.0', conf)
                self.assertIn('keepalive 5 15', conf)
                self.assertIn('verify-client-cert require', conf)
                self.assertIn('auth-gen-token 0 3600 external-auth', conf)
                self.assertIn('auth-user-pass-optional', conf)
                self.assertIn('auth-token-user c3BlZWRib3g=', conf)
                self.assertEqual(0o600, (node/'session.key').stat().st_mode & 0o777)
                self.assertNotIn('fixture-session-key', (node/'policy.json').read_text())
                self.assertIn('handoff 1', (units/'speedbox-openvpn-1-handoff.service').read_text())
                self.assertIn('OnUnitInactiveSec=5s', (units/'speedbox-openvpn-1-poll.timer').read_text())
                self.assertEqual(bool(link), 'local 10.252.2.2' in conf)
                self.assertEqual(proto == 'udp', 'explicit-exit-notify' in conf)
                self.assertEqual(proto == 'tcp', 'proto tcp-server' in conf)
                self.command.reset_mock()
                host.manage(policy, 'install')
                self.assertFalse(any(c.args[1] in ('restart','stop') for c in self.command.call_args_list))


original_run = host.run
original_management = host.management
if __name__ == '__main__':
    unittest.main()
