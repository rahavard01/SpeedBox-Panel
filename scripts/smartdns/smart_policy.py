import ipaddress
import re

IDS = re.compile(r'[a-z0-9][a-z0-9-]{0,31}', re.ASCII)
NAME = re.compile(r'(?:[a-z0-9-]{1,63}\.)+[a-z0-9-]{1,63}\.?', re.ASCII)
NETWORK = re.compile(r'[a-f0-9]{64}', re.ASCII)
MATCH_ORDER = {'exact': 0, 'wildcard': 1, 'suffix': 2}


def matches(name, suffix, mode='suffix', apex=True):
    if name == suffix:
        return mode == 'exact' or (mode == 'suffix' and apex)
    if mode == 'exact' or not name.endswith('.' + suffix):
        return False
    return mode == 'suffix' or name.count('.') == suffix.count('.') + 1


def validate_resolver(spec):
    if spec.get('version') != 1 or spec.get('site') not in ('local', 'iran', 'foreign'):
        raise ValueError('Unsupported automatic resolver policy.')
    if not IDS.fullmatch(spec.get('catalog_revision', '').replace('.', '-')):
        raise ValueError('Invalid resolver catalog revision.')
    if not NAME.fullmatch(spec.get('probe_name', '')) or len(spec['probe_name']) > 253:
        raise ValueError('Invalid public probe name.')
    if type(spec.get('cache_entries')) is not int or not 1 <= spec['cache_entries'] <= 16384:
        raise ValueError('Invalid resolver cache entry limit.')
    if type(spec.get('cache_bytes')) is not int or not 65536 <= spec['cache_bytes'] <= 32 * 1024 * 1024:
        raise ValueError('Invalid resolver cache byte limit.')
    catalog = spec['catalog']
    if not 1 <= len(catalog) <= 20:
        raise ValueError('Invalid resolver catalog size.')
    names = set()
    ecs_resolvers = set()
    addresses = set()
    for item in catalog:
        address = ipaddress.ip_address(item['address'])
        if (not IDS.fullmatch(item['id']) or not IDS.fullmatch(item.get('provider', item['id'])) or item['id'] in names or address in addresses
                or not address.is_global or address.is_multicast or address.is_loopback
                or address.is_reserved or getattr(address, 'ipv4_mapped', None) or type(item['ecs']) is not bool):
            raise ValueError('Invalid or duplicate automatic resolver.')
        addresses.add(address)
        names.add(item['id'])
        if item['ecs']:
            ecs_resolvers.add(item['id'])
    if len(spec['evidence']) > 128:
        raise ValueError('Too many reviewed resolver observations.')
    if type(spec.get('rules_revision', 0)) is not int or spec.get('rules_revision', 0) < 0:
        raise ValueError('Invalid resolver rules revision.')
    if 'network_key' in spec and not NETWORK.fullmatch(spec['network_key']):
        raise ValueError('Invalid resolver network key.')
    for item in spec['evidence']:
        if (not 1 <= item['asn'] <= 4294967295 or not NAME.fullmatch(item['suffix']) or len(item['suffix']) > 253
                or item['type'] not in ('*', 'A', 'AAAA', 'HTTPS', 'SVCB', 'CNAME') or item['resolver'] not in names
                or item['route'] not in ('local', 'remote') or type(item['ecs']) is not bool
                or (item['ecs'] and item['resolver'] not in ecs_resolvers)
                or not 20 <= item['attempts'] <= 100000 or not 0 <= item['successes'] <= item['attempts']
                or type(item['expires']) is not int or item.get('match', 'suffix') not in MATCH_ORDER
                or type(item.get('apex', True)) is not bool or type(item.get('rule_id', 0)) is not int
                or ('network' in item and ('network_key' not in spec or item.get('match') != 'exact' or not NETWORK.fullmatch(item['network'])))):
            raise ValueError('Invalid reviewed resolver observation.')
        verified = item.get('verified_names', [])
        if (not isinstance(verified, list) or len(verified) > 32 or any(not isinstance(value, str)
                or len(value) > 253 or not NAME.fullmatch(value) for value in verified)):
            raise ValueError('Invalid verified rule names.')
