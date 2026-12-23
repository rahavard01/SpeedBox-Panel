"""Compare two Smart DNS releases on identical loopback DNS and TLS workloads."""

import argparse
import asyncio
import hashlib
import importlib.util
import io
import json
import math
import os
import random
import socket
import ssl
import subprocess
import sys
import tempfile
import time
from pathlib import Path
from unittest.mock import patch

import dns.asyncquery
import dns.exception
import dns.message
import dns.rrset

LOCAL = '127.0.0.1'
NAME = 'relay.example.test'
TOKEN = 'b' * 64


def ports(count):
    # DNS needs both transports. Keep listener ports outside Linux's outbound
    # ephemeral range so the bridge or the startup probe cannot claim one first.
    first_ephemeral = int(Path('/proc/sys/net/ipv4/ip_local_port_range').read_text().split()[0])
    available = range(1024, first_ephemeral)
    selected = []
    for port in random.sample(available, min(256, len(available))):
        with socket.socket() as tcp, socket.socket(type=socket.SOCK_DGRAM) as udp:
            try:
                tcp.bind((LOCAL, port))
                udp.bind((LOCAL, port))
            except OSError:
                continue
        selected.append(port)
        if len(selected) == count:
            return selected
    raise RuntimeError('No available loopback DNS benchmark ports.')


async def child(engine, policy, port, upstream):
    sys.path.insert(0, str(engine.parent))
    spec = importlib.util.spec_from_file_location('benchmark_host', engine)
    host = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(host)
    tls = ssl.create_default_context(cafile=str(policy.parent / 'fullchain.pem'))
    send = dns.asyncquery.udp_with_fallback

    async def local_upstream(query, address, *, port, timeout):
        return await send(query, LOCAL, port=upstream, timeout=timeout)

    server = asyncio.start_server

    async def loopback_only(callback, address, port, **kwargs):
        return await server(callback, address or LOCAL, port, **kwargs)

    with patch.object(host.ssl, 'create_default_context', return_value=tls), \
            patch.object(host, 'STATS', policy.parent / f'{port}.stats.json', create=True), \
            patch.object(asyncio, 'start_server', side_effect=loopback_only), \
            patch.object(dns.asyncquery, 'udp_with_fallback', side_effect=local_upstream):
        fixture = json.loads(policy.read_bytes())
        binds = [(socket.AF_INET, ip) for ip in fixture.get('binds', [LOCAL])]
        options = {'pilot_port': fixture['doh_port']} if fixture.get('proxy_listener') and not fixture.get('profile_doh_443') else {}
        await host.serve(policy, port, binds, **options)


class Upstream(asyncio.DatagramProtocol):
    def __init__(self):
        self.count = 0

    def connection_made(self, transport):
        self.transport = transport

    def datagram_received(self, message, address):
        self.count += 1
        query = dns.message.from_wire(message)
        reply = dns.message.make_response(query)
        reply.answer.append(dns.rrset.from_text(query.question[0].name, 30, 'IN', 'A', '192.0.2.10'))
        self.transport.sendto(reply.to_wire(), address)


def resources(pids):
    ticks = os.sysconf('SC_CLK_TCK')
    cpu = 0
    rss = 0
    for pid in pids:
        fields = Path(f'/proc/{pid}/stat').read_text().split(') ', 1)[1].split()
        cpu += (int(fields[11]) + int(fields[12])) / ticks
        status = Path(f'/proc/{pid}/status').read_text().splitlines()
        rss += int(next(line.split()[1] for line in status if line.startswith('VmRSS:')))
    return cpu, rss / 1024


def query(index):
    return dns.message.make_query(f'cdn{index}.benchmark.sample.net.', 'A')


