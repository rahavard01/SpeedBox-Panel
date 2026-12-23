"""Build and publish one verified ASN bundle on the panel."""

import asyncio
import gzip
import importlib.util
import json
import lzma
import os
import socket
import sys
import tempfile
import time
from pathlib import Path

from smart_networks import (
    BUILD_SECONDS, DOWNLOAD_SECONDS, HEX, MAX_AGE, MAX_DATABASE, MAX_ROWS, SnapshotError,
    build_archive, copy_stream, dataset_version, download_archive, fresh_at, lower_priority, manifest_valid,
    run_worker, staging_directory, verify_source_date, write_snapshot,
)

SIGNING_KEY = Path(__file__).with_name('ipfire-signing-key.pub')
SOURCES = ('ipfire', 'iptoasn')


def expand_ipfire(archive, database):
    # The published 64 MiB dictionary also needs decoder overhead.
    decoder = lzma.LZMADecompressor(format=lzma.FORMAT_XZ, memlimit=96 * 1024 * 1024)
    size = 0
    with archive.open('rb') as source, database.open('wb') as target:
        while not decoder.eof:
            chunk = source.read(65536) if decoder.needs_input else b''
            if not chunk and decoder.needs_input:
                raise SnapshotError('ipfire_truncated')
            data = decoder.decompress(chunk, max_length=1024 * 1024)
            size += len(data)
            if size > MAX_DATABASE:
                raise SnapshotError('artifact_size_limit')
            target.write(data)
        if decoder.unused_data or source.read(1):
            raise SnapshotError('ipfire_trailing_data')


def split_prefixes(prefixes):
    """Turn sorted, nested CIDR ranges into disjoint longest-match intervals."""
    stacks = {4: [], 6: []}
    cursors = {4: 0, 6: 0}

    def finish(family, until):
        stack = stacks[family]
        while stack and stack[-1][0] <= until:
            end, asn = stack.pop()
            if asn and cursors[family] < end:
                yield family, cursors[family], end, asn
            cursors[family] = end

    for row, (family, start, end, asn) in enumerate(prefixes, 1):
        if row > MAX_ROWS:
            raise SnapshotError('build_row_limit', row=row)
        stack = stacks[family]
        if start < cursors[family] or start >= end:
            raise SnapshotError('build_invalid_range', row=row)
        yield from finish(family, start)
        if stack:
            parent_end, parent_asn = stack[-1]
            if end > parent_end or len(stack) >= (33 if family == 4 else 129):
                raise SnapshotError('build_invalid_range', row=row)
            if parent_asn and cursors[family] < start:
                yield family, cursors[family], start, parent_asn
        stack.append((end, asn))
        cursors[family] = start
    for family, bits in ((4, 32), (6, 128)):
        yield from finish(family, 1 << bits)


def ipfire_prefixes(database):
    for network in database.networks:
        family = 4 if network.family == socket.AF_INET else 6
        first = int.from_bytes(socket.inet_pton(network.family, network.first_address), 'big')
        last = int.from_bytes(socket.inet_pton(network.family, network.last_address), 'big')
        yield family, first, last + 1, network.asn


def ipfire_rows(database):
    names = {record.number: (record.name or '')[:160] for record in database.ases}

    def row(family, first, end, asn):
        size = 4 if family == 4 else 16
        return family, first.to_bytes(size, 'big'), (end - 1).to_bytes(size, 'big'), asn, names.get(asn, '')

    pending = {}
    for family, first, end, asn in split_prefixes(ipfire_prefixes(database)):
        previous = pending.get(family)
        if previous and (first, asn) == previous[1:]:
            first = previous[0]
        elif previous:
            yield row(family, *previous)
        pending[family] = (first, end, asn)
    if set(pending) != {4, 6}:
        raise SnapshotError('ipfire_incomplete_address_families')
    for family, interval in pending.items():
        yield row(family, *interval)


