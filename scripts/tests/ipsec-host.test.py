import contextlib
import io
import json
import os
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'ipsec'))
import host
import radius


class SwanctlAppArmor(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        root = Path(directory.name)
        self.profile = root / 'usr.sbin.swanctl'
        self.profile.write_text('/usr/sbin/swanctl {\n  #include <local/usr.sbin.swanctl>\n}\n')
        self.enabled = root / 'enabled'
        self.enabled.write_text('Y\n')
        self.local = root / 'local' / self.profile.name
        self.local.parent.mkdir()
        self.local.write_text('# Local overrides\n')
        self.enterContext(patch.object(host, 'SWANCTL_PROFILE', self.profile))
        self.enterContext(patch.object(host, 'APPARMOR_ENABLED', self.enabled))
        self.run = self.enterContext(patch.object(host, 'run'))

    def test_installs_and_reloads_only_the_swanctl_profile(self):
        host.configure_swanctl_apparmor()
        host.configure_swanctl_apparmor()
        self.run.assert_called_once_with('apparmor_parser', '-r', '-T', str(self.profile))
        self.assertEqual(self.local.read_text(), (
            '# Local overrides\n\n'
            '# SpeedBox IPsec\n'
            '/etc/speedbox-ipsec/strongswan.conf r,\n'
            '/etc/speedbox-ipsec/swanctl/ r,\n'
            '/etc/speedbox-ipsec/swanctl/** r,\n'
            '/run/speedbox-ipsec/charon.vici rw,\n'
        ))

    def test_restores_local_rules_if_profile_reload_fails(self):
        self.run.side_effect = subprocess.CalledProcessError(1, 'apparmor_parser')
        with self.assertRaisesRegex(ValueError, 'Could not reload.*AppArmor profile'):
            host.configure_swanctl_apparmor()
        self.assertEqual(self.local.read_text(), '# Local overrides\n')

    def test_skips_reload_when_apparmor_is_disabled(self):
        self.enabled.write_text('N\n')
        host.configure_swanctl_apparmor()
        self.run.assert_not_called()
        self.assertEqual(self.local.read_text(), '# Local overrides\n')


class DualIngress(unittest.TestCase):
    def test_discovers_stable_local_addresses_without_endpoint_dns(self):
        links = [
            {'ifname': 'ppp0', 'addr_info': [{'local': '10.96.2.1'}]},
            {'ifname': 'ens18', 'addr_info': [{'local': '192.0.2.10'}]},
            {'ifname': 'gre1', 'addr_info': [{'local': '10.10.0.1'}]},
        ]
        policy = {
            'ikev2': {'hostname': 'vpn.example.test', 'network': '10.96.1.0/24', 'dns': ['1.1.1.1']},
            'l2tp': {'network': '10.96.2.0/24', 'psk': '123456', 'sa_relay': True, 'dns': ['1.1.1.1']},
        }
        with patch.object(host, 'run', return_value=subprocess.CompletedProcess([], 0, json.dumps(links))) as run:
            routing = host.resolve_ingress(policy)
        run.assert_called_once_with('ip', '-j', '-4', 'address', 'show', 'scope', 'global')
        expected = ['10.10.0.1', '192.0.2.10', '127.0.0.1']
        self.assertEqual(routing['ikev2']['listeners'], expected)
        self.assertEqual(routing['l2tp']['listeners'], expected)
        self.assertEqual(host.strongswan.render(routing).count('local_addrs = ' + ', '.join(expected)), 2)

        with patch.object(host, 'firewall_rule') as firewall:
            host.vpn_rules(routing, 'add')
            allows = [call.args[3][1] for call in firewall.call_args_list if call.args[2] == 'INPUT']
            self.assertEqual(allows, expected)

        with patch.object(host, 'firewall_rule') as firewall:
            host.release_l2tp_guard(routing)
            self.assertEqual(firewall.call_count, 2 * len(expected))
            for call in firewall.call_args_list:
                self.assertEqual(call.args[0], 'remove')
                self.assertEqual(call.args[3][-1], 'DROP')


class IpsecDependencies(unittest.TestCase):
    def test_managed_swan_uses_xfrm_marks_without_netfilter_remarking_plugins(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            with patch.object(host, 'ETC', root), patch.object(host, 'SWAN', root / 'swanctl'):
                self.assertTrue(host.configure_swan({'l2tp': True}, 'config', 1812, 1813))
                self.assertFalse(host.configure_swan({'l2tp': True}, 'config', 1812, 1813))
            settings = (root / 'strongswan.conf').read_text()
            include = settings.index('include /etc/strongswan.d/charon/*.conf')
            for plugin in ('connmark', 'forecast'):
                self.assertGreater(settings.index(f'{plugin} {{ load = no }}'), include)

    def test_l2tp_and_ikev2_share_the_secret_supported_by_legacy_pppd(self):
        with tempfile.TemporaryDirectory() as directory, contextlib.ExitStack() as stack:
            root = Path(directory)
            database = root / 'accounting' / 'sessions.sqlite3'
            database.parent.mkdir()
            database.touch()
            stack.enter_context(patch.object(host, 'ROOT', root))
            stack.enter_context(patch.object(host, 'ETC', root / 'etc'))
            stack.enter_context(patch.object(host, 'validate', return_value=('config', {})))
            stack.enter_context(patch.object(host, 'active', return_value=False))
            stack.enter_context(patch.object(host, 'install'))
            stack.enter_context(patch.object(host, 'configure_swanctl_apparmor'))
            group = stack.enter_context(patch.object(host.grp, 'getgrnam')).return_value
            group.gr_gid = 100
            stack.enter_context(patch.object(host.os, 'chown'))
            stack.enter_context(patch.object(radius, 'DB', database))
            stack.enter_context(patch.object(radius, 'initialize'))
            stack.enter_context(patch.object(host, 'ports', return_value=(1812, 1813)))
            stack.enter_context(patch.object(host, 'write_units'))
            stack.enter_context(patch.object(host.l2tp_gateway, 'render', return_value={}))
            server = stack.enter_context(patch.object(host, 'radius_configuration'))
            client = stack.enter_context(patch.object(host, 'ppp_radius'))
            swan = stack.enter_context(patch.object(host, 'configure_swan', side_effect=RuntimeError('stop before systemd')))
            stored = 'a' * 64
            policy = {'ikev2': {'listen': '192.0.2.10'}, 'l2tp': {'path': 'direct', 'listen': '192.0.2.10'}, 'radius_secret': stored}

            with self.assertRaisesRegex(RuntimeError, 'stop before systemd'):
                host.apply(policy)
            server.assert_called_once_with(stored[:48], group.gr_gid, 1812, 1813)
            client.assert_called_once_with(stored[:48], 1812, 1813)
            self.assertEqual(swan.call_args.args[0]['radius_secret'], stored[:48])
            self.assertEqual(policy['radius_secret'], stored)

            with self.assertRaisesRegex(RuntimeError, 'stop before systemd'):
                host.apply({'ikev2': {'listen': '192.0.2.10'}, 'radius_secret': stored})
            self.assertEqual(server.call_args.args[0], stored)
            self.assertEqual(swan.call_args.args[0]['radius_secret'], stored)
            self.assertEqual(client.call_count, 1)

    def test_pppd_dictionary_uses_compatible_ipv4_attribute_type(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            upstream = root / 'radcli'
            upstream.mkdir()
            (upstream / 'dictionary').write_text('ATTRIBUTE\tNAS-IP-Address\t4\tipv4addr\n')
            (upstream / 'dictionary.microsoft').write_text(
                'VENDOR Microsoft 311\nATTRIBUTE MS-Primary-DNS-Server 28 ipaddr Microsoft\n'
            )
            def host_path(path):
                return upstream if path == '/etc/radcli' else Path(path)

            with patch.object(host, 'Path', side_effect=host_path), patch.object(host, 'ETC', root):
                self.assertTrue(host.ppp_radius('a' * 64, 1812, 1813))
                self.assertFalse(host.ppp_radius('a' * 64, 1812, 1813))
            self.assertEqual((root / 'radius-dictionary').read_text(),
                             'ATTRIBUTE\tNAS-IP-Address\t4\tipaddr\n\nVENDOR Microsoft 311\n'
                             'ATTRIBUTE MS-Primary-DNS-Server 28 ipaddr Microsoft\n')

    def test_ikev2_installs_the_missing_crypto_backend(self):
        with patch.object(host.Path, 'is_file', autospec=True) as installed, patch.object(host, 'run') as run:
            installed.side_effect = lambda path: path.name != 'libstrongswan-openssl.so'
            host.install({'ikev2': True})
            run.assert_called_with('apt-get', '-qy', 'install', '--no-install-recommends',
                                   'libstrongswan-standard-plugins', timeout=95)

            run.reset_mock()
            host.install({'l2tp': True})
            run.assert_not_called()


class Ikev2CertificateChain(unittest.TestCase):
    def test_installs_and_exports_each_ca_and_removes_only_stale_managed_files(self):
        with tempfile.TemporaryDirectory() as directory, contextlib.ExitStack() as stack:
            root = Path(directory)
            credentials = root / 'swanctl'
            ca_dir = credentials / 'x509ca'
            ca_dir.mkdir(parents=True)
            state = root / 'state'
            state.mkdir()
            owner = 'a' * 32
            (state / 'owner').write_text(owner)
            stack.enter_context(patch.object(host, 'SWAN', credentials))
            stack.enter_context(patch.object(host, 'ROOT', state))

            def issue(name, issuer=None, ca=True):
                cert, key = root / f'{name}.pem', root / f'{name}.key'
                cmd = ['openssl', 'req', '-new', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:P-256',
                       '-nodes', '-x509', '-subj', f'/CN={name}', '-days', '2',
                       '-addext', f'basicConstraints=critical,CA:{str(ca).upper()}',
                       '-keyout', str(key), '-out', str(cert)]
                if issuer:
                    cmd.extend(['-CA', str(issuer[0]), '-CAkey', str(issuer[1])])
                if not ca:
                    cmd.extend(['-addext', f'subjectAltName=DNS:{name}', '-addext', 'extendedKeyUsage=serverAuth'])
                subprocess.run(cmd, check=True, capture_output=True)
                return cert, key

            anchor = issue('Test Root')
            near_root = issue('Cross-signed root', anchor)
            issuing_ca = issue('Issuing CA', near_root)
            domain = 'vpn.example.test'
            leaf, key = issue(domain, issuing_ca, ca=False)
            stack.enter_context(patch.dict(os.environ, SSL_CERT_FILE=str(anchor[0])))
            material = {'cert_content': leaf.read_text() + issuing_ca[0].read_text() + near_root[0].read_text(),
                        'key_content': key.read_text()}
            legacy = ca_dir / 'speedbox-chain.pem'
            legacy.write_text(issuing_ca[0].read_text() + near_root[0].read_text())
            unmanaged = ca_dir / 'manual-ca.pem'
            unmanaged.write_text(anchor[0].read_text())

            self.assertTrue(host.prepare_certificates(domain, material))
            one, two = host.installed_chain_files()
            self.assertEqual(one.read_text(), issuing_ca[0].read_text())
            self.assertEqual(two.read_text(), near_root[0].read_text())
            self.assertFalse(legacy.exists())
            self.assertFalse(host.prepare_certificates(domain, material))

            with patch.object(host, 'apply'):
                exported = host.process({'action': 'apply', 'policy': {
                    'owner': owner, 'ikev2': {'hostname': domain},
                }})
            self.assertEqual(exported['certificate'], material)

            leaf, key = issue(domain, anchor, ca=False)
            self.assertTrue(host.prepare_certificates(domain, {'cert_content': leaf.read_text(),
                                                               'key_content': key.read_text()}))
            self.assertEqual(host.installed_chain_files(), [])
            self.assertTrue(unmanaged.is_file())


class LoopbackXfrm(unittest.TestCase):
    key = 'net.ipv4.conf.lo.disable_xfrm'
    relay = {'l2tp': {'path': 'port-relay', 'listen': '127.0.0.1'}}

    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.marker = Path(directory.name) / 'loopback-xfrm'
        self.enterContext(patch.object(host, 'LOOPBACK_XFRM_OVERRIDE', self.marker))
        self.global_disabled = '0'
        self.loopback_disabled = '1'
        self.writes = []
        self.enterContext(patch.object(host, 'run', side_effect=self.sysctl))

    def sysctl(self, command, option, value):
        self.assertEqual(command, 'sysctl')
        if option == '-n':
            return subprocess.CompletedProcess([], 0, stdout={
                self.key: self.loopback_disabled,
                'net.ipv4.conf.all.disable_xfrm': self.global_disabled,
            }[value] + '\n')
        self.assertEqual(option, '-w')
        key, setting = value.split('=')
        self.assertEqual(key, self.key)
        self.writes.append(setting)
        self.loopback_disabled = setting

    def test_enables_at_apply_and_is_idempotent_until_switching_to_direct(self):
        host.configure_loopback_xfrm(self.relay)
        host.configure_loopback_xfrm(self.relay)
        self.assertTrue(self.marker.is_file())
        self.assertEqual(self.writes, ['0'])

        host.configure_loopback_xfrm({'ikev2': {'path': 'direct', 'listen': '192.0.2.1'}})
        self.assertFalse(self.marker.exists())
        self.assertEqual(self.writes, ['0', '1'])

    def test_respects_existing_host_settings_and_reports_global_disable(self):
        self.loopback_disabled = '0'
        host.configure_loopback_xfrm(self.relay)
        host.configure_loopback_xfrm({})
        self.assertFalse(self.marker.exists())
        self.assertEqual(self.writes, [])

        self.global_disabled = '1'
        with self.assertRaisesRegex(ValueError, 'disabled it globally'):
            host.configure_loopback_xfrm(self.relay)
        self.assertEqual(self.writes, [])


class IpsecHost(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        state = Path(directory.name)
        transaction = radius.transaction
        policy = radius.read_policy
        self.enterContext(patch.object(radius, 'transaction', lambda: transaction(state / 'sessions.sqlite3')))
        self.enterContext(patch.object(radius, 'read_policy', lambda: policy(state / 'accounts.json')))
        self.now = int(time.time())
        self.account = {
            'id': 42, 'protocol': 'l2tp', 'hash': 'a' * 32, 'quota': 1000, 'expires': self.now + 600,
            'banned': False, 'limit': 1, 'up': 30, 'down': 20, 'speed': 10,
        }
        self.account_path = state / 'accounts.json'
        self.publish()
        radius.initialize()
        with radius.transaction() as db:
            radius.update_baseline(db, {42: self.account})

    def publish(self):
        self.account_path.write_text(json.dumps({'valid_until': self.now + 120, 'accounts': {'42': self.account}}))

    def call(self, action, port='0', nas='speedbox-l2tp', **attributes):
        request = {'USER_NAME': 'sb-42', 'NAS_IDENTIFIER': nas, 'NAS_PORT': port} | attributes
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            status = radius.request(action, request, self.now)
        return status, output.getvalue()

    def test_authentication_and_pending_slots_are_bound_to_the_protocol(self):
        self.assertEqual(self.call('authorize', nas='speedbox-ikev2'), (1, ''))
        result, output = self.call('authorize')
        self.assertEqual(result, 0)
        self.assertEqual(output.strip(), 'NT-Password := 0x' + self.account['hash'])
        self.assertIn('Session-Timeout := 600', self.call('admit')[1])
        self.assertEqual(self.call('admit', port='1'), (1, ''))
        self.call('accounting', ACCT_SESSION_ID='one', ACCT_STATUS_TYPE='Start', FRAMED_IP_ADDRESS='10.96.2.2')
        self.assertEqual(self.call('admit', port='1'), (1, ''))
        self.call('accounting', ACCT_SESSION_ID='one', ACCT_STATUS_TYPE='Stop')
        self.assertEqual(self.call('admit', port='1')[0], 0)

    def test_panel_username_can_use_both_protocols_with_one_admission_limit(self):
        self.account.pop('protocol')
        self.account['protocols'] = ['ikev2', 'l2tp']
        self.account_path.write_text(json.dumps({
            'valid_until': self.now + 120, 'accounts': {'42': self.account},
            'usernames': {'example-SBTEST': 42},
        }))
        for nas in ('speedbox-ikev2', 'speedbox-l2tp'):
            result, _ = self.call('authorize', nas=nas, USER_NAME='example-SBTEST')
            self.assertEqual(result, 0)
        self.assertEqual(self.call('authorize', USER_NAME='sb-42'), (1, ''))
        self.assertEqual(self.call('admit', nas='speedbox-ikev2', USER_NAME='example-SBTEST')[0], 0)
        self.assertEqual(self.call('admit', nas='speedbox-l2tp', USER_NAME='example-SBTEST'), (1, ''))

    def test_two_or_three_slots_are_shared_by_all_protocol_combinations(self):
        self.account.pop('protocol')
        protocols = ('ikev2', 'l2tp')
        self.account['protocols'] = protocols
        for limit in (2, 3):
            self.account['limit'] = limit
            self.publish()
            for ike_count in range(limit + 1):
                for order in (protocols, protocols[::-1]):
                    with self.subTest(limit=limit, ike_count=ike_count, order=order):
                        counts = {'ikev2': ike_count, 'l2tp': limit - ike_count}
                        # Both protocols can use the same NAS port number independently.
                        connections = [(f'speedbox-{protocol}', str(port))
                                       for protocol in order for port in range(counts[protocol])]
                        for nas, port in connections:
                            self.assertEqual(self.call('admit', port, nas)[0], 0)
                        for protocol in protocols:
                            self.assertEqual(self.call('admit', '99', f'speedbox-{protocol}')[0], 1)

                        for nas, port in connections:
                            self.call('accounting', port, nas, ACCT_SESSION_ID=f'{nas}-{port}', ACCT_STATUS_TYPE='Start')
                        with radius.transaction() as db:
                            self.assertEqual(radius.stats(db, self.now)[42]['online'], limit)
                            self.assertEqual(radius.expired_sessions(db, radius.read_policy(), self.now), [])
                        for protocol in protocols:
                            self.assertEqual(self.call('admit', '99', f'speedbox-{protocol}')[0], 1)

                        nas, port = connections[0]
                        self.call('accounting', port, nas, ACCT_SESSION_ID=f'{nas}-{port}', ACCT_STATUS_TYPE='Stop')
                        self.assertEqual(self.call('admit', '99', f'speedbox-{protocols[0]}')[0], 0)
                        self.assertEqual(self.call('admit', '99', f'speedbox-{protocols[1]}')[0], 1)
                        with radius.transaction() as db:
                            db.execute('DELETE FROM pending')
                            db.execute('DELETE FROM sessions')

    def test_traffic_stays_monotonic_and_exhaustion_closes_the_session(self):
        attributes = {'ACCT_SESSION_ID': 'one', 'ACCT_STATUS_TYPE': 'Interim-Update', 'FRAMED_IP_ADDRESS': '10.96.2.2'}
        self.call('accounting', **attributes, ACCT_INPUT_OCTETS='750', ACCT_OUTPUT_OCTETS='300')
        self.call('accounting', **attributes, ACCT_INPUT_OCTETS='100', ACCT_OUTPUT_OCTETS='50')
        with radius.transaction() as db:
            self.assertEqual(radius.stats(db, self.now), {42: {'up': 780, 'down': 320, 'online': 1}})
            policy = radius.read_policy()
            self.assertEqual([row['user_id'] for row in radius.expired_sessions(db, policy, self.now)], [42])
            self.assertEqual(radius.session_rates(db, policy, self.now), {'10.96.2.2': ('l2tp', 1250000)})
        self.assertEqual(self.call('authorize'), (1, ''))

    def test_presence_is_read_only_and_counts_both_protocols_together(self):
        self.account['protocols'] = ('ikev2', 'l2tp')
        self.publish()
        for protocol in ('ikev2', 'l2tp'):
            self.call('accounting', nas=f'speedbox-{protocol}', ACCT_SESSION_ID=protocol, ACCT_STATUS_TYPE='Start')
        db_path = self.account_path.with_name('sessions.sqlite3')
        self.assertEqual(radius.read_online(db_path, self.now), {42: 2})
        self.call('accounting', nas='speedbox-l2tp', ACCT_SESSION_ID='l2tp', ACCT_STATUS_TYPE='Stop')
        self.assertEqual(radius.read_online(db_path, self.now), {42: 1})
        self.assertEqual(radius.read_online(db_path, self.now + radius.SESSION_TTL), {})
        self.assertEqual(radius.read_online(db_path, self.now), {42: 1})

    def test_stop_confirms_shutdown_before_clearing_session_and_returning_final_usage(self):
        owner = 'a' * 32
        (self.account_path.parent / 'owner').write_text(owner)
        self.call('accounting', ACCT_SESSION_ID='final', ACCT_STATUS_TYPE='Start', ACCT_INPUT_OCTETS='88')
        request = {'action': 'stop', 'policy': {'owner': owner}}
        self.enterContext(patch.object(host, 'ROOT', self.account_path.parent))
        self.enterContext(patch.object(radius, 'DB', self.account_path.with_name('sessions.sqlite3')))
        self.enterContext(patch.object(host, 'stop'))
        run = self.enterContext(patch.object(host, 'run'))
        for code, text in [(0, 'active'), (3, 'activating'), (1, '')]:
            run.return_value = subprocess.CompletedProcess([], code, text)
            with self.assertRaises(ValueError):
                host.process(request)
            self.assertEqual(radius.read_online(radius.DB, self.now), {42: 1})
        run.return_value = subprocess.CompletedProcess([], 3, 'inactive')
        final = host.process(request)
        self.assertTrue(final['stopped'])
        self.assertEqual(final['accounts'][42], {'up': 118, 'down': 20, 'online': 0})
        self.assertEqual(host.process(request), final)

    def test_account_changes_do_not_reload_services_and_certificate_reload_is_retried(self):
        root = self.account_path.parent
        for mod, key, value in [(host, 'ROOT', root), (host, 'ETC', root / 'etc'), (host, 'SWAN', root / 'etc/swanctl'),
                                (radius, 'POLICY', self.account_path), (radius, 'DB', root / 'sessions.sqlite3')]:
            self.enterContext(patch.object(mod, key, value))
        atomic = host.atomic
        self.enterContext(patch.object(host, 'atomic', side_effect=lambda path, *args:
                                       atomic(path, *args) if root in path.parents else False))
        for name in ('install', 'configure_swanctl_apparmor', 'configure_loopback_xfrm', 'sync_rates',
                     'radius_configuration', 'write_units', 'ppp_radius'):
            self.enterContext(patch.object(host, name, return_value=False))
        self.enterContext(patch.object(host.os, 'chown'))
        self.enterContext(patch.object(host.os, 'fchown'))
        self.enterContext(patch.object(host.grp, 'getgrnam')).return_value.gr_gid = os.getgid()
        self.enterContext(patch.object(host.l2tp_gateway, 'render', return_value={}))
        self.enterContext(patch.object(host, 'ports', return_value=(1812, 1813)))
        self.enterContext(patch.object(host, 'active', side_effect=lambda unit:
                                       unit in (host.IKE, host.AUTH, host.PPP, host.RELAY, host.SWEEP + '.timer')))
        cert = self.enterContext(patch.object(host, 'prepare_certificates', side_effect=[False, True, False]))
        run = self.enterContext(patch.object(host, 'run'))
        ctl = self.enterContext(patch.object(host, 'swanctl'))
        common = {'listen': '192.0.2.1', 'dns': ['1.1.1.1']}
        policy = {'policy_version': 2, 'radius_secret': 'a' * 64, 'owner': '1' * 32,
                  'accounts': [self.account | {'protocols': ['l2tp', 'ikev2']}],
                  'ikev2': common | {'hostname': 'ipsec.example.test', 'network': '10.96.1.0/24'},
                  'l2tp': common | {'network': '10.96.2.0/24', 'psk': '123456', 'sa_relay': True}}
        host.apply(policy)
        run.reset_mock()
        policy['accounts'][0]['quota'] = 250
        host.apply(policy)
        self.assertEqual(radius.read_policy()['accounts']['42']['quota'], 250)
        run.assert_not_called()
        cert.assert_called_once()
        policy['ikev2']['certificate'] = {'cert_content': 'replacement'}
        ctl.side_effect = [subprocess.CalledProcessError(1, 'swanctl'), None]
        with self.assertRaises(subprocess.CalledProcessError):
            host.apply(policy)
        self.assertTrue((root / 'apply-pending.json').exists())
        host.apply(policy)
        self.assertFalse((root / 'apply-pending.json').exists())
        self.assertEqual([call.args[0] for call in ctl.call_args_list], ['--load-all', '--load-all'])
        self.assertFalse(any(call.args[:2] == ('systemctl', 'restart') for call in run.call_args_list))

    def test_autonomous_policy_preserves_limits_without_panel(self):
        self.account.update(protocols=['ikev2','l2tp'], expires=self.now + 3*86400)
        policy = {'policy_version': 2, 'accounts': {'42': self.account}}
        self.account_path.write_text(json.dumps(policy))
        self.now += 2*86400
        for protocol in ('ikev2','l2tp'):
            self.assertEqual(self.call('authorize', nas='speedbox-'+protocol)[0], 0)
        self.call('accounting', port='5', ACCT_SESSION_ID='alpha', ACCT_STATUS_TYPE='Start')
        self.assertEqual(self.call('admit', port='1', nas='speedbox-ikev2')[0], 1)
        (self.account_path.parent / 'routing.json').write_text('{}')
        with patch.object(host, 'ROOT', self.account_path.parent), patch.object(host, 'run') as command, \
                patch.object(host, 'sync_rates'), patch.object(host.time, 'time', return_value=self.now):
            host.enforce()
            command.assert_not_called()
        with radius.transaction() as db:
            self.assertFalse(radius.eligible(db, policy, 42, self.account['expires']))
            for changes in [{'quota': 0}, {'banned': True}]:
                self.assertFalse(radius.eligible(db, dict(policy, accounts={'42': self.account | changes}), 42, self.now))
            self.assertFalse(radius.eligible(db, {'valid_until': self.now, 'accounts': policy['accounts']}, 42, self.now))

    def test_lost_stop_requires_two_complete_absence_samples(self):
        self.account['protocols'] = ['ikev2', 'l2tp']
        self.publish()
        for i, protocol in enumerate(('ikev2','l2tp')):
            nas = 'speedbox-' + protocol
            self.call('accounting', port='8', nas=nas, ACCT_SESSION_ID=str(i),
                      ACCT_STATUS_TYPE='Start', FRAMED_IP_ADDRESS='10.1.1.2')
            with patch.object(radius, 'DB', self.account_path.with_name('sessions.sqlite3')), \
                    patch.object(host, 'native_sessions') as native:
                native.side_effect = ValueError('incomplete')
                host.reconcile_sessions(self.now+10)
                host.reconcile_sessions(self.now+25)
                self.assertEqual(self.call('admit', port='6')[0], 1)
                native.side_effect = None
                native.return_value = {}
                host.reconcile_sessions(self.now+40)
                self.assertEqual(self.call('admit', port='6')[0], 1)
                native.return_value = {'8': {'10.1.1.2'}}
                host.reconcile_sessions(self.now+55)
                native.return_value = {}
                host.reconcile_sessions(self.now+70)
                self.assertEqual(self.call('admit', port='6')[0], 1)
                host.reconcile_sessions(self.now+85)
                self.assertEqual(self.call('admit', port='6')[0], 0)
            with radius.transaction() as db:
                db.execute('DELETE FROM pending')

    def test_rekey_and_late_accounting_cannot_release_active_slot(self):
        self.account['protocols'] = ['ikev2','l2tp']
        self.publish()
        data = dict(nas='speedbox-ikev2',port='17', ACCT_SESSION_ID='ike',
                    ACCT_STATUS_TYPE='Interim-Update', FRAMED_IP_ADDRESS='10.1.1.2')
        self.call('accounting', **data)
        with patch.object(radius, 'DB', self.account_path.with_name('sessions.sqlite3')), \
                patch.object(host, 'native_sessions', return_value={'18': {'10.1.1.2'}}) as inventory:
            host.reconcile_sessions(self.now+20)
            host.reconcile_sessions(self.now+35)
            self.assertEqual(self.call('admit', port='2')[0], 1)
            inventory.return_value = {}
            host.reconcile_sessions(self.now+50)
            def interim(protocol):
                self.now += 62
                self.call('accounting', **data)
                return {}
            inventory.side_effect = interim
            host.reconcile_sessions(self.now+65)
            self.assertEqual(self.call('admit', port='2')[0], 1)

    def test_native_listings_and_malformed_reply(self):
        with patch.object(host, 'swanctl') as ctl:
            ctl.return_value.stdout = 'list-sa event {speedbox-ikev2 {uniqueid=17 version=2 state=ESTABLISHED remote-vips=[10.96.1.2]}}'
            self.assertEqual(host.native_sessions('ikev2'), {'17':{'10.96.1.2'}})
            ctl.return_value.stdout = 'list-sa event {speedbox-ikev2 {uniqueid=17 version=2 '
            with self.assertRaises(ValueError):
                host.native_sessions('ikev2')
        with patch.object(host, 'run') as cmd:
            cmd.return_value.stdout = json.dumps([{'ifname':'lo'}, {'ifname':'ppp9', 'addr_info':[{'peer':'10.96.2.2/32'}]}])
            self.assertEqual(host.native_sessions('l2tp'), {'9':{'10.96.2.2'}})

    def test_meter_upgrade_preview_and_late_stop_are_idempotent(self):
        path = self.account_path.with_name('sessions.sqlite3')
        data = dict(ACCT_SESSION_ID='one', ACCT_STATUS_TYPE='Interim-Update', ACCT_INPUT_OCTETS='35')
        self.call('accounting', **data)
        with radius.transaction() as db:
            for name in ('meter_start','meter_delta'):
                db.execute('DROP TRIGGER ' + name)
            db.execute('DROP TABLE meter')
        self.assertEqual(radius.snapshot(path,self.now)['accounts'][42]['up'],65)
        radius.initialize()
        radius.initialize()
        self.assertEqual(radius.snapshot(path,self.now,True), {'online':{42:1},'usage':{42:85},'protocol_counts':{'ikev2':0,'l2tp':1}})
        self.call('accounting', **(data | {'ACCT_STATUS_TYPE':'Stop','ACCT_INPUT_OCTETS':'40'}))
        self.call('accounting', **data)
        with radius.transaction() as db:
            radius.update_baseline(db,{42:self.account | {'up':70}})
            radius.update_baseline(db,{42:self.account | {'up':70}})
        self.assertEqual(radius.snapshot(path,self.now,True), {'online':{},'usage':{42:90},'protocol_counts':{'ikev2':0,'l2tp':0}})

    def test_live_capacity_is_per_protocol_and_shared_quota_survives_revocation(self):
        path = self.account_path.with_name('sessions.sqlite3')
        with radius.transaction() as db:
            db.executemany('INSERT INTO sessions VALUES (?,?,?,?,?,?,?,?,?)',
                           ((proto, str(i), str(i), i+100, '', 10, 20, self.now, 1)
                            for proto in ('ikev2','l2tp') for i in range(4000)))
            self.assertFalse(radius.admit(db, self.account, 42, 'l2tp', '5000', self.now, 4000))
            db.execute("UPDATE sessions SET active=0 WHERE protocol='l2tp' AND session='3999'")
            self.assertTrue(radius.admit(db, self.account, 42, 'l2tp', '5000', self.now, 4000))
            self.assertFalse(radius.admit(db, self.account, 43, 'l2tp', '5001', self.now, 4000))
            self.assertFalse(radius.admit(db, self.account, 43, 'ikev2', '5001', self.now, 4000))
        sample = radius.snapshot(path, self.now, True)
        self.assertEqual(sample['protocol_counts'], {'ikev2':4000, 'l2tp':3999})
        self.assertEqual(sample['usage'][100], 60)
        self.assertEqual(sample['online'][100], 2)
        self.call('accounting', ACCT_SESSION_ID='old', ACCT_STATUS_TYPE='Start')
        self.account_path.write_text(json.dumps({'policy_version':2,'accounts':{}}))
        self.assertEqual(self.call('authorize')[0], 1)
        for sid in ('old','old','unknown'):
            self.call('accounting', ACCT_SESSION_ID=sid, ACCT_STATUS_TYPE='Stop', ACCT_INPUT_OCTETS='37')
        self.assertEqual(radius.snapshot(path, self.now)['accounts'][42], {'up':67, 'down':20, 'online':0})

    def test_index_never_authorizes_a_superseded_generation(self):
        with patch.object(radius, 'POLICY', self.account_path), patch.object(radius.os, 'chown'):
            with patch.object(host.os, 'fchown'):
                host.publish_accounts({'policy_version':2, 'l2tp':{'network':'10.96.0.0/20'}},
                                      {42:self.account}, os.getgid())
            with patch.object(radius, 'read_policy', side_effect=AssertionError('full policy scan')):
                self.assertEqual(self.call('authorize')[0], 0)
                self.assertEqual(self.call('authorize', USER_NAME='unknown')[0], 1)
                self.assertEqual(radius.lookup('sb-42')['capacity'], {'l2tp':4000})
            self.account_path.write_text(json.dumps({'policy_version':2,'accounts':{}}))
            self.assertEqual(self.call('authorize')[0], 1)

    def test_country_budget_is_shared_by_live_ipsec_sessions(self):
        self.account.update(speed=1, speed_kbps=333, limit=2, protocols=['l2tp','ikev2'])
        self.publish()
        for i, proto in enumerate(['l2tp','ikev2'], 2):
            self.call('accounting', str(i), 'speedbox-'+proto, ACCT_SESSION_ID=str(i),
                      ACCT_STATUS_TYPE='Start', FRAMED_IP_ADDRESS=f'10.96.2.{i}')
        with radius.transaction() as db:
            rates = radius.session_rates(db, radius.read_policy(), self.now)
        self.assertEqual(rates, {'10.96.2.2': ('l2tp',20813), '10.96.2.3': ('ikev2',20812)})
        with patch.object(host, 'firewall_rule') as rule:
            host.rate_rules(rates.items(), 'add')
            self.assertEqual(4,rule.call_count)
            self.assertIn('20813b/s',rule.call_args_list[0].args[3])
            self.assertIn('20812b/s',rule.call_args_list[3].args[3])

    def test_pre_country_journal_is_read_as_megabits(self):
        with patch.object(host, 'ROOT', self.account_path.parent), patch.object(host,'firewall_rule') as rule:
            (host.ROOT/'rates.json').write_text(json.dumps({'rules':[['10.96.2.2',['l2tp',1]]],
                'boot':Path('/proc/sys/kernel/random/boot_id').read_text().strip(), 'pending':False}))
            host.sync_rates({'10.96.2.2': ('l2tp',62500)}, {'l2tp':{'network':'10.96.2.0/24'}})
            self.assertIn('125000b/s',rule.call_args_list[0].args[3])
            self.assertIn('62500b/s',rule.call_args_list[-1].args[3])

    def test_changed_speed_changes_only_two_directions_and_recovers_after_failure(self):
        routing = {'ikev2': {'network':'10.96.0.0/20'}}
        rates = {f'10.96.{i // 256}.{i % 256}': ('ikev2', 10) for i in range(1,4001)}
        with patch.object(host, 'ROOT', self.account_path.parent), patch.object(host, 'firewall_rule') as rule:
            host.sync_rates(rates, routing)
            self.assertEqual(rule.call_count, 8000)
            rule.reset_mock()
            rates['10.96.0.1'] = ('ikev2', 5)
            host.sync_rates(rates, routing)
            self.assertEqual(rule.call_count, 4)
            rule.reset_mock()
            host.sync_rates(rates, routing)
            rule.assert_not_called()
            rule.side_effect = OSError('interrupted')
            rates['10.96.0.1'] = ('ikev2', 20)
            with self.assertRaises(OSError):
                host.sync_rates(rates, routing)
            rule.reset_mock()
            rule.side_effect = None
            host.sync_rates(rates, routing)
            self.assertEqual(rule.call_count, 8002)
            journal = host.ROOT / 'rates.json'
            journal.write_text(json.dumps(json.loads(journal.read_text()) | {'boot': 'previous'}))
            rule.reset_mock()
            host.sync_rates(rates, routing)
            self.assertEqual(rule.call_count, 8000)

    def test_host_routes_checked_before_new_pool_is_applied(self):
        policy = {'l2tp':{'network':'10.96.0.0/20'}}
        with patch.object(host, 'run') as command:
            command.return_value.stdout = json.dumps([{'dst':'default'}, {'dst':'10.96.11.0/24'}])
            with self.assertRaisesRegex(ValueError, 'overlaps'):
                host.check_new_pools(policy, self.account_path.with_name('missing'))
            command.return_value.stdout = json.dumps([{'dst':'default'}, {'dst':'10.96.16.0/24'}])
            host.check_new_pools(policy, self.account_path.with_name('missing'))

    def test_gateway_rejects_overlapping_pools_before_touching_the_host(self):
        policy = {
            'valid_until': self.now + 120, 'radius_secret': 'a' * 64, 'accounts': [self.account],
            'ikev2': {'hostname': 'vpn.example.test', 'listen': '192.0.2.10',
                      'network': '10.96.2.0/24', 'dns': ['1.1.1.1']},
            'l2tp': {'listen': '192.0.2.10', 'network': '10.96.2.0/24', 'path': 'direct',
                     'dns': ['1.1.1.1'], 'sa_relay': True, 'psk': 'b' * 64},
        }
        with self.assertRaisesRegex(ValueError, 'pools overlap'):
            host.validate(policy)
        policy['ikev2']['network'] = '10.96.1.0/24'
        swanctl, accounts = host.validate(policy)
        self.assertIn('auth = eap-radius', swanctl)
        self.assertEqual(accounts[42], self.account)


if __name__ == '__main__':
    unittest.main()
