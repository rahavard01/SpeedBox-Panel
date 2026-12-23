import contextlib
import hashlib
import importlib.util
import io
import json
import os
import socket
import subprocess
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

SOURCE = Path(__file__).resolve().parents[1] / 'outline' / 'host.py'
SPEC = importlib.util.spec_from_file_location('speedbox_outline', SOURCE)
HOST = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(HOST)


class OutlineHost(unittest.TestCase):
    def test_large_metrics_are_read_line_by_line_and_exactly_once(self):
        class Stream(io.BytesIO):
            def read(self, *_):
                raise AssertionError('unbounded response read')

        key = 'b' * 32
        data = (b'shadowsocks_keys 1\n' + (b'# ' + b'x' * 1024 + b'\n') * 8192
                + f'shadowsocks_data_bytes{{access_key="{key}",dir="c>p"}} 123\n'.encode())
        self.assertGreater(len(data), 8 * 1024 * 1024)
        stream = Stream(data)
        stream.headers = {'Content-Length': str(len(data))}
        with patch.object(HOST.urllib.request, 'build_opener') as opener:
            opener.return_value.open.return_value = stream
            metrics = HOST.fetch_metrics(1234)
        self.assertEqual(metrics[key], {'up':123,'down':0})
        ledger = HOST.snapshot(metrics, 'one', {}, 100)
        HOST.snapshot(metrics, 'one', ledger, 200)
        self.assertEqual(ledger[key]['up'], 123)
        self.assertEqual(ledger[key]['seen'], 100)

    def test_invalid_or_truncated_stream_never_updates_ledger(self):
        valid = b'shadowsocks_keys 1\n'
        with tempfile.TemporaryDirectory() as folder, patch.object(HOST, 'run') as command, \
                patch.object(HOST, 'write_json') as write, patch.object(HOST.urllib.request, 'build_opener') as opener:
            command.return_value.stdout = 'f' * 32
            for raw, size in [(valid, len(valid)+50), (valid, HOST.METRICS_LIMIT+1),
                              (valid+b'# partial', None), (valid+b'x'*(HOST.LINE_LIMIT+1)+b'\n', None),
                              (valid+b'shadowsocks_data_bytes{broken\n', None),
                              (valid+b'speedbox_activity{broken\n', None), (valid*2, None), (b'', None)]:
                stream = io.BytesIO(raw)
                stream.headers = {} if size is None else {'Content-Length':str(size)}
                opener.return_value.open.return_value = stream
                ledger = {}
                with self.assertRaises(ValueError):
                    HOST.sample(Path(folder), 'unit', {'metrics_port':1234}, ledger)
                self.assertFalse(ledger)
            with patch.object(HOST, 'METRICS_LIMIT', len(valid)):
                opener.return_value.open.return_value = io.BytesIO(valid+b'# extra\n')
                with self.assertRaises(ValueError):
                    HOST.fetch_metrics(1234)
            write.assert_not_called()

    def test_socket_soft_limit_is_local_and_never_lowers_an_existing_limit(self):
        for limits, expected in [((1024, 524288), (131072, 524288)), ((1024, 16384), (16384, 16384)),
                                 ((1024, -1), (131072,-1)), ((262144, 524288), None), ((-1,-1), None)]:
            with patch.object(HOST.resource, 'getrlimit', return_value=limits), patch.object(HOST.resource, 'setrlimit') as setlimit:
                HOST.prepare_socket_limit()
                if expected:
                    setlimit.assert_called_once_with(HOST.resource.RLIMIT_NOFILE, expected)
                else:
                    setlimit.assert_not_called()

    def test_retirement_requires_a_matching_engine_digest_and_completed_reload(self):
        owner, old, live = 'c'*32, 'a'*32, 'b'*32
        with tempfile.TemporaryDirectory() as folder, patch.object(HOST, 'unit_status', return_value=True), \
                patch.object(HOST, 'sample') as sample:
            path = Path(folder)
            cfg = json.dumps(HOST.listen_config(8388, [{'id':live, 'secret':'d'*48}])).encode()
            (path / 'listener.json').write_bytes(cfg)
            (path / 'policy.json').write_text(json.dumps({'keys':[], 'accounts':{}, 'policy_version':2}))
            (path / 'ledger.json').write_text(json.dumps({key:{'up':12,'down':5,'seen':1} for key in (old, live)}))
            def report():
                with patch.object(HOST, 'locked', return_value=contextlib.nullcontext((path, 'unit'))):
                    result = HOST.process({'action':'report','policy':{'owner':owner, 'retired':[old, live, 'f'*32]}})
                    if result['metrics'][old].get('detached'):
                        self.assertEqual(result['absent'], ['f'*32])
                    else:
                        self.assertNotIn('absent', result)
                    return result['metrics']
            sample.return_value.digest = '0'*64
            self.assertNotIn('detached', report()[old])
            sample.return_value.digest = hashlib.sha256(cfg).hexdigest()
            (path / 'reload-pending').touch()
            self.assertNotIn('detached', report()[old])
            (path / 'reload-pending').unlink()
            self.assertTrue(report()[old]['detached'])
            self.assertNotIn('detached', report()[live])

    def test_metrics_and_shared_quota(self):
        a, b = 'a' * 32, 'b' * 32
        metric = 'shadowsocks_data_bytes{access_key="%s",dir="%s",proto="%s"} %s'
        totals = HOST.parse_metrics('\n'.join([
            metric % (a, 'c>p', 'tcp', 50), metric % (a, 'c>p', 'udp', 20),
            metric % (a, 'p>t', 'tcp', 50), metric % (b, 'c<p', 'udp', 10),
        ]))
        self.assertEqual(totals, {a: {'up': 70, 'down': 0}, b: {'up': 0, 'down': 10}})
        ledger = HOST.snapshot(totals, 'first', {}, 50)
        HOST.snapshot(totals, 'first', ledger, 51)
        self.assertEqual(ledger[a]['up'], 70)
        self.assertEqual(ledger[a]['seen'], 50)
        HOST.snapshot({a: {'up': 20, 'down': 0}}, 'second', ledger, 52)
        keys = [{'id': key, 'account': '1', 'secret': 'c' * 48, 'expires': int(time.time()) + 60, 'budget': 100} for key in (a, b)]
        policy = {'keys': keys, 'accounts': {a: '1', b: '1'}}
        self.assertEqual(HOST.enabled_keys(policy, ledger), [])

    def test_presence_uses_recorded_activity_and_only_eligible_keys(self):
        now = int(time.time())
        recent, idle, removed, capped = (char * 32 for char in 'abcd')
        policy = {'valid_until': now + 60,
                  'accounts': {recent: '1', idle: '1', removed: '1', capped: '2'},
                  'keys': [{'id': key, 'account': account, 'expires': now + 60, 'budget': 100}
                           for key, account in ((recent, '1'), (idle, '1'), (capped, '2'))]}
        ledger = {recent: {'seen': now - 1}, idle: {'seen': now - 20}, removed: {'seen': now - 1},
                  capped: {'seen': now - 1, 'up': 100}}
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory)
            (path / 'ledger.json').write_text(json.dumps(ledger))
            with patch.object(HOST, 'unit_status', return_value=True), patch.object(HOST, 'collect', return_value=ledger) as collect:
                result = HOST.presence(path, 'unit', policy)
                self.assertEqual(result['online'], {recent: now - 1})
                self.assertEqual(result['active_keys'], 2)
                collect.assert_called_once_with(path, 'unit', policy, running=True)
            with patch.object(HOST, 'unit_status', return_value=False):
                self.assertEqual(HOST.report_online(path, 'unit', policy), {})
            self.assertEqual(json.loads((path / 'ledger.json').read_text()), ledger)

    def test_sync_reuses_one_live_sample_and_filters_idle_or_revoked_keys(self):
        import contextlib
        owner, active, idle = 'c' * 32, 'a' * 32, 'b' * 32
        now = int(time.time())
        policy = dict(owner=owner, port=8388, policy_version=2, accounts={active:'1', idle:'2'},
                      keys=[dict(id=k, secret=k, account=str(i), expires=now + 600, budget=1000)
                            for i, k in enumerate((active, idle), 1)])
        ledger = {active: dict(up=12, down=22, seen=now), idle: dict(up=10, down=0, seen=now-60)}
        with tempfile.TemporaryDirectory() as d, patch.object(HOST.os, 'chown'):
            path = Path(d)
            HOST.write_json(path / 'policy.json', policy)
            HOST.write_json(path / 'ledger.json', ledger)
            with patch.object(HOST, 'locked', side_effect=lambda _: contextlib.nullcontext((path, 'unit'))), \
                    patch.object(HOST, 'unit_status', return_value=True) as running, \
                    patch.object(HOST, 'sample') as sample, patch.object(HOST, 'apply'):
                def request(action, config=policy):
                    return HOST.process(dict(action=action, policy=config))
                billing = request('report')
                self.assertEqual(billing['metrics'], ledger)
                self.assertEqual(billing['online'], {active: now})
                self.assertEqual(billing['active_keys'], 2)
                self.assertEqual(sample.call_count, 1)
                poll = request('report_online')
                self.assertEqual(poll['online'], billing['online'])
                self.assertGreater(poll['sampled_ns'], billing['sampled_ns'])
                applied = request('apply', dict(policy, keys=policy['keys'][1:]))
                self.assertEqual(applied['online'], {})
                self.assertEqual(applied['active_keys'], 1)
                self.assertNotIn('metrics', applied)
                self.assertGreater(applied['sampled_ns'], poll['sampled_ns'])
                self.assertEqual(sample.call_count, 3)
                running.return_value = False
                self.assertNotIn('online', request('report'))
                self.assertNotIn('online', request('apply'))
                self.assertEqual(request('report_online')['online'], {})
                self.assertEqual(sample.call_count, 3)

    def test_autonomous_policy_expires_accounts_without_expiring_gateway(self):
        now = int(time.time())
        key = 'a' * 32
        policy = dict(owner='c' * 32, port=8388, policy_version=2, accounts={key: '1'},
                      keys=[dict(id=key, secret='b' * 48, account='1', budget=200, expires=now + 3 * 86400)])
        HOST.validate(policy)
        later = now + 2 * 86400
        self.assertTrue(HOST.current_policy(policy, later))
        self.assertFalse(HOST.current_policy({'valid_until': now + 180}, later))
        with patch.object(HOST.time, 'time', return_value=later):
            self.assertEqual(HOST.enabled_keys(policy, {}), policy['keys'])
            self.assertEqual(HOST.enabled_keys(policy, {key: {'up': 100, 'down': 100}}), [])
            policy['keys'][0]['expires'] = later
            self.assertEqual(HOST.enabled_keys(policy, {}), [])
        with self.assertRaises(ValueError):
            HOST.validate(dict(policy, accounts={}))

    def test_duration_tracks_open_sessions_without_charging_time_as_traffic(self):
        key = 'd' * 32
        metric = 'shadowsocks_tunnel_time_seconds{access_key="%s"} ' % key
        ledger = HOST.snapshot(HOST.parse_metrics(metric + '2.5'), 'first', {}, 20)
        HOST.snapshot(HOST.parse_metrics(metric + '7.5'), 'first', ledger, 25)
        self.assertEqual(ledger[key]['seen'], 25)
        HOST.snapshot(HOST.parse_metrics(metric + '7.5'), 'first', ledger, 30)
        self.assertEqual(ledger[key]['seen'], 25)
        self.assertEqual(ledger[key]['up'] + ledger[key]['down'], 0)
        HOST.snapshot({key: {'up': 5, 'down': 2}}, 'next', ledger, 35)
        self.assertEqual(ledger[key]['up'], 5)
        self.assertNotIn('duration', ledger[key])

    def test_live_activity_survives_collection_without_refreshing_idle_keys(self):
        key, digest = 'a' * 32, 'f' * 64
        lines = [
            'shadowsocks_keys 1', f'speedbox_outline_info{{version="sb2",digest="{digest}"}} 1',
            f'shadowsocks_data_bytes{{access_key="{key}",dir="c>p"}} 9007199254740993',
            f'speedbox_activity{{access_key="{key}"}} 100',
        ]
        sample = HOST.parse_metrics('\n'.join(lines))
        self.assertEqual((sample.version, sample.digest, sample.key_count), ('sb2', digest, 1))
        ledger = HOST.snapshot(sample, 'a', {}, 105)
        HOST.snapshot(sample, 'a', ledger, 410)
        self.assertEqual(ledger[key]['seen'], 100)
        self.assertEqual(ledger[key]['up'], 9007199254740993)
        # Use a fresh sample as in real HTTP polling.
        updated = HOST.parse_metrics('\n'.join(lines).replace('0993', '0998').replace('} 100', '} 420'))
        HOST.snapshot(updated, 'a', ledger, 421)
        self.assertEqual(ledger[key]['seen'], 420)
        self.assertEqual(ledger[key]['up'], 9007199254740998)

    def test_hup_requires_matching_digest_even_with_unchanged_key_count(self):
        stale, current = HOST.Metrics(), HOST.Metrics()
        stale.version = current.version = 'sb2'
        stale.key_count = current.key_count = 1
        stale.digest, current.digest = 'a' * 64, 'b' * 64
        with patch.object(HOST, 'unit_status', return_value=True), patch.object(HOST.time, 'sleep'), \
                patch.object(HOST, 'fetch_metrics', side_effect=[stale, current]) as fetch:
            self.assertIs(HOST.wait_for_keys('unit', {'metrics_port': 1234}, 1, current.digest), current)
            self.assertEqual(fetch.call_count, 2)

    def test_failed_upgrade_retains_legacy_binary_and_current_policy(self):
        with tempfile.TemporaryDirectory() as d, patch.object(HOST.os, 'chown'), \
                patch.object(HOST, 'run') as command, \
                patch.object(HOST, 'wait_for_keys', side_effect=[ValueError('upgrade'), HOST.Metrics()]):
            path = Path(d)
            fallback = path / 'legacy'
            fallback.touch()
            with patch.object(HOST, 'BIN', fallback), self.assertRaisesRegex(ValueError, 'upgrade'):
                HOST.managed_update(path, 'unit', {}, HOST.listen_config(8388, []), {}, True, os.getgid())
            self.assertFalse((path / 'runtime-sb2').exists())
            self.assertFalse((path / 'reload-pending').exists())
            self.assertEqual(HOST.read_json(path / 'listener.json'), HOST.listen_config(8388, []))
            self.assertEqual([c.args[1] for c in command.call_args_list], ['-check', 'restart', 'restart'])

    def test_idle_ledger_and_generation_change(self):
        with tempfile.TemporaryDirectory() as d, patch.object(HOST.os, 'chown'):
            path = Path(d)
            policy = {'metrics_port': 18080}
            HOST.write_json(path / 'ledger.json', {}, path.stat().st_gid)
            with patch.object(HOST, 'atom') as write, patch.object(HOST, 'run') as command, \
                    patch.object(HOST, 'fetch_metrics', return_value=HOST.Metrics()):
                command.return_value.stdout = 'a' * 32
                for _ in range(12):
                    HOST.sample(path, 'unit', policy, {})
                write.assert_not_called()
                command.side_effect = [subprocess.CompletedProcess([], 0, c * 32) for c in 'ab']
                with self.assertRaises(ValueError):
                    HOST.sample(path, 'unit', policy, {})
                write.assert_not_called()

    def test_revocation_only_restarts_for_surviving_stream_or_uncertain_previous_change(self):
        a, b = 'a' * 32, 'b' * 32
        keys = [dict(id=k, secret=k, account=str(i), expires=int(time.time()) + 600, budget=10)
                for i, k in enumerate((a, b), 1)]
        policy = {'port': 8388, 'keys': keys, 'accounts': {a: '1', b: '2'}}
        for surviving in (False, True):
            with tempfile.TemporaryDirectory() as d, patch.object(HOST.os, 'chown'), \
                    patch.object(HOST, 'unit_status', return_value=True), patch.object(HOST.time, 'sleep'), \
                    patch.object(HOST, 'run') as command, patch.object(HOST, 'wait_for_keys') as wait, \
                    patch.object(HOST, 'sample') as sample:
                path = Path(d)
                HOST.write_json(path / 'listener.json', HOST.listen_config(8388, keys))
                wait.return_value.durations = {b: 10}
                sample.return_value.durations = {b: 11 if surviving else 10}
                sample.return_value.key_count = 1
                HOST.update_listener(path, 'unit', policy, {b: {'up': 10}}, os.getgid())
                self.assertEqual(command.call_args_list[0].args[1], 'kill')
                self.assertEqual(any(c.args[1] == 'restart' for c in command.call_args_list), surviving)
                self.assertEqual(HOST.read_json(path / 'listener.json'), HOST.listen_config(8388, keys[:1]))
                self.assertFalse((path / 'reload-pending').exists())
                command.reset_mock()
                (path / 'reload-pending').touch()
                HOST.update_listener(path, 'unit', policy, {b: {'up': 10}}, os.getgid())
                command.assert_called_once_with('systemctl', 'restart', 'unit.service')

    def test_expired_key_is_removed_even_if_metrics_fail_and_disabled_sweep_stays_stopped(self):
        import contextlib
        with tempfile.TemporaryDirectory() as d, patch.object(HOST.os, 'chown'):
            path = Path(d)
            policy = {'policy_version': 2, 'keys': [], 'accounts': {}, 'port': 8388}
            HOST.write_json(path / 'policy.json', policy)
            HOST.write_json(path / 'ledger.json', {})
            with patch.object(HOST.sys, 'argv', ['host.py','sweep','fixture']), \
                    patch.object(HOST, 'locked', side_effect=lambda owner: contextlib.nullcontext((path,'unit'))), \
                    patch.object(HOST, 'collect', side_effect=ValueError('unavailable')) as collect, \
                    patch.object(HOST.grp, 'getgrnam'), patch.object(HOST, 'update_listener') as update:
                with self.assertRaises(ValueError):
                    HOST.main()
                update.assert_called_once()
                (path / 'disabled').touch()
                HOST.main()
                collect.assert_called_once()
                update.assert_called_once()

    @unittest.skipUnless(os.environ.get('SPEEDBOX_OUTLINE_TEST_BIN'), 'Use the pinned upstream executable for the listener smoke test.')
    def test_upstream_listens_tcp_and_udp_with_generated_configuration(self):
        def free_port():
            with socket.socket() as ephemeral:
                ephemeral.bind(('127.0.0.1', 0))
                return ephemeral.getsockname()[1]

        port, metrics = free_port(), free_port()
        while port == metrics:
            metrics = free_port()
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'listeners.json'
            path.write_text(json.dumps(HOST.listen_config(port, [{'id': 'a' * 32, 'secret': 'b' * 48}])))
            process = subprocess.Popen([os.environ['SPEEDBOX_OUTLINE_TEST_BIN'], f'-config={path}', f'-metrics=127.0.0.1:{metrics}'],
                                       stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            try:
                for _ in range(100):
                    if process.poll() is not None:
                        self.fail(process.communicate()[1].decode())
                    try:
                        with socket.create_connection(('127.0.0.1', port), timeout=0.2):
                            break
                    except OSError:
                        time.sleep(0.05)
                else:
                    self.fail('Outline TCP listener failed to start.')
                with socket.socket(socket.AF_INET6, socket.SOCK_DGRAM) as probe:
                    with self.assertRaises(OSError):
                        probe.bind(('::', port))
                self.assertEqual(HOST.fetch_metrics(metrics), {})
            finally:
                process.terminate()
                process.communicate(timeout=5)


if __name__ == '__main__':
    unittest.main()
