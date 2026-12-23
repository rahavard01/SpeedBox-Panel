import hashlib
import json
import sqlite3
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'smartdns'))
import knowledge_catalog as catalog

LICENSE = json.loads((Path(catalog.__file__).parent / 'knowledge-seed.json').read_bytes())['license_text'].encode()


def varint(value):
    result = bytearray()
    while value >= 128:
        result.append((value & 127) | 128)
        value >>= 7
    result.append(value)
    return bytes(result)


def field(number, value):
    if isinstance(value, int):
        return varint(number << 3) + varint(value)
    value = value.encode() if isinstance(value, str) else value
    return varint((number << 3) | 2) + varint(len(value)) + value


def list_entry(tag, rules):
    group = field(1, tag)
    for kind, value, attrs in rules:
        rule = field(1, kind) + field(2, value)
        for key, field_number, typed in attrs:
            rule += field(3, field(1, key) + field(field_number, typed))
        group += field(2, rule)
    return field(1, group)


def snapshot(extra='play.new-publisher.net'):
    rows = [list_entry(f'UNREVIEWED-{i}', [(2, f'publisher{i}.net', [])]) for i in range(60)]
    game = [(3, extra, [('mobile', 2, 1), ('rank', 3, 9)]), (0, 'new-publisher', []),
            (1, r'^login\d+\.new-publisher\.net$', []), (2, 'owned.new-publisher.net', [])]
    rows.append(list_entry('NEW-PUBLISHER', game))
    rows.append(list_entry('CATEGORY-GAMES', [game[0], game[-1]]))
    return b''.join(rows)


def origin(payload, *, date='20261209110047', version='a' * 40, license_text=LICENSE, digest=None):
    address = catalog.ASSETS + date + '/dlc.dat'
    release = {'tag_name': date, 'target_commitish': version, 'published_at': '2026-12-09T12:00:00Z', 'assets': [
        {'name': 'dlc.dat', 'digest': 'sha256:' + (digest or hashlib.sha256(payload).hexdigest()),
         'size': len(payload), 'browser_download_url': address}]}

    def fetch(url, limit):
        if url == catalog.RELEASE:
            return json.dumps(release).encode()
        if url == address:
            return payload
        if url.endswith('/' + version + '/LICENSE'):
            return license_text
        raise AssertionError(url)

    return fetch


