package tracker

import (
	"bytes"
	"compress/gzip"
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

// Bound both disk use and the amount replayed per ordinary report tick.
// Each file contains complete immutable IDs. No deletion on transport failure.
const (
	packetRows = 1000
	maxReplay  = 3000
	maxFiles   = 32768
	maxBytes   = 512 << 20
)

type Journal struct {
	mu      sync.Mutex
	dir     string
	used    int64
	count   int
	indexed bool
	more    bool
}

func NewJournal(root, panel string, machine, node int) *Journal {
	key := sha256.Sum256([]byte(fmt.Sprintf("%s/%d/%d", strings.TrimRight(panel, "/"), machine, node)))
	return &Journal{dir: filepath.Join(root, fmt.Sprintf("%x", key[:16]))}
}

func (j *Journal) list() ([]os.DirEntry, error) {
	entries, err := os.ReadDir(j.dir)
	if os.IsNotExist(err) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	files := entries[:0]
	for _, e := range entries {
		if e.Type().IsRegular() && (strings.HasSuffix(e.Name(), ".json") || strings.HasSuffix(e.Name(), ".json.gz")) {
			files = append(files, e)
		}
	}
	return files, nil
}

func save(dir string, data []byte, packed bool) error {
	name := fmt.Sprintf("%020d-%x.json", time.Now().UnixNano(), sha256.Sum256(data))
	if packed {
		name += ".gz"
	}
	// A single writer per node, including the final shutdown sample.
	tmp := filepath.Join(dir, ".writing")
	f, err := os.OpenFile(tmp, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, 0600)
	if err != nil {
		return err
	}
	defer os.Remove(tmp)
	if _, err = f.Write(data); err == nil {
		err = f.Sync()
	}
	if closeErr := f.Close(); err == nil {
		err = closeErr
	}
	if err != nil {
		return err
	}
	if err = os.Rename(tmp, filepath.Join(dir, name)); err != nil {
		return err
	}
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}

// Store returns the exact unwritten suffix to keep in memory on disk pressure.
// Retrying a file after a directory-sync error is also safe: its IDs are unchanged.
func (j *Journal) Store(rows []TrafficBatch) ([]TrafficBatch, error) {
	if len(rows) == 0 {
		return nil, nil
	}
	j.mu.Lock()
	defer j.mu.Unlock()
	if err := os.MkdirAll(j.dir, 0700); err != nil {
		return rows, err
	}
	// Only scan existing files when opening a backlog. A day without a
	// panel must not turn every append into thousands of stat calls.
	if !j.indexed {
		files, err := j.list()
		if err != nil {
			return rows, err
		}
		var used int64
		for _, f := range files {
			info, err := f.Info()
			if err != nil {
				return rows, err
			}
			used += info.Size()
		}
		j.used, j.count, j.indexed = used, len(files), true
	}
	for len(rows) > 0 {
		n := min(packetRows, len(rows))
		for n > 0 && n < len(rows) && rows[n-1].ID == rows[n].ID {
			n--
		}
		if n == 0 {
			return rows, fmt.Errorf("oversized traffic ID")
		}
		data, err := json.Marshal(rows[:n])
		if err != nil {
			return rows, err
		}
		// Keep ordinary single-report operation unchanged. Only compress backlog.
		packed := j.count > 0 && len(data) > 1024
		if packed {
			var buf bytes.Buffer
			w, _ := gzip.NewWriterLevel(&buf, gzip.BestSpeed)
			if _, err = w.Write(data); err != nil {
				return rows, err
			}
			if err = w.Close(); err != nil {
				return rows, err
			}
			data = buf.Bytes()
		}
		if j.used+int64(len(data)) > maxBytes || j.count >= maxFiles {
			return rows, fmt.Errorf("traffic journal full")
		}
		if err := save(j.dir, data, packed); err != nil {
			j.indexed = false
			return rows, err
		}
		j.used += int64(len(data))
		j.count++
		rows = rows[n:]
	}
	return nil, nil
}

func (j *Journal) Next() ([]TrafficBatch, []string, error) {
	j.mu.Lock()
	defer j.mu.Unlock()
	files, err := j.list()
	if err != nil {
		return nil, nil, err
	}
	var rows []TrafficBatch
	var names []string
	var problem error
	for _, f := range files {
		if len(names) >= 16 || len(rows) >= maxReplay {
			break
		}
		name := filepath.Join(j.dir, f.Name())
		info, err := f.Info()
		if err != nil || info.Size() > 5<<20 {
			problem = fmt.Errorf("bad traffic file %s", f.Name())
			continue
		}
		data, err := os.ReadFile(name)
		var chunk []TrafficBatch
		if err == nil && !strings.HasSuffix(strings.TrimSuffix(name, ".gz"), fmt.Sprintf("-%x.json", sha256.Sum256(data))) {
			err = fmt.Errorf("checksum mismatch")
		}
		if err == nil && strings.HasSuffix(name, ".gz") {
			var r *gzip.Reader
			if r, err = gzip.NewReader(bytes.NewReader(data)); err == nil {
				data, err = io.ReadAll(io.LimitReader(r, (5<<20)+1))
				r.Close()
			}
		}
		if err != nil || len(data) > 5<<20 || json.Unmarshal(data, &chunk) != nil || len(chunk) == 0 || len(chunk) > packetRows {
			problem = fmt.Errorf("invalid traffic file %s retained", f.Name())
			continue
		}
		if len(rows)+len(chunk) > maxReplay {
			break
		}
		rows = append(rows, chunk...)
		names = append(names, name)
	}
	j.more = len(names) > 0 && len(names) < len(files) && problem == nil
	return rows, names, problem
}

func (j *Journal) Confirm(names []string) error {
	j.mu.Lock()
	defer j.mu.Unlock()
	for _, name := range names {
		if filepath.Dir(name) != j.dir {
			return fmt.Errorf("invalid receipt path")
		}
		info, statErr := os.Stat(name)
		if err := os.Remove(name); err != nil && !os.IsNotExist(err) {
			j.indexed = false
			return err
		}
		if statErr != nil {
			j.indexed = false
		} else if j.indexed {
			j.used -= info.Size()
			j.count--
		}
	}
	if j.count <= 1 {
		j.indexed = false
	}
	return nil
}

// Backlog is a hint for paced catch-up, never required to find or replay a file.
func (j *Journal) Backlog() bool {
	j.mu.Lock()
	defer j.mu.Unlock()
	return j.more || (j.indexed && j.count > 0)
}

func Totals(rows []TrafficBatch) map[int][2]int64 {
	out := make(map[int][2]int64)
	for _, r := range rows {
		t := out[r.UserID]
		out[r.UserID] = [2]int64{t[0] + r.Upload, t[1] + r.Download}
	}
	return out
}
