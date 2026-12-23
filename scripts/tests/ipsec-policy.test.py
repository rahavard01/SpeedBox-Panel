import importlib.util
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[1] / 'ipsec' / 'strongswan.py'
SPEC = importlib.util.spec_from_file_location('speedbox_ipsec', SCRIPT)
IPSEC = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(IPSEC)


class IpsecPolicy(unittest.TestCase):
    def test_combined_swanctl_policy_sets_independent_auth_and_forces_nat_t(self):
        config = IPSEC.render({
            'ikev2': {'hostname': 'ike.example.org', 'listen': '192.0.2.10', 'network': '10.96.1.0/24', 'dns': ['1.1.1.1']},
            'l2tp': {'listen': '192.0.2.10', 'path': 'port-relay', 'sa_relay': True, 'psk': 'a' * 64},
        })
        self.assertEqual(config.count('encap = yes'), 2)
        self.assertIn('auth = eap-radius', config)
        self.assertIn('mode = transport', config)
        self.assertIn('local_ts = dynamic[udp/1701]', config)
        self.assertIn('mark_out = %unique', config)
        self.assertIn('set_mark_in = %same', config)
        self.assertIn('unique = never', config)
        self.assertNotIn('port = 1701', config)

        ikev2, l2tp = [line.strip().split(' = ', 1)[1].split(',')
                      for line in config.splitlines() if line.strip().startswith('proposals = ')]
        ikev2_esp, l2tp_esp = [line.strip().split(' = ', 1)[1].split(',')
                              for line in config.splitlines() if line.strip().startswith('esp_proposals = ')]
        self.assertEqual(ikev2[0], 'aes256gcm16-prfsha256-ecp256')
        self.assertLess(ikev2.index('aes256-sha256-prfsha256-modp2048'),
                        ikev2.index('aes256-sha1-prfsha1-modp1024'))
        self.assertLess(l2tp.index('aes256-sha256-modp2048'), l2tp.index('aes128-sha1-modp1024'))
        self.assertEqual(l2tp_esp, ['aes256-sha1', 'aes128-sha1', 'aes256-sha256', 'aes128-sha256'])
        self.assertEqual(ikev2_esp[0], 'aes256gcm16')
        self.assertIn('aes256-sha1', ikev2_esp)

    def test_unprotected_relay_and_untrusted_config_fragments_are_rejected(self):
        with self.assertRaises(ValueError):
            IPSEC.render({'l2tp': {'listen': '192.0.2.10', 'path': 'port-relay', 'psk': 'a' * 64}})
        with self.assertRaises(ValueError):
            IPSEC.render({'ikev2': {'hostname': 'vpn.example.org\ninclude /tmp/other.conf', 'listen': '192.0.2.10',
                                  'network': '10.96.1.0/24', 'dns': ['1.1.1.1']}})

    def test_only_port_relay_can_listen_on_loopback(self):
        self.assertEqual(IPSEC.listen_address('127.0.0.1', 'port-relay'), '127.0.0.1')
        policy = {
            'ikev2': {'hostname': 'ike.example.org', 'listen': '127.0.0.1', 'path': 'port-relay',
                      'network': '10.96.1.0/24', 'dns': ['1.1.1.1']},
            'l2tp': {'listen': '127.0.0.1', 'path': 'port-relay', 'sa_relay': True, 'psk': 'a' * 64},
        }
        self.assertEqual(IPSEC.render(policy).count('local_addrs = 127.0.0.1'), 2)
        for path in ('direct', 'routed', 'invalid'):
            with self.subTest(path=path), self.assertRaises(ValueError):
                IPSEC.listen_address('127.0.0.1', path)


if __name__ == '__main__':
    unittest.main()