async def workload(edge, count, warm):
    semaphore = asyncio.Semaphore(12)

    async def request(index):
        async with semaphore:
            start = time.perf_counter()
            try:
                reply = await dns.asyncquery.udp(query(index % 16 if warm else index + 1000), LOCAL, port=edge, timeout=6)
                return 1000 * (time.perf_counter() - start), bool(reply.answer), bool(reply.answer and reply.answer[0].ttl < 30)
            except dns.exception.Timeout:
                return 1000 * (time.perf_counter() - start), False, False

    start = time.perf_counter()
    results = await asyncio.gather(*(request(i) for i in range(count)))
    elapsed = time.perf_counter() - start
    latencies = sorted(r[0] for r in results)
    return {'qps': round(count / elapsed, 1), 'p50_ms': round(latencies[math.ceil(count * .50) - 1], 2),
            'p95_ms': round(latencies[math.ceil(count * .95) - 1], 2),
            'p99_ms': round(latencies[math.ceil(count * .99) - 1], 2),
            'unsuccessful': count - sum(row[1] for row in results), 'cache_hits': sum(row[2] for row in results)}


async def ready(port):
    for _ in range(100):
        try:
            _, writer = await asyncio.open_connection(LOCAL, port)
            writer.close()
            await writer.wait_closed()
            return
        except ConnectionRefusedError:
            await asyncio.sleep(.02)
    raise RuntimeError('Listener did not come up.')


