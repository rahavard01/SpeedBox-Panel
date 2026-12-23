#!/usr/bin/env python3
"""Render strongly validated swanctl policy for SpeedBox IPsec gateways."""

import ipaddress
import json
import re
import sys

FQDN = re.compile(r'(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}', re.ASCII)
SECRET = re.compile(r'[0-9a-f]{64}', re.ASCII)
INGRESS_PATHS = ('direct', 'routed', 'port-relay')
IKEV2_PROPOSALS = ','.join((
    'aes256gcm16-prfsha256-ecp256',
    'aes256-sha256-prfsha256-modp2048', 'aes128-sha256-prfsha256-modp2048',
    'aes256-sha1-prfsha1-modp2048', 'aes128-sha1-prfsha1-modp2048',
    # Built-in Windows clients can require MODP 1024 with their default policy.
    'aes256-sha256-prfsha256-modp1024', 'aes128-sha256-prfsha256-modp1024',
    'aes256-sha1-prfsha1-modp1024', 'aes128-sha1-prfsha1-modp1024',
))
L2TP_PROPOSALS = ','.join((
    'aes256-sha256-modp2048', 'aes128-sha256-modp2048',
    'aes256-sha1-modp2048', 'aes128-sha1-modp2048',
    # Legacy Android and Windows may only propose MODP 1024 in IKEv1.
    'aes256-sha256-modp1024', 'aes128-sha256-modp1024',
    'aes256-sha1-modp1024', 'aes128-sha1-modp1024',
))


def address(value):
    if not isinstance(value, str):
        raise ValueError('Expected an IP address.')
    result = ipaddress.ip_address(value)
    if result.is_unspecified or result.is_multicast or result.is_loopback or result.is_link_local:
        raise ValueError('An explicitly assigned unicast address is required.')
    return str(result)


def listen_address(value, path):
    if path not in INGRESS_PATHS:
        raise ValueError('Invalid IPsec ingress path.')
    # Port-forwarding engines can connect to the service on the exit's loopback.
    if path == 'port-relay' and value == '127.0.0.1':
        return value
    return address(value)


def bindings(section):
    if 'listeners' not in section:
        return ((listen_address(section['listen'], section.get('path', 'direct')),
                 section.get('path', 'direct')),)
    listeners = section['listeners']
    if not isinstance(listeners, list) or not listeners:
        raise ValueError('Expected IPv4 gateway addresses.')
    result = []
    for value in listeners:
        path = 'port-relay' if value == '127.0.0.1' else 'direct'
        listen = str(ipaddress.IPv4Address(listen_address(value, path)))
        result.append((listen, path))
    if len(set(result)) != len(result):
        raise ValueError('Gateway addresses must be distinct.')
    return tuple(result)


def local_addresses(section):
    return ', '.join(listen for listen, _ in bindings(section))


def render(policy):
    ike = policy.get('ikev2')
    l2tp = policy.get('l2tp')
    if not ike and not l2tp:
        raise ValueError('Select at least one IPsec service.')
    sections, pools, secrets = [], [], []
    if ike:
        hostname = ike['hostname']
        if not FQDN.fullmatch(hostname):
            raise ValueError('Invalid IKEv2 certificate identity.')
        network = ipaddress.ip_network(ike['network'])
        if network.version != 4 or not 16 <= network.prefixlen <= 27 or not any(network.subnet_of(ipaddress.ip_network(block)) for block in ('10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16')):
            raise ValueError('An IPv4 private lease range is required.')
        dns = ike['dns']
        if not isinstance(dns, list) or not 1 <= len(dns) <= 3:
            raise ValueError('Invalid IKEv2 DNS list.')
        address_list = ', '.join(address(item) for item in dns)
        pools.append(f'    speedbox-ikev2 {{\n        addrs = {network}\n        dns = {address_list}\n    }}')
        sections.append(f'''    speedbox-ikev2 {{
        version = 2
        local_addrs = {local_addresses(ike)}
        remote_addrs = %any
        pools = speedbox-ikev2
        encap = yes
        unique = never
        fragmentation = yes
        dpd_delay = 25s
        send_cert = always
        proposals = {IKEV2_PROPOSALS}
        local {{
            auth = pubkey
            certs = speedbox-ikev2.pem
            id = {hostname}
        }}
        remote {{
            auth = eap-radius
            eap_id = %any
        }}
        children {{
            speedbox-internet {{
                local_ts = 0.0.0.0/0
                remote_ts = dynamic
                esp_proposals = aes256gcm16,aes256-sha256,aes128-sha256,aes256-sha1,aes128-sha1
                dpd_action = clear
            }}
        }}
    }}''')
    if l2tp:
        if l2tp.get('sa_relay') is not True:
            raise ValueError('The L2TP socket relay and IPsec firewall are required.')
        listen = ', '.join(str(ipaddress.IPv4Address(value)) for value, _ in bindings(l2tp))
        psk = l2tp['psk']
        if not SECRET.fullmatch(psk) and not re.fullmatch(r'[0-9]{6}', psk):
            raise ValueError('Invalid L2TP pre-shared secret.')
        secrets.append(f'    ike-speedbox-l2tp {{\n        secret = {psk}\n    }}')
        sections.append(f'''    speedbox-l2tp {{
        version = 1
        local_addrs = {listen}
        remote_addrs = %any
        encap = yes
        aggressive = no
        unique = never
        fragmentation = yes
        dpd_delay = 25s
        dpd_timeout = 90s
        proposals = {L2TP_PROPOSALS}
        local {{
            auth = psk
        }}
        remote {{
            auth = psk
        }}
        children {{
            speedbox-ppp {{
                mode = transport
                local_ts = dynamic[udp/1701]
                remote_ts = dynamic[udp]
                mark_in = %unique
                mark_in_sa = no
                set_mark_in = %same
                mark_out = %unique
                # Legacy Android PF_KEY clients can send a 96-bit SHA-256 ICV
                # after negotiating the standard 128-bit transform.
                esp_proposals = aes256-sha1,aes128-sha1,aes256-sha256,aes128-sha256
                dpd_action = clear
            }}
        }}
    }}''')
    return ''.join(f'{name} {{\n' + '\n'.join(items) + '\n}\n' for name, items in (
        ('connections', sections), ('pools', pools), ('secrets', secrets),
    ) if items)


if __name__ == '__main__':
    sys.stdout.write(render(json.load(sys.stdin)))
