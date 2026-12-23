#!/usr/bin/env python3
"""Render the private L2TP listener and protect the decrypted UDP socket."""
import argparse
import ipaddress
import json
import socket
import subprocess
from pathlib import Path

from l2tp_relay import MARK, SO_MARK, SO_RCVMARK, read_mark
from strongswan import INGRESS_PATHS, address, bindings, listen_address

CONFIG = '/etc/speedbox-ipsec'
STATE = '/run/speedbox-l2tp'
SCRIPT = '/opt/speedbox-ipsec/current'
PRIVATE_PORT = 21701
PRIVATE_BLOCKS = tuple(ipaddress.ip_network(cidr) for cidr in ('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'))


def l2tp_address(value, path):
    return str(ipaddress.IPv4Address(listen_address(value, path)))


def render(policy):
    listeners = [(l2tp_address(listen, path), path) for listen, path in bindings(policy)]
    guard = ''.join(f'ExecStartPre=/usr/bin/python3 {SCRIPT}/l2tp_gateway.py protect {listen} --path {path}\n'
                    for listen, path in listeners)
    relay_bindings = ' '.join(f'--listen {listen}' for listen, _ in listeners)
    if len(listeners) == 1:
        relay_bindings += f' --path {listeners[0][1]}'
    network = ipaddress.IPv4Network(policy['network'])
    if not 16 <= network.prefixlen <= 27 or not any(network.subnet_of(block) for block in PRIVATE_BLOCKS):
        raise ValueError('A private IPv4 lease range between /16 and /27 is required.')
    dns = policy['dns']
    if not isinstance(dns, list) or not 1 <= len(dns) <= 2:
        raise ValueError('One or two IPv4 DNS resolvers are required.')
    resolvers = ''.join(f'ms-dns {ipaddress.IPv4Address(address(item))}\n' for item in dns)
    # Keep each userspace xl2tpd well below select(2)'s descriptor limit.
    # Every worker owns a disjoint /24 and uses the same local RADIUS policy.
    pools = list(network.subnets(new_prefix=24)) if network.prefixlen == 20 else [network]
    files = {}
    units = []
    for index, pool in enumerate(pools):
        suffix = f'-{index}' if index else ''
        resources = 'TasksMax=1024\nLimitNOFILE=1024\n' if len(pools) > 1 else ''
        name = 'xl2tpd' + suffix
        unit = f'speedbox-{name}.service'
        units.append(unit)
        files[f'{CONFIG}/{name}.conf'] = f'''[global]
listen-addr = 127.0.0.1
port = {PRIVATE_PORT + index}
force userspace = yes

[lns default]
local ip = {pool[1]}
ip range = {pool[2]}-{pool[-2]}
require authentication = yes
refuse pap = yes
pppoptfile = {CONFIG}/options.l2tpd
length bit = yes
'''
        files[f'/etc/systemd/system/{unit}'] = f'''[Unit]
Description=SpeedBox private L2TP listener
PartOf=speedbox-l2tp-relay.service

[Service]
Type=exec
{resources}RuntimeDirectory=speedbox-l2tp{suffix}
UMask=0077
ExecStartPre=/usr/bin/test -s {CONFIG}/radiusclient.conf
ExecStart=/usr/sbin/xl2tpd -D -c {CONFIG}/{name}.conf -p {STATE}{suffix}/xl2tpd.pid -C {STATE}{suffix}/xl2tpd.control
'''
    files[f'{CONFIG}/options.l2tpd'] = f'''auth
require-mschap-v2
refuse-pap
refuse-chap
refuse-mschap
refuse-eap
nodefaultroute
lcp-echo-interval 20
lcp-echo-failure 3
plugin radius.so
radius-config-file {CONFIG}/radiusclient.conf
avpair NAS-Identifier=speedbox-l2tp
{resolvers}'''
    dependencies = ' '.join(units)
    options = f' --backends {len(pools)}' if len(pools) > 1 else ''
    limits = 'LimitNOFILE=16384\n' if len(pools) > 1 else ''
    files['/etc/systemd/system/speedbox-l2tp-relay.service'] = f'''[Unit]
Description=SpeedBox L2TP IPsec session relay
Wants=network-online.target
BindsTo={dependencies}
After=network-online.target {dependencies}

[Service]
Type=exec
{limits}UMask=0077
{guard}ExecStart=/usr/bin/python3 {SCRIPT}/l2tp_relay.py {relay_bindings} --backend-port {PRIVATE_PORT}{options}
Restart=on-failure

[Install]
WantedBy=multi-user.target
'''
    return files


def firewall_rules(listen, path='direct'):
    listen = l2tp_address(listen, path)
    for chain, address_flag, port_flag, direction in (
        ('INPUT', '-d', '--dport', 'in'),
        ('OUTPUT', '-s', '--sport', 'out'),
    ):
        yield chain, [
            address_flag, f'{listen}/32', '-p', 'udp', port_flag, '1701',
            '-m', 'policy', '--dir', direction, '--pol', 'none',
            '-m', 'comment', '--comment', 'speedbox-l2tp-protected',
            '-j', 'DROP',
        ]


def verify_marks():
    mark = MARK.pack(1)
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as receiver, socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sender:
        receiver.setsockopt(socket.SOL_SOCKET, SO_RCVMARK, 1)
        receiver.bind(('127.0.0.1', 0))
        receiver.settimeout(1)
        sender.sendmsg([b'speedbox'], [(socket.SOL_SOCKET, SO_MARK, mark)], 0, receiver.getsockname())
        _, ancillary, flags, _ = receiver.recvmsg(32, socket.CMSG_SPACE(MARK.size))
        if read_mark(ancillary, flags) != 1:
            raise RuntimeError('The host must preserve Linux IPsec packet marks.')


def protect(listen, path='direct', *, runner=subprocess.run):
    rules = tuple(firewall_rules(listen, path))
    verify_marks()
    # The service manager runs this before the relay binds UDP 1701. Keep the
    # guard across restarts and partial failures. Removal belongs to teardown
    # after the relay has stopped.
    prefix = ['iptables', '-w', '5']
    for chain, rule in rules:
        check = runner([*prefix, '-C', chain, *rule], capture_output=True, text=True)
        if check.returncode == 0:
            continue
        if check.returncode != 1:
            check.check_returncode()
        runner([*prefix, '-I', chain, '1', *rule], check=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='action', required=True)
    commands.add_parser('render').add_argument('policy', type=Path)
    protection = commands.add_parser('protect')
    protection.add_argument('listen')
    protection.add_argument('--path', choices=INGRESS_PATHS, default='direct')
    args = parser.parse_args()
    if args.action == 'render':
        print(json.dumps(render(json.loads(args.policy.read_text()))))
    else:
        protect(args.listen, args.path)


if __name__ == '__main__':
    main()