class KnowledgeTest(unittest.TestCase):
    def test_compiled_v2fly_preserves_groups_all_types_and_attributes(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            ready = catalog.refresh(directory, origin(snapshot()), 100)
            self.assertEqual((ready['status'], ready['groups'], ready['rows']), ('ready', 62, 66))
            values = ['play.new-publisher.net', 'child.play.new-publisher.net', 'auth.owned.new-publisher.net', 'publisher59.net']
            result = catalog.lookup(directory, values, include_patterns=True)
            self.assertIn(['full', 'category-games', [['mobile', True], ['rank', 9]]], result['matches'][values[0]])
            self.assertIn(['keyword', 'new-publisher', []], result['matches'][values[1]])
            self.assertFalse(any(row[0] == 'full' for row in result['matches'][values[1]]))
            self.assertIn(['domain', 'category-games', []], result['matches'][values[2]])
            self.assertIn(['domain', 'unreviewed-59', []], result['matches'][values[3]])
            self.assertEqual(result['patterns'][0][0], r'^login\d+\.new-publisher\.net$')
            with sqlite3.connect(directory / (ready['sha256'] + '.sqlite3')) as index:
                self.assertEqual(index.execute('SELECT license FROM origin').fetchone()[0].encode(), LICENSE)

    def test_search_finds_the_full_catalog_by_domain_or_group_with_stable_pagination(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            catalog.refresh(directory, origin(snapshot()), 100)
            def find(query, offset=0, limit=41, exclude=()):
                return catalog.search(directory, {'q': query, 'offset': offset, 'limit': limit, 'exclude': list(exclude)})['rows']

            first = find('unreviewed-', limit=40)
            second = find('unreviewed-', offset=40)
            self.assertEqual(len(first), 40)
            self.assertEqual(len(second), 20)
            self.assertTrue(set(first).isdisjoint(second))
            self.assertIn(('publisher59.net', 'unreviewed-59', 2), find('publisher59.net'))
            self.assertIn(('owned.new-publisher.net', 'category-games', 2), find('login.owned.new-publisher.net'))
            matches = find('category-games', exclude=['owned.new-publisher.net'])
            self.assertEqual(matches, [('play.new-publisher.net', 'category-games', 3)])
            self.assertIn(('new-publisher', 'new-publisher', 0), find('new-publisher'))

    def test_inventory_pagination_counts_concrete_domains_and_hides_generic_group_labels(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            rows = b''.join([snapshot(), list_entry('CATEGORY-ENTERTAINMENT', [
                (2, 'stream.example.net', []), (0, 'unrelated-keyword', [])]),
                list_entry('PUBG', [(3, 'pubg.com', [])]), list_entry('CATEGORY-GAMES-EXTRA', [(2, 'pubg.com', [])])])
            catalog.refresh(directory, origin(rows), 100)
            def find(query, offset=0, limit=20):
                return catalog.search(directory, {'q': query, 'offset': offset, 'limit': limit, 'exclude': [], 'inventory': True})

            self.assertEqual(find('entertainment')['rows'], [('stream.example.net', None, 2)])
            self.assertEqual(find('unrelated-keyword')['total'], 0)
            self.assertEqual(find('pubg')['rows'], [('pubg.com', 'pubg', 3)])
            self.assertEqual(find('pubg')['total'], 1)
            self.assertEqual(find('unreviewed-', 50)['total'], 60)
            self.assertEqual(len(find('unreviewed-', 50)['rows']), 10)

    def test_update_replaces_the_active_index_and_retains_it_on_outage_or_bad_checksum(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            old = origin(snapshot())
            initial = catalog.refresh(directory, old, 100)
            self.assertEqual(catalog.refresh(directory, old, 200)['checked_at'], 100)
            self.assertEqual(catalog.refresh(directory, old, 100000)['checked_at'], 100000)
            second_date = '20261210110047'
            new = snapshot('second.new-publisher.net')
            next_version = catalog.refresh(directory, origin(new, date=second_date, version='b' * 40), 200000)
            self.assertNotEqual(initial['sha256'], next_version['sha256'])
            self.assertTrue((directory / (initial['sha256'] + '.sqlite3')).is_file())
            manifest = (directory / catalog.CURRENT).read_bytes()

            def unavailable(*unused):
                raise OSError('offline')

            for fetch, message in [(unavailable, 'knowledge_fetch_or_parse_failed'), (old, 'knowledge_release_regression'),
                                   (origin(new, date=second_date, digest='c' * 64), 'knowledge_checksum_mismatch'),
                                   (origin(new, date=second_date, license_text=b'other'), 'knowledge_source_license_changed')]:
                result = catalog.refresh(directory, fetch, 300000)
                self.assertEqual((result['status'], result['error']), ('degraded', message))
                self.assertEqual((directory / catalog.CURRENT).read_bytes(), manifest)
                self.assertIn(['full', 'category-games', [['mobile', True], ['rank', 9]]],
                              catalog.lookup(directory, ['second.new-publisher.net'])['matches']['second.new-publisher.net'])

    def test_same_release_repairs_corruption_offline_and_rolls_back_to_verified_predecessor(self):
        def offline(*_):
            raise OSError('offline')
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            previous = catalog.refresh(root, origin(snapshot()), 100)
            payload = snapshot('login.second.net')
            current = catalog.refresh(root, origin(payload, date='20261210110047', version='b' * 40), 100000)
            path = root / (current['sha256'] + '.sqlite3')
            with sqlite3.connect(path) as db:
                db.execute('DROP INDEX catalog_lookup')
            self.assertEqual(catalog.lookup(root, ['absent.net'])['status'], 'unavailable')
            repaired = catalog.refresh(root, offline, 200000)
            self.assertEqual((repaired['status'], repaired['sha256'], repaired['installed_at']),
                             ('degraded', current['sha256'], 200000))
            self.assertEqual(repaired['published_at'], current['published_at'])
            self.assertNotEqual(repaired['published_at'], repaired['tag_time'])
            self.assertEqual((repaired['last_attempt_at'], repaired['last_successful_check_at']), (200000, 100000))
            self.assertEqual(repaired['index_sha256'], catalog.file_hash(path))
            result = catalog.lookup(root, ['absent.net'])
            self.assertEqual((result['status'], result['matches']['absent.net']), ('ready', []))
            path.write_bytes(b'damaged index')
            (root / (current['sha256'] + '.dat')).write_bytes(b'damaged archive')
            restored = catalog.refresh(root, offline, 300000)
            self.assertEqual(restored['sha256'], previous['sha256'])
            self.assertEqual(catalog.lookup(root, ['play.new-publisher.net'])['status'], 'ready')

    def test_invalid_protobuf_never_publishes_a_partial_index(self):
        cases = [b'\x0a\xff\xff', b'\x0a\x20x', snapshot() + list_entry('new-publisher', []),
                 list_entry('bad-kind', [(9, 'invalid.net', [])]), b'\x00']
        for payload in cases:
            with self.subTest(payload=payload[:20]), tempfile.TemporaryDirectory() as temp:
                directory = Path(temp)
                outcome = catalog.refresh(directory, origin(payload), 100)
                self.assertEqual(outcome['status'], 'failed')
                self.assertFalse((directory / catalog.CURRENT).exists())
                self.assertEqual(list(directory.glob('*.sqlite3')), [])

    def test_live_index_query_holds_its_budget_and_validates_asset_origin(self):
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            catalog.refresh(directory, origin(snapshot()), 100)
            with self.assertRaisesRegex(ValueError, 'knowledge_lookup_bounds'):
                catalog.lookup(directory, ['a.net'] * 257)
        release = json.loads(origin(snapshot())(catalog.RELEASE, 4096))
        release['assets'][0]['browser_download_url'] = 'https://unrelated.example/dlc.dat'
        with self.assertRaisesRegex(ValueError, 'knowledge_invalid_release'):
            catalog.release_asset(json.dumps(release).encode())


if __name__ == '__main__':
    unittest.main()
