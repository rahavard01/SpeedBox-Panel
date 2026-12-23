"""Create an isolated host receipt for loopback protocol and resource tests."""
import json
import time
import uuid


def signed_fixture(root, port, policy, age):
    from smart_lease import publish, uptime

    node = root / f'node-{port}'
    node.mkdir(mode=0o700)
    for name in ('fullchain.pem', 'privkey.pem', 'asn.sqlite3', 'diagnostic.json'):
        if (root / name).is_file():
            (node / name).symlink_to(root / name)
    path = node / 'policy.json'
    issued = int(time.time()) - age
    policy = policy | {'owner': str(uuid.uuid4()), 'access_issued_at': issued * 1_000_000,
                       'valid_until': issued + 180, 'dns_lease': {'version': 1, 'until': issued + 3600}}
    publish(policy, path, lambda dst, data, group: dst.write_bytes(data), 0, now=issued, ticks=uptime() - age)
    path.write_text(json.dumps(policy))
    return path
