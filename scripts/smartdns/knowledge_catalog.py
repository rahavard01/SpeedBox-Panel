"""Index the checksum-verified, upstream-compiled V2Fly GeoSiteList on the panel."""

import argparse
import fcntl
import hashlib
import json
import os
import re
import sqlite3
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from contextlib import closing
from datetime import datetime, timezone
from pathlib import Path

SOURCE = 'v2fly/domain-list-community'
RELEASE = f'https://api.github.com/repos/{SOURCE}/releases/latest'
ASSETS = f'https://github.com/{SOURCE}/releases/download/'
LICENSE = 'MIT'
LICENSE_DIGEST = 'b9d84a22870d3f21c91a4c6e410c9cc51d00902f5233ad0c84011479244bf7d2'
CURRENT = 'current-v2.json'
SHA = re.compile(r'[a-f0-9]{40}', re.ASCII)
DIGEST = re.compile(r'[a-f0-9]{64}', re.ASCII)
TAG = re.compile(r'[a-z0-9_!.-]{1,128}', re.ASCII)
NAME = re.compile(r'(?=.{3,253}$)(?:[a-z0-9-]{1,63}\.)+[a-z0-9-]{1,63}', re.ASCII)
DAY = 86400
MAX_ASSET = 24 * 1024 * 1024
MAX_GROUPS = 12000
MAX_RECORDS = 1500000


class ReleaseRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        target = urllib.parse.urlsplit(newurl)
        if (not req.full_url.startswith(ASSETS) or target.scheme != 'https' or target.port is not None
                or target.username is not None or target.hostname not in ('release-assets.githubusercontent.com', 'objects.githubusercontent.com')):
            raise ValueError('knowledge_unexpected_redirect')
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def receive(url, limit):
    request = urllib.request.Request(url, headers={'User-Agent': 'SpeedBox-SmartDNS-Knowledge/2'})
    with urllib.request.build_opener(ReleaseRedirect).open(request, timeout=10) as response:
        payload = response.read(limit + 1)
    if not 0 < len(payload) <= limit:
        raise ValueError('knowledge_download_size')
    return payload


def varint(data, start):
    value = 0
    for shift in range(0, 70, 7):
        if start >= len(data):
            break
        byte = data[start]
        start += 1
        if shift == 63 and byte > 1:
            break
        value |= (byte & 127) << shift
        if byte < 128:
            return value, start
    raise ValueError('knowledge_bad_protobuf')


def fields(data):
    position = 0
    while position < len(data):
        tag, position = varint(data, position)
        number, wire = tag >> 3, tag & 7
        if not number or wire not in (0, 1, 2, 5):
            raise ValueError('knowledge_bad_protobuf')
        if wire == 0:
            value, position = varint(data, position)
        else:
            width, position = varint(data, position) if wire == 2 else (8 if wire == 1 else 4, position)
            end = position + width
            if end > len(data):
                raise ValueError('knowledge_bad_protobuf')
            value, position = data[position:end], end
        yield number, wire, value


def decoded(value, size):
    if not isinstance(value, memoryview) or not 0 < len(value) <= size:
        raise ValueError('knowledge_invalid_row')
    return value.tobytes().decode('utf-8', 'strict')


def attribute(data):
    key, typed = '', None
    for n, wire, value in fields(data):
        if (n, wire) == (1, 2):
            key = decoded(value, 256)
        elif (n, wire) == (2, 0):
            typed = bool(value)
        elif (n, wire) == (3, 0):
            typed = value if value < (1 << 63) else value - (1 << 64)
    if not key:
        raise ValueError('knowledge_invalid_attribute')
    return key, typed


def domain(data):
    kind, value, attributes = 0, '', []
    for n, wire, item in fields(data):
        if (n, wire) == (1, 0):
            kind = item
        elif (n, wire) == (2, 2):
            value = decoded(item, 4096)
        elif (n, wire) == (3, 2):
            attributes.append(attribute(item))
    if kind not in (0, 1, 2, 3) or not value or len(attributes) > 64:
        raise ValueError('knowledge_invalid_row')
    return kind, value, json.dumps(attributes, ensure_ascii=False, separators=(',', ':'))


