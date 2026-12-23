#!/usr/bin/env python3
import importlib.util
import json
import pathlib
import re
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch

root = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('anyconnect_host', root / 'anyconnect' / 'host.py')
host = importlib.util.module_from_spec(spec)
spec.loader.exec_module(host)


class HostTests(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.base = pathlib.Path(self.directory.name)
        self.policy = {
            'id': 26, 'network': '10.91.8.0/24', 'tunneled': True, 'link_network': '10.251.6.0/30',
            'link_port': 51980, 'endpoint_port': 443, 'listen_port': 9443, 'side': 'iran',
        }
        self.account = {
            'id': 7, 'username': 'alice@rep.com', 'hash': '$2y$12$' + 'A' * 53, 'uploaded': 0, 'downloaded': 0,
            'quota': 10000, 'used': 0, 'expires': None, 'banned': False, 'connections': 2, 'speed': 5,
        }
        self.addCleanup(patch.stopall)
        patch.object(host, 'BASE', self.base).start()
        host.folder(26).mkdir()
        import os
        host.initialize_db(self.policy, os.getgid())
        host.update_accounts(self.policy, [self.account])

    def send_accounting(self, session, up, down):
        return host.radius_request(26, 'accounting', {
            'User-Name': self.account['username'], 'Acct-Session-Id': session,
            'Acct-Input-Octets': str(up), 'Acct-Output-Octets': str(down),
        })

    def test_wide_listener_and_legacy_capacity_and_tunnel_validation(self):
        settings = dict(self.policy, owner='a'*36, dns=['1.1.1.1'], mtu=1300, endpoint='vpn.example.test')
        for block, limit, mask in [('10.90.1.0/24', 240, '255.255.255.0'), ('10.90.16.0/20',4000,'255.255.240.0')]:
            for tunnel in (False, True):
                policy = dict(settings, network=block, tunneled=tunnel)
                host.validate(policy)
                with patch.object(host,'certificate',return_value=('fixture','fixture')):
                    config = host.vpn_config(policy, self.base)
                self.assertIn(f'max-clients = {limit}\n', config)
                self.assertIn(f'ipv4-netmask = {mask}\n', config)
                self.assertIn('stats-report-time = 15\n', config)
        for invalid in ('10.90.1.0/20','10.90.0.0/16','8.8.0.0/20','10.251.0.0/20'):
            with self.assertRaises(ValueError):
                host.validate(dict(settings, network=invalid))

    def test_wide_totals_backfill_retry_and_recovery(self):
        import os
        self.send_accounting('old', 17, 23)
        self.policy['network'] = '10.90.0.0/20'
        for _ in range(2):
            host.initialize_db(self.policy, os.getgid())
        self.send_accounting('old', 17, 23)
        self.send_accounting('old', 15, 26)
        self.send_accounting('new', 3, 11)
        with host.sqlite(host.store(self.policy)) as db:
            self.assertEqual((20,37), tuple(host.totals(db, 7)))
        for _ in range(2):
            host.restore_accounting_baseline(self.policy, [dict(self.account, uploaded=72,downloaded=25)])
        self.send_accounting('new', 4, 13)
        with host.sqlite(host.store(self.policy)) as db:
            self.assertEqual({7:(73,39)}, host.usage(db))
            self.assertEqual((73,39), tuple(db.execute('SELECT SUM(uploaded), SUM(downloaded) FROM sessions').fetchone()))
        self.send_accounting('new', 10001, 13)
        self.assertEqual(1, host.radius_request(26, 'authenticate', {'Tmp-String-0':self.account['username']}))

    def test_retired_account_has_no_login_but_late_usage_is_reported(self):
        policy = dict(self.policy, retired_ids=[7])
        with patch.object(host,'online',return_value={}):
            self.assertNotIn('detached', host.enforce(policy)[7])
            host.update_accounts(policy, [])
            self.send_accounting('late', 43, 22)
            self.assertEqual({'uploaded':43,'downloaded':22,'online':0,'detached':True}, host.enforce(policy)[7])
            self.assertEqual(1, host.radius_request(26, 'authenticate', {'Tmp-String-0':self.account['username']}))
        with patch.object(host, 'online', return_value={self.account['username']:1}), patch.object(host,'occtl'):
            self.assertFalse(host.enforce(policy)[7]['detached'])

    def test_four_thousand_online_users_with_legacy_sqlite_variable_limit(self):
        import os
        policy = dict(self.policy, network='10.90.0.0/20')
        host.initialize_db(policy, os.getgid())
        accounts = [dict(self.account, id=i, username=f'user{i}') for i in range(1,4001)]
        host.update_accounts(policy, accounts)
        sessions = host.Sessions()
        sessions.update({a['username']:1 for a in accounts})
        original = host.sqlite
        def restricted(path):
            db = original(path)
            if hasattr(db,'setlimit'):
                db.setlimit(host.sqlite3.SQLITE_LIMIT_VARIABLE_NUMBER, 999)
            return db
        with patch.object(host, 'sqlite', restricted), patch.object(host, 'online', return_value=sessions), patch.object(host, 'occtl') as ctl:
            with host.sqlite(host.store(policy)) as db:
                db.executemany('INSERT INTO sessions VALUES (?,?,?,?)', ((str(i),i,13,7) for i in range(1,4001)))
                self.assertEqual(4000, len(host.active_names(db,sessions)))
            host.enforce(policy, report=False)
            report = host.enforce(policy)
            self.assertEqual(4000, sum(item['online'] for item in report.values()))
            self.assertEqual(52000, sum(item['uploaded'] for item in report.values()))
            self.assertEqual(28000, sum(item['downloaded'] for item in report.values()))
            ctl.assert_not_called()
        with patch.object(host,'save', side_effect=AssertionError('unchanged files rewritten')):
            host.update_accounts(policy, accounts)
        path = host.folder(26) / 'users' / 'user3000'
        path.unlink()
        host.update_accounts(policy, accounts)
        self.assertTrue(path.is_file())

    def test_accounting_duplicates_reordering_and_new_sessions(self):
        self.send_accounting('a', 30, 90)
        self.send_accounting('a', 30, 90)
        self.send_accounting('a', 25, 100)
        self.send_accounting('b', 35, 70)
        with host.sqlite(host.store(self.policy)) as db:
            self.assertEqual(tuple(host.totals(db, 7)), (65, 170))
        with patch.object(host, 'online', return_value={self.account['username']: 1}):
            self.assertEqual(host.enforce(self.policy)[7], {'uploaded': 65, 'downloaded': 170, 'online': 1})

    def test_transfer_accounting_replay_and_new_sessions_keep_prior_usage(self):
        baseline = [self.account | {'uploaded': 200, 'downloaded': 300}]
        host.restore_accounting_baseline(self.policy, baseline)
        host.restore_accounting_baseline(self.policy, baseline)
        self.send_accounting('after-move', 35, 40)
        host.restore_accounting_baseline(self.policy, baseline)
        with host.sqlite(host.store(self.policy)) as db:
            self.assertEqual(tuple(host.totals(db, 7)), (235, 340))

    def test_sync_reinstall_restores_consumption_before_starting_the_listener(self):
        vpn = host.folder(self.policy['id'])
        readiness_socket = self.base / 'occtl.sock'
        readiness_socket.touch()
        path_exists = pathlib.Path.exists
        readiness_path = pathlib.Path(f'/run/{host.unit(self.policy, "vpn")}/occtl.sock')
        baseline = self.account | {'uploaded': 90, 'downloaded': 150, 'used': 240}
        self.send_accounting('existing', 20, 160)

        def verify_start(*args, **kwargs):
            if args[:3] == ('systemctl', 'enable', '--now'):
                with host.sqlite(host.store(self.policy)) as db:
                    self.assertEqual(tuple(host.totals(db, 7)), (90, 160))
            return ''

        with (
            patch.object(host, 'run', side_effect=verify_start),
            patch.object(host, 'install_packages'), patch.object(host, 'check_port'), patch.object(host, 'check_network'),
            patch.object(host, 'write_radius', return_value=False), patch.object(host, 'write_unit', return_value=False),
            patch.object(host, 'vpn_config', return_value='fixture config'), patch.object(host, 'online'),
            patch.object(host, 'UNITS', self.base), patch.object(host.grp, 'getgrnam', return_value=SimpleNamespace(gr_gid=vpn.stat().st_gid)),
            patch.object(host.subprocess, 'run', return_value=SimpleNamespace(returncode=0)),
            patch.object(pathlib.Path, 'exists', lambda path: path_exists(readiness_socket if path == readiness_path else path)),
        ):
            host.install_vpn(self.policy, vpn, [baseline])

    def test_local_authorization_expires_even_without_panel(self):
        with patch('builtins.print') as output:
            self.assertEqual(host.radius_request(26, 'authenticate', {'Tmp-String-0': self.account['username']}), 0)
            output.assert_called_once()
        host.update_accounts(self.policy, [self.account | {'expires': 1}])
        self.assertEqual(host.radius_request(26, 'authenticate', {'Tmp-String-0': self.account['username']}), 1)

    def test_when_unreported_bytes_exhaust_quota_active_session_is_disconnected(self):
        self.send_accounting('a', 6000, 4000)
        with patch.object(host, 'online', side_effect=[{self.account['username']: 1}, {}]), patch.object(host, 'occtl') as ctl:
            self.assertEqual(host.enforce(self.policy)[7]['online'], 0)
            ctl.assert_called_once_with(self.policy, 'disconnect', 'user', self.account['username'], check=False)
        self.assertEqual(host.radius_request(26, 'authenticate', {'Tmp-String-0': self.account['username']}), 1)

    def test_only_established_sessions_are_counted(self):
        response = '[{"Username":"alice@rep.com","State":"connected"}, {"Username":"alice@rep.com","State":"authenticating"}]'
        with patch.object(host, 'occtl', return_value=response):
            self.assertEqual(host.online(self.policy), {self.account['username']: 1})

    def test_alias_and_legacy_session_use_the_same_account(self):
        alias, legacy = 'alice-rep', self.account['username']
        host.update_accounts(self.policy, [self.account | {'login': alias}])
        for name in (alias, legacy):
            with patch('builtins.print'):
                self.assertEqual(0, host.radius_request(26, 'authenticate', {'Tmp-String-0': name}))
        with patch.object(host, 'online', return_value={alias: 1, legacy: 1}), patch.object(host, 'occtl'):
            self.assertEqual(2, host.enforce(self.policy)[self.account['id']]['online'])
        host.radius_request(26, 'accounting', {
            'User-Name': alias, 'Acct-Session-Id': 'alias-session', 'Acct-Input-Octets': '8',
        })
        with host.sqlite(host.store(self.policy)) as db:
            self.assertEqual(8, host.totals(db, self.account['id'])[0])

    def worker(self, pid, when, name=None, token=None):
        return {'Username':name or self.account['username'], 'State':'connected', 'ID':pid,
                'raw_connected_at':when, 'Full session':token or f'session-{pid}'}

    def simulate(self, snapshots, *, report=True, force=()):
        replies = iter(snapshots)
        commands = []
        def execute(policy, *args, **kwargs):
            if args == ('--json','show','users'):
                return json.dumps(next(replies))
            commands.append(args)
            return ''
        with patch.object(host, 'occtl', side_effect=execute):
            result = host.enforce(self.policy, force, report=report)
        return commands, result

    def test_limit_increase_and_unlimited_do_not_interrupt_existing_client(self):
        for limit in [3,0,1]:
            force = host.update_accounts(self.policy,[self.account | {'connections':limit}])
            self.assertFalse(force)
            commands, report = self.simulate([[self.worker(77, 123)]], force=force)
            self.assertEqual([],commands)
            self.assertEqual(1,report[7]['online'])

    def test_decreased_limit_trims_only_newest_workers(self):
        before = [self.worker(17,125),self.worker(15,124),self.worker(99,123)]
        force = host.update_accounts(self.policy,[self.account | {'connections':1}])
        commands, report = self.simulate([before,before,[before[-1]]], force=force)
        self.assertCountEqual([('disconnect','id','17'),('disconnect','id','15')],commands)
        self.assertEqual(1,report[7]['online'])

    def test_legacy_and_display_logins_share_one_limit_in_both_directions(self):
        host.update_accounts(self.policy,[self.account | {'connections':1,'login':'alice-rep'}])
        for a,b in [(None,'alice-rep'),('alice-rep',None)]:
            old, new = self.worker(5,100,a), self.worker('8','120',b)
            commands, report = self.simulate([[old,new],[new,old],[old]])
            self.assertEqual([('disconnect','id','8')],commands)
            self.assertEqual(1,report[7]['online'])

    def test_legacy_occtl_minute_resolution_preserves_oldest_when_pids_wrap(self):
        host.update_accounts(self.policy,[self.account | {'connections':1}])
        before = [self.worker(4,119),self.worker(999,116)]
        for row in before:
            del row['raw_connected_at']
            row['Connected at'] = '2026-12-13 18:07'
        commands, _ = self.simulate([before,before], report=False)
        self.assertEqual([('disconnect','id','4')], commands)

    def test_changed_worker_or_departed_original_does_not_trigger_stale_disconnect(self):
        host.update_accounts(self.policy,[self.account | {'connections':1}])
        old, new = self.worker(7,123), self.worker(8,124)
        for live in [[new], [old], [old,self.worker(8,125)], [old,self.worker(8,124,token='other')],
                     [old,self.worker(8,124,'bob-rep')]]:
            commands, _ = self.simulate([[old,new],live],report=False)
            self.assertFalse(commands)

    def test_roaming_overlap_and_missing_ids_never_fall_back_to_user_disconnect(self):
        host.update_accounts(self.policy,[self.account | {'connections':1}])
        old = self.worker(7,123)
        for new in [self.worker(8,124,token=old['Full session']),self.worker(8,None),
                    self.worker(-1,124),self.worker(4294967295,124),self.worker(True,124)]:
            commands, _ = self.simulate([[old,new]],report=False)
            self.assertFalse(commands)
        with self.assertRaises(RuntimeError):
            self.simulate([[old,old]],report=False)

    def test_failed_disconnect_does_not_falsify_online_count(self):
        rows = [self.worker(8,123)]
        host.update_accounts(self.policy,[self.account | {'banned':True}])
        commands, report = self.simulate([rows,rows])
        self.assertEqual([('disconnect','user',self.account['username'])], commands)
        self.assertEqual(1, report[7]['online'])

    def test_country_handoff_rebalances_live_tun_without_disconnect(self):
        account = dict(self.account, speed=20, speed_kbps=20000)
        host.update_accounts(self.policy, [account])
        worker = self.worker(7, 100) | {'Device':'acv260'}
        profile = host.folder(26) / 'users' / self.account['username']
        original = profile.read_text()
        with patch.object(host.socket,'if_nametoindex',return_value=52), patch.object(host.subprocess,'run') as tc:
            for kbps in (10000,10000,20000):
                revoked = host.update_accounts(self.policy,[account | {'speed_kbps':kbps}])
                self.assertFalse(revoked)
                commands,_ = self.simulate([[worker]],force=revoked,report=False)
                self.assertEqual([],commands)
                self.assertEqual(original,profile.read_text())
            self.assertEqual(2,tc.call_count)
            batch = tc.call_args_list[0].kwargs['input']
            self.assertIn('dev acv260 ingress',batch)
            self.assertIn('dev acv260 egress',batch)
            self.assertEqual(2,batch.count('rate 10000000bit'))
            self.assertEqual(2,tc.call_args.kwargs['input'].count('action pass'))
            revoked = host.update_accounts(self.policy,[account | {'hash':'$2y$12$'+'B'*53}])
            commands,_ = self.simulate([[worker]],force=revoked,report=False)
            self.assertEqual([('disconnect','user',self.account['username'])],commands)

    def test_country_rate_reapplied_when_reboot_reuses_tunnel_index(self):
        host.update_accounts(self.policy, [dict(self.account, speed=1, speed_kbps=500)])
        worker = self.worker(7, 100) | {'Device': 'acv260'}
        journal = host.folder(26) / 'country-tc.json'
        with patch.object(host.socket, 'if_nametoindex', return_value=52), patch.object(host.subprocess, 'run') as tc:
            self.simulate([[worker]], report=False)
            self.simulate([[worker]], report=False)
            self.assertEqual(1, tc.call_count)
            state = host.json.loads(journal.read_text())
            state['boot'] = 'previous-boot'
            journal.write_text(host.json.dumps(state))
            self.simulate([[worker]], report=False)
            self.assertEqual(2, tc.call_count)
            self.assertIn('qdisc replace dev acv260', tc.call_args.kwargs['input'])
            self.assertEqual(2, tc.call_args.kwargs['input'].count('rate 500000bit'))

    def test_country_rate_divided_across_sessions_and_retried_after_partial_failure(self):
        rows = [self.worker(i,100) | {'Device':f'acv26{i}'} for i in (7,8)]
        host.update_accounts(self.policy, [dict(self.account,speed=1,speed_kbps=500)])
        with patch.object(host.socket,'if_nametoindex',return_value=8) as index, patch.object(host.subprocess,'run') as tc:
            tc.side_effect = OSError('batch failed')
            with self.assertRaises(OSError):
                self.simulate([rows],report=False)
            tc.side_effect = None
            self.assertEqual([], self.simulate([rows],report=False)[0])
            self.assertEqual(4,tc.call_args.kwargs['input'].count('rate 250000bit'))
            index.return_value = 19
            self.simulate([rows[:1]],report=False)
            self.assertIn('qdisc replace dev acv267',tc.call_args.kwargs['input'])
            self.assertEqual(2,tc.call_args.kwargs['input'].count('rate 500000bit'))
            self.assertNotIn('acv268',tc.call_args.kwargs['input'])
            tc.reset_mock()
            with self.assertRaisesRegex(RuntimeError,'Missing AnyConnect'):
                self.simulate([[rows[0] | {'Device':'eth0'}]],report=False)
            tc.assert_not_called()

    def test_revocation_and_speed_changes_are_scoped_to_affected_account(self):
        a = self.account | {'login':'alice-rep','speed':0}
        b = self.account | {'id':8,'username':'bob@rep.com','speed':0}
        host.update_accounts(self.policy,[a,b])
        self.assertFalse(host.update_accounts(self.policy,[a,b]))
        profile = host.folder(26)/'users'/'alice-rep'
        self.assertNotIn('data-per-sec', profile.read_text())
        for change in [{'speed':3},{'hash':'$2y$12$'+'B'*53},{'banned':True},{'expires':1}]:
            force = host.update_accounts(self.policy,[a|change,b])
            if 'speed' in change:
                self.assertIn('rx-data-per-sec = 375000', profile.read_text())
            commands, _ = self.simulate([[self.worker(7,100,'alice-rep'), self.worker(8,102,b['username'])]],
                                        force=force,report=False)
            self.assertEqual([('disconnect','user','alice-rep')],commands)
            host.update_accounts(self.policy,[a,b])

    def test_zero_expiry_and_offline_accounting(self):
        host.update_accounts(self.policy,[self.account | {'expires':0}])
        with patch('builtins.print'):
            self.assertEqual(0,host.radius_request(26,'authenticate',{'Tmp-String-0':self.account['username']}))
        self.send_accounting('session',3000,7000)
        commands, _ = self.simulate([[self.worker(7,100)]], report=False)
        self.assertEqual([('disconnect','user',self.account['username'])],commands)

    def test_no_database_access_when_local_check_has_no_sessions(self):
        with patch.object(host,'sqlite',side_effect=AssertionError):
            commands, _ = self.simulate([[]],report=False)
        self.assertFalse(commands)

    def test_repeated_sync_no_database_writes_and_history_survives_removal(self):
        a = self.account | {'login':'alice-rep'}
        host.update_accounts(self.policy,[a])
        with host.sqlite(host.store(self.policy)) as db:
            with patch.object(host,'sqlite',return_value=db):
                host.update_accounts(self.policy,[a])
            self.assertEqual(0,db.total_changes)
        force = host.update_accounts(self.policy,[])
        self.assertEqual({'alice-rep',a['username']},force)
        self.assertEqual(1,host.radius_request(26,'authenticate',{'Tmp-String-0':'alice-rep'}))
        self.send_accounting('late',37,44)
        with host.sqlite(host.store(self.policy)) as db:
            self.assertEqual((37,44),tuple(host.totals(db,7)))

    def test_parallel_timer_does_not_race_report_or_wait_for_certificates(self):
        root = host.folder(26)
        with host.policy_lock(root), host.policy_lock(root,timer=True) as acquired:
            self.assertFalse(acquired)
        with host.owned(self.policy | {'owner':'fixture'},'vpn',create=True), host.policy_lock(root,timer=True) as acquired:
            self.assertTrue(acquired)

    def certificate_fixture(self, folder, domain):
        folder.mkdir(exist_ok=True)
        cert = folder / 'fullchain.pem'
        key = folder / 'privkey.pem'
        host.run('openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                 '-nodes', '-days', '2', '-subj', f'/CN={domain}', '-addext', f'subjectAltName=DNS:{domain}',
                 '-keyout', str(key), '-out', str(cert))
        return {'mode': 'content', 'cert_content': cert.read_text(), 'key_content': key.read_text()}

    def test_import_validates_pair_and_keeps_serving_previous_pair_on_failure(self):
        policy = self.policy | {'endpoint': 'vpn.example.test'}
        payload = self.certificate_fixture(self.base / 'fixture', policy['endpoint'])
        real_run = host.run
        def run(*args, **kwargs):
            return 'inactive' if args[0] == 'systemctl' else real_run(*args, **kwargs)
        with patch.object(host, 'run', side_effect=run):
            host.prepare_certificate(policy, self.base, payload)
            cert, key = host.certificate(policy, self.base)
            self.assertEqual(cert.read_text(), payload['cert_content'])
            self.assertEqual(key.stat().st_mode & 0o777, 0o600)
            wrong = self.certificate_fixture(self.base / 'wrong', 'wrong.example.test')
            with self.assertRaisesRegex(ValueError, 'پوشش'):
                host.prepare_certificate(policy, self.base, wrong)
            with self.assertRaisesRegex(ValueError, 'متناظر'):
                host.prepare_certificate(policy, self.base, payload | {'key_content': wrong['key_content']})
            self.assertEqual(cert.read_text(), payload['cert_content'])

    def test_dns_issuance_uses_stdin_and_preserves_pair_on_failed_renewal(self):
        policy = self.policy | {'endpoint': 'vpn.example.test'}
        payload = self.certificate_fixture(self.base / 'certificate-acme', policy['endpoint'])
        settings = {'mode': 'dns', 'dns_provider': 'cloudflare', 'dns_env': {'CLOUDFLARE_DNS_API_TOKEN': 'fixture-secret'}, 'email': ''}
        real_subprocess = host.subprocess.run
        def invoke(args, **kwargs):
            if args == [str(host.ACME_HELPER)]:
                self.assertIn('fixture-secret', kwargs['input'])
                self.assertNotIn('fixture-secret', str(args))
                return SimpleNamespace(returncode=invoke.returncode, stderr='fixture-secret')
            if args[0] == 'systemctl':
                return SimpleNamespace(returncode=0, stdout='inactive', stderr='')
            return real_subprocess(args, **kwargs)
        invoke.returncode = 0
        with patch.object(host.subprocess, 'run', side_effect=invoke):
            host.prepare_certificate(policy, self.base, settings)
            invoke.returncode = 1
            with self.assertRaisesRegex(RuntimeError, 'صدور یا تمدید') as failure:
                host.prepare_certificate(policy, self.base, settings)
            self.assertNotIn('fixture-secret', str(failure.exception))
            self.assertEqual(host.certificate(policy, self.base)[0].read_text(), payload['cert_content'])

    def test_http_issues_on_public_ingress_and_installs_the_pair_on_egress(self):
        domain = 'vpn.example.test'
        policy = self.policy | {
            'endpoint': domain, 'dns': ['1.1.1.1'], 'mtu': 1300,
            'owner': 'cb6cced5-f09e-4702-84bc-70090e006e84',
            'certificate': {'mode': 'http', 'email': 'owner@example.test'},
        }
        fixture = self.certificate_fixture(self.base / 'fixture', domain)
        real_subprocess = host.subprocess.run
        def invoke(args, **kwargs):
            if args == [str(host.ACME_HELPER)]:
                request = json.loads(kwargs['input'])
                self.assertEqual(request['cert_mode'], 'http')
                self.assertEqual(request['http_port'], invoke.expected_port)
                self.assertEqual(request['domain'], domain)
                self.assertNotIn('dns_env', request)
                destination = pathlib.Path(request['state_dir'])
                host.save(destination / 'fullchain.pem', fixture['cert_content'])
                host.save(destination / 'privkey.pem', fixture['key_content'])
                return SimpleNamespace(returncode=0)
            if args[0] == 'systemctl':
                return SimpleNamespace(returncode=0, stdout='inactive', stderr='')
            return real_subprocess(args, **kwargs)

        invoke.expected_port = 80
        ingress = self.base / 'ingress'
        with patch.object(host, 'BASE', ingress), patch.object(host.subprocess, 'run', side_effect=invoke):
            first = host.control({'action': 'issue_http_certificate', 'policy': policy})
            second = host.control({'action': 'issue_http_certificate', 'policy': policy})
            self.assertEqual(first, second)
            self.assertEqual(first['cert_content'], fixture['cert_content'])
            with patch.object(host, 'manage_link'):
                host.control({'action': 'remove_link', 'policy': policy})
            self.assertFalse((ingress / str(policy['id']) / 'certificate-acme-ingress').exists())

        with patch.object(host.subprocess, 'run', side_effect=invoke):
            exit_root = self.base / 'egress'
            exit_root.mkdir()
            host.prepare_certificate(policy, exit_root, {'mode': 'content'} | first)
            cert, key = host.certificate(policy, exit_root)
            self.assertEqual(cert.read_text(), fixture['cert_content'])
            self.assertEqual(key.read_text(), fixture['key_content'])
            # A direct service issues and installs on the same host.
            with patch.object(host, 'BASE', exit_root):
                invoke.expected_port = 8080
                host.prepare_certificate(policy, exit_root, policy['certificate'] | {'http_port': 8080})
            self.assertTrue((exit_root / 'certificate-acme-http' / 'fullchain.pem').exists())

    def test_http_acme_error_keeps_only_safe_diagnostic_fields(self):
        response = {'ok': False, 'stage': 'certificate order', 'code': 'rateLimited', 'detail': 'private-trace'}
        message = host.http_acme_failure(json.dumps(response))
        self.assertIn('rateLimited', message)
        self.assertIn('تأیید دامنه', message)
        self.assertNotIn('private-trace', message)
        self.assertIn('429', host.http_acme_failure('{"status":429}'))
        self.assertNotIn('private-trace', host.http_acme_failure('{"code":"private-trace"}'))
        self.assertIn('connection refused', host.http_acme_failure('{"diagnostic":"connection refused"}'))

    def test_host_preflight_rejects_other_listeners_and_overlapping_routes(self):
        with patch.object(host, 'run', return_value='tcp LISTEN users:(("nginx",pid=123,fd=6))'):
            with self.assertRaisesRegex(RuntimeError, '443'):
                host.check_port(443, 'tu')
            host.check_port(443, 'tu', {'123'})
        with patch.object(host, 'run', return_value='[{"dst":"default"},{"dst":"10.90.1.64/26","dev":"wg0"}]'):
            with self.assertRaisesRegex(RuntimeError, '10.90.1.64/26'):
                host.check_network(host.ipaddress.ip_network('10.90.1.0/24'), re.compile('acp26'))
            host.check_network(host.ipaddress.ip_network('10.90.2.0/24'), re.compile('acp26'))

    def test_tunnel_forwards_both_transports_with_the_return_path(self):
        with patch.object(host, 'fw') as firewall:
            host.link_rules(self.policy, True)
        rules = [call.args for call in firewall.call_args_list]
        for proto in ('tcp', 'udp'):
            self.assertTrue(any('-j' in rule and 'DNAT' in args and proto in args for _, _, args, _ in rules for rule in [args]))
            self.assertTrue(any('SNAT' in args and proto in args for _, _, args, _ in rules))
        self.assertTrue(any('ESTABLISHED,RELATED' in args for _, _, args, _ in rules))


if __name__ == '__main__':
    unittest.main()
