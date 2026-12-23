import asyncio
import gzip
import hashlib
import io
import os
import sqlite3
import sys
import tempfile
import time
import unittest
from email.utils import formatdate
from pathlib import Path
from contextlib import closing
from types import SimpleNamespace
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import asn_catalog as catalog
import smart_networks as asn

ROW = b'8.1.2.0\t8.1.2.255\t64496\tZZ\tOld operator\n'


class DownloadTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.path = Path(directory.name) / 'data.gz'
        self.now = int(time.time())

    def download(self, modified_at, archive_at, *, clock=None, length=True):
        body = gzip.compress(ROW, mtime=archive_at)
        response = io.BytesIO(body)
        response.headers = {'Content-Length': str(len(body))} if length else {}
        if modified_at is not None:
            response.headers['Last-Modified'] = formatdate(modified_at, usegmt=True)
        deadline = 45 if clock else time.monotonic() + 10
        with patch.object(asn, 'build_opener', return_value=SimpleNamespace(open=lambda *args, **kwargs: response)):
            if clock:
                with patch.object(asn.time, 'monotonic', side_effect=clock):
                    return asn.download_archive(self.path, deadline)
            return asn.download_archive(self.path, deadline)

    def test_slow_download_gets_its_own_timeout(self):
        with self.assertRaisesRegex(asn.SnapshotError, 'download_timeout'):
            self.download(self.now, self.now, clock=[46])

    def test_source_age_uses_the_oldest_timestamp(self):
        source = self.download(self.now - 30, self.now - 60)
        self.assertEqual(source['source_modified_at'], self.now - 60)
        self.assertEqual(source['archive_sha256'], hashlib.sha256(self.path.read_bytes()).hexdigest())
        self.assertEqual(self.download(None, self.now)['source_modified_at'], self.now)

    def test_stale_gzip_cannot_be_refreshed_by_a_new_http_date(self):
        stale = self.now - asn.MAX_AGE - 1
        for header, gzip_date in ((self.now, stale), (stale, self.now)):
            with self.subTest(header=header, gzip_date=gzip_date):
                with self.assertRaises(asn.SnapshotError) as error:
                    self.download(header, gzip_date)
                self.assertEqual(error.exception.issue['code'], 'source_stale')
                self.assertEqual(error.exception.issue['source_modified_at'], stale)

    def test_missing_future_and_oversized_sources_are_rejected(self):
        with self.assertRaisesRegex(asn.SnapshotError, 'source_date_missing'):
            self.download(None, 0)
        with self.assertRaisesRegex(asn.SnapshotError, 'source_date_in_future'):
            self.download(self.now + asn.MAX_CLOCK_SKEW + 60, self.now)
        with patch.object(asn, 'MAX_ARCHIVE', 20):
            for content_length in (True, False):
                with self.subTest(content_length=content_length):
                    with self.assertRaisesRegex(asn.SnapshotError, 'download_size_limit'):
                        self.download(self.now, self.now, length=content_length)

    def test_builder_keeps_row_and_line_limits(self):
        options = {'source_modified_at': self.now, 'archive_sha256': 'a' * 64}
        with patch.object(asn, 'MAX_ROWS', 1):
            with self.assertRaisesRegex(asn.SnapshotError, 'build_row_limit'):
                asn.build(io.BytesIO(ROW * 2), self.path, time.monotonic() + 5, **options)
        with self.assertRaisesRegex(asn.SnapshotError, 'build_line_limit'):
            asn.build(io.BytesIO(b'a' * 1025), self.path.with_name('other'), time.monotonic() + 5, **options)


def build_fixture(directory, provider, source_at, digest):
    raw = directory / 'snapshot.sqlite3'
    row = asn.network_row(ROW, 1)
    result = asn.write_snapshot(iter([row]), raw, time.monotonic() + 5, provider, source_at, digest, minimum_rows=1)
    manifest = catalog.pack(raw, directory / 'bundle') | {'provider': provider, 'source_modified_at': source_at,
        'version': asn.dataset_version(provider, source_at, digest), 'archive_sha256': digest}
    return {'manifest': manifest, 'build': result}


