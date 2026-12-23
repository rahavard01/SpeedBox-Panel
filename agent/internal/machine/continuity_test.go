package machine

import (
	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/continuity"
	"github.com/cedar2025/xboard-node/internal/panel"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestRosterOutageAndDenial(t *testing.T) {
	for _, status := range []int{503, 401, 403, 404, 200} {
		ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(status) }))
		store := continuity.New(t.TempDir(), ts.URL, "token", 1, 0)
		o := &Orchestrator{cache: store, client: panel.NewClient(config.PanelConfig{URL: ts.URL, Token: "token", MachineID: 1})}
		o.saveRoster(&panel.MachineNodesResponse{Nodes: []panel.MachineNode{{ID: 4}}})
		roster, err := o.initialRoster()
		ts.Close()
		if status == 503 {
			if err != nil || !o.offlineBoot || len(roster.Nodes) != 1 || roster.Nodes[0].ID != 4 {
				t.Fatal("roster missing", err)
			}
		} else if err == nil || o.offlineBoot {
			t.Fatal("cache on invalid response", status)
		}
	}
}