def build_ipfire(archive, destination, digest, signing_key):
    try:
        import location
    except ImportError as exc:
        raise SnapshotError('ipfire_dependency_missing') from exc
    if not signing_key.is_file():
        raise SnapshotError('ipfire_key_missing')
    priority = lower_priority()
    staging = destination.with_name('location.db')
    try:
        expand_ipfire(archive, staging)
        db = location.Database(str(staging))
        with signing_key.open() as key:
            if not db.verify(key):
                raise SnapshotError('ipfire_signature_invalid')
        if db.vendor != 'IPFire Project' or db.license != 'CC BY-SA 4.0':
            raise SnapshotError('ipfire_provenance_mismatch')
        source_at = db.created_at
        verify_source_date(source_at)
        result = write_snapshot(ipfire_rows(db), destination, time.monotonic() + BUILD_SECONDS,
                                'ipfire', source_at, digest)
    except lzma.LZMAError as exc:
        raise SnapshotError('ipfire_invalid_xz') from exc
    return result | priority | {'source_modified_at': source_at}


def pack(source, destination):
    with source.open('rb') as raw, destination.open('wb') as output:
        with gzip.GzipFile(filename='', mode='wb', fileobj=output, compresslevel=3, mtime=0) as compressed:
            database_bytes, database_sha = copy_stream(raw, compressed, MAX_DATABASE)
        output.flush()
        os.fsync(output.fileno())
    with destination.open('rb') as compressed:
        bundle_bytes, bundle_sha = copy_stream(compressed, None, MAX_DATABASE)
    return {'database_bytes': database_bytes, 'database_sha256': database_sha,
            'bundle_bytes': bundle_bytes, 'bundle_sha256': bundle_sha}


def build_bundle(provider, directory, source_at, archive_sha, signing_key):
    source, target = directory / 'source', directory / 'asn.sqlite3'
    if provider == 'ipfire':
        built = build_ipfire(source, target, archive_sha, signing_key)
        source_at = built['source_modified_at']
    else:
        verify_source_date(source_at)
        built = build_archive(source, target, source_at, archive_sha)
    manifest = pack(target, directory / 'bundle') | {'provider': provider, 'source_modified_at': source_at,
        'version': dataset_version(provider, source_at, archive_sha), 'archive_sha256': archive_sha}
    return {'manifest': manifest, 'build': built}


def read_catalog(path):
    try:
        value = json.loads(path.read_text())
        return value if isinstance(value, dict) else {}
    except (OSError, ValueError):
        return {}


def usable(root, manifest):
    try:
        manifest_valid(manifest)
        if not fresh_at(manifest['source_modified_at'], time.time()):
            return False
        path = bundle_path(root, manifest)
        if path.stat().st_size != manifest['bundle_bytes']:
            return False
        with path.open('rb') as bundle:
            return copy_stream(bundle, None, manifest['bundle_bytes']) == (manifest['bundle_bytes'], manifest['bundle_sha256'])
    except (SnapshotError, OSError):
        return False


def bundle_path(root, manifest):
    return root / (manifest['bundle_sha256'] + '.sqlite3.gz')


def write_catalog(root, catalog):
    with tempfile.NamedTemporaryFile(dir=root, prefix='.asn-catalog-', mode='w', delete=False) as handle:
        path = Path(handle.name)
        try:
            json.dump(catalog, handle, separators=(',', ':'))
            handle.flush()
            os.fsync(handle.fileno())
            os.replace(path, root / 'catalog.json')
        finally:
            path.unlink(missing_ok=True)


async def fetch_candidate(provider, directory, current, attempt, signing_key):
    start = time.monotonic()
    attempt['phase'] = 'download'
    try:
        source = await run_worker('download', DOWNLOAD_SECONDS, directory / 'source', provider, signing_key, script=__file__)
    finally:
        attempt['download_seconds'] = round(time.monotonic() - start, 3)
    attempt.update(source)
    if current and current['provider'] == provider and source['archive_sha256'] == current['archive_sha256']:
        # A re-fetch of identical bytes never moves the source timestamp forward.
        verify_source_date(current['source_modified_at'])
        return None
    if current and source.get('source_modified_at', current['source_modified_at']) < current['source_modified_at']:
        raise SnapshotError('older_than_current')
    start = time.monotonic()
    attempt['phase'] = 'build'
    try:
        built = await run_worker('build', BUILD_SECONDS, provider, directory, source.get('source_modified_at', 0),
                                 source['archive_sha256'], signing_key, script=__file__)
    finally:
        attempt['build_seconds'] = round(time.monotonic() - start, 3)
    manifest = built['manifest']
    attempt['source_modified_at'] = manifest['source_modified_at']
    attempt['build'] = built['build']
    if current and manifest['source_modified_at'] < current['source_modified_at']:
        raise SnapshotError('older_than_current')
    return manifest


