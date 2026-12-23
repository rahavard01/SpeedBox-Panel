package service

import (
	"context"
	"errors"
	"time"

	"github.com/cedar2025/xboard-node/internal/admission"
	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/continuity"
	"github.com/cedar2025/xboard-node/internal/controlplane"
	"github.com/cedar2025/xboard-node/internal/model"
	"github.com/cedar2025/xboard-node/internal/nlog"
	"github.com/cedar2025/xboard-node/internal/runtimecontrol"
)

type fallbackState struct {
	cache      *continuity.Store
	gate       *admission.Manager
	recovering bool
	savedHash  string
	savedAt    time.Time
}
type cachedState struct {
	Kernel   string
	NodeType string
	Config   *model.NodeSpec
	Users    []model.UserSpec
}

func nodeStore(c config.PanelConfig) *continuity.Store {
	return continuity.New(continuity.Root, c.URL, c.Token, c.MachineID, c.NodeID)
}
func CachedKernel(c config.PanelConfig) string {
	var state cachedState
	if nodeStore(c).Load("node", &state, 0, false) == nil && state.NodeType == c.NodeType {
		return state.Kernel
	}
	return ""
}
func ForgetNode(c config.PanelConfig) {
	store := nodeStore(c)
	store.Remove("leases")
	store.Remove("revocations")
	store.Remove("node")
}
func (s *Service) saveState() {
	if s.cache == nil || s.gate == nil || s.lastConfig == nil || s.gate.Disabled() || s.recovering && s.savedHash == "" {
		return
	}
	key := s.lastConfigHash + s.lastUserHash
	if key == s.savedHash && time.Since(s.savedAt) < time.Hour {
		return
	}
	if len(s.lastUsers) == 0 {
		s.cache.Remove("node")
	} else {
		if !s.kernel.IsRunning() || s.appliedState.Config == nil || computeConfigHash(s.appliedState.Config) != s.lastConfigHash || computeUserHash(s.appliedState.Users) != s.lastUserHash {
			return
		}
		if err := s.cache.Save("node", cachedState{s.cfg.Kernel.Type, s.cfg.Panel.NodeType, s.lastConfig, s.lastUsers}); err != nil {
			if s.savedHash != key {
				s.cache.Remove("node")
			}
			nlog.Core().Warn("cannot save offline node snapshot", "error", err)
			return
		}
	}
	if s.savedHash == "" && !s.needsRecovery() {
		s.gate.ConfirmUsers()
	}
	s.savedHash = key
	s.savedAt = time.Now()
}
func (s *Service) fallback(err error) (controlplane.Bootstrap, error) {
	var state cachedState
	if !continuity.Temporary(err) || s.cache.Load("node", &state, 0, false) != nil || state.Config == nil || state.Kernel != s.cfg.Kernel.Type || state.NodeType != s.cfg.Panel.NodeType {
		if errors.Is(err, continuity.ErrDenied) {
			s.cache.Remove("leases")
			s.cache.Remove("node")
		}
		return controlplane.Bootstrap{}, err
	}
	valid := state.Users[:0]
	for _, u := range state.Users {
		if u.ID > 0 && u.UUID != "" && u.OfflineUntil != nil && (*u.OfflineUntil == 0 || *u.OfflineUntil > time.Now().Unix()) {
			valid = append(valid, u)
		}
	}
	state.Users = valid
	s.recovering = true
	nlog.Core().Warn("panel unreachable; using locally authenticated subscriptions", "users", len(valid))
	return controlplane.Bootstrap{ConnectionAdmission: true, Config: state.Config, Users: state.Users}, nil
}
func (s *Service) setPrincipals(users []model.UserSpec) {
	if s.gate == nil {
		return
	}
	ids := make(map[int]admission.Identity, len(users))
	for _, u := range users {
		if u.UUID != "" && u.OfflineUntil != nil {
			ids[u.ID] = admission.Identity{UUID: u.UUID, Until: *u.OfflineUntil}
		}
	}
	s.gate.SetUsers(ids)
}
func (s *Service) needsRecovery() bool { return s.recovering || s.gate != nil && s.gate.Recovering() }
func (s *Service) authorizeRecovery() error {
	auth, ok := s.source.(interface{ ResumeAdmission() error })
	if !ok {
		return errors.New("panel admission unavailable")
	}
	return auth.ResumeAdmission()
}
func (s *Service) recoveryFailed(err error) {
	if errors.Is(err, continuity.ErrDenied) && s.gate != nil {
		s.gate.Deny(0)
	}
}
func (s *Service) recovered() {
	s.recovering = false
	s.savedHash = ""
	s.gate.Recovered()
	s.saveState()
	if s.cache == nil {
		s.gate.ConfirmUsers()
	}
	s.pushReportAsync()
}
func (s *Service) recoverPanel(ctx context.Context) (runtimecontrol.State, error) {
	s.recovering = true
	state, err := s.synchronize(ctx)
	if err != nil {
		s.recoveryFailed(err)
		return state, err
	}
	s.recovered()
	return state, nil
}
