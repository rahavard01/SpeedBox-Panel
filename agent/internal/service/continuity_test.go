package service

import (
	"context"
	"fmt"
	"github.com/cedar2025/xboard-node/internal/admission"
	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/continuity"
	"github.com/cedar2025/xboard-node/internal/controlplane"
	"github.com/cedar2025/xboard-node/internal/model"
	"github.com/cedar2025/xboard-node/internal/tracker"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
	"time"
)

type rejoinSource struct {
	syncSource
	authErr error
}

func (f *rejoinSource) Initial(context.Context, func() map[string]interface{}, chan<- controlplane.Event, chan<- controlplane.StatusChange) (controlplane.Bootstrap, error) {
	return controlplane.Bootstrap{}, continuity.ErrTemporary
}
func (f *rejoinSource) ResumeAdmission() error { return f.authErr }
func (f *rejoinSource) ConnectionLease(context.Context, string, int, string, string) (bool, int, error) {
	return true, 60, nil
}

type rejoinKernel struct {
	*fakeKernel
	acquire admission.AcquireFunc
}

func (k *rejoinKernel) SetConnectionAdmission(a admission.AcquireFunc) { k.acquire = a }
func (k *rejoinKernel) RawUsage(int) (int64, bool)                     { return 0, true }

func TestRestrictedStartupAndFreshSnapshot(t *testing.T) {
	ctx := context.Background()
	k := &rejoinKernel{fakeKernel: &fakeKernel{}}
	s := newTestService(k.fakeKernel)
	s.tracker = tracker.New()
	s.kernel = k
	s.sink = noReports{}
	s.cfg = &config.Config{Kernel: config.KernelConfig{Type: "xray"}}
	c := &model.NodeSpec{Protocol: "vless", ServerPort: 443}
	end := time.Now().Add(48 * time.Hour).Unix()
	unlimited := int64(0)
	expired := time.Now().Unix() - 1
	users := []model.UserSpec{{ID: 1, UUID: "one", OfflineUntil: &end, SpeedLimit: 8}, {ID: 2, UUID: "two", OfflineUntil: &unlimited}}
	source := &rejoinSource{syncSource: syncSource{snapshot: controlplane.Snapshot{Config: c, Users: users}}}
	s.source = source
	s.cache = continuity.New(t.TempDir(), "https://panel", "token", 1, 7)
	if err := s.cache.Save("node", cachedState{"xray", "", c, append(users, model.UserSpec{ID: 3, UUID: "expired", OfflineUntil: &expired}, model.UserSpec{ID: 4, UUID: "old"})}); err != nil {
		t.Fatal(err)
	}
	if err := s.initialSetup(ctx); err != nil {
		t.Fatal(err)
	}
	if !s.recovering || len(s.lastUsers) != 2 || s.lastUsers[0].SpeedLimit != 8 || !k.running {
		t.Fatal("unauthorized bootstrap")
	}
	if _, err := k.acquire(1, "192.0.2.5"); err != nil {
		t.Fatal(err)
	}
	if _, err := k.acquire(2, "192.0.2.99"); err != nil {
		t.Fatal(err)
	}
	if _, err := k.acquire(3, "192.0.2.5"); err == nil {
		t.Fatal("unconfirmed user")
	}
	source.authErr = continuity.ErrTemporary
	if _, err := s.recoverPanel(ctx); err == nil || !s.recovering {
		t.Fatal("unverified recovery")
	}
	source.authErr = nil
	if _, err := s.recoverPanel(ctx); err != nil || s.recovering || len(s.lastUsers) != 2 {
		t.Fatal("failed fresh sync", err)
	}
	s.saveState()
	var saved cachedState
	if s.cache.Load("node", &saved, time.Hour, false) != nil || len(saved.Users) != 2 || s.savedHash == "" {
		t.Fatal("stale applied users")
	}
	if _, err := k.acquire(2, "192.0.2.5"); err != nil {
		t.Fatal(err)
	}
	if _, err := s.fallback(continuity.ErrDenied); err == nil {
		t.Fatal("explicit denial cannot fall back")
	}
}

