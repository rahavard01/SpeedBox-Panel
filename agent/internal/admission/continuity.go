package admission

import (
	"context"
	"errors"
	"github.com/cedar2025/xboard-node/internal/continuity"
	"os"
	"time"
)

var ErrRevoked = errors.New("account revoked by panel")
var ErrThrottled = errors.New("lease rate limited")

// Only the authenticated user list can enable local admission. Missing policy
// (old panels), missing credentials and unknown users never imply unlimited service.
type Identity struct {
	UUID  string
	Until int64 // zero is an explicit non-expiring subscription
}
type protection struct {
	users                map[int]Identity
	recovering, disabled bool
	revoked              map[int]bool
	cache                *continuity.Store
	epoch                uint64
}

func (m *Manager) Configure(store *continuity.Store, recovering bool) {
	m.cache = store
	m.recovering = recovering
	if store != nil {
		store.Remove("leases") // legacy one-use IP permits are no longer read
		var denied map[int]bool
		if err := store.Load("revocations", &denied, 0, false); err == nil {
			m.revoked = denied
		} else if !os.IsNotExist(err) && recovering {
			m.disabled = true
		}
	}
}
func (m *Manager) Disabled() bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.disabled
}
func (m *Manager) Recovering() bool {
	m.mu.Lock()
	defer m.mu.Unlock()
	return m.recovering
}
func (m *Manager) Recovered() {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.recovering = false
	m.disabled = false
	m.epoch++
	for _, e := range m.entries {
		if e.offline {
			e.renewed = time.Time{}
		}
	}
}
func (m *Manager) localDeadline(uid int, now time.Time) (time.Time, bool) {
	u, ok := m.users[uid]
	if !ok || u.UUID == "" || m.disabled || m.revoked[uid] || u.Until < 0 {
		return time.Time{}, false
	}
	if u.Until == 0 {
		return time.Unix(253402300799, 0), true
	}
	expiry := time.Unix(u.Until, 0)
	return expiry, now.Before(expiry)
}
func (m *Manager) localLocked(e *entry, now time.Time) bool {
	deadline, ok := m.localDeadline(e.uid, now)
	if !ok {
		return false
	}
	e.offline = true
	e.deadline = deadline
	return true
}
func transient(err error) bool {
	return !errors.Is(err, ErrThrottled) && (errors.Is(err, ErrTransientLease) || errors.Is(err, context.DeadlineExceeded))
}

// This transition requires an actual failed RPC. Queue pressure alone must
// never bypass the panel's IP limit.
func (m *Manager) outageLocked(now time.Time) {
	if m.recovering || m.disabled || len(m.users) == 0 {
		return
	}
	m.recovering = true
	m.epoch++
	for _, e := range m.entries {
		if !e.pending && !e.closed && now.Before(e.deadline) {
			m.localLocked(e, now)
		}
	}
}

type closing struct {
	e         *entry
	callbacks []func()
}

func (m *Manager) closeAll(list []closing) {
	for _, c := range list {
		m.closeEntry(c.e, c.callbacks)
	}
}

// An authoritative removal or key rotation applies to existing sessions too.
func (m *Manager) SetUsers(users map[int]Identity) {
	m.mu.Lock()
	old := m.users
	m.users = users
	var list []closing
	now := time.Now()
	for _, e := range m.entries {
		previous, known := old[e.uid]
		current, exists := users[e.uid]
		if known && (!exists || current.UUID != previous.UUID) || e.offline && !m.localLocked(e, now) {
			list = append(list, closing{e, m.removeLocked(e)})
		}
	}
	m.mu.Unlock()
	m.closeAll(list)
}

// Clear negative decisions only after a complete fresh user snapshot.
func (m *Manager) ConfirmUsers() {
	m.mu.Lock()
	defer m.mu.Unlock()
	// The replacement snapshot is durable before a denial is forgotten.
	if m.cache != nil {
		m.cache.Remove("revocations")
	}
	m.revoked = nil
}

// Preserve explicit denials even if the next contact fails before the next
// user-list pull. A device-limit refusal is not an account revocation.
func (m *Manager) Deny(uid int) {
	m.mu.Lock()
	if uid == 0 {
		m.disabled = true
		m.recovering = true
		if m.cache != nil {
			m.cache.Remove("node")
		}
	} else {
		if m.revoked == nil {
			m.revoked = make(map[int]bool)
		}
		if !m.revoked[uid] {
			m.revoked[uid] = true
			if m.cache != nil && m.cache.Save("revocations", m.revoked) != nil {
				m.cache.Remove("node")
			}
		}
	}
	var list []closing
	for _, e := range m.entries {
		if uid == 0 || e.uid == uid {
			list = append(list, closing{e, m.removeLocked(e)})
		}
	}
	m.mu.Unlock()
	m.closeAll(list)
}
