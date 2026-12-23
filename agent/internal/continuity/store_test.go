package continuity

import (
	"bytes"
	"os"
	"path/filepath"
	"testing"
	"testing/synctest"
	"time"
)

func TestEncryptedScopedSingleUse(t *testing.T) {
	root := t.TempDir()
	s := New(root, "https://p", "key", 3, 7)
	if err := s.Save("leases", "user-secret"); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(s.dir, "leases")
	data, err := os.ReadFile(path)
	if err != nil || bytes.Contains(data, []byte("user-secret")) {
		t.Fatal("unprotected snapshot")
	}
	if stat, err := os.Stat(path); err != nil || stat.Mode().Perm() != 0600 {
		t.Fatal("permissions")
	}
	var v string
	for _, bad := range []*Store{New(root, "https://p", "new", 3, 7), New(root, "https://p", "key", 4, 7), New(root, "https://p", "key", 3, 8)} {
		if bad.Load("leases", &v, time.Hour, false) == nil {
			t.Fatal("scope bypass")
		}
	}
	if s.Load("leases", &v, -1, false) == nil {
		t.Fatal("expired")
	}
	if s.Load("leases", &v, time.Hour, true) != nil || v != "user-secret" || s.Load("leases", &v, time.Hour, true) == nil {
		t.Fatal("replay")
	}
	data[len(data)-1] ^= 1
	if os.WriteFile(path, data, 0600) != nil || s.Load("leases", &v, time.Hour, true) == nil {
		t.Fatal("tamper")
	}
}

func TestLocalPolicySurvivesMultiDayOutage(t *testing.T) {
	root := t.TempDir()
	synctest.Test(t, func(t *testing.T) {
		s := New(root, "https://p", "key", 9, 5)
		if err := s.Save("node", "policy"); err != nil {
			t.Fatal(err)
		}
		time.Sleep(72 * time.Hour)
		for range 3 {
			var state string
			reopened := New(root, "https://p", "key", 9, 5)
			if err := reopened.Load("node", &state, 0, false); err != nil || state != "policy" {
				t.Fatal(err)
			}
		}
	})
}