def prune_bundles(root, catalog):
    saved = {str(item.get('bundle_sha256')) for item in (catalog.get('current'), catalog.get('previous')) if isinstance(item, dict)}
    for path in root.glob('*.sqlite3.gz'):
        digest = path.name.split('.', 1)[0]
        if HEX.fullmatch(digest) and digest not in saved:
            path.unlink(missing_ok=True)


async def refresh(root, signing_key=SIGNING_KEY):
    root.mkdir(mode=0o700, parents=True, exist_ok=True)
    with staging_directory(root) as stage:
        catalog = read_catalog(root / 'catalog.json')
        current = catalog.get('current')
        good = current if usable(root, current) else None
        older = catalog.get('previous')
        if good is None and usable(root, older):
            good = older
            catalog['current'], catalog['previous'] = older, None
        now = int(time.time())
        on_schedule = (good is not None and good is current) or catalog.get('streak', 0)
        if now < catalog.get('next_attempt_at', 0) and on_schedule:
            return catalog | {'ready': good is not None}
        attempts = []
        for provider in SOURCES:
            attempt = {'provider': provider, 'build_seconds': None}
            attempts.append(attempt)
            directory = stage / provider
            directory.mkdir(mode=0o700)
            try:
                manifest = await fetch_candidate(provider, directory, good, attempt, signing_key)
                if manifest is not None:
                    manifest_valid(manifest)
                    verify_source_date(manifest['source_modified_at'])
                    os.replace(directory / 'bundle', bundle_path(root, manifest))
                    catalog['previous'], catalog['current'] = good, manifest
                active = catalog['current']
                attempt['status'] = 'published' if manifest is not None else 'unchanged'
            except (SnapshotError, OSError) as exc:
                attempt.update({'status': 'failed', 'error': exc.issue if isinstance(exc, SnapshotError)
                                else {'code': 'panel_io', 'errno': exc.errno}})
                continue
            now = int(time.time())
            delay = 86400 if provider == SOURCES[0] else 3600
            catalog.update(streak=0, next_attempt_at=min(now + delay, active['source_modified_at'] + MAX_AGE))
            break
        else:
            streak = catalog.get('streak', 0) + 1
            catalog.update(streak=streak, next_attempt_at=int(time.time()) + min(3600, 300 * 2 ** min(streak - 1, 4)))
        catalog['attempts'] = attempts
        write_catalog(root, catalog)
        if attempts[-1]['status'] == 'published':
            prune_bundles(root, catalog)
        return catalog | {'ready': usable(root, catalog.get('current'))}


if __name__ == '__main__':
    command, *args = sys.argv[1:]
    try:
        if command == 'refresh':
            result = asyncio.run(refresh(Path(args[0]), Path(args[1]) if len(args) > 1 else SIGNING_KEY))
        elif command == 'download':
            path, provider, key = args
            if provider == 'ipfire':
                if importlib.util.find_spec('location') is None:
                    raise SnapshotError('ipfire_dependency_missing')
                if not Path(key).is_file():
                    raise SnapshotError('ipfire_key_missing')
            result = download_archive(Path(path), time.monotonic() + DOWNLOAD_SECONDS, provider=provider)
        elif command == 'build':
            result = build_bundle(args[0], Path(args[1]), int(args[2]), args[3], Path(args[4]))
        else:
            raise SnapshotError('invalid_catalog_command')
    except (SnapshotError, OSError) as exc:
        result = {'error': exc.issue if isinstance(exc, SnapshotError) else {'code': 'catalog_io', 'errno': exc.errno}}
    print(json.dumps(result))
