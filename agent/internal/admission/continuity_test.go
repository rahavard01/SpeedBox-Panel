package admission

import (
	"context"
	"errors"
	"github.com/cedar2025/xboard-node/internal/continuity"
	"strconv"
	"sync/atomic"
	"testing"
	"testing/synctest"
	"time"
)

func TestDayLongOutageNoIPOrVolumeGate(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		var calls, closed atomic.Int64
		m := pressureTestManager(t, pressureCaller{fn: func(ctx context.Context, op string, uid int, ip, id string) (bool, int, error) {
			if calls.Add(1) == 1 {
				return true, 60, nil
			}
			return false, 0, ErrTransientLease
		}})
		m.SetUsers(map[int]Identity{1: {"one", 0}, 2: {"two", time.Now().Add(26 * time.Hour).Unix()}, 3: {"expired", time.Now().Unix() - 1}})
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()
		go m.Run(ctx)
		first, err := m.Acquire(1, "192.0.2.1")
		if err != nil {
			t.Fatal(err)
		}
		first.Bind(func() { closed.Add(1) })
		time.Sleep(12 * time.Second)
		synctest.Wait()
		if !m.Recovering() {
			t.Fatal("no local admission")
		}
		for _, ip := range []string{"192.0.2.2", "192.0.2.3", "2001:db8::2"} {
			ticket, err := m.Acquire(1, ip)
			if err != nil {
				t.Fatal(err)
			}
			ticket.Release()
		}
		fresh, err := m.Acquire(2, "192.0.2.9")
		if err != nil {
			t.Fatal(err)
		}
		fresh.Bind(func() { closed.Add(10) })
		for _, id := range []int{3, 4} {
			if _, err := m.Acquire(id, "192.0.2.5"); err == nil {
				t.Fatal("unknown or expired accepted")
			}
		}
		time.Sleep(25 * time.Hour)
		synctest.Wait()
		if closed.Load() != 0 || calls.Load() != 2 {
			t.Fatal("unexpected disconnect or repeated RPC", closed.Load(), calls.Load())
		}
		time.Sleep(2 * time.Hour)
		synctest.Wait()
		if closed.Load() != 10 {
			t.Fatal("local expiry did not close only the expired account", closed.Load())
		}
		m.SetUsers(map[int]Identity{1: {"rotated", 0}})
		if closed.Load() != 11 {
			t.Fatal("old key retained")
		}
	})
}

func TestFirstConnectOutageOnlyOnNetworkFailure(t *testing.T) {
	for _, cause := range []error{ErrTransientLease, ErrAdmissionBusy, errors.Join(ErrTransientLease, ErrThrottled), continuity.ErrDenied, errors.New("invalid response"), nil} {
		m := pressureTestManager(t, pressureCaller{fn: func(context.Context, string, int, string, string) (bool, int, error) { return false, 0, cause }})
		m.SetUsers(map[int]Identity{4: {"four", 0}})
		_, err := m.Acquire(4, "203.0.113.1")
		if (err == nil) != (cause == ErrTransientLease) {
			t.Fatal(cause, err)
		}
	}
}
func TestAccountDenialSurvivesRestart(t *testing.T) {
	store := continuity.New(t.TempDir(), "https://p", "secret", 1, 2)
	for i := 0; i < 3; i++ {
		m := pressureTestManager(t, &batchFixture{})
		m.Configure(store, true)
		m.SetUsers(map[int]Identity{1: {"one", 0}, 2: {"two", 0}})
		if i == 0 {
			m.Deny(1)
		}
		if _, err := m.Acquire(1, "192.0.2.3"); err == nil {
			t.Fatal("stale user allowed")
		}
		if _, err := m.Acquire(2, "192.0.2.4"); err != nil {
			t.Fatal(err)
		}
	}
}

type rejoinFixture struct {
	*batchFixture
	count atomic.Int64
}

func (f *rejoinFixture) ResumeConnectionLeases(ctx context.Context, items []Renewal) ([]RenewalResult, error) {
	f.count.Add(1)
	if len(items) > 32 {
		panic("recovery burst")
	}
	out := goodResults(items)
	for i := range out {
		if out[i].SourceIP == "192.0.2.2" {
			out[i].Allowed = false
			out[i].TTL = 0
		}
	}
	return out, nil
}
func TestRecoveryReadmitsAfterOldLeaseExpires(t *testing.T) {
	f := &rejoinFixture{batchFixture: &batchFixture{size: 64}}
	m := pressureTestManager(t, f)
	m.Configure(nil, true)
	m.SetUsers(map[int]Identity{1: {"one", 0}})
	var closed atomic.Int64
	for i := 1; i <= 65; i++ {
		ticket, err := m.Acquire(1, "192.0.2."+strconv.Itoa(i))
		if err != nil {
			t.Fatal(err)
		}
		ticket.Bind(func() { closed.Add(int64(i)) })
	}
	m.Recovered()
	for i := 0; i < 3; i++ {
		m.renewDue(time.Now())
		await(t, func() bool { return idle(m) })
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if len(m.entries) != 64 || closed.Load() != 2 || f.count.Load() != 3 {
		t.Fatal(len(m.entries), closed.Load(), f.count.Load())
	}
	for _, e := range m.entries {
		if e.offline || time.Until(e.deadline) > 55*time.Second {
			t.Fatal("unconfirmed session")
		}
	}
}
