#!/usr/bin/env python3
"""Local FreeRADIUS account admission and monotonic traffic counters."""
import collections
import contextlib
import ipaddress
import json
import os
import re
import sqlite3
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path('/var/lib/speedbox-ipsec')
DB = ROOT / 'accounting' / 'sessions.sqlite3'
POLICY = ROOT / 'accounts.json'
PROTOCOLS = {'speedbox-ikev2': 'ikev2', 'speedbox-l2tp': 'l2tp'}
SESSION_TTL = 100
PENDING_TTL = 25


@contextlib.contextmanager
def transaction(path=DB):
    connection = sqlite3.connect(path, timeout=8)
    connection.row_factory = sqlite3.Row
    try:
        with connection:
            connection.execute('BEGIN IMMEDIATE')
            yield connection
    finally:
        connection.close()


def initialize():
    with transaction() as db:
        db.execute("""CREATE TABLE IF NOT EXISTS sessions (
            protocol TEXT NOT NULL, session TEXT NOT NULL, port TEXT NOT NULL,
            user_id INTEGER NOT NULL, framed_ip TEXT NOT NULL, up INTEGER NOT NULL,
            down INTEGER NOT NULL, seen INTEGER NOT NULL, active INTEGER NOT NULL,
            PRIMARY KEY (protocol, session))""")
        db.execute('CREATE INDEX IF NOT EXISTS sessions_user ON sessions (user_id)')
        db.execute("""CREATE TABLE IF NOT EXISTS pending (
            protocol TEXT NOT NULL, port TEXT NOT NULL, user_id INTEGER NOT NULL,
            expires INTEGER NOT NULL, PRIMARY KEY (protocol, port))""")
        db.execute('CREATE INDEX IF NOT EXISTS pending_expiry ON pending (expires)')
        db.execute('CREATE INDEX IF NOT EXISTS pending_user ON pending (user_id)')
        db.execute('CREATE INDEX IF NOT EXISTS sessions_protocol ON sessions (active, protocol, seen)')
        db.execute('CREATE TABLE IF NOT EXISTS baseline (user_id INTEGER PRIMARY KEY, up INTEGER NOT NULL, down INTEGER NOT NULL)')

        db.execute('CREATE INDEX IF NOT EXISTS sessions_live ON sessions (active, user_id, seen)')
        db.execute('''CREATE TABLE IF NOT EXISTS absent (protocol TEXT, session TEXT,
            seen INTEGER, checked INTEGER, PRIMARY KEY(protocol,session))''')
        db.execute('''CREATE TRIGGER IF NOT EXISTS clear_absent AFTER UPDATE OF active ON sessions
            WHEN NEW.active=0 BEGIN DELETE FROM absent WHERE protocol=NEW.protocol AND session=NEW.session; END''')
        # Import historical counters exactly once. Triggers preserve late Stop
        # deltas and retries even while an older RADIUS process is finishing.
        if not metered(db):
            db.execute('CREATE TABLE meter (user_id INTEGER PRIMARY KEY, up INTEGER NOT NULL, down INTEGER NOT NULL)')
            db.execute('INSERT INTO meter SELECT user_id,SUM(up),SUM(down) FROM sessions GROUP BY user_id')
        db.execute("""CREATE TRIGGER IF NOT EXISTS meter_start AFTER INSERT ON sessions BEGIN
            INSERT INTO meter VALUES (NEW.user_id, NEW.up, NEW.down)
            ON CONFLICT(user_id) DO UPDATE SET up=up+NEW.up, down=down+NEW.down;
        END""")
        db.execute("""CREATE TRIGGER IF NOT EXISTS meter_delta AFTER UPDATE OF up, down ON sessions
            WHEN NEW.up != OLD.up OR NEW.down != OLD.down BEGIN
            UPDATE meter SET up=up+(NEW.up-OLD.up), down=down+(NEW.down-OLD.down) WHERE user_id=NEW.user_id;
        END""")


def metered(db):
    return db.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='meter'").fetchone() is not None


def current_policy(policy, now):
    # Old installations retain their deadline until the first successful v2 publication.
    return policy.get('policy_version') == 2 or policy.get('valid_until', 0) > now


def read_policy(path=POLICY):
    try:
        return json.loads(path.read_bytes())
    except FileNotFoundError:
        return {'valid_until': 0, 'accounts': {}}


