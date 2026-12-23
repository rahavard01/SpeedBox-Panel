package admission

import (
	"context"
	"errors"
	"sort"
	"time"
)

const MaxRenewalBatch = 64

// ErrBatchUnsupported permits one-way fallback after an explicit unsupported
// response. Network errors must never amplify a batch into a request storm.
var ErrBatchUnsupported = errors.New("lease renewal batches unsupported")

type Renewal struct {
	UserID   int    `json:"user_id"`
	SourceIP string `json:"source_ip"`
	LeaseID  string `json:"lease_id"`
}

type RenewalResult struct {
	Renewal
	Revoked bool `json:"revoked,omitempty"`
	Allowed bool `json:"allowed"`
	TTL     int  `json:"ttl"`
}

type BatchCaller interface {
	LeaseBatchSize() int
	RenewConnectionLeases(context.Context, []Renewal) ([]RenewalResult, error)
}

// ValidateRenewalResults requires a complete bijection. An omitted, duplicated
// or foreign result is a protocol error, not an instruction to revoke users.
func ValidateRenewalResults(input []Renewal, results []RenewalResult) error {
	if len(input) == 0 || len(input) > MaxRenewalBatch || len(input) != len(results) {
		return errors.New("invalid renewal result count")
	}
	expected := make(map[Renewal]bool, len(input))
	for _, item := range input {
		if _, exists := expected[item]; exists {
			return errors.New("duplicate renewal request")
		}
		expected[item] = false
	}
	for _, item := range results {
		seen, exists := expected[item.Renewal]
		if !exists || seen {
			return errors.New("foreign or duplicate renewal result")
		}
		if item.Allowed && (item.TTL <= 5 || item.TTL > 60) {
			return errors.New("invalid renewal lifetime")
		}
		expected[item.Renewal] = true
	}
	return nil
}

type ResumeCaller interface {
	ResumeConnectionLeases(context.Context, []Renewal) ([]RenewalResult, error)
}

func (m *Manager) renewBatch(client BatchCaller, entries []*entry) {
	m.dispatchBatch(client, entries, false)
}
func (m *Manager) dispatchBatch(client BatchCaller, entries []*entry, resume bool) {
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	select {
	case m.batchSlots <- struct{}{}:
		defer func() { <-m.batchSlots }()
	case <-ctx.Done():
		for _, e := range entries {
			m.finishRenew(e, time.Now(), false, 0, ErrAdmissionBusy)
		}
		return
	}
	requests := make([]Renewal, len(entries))
	for i, e := range entries {
		requests[i] = Renewal{e.uid, e.ip, e.id}
	}
	// The guard is measured from request start, never response arrival.
	start := time.Now()
	var results []RenewalResult
	var err error
	if resume {
		if c, ok := client.(ResumeCaller); ok {
			results, err = c.ResumeConnectionLeases(ctx, requests)
		} else {
			err = ErrBatchUnsupported
		}
	} else {
		results, err = client.RenewConnectionLeases(ctx, requests)
	}
	m.pressure.observe(err)
	if errors.Is(err, ErrBatchUnsupported) {
		for _, e := range entries {
			if resume {
				go m.reacquire(e)
			} else {
				go m.renew(e)
			}
		}
		return
	}
	if err == nil {
		err = ValidateRenewalResults(requests, results)
	}
	if err != nil {
		for _, e := range entries {
			m.finishRenew(e, start, false, 0, err)
		}
		return
	}
	byIdentity := make(map[Renewal]RenewalResult, len(results))
	for _, result := range results {
		byIdentity[result.Renewal] = result
	}
	for _, e := range entries {
		result := byIdentity[Renewal{e.uid, e.ip, e.id}]
		var refusal error
		if result.Revoked && !result.Allowed {
			refusal = ErrRevoked
		}
		m.finishRenew(e, start, result.Allowed, result.TTL, refusal)
	}
}

func (m *Manager) renewDue(now time.Time) {
	m.mu.Lock()
	type closing struct {
		e         *entry
		callbacks []func()
	}
	var expired []closing
	var renew, resume []*entry
	for _, e := range m.entries {
		if e.pending {
			continue
		}
		if !now.Before(e.deadline) {
			expired = append(expired, closing{e, m.removeLocked(e)})
			continue
		}
		if !m.recovering && !e.renewing && now.Sub(e.renewed) >= 10*time.Second {
			if e.offline {
				resume = append(resume, e)
				continue
			}
			e.renewing = true
			e.renewed = now
			renew = append(renew, e)
		}
	}
	// Prefer older sessions when the device limit is restored. Admit one
	// bounded group per second, independently of ordinary renewal batches.
	size := 0
	batch, ok := m.client.(BatchCaller)
	if ok {
		size = min(batch.LeaseBatchSize(), 32)
	}
	if len(resume) > 0 {
		sort.Slice(resume, func(i, j int) bool { return resume[i].started.Before(resume[j].started) })
		resume = resume[:min(len(resume), max(size, 1))]
		for _, e := range resume {
			e.renewing = true
			e.renewed = now
		}
	}
	m.mu.Unlock()
	if len(resume) > 0 {
		if size > 1 {
			go m.dispatchBatch(batch, resume, true)
		} else {
			go m.reacquire(resume[0])
		}
	}
	for _, c := range expired {
		m.closeEntry(c.e, c.callbacks)
	}
	if client, ok := m.client.(BatchCaller); ok {
		size := client.LeaseBatchSize()
		if size > MaxRenewalBatch {
			size = MaxRenewalBatch
		}
		if size > 1 {
			for start := 0; start < len(renew); start += size {
				end := start + size
				if end > len(renew) {
					end = len(renew)
				}
				go m.renewBatch(client, renew[start:end])
			}
			return
		}
	}
	for _, e := range renew {
		go m.renew(e)
	}
}

// Old panels and installations with batching disabled share the normal RPC budget.
func (m *Manager) reacquire(e *entry) {
	if err := m.pressure.reserve(); err != nil {
		m.finishRenew(e, time.Now(), false, 0, err)
		return
	}
	probe := &entry{uid: e.uid, ip: e.ip, id: e.id, started: time.Now()}
	start, allowed, ttl, err := m.acquire(probe)
	m.finishRenew(e, start, allowed, ttl, err)
}
