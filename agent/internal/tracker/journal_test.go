package tracker

import (
	"fmt"
	"os"
	"reflect"
	"strings"
	"testing"
)

func TestJournalReplayAfterRestart(t *testing.T) {
	root := t.TempDir()
	queue := func(node int) *Journal { return NewJournal(root, "https://panel.test/", 1, node) }
	tr := New()
	tr.SetGenerations(map[int]uint64{12: 2})
	tr.accumulateBatch(12, 100, 0, 121)
	tr.accumulateBatch(12, 2, 3, 132)
	tr.accumulateBatch(12, 4, 6, 132)
	tr.accumulateBatch(12, 1, 1, 180)
	rows := tr.DrainCheckpoint()
	if len(rows) != 2 || rows[0].ID == rows[1].ID || !reflect.DeepEqual(rows[0].Samples, [][3]int64{{121, 100, 0}, {132, 6, 9}}) {
		t.Fatalf("timing %v", rows)
	}
	if _, err := queue(1).Store(rows); err != nil {
		t.Fatal(err)
	}
	if got, _, _ := queue(2).Next(); len(got) > 0 {
		t.Fatal("node isolation")
	}
	for i := 0; i < 2; i++ {
		got, names, err := queue(1).Next()
		if err != nil || !reflect.DeepEqual(got, rows) {
			t.Fatal(got, err)
		}
		if i == 1 {
			if err = queue(1).Confirm(names); err != nil {
				t.Fatal(err)
			}
		}
	}
	if got, _, _ := queue(1).Next(); len(got) > 0 {
		t.Fatal("ack did not clear")
	}
}

func TestJournalSplitCorruptionAndCapacity(t *testing.T) {
	q := NewJournal(t.TempDir(), "https://panel.test", 0, 2)
	tr := New()
	for i := 1; i <= maxReplay+2; i++ {
		tr.accumulateBatch(i, 1, 0, 120)
	}
	rows := tr.DrainCheckpoint()
	if rest, err := q.Store(rows); err != nil || len(rest) > 0 {
		t.Fatal(err)
	}
	got, names, err := q.Next()
	if err != nil || len(got) != maxReplay || got[len(got)-1].ID == rows[maxReplay].ID {
		t.Fatal("partial id", err)
	}
	if err = os.WriteFile(names[0], []byte("[]"), 0600); err != nil {
		t.Fatal(err)
	}
	got, names, err = q.Next()
	if err == nil || len(got) != maxReplay+2-packetRows {
		t.Fatal("corrupt entry blocked intact rows")
	}
	if err = q.Confirm(names); err != nil {
		t.Fatal(err)
	}
	files, _ := q.list()
	if len(files) != 1 {
		t.Fatal("bad file must be retained")
	}
	if err = os.Truncate(q.dir+"/"+files[0].Name(), maxBytes); err != nil {
		t.Fatal(err)
	}
	if rest, e := q.Store(rows); e == nil || len(rest) != len(rows) {
		t.Fatal("disk limit")
	}
}

func TestJournalRetryIdentityAndFreshTraffic(t *testing.T) {
	tr := New()
	tr.Process(map[int][2]int64{1: {5, 4}}, nil, 0)
	rows := tr.DrainCheckpoint()
	tr.RestoreVersionedTraffic(Totals(rows), rows)
	tr.Process(map[int][2]int64{1: {8, 6}}, nil, 0)
	if got := tr.DrainCheckpoint(); !reflect.DeepEqual(got, rows) {
		t.Fatal("retry id changed")
	}
	if fresh := tr.DrainCheckpoint(); fresh[0].ID == rows[0].ID || Totals(fresh)[1] != [2]int64{3, 2} {
		t.Fatal(fresh)
	}
}

func BenchmarkTrafficJournal(b *testing.B) {
	for _, size := range []int{100, 1000} {
		b.Run(fmt.Sprint(size), func(b *testing.B) {
			q := NewJournal(b.TempDir(), "https://test", 1, 2)
			for i := 0; i < b.N; i++ {
				tr := New()
				for uid := 1; uid <= size; uid++ {
					for at := int64(121); at <= 141; at += 10 {
						tr.accumulateBatch(uid, 1024, 4096, at)
					}
				}
				rows := tr.DrainCheckpoint()
				if _, err := q.Store(rows); err != nil {
					b.Fatal(err)
				}
				got, names, err := q.Next()
				if err != nil || len(got) != size {
					b.Fatal(err)
				}
				if err = q.Confirm(names); err != nil {
					b.Fatal(err)
				}
			}
		})
	}
}

func TestLongOutagePackedBacklog(t *testing.T) {
	root := t.TempDir()
	queue := func() *Journal { return NewJournal(root, "https://test", 1, 1) }
	q := queue()
	var total int64
	for n := 0; n < 25; n++ {
		tr := New()
		for id := 1; id <= 300; id++ {
			tr.accumulateBatch(id, 100<<20, 200<<20, int64(n+1)*3600)
		}
		if rest, e := q.Store(tr.DrainCheckpoint()); e != nil || len(rest) != 0 {
			t.Fatal(e)
		}
	}
	files, _ := q.list()
	if len(files) != 25 || !strings.HasSuffix(files[1].Name(), ".json.gz") {
		t.Fatal("no compression")
	}
	q = queue()
	seen := map[string]bool{}
	for i := 0; i < 5; i++ {
		rows, names, err := q.Next()
		if err != nil || len(rows) > maxReplay {
			t.Fatal(len(rows), err)
		}
		if len(rows) == 0 {
			break
		}
		for _, r := range rows {
			if r.UserID == 1 {
				if seen[r.ID] {
					t.Fatal("duplicate")
				}
				seen[r.ID] = true
				total += r.Upload + r.Download
			}
		}
		if err = q.Confirm(names); err != nil {
			t.Fatal(err)
		}
	}
	if len(seen) != 25 || total != 25*(300<<20) {
		t.Fatal("incomplete history", total)
	}
}