def fingerprint():
    info = POLICY.stat()
    return f'{info.st_ino}:{info.st_mtime_ns}:{info.st_size}'


def index_policy(document, group):
    # Never let the accounting writer supply password hashes or authorizations.
    # Publish an immutable root-owned index alongside the canonical JSON.
    target = POLICY.with_suffix('.sqlite3')
    with tempfile.TemporaryDirectory(dir=POLICY.parent) as folder:
        path = Path(folder) / target.name
        with contextlib.closing(sqlite3.connect(path)) as db, db:
            db.execute('CREATE TABLE metadata (version TEXT, data TEXT)')
            metadata = {k: v for k, v in document.items() if k not in ('accounts', 'usernames')}
            db.execute('INSERT INTO metadata VALUES (?,?)', (fingerprint(), json.dumps(metadata)))
            db.execute('CREATE TABLE accounts (username TEXT PRIMARY KEY, id INTEGER, data TEXT)')
            db.executemany('INSERT INTO accounts VALUES (?,?,?)', (
                (name, uid, json.dumps(document['accounts'][uid])) for name, uid in document['usernames'].items()))
        os.chown(path, 0, group)
        path.chmod(0o640)
        path.replace(target)


def lookup(username):
    # A racing publication, interrupted upgrade or missing index falls back to JSON.
    try:
        uri = POLICY.with_suffix('.sqlite3').as_uri() + '?mode=ro&immutable=1'
        with contextlib.closing(sqlite3.connect(uri, uri=True)) as db:
            metadata = db.execute('SELECT version,data FROM metadata').fetchone()
            if metadata and metadata[0] == fingerprint():
                row = db.execute('SELECT id,data FROM accounts WHERE username=?', (username,)).fetchone()
                if not row:
                    return {'accounts': {}, 'usernames': {}}
                return dict(json.loads(metadata[1]), accounts={str(row[0]): json.loads(row[1])},
                            usernames={username: row[0]})
    except (OSError, sqlite3.Error, ValueError):
        pass
    return read_policy()


def totals(db, identity):
    if metered(db):
        row = db.execute('SELECT up,down FROM meter WHERE user_id=?', (identity,)).fetchone()
    else:
        row = db.execute('SELECT SUM(up),SUM(down) FROM sessions WHERE user_id=?', (identity,)).fetchone()
    baseline = db.execute('SELECT up,down FROM baseline WHERE user_id=?', (identity,)).fetchone()
    return tuple((int(row[i] or 0) if row else 0) + (baseline[i] if baseline else 0) for i in range(2))


def update_baseline(db, accounts):
    existing = {uid: (up, down, base_up, base_down) for uid, up, down, base_up, base_down in
                db.execute("""SELECT b.user_id,COALESCE(m.up,0),COALESCE(m.down,0),b.up,b.down
                              FROM baseline b LEFT JOIN meter m USING(user_id)""")}
    changes = []
    for identity, account in accounts.items():
        up, down, a, b = existing.get(identity, (0, 0, 0, 0))
        if identity not in existing:
            row = db.execute('SELECT up,down FROM meter WHERE user_id=?', (identity,)).fetchone()
            if row:
                up, down = row
        target = max(a, account['up'] - up), max(b, account['down'] - down)
        if identity not in existing or target != (a, b):
            changes.append((identity, *target))
    db.executemany('INSERT OR REPLACE INTO baseline VALUES (?,?,?)', changes)


def eligible(db, policy, identity, now, usage=None):
    account = policy['accounts'].get(str(identity))
    if not account or not current_policy(policy, now) or account['banned'] or (account['expires'] and account['expires'] <= now):
        return False
    up, down = totals(db, identity) if usage is None else usage
    outstanding = max(0, up - account['up']) + max(0, down - account['down'])
    return outstanding < account['quota']


def online_counts(db, now):
    return dict(db.execute('SELECT user_id, COUNT(*) FROM sessions WHERE active = 1 AND seen > ? GROUP BY user_id',
                           (now - SESSION_TTL,)))


def read_online(path, now):
    with contextlib.closing(sqlite3.connect(path.as_uri() + '?mode=ro', uri=True, timeout=5)) as db:
        return online_counts(db, now)


