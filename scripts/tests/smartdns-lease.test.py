"""Deterministic outages and authenticated deliveries through the ordinary DNS authorization boundary."""
import copy
import hashlib
import io
import json
from pathlib import Path
import sys
import subprocess
import tempfile
import time
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import host
from host import AccessPolicy
import smart_lease as lease
from smart_discovery import address_selector, qualifies, selector


IP = '192.0.2.7'
USER = 'a' * 64
RELAY = 'b' * 64
TOKEN = hashlib.sha256(USER.encode()).hexdigest()
RELAY_TOKEN = hashlib.sha256(RELAY.encode()).hexdigest()


class OrdinaryLeaseTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.path = self.root / 'policy.json'
        self.guard = self.root / lease.GUARD
        self.base = int(time.time())
        self.wall, self.ticks, self.boot, self.trusted = self.base, 500, 'boot-one', True
        self.initial = self.policy()
        self.publish(self.initial)
        self.restart()

    def policy(self, *, seconds=3600, expiry=None, rows=True):
        entry = {'ip': IP, 'subject': 1, 'token_hash': TOKEN, 'expires': expiry or self.base + 9000,
                 'verified_until': self.base + 9000, 'generation': 'c' * 32}
        return {'owner': 'a' * 36, 'access_issued_at': self.wall * 1_000_000,
                'valid_until': self.wall + 180, 'dns_lease': {'version': 1, 'until': self.wall + seconds},
                'access': [entry] if rows else [], 'config': {'domains': []}, 'resolver': {'site': 'iran'},
                'relay_token_hash': RELAY_TOKEN, 'gaming_service': True, 'gaming_proxy': {'revision': '1'},
                'tls_proxy': {'revision': '2'}, 'gaming_exit_grants': {'test': 'new'}}

    @staticmethod
    def write(path, data, _group=None):
        tmp = path.with_suffix('.tmp')
        tmp.write_bytes(data)
        tmp.replace(path)

    def publish(self, policy, *, swap=True):
        lease.publish(policy, self.path, self.write, 0, now=self.wall, ticks=self.ticks, boot=self.boot)
        if swap:
            self.write(self.path, lease.encoded(policy))

    def restart(self):
        clock = lease.LeaseClock(self.guard, wall=lambda: self.wall, ticks=lambda: self.ticks,
                                 boot=self.boot, synced=lambda: self.trusted)
        self.access = AccessPolicy(self.path, clock=clock)

    def advance(self, seconds):
        self.wall += seconds
        self.ticks += seconds

    def test_versioned_doh_tokens_cannot_cross_accounts_or_network_families(self):
        self.advance(1)
        data = self.policy()
        old = data['access'][0]
        other = '7' * 64
        ipv6 = '2001:4860:abcd::1'
        old.update(token_hash=None, bound_token_hash=TOKEN)
        data['access'].append(dict(old, subject=2, ip=ipv6, bound_token_hash=hashlib.sha256(other.encode()).hexdigest()))
        self.publish(data)
        self.restart()
        for addr, token, accepted in [(IP, USER, True), (ipv6, other, True), (IP, other, False),
                (ipv6, USER, False), ('2001:4860:abcd::2', other, False), (None, USER, False)]:
            self.assertEqual(self.access.allows(addr, token), accepted)
        self.assertEqual(self.access.read()['access'][0]['token_hash'], TOKEN)
        self.assertIsNone(json.loads(self.path.read_bytes())['access'][0]['token_hash'])
        data['access_issued_at'] += 1
        data['access'].append(dict(old, subject=3, ip='8.7.6.5'))
        self.publish(data)
        self.assertFalse(self.access.allows(IP, USER))
        self.assertFalse(self.access.allows('8.7.6.5', USER))
        self.assertTrue(self.access.allows(ipv6, other))

    def test_stopped_management_allows_only_known_dns_until_absolute_boundary(self):
        self.assertTrue(self.access.allows(IP, None))
        self.advance(179)
        self.assertIsNotNone(self.access.grant(IP))
        self.advance(1)
        self.assertTrue(self.access.allows(IP, None))
        self.assertTrue(self.access.allows(IP, USER))
        self.assertFalse(self.access.allows(None, USER))
        self.assertTrue(self.access.allows_relay(RELAY))
        self.assertFalse(self.access.allows_relay(USER))
        self.assertFalse(self.access.allows_relay(RELAY, pilot=True))
        self.assertFalse(self.access.allows('192.0.2.8', None))
        self.assertFalse(self.access.allows(None, 'e' * 64))
        self.assertIsNone(self.access.grant(IP))
        data = self.access.read()
        self.assertFalse(data['gaming_exit_grants'])
        self.assertNotIn('gaming_proxy', data)
        self.assertNotIn('tls_proxy', data)
        self.assertFalse(qualifies(data, {'subject': 1, 'transport': 'ip',
            'selector': selector(address_selector(IP), 'c' * 32)}, self.wall))
        self.assertEqual(self.access.status()['state'], 'ordinary_only')
        self.advance(3419)
        self.restart()
        self.assertTrue(self.access.allows(IP, None))
        self.assertEqual(self.access.status()['ordinary_seconds_remaining'], 1)
        self.advance(1)
        self.assertFalse(self.access.allows(IP, None))
        self.assertFalse(self.access.allows_relay(RELAY))
        self.assertEqual(self.access.status()['state'], 'expired')

    def test_account_expiry_and_central_shorter_policy(self):
        self.advance(1)
        self.publish(self.policy(seconds=600, expiry=self.wall + 210))
        self.advance(209)
        self.assertTrue(self.access.allows(IP, None))
        self.advance(1)
        self.assertFalse(self.access.allows(IP, None))
        self.assertFalse(self.access.allows(None, USER))
        self.assertEqual(self.access.status()['ordinary_seconds_remaining'], 390)
        self.advance(390)
        self.assertFalse(self.access.allows_relay(RELAY))
        for duration in (179, 3601):
            with self.assertRaisesRegex(ValueError, 'deadline'):
                self.publish(self.policy(seconds=duration))

    def test_signed_revocation_recovery_and_process_restart(self):
        self.advance(500)
        self.assertTrue(self.access.allows(IP, None))
        revoke = self.policy(rows=False)
        self.publish(revoke)
        self.assertFalse(self.access.allows(IP, None))
        self.restart()
        self.assertFalse(self.access.allows(None, USER))
        self.write(self.path, lease.encoded(self.initial))
        self.assertEqual(self.access.status()['state'], 'receipt_invalid')
        self.assertFalse(self.access.allows(IP, None))
        self.advance(1)
        restored = self.policy()
        restored['access'][0]['generation'] = 'd' * 32
        self.publish(restored)
        self.assertTrue(self.access.allows(IP, None))
        self.assertEqual(self.access.grant(IP)['generation'], 'd' * 32)

    def test_partial_commit_reordering_and_idempotent_redelivery(self):
        self.access.read()
        previous_receipt = (self.root / lease.SEAL).read_bytes()
        self.advance(10)
        self.publish(self.initial)
        self.assertEqual(previous_receipt, (self.root / lease.SEAL).read_bytes())
        revoked = self.policy(rows=False)
        self.publish(revoked, swap=False)
        self.assertFalse(self.access.allows(IP, None))
        self.restart()
        self.assertFalse(self.access.allows(IP, None))
        with self.assertRaisesRegex(ValueError, 'stale'):
            self.publish(self.initial)
        with self.assertRaisesRegex(ValueError, 'conflict'):
            self.publish(self.policy(rows=True))
        self.publish(revoked)
        self.assertFalse(self.access.allows(IP, None))

    def test_broken_receipt_policy_and_downgrade_fail_closed(self):
        self.access.read()
        tampered = copy.deepcopy(self.initial)
        tampered['access'][0]['expires'] += 1000
        self.write(self.path, lease.encoded(tampered))
        self.assertFalse(self.access.allows(IP, None))
        legacy = {k: v for k, v in self.initial.items() if k != 'dns_lease'}
        with self.assertRaisesRegex(ValueError, 'downgrade'):
            self.publish(legacy)
        self.write(self.path, lease.encoded(legacy))
        self.restart()
        self.assertFalse(self.access.allows(IP, None))
        self.write(self.root / lease.SEAL, b'broken')
        self.assertFalse(self.access.allows(IP, None))
        self.advance(20)
        self.publish(self.policy())
        self.assertTrue(self.access.allows(IP, None))

    def test_running_listener_fails_closed_and_recovers_after_a_torn_policy(self):
        self.assertTrue(self.access.allows(IP, None))
        self.write(self.path, b'{')
        self.assertFalse(self.access.allows(IP, None))
        self.assertEqual(self.access.status()['state'], 'receipt_invalid')
        self.advance(20)
        self.publish(self.policy())
        self.assertTrue(self.access.allows(IP, None))

    def test_boot_without_trusted_time_waits_and_never_restarts_deadline(self):
        self.advance(600)
        self.assertTrue(self.access.allows(IP, None))
        self.boot, self.ticks, self.trusted = 'boot-two', 2, False
        self.restart()
        self.assertFalse(self.access.allows(IP, None))
        self.assertEqual(self.access.status()['state'], 'clock_untrusted')
        self.trusted = True
        self.advance(5)
        self.assertTrue(self.access.allows(IP, None))
        self.assertEqual(self.access.status()['ordinary_seconds_remaining'], 2995)
        self.advance(2995)
        self.assertFalse(self.access.allows(IP, None))
        self.restart()
        self.assertFalse(self.access.allows(IP, None))

    def test_clock_steps_latch_until_fresh_management(self):
        for change in (-90, 90):
            self.advance(20)
            self.publish(self.policy())
            self.assertTrue(self.access.allows(IP, None))
            self.wall += change
            self.assertFalse(self.access.allows(IP, None))
            self.wall -= change
            self.restart()
            self.assertFalse(self.access.allows(IP, None))
            self.advance(10)
            self.publish(self.policy())
            self.assertTrue(self.access.allows(IP, None))

    def test_corrupt_checkpoint_recovers_only_on_later_authenticated_renewal(self):
        self.assertTrue(self.access.allows(IP, None))
        self.guard.write_text('broken')
        self.restart()
        self.assertFalse(self.access.allows(IP, None))
        self.advance(20)
        self.publish(self.policy())
        self.assertTrue(self.access.allows(IP, None))

    def test_refresh_acknowledges_only_the_window_supported_by_the_installed_engine(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            path = root / 'policy.json'
            issued = int(time.time())
            data = {'owner': 'a' * 36, 'access': [], 'doh_host': None, 'doh_port': 443, 'valid_until': issued + 180,
                    'config': {'upstream': '1.1.1.1', 'upstream_port': 53, 'domains': []}, 'helper_hash': 'older'}
            self.write(path, lease.encoded(data))
            def refresh(revision):
                fields = {'owner': data['owner'], 'access': [], 'access_issued_at': revision,
                          'valid_until': issued + 180, 'dns_lease': {'version': 1, 'until': issued + 3600}}
                request = json.dumps({'action': 'refresh_access', 'policy': fields})
                with patch.object(sys, 'stdin', io.StringIO(request)):
                    return host.handle_operation()
            with patch.multiple(host, ROOT=root, POLICY=path, STATS=root / 'runtime', UNIT_FILE=root / 'unit', OPERATION_LOCK=root / 'lock', write=self.write):
                self.assertEqual(refresh(issued * 1_000_000), {'refreshed': True})
                stored = json.loads(path.read_bytes())
                stored['helper_hash'] = hashlib.sha256(Path(host.__file__).read_bytes()).hexdigest()
                self.write(path, lease.encoded(stored))
                expected = {'refreshed': True, 'ordinary_until': issued + 3600}
                self.assertEqual(refresh(issued * 1_000_000 + 1), expected)
                activity = {'a' * 24: issued - 1}
                self.write(host.STATS, lease.encoded({'updated_at': issued, 'activity': activity,
                    'network_binding': host.binding_identity(stored, stored['helper_hash'])}))
                self.assertEqual(refresh(issued * 1_000_000 + 2), expected | {'doh_network_binding': 1,
                    'activity': {'at': issued, 'seen': activity}})
                published = json.loads(path.read_bytes())
                addresses = ['9.9.9.9', '9.9.9.10']
                published['primary_dns_address'], published['secondary_dns_address'] = addresses
                self.write(path, lease.encoded(published))
                # Old runtime report, same helper hash, different ingress topology.
                self.assertEqual(refresh(issued * 1_000_000 + 3), expected)
                identity = host.binding_identity(published, stored['helper_hash'])
                self.write(host.STATS, lease.encoded({'updated_at': issued, 'network_binding': identity}))
                self.assertEqual(refresh(issued * 1_000_000 + 4), expected | {'doh_network_binding': 1, 'ingress_addresses': []})
                self.write(host.STATS, lease.encoded({'updated_at': issued, 'network_binding': identity,
                    'ingress_listeners': {addresses[0]: {'doh': False}, addresses[1]: {'doh': True}}}))
                self.assertEqual(refresh(issued * 1_000_000 + 5), expected | {'doh_network_binding': 1, 'ingress_addresses': addresses})
                self.write(host.STATS, lease.encoded({'updated_at': issued, 'network_binding': identity,
                    'ingress_listeners': {addresses[0]: 'damaged', addresses[1]: {'doh': 'false'}}}))
                self.assertEqual(refresh(issued * 1_000_000 + 6), expected | {'doh_network_binding': 1, 'ingress_addresses': []})


                published = json.loads(path.read_bytes())
                published.update(profile_doh_443=True, doh_host='dns.example.org', doh_port=2083)
                self.write(path, lease.encoded(published))
                front = {'host': published['doh_host'], 'addresses': addresses, 'errors': {}}
                self.write(host.STATS, lease.encoded({'updated_at': issued, 'network_binding': identity, 'profile_443': front}))
                self.assertEqual(refresh(issued * 1_000_000 + 7), expected)
                identity = host.binding_identity(published, stored['helper_hash'])
                self.write(host.STATS, lease.encoded({'updated_at': issued, 'network_binding': identity, 'profile_443': front}))
                self.assertEqual(refresh(issued * 1_000_000 + 8), expected | {'doh_network_binding': 1,
                    'profile_443': front | {'checked_at': issued}, 'ingress_addresses': []})
                self.write(host.STATS, lease.encoded({'updated_at': issued - 46, 'network_binding': identity, 'profile_443': front}))
                self.assertEqual(refresh(issued * 1_000_000 + 9), expected)

    def test_failed_topology_apply_considers_the_accepted_generation(self):
        for failure, port in [('daemon-reload', 443), ('restart', 443), ('restart', 444)]:
            with self.subTest(failure=failure, port=port), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                path, unit = root / 'policy.json', root / 'unit'
                now = int(time.time())
                original = {'owner': 'a' * 36, 'access_issued_at': now * 1_000_000, 'valid_until': now + 180,
                    'dns_lease': {'version': 1, 'until': now + 3600}, 'doh_host': None, 'doh_port': 443,
                    'binds': ['192.0.2.2'], 'config': {'upstream': '1.1.1.1', 'upstream_port': 53, 'domains': []},
                    'access': [{'ip': '9.8.7.6', 'expires': now + 8000, 'token_hash': None}]}
                lease.publish(original, path, self.write, 0)
                self.write(path, lease.encoded(original))
                unit.write_bytes(b'old unit')
                new = original | {'access_issued_at': original['access_issued_at'] + 1, 'access': [], 'doh_port': port}
                failed = False

                def command(*args, **kwargs):
                    nonlocal failed
                    if not failed and args[:2] == ('systemctl', failure):
                        failed = True
                        raise subprocess.CalledProcessError(1, args)

                with patch.multiple(host, ROOT=root, POLICY=path, UNIT_FILE=unit, write=self.write,
                        listen_addresses=lambda: original['binds'], install_requirements=lambda: 0, run=command), \
                        patch.object(host.os, 'chown'), self.assertRaises(subprocess.CalledProcessError):
                    host.apply(new, original)
                self.assertEqual(unit.read_bytes(), b'old unit')
                saved = json.loads(path.read_bytes())
                self.assertEqual(saved['doh_port'], 443)
                self.assertEqual(AccessPolicy(path).allows('9.8.7.6', None), failure == 'daemon-reload')
                self.assertEqual(bool(lease.load_seal(root).get('stopped')), port != 443)
                if failure == 'restart':
                    self.assertFalse(saved['access'])

    def test_separate_engine_processes_read_the_same_offline_deadline(self):
        # Use real Linux boot time, independent Python processes and persistent files.
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'policy.json'
            now = int(time.time())
            policy = self.policy()
            policy.update(access_issued_at=(now - 240) * 1_000_000, valid_until=now - 60,
                          dns_lease={'version': 1, 'until': now + 3360})
            lease.publish(policy, path, self.write, 0, now=now - 240, ticks=lease.uptime() - 240)
            self.write(path, lease.encoded(policy))
            program = ('import json,sys; from pathlib import Path; sys.path.insert(0,sys.argv[1]); '
                       'from host import AccessPolicy; p=AccessPolicy(Path(sys.argv[2])); '
                       'print(json.dumps([p.allows(sys.argv[3], None),p.status()]))')
            def process():
                result = subprocess.check_output([sys.executable, '-c', program, str(Path(lease.__file__).parent), str(path), IP])
                allowed, status = json.loads(result)
                return allowed, status['state'], status['ordinary_until']
            expected = (True, 'ordinary_only', now + 3360)
            self.assertEqual(process(), expected)
            self.assertEqual(process(), expected)
            policy.update(access=[], access_issued_at=now * 1_000_000, valid_until=now + 180,
                          dns_lease={'version': 1, 'until': now + 3600})
            lease.publish(policy, path, self.write, 0)
            self.write(path, lease.encoded(policy))
            self.assertEqual(process(), (False, 'renewed', now + 3600))

    def test_expired_generation_cannot_reappear_on_a_later_boot(self):
        self.advance(3600)
        self.assertFalse(self.access.allows(IP, None))
        self.boot, self.ticks = 'next-boot', 5
        self.wall -= 120
        self.restart()
        self.assertEqual(self.access.status()['state'], 'expired')
        self.assertFalse(self.access.allows(IP, None))

    def test_stop_persists_until_newer_full_apply(self):
        self.advance(5)
        lease.suspend(self.path, self.initial['owner'], self.wall * 1_000_000, self.write, 0)
        self.restart()
        self.assertFalse(self.access.allows(IP, None))
        with self.assertRaisesRegex(ValueError, 'stopped'):
            self.publish(self.policy())
        self.advance(3)
        active = self.policy()
        with self.assertRaisesRegex(ValueError, 'stopped'):
            self.publish(active)
        lease.publish(active, self.path, self.write, 0, now=self.wall, ticks=self.ticks, boot=self.boot, resume=True)
        self.write(self.path, lease.encoded(active))
        self.assertTrue(self.access.allows(IP, None))

    def test_guard_detects_rollback_even_when_old_complete_files_are_restored(self):
        old_seal = (self.root / lease.SEAL).read_bytes()
        self.advance(20)
        self.publish(self.policy(rows=False))
        self.assertFalse(self.access.allows(IP, None))
        self.write(self.root / lease.SEAL, old_seal)
        self.write(self.path, lease.encoded(self.initial))
        self.restart()
        self.assertFalse(self.access.allows(IP, None))
        self.assertEqual(self.access.status()['state'], 'clock_or_generation_blocked')


if __name__ == '__main__':
    unittest.main()
