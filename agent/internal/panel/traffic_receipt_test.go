package panel

import (
	"crypto/sha256"
	"fmt"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/cedar2025/xboard-node/internal/config"
	"github.com/cedar2025/xboard-node/internal/tracker"
)

func TestReportRequiresCommittedReceipt(t *testing.T) {
	id := "0123456789abcdef0123456789abcdef"
	valid := fmt.Sprintf(`{"data":true,"traffic_receipt":"%x"}`, sha256.Sum256([]byte(id)))
	for _, test := range []struct {
		code    int
		body    string
		version int
		ok      bool
	}{
		{200, "<html>maintenance</html>", 0, false}, {200, `{"data":false}`, 0, false}, {503, valid, 1, false},
		{200, `{"data":true}`, 0, true}, {200, `{"data":true}`, 1, false}, {200, `{"data":true,"traffic_receipt":"wrong"}`, 1, false}, {200, valid, 1, true},
	} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if r.URL.Path == "/api/v2/server/handshake" {
				fmt.Fprintf(w, `{"traffic_receipt":%d}`, test.version)
				return
			}
			w.WriteHeader(test.code)
			fmt.Fprint(w, test.body)
		}))
		c := NewClient(config.PanelConfig{URL: srv.URL, NodeID: 1})
		if _, err := c.Handshake(); err != nil {
			t.Fatal(err)
		}
		err := c.Report(nil, nil, nil, 0, [2]uint64{}, [2]uint64{}, [2]uint64{}, nil, []tracker.TrafficBatch{{ID: id, UserID: 1, Upload: 5}})
		srv.Close()
		if (err == nil) != test.ok {
			t.Fatalf("case %+v error %v", test, err)
		}
	}
}