def stats(db, now):
    online = online_counts(db, now)
    # The first pre-upgrade report may still have the legacy schema.
    source = "meter" if metered(db) else "(SELECT user_id,SUM(up) up,SUM(down) down FROM sessions GROUP BY user_id)"
    rows = db.execute(f"""WITH usage AS (SELECT * FROM {source})
        SELECT b.user_id,b.up+COALESCE(m.up,0),b.down+COALESCE(m.down,0)
        FROM baseline b LEFT JOIN usage m USING(user_id)
        UNION ALL SELECT user_id,up,down FROM usage WHERE user_id NOT IN (SELECT user_id FROM baseline)""")
    return {uid: {'up': up, 'down': down, 'online': online.get(uid, 0)} for uid, up, down in rows}


def snapshot(path, now, preview=False):
    with contextlib.closing(sqlite3.connect(path.as_uri() + '?mode=ro', uri=True, timeout=3)) as db:
        db.execute('BEGIN')
        if preview and not metered(db):
            return {'online': online_counts(db, now)}
        rows = stats(db, now)
        if not preview:
            return {'accounts': rows}
        counts = {'l2tp': 0, 'ikev2': 0}
        counts.update(db.execute('SELECT protocol, COUNT(*) FROM sessions WHERE active=1 AND seen>? GROUP BY protocol',
                                 (now - SESSION_TTL,)))
        return {'protocol_counts': counts, 'online': {uid: row['online'] for uid, row in rows.items() if row['online']},
                'usage': {uid: row['up'] + row['down'] for uid, row in rows.items() if row['up'] or row['down']}}


def account_protocols(account):
    return account.get('protocols', [account['protocol']] if 'protocol' in account else [])


def expired_sessions(db, policy, now):
    counts = collections.defaultdict(int)
    closed = []
    allowed = {}
    if metered(db):
        rows = db.execute('''SELECT s.*, COALESCE(b.up,0)+m.up AS used_up,COALESCE(b.down,0)+m.down AS used_down
            FROM sessions s JOIN meter m USING(user_id) LEFT JOIN baseline b USING(user_id)
            WHERE s.active=1 AND s.seen>? ORDER BY s.user_id,s.rowid''', (now - SESSION_TTL,))
    else:
        rows = db.execute('SELECT * FROM sessions WHERE active=1 AND seen>? ORDER BY user_id,rowid', (now - SESSION_TTL,))
    for session in rows:
        identity = session['user_id']
        account = policy['accounts'].get(str(identity), {})
        counts[identity] += 1
        limit = account.get('limit', 0)
        if identity not in allowed:
            usage = (session['used_up'], session['used_down']) if 'used_up' in session.keys() else None
            allowed[identity] = eligible(db, policy, identity, now, usage)
        if (not allowed[identity] or session['protocol'] not in account_protocols(account)
                or (limit and counts[identity] > limit)):
            closed.append(dict(session))
    return closed


def session_rates(db, policy, now):
    rates = {}
    shared = collections.defaultdict(dict)
    for session in db.execute('SELECT * FROM sessions WHERE active = 1 AND seen > ? ORDER BY seen', (now - SESSION_TTL,)):
        uid = str(session['user_id'])
        account = policy['accounts'].get(uid, {})
        address = session['framed_ip']
        if address and session['protocol'] in account_protocols(account):
            if 'speed_kbps' in account:
                shared[uid][address] = session['protocol']
            else:
                rates[address] = (session['protocol'], account['speed'] * 125000)
    for uid, clients in shared.items():
        rate, extra = divmod(policy['accounts'][uid]['speed_kbps'] * 125, len(clients))
        for i, address in enumerate(sorted(clients)):
            rates[address] = (clients[address], rate + (i < extra))
    return rates


def attr(environ, name):
    return environ.get(name, environ.get(name.upper().replace('-', '_'), ''))


def counter(environ, direction):
    octets = attr(environ, f'Acct-{direction}-Octets')
    gigs = attr(environ, f'Acct-{direction}-Gigawords')
    if any(value and (not value.isdecimal() or len(value) > 10 or int(value) > 0xffffffff) for value in (octets, gigs)):
        raise ValueError('Invalid RADIUS accounting counter.')
    return min((int(gigs or 0) << 32) + int(octets or 0), (1 << 63) - 1)


