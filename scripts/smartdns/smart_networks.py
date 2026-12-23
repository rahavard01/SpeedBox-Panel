"""Shared SQLite format, bounds and local lookup for Smart DNS ASN data."""

import asyncio
import fcntl
import gzip
import hashlib
import http.client
import ipaddress
import json
import os
import re
import shutil
import socket
import sqlite3
import ssl
import stat
import struct
import subprocess
import sys
import tempfile
import time
import zlib
from contextlib import closing, contextmanager
from email.utils import parsedate_to_datetime
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.request import HTTPRedirectHandler, Request, build_opener

FEED = 'https://iptoasn.com/data/ip2asn-combined.tsv.gz'
IPFIRE_FEED = 'https://location.ipfire.org/databases/1/location.db.xz'
PROVIDERS = {
    'ipfire': ('IPFire Project', 'CC BY-SA 4.0', 'https://www.ipfire.org/location'),
    'iptoasn': ('IPtoASN', 'PDDL 1.0', 'https://iptoasn.com/'),
}
MAX_ARCHIVE = 32 * 1024 * 1024
MAX_DATABASE = 256 * 1024 * 1024
MAX_ROWS = 3_000_000
MAX_AGE = 7 * 86400
MAX_CLOCK_SKEW = 300
DOWNLOAD_SECONDS = 45
BUILD_SECONDS = 300
HEX = re.compile(r'[0-9a-f]{64}', re.ASCII)


class SnapshotError(ValueError):
    def __init__(self, code, message=None, **details):
        super().__init__(message or code)
        self.issue = {'code': code, **details}


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fresh_at(source_at, now):
    return now - MAX_AGE < source_at <= now + MAX_CLOCK_SKEW


def verify_source_date(source_at, **dates):
    now = time.time()
    if source_at <= now - MAX_AGE:
        raise SnapshotError('source_stale', source_modified_at=source_at, **dates)
    if source_at > now + MAX_CLOCK_SKEW:
        raise SnapshotError('source_date_in_future', source_modified_at=source_at, **dates)


def http_modified(headers):
    value = headers.get('Last-Modified')
    if value is None:
        return None
    try:
        date = parsedate_to_datetime(value)
        if date.tzinfo is None:
            raise ValueError('Missing timezone')
        modified_at = int(date.timestamp())
    except (ValueError, OverflowError, OSError) as exc:
        raise SnapshotError('invalid_last_modified') from exc
    verify_source_date(modified_at, http_modified_at=modified_at)
    return modified_at


def download_archive(path, deadline, *, provider='iptoasn'):
    url = IPFIRE_FEED if provider == 'ipfire' else FEED
    request = Request(url, headers={'User-Agent': 'SpeedBox Smart DNS ASN updater', 'Cache-Control': 'no-cache'})
    digest = hashlib.sha256()
    size = 0
    header = b''
    try:
        with build_opener(NoRedirect()).open(request, timeout=8) as response:
            modified_at = http_modified(response.headers) if provider == 'iptoasn' else None
            length = response.headers.get('Content-Length')
            if length is not None and (not length.isascii() or not length.isdecimal()
                                       or len(length) > 10 or int(length) > MAX_ARCHIVE):
                raise SnapshotError('download_size_limit')
            with path.open('wb') as target:
                while chunk := response.read1(64 * 1024):
                    size += len(chunk)
                    if time.monotonic() >= deadline:
                        raise SnapshotError('download_timeout')
                    if size > MAX_ARCHIVE:
                        raise SnapshotError('download_size_limit')
                    if len(header) < 10:
                        header += chunk[:10 - len(header)]
                    digest.update(chunk)
                    target.write(chunk)
            if time.monotonic() >= deadline:
                raise SnapshotError('download_timeout')
            if length is not None and size != int(length):
                raise SnapshotError('download_incomplete', bytes_received=size)
    except HTTPError as exc:
        raise SnapshotError('download_http_status', http_status=exc.code) from exc
    except URLError as exc:
        reason = exc.reason
        if isinstance(reason, TimeoutError):
            code = 'download_timeout'
        else:
            code = 'download_tls' if isinstance(reason, ssl.SSLError) else 'download_transport'
        raise SnapshotError(code, reason=type(reason).__name__) from exc
    except TimeoutError as exc:
        raise SnapshotError('download_timeout') from exc
    except ssl.SSLError as exc:
        raise SnapshotError('download_tls', reason=type(exc).__name__) from exc
    except http.client.HTTPException as exc:
        raise SnapshotError('download_transport', reason=type(exc).__name__) from exc
    except OSError as exc:
        raise SnapshotError('download_io', reason=type(exc).__name__, errno=getattr(exc, 'errno', None)) from exc

    result = {'archive_sha256': digest.hexdigest(), 'archive_bytes': size}
    if provider == 'ipfire':
        if not header.startswith(b'\xfd7zXZ\x00'):
            raise SnapshotError('invalid_xz_header')
        return result
    if len(header) < 10 or header[:3] != b'\x1f\x8b\x08':
        raise SnapshotError('invalid_gzip_header')
    archive_at = struct.unpack_from('<I', header, 4)[0] or None
    dates = {'http_modified_at': modified_at, 'gzip_modified_at': archive_at}
    available = [date for date in dates.values() if date is not None]
    if not available:
        raise SnapshotError('source_date_missing')
    for date in available:
        verify_source_date(date, **dates)
    return result | dates | {'source_modified_at': min(available)}


