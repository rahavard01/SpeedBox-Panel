"""Ordinary DNS access receipts, written only by the authenticated management helper."""
import ctypes
import hashlib
import hmac
import json
import math
import os
from pathlib import Path
import tempfile
import time

SHORT = 180
MAXIMUM = 3600
VERSION = 1
SEAL = 'access-receipt.json'
KEY = 'access-receipt.key'
GUARD = 'access-clock.json'
CLOCK_STEP = 5
# Include the ordinary DNS relay credential and all identity/entitlement data used by either path.
MATERIAL = ('owner', 'access_issued_at', 'valid_until', 'dns_lease', 'access',
            'relay_token_hash', 'gaming_exit_grants')


def encoded(obj):
    return json.dumps(obj, sort_keys=True, separators=(',', ':'), ensure_ascii=True, allow_nan=False).encode()


def digest(policy):
    return hashlib.sha256(encoded({k: policy[k] for k in MATERIAL if k in policy})).hexdigest()


def boot_id():
    return Path('/proc/sys/kernel/random/boot_id').read_text(encoding='ascii').strip()


def uptime():
    return time.clock_gettime(time.CLOCK_BOOTTIME)


def synchronized():
    # Query the Linux kernel time discipline without spawning timedatectl or doing network I/O.
    # modes=0, return values 0..4 indicate synchronized time; TIME_ERROR (5) is unsynchronized.
    try:
        buf = ctypes.create_string_buffer(1024)
        return 0 <= ctypes.CDLL(None).adjtimex(ctypes.byref(buf)) < 5
    except (OSError, AttributeError):
        return False


def validate(policy):
    if 'dns_lease' not in policy:
        return
    lease = policy['dns_lease']
    rev = policy.get('access_issued_at')
    if (not isinstance(lease, dict) or set(lease) != {'version', 'until'} or type(lease['version']) is not int
            or lease['version'] != VERSION or type(rev) is not int or rev <= 0 or type(lease['until']) is not int):
        raise ValueError('invalid_ordinary_lease')
    issued = rev // 1_000_000
    if (type(policy.get('valid_until')) is not int or policy['valid_until'] != issued + SHORT
            or not issued + SHORT <= lease['until'] <= issued + MAXIMUM):
        raise ValueError('invalid_ordinary_deadline')


def load_seal(root):
    key = (root / KEY).read_bytes()
    record = json.loads((root / SEAL).read_bytes())
    if len(key) != 32 or not hmac.compare_digest(hmac.digest(key, encoded(record['stamp']), 'sha256').hex(), record['mac']):
        raise ValueError('ordinary_receipt_integrity')
    return record['stamp']


