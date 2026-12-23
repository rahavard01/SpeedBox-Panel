"""Measure direct and relayed TLS with the same local origin and test payload."""

import argparse
import asyncio
import importlib.util
import resource
import statistics
import tempfile
import time
from pathlib import Path

spec = importlib.util.spec_from_file_location('proxy_fixture', Path(__file__).with_name('smartdns-proxy.test.py'))
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)


async def sample(port, count, context):
    semaphore = asyncio.Semaphore(4)
    payload = b'SpeedBox local TLS benchmark ' * 64

    async def request():
        async with semaphore:
            start = time.perf_counter()
            reader, writer = await asyncio.open_connection('127.0.0.1', port, ssl=context, server_hostname=fixture.DOMAIN)
            try:
                writer.write(payload)
                await writer.drain()
                assert await reader.readexactly(len(payload)) == payload[::-1]
                return (time.perf_counter() - start) * 1000
            finally:
                await fixture.tls.close(writer)

    begin = time.process_time()
    results = sorted(await asyncio.gather(*(request() for _ in range(count))))
    return {'connections': len(results), 'p50_ms': round(statistics.median(results), 2),
            'p95_ms': round(results[(len(results) * 95 - 1) // 100], 2), 'cpu_s': round(time.process_time() - begin, 3),
            'process_peak_mib': round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024, 2)}


async def benchmark(count):
    async def origin(reader, writer):
        if payload := await reader.read(8192):
            writer.write(payload[::-1])
            await writer.drain()
        await fixture.tls.close(writer)

    with tempfile.TemporaryDirectory(prefix='speedbox-tls-bench-') as temp:
        directory = Path(temp)
        server_certificate, trusted_origin = fixture.context(directory)
        async with await asyncio.start_server(origin, '127.0.0.1', 0, ssl=server_certificate) as server:
            port = server.sockets[0].getsockname()[1]
            rule = fixture.plan(listen='127.0.0.1', source='127.0.0.1', targets=['127.0.0.1'])
            gateway = fixture.tls.Proxy(lambda: {'tls_proxy': rule, 'valid_until': rule['until']},
                fixture.tls.Quota(directory / 'quota'), port=port, context=trusted_origin)
            gateway.listener = True
            await gateway.measure()
            gateway.samples['127.0.0.1']['after'] = 0
            await gateway.measure()
            async with await asyncio.start_server(gateway.forward, '127.0.0.1', 0) as relay:
                direct = await sample(port, count, trusted_origin)
                proxy = await sample(relay.sockets[0].getsockname()[1], count, trusted_origin)
                assert gateway.counts['forwarded'] == count
                return {'concurrency': 4, 'direct': direct, 'tls_pilot': proxy, 'relayed_bytes': gateway.status()['bytes']}


if __name__ == '__main__':
    import json

    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--connections', type=int, default=240, choices=range(1, 1001), metavar='1-1000')
    args = parser.parse_args()
    print(json.dumps(asyncio.run(benchmark(args.connections)), indent=2))