def geosite(data):
    groups = set()
    for n, wire, value in fields(memoryview(data)):
        if (n, wire) != (1, 2):
            continue
        tag, members = '', []
        for n, wire, item in fields(value):
            if (n, wire) == (1, 2):
                tag = decoded(item, 128).lower()
            elif (n, wire) == (2, 2):
                members.append(item)
                if len(members) > MAX_RECORDS:
                    raise ValueError('knowledge_transport_limit')
        if not TAG.fullmatch(tag) or tag in groups or len(groups) >= MAX_GROUPS:
            raise ValueError('knowledge_invalid_group')
        groups.add(tag)
        yield tag, members


def write_index(path, payload, license_text):
    groups = records = 0
    with closing(sqlite3.connect(path)) as db, db:
        db.executescript('''
            CREATE TABLE groups (tag TEXT PRIMARY KEY) WITHOUT ROWID;
            CREATE TABLE catalog (kind INTEGER, value TEXT, tag TEXT, attributes TEXT, lookup TEXT,
                                  PRIMARY KEY (kind, value, tag, attributes)) WITHOUT ROWID;
            CREATE TABLE origin (license TEXT NOT NULL);
        ''')
        db.execute('INSERT INTO origin VALUES (?)', (license_text,))
        db.executescript('BEGIN;')
        for tag, members in geosite(payload):
            groups += 1
            records += len(members)
            if records > MAX_RECORDS:
                raise ValueError('knowledge_transport_limit')
            db.execute('INSERT INTO groups VALUES (?)', (tag,))
            db.executemany('INSERT OR IGNORE INTO catalog VALUES (?, ?, ?, ?, ?)', (
                (kind, value, tag, attrs, value.lower()[:3] if kind == 0 else value.lower() if kind in (2, 3) else '')
                for kind, value, attrs in map(domain, members)
            ))
        if not groups or not records:
            raise ValueError('knowledge_catalog_empty')
        db.execute('CREATE INDEX catalog_lookup ON catalog(kind, lookup)')
        db.execute('ANALYZE')
    return groups, records


def file_hash(path):
    digest = hashlib.sha256()
    with path.open('rb') as source:
        for block in iter(lambda: source.read(131072), b''):
            digest.update(block)
    return digest.hexdigest()


def check_index(path, expected_groups):
    uri = path.resolve().as_uri() + '?mode=ro&immutable=1'
    with closing(sqlite3.connect(uri, uri=True)) as db:
        if (db.execute('PRAGMA quick_check').fetchone() != ('ok',)
                or db.execute("SELECT name FROM pragma_index_info('catalog_lookup') ORDER BY seqno").fetchall() != [('kind',), ('lookup',)]
                or db.execute('SELECT count(*) FROM groups').fetchone()[0] != expected_groups
                or not db.execute('SELECT 1 FROM catalog INDEXED BY catalog_lookup LIMIT 1').fetchone()
                or hashlib.sha256(db.execute('SELECT license FROM origin').fetchone()[0].encode()).hexdigest() != LICENSE_DIGEST):
            raise ValueError('knowledge_index_invalid')


def read_current(directory, manifest=CURRENT, *, full=False):

    try:
        path = directory / manifest
        if path.stat().st_size > 4096:
            return {}
        data = json.loads(path.read_bytes())
        if (data['schema'] == 2 and data['source'] == SOURCE and data['license'] == LICENSE
                and re.fullmatch(r'[0-9]{14}', data['release']) and type(data['checked_at']) is int
                and type(data['groups']) is int and 0 < data['groups'] <= MAX_GROUPS
                and type(data['rows']) is int and 0 < data['rows'] <= MAX_RECORDS
                and DIGEST.fullmatch(data['sha256']) and SHA.fullmatch(data['version'])
                and (directory / (data['sha256'] + '.sqlite3')).is_file()):
            index = directory / (data['sha256'] + '.sqlite3')
            state = index.stat()
            if not DIGEST.fullmatch(data.get('index_sha256', '')):
                return {}
            if full or [state.st_size, state.st_mtime_ns, state.st_ino] != data.get('file_stamp'):
                if file_hash(index) != data['index_sha256']:
                    return {}
                check_index(index, data['groups'])
            return data
    except (OSError, ValueError, KeyError, TypeError, sqlite3.Error):
        pass
    return {}