def network_row(line, row):
    try:
        first, last, asn, _, operator = line.decode('utf-8').rstrip('\r\n').split('\t', 4)
        family = 6 if ':' in first else 4
        protocol = socket.AF_INET6 if family == 6 else socket.AF_INET
        first = socket.inet_pton(protocol, first)
        last = socket.inet_pton(protocol, last)
        return family, first, last, int(asn), operator[:160]
    except (ValueError, OSError) as exc:
        raise SnapshotError('build_invalid_row', row=row) from exc


def tsv_rows(source):
    for row, line in enumerate(iter(lambda: source.readline(1025), b''), 1):
        if len(line) > 1024:
            raise SnapshotError('build_line_limit', row=row)
        yield network_row(line, row)


def dataset_version(provider, source_at, digest):
    return hashlib.sha256(f'speedbox-asn-v1:{provider}:{source_at}:{digest}'.encode('ascii')).hexdigest()


def build(source, destination, deadline, *, source_modified_at, archive_sha256, minimum_rows=1000):
    return write_snapshot(tsv_rows(source), destination, deadline, 'iptoasn', source_modified_at, archive_sha256, minimum_rows)


def write_snapshot(source, destination, deadline, provider, source_modified_at, archive_sha256, minimum_rows=1000):
    previous = {4: b'', 6: b''}
    rows = []
    total = routed = 0
    with closing(sqlite3.connect(destination)) as db:
        # This file is private staging data until the worker has closed and synced it.
        db.executescript('PRAGMA page_size=4096; PRAGMA max_page_count=65536; PRAGMA cache_size=-2048; '
                         'PRAGMA journal_mode=OFF; PRAGMA synchronous=OFF; '
                         'CREATE TABLE ranges (family INTEGER, first BLOB, last BLOB, asn INTEGER, operator TEXT, '
                         'PRIMARY KEY (family, first)) WITHOUT ROWID; '
                         'CREATE TABLE snapshot (source_modified_at INTEGER, installed_at INTEGER, archive_sha256 TEXT, '
                         'provider TEXT, version TEXT, attribution TEXT, license TEXT, source_url TEXT);')
        for total, (family, first, last, asn, operator) in enumerate(source, 1):
            if total > MAX_ROWS:
                raise SnapshotError('build_row_limit', row=total)
            if time.monotonic() >= deadline:
                raise SnapshotError('build_timeout', row=total)
            if first > last or first <= previous[family] or not 0 <= asn <= 4294967295:
                raise SnapshotError('build_invalid_range', 'Invalid ASN snapshot range.', row=total)
            previous[family] = last
            if asn:
                rows.append((family, first, last, asn, operator))
                routed += 1
            if len(rows) == 4096:
                db.executemany('INSERT INTO ranges VALUES (?, ?, ?, ?, ?)', rows)
                rows.clear()
        if total < minimum_rows or not routed:
            raise SnapshotError('build_incomplete', rows=total, routed_rows=routed)
        db.executemany('INSERT INTO ranges VALUES (?, ?, ?, ?, ?)', rows)
        db.commit()
        if db.execute('PRAGMA quick_check').fetchone() != ('ok',):
            raise SnapshotError('build_invalid_database')
        version = dataset_version(provider, source_modified_at, archive_sha256)
        db.execute('INSERT INTO snapshot VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                   (source_modified_at, int(time.time()), archive_sha256, provider, version, *PROVIDERS[provider]))
        db.commit()
    os.chmod(destination, 0o600)
    with destination.open('rb') as file:
        os.fsync(file.fileno())
    if time.monotonic() >= deadline:
        raise SnapshotError('build_timeout', row=total)
    return {'rows': total, 'routed_rows': routed}


def lower_priority():
    try:
        os.setpriority(os.PRIO_PROCESS, 0, max(15, os.getpriority(os.PRIO_PROCESS, 0)))
    except OSError as exc:
        raise SnapshotError('build_priority', errno=exc.errno) from exc
    idle_io = False
    if ionice := shutil.which('ionice'):
        try:
            idle_io = subprocess.run([ionice, '-c', '3', '-p', str(os.getpid())], timeout=2,
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0
        except (OSError, subprocess.SubprocessError):
            pass
    return {'cpu_nice': os.getpriority(os.PRIO_PROCESS, 0), 'idle_io': idle_io}


def build_archive(archive, database, source_at, digest):
    priority = lower_priority()
    try:
        with gzip.open(archive, 'rb') as source:
            result = build(source, database, time.monotonic() + BUILD_SECONDS,
                           source_modified_at=source_at, archive_sha256=digest)
    except (EOFError, gzip.BadGzipFile, zlib.error) as exc:
        raise SnapshotError('build_invalid_gzip') from exc
    except sqlite3.Error as exc:
        raise SnapshotError('build_sqlite', reason=getattr(exc, 'sqlite_errorname', type(exc).__name__)) from exc
    return result | priority


async def run_worker(stage, limit, *args, script):
    process = await asyncio.create_subprocess_exec(sys.executable, '-B', script, stage, *map(str, args),
        stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
    try:
        stdout, _ = await asyncio.wait_for(process.communicate(), limit)
    except asyncio.TimeoutError as exc:
        raise SnapshotError(f'{stage}_timeout') from exc
    finally:
        if process.returncode is None:
            try:
                process.kill()
            except ProcessLookupError:
                pass
            await process.wait()
    if process.returncode:
        raise SnapshotError('worker_exited', exit_code=process.returncode)
    try:
        result = json.loads(stdout)
    except ValueError as exc:
        raise SnapshotError('invalid_worker_result') from exc
    if not isinstance(result, dict):
        raise SnapshotError('invalid_worker_result')
    if issue := result.get('error'):
        raise SnapshotError(**issue)
    return result


@contextmanager
def staging_directory(parent):
    with (parent / '.asn-update.lock').open('ab') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as exc:
            raise SnapshotError('update_already_running') from exc
        stage = parent / '.asn-stage'
        shutil.rmtree(stage, ignore_errors=True)
        stage.mkdir(mode=0o700)
        try:
            yield stage
        finally:
            shutil.rmtree(stage, ignore_errors=True)


class Networks:
    def __init__(self, path):
        self.path = Path(path)
        self.database = None
        self.signature = None
        self.checked = None
        self.metadata = None
        self.state = 'missing'

    def check(self):
        now = time.monotonic()
        if self.checked is not None and now - self.checked < 60:
            return
        self.checked = now
        try:
            stat = self.path.stat()
            signature = (stat.st_ino, stat.st_mtime_ns, stat.st_size)
        except OSError as exc:
            self.close()
            self.signature = None
            self.metadata = None
            self.state = 'missing' if isinstance(exc, FileNotFoundError) else 'unreadable'
            return
        if signature == self.signature:
            return
        self.close()
        self.signature = signature
        self.metadata = None
        try:
            self.database = sqlite3.connect(self.path.resolve().as_uri() + '?mode=ro&immutable=1', uri=True)
            self.database.execute('PRAGMA cache_size=-512')
            if self.database.execute('SELECT first, last, asn, operator FROM ranges LIMIT 1').fetchone() is None:
                raise ValueError('Empty ASN snapshot')
            if not self.database.execute("SELECT 1 FROM sqlite_master WHERE name='snapshot' AND type='table'").fetchone():
                self.state = 'unverified'
                self.close()
                return
            record, = self.database.execute('SELECT * FROM snapshot LIMIT 2').fetchall()
            source_at, built_at, digest = record[:3]
            if (type(source_at) is not int or type(built_at) is not int or source_at <= 0 or built_at <= 0
                    or not isinstance(digest, str) or not HEX.fullmatch(digest)):
                raise ValueError('Invalid ASN snapshot metadata')
            provider, version = ('iptoasn', None) if len(record) == 3 else record[3:5]
            if provider not in PROVIDERS or (version is not None and version != dataset_version(provider, source_at, digest)):
                raise ValueError('Invalid ASN snapshot version')
            self.metadata = {'source_modified_at': source_at, 'last_success_at': int(stat.st_mtime),
                             'built_at': built_at, 'archive_sha256': digest, 'provider': provider, 'version': version}
            self.state = 'ready'
        except (sqlite3.Error, OSError, ValueError):
            self.state = 'invalid'
            self.close()

    def status(self):
        self.check()
        source_at = self.metadata['source_modified_at'] if self.metadata else None
        now = time.time()
        state = self.state
        if state == 'ready' and not fresh_at(source_at, now):
            state = 'stale' if source_at <= now - MAX_AGE else 'clock_mismatch'
        attribution = PROVIDERS[self.metadata['provider']] if self.metadata else (None, None, None)
        return (self.metadata or {}) | {'state': state, 'source_modified_at': source_at,
                'source_age_seconds': max(0, int(now - source_at)) if source_at else None,
                'last_success_at': self.metadata['last_success_at'] if self.metadata else None,
                'attribution': attribution[0], 'license': attribution[1], 'source_url': attribution[2]}

    def lookup(self, source):
        self.check()
        if self.database is None or not fresh_at(self.metadata['source_modified_at'], time.time()):
            return None
        address = ipaddress.ip_address(source)
        try:
            row = self.database.execute('SELECT asn, operator, last FROM ranges WHERE family = ? AND first <= ? '
                                        'ORDER BY first DESC LIMIT 1', (address.version, address.packed)).fetchone()
        except sqlite3.Error:
            self.state = 'invalid'
            self.close()
            return None
        return (row[0], row[1]) if row and address.packed <= row[2] else None

    def close(self):
        if self.database:
            self.database.close()
        self.database = None


def manifest_valid(manifest):
    if not isinstance(manifest, dict):
        raise SnapshotError('manifest_invalid')
    keys = ('version', 'archive_sha256', 'bundle_sha256', 'database_sha256')
    for key in keys:
        value = manifest.get(key)
        if not isinstance(value, str) or not HEX.fullmatch(value):
            raise SnapshotError('manifest_invalid')
    provider, source_at = manifest.get('provider'), manifest.get('source_modified_at')
    if (not isinstance(provider, str) or provider not in PROVIDERS or type(source_at) is not int or source_at <= 0
            or manifest['version'] != dataset_version(provider, source_at, manifest['archive_sha256'])):
        raise SnapshotError('manifest_invalid')
    for key, limit in (('bundle_bytes', MAX_DATABASE), ('database_bytes', MAX_DATABASE)):
        if type(manifest.get(key)) is not int or not 0 < manifest[key] <= limit:
            raise SnapshotError('manifest_invalid')


def copy_stream(source, target, limit):
    digest = hashlib.sha256()
    size = 0
    while chunk := source.read(1024 * 1024):
        size += len(chunk)
        if size > limit:
            raise SnapshotError('artifact_size_limit')
        digest.update(chunk)
        if target is not None:
            target.write(chunk)
    return size, digest.hexdigest()


@contextmanager
def verified_install(state_dir, bundle, manifest):
    manifest_valid(manifest)
    verify_source_date(manifest['source_modified_at'])
    with tempfile.TemporaryDirectory(dir=state_dir, prefix='.asn-install-') as directory:
        path = Path(directory) / 'asn.sqlite3'
        with os.fdopen(os.open(bundle, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as upload, path.open('wb') as staged:
            if not stat.S_ISREG(os.fstat(upload.fileno()).st_mode):
                raise SnapshotError('invalid_upload')
            if copy_stream(upload, None, manifest['bundle_bytes']) != (manifest['bundle_bytes'], manifest['bundle_sha256']):
                raise SnapshotError('bundle_checksum')
            upload.seek(0)
            try:
                with gzip.GzipFile(fileobj=upload) as source:
                    result = copy_stream(source, staged, manifest['database_bytes'])
            except (EOFError, gzip.BadGzipFile, zlib.error) as exc:
                raise SnapshotError('invalid_bundle') from exc
            if result != (manifest['database_bytes'], manifest['database_sha256']):
                raise SnapshotError('database_checksum')
            staged.flush()
            os.fsync(staged.fileno())
        with closing(Networks(path)) as candidate:
            verified = candidate.status()
        if (verified['state'] != 'ready' or any(verified[key] != manifest[key]
                for key in ('provider', 'version', 'source_modified_at', 'archive_sha256'))):
            raise SnapshotError('database_manifest_mismatch')
        ownership = state_dir.stat()
        os.chown(path, ownership.st_uid, ownership.st_gid)
        os.chmod(path, 0o600)
        yield path