def accounting(db, environ, protocol, port, identity, now):
    identifier = attr(environ, 'Acct-Session-Id')
    status = attr(environ, 'Acct-Status-Type')
    if not identifier or len(identifier) > 200 or status not in ('Start', 'Interim-Update', 'Stop', '1', '3', '2'):
        return
    framed = attr(environ, 'Framed-IP-Address')
    try:
        framed = str(ipaddress.IPv4Address(framed)) if framed else ''
    except ValueError:
        framed = ''
    active = int(status not in ('Stop', '2'))
    db.execute("""INSERT INTO sessions VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(protocol, session) DO UPDATE SET
        up = MAX(up, excluded.up), down = MAX(down, excluded.down),
        port = CASE WHEN excluded.port != '' THEN excluded.port ELSE port END,
        framed_ip = CASE WHEN excluded.framed_ip != '' THEN excluded.framed_ip ELSE framed_ip END,
        seen = MAX(seen, excluded.seen), active = MIN(active, excluded.active)
        WHERE user_id = excluded.user_id""", (
        protocol, identifier, port, identity, framed, counter(environ, 'Input'), counter(environ, 'Output'), now, active,
    ))
    if active:
        db.execute('DELETE FROM pending WHERE protocol = ? AND port = ? AND user_id = ?', (protocol, port, identity))


def admit(db, account, identity, protocol, port, now, capacity=None):
    db.execute('DELETE FROM pending WHERE expires <= ?', (now,))
    if not port or not port.isdecimal() or len(port) > 10:
        return False
    # A missing accounting update is not proof of disconnection. The root
    # sweep verifies stale records independently against the gateway.
    active = db.execute('SELECT COUNT(*) FROM sessions WHERE user_id = ? AND active = 1', (identity,)).fetchone()[0]
    pending = db.execute('SELECT COUNT(*) FROM pending WHERE user_id = ? AND (protocol != ? OR port != ?)',
                         (identity, protocol, port)).fetchone()[0]
    if account['limit'] and active + pending >= account['limit']:
        return False
    if capacity:
        occupied = db.execute('SELECT COUNT(*) FROM sessions WHERE active=1 AND protocol=?', (protocol,)).fetchone()[0]
        reserved = db.execute('SELECT COUNT(*) FROM pending WHERE protocol=? AND port!=?', (protocol, port)).fetchone()[0]
        if occupied + reserved >= capacity:
            return False
    db.execute('INSERT OR REPLACE INTO pending VALUES (?, ?, ?, ?)', (protocol, port, identity, now + PENDING_TTL))
    return True


def request(action, environ, now):
    username = attr(environ, 'User-Name')
    protocol = PROTOCOLS.get(attr(environ, 'NAS-Identifier'))
    port = attr(environ, 'NAS-Port')
    with transaction() as db:
        if action == 'accounting' and protocol and attr(environ, 'Acct-Status-Type') in ('Stop', '2', 'Interim-Update', '3'):
            # A NAS session remains owned by its original account across renames
            # and deletion. Never create a session for a revoked identity.
            owner = db.execute('SELECT user_id FROM sessions WHERE protocol=? AND session=?',
                               (protocol, attr(environ, 'Acct-Session-Id'))).fetchone()
            if owner:
                accounting(db, environ, protocol, port, owner[0], now)
                return 0
        policy = lookup(username)
        identity = policy.get('usernames', {}).get(username)
        if 'usernames' not in policy and (match := re.fullmatch(r'sb-([1-9][0-9]{0,17})', username)):
            identity = int(match[1])
        account = policy['accounts'].get(str(identity), {})
        if not protocol or protocol not in account_protocols(account):
            return 0 if action == 'accounting' else 1
        if action == 'accounting':
            accounting(db, environ, protocol, port, identity, now)
            return 0
        if not eligible(db, policy, identity, now):
            return 1
        if action == 'authorize':
            print('NT-Password := 0x' + account['hash'])
        elif action == 'admit':
            if not admit(db, account, identity, protocol, port, now, policy.get('capacity', {}).get(protocol)):
                return 1
            if account['expires']:
                print(f'Session-Timeout := {min(2147483647, account["expires"] - now)}')
            print('Acct-Interim-Interval := 30')
        else:
            return 1
    return 0


if __name__ == '__main__':
    try:
        sys.exit(request(sys.argv[1], os.environ, int(time.time())))
    except (OSError, ValueError, sqlite3.Error):
        sys.exit(1)
