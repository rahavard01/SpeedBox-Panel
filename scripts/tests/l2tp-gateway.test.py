import subprocess
import sys
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'ipsec'))
import l2tp_gateway as gateway


class L2tpGatewayTest(unittest.TestCase):
    def setUp(self):
        self.policy = {'listen': '192.0.2.10', 'network': '10.96.2.0/24', 'dns': ['1.1.1.1', '8.8.8.8']}

    def test_config_keeps_the_backend_private_and_protects_before_start(self):
        files = gateway.render(self.policy)
        backend = files[f'{gateway.CONFIG}/xl2tpd.conf']
        self.assertIn('listen-addr = 127.0.0.1', backend)
        self.assertIn(f'port = {gateway.PRIVATE_PORT}', backend)
        self.assertIn('force userspace = yes', backend)
        self.assertIn('ip range = 10.96.2.2-10.96.2.254', backend)
        options = files[f'{gateway.CONFIG}/options.l2tpd']
        self.assertIn('require-mschap-v2\nrefuse-pap', options)
        self.assertIn('plugin radius.so', options)
        private_unit = files['/etc/systemd/system/speedbox-xl2tpd.service']
        self.assertIn('ExecStartPre=/usr/bin/test -s /etc/speedbox-ipsec/radiusclient.conf', private_unit)
        unit = files['/etc/systemd/system/speedbox-l2tp-relay.service']
        self.assertIn('BindsTo=speedbox-xl2tpd.service', unit)
        self.assertIn('ExecStartPre=/usr/bin/python3 /opt/speedbox-ipsec/current/l2tp_gateway.py protect 192.0.2.10', unit)

    def test_wide_pool_is_split_across_independent_private_workers(self):
        files = gateway.render(self.policy | {'network': '10.96.16.0/20'})
        unit = files['/etc/systemd/system/speedbox-l2tp-relay.service']
        self.assertIn('--backends 16', unit)
        self.assertIn('LimitNOFILE=16384', unit)
        for i in range(16):
            worker = 'xl2tpd' + (f'-{i}' if i else '')
            config = files[f'{gateway.CONFIG}/{worker}.conf']
            self.assertIn(f'port = {21701+i}', config)
            self.assertIn(f'ip range = 10.96.{16+i}.2-10.96.{16+i}.254', config)
            self.assertIn(f'speedbox-{worker}.service', unit)
            service = files[f'/etc/systemd/system/speedbox-{worker}.service']
            self.assertIn(f'-C /run/speedbox-l2tp{worker[6:]}/xl2tpd.control', service)
            self.assertIn('PartOf=speedbox-l2tp-relay.service', service)

    def test_port_relay_binds_to_loopback_with_the_same_ipsec_firewall(self):
        files = gateway.render({**self.policy, 'listen': '127.0.0.1', 'path': 'port-relay'})
        unit = files['/etc/systemd/system/speedbox-l2tp-relay.service']
        self.assertIn('protect 127.0.0.1 --path port-relay', unit)
        self.assertIn('--listen 127.0.0.1 --path port-relay --backend-port 21701', unit)
        for chain, arguments in gateway.firewall_rules('127.0.0.1', 'port-relay'):
            self.assertIn(chain, ('INPUT', 'OUTPUT'))
            self.assertIn('127.0.0.1/32', arguments)
            self.assertEqual(arguments[arguments.index('--pol') + 1], 'none')

    def test_dual_ingress_protects_both_addresses_before_relay_starts(self):
        files = gateway.render(self.policy | {'listeners': ['192.0.2.10', '127.0.0.1']})
        unit = files['/etc/systemd/system/speedbox-l2tp-relay.service']
        self.assertIn('protect 192.0.2.10 --path direct', unit)
        self.assertIn('protect 127.0.0.1 --path port-relay', unit)
        self.assertIn('--listen 192.0.2.10 --listen 127.0.0.1 --backend-port 21701', unit)

    def test_invalid_values_are_rejected(self):
        for bad in [
            {'listen': '0.0.0.0'}, {'listen': '2001:db8::1'}, {'listen': '127.0.0.1'},
            {'network': '192.0.2.0/24'}, {'network': '10.96.2.1/24'},
            {'dns': '1.1.1.1'}, {'dns': ['2001:db8::1']},
        ]:
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                gateway.render({**self.policy, **bad})

    def test_firewall_checks_both_directions_and_inserts_only_missing_rule(self):
        runner = Mock(side_effect=[
            subprocess.CompletedProcess([], 0),
            subprocess.CompletedProcess([], 1),
            subprocess.CompletedProcess([], 0),
        ])
        with patch.object(gateway, 'verify_marks') as probe:
            gateway.protect(self.policy['listen'], runner=runner)
        probe.assert_called_once()
        inbound, outbound, inserted = [call.args[0] for call in runner.call_args_list]
        self.assertEqual(inbound[:6], ['iptables', '-w', '5', '-C', 'INPUT', '-d'])
        self.assertIn('--dport', inbound)
        self.assertEqual(outbound[:6], ['iptables', '-w', '5', '-C', 'OUTPUT', '-s'])
        self.assertIn('--sport', outbound)
        for command in (inbound, outbound):
            self.assertIn('192.0.2.10/32', command)
            self.assertIn('1701', command)
            self.assertEqual(command[command.index('--pol') + 1], 'none')
            self.assertEqual(command[-2:], ['-j', 'DROP'])
        self.assertEqual(inserted, ['iptables', '-w', '5', '-I', 'OUTPUT', '1', *outbound[5:]])

    def test_firewall_errors_prevent_relay_start(self):
        runner = Mock(return_value=subprocess.CompletedProcess(['iptables'], 4))
        with patch.object(gateway, 'verify_marks'), self.assertRaises(subprocess.CalledProcessError):
            gateway.protect(self.policy['listen'], runner=runner)
        runner.assert_called_once()

    def test_unsupported_packet_marks_prevent_firewall_changes(self):
        runner = Mock()
        with patch.object(gateway, 'verify_marks', side_effect=PermissionError), self.assertRaises(PermissionError):
            gateway.protect(self.policy['listen'], runner=runner)
        runner.assert_not_called()


if __name__ == '__main__':
    unittest.main()