async def compare(engine, count, automatic, diagnostic=False, lease_age=None):
    with tempfile.TemporaryDirectory(prefix='smartdns-bench-') as directory:
        root = Path(directory)
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                        '-subj', f'/CN={NAME}', '-addext', f'subjectAltName=DNS:{NAME}', '-noenc',
                        '-keyout', str(root / 'privkey.pem'), '-out', str(root / 'fullchain.pem'), '-days', '1'],
                       check=True, capture_output=True)
        edge, origin, edge_https, origin_https = ports(4)
        loop = asyncio.get_running_loop()
        udp, upstream = await loop.create_datagram_endpoint(Upstream, local_addr=(LOCAL, 0))
        upstream_port = udp.get_extra_info('sockname')[1]
        wire = [0, 0, 0]

        async def bridge(reader, writer):
            remote_reader, remote_writer = await asyncio.open_connection(LOCAL, origin_https)
            wire[0] += 1

            async def pipe(source, target, direction):
                while data := await source.read(65536):
                    wire[direction] += len(data)
                    target.write(data)
                    await target.drain()

            tasks = [asyncio.create_task(pipe(reader, remote_writer, 1)), asyncio.create_task(pipe(remote_reader, writer, 2))]
            try:
                await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
            finally:
                for task in tasks:
                    task.cancel()
                await asyncio.gather(*tasks, return_exceptions=True)
                writer.close()
                remote_writer.close()

        proxy = await asyncio.start_server(bridge, LOCAL, 0)
        expires = int(time.time()) + 180
        policy = {'doh_host': NAME, 'valid_until': expires, 'access': [{'ip': LOCAL, 'expires': expires, 'token_hash': None, 'subject': 1}],
                  'config': {'upstream': None if automatic else LOCAL, 'upstream_port': 53, 'domains': []}}
        outside = policy | {'doh_port': origin_https, 'relay_token_hash': hashlib.sha256(TOKEN.encode()).hexdigest()}
        inside = policy | {'doh_port': edge_https, 'relay_upstream': {'address': LOCAL,
            'port': proxy.sockets[0].getsockname()[1], 'hostname': NAME, 'token': TOKEN}}
        if automatic:
            sys.path.insert(0, str(engine.parent))
            from smart_networks import build
            evidence = {'asn': 64496, 'suffix': 'benchmark.sample.net.', 'type': 'A', 'resolver': 'benchmark',
                        'route': 'remote', 'ecs': False, 'attempts': 20, 'successes': 20, 'expires': expires}
            profile = {'version': 1, 'catalog_revision': 'benchmark-1', 'catalog': [{'id': 'benchmark', 'address': '1.1.1.1', 'ecs': False}],
                       'probe_name': 'example.com.', 'cache_entries': 4096, 'cache_bytes': 8 * 1024 * 1024}
            inside['resolver'] = profile | {'site': 'iran', 'evidence': [evidence]}
            outside['resolver'] = profile | {'site': 'foreign', 'evidence': []}
            build(io.BytesIO(b'127.0.0.1\t127.0.0.1\t64496\tZZ\tLab\n'), root / 'asn.sqlite3', time.monotonic() + 3,
                  minimum_rows=1, source_modified_at=int(time.time()), archive_sha256='a' * 64)
        else:
            inside['pilot'] = {'route': 'relay', 'ecs': False}
            outside['pilot'] = {'route': 'origin', 'ecs': False}
        if diagnostic:
            (root / 'diagnostic.json').write_text(json.dumps({'session': 'a' * 32, 'expires': expires, 'subject': 1,
                'phase': 'store', 'transport': 'ip', 'selector': hashlib.sha256(socket.inet_aton(LOCAL)).hexdigest(), 'variant': None}))

        processes = []
        try:
            for port, value in ((origin, outside), (edge, inside)):
                filename = root / f'{port}.json'
                if lease_age is None:
                    filename.write_text(json.dumps(value))
                else:
                    from smartdns_lease_fixture import signed_fixture
                    filename = signed_fixture(root, port, value, lease_age)
                process = await asyncio.create_subprocess_exec(sys.executable, __file__, '--child', str(engine),
                    str(filename), str(port), str(upstream_port), env=os.environ | {
                        'PYTHONDONTWRITEBYTECODE': '1', 'RUNTIME_DIRECTORY': str(root)})
                processes.append(process)
                await ready(port)
            pids = [p.pid for p in processes]
            data = {}
            for name, warm in (('cold_unique', False), ('warm_repeated', True)):
                if warm:
                    for index in range(16):
                        await dns.asyncquery.udp(query(index), LOCAL, port=edge, timeout=5)
                    await asyncio.sleep(.02)
                counts, fetches, before = wire.copy(), upstream.count, resources(pids)[0]
                result = await workload(edge, count, warm)
                await asyncio.sleep(.02)
                cpu, rss = resources(pids)
                result.update({'dns_upstream': upstream.count - fetches, 'tls_connections': wire[0] - counts[0],
                               'iran_to_foreign_bytes': wire[1] - counts[1], 'foreign_to_iran_bytes': wire[2] - counts[2],
                               'two_hosts_cpu_s': round(cpu - before, 3), 'two_hosts_rss_mib': round(rss, 2)})
                if result['unsuccessful']:
                    raise RuntimeError(f'Benchmark requests failed: {result}')
                data[name] = result
            if diagnostic:
                await asyncio.sleep(1.1)
                report = json.loads((root / ('diagnostic-' + 'a' * 32 + '.json')).read_bytes())
                if not 0 < len(report['items']) <= 256:
                    raise RuntimeError('Capture did not stay within its DNS row budget.')
                data['capture'] = {'rows': len(report['items']), 'over_budget': report['dropped']}
            return data
        finally:
            for process in processes:
                if process.returncode is None:
                    process.terminate()
            await asyncio.gather(*(process.wait() for process in processes))
            proxy.close()
            await proxy.wait_closed()
            udp.close()


async def main():
    if sys.argv[1:2] == ['--child']:
        engine, policy, port, upstream = sys.argv[2:]
        await child(Path(engine), Path(policy), int(port), int(upstream))
        return
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('baseline', type=Path, help='Path to the comparison release host.py')
    parser.add_argument('--queries', type=int, default=360)
    parser.add_argument('--baseline-automatic', action='store_true')
    parser.add_argument('--diagnostic', action='store_true')
    parser.add_argument('--ordinary-lease-age', type=int, choices=range(3600), metavar='0..3599',
                        help='Age in seconds of the authenticated candidate policy')
    args = parser.parse_args()
    if args.queries < 1:
        parser.error('Request count must be positive.')
    candidate = Path(__file__).resolve().parents[1] / 'smartdns/host.py'
    results = {'queries_per_workload': args.queries, 'concurrency': 12,
        'baseline': await compare(args.baseline.resolve(), args.queries, args.baseline_automatic),
        'candidate': await compare(candidate, args.queries, True, lease_age=args.ordinary_lease_age)}
    if args.diagnostic:
        results['candidate_capture'] = await compare(candidate, args.queries, True, diagnostic=True)
    print(json.dumps(results, indent=2))


if __name__ == '__main__':
    asyncio.run(main())
