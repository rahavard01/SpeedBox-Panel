package singbox

import "testing"

func TestRawUsageDoesNotConsumeTraffic(t *testing.T) {
	ct := NewConnTracker(0)
	ct.SetUserMap(map[string]int{"one": 1})
	s := &SingBox{connTracker: ct}
	ct.users[1].upload.Add(210)
	ct.users[1].download.Add(80)
	if _, ok := s.RawUsage(2); ok {
		t.Fatal("missing user")
	}
	if n, ok := s.RawUsage(1); !ok || n != 290 {
		t.Fatal("counter", n)
	}
	data, _, _ := ct.GetUserTraffic()
	if data[1] != [2]int64{210, 80} {
		t.Fatal("lost accounting")
	}
}