def atomic_json(path, value):
    atomic_bytes(path, json.dumps(value, separators=(',', ':')).encode())


def commit_file(source, target):
    os.replace(source, target)
    directory = os.open(target.parent, os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def atomic_bytes(path, value):
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.catalog-', delete=False) as output:
        temp = Path(output.name)
        try:
            output.write(value)
            output.flush()
            os.fsync(output.fileno())
            commit_file(temp, path)
        finally:
            temp.unlink(missing_ok=True)


def release_asset(raw):
    data = json.loads(raw)
    tag, revision = data['tag_name'], data['target_commitish']
    asset = next((item for item in data['assets'] if item['name'] == 'dlc.dat'), {})
    digest = asset.get('digest', '')
    if (data.get('draft') or data.get('prerelease') or not re.fullmatch(r'[0-9]{14}', tag) or not SHA.fullmatch(revision)
            or not isinstance(digest, str) or not digest.startswith('sha256:') or not DIGEST.fullmatch(digest[7:])
            or not 0 < asset.get('size', 0) <= MAX_ASSET or asset.get('browser_download_url') != ASSETS + tag + '/dlc.dat'):
        raise ValueError('knowledge_invalid_release')
    published = data.get('published_at')
    if published is not None:
        source_time = datetime.fromisoformat(published.replace('Z', '+00:00'))
        if source_time.tzinfo is None:
            raise ValueError('knowledge_invalid_release')
        published = int(source_time.timestamp())
    return tag, revision, digest[7:], asset['size'], published


def install_index(directory, payload, license_text, current, now):
    with tempfile.NamedTemporaryFile(dir=directory, prefix='.catalog-', delete=False) as handle:
        temp = Path(handle.name)
    try:
        groups, rows = write_index(temp, payload, license_text)
        if groups * 2 < current.get('groups', 0) or rows * 2 < current.get('rows', 0):
            raise ValueError('knowledge_catalog_regression')
        check_index(temp, groups)
        digest = file_hash(temp)
        with temp.open('rb') as handle:
            os.fsync(handle.fileno())
        index = directory / (current['sha256'] + '.sqlite3')
        commit_file(temp, index)
        state = index.stat()
        return current | {'groups': groups, 'rows': rows, 'index_sha256': digest,
                          'file_stamp': [state.st_size, state.st_mtime_ns, state.st_ino], 'installed_at': now, 'updated_at': now}
    finally:
        temp.unlink(missing_ok=True)


def record_attempt(directory, data, now):
    info = {'last_attempt_at': now, 'last_successful_check_at': data.get('checked_at'),
            'refresh_status': data['status'], 'refresh_error': data.get('error')}
    try:
        atomic_json(directory / 'refresh-status.json', info)
    except OSError:
        pass
    return data | info


def refresh(directory, fetch=receive, now=None, force=False):
    now = int(time.time()) if now is None else now
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    with (directory / 'refresh.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return {'status': 'already_running'}
        previous = read_current(directory)
        if previous and not force and 0 <= now - previous['checked_at'] < DAY:
            return {'status': 'current', **previous}
        previous = read_current(directory, full=True)
        if not previous:
            # The compressed upstream asset is small. Retaining it permits offline same-version repair.
            try:
                meta = json.loads((directory / CURRENT).read_bytes())
                digest = meta['sha256']
                if (meta.get('schema') != 2 or meta.get('source') != SOURCE or meta.get('license') != LICENSE
                        or not SHA.fullmatch(meta['version']) or not re.fullmatch(r'[0-9]{14}', meta['release'])
                        or type(meta.get('checked_at')) is not int or not DIGEST.fullmatch(digest)):
                    raise ValueError('knowledge_invalid_manifest')
                archive = directory / (digest + '.dat')
                if archive.stat().st_size > MAX_ASSET or file_hash(archive) != digest:
                    raise ValueError('knowledge_checksum_mismatch')
                license_text = (directory / 'LICENSE').read_bytes()
                if hashlib.sha256(license_text).hexdigest() != LICENSE_DIGEST:
                    raise ValueError('knowledge_source_license_changed')
                previous = install_index(directory, archive.read_bytes(), license_text.decode(), meta, now)
                atomic_json(directory / CURRENT, previous)
            except (OSError, ValueError, KeyError, TypeError, sqlite3.Error):
                previous = read_current(directory, 'previous-v2.json', full=True)
                if previous:
                    atomic_json(directory / CURRENT, previous)
        try:
            tag, revision, digest, size, published = release_asset(fetch(RELEASE, 256 * 1024))
            tag_time = int(datetime.strptime(tag, '%Y%m%d%H%M%S').replace(tzinfo=timezone.utc).timestamp())
            if previous and tag < previous['release']:
                raise ValueError('knowledge_release_regression')
            if digest == previous.get('sha256') and revision == previous.get('version'):
                previous.update(checked_at=now, published_at=published, tag_time=tag_time, release=tag)
                atomic_json(directory / CURRENT, previous)
                return record_attempt(directory, {'status': 'current', **previous}, now)
            public_license = fetch(f'https://raw.githubusercontent.com/{SOURCE}/{revision}/LICENSE', 16384)
            if hashlib.sha256(public_license).hexdigest() != LICENSE_DIGEST:
                raise ValueError('knowledge_source_license_changed')
            payload = fetch(ASSETS + tag + '/dlc.dat', size)
            if len(payload) != size or hashlib.sha256(payload).hexdigest() != digest:
                raise ValueError('knowledge_checksum_mismatch')
            current = {'schema': 2, 'source': SOURCE, 'license': LICENSE, 'version': revision, 'release': tag,
                       'sha256': digest, 'checked_at': now, 'published_at': published, 'tag_time': tag_time,
                       'groups': previous.get('groups', 0), 'rows': previous.get('rows', 0)}
            current = install_index(directory, payload, public_license.decode(), current, now)
            atomic_bytes(directory / (digest + '.dat'), payload)
            atomic_bytes(directory / 'LICENSE', public_license)
            if previous and previous['sha256'] != digest:
                atomic_json(directory / 'previous-v2.json', previous)
            atomic_json(directory / CURRENT, current)
            retain = {digest, previous.get('sha256')}
            for pattern in ('*.sqlite3', '*.dat'):
                for old in directory.glob(pattern):
                    if old.stem not in retain and DIGEST.fullmatch(old.stem):
                        old.unlink(missing_ok=True)
            return record_attempt(directory, {'status': 'ready', **current}, now)
        except (ValueError, OSError, KeyError, TypeError, sqlite3.Error) as error:
            code = str(error) if str(error).startswith('knowledge_') else 'knowledge_fetch_or_parse_failed'
            return record_attempt(directory, {'status': 'degraded' if previous else 'failed', 'error': code, **previous}, now)


def lookup(directory, names, include_patterns=False):
    current = read_current(directory)
    if not current:
        return {'status': 'unavailable', 'error': 'knowledge_index_unavailable', 'matches': {}}
    if not isinstance(names, list) or len(names) > 256 or any(not isinstance(name, str) for name in names):
        raise ValueError('knowledge_lookup_bounds')
    result = {}
    uri = (directory / (current['sha256'] + '.sqlite3')).resolve().as_uri() + '?mode=ro&immutable=1'
    with closing(sqlite3.connect(uri, uri=True)) as db:
        for name in dict.fromkeys(names):
            if not NAME.fullmatch(name):
                continue
            labels = name.split('.')
            suffixes = ['.'.join(labels[i:]) for i in range(len(labels))]
            anchors = {name[i:i+length] for length in (1, 2, 3) for i in range(len(name) - length + 1)}
            values = ','.join('?' for _ in suffixes)
            keys = ','.join('?' for _ in anchors)
            rows = db.execute(f'''SELECT kind, tag, attributes FROM catalog
                WHERE (kind = 3 AND lookup = ?) OR (kind = 2 AND lookup IN ({values}))
                OR (kind = 0 AND lookup IN ({keys}) AND instr(?, lower(value)) > 0)
                ORDER BY kind DESC LIMIT 256''', (name, *suffixes, *sorted(anchors), name))
            result[name] = [[('keyword', 'regexp', 'domain', 'full')[kind], tag, json.loads(attrs)] for kind, tag, attrs in rows]
        patterns = list(db.execute('SELECT value, tag, attributes FROM catalog WHERE kind = 1 LIMIT 2049')) if include_patterns else []
    return {'status': 'ready', 'matches': result, 'patterns': patterns if len(patterns) <= 2048 else [], 'patterns_limited': len(patterns) > 2048}


def search(directory, data):
    current = read_current(directory)
    if not current:
        return {'status': 'unavailable', 'rows': [], 'total': 0}
    query, offset, limit = data['q'], data['offset'], data['limit']
    inventory = data.get('inventory', False)
    if not isinstance(query, str) or len(query) > 180 or not 0 <= offset <= 1600000 or not 1 <= limit <= 500:
        raise ValueError('knowledge_search_bounds')
    exclude = data['exclude']
    if not isinstance(exclude, list) or any(not isinstance(name, str) for name in exclude):
        raise ValueError('knowledge_search_exclusions')
    uri = (directory / (current['sha256'] + '.sqlite3')).resolve().as_uri() + '?mode=ro&immutable=1'
    condition = """(instr(lower(value), ?) > 0 OR instr(lower(tag), ?) > 0
        OR (kind = 2 AND substr(?, -length(value) - 1) = '.' || value))
        AND NOT EXISTS (SELECT 1 FROM omitted WHERE name = value)"""
    group = 'MIN(tag)'
    if inventory:
        condition = "kind IN (2, 3) AND value GLOB '*.*' AND value NOT GLOB '*[^a-zA-Z0-9.-]*' AND " + condition
        # The tags used for matching can be general categories. Only known game or platform names
        # are used as the visible group.
        owners = json.loads(Path(__file__).with_name('gaming-domains.json').read_bytes())['owners']
        group = 'MIN(CASE WHEN tag IN (' + ','.join('?' for _ in owners) + ') THEN tag END)'
    with closing(sqlite3.connect(uri, uri=True)) as db:
        db.execute('CREATE TEMP TABLE omitted (name TEXT PRIMARY KEY) WITHOUT ROWID')
        db.executemany('INSERT OR IGNORE INTO omitted VALUES (?)', ((name,) for name in exclude))
        params = (query, query, query)
        rows = db.execute(f"""SELECT value, {group}, MAX(kind) FROM catalog
            WHERE {condition} GROUP BY value ORDER BY value LIMIT ? OFFSET ?""",
            (*(owners if inventory else ()), *params, limit, offset)).fetchall()
        total = db.execute(f'SELECT COUNT(DISTINCT value) FROM catalog WHERE {condition}', params).fetchone()[0]
    return {'status': 'ready', 'rows': rows, 'total': total}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directory', type=Path)
    parser.add_argument('action', nargs='?', default='refresh', choices=('refresh', 'lookup', 'patterns', 'search', 'force-refresh'))
    args = parser.parse_args()
    try:
        if args.action.endswith('refresh'):
            result = refresh(args.directory, force=args.action == 'force-refresh')
        elif args.action == 'search':
            result = search(args.directory, json.loads(sys.stdin.buffer.read(2097153)))
        else:
            result = lookup(args.directory, json.loads(sys.stdin.buffer.read(65537)), include_patterns=args.action == 'patterns')
    except (ValueError, OSError, KeyError, TypeError, sqlite3.Error):
        result = {'status': 'failed', 'error': 'knowledge_operation_failed'}
    print(json.dumps(result, separators=(',', ':')))
