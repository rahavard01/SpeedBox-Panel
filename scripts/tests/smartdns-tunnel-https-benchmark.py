"""HTTPS stage timings through two isolated Gaming engines and a local TCP mapping."""
import argparse
import asyncio
import hashlib
import importlib.util
import json
from pathlib import Path
import socket
import ssl
import statistics
import tempfile
import time


async def run(root, count, delay):
    path = root / 'scripts/tests/smartdns-shared-tls.test.py'
    module = importlib.util.spec_from_file_location('fixture', path)
    f = importlib.util.module_from_spec(module)
    module.loader.exec_module(f)
    fixture = f.SharedTLS()
    fixture.servers, fixture.processes = [], []
    name = f.GAMES[0]
    with tempfile.TemporaryDirectory() as tmp:
        fixture.root = Path(tmp)
        destination = fixture.root / 'origin'
        destination.mkdir()
        key, fixture.destination_cert = f.pair(destination, name)
        cert = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        cert.load_cert_chain(fixture.destination_cert, key)
        expected = ssl.PEM_cert_to_DER_cert(fixture.destination_cert.read_text())
        device = ssl.create_default_context(cafile=str(fixture.destination_cert))
        async def https(reader, writer):
            try:
                request = await reader.readuntil(b'\r\n\r\n')
                if request.startswith(b'GET /check HTTP/1.1\r\n'):
                    writer.write(b'HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK')
                    await writer.drain()
            except (OSError, asyncio.IncompleteReadError):
                pass
            finally:
                await f.proxy.close(writer)
        try:
            origin = await asyncio.start_server(https, f.LOCAL, 0, ssl=cert)
            fixture.origin_port = origin.sockets[0].getsockname()[1]
            fixture.servers.append(origin)
            outer, inner = f.free_port(), f.free_port()
            def settings(role):
                config = f.gaming_config(role)
                config['gaming_proxy']['rules'] = config['gaming_proxy']['rules'][:1]
                return config
            _, exit_dir, _ = await fixture.engine('egress', outer, outer, gaming_mode=True, **settings('egress'),
                relay_token_hash=hashlib.sha256(f.RELAY.encode()).hexdigest())
            async def bridge(reader, writer):
                remote, target = await asyncio.open_connection(f.LOCAL, outer)
                async def copy(src, dst):
                    while data := await src.read(65536):
                        if delay:
                            await asyncio.sleep(delay / 1000)
                        dst.write(data)
                        await dst.drain()
                tasks = [asyncio.create_task(copy(reader, target)), asyncio.create_task(copy(remote, writer))]
                try:
                    await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
                finally:
                    for task in tasks:
                        task.cancel()
                    await asyncio.gather(*tasks, return_exceptions=True)
                    target.close()
                    writer.close()
            mapping = await asyncio.start_server(bridge, f.LOCAL, 0)
            fixture.servers.append(mapping)
            peer = dict(address=f.LOCAL, port=mapping.sockets[0].getsockname()[1], hostname=f.DOH, token=f.RELAY)
            port, entry_dir, _ = await fixture.engine('ingress', inner, inner, gaming_mode=True, **settings('ingress'),
                relay_upstream=peer, egress_cert=(exit_dir / 'fullchain.pem').read_bytes())
            await fixture.poll(lambda: fixture.dns_query(port, name), f.ENTRY)
            async def request(port):
                start = time.perf_counter()
                sock = socket.socket()
                sock.setblocking(False)
                await asyncio.get_running_loop().sock_connect(sock, (f.LOCAL, port))
                tcp = time.perf_counter()
                reader, writer = await asyncio.open_connection(sock=sock, ssl=device, server_hostname=name)
                tls = time.perf_counter()
                try:
                    assert writer.get_extra_info('ssl_object').getpeercert(binary_form=True) == expected
                    writer.write(('GET /check HTTP/1.1\r\nHost: ' + name + '\r\nConnection: close\r\n\r\n').encode())
                    await writer.drain()
                    assert await asyncio.wait_for(reader.readuntil(b'\r\n\r\n'), 3) == b'HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n'
                    assert await reader.readexactly(2) == b'OK'
                    end = time.perf_counter()
                    return [1000*(b-a) for a,b in ((start,tcp),(tcp,tls),(tls,end),(start,end))]
                finally:
                    await f.proxy.close(writer)
            result = {}
            for route, sockport in [('direct',fixture.origin_port), ('proxy',inner)]:
                samples = []
                for _ in range(count):
                    if route == 'proxy':
                        await fixture.poll(lambda: fixture.dns_query(port, name), f.ENTRY)
                    samples.append(await request(sockport))
                    # The fixture accelerates scheduled health sampling.
                    await asyncio.sleep(.2)
                result[route] = dict(zip(['tcp_ms','tls_ms','http_ms','total_ms'],
                                         [round(statistics.mean(col),2) for col in zip(*samples)]))
            await asyncio.sleep(.4)
            for role, folder in [('entry', entry_dir),('exit',exit_dir)]:
                status = json.loads((folder/'gaming-tls.json').read_text())
                result[role] = {k:status[k] for k in ('transport_timings','relay_new_tls','relay_reused_tls') if k in status}
            return {'connections_each': count, 'mapping_delay_per_read_ms': delay, **result}
        finally:
            await fixture.shutdown()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('checkout', type=Path)
    parser.add_argument('--connections', type=int, default=16, choices=range(1,65), metavar='1..64')
    parser.add_argument('--delay-ms', type=int, default=0, choices=range(0,51), metavar='0..50')
    args = parser.parse_args()
    print(json.dumps(asyncio.run(run(args.checkout.resolve(), args.connections, args.delay_ms))))
