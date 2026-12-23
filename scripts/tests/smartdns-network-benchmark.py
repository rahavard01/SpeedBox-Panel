"""Measure registered client transports using a separate engine process on loopback."""
import argparse
import asyncio
import hashlib
import importlib.util
import json
import math
from pathlib import Path
import socket
import ssl
import subprocess
import sys
import tempfile
import time

import dns.asyncquery
import dns.message

from smartdns_lease_fixture import signed_fixture

BENCH = Path(__file__).with_name('smartdns-benchmark.py')
spec = importlib.util.spec_from_file_location('dns_bench', BENCH)
bench = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bench)


async def measure(engine, count, bound=False, dual=False, shared_tls=False, profile_port=None):
    sys.path.insert(0, str(engine.parent))
    udp_port, tls_port = bench.ports(2)
    if profile_port:
        tls_port = 2083
    loop = asyncio.get_running_loop()
    upstream = bench.Upstream()
    net, _ = await loop.create_datagram_endpoint(lambda: upstream, local_addr=(bench.LOCAL, 0))
    token = 'c' * 64
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        crt = root / 'fullchain.pem'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
                        '-noenc', '-keyout', str(root / 'privkey.pem'), '-out', str(crt), '-days', '1',
                        '-subj', '/CN=' + bench.NAME, '-addext', 'subjectAltName=DNS:' + bench.NAME], capture_output=True, check=True)
        context = ssl.create_default_context(cafile=str(crt))
        config = {'doh_host': bench.NAME, 'doh_port': tls_port, 'config': {'upstream': None, 'upstream_port': 53, 'domains': []},
                  'access': [{'subject': 1, 'ip': bench.LOCAL, 'token_hash': hashlib.sha256(token.encode()).hexdigest(),
                              'expires': int(time.time()) + 3600}], 'resolver': {'site': 'local', 'version': 1, 'catalog_revision': 'lab',
                  'catalog': [{'id': 'fixture', 'address': '1.1.1.1', 'ecs': False}], 'evidence': [], 'probe_name': 'example.com.',
                  'cache_entries': 4096, 'cache_bytes': 8 * 1024 * 1024}}
        addresses = [bench.LOCAL, '127.64.1.11'] if dual else [bench.LOCAL]
        if profile_port:
            config['profile_doh_443'] = True
        if shared_tls or dual or profile_port:
            config.update(primary_dns_address=addresses[0], binds=addresses, proxy_listener=True, gaming_service=True)
        if dual:
            config['secondary_dns_address'] = addresses[1]
        if bound:
            row = config["access"][0]
            row["bound_token_hash"], row["token_hash"] = row["token_hash"], None
        policy = signed_fixture(root, udp_port, config, 0)
        process = await asyncio.create_subprocess_exec(sys.executable, str(BENCH), '--child', str(engine), str(policy),
                                                      str(udp_port), str(net.get_extra_info('sockname')[1]))
        try:
            await bench.ready(udp_port)
            query = bench.query(1)
            async def request(proto, index):
                destination = addresses[index % len(addresses)]
                if proto == 'DoH':
                    r, w = await asyncio.open_connection(destination, profile_port or tls_port, ssl=context, server_hostname=bench.NAME)
                    try:
                        payload = query.to_wire()
                        w.write((f'POST /dns-query/{token} HTTP/1.1\r\nHost: {bench.NAME}\r\nContent-Type: application/dns-message\r\n'
                                 f'Content-Length: {len(payload)}\r\n\r\n').encode() + payload)
                        await w.drain()
                        head, body = (await asyncio.wait_for(r.read(), 2)).split(b'\r\n\r\n', 1)
                        assert head.startswith(b'HTTP/1.1 200 ')
                        answer = dns.message.from_wire(body)
                    finally:
                        w.close()
                        await w.wait_closed()
                else:
                    exchange = dns.asyncquery.udp if proto == 'UDP' else dns.asyncquery.tcp
                    answer = await exchange(query, destination, port=udp_port, timeout=2)
                assert answer.id == query.id and answer.answer and answer.answer[0][0].address == '192.0.2.10'
            result = {}
            for proto in ('UDP', 'TCP', 'DoH'):
                for i in range(10):
                    await request(proto, i)
                cpu, _ = bench.resources([process.pid])
                samples = []
                first = upstream.count
                for i in range(count):
                    start = time.perf_counter()
                    await request(proto, i)
                    samples.append(1000 * (time.perf_counter() - start))
                after, rss = bench.resources([process.pid])
                samples.sort()
                result[proto] = dict(count=count, p95_ms=round(samples[math.ceil(.95 * count)-1], 3),
                                     cpu_ms_query=round(1000 * (after-cpu) / count, 3), rss_mib=round(rss, 2),
                                     upstream=upstream.count-first,
                                     fds=len(list(Path(f'/proc/{process.pid}/fd').iterdir())))
            return result
        finally:
            process.terminate()
            await process.wait()
            net.close()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('engine', type=Path)
    parser.add_argument('--queries', type=int, default=400, choices=range(1, 10001), metavar='1..10000')
    parser.add_argument('--bound', action='store_true', help='Use the versioned peer-bound grant on the new engine')
    parser.add_argument('--dual', action='store_true', help='Alternate two ingress addresses on one engine with shared TLS')
    parser.add_argument('--shared-tls', action='store_true', help='Use the shared DoH/Gaming port with one address as well')
    parser.add_argument('--profile-port', type=int, choices=(443, 2083),
                        help='In an isolated network namespace configure custom 2083 and profile 443, then measure this port')
    args = parser.parse_args()
    print(json.dumps(asyncio.run(measure(args.engine.resolve(), args.queries, args.bound, args.dual, args.shared_tls, args.profile_port))))
