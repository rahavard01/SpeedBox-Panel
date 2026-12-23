#!/usr/bin/env python3
"""Exercise the packaged SpeedBox engine using temporary loopback fixtures."""

import argparse
from contextlib import ExitStack
import json
from pathlib import Path
import socket
import struct
import subprocess
from tempfile import TemporaryDirectory
import threading
import time

NAME = "sb-" + "7" * 32
TOKEN = "migration-test-token-" + "5" * 48
PAYLOAD = b"speedbox-migration"
PROXY_V2 = b"\r\n\r\n\x00\r\nQUIT\n\x21\x11"


def read_exact(connection, size):
    data = bytearray()
    while len(data) < size:
        chunk = connection.recv(size - len(data))
        if not chunk:
            raise EOFError("connection closed before the payload arrived")
        data.extend(chunk)
    return bytes(data)


def stop(process):
    if process.poll() is None:
        process.terminate()
        try:
            process.wait(timeout=4)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()


def open_port(socket_type=socket.SOCK_STREAM):
    with socket.socket(socket.AF_INET, socket_type) as endpoint:
        endpoint.bind(("127.0.0.1", 0))
        return endpoint.getsockname()[1]


def verify_tcp(entry, source):
    with socket.create_connection(("127.0.0.1", entry), 2, (source, 0)) as client:
        client.settimeout(2)
        client.sendall(PAYLOAD)
        assert read_exact(client, len(PAYLOAD)) == PAYLOAD


def verify_udp(entry):
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as client:
        client.connect(("127.0.0.1", entry))
        client.settimeout(0.7)
        client.send(PAYLOAD)
        assert client.recv(4096) == PAYLOAD


