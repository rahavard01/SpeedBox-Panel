import os
import subprocess
import tempfile
import unittest
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[1] / 'smartdns/runtime-prerequisites.sh'


class RuntimePrerequisitesTest(unittest.TestCase):
    def run_check(self, scope, state):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            commands = {
                'python': '[[ "$*" != *"import location"* && "$*" != *"import dns.asyncquery"* ]] || test -f "$TEST_INSTALLED"',
                'apt-get': 'printf "%s\n" "$*" >> "$TEST_LOG"\n'
                           'if [[ "$*" == *"--simulate"* ]]; then printf "%s\n" "$TEST_PLAN"; fi\n'
                           'if [[ "$*" == *" -qy "* ]]; then touch "$TEST_INSTALLED"; fi',
                'apt-cache': 'printf "  Candidate: 1.2-test\n"',
                'dpkg-query': '[[ "$TEST_STATE" != broken ]] || printf "install ok installed"',
                'id': 'printf "0\n"',
            }
            for name, content in commands.items():
                path = directory / name
                path.write_text('#!/bin/bash\n' + content + '\n')
                path.chmod(0o700)
            installed, log = directory / 'installed', directory / 'apt.log'
            if state == 'healthy':
                installed.touch()
            env = os.environ | {'PATH': f'{directory}:/usr/bin:/bin', 'TEST_STATE': state,
                                'TEST_INSTALLED': str(installed), 'TEST_LOG': str(log),
                                'TEST_PLAN': 'Inst core [1] (2)' if state == 'upgrade' else 'Inst new (1.2-test)'}
            run = subprocess.run(['bash', str(SCRIPT), scope, str(directory / 'python')],
                                 env=env, text=True, capture_output=True, timeout=5)
            return run, log.read_text() if log.exists() else ''

    def test_healthy_dependency_does_not_use_apt(self):
        run, log = self.run_check('panel', 'healthy')
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(log, '')

    def test_package_scopes_use_only_their_own_dependency(self):
        for scope, package, excluded in [('panel', 'python3-location', 'dnspython'), ('smartdns-host', 'python3-dnspython', 'location')]:
            with self.subTest(scope=scope):
                run, log = self.run_check(scope, 'missing')
                self.assertEqual(run.returncode, 0, run.stderr)
                self.assertIn(f'install {package}=1.2-test', log)
                self.assertNotIn(excluded, log)
                self.assertIn('--no-install-recommends', log)

    def test_upgrade_is_refused_before_install_and_broken_import_is_reported(self):
        run, log = self.run_check('panel', 'upgrade')
        self.assertNotEqual(run.returncode, 0)
        self.assertIn('Refusing package removal or upgrade', run.stderr)
        self.assertNotIn(' -qy ', log)
        broken, log = self.run_check('panel', 'broken')
        self.assertNotEqual(broken.returncode, 0)
        self.assertIn('installed but unusable', broken.stderr)
        self.assertEqual(log, '')


if __name__ == '__main__':
    unittest.main()