def publish(policy, path, write, group, *, floor=0, resume=False, now=None, ticks=None, boot=None):
    """Advance the root-owned high-water mark under the existing host operation flock."""
    root = path.parent
    if 'dns_lease' not in policy:
        if (root / KEY).exists() or (root / SEAL).exists():
            raise ValueError('ordinary_lease_downgrade')
        return
    validate(policy)
    now = time.time() if now is None else now
    rev = policy['access_issued_at']
    issued = rev // 1_000_000
    if issued > now + CLOCK_STEP or policy['valid_until'] <= now:
        raise ValueError('ordinary_lease_clock_or_expiry')
    stamp = {'version': VERSION, 'owner': policy['owner'], 'revision': rev, 'digest': digest(policy),
             'wall': max(now, issued), 'ticks': uptime() if ticks is None else ticks, 'boot': boot or boot_id()}
    if rev < floor:
        raise ValueError('ordinary_lease_stale')
    if (root / SEAL).exists():
        try:
            old = load_seal(root)
        except (OSError, ValueError, KeyError, TypeError):
            # Only a new authenticated management delivery may repair a broken receipt.
            if rev <= max(floor, (root / SEAL).stat().st_mtime_ns // 1000):
                raise ValueError('ordinary_receipt_repair_requires_new_revision')
            if not (root / KEY).is_file() or len((root / KEY).read_bytes()) != 32:
                write(root / KEY, os.urandom(32), group)
        else:
            if old.get('stopped') and (not resume or rev <= old['revision']):
                raise ValueError('ordinary_lease_stopped')
            if old['owner'] != stamp['owner'] or rev < old['revision']:
                raise ValueError('ordinary_lease_stale')
            if rev == old['revision']:
                if old['digest'] != stamp['digest']:
                    raise ValueError('ordinary_lease_conflict')
                return  # Redelivery must never reset the time anchor.
    elif not (root / KEY).exists():
        write(root / KEY, os.urandom(32), group)
    write_stamp(root, stamp, write, group)


def write_stamp(root, stamp, write, group):
    key = (root / KEY).read_bytes()
    if len(key) != 32:
        raise ValueError('ordinary_receipt_key')
    write(root / SEAL, encoded({'stamp': stamp, 'mac': hmac.digest(key, encoded(stamp), 'sha256').hex()}), group)


def suspend(path, owner, revision, write, group):
    """A stopped unit cannot recover its ordinary grants by restarting or renewing."""
    stamp = load_seal(path.parent)
    if stamp['owner'] != owner:
        raise ValueError('ordinary_lease_owner')
    stamp.update(stopped=True, revision=max(revision, stamp['revision']))
    write_stamp(path.parent, stamp, write, group)


def stamp_for(policy, path):
    stamp = load_seal(path.parent)
    if stamp.get('stopped'):
        raise ValueError('ordinary_lease_stopped')
    if (stamp['version'] != VERSION or stamp['owner'] != policy.get('owner')
            or stamp['revision'] != policy.get('access_issued_at') or stamp['digest'] != digest(policy)):
        raise ValueError('ordinary_receipt_mismatch')
    validate(policy)
    return stamp


def save_guard(path, record):
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.clock-', delete=False) as f:
        tmp = Path(f.name)
        try:
            f.write(encoded(record))
            f.flush()
            os.fsync(f.fileno())
            os.replace(tmp, path)
            fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(fd)
            finally:
                os.close(fd)
        finally:
            tmp.unlink(missing_ok=True)


class LeaseClock:
    """Absolute deadlines from the panel, anchored to suspend-aware kernel uptime."""
    def __init__(self, path, *, wall=time.time, ticks=uptime, boot=None, synced=synchronized):
        self.path = path
        self.wall, self.ticks, self.synced = wall, ticks, synced
        self.boot = boot or boot_id()
        self.stamp = None
        self.anchor = None
        self.reason = None
        self.check_after = 0

    def attach(self, stamp):
        self.stamp, self.anchor, self.reason = stamp, None, None
        self.check_after = 0
        try:
            try:
                old = json.loads(self.path.read_bytes()) if self.path.exists() else None
                if old is not None and (not isinstance(old, dict) or not all(k in old for k in
                        ('owner', 'revision', 'boot', 'wall', 'ticks', 'blocked'))):
                    raise ValueError('invalid clock checkpoint')
            except (ValueError, TypeError):
                # Only a later authenticated delivery can repair a damaged local checkpoint.
                if stamp['boot'] != self.boot or stamp['revision'] <= self.path.stat().st_mtime_ns // 1000:
                    raise
                old = None
            if old and old['owner'] == stamp['owner']:
                if old['revision'] > stamp['revision'] or (old['revision'] == stamp['revision'] and old['blocked']):
                    self.reason = ('expired' if old['revision'] == stamp['revision'] and old['blocked'] == 'expired'
                                   else 'clock_or_generation_blocked')
                    return
                if old['revision'] == stamp['revision'] and old['boot'] == self.boot and self.boot != stamp['boot']:
                    self.anchor = (old['wall'], old['ticks'])
                    return
                if old['revision'] == stamp['revision'] and self.boot == stamp['boot']:
                    self.anchor = (stamp['wall'], stamp['ticks'])
                    return
            if stamp['boot'] == self.boot:
                self.set_anchor(stamp['wall'], stamp['ticks'])
        except (OSError, ValueError, TypeError, KeyError):
            self.reason = 'clock_checkpoint_unavailable'

    def persist(self, wall, ticks, blocked):
        save_guard(self.path, dict(owner=self.stamp['owner'], revision=self.stamp['revision'], boot=self.boot,
                                   wall=wall, ticks=ticks, blocked=blocked))

    def set_anchor(self, wall, ticks):
        self.persist(wall, ticks, False)
        self.anchor = wall, ticks

    def now(self, until):
        if self.reason or not self.stamp:
            return None
        ticks = self.ticks()
        try:
            if self.anchor is None:
                if ticks < self.check_after:
                    return None
                self.check_after = ticks + 5
                wall = self.wall()
                if not self.synced() or wall < self.stamp['wall']:
                    return None
                self.set_anchor(wall, ticks)
            wall, start = self.anchor
            effective = wall + ticks - start
            observed = self.wall()
            if ticks < start or not math.isfinite(effective) or not math.isfinite(observed) or abs(observed - effective) > CLOCK_STEP:
                self.reason = 'clock_discontinuity'
                self.persist(wall, start, True)
                return None
            effective = max(observed, effective)
            if effective >= until:
                self.reason = 'expired'
                self.persist(wall, start, 'expired')
                return None
            return effective
        except (OSError, ValueError, TypeError):
            self.reason = 'clock_checkpoint_unavailable'
            return None