def case(renderer, iran, foreign, *, transport="tcp", encryption="", protocol="tcp", proxy=False, wrong_token=False,
         require_udp_peer=False):
    with TemporaryDirectory(prefix="backpack-migration-") as directory, ExitStack() as cleanup:
        folder = Path(directory)
        backend = cleanup.enter_context(socket.socket(socket.AF_INET, socket.SOCK_DGRAM if protocol == "udp" else socket.SOCK_STREAM))
        backend.bind(("127.0.0.1", 0))
        backend.settimeout(0.3)
        port = backend.getsockname()[1]
        entry_type = socket.SOCK_DGRAM if protocol == "udp" else socket.SOCK_STREAM
        entry, outer = open_port(entry_type), open_port()
        while len({entry, outer, port}) != 3:
            entry, outer = open_port(entry_type), open_port()
        tls = transport in ("wss", "wssmux")
        cert, key = folder / "cert.pem", folder / "key.pem"
        if tls:
            subprocess.run(
                ["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                 "-subj", "/CN=localhost", "-keyout", str(key), "-out", str(cert)],
                check=True, capture_output=True,
            )
        seen = []
        errors = []
        stopped = threading.Event()

        def echo():
            while not stopped.is_set():
                try:
                    if protocol == "udp":
                        data, peer = backend.recvfrom(4096)
                        seen.append(peer[0])
                        backend.sendto(data, peer)
                        continue
                    connection, _ = backend.accept()
                    with connection:
                        connection.settimeout(2)
                        if proxy:
                            header = read_exact(connection, 16)
                            assert header[:14] == PROXY_V2, header.hex()
                            addresses = read_exact(connection, struct.unpack("!H", header[14:])[0])
                            assert struct.unpack("!H", addresses[10:12])[0] == entry
                            seen.append(socket.inet_ntoa(addresses[:4]))
                        else:
                            seen.append("tcp")
                        value = read_exact(connection, len(PAYLOAD))
                        connection.sendall(value)
                except socket.timeout:
                    continue
                except (AssertionError, EOFError, OSError) as exc:
                    errors.append(exc)
                    return

        if protocol != "udp":
            backend.listen()
        worker = threading.Thread(target=echo, daemon=True)
        worker.start()
        cleanup.callback(lambda: (stopped.set(), worker.join(timeout=3)))

        def run(role, binary):
            role_dir = folder / role
            role_dir.mkdir()
            token = "incorrect-" + "9" * 48 if wrong_token and role == "client" else TOKEN
            request = dict(action="render", name=NAME, kind="reverse", role=role, host="127.0.0.1",
                           port=outer, token=token, ports=f"127.0.0.1:{entry}=127.0.0.1:{port}",
                           transport={"wss": "ws", "wssmux": "wsmux"}.get(transport, transport),
                           udp=protocol != "tcp", encryption=encryption)
            if protocol == "udp" and iran == foreign == renderer:
                request["port_protocol"] = "udp"
            result = subprocess.run([renderer, "speedbox-json", "-"], input=json.dumps(request),
                                    text=True, capture_output=True, check=True)
            answer = json.loads(result.stdout)
            assert answer["ok"], answer
            body = answer["data"]["main"].replace(f"[{role}]", f"[{role}]\nskip_optz = true")
            if encryption or transport in ("sudoku", "ledger"):
                assert 'peer_auth = "required"' in body
            if require_udp_peer:
                body = body.replace(f"[{role}]", f'[{role}]\npeer_auth = "required"', 1)
            if tls:
                template = {"wss": "ws", "wssmux": "wsmux"}[transport]
                body = body.replace(f'transport = "{template}"', f'transport = "{transport}"', 1)
                if role == "server":
                    body = body.replace("[server]", f'[server]\ntls_cert = "{cert}"\ntls_key = "{key}"', 1)
                else:
                    body = body.replace(f'127.0.0.1:{outer}', f'localhost:{outer}', 1)
                    body = body.replace('[client]', '[client]\nedge_ip = "127.0.0.1"', 1)
            if role == "server" and proxy:
                assert "proxy_protocol = false" in body
                body = body.replace("proxy_protocol = false", "proxy_protocol = true")
            config = role_dir / f"{NAME}.toml"
            config.write_text(body)
            output = cleanup.enter_context((role_dir / "engine.log").open("w"))
            process = subprocess.Popen([binary, "-c", str(config)], stdout=output, stderr=subprocess.STDOUT)
            cleanup.callback(stop, process)
            return process

        processes = (run("server", iran), run("client", foreign))
        sources = ("127.0.0.2", "127.0.0.3") if proxy else ("127.0.0.1",)
        for source in sources:
            until = time.monotonic() + (8 if wrong_token else 35)
            passed = False
            while time.monotonic() < until:
                try:
                    assert all(p.poll() is None for p in processes), "an engine exited"
                    if protocol == "udp":
                        verify_udp(entry)
                    else:
                        verify_tcp(entry, source)
                    passed = True
                    break
                except (TimeoutError, OSError, EOFError):
                    time.sleep(0.25)
            if passed == wrong_token or errors:
                for log in folder.glob("*/engine.log"):
                    print(f"{log.parent.name}: {log.read_text()[-2500:]}")
                raise AssertionError(f"traffic expected={not wrong_token}, received={passed}, backend_errors={errors}")
        if proxy:
            assert seen == list(sources), seen
        if wrong_token:
            assert not seen, seen


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("previous", nargs="+", type=lambda p: str(Path(p).resolve()))
    parser.add_argument("candidate", type=lambda p: str(Path(p).resolve()))
    args = parser.parse_args()
    pairs = [(old, args.candidate) for old in args.previous]
    pairs += [(args.candidate, old) for old in args.previous]
    pairs.append((args.candidate, args.candidate))
    for iran, foreign in pairs:
        case(args.candidate, iran, foreign, proxy=True)
        case(args.candidate, iran, foreign, protocol="udp")
        case(args.candidate, iran, foreign, transport="udp", protocol="udp")
        print(f"PASS staged TCP, UDP forwarding, UDP carrier and PROXY v2 | {Path(iran).name} / {Path(foreign).name}", flush=True)

    case(args.candidate, args.candidate, args.candidate, transport="udp", protocol="udp", require_udp_peer=True)
    print("PASS UDP carrier with required mutual peer authentication", flush=True)

    for method, encryption in (("tcp", "stealth"), ("tcp", "scrap"), ("tcpmux", "stealth+"), ("ws", "stealth"),
                               ("wss", "stealth"), ("wsmux", "stealth"), ("wssmux", "stealth"), ("sudoku", ""), ("ledger", "")):
        for wrong in (False, True):
            case(args.candidate, args.candidate, args.candidate, transport=method,
                 encryption=encryption, proxy=not wrong and method in ("tcp", "tcpmux", "wsmux", "wssmux", "sudoku", "ledger"),
                 wrong_token=wrong)
        case(args.candidate, args.candidate, args.candidate, transport=method, encryption=encryption, protocol="udp")
        print(f"PASS authenticated {method}, wrong-token rejection and UDP forwarding", flush=True)


if __name__ == "__main__":
    main()
