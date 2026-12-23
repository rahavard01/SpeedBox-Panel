package service

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/controlplane"
	"github.com/cedar2025/xboard-node/internal/tracker"
)

func TestCheckpointRestartAfterFailedAck(t *testing.T) {
	requests := make(chan []tracker.TrafficBatch, 3)
	panel := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var payload struct {
			Rows []tracker.TrafficBatch `json:"traffic_v2"`
		}
		if err := json.NewDecoder(r.Body).Decode(&payload); err != nil {
			t.Error(err)
		}
		requests <- payload.Rows
		if len(requests) == 1 {
			fmt.Fprint(w, "<html>maintenance</html>")
			return
		}
		fmt.Fprint(w, `{"data":true}`)
	}))
	defer panel.Close()
	root := t.TempDir()
	boot := func() *Service {
		s := newTestService(&fakeKernel{})
		cp := controlplane.NewPanelControlPlane(config.PanelConfig{URL: panel.URL, NodeID: 1}, config.WSConfig{}, config.KernelConfig{})
		s.source = cp
		s.sink = cp
		s.tracker = tracker.New()
		s.journal = tracker.NewJournal(root, panel.URL, 0, 1)
		return s
	}
	s := boot()
	s.tracker.Process(map[int][2]int64{1: {104, 203}}, nil, 0)
	s.pushReportSync()
	s = boot()
	s.tracker.Process(map[int][2]int64{1: {1, 2}}, nil, 0)
	s.pushReportSync()
	before, after := <-requests, <-requests
	if len(before) != 1 || len(after) != 2 || before[0].ID != after[0].ID || tracker.Totals(after)[1] != [2]int64{105, 205} {
		t.Fatal(before, after)
	}
	if got, _, err := boot().journal.Next(); err != nil || len(got) != 0 {
		t.Fatalf("confirmed rows survived %v %v", got, err)
	}
}