class CatalogTest(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.now = int(time.time())
        self.calls = []
        self.errors = {}
        self.source_times = {'ipfire': self.now - 90, 'iptoasn': self.now - 60}
        self.digests = {'ipfire': 'a' * 64, 'iptoasn': 'b' * 64}

    async def worker(self, stage, budget, *args, **kwargs):
        provider = args[1] if stage == 'download' else args[0]
        self.calls.append((stage, provider, budget))
        if error := self.errors.get((provider, stage)):
            raise asn.SnapshotError(error)
        if stage == 'download':
            return {'archive_sha256': self.digests[provider], 'source_modified_at': self.source_times[provider]}
        return build_fixture(args[1], provider, self.source_times[provider], self.digests[provider])

    async def refresh(self):
        with patch.object(catalog, 'run_worker', side_effect=self.worker), patch.object(catalog.time, 'time', return_value=self.now):
            return await catalog.refresh(self.root)

    async def test_primary_uses_independent_deadlines_and_rechecks_after_one_day(self):
        result = await self.refresh()
        self.assertTrue(result['ready'])
        self.assertEqual(result['current']['provider'], 'ipfire')
        self.assertEqual(self.calls, [('download', 'ipfire', 45), ('build', 'ipfire', 300)])
        previous = result['current']
        self.assertEqual(result['next_attempt_at'], self.now + 86400)
        self.now += 86400
        self.source_times['ipfire'] = self.now
        result = await self.refresh()
        self.assertEqual(result['attempts'][0]['status'], 'unchanged')
        self.assertEqual(result['current'], previous)
        self.assertEqual(self.calls[-1], ('download', 'ipfire', 45))

    async def test_invalid_primary_automatically_publishes_backup_then_returns_to_primary(self):
        self.errors['ipfire', 'build'] = 'ipfire_signature_invalid'
        result = await self.refresh()
        self.assertEqual(result['attempts'][0]['error']['code'], 'ipfire_signature_invalid')
        self.assertEqual(result['current']['provider'], 'iptoasn')
        self.assertEqual(result['next_attempt_at'], self.now + 3600)
        self.now += 3600
        self.errors.clear()
        self.source_times['ipfire'] = self.now - 60
        recovered = await self.refresh()
        self.assertEqual(recovered['current']['provider'], 'ipfire')
        self.assertEqual(recovered['previous'], result['current'])
        self.assertEqual(len(list(self.root.glob('*.sqlite3.gz'))), 2)

    async def test_both_fail_and_retry_without_touching_last_valid_bundle(self):
        original = (await self.refresh())['current']
        path = catalog.bundle_path(self.root, original)
        old_bytes = path.read_bytes()
        self.now += 86400
        self.errors['ipfire', 'download'] = 'download_timeout'
        self.errors['iptoasn', 'download'] = 'source_stale'
        failed = await self.refresh()
        self.assertTrue(failed['ready'])
        self.assertEqual(failed['current'], original)
        self.assertEqual(path.read_bytes(), old_bytes)
        self.assertEqual(failed['next_attempt_at'], self.now + 300)
        count = len(self.calls)
        await self.refresh()
        self.assertEqual(len(self.calls), count)
        self.now += 300
        failed_again = await self.refresh()
        self.assertEqual(failed_again['next_attempt_at'], self.now + 600)
        self.now += asn.MAX_AGE
        self.assertFalse((await self.refresh())['ready'])
        self.assertEqual(path.read_bytes(), old_bytes)

    async def test_corrupt_bundle_is_rebuilt_from_same_archive(self):
        original = (await self.refresh())['current']
        path = catalog.bundle_path(self.root, original)
        path.write_bytes(b'\0' * original['bundle_bytes'])
        recovered = await self.refresh()
        self.assertTrue(recovered['ready'])
        self.assertEqual(recovered['current']['version'], original['version'])
        self.assertEqual(recovered['attempts'][0]['status'], 'published')

    async def test_blocked_worker_has_hard_stage_timeout(self):
        child = self.root / 'blocked.py'
        child.write_text('import time\ntime.sleep(10)\n')
        for stage in ('download', 'build'):
            with self.subTest(stage=stage):
                with self.assertRaisesRegex(asn.SnapshotError, f'{stage}_timeout'):
                    await asyncio.wait_for(asn.run_worker(stage, .1, script=str(child)), 2)


class HostSnapshotTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.state = self.root / 'host'
        self.state.mkdir()
        self.path = self.state / 'asn.sqlite3'
        self.now = int(time.time())
        self.manifest = build_fixture(self.root, 'ipfire', self.now, 'a' * 64)['manifest']

    def test_longest_prefix_wins_and_unknown_child_is_a_gap(self):
        ranges = [(4, 0, 256, 1), (4, 16, 24, None), (6, 8, 24, 21), (4, 24, 32, 2), (4, 64, 128, 3)]
        self.assertEqual(list(catalog.split_prefixes(ranges)), [
            (4, 0, 16, 1), (4, 24, 32, 2), (4, 32, 64, 1), (4, 64, 128, 3), (4, 128, 256, 1), (6, 8, 24, 21)])

    def test_bad_bundle_leaves_existing_bytes_then_valid_bundle_is_atomic(self):
        asn.build(io.BytesIO(ROW), self.path, time.monotonic() + 5, minimum_rows=1,
                  source_modified_at=self.now - 60, archive_sha256='b' * 64)
        old = self.path.read_bytes()
        wrong = self.manifest | {'bundle_sha256': 'c' * 64}
        with self.assertRaisesRegex(asn.SnapshotError, 'bundle_checksum'):
            with asn.verified_install(self.state, self.root / 'bundle', wrong):
                self.fail('Changed a verified host snapshot')
        self.assertEqual(self.path.read_bytes(), old)

        mismatched = self.manifest | {'archive_sha256': 'd' * 64,
            'version': asn.dataset_version('ipfire', self.now, 'd' * 64)}
        with self.assertRaisesRegex(asn.SnapshotError, 'database_manifest_mismatch'):
            with asn.verified_install(self.state, self.root / 'bundle', mismatched):
                self.fail('Accepted a file for a different version')
        self.assertEqual(self.path.read_bytes(), old)

        with asn.verified_install(self.state, self.root / 'bundle', self.manifest) as staged:
            self.assertEqual(self.path.read_bytes(), old)
            os.replace(staged, self.path)
        with closing(asn.Networks(self.path)) as network:
            self.assertEqual(network.status()['provider'], 'ipfire')
            self.assertEqual(network.status()['version'], self.manifest['version'])
            self.assertEqual(network.lookup('8.1.2.3'), (64496, 'Old operator'))
        self.assertEqual(list(self.state.iterdir()), [self.path])

    def test_local_file_timestamp_cannot_refresh_an_old_or_unverified_database(self):
        asn.build(io.BytesIO(ROW), self.path, time.monotonic() + 5, minimum_rows=1,
                  source_modified_at=self.now - asn.MAX_AGE - 1, archive_sha256='a' * 64)
        self.path.touch()
        with closing(asn.Networks(self.path)) as network:
            self.assertEqual(network.status()['state'], 'stale')
            self.assertIsNone(network.lookup('8.1.2.12'))
        with closing(sqlite3.connect(self.path)) as db:
            db.execute('DROP TABLE snapshot')
        with closing(asn.Networks(self.path)) as network:
            self.assertEqual(network.status()['state'], 'unverified')
            self.assertIsNone(network.lookup('8.1.2.12'))


if __name__ == '__main__':
    unittest.main()