func TestHTTPOutageRestartAndAutomaticRecovery(t *testing.T) {
	ctx := context.Background()
	var status atomic.Int64
	var returned atomic.Bool
	ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if status.Load() != 0 {
			w.WriteHeader(int(status.Load()))
			return
		}
		switch r.URL.Path {
		case "/api/v2/server/handshake":
			fmt.Fprint(w, `{"connection_limits":{"enabled":true,"renew_batch":{"version":1,"max_items":64}},"offline_policy_version":1,"traffic_receipt":1}`)
		case "/api/v2/server/config":
			fmt.Fprint(w, `{"protocol":"vless","server_port":443,"network":"tcp"}`)
		case "/api/v2/server/user":
			if returned.Load() {
				fmt.Fprint(w, `{"users":[{"id":1,"uuid":"u1","offline_until":0,"speed_limit":8}]}`)
			} else {
				fmt.Fprint(w, `{"users":[{"id":1,"uuid":"u1","offline_until":0,"speed_limit":8},{"id":2,"uuid":"u2","offline_until":0}]}`)
			}
		case "/api/v2/server/connections/lease":
			fmt.Fprint(w, `{"allowed":true,"ttl":60}`)
		default:
			http.NotFound(w, r)
		}
	}))
	defer ts.Close()
	root := t.TempDir()
	boot := func() (*Service, *rejoinKernel) {
		cfg := &config.Config{Kernel: config.KernelConfig{Type: "xray"}, Panel: config.PanelConfig{URL: ts.URL, Token: "secret", MachineID: 4, NodeID: 5}}
		k := &rejoinKernel{fakeKernel: &fakeKernel{}}
		s := newTestService(k.fakeKernel)
		s.cfg = cfg
		s.kernel = k
		s.tracker = tracker.New()
		s.sink = noReports{}
		s.pullResults = make(chan pullResult, 1)
		s.source = controlplane.NewPanelControlPlane(cfg.Panel, cfg.WS, cfg.Kernel)
		s.cache = continuity.New(root, ts.URL, "secret", 4, 5)
		if err := s.initialSetup(ctx); err != nil {
			t.Fatal(err)
		}
		s.saveState()
		return s, k
	}
	s, k := boot()
	status.Store(503)
	if _, err := k.acquire(1, "192.0.2.1"); err != nil || !s.needsRecovery() {
		t.Fatal("no live fallback", err)
	}
	for i := 0; i < 2; i++ {
		k.Stop()
		s, k = boot()
		if _, err := k.acquire(1, "192.0.2.9"); err != nil {
			t.Fatal(err)
		}
		if _, err := k.acquire(2, "192.0.2.11"); err != nil {
			t.Fatal(err)
		}
		if _, err := k.acquire(3, "192.0.2.12"); err == nil {
			t.Fatal("unknown accepted")
		}
	}
	valid, _ := k.acquire(1, "192.0.2.9")
	invalid, _ := k.acquire(2, "192.0.2.11")
	var closed int
	valid.Bind(func() { closed++ })
	invalid.Bind(func() { closed += 10 })
	returned.Store(true)
	status.Store(0)
	s.pullViaAPIAsync(ctx)
	select {
	case r := <-s.pullResults:
		s.applyPullResult(ctx, r)
	case <-time.After(2 * time.Second):
		t.Fatal("no recovery pull")
	}
	if s.needsRecovery() || closed != 10 || k.startCalls != 1 || len(s.lastUsers) != 1 {
		t.Fatal("bad reconciliation", closed, k.startCalls, len(s.lastUsers))
	}
	status.Store(503)
	_, k = boot()
	if _, err := k.acquire(2, "192.0.2.11"); err == nil {
		t.Fatal("revoked account came back")
	}
}
