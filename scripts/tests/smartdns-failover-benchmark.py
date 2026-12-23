"""Measure first success, p95 and upstream attempts without using any external server."""
import argparse
import asyncio
import json
import math
from pathlib import Path
import sys
import time

import dns.message
import dns.rrset

SCENARIOS = ('healthy', 'one_endpoint', 'one_provider', 'all_local', 'tunnel', 'recovery', 'warm')
ENDPOINTS = (('cloudflare', 1), ('cloudflare', 2), ('quad9', 10), ('google', 1), ('google', 2), ('quad9', 12))


def unavailable(scenario, choice):
    if scenario == 'one_endpoint':
        return choice.resolver == 'cloudflare-1'
    if scenario == 'one_provider':
        return choice.resolver.startswith('cloudflare-')
    if scenario == 'tunnel':
        return choice.route == 'remote'
    return scenario in ('all_local', 'recovery', 'warm') and choice.route == 'local'


async def sample(scenario, resolver_class, transport_failure):
    failing = True
    exchanges = 0

    async def exchange(choice, query, _deadline):
        nonlocal exchanges
        exchanges += 1
        failed = failing and unavailable(scenario, choice)
        await asyncio.sleep(0.004 if failed else 0.002)
        if failed:
            raise transport_failure()
        reply = dns.message.make_response(query)
        reply.answer.append(dns.rrset.from_text(query.question[0].name, 60, 'IN', 'A', '192.0.2.7'))
        return reply

    catalog = [{'id': f'{provider}-{number}', 'provider': provider, 'ecs': False,
                'address': f'192.0.2.{index}'} for index, (provider, number) in enumerate(ENDPOINTS, 1)]
    settings = {'catalog_revision': 'bench', 'site': 'iran', 'probe_name': 'probe.example.net.',
                'evidence': [], 'cache_entries': 64, 'cache_bytes': 65536, 'catalog': catalog}
    resolver = resolver_class(settings, exchange, lambda _: None, lambda *args: None, remote=True)

    async def query(name):
        try:
            await resolver.resolve(dns.message.make_query(name, 'A'), None, '127.0.0.1')
            return True
        except transport_failure:
            return False

    if scenario == 'warm':
        failing = False
        await query('cached.example.net')
        failing = True
        for idx in range(2):
            await query(f'{idx}.warmup.example.net')
        exchanges = 0

    durations = []
    failures = 0
    first_success = None
    start = time.perf_counter()
    for idx in range(16):
        if scenario == 'recovery' and idx == 8:
            failing = False
        before = time.perf_counter()
        ok = await query('cached.example.net' if scenario == 'warm' else f'{idx}.example.net')
        finished = time.perf_counter()
        durations.append(1000 * (finished - before))
        if ok and first_success is None:
            first_success = round(1000 * (finished - start), 2)
        failures += int(not ok)
    p95 = sorted(durations)[math.ceil(len(durations) * 0.95) - 1]
    return dict(scenario=scenario, first_ms=first_success, p95_all_ms=round(p95, 2),
                failed=failures, exchanges=exchanges, requests=len(durations))


async def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('checkout', nargs='?', type=Path, default=Path(__file__).resolve().parents[2])
    args = parser.parse_args()
    sys.path.insert(0, str(args.checkout.resolve() / 'scripts' / 'smartdns'))
    from smart_resolver import SmartResolver, TransportFailure
    for scenario in SCENARIOS:
        print(json.dumps(await sample(scenario, SmartResolver, TransportFailure)))


if __name__ == '__main__':
    asyncio.run(main())
