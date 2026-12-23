package tracker

import (
	"crypto/rand"
	"encoding/hex"
	"sort"
)

type TrafficBatch struct {
	overflow   bool
	CapturedAt int64      `json:"captured_at,omitempty"`
	Samples    [][3]int64 `json:"samples,omitempty"`
	ID         string     `json:"id"`
	UserID     int        `json:"user_id"`
	Generation uint64     `json:"generation"`
	Upload     int64      `json:"u"`
	Download   int64      `json:"d"`
}
type trafficKey struct {
	minute     int64
	userID     int
	generation uint64
}

// SetGenerations follows the last capture of old-generation counters.
func (t *Tracker) SetGenerations(g map[int]uint64) {
	t.mu.Lock()
	defer t.mu.Unlock()
	t.generations = g
}
func (t *Tracker) accumulateBatch(uid int, up, down, at int64) {
	key := trafficKey{at / 60, uid, t.generations[uid]}
	// Only reached after prolonged storage failure. Keep totals per account
	// and generation instead of allocating another bucket every minute.
	if len(t.pendingBatches) >= 8192 {
		key.minute = -1
	}
	batch := t.pendingBatches[key]
	if batch == nil {
		batch = &TrafficBatch{UserID: uid, Generation: key.generation, overflow: key.minute < 0}
		t.pendingBatches[key] = batch
	}
	// Compact per-second deltas let the panel cut a minute at the last reset,
	// even before this node has pulled the new subscription generation.
	if key.minute >= 0 && at > batch.CapturedAt && batch.CapturedAt != 0 {
		if len(batch.Samples) == 0 {
			batch.Samples = append(batch.Samples, [3]int64{batch.CapturedAt, batch.Upload, batch.Download})
		}
		batch.Samples = append(batch.Samples, [3]int64{at, up, down})
	} else if n := len(batch.Samples); n > 0 {
		batch.Samples[n-1][1] += up
		batch.Samples[n-1][2] += down
	}
	batch.CapturedAt = max(at, batch.CapturedAt)
	batch.Upload += up
	batch.Download += down
}

// Drain unsaved IDs before creating new ones under disk pressure.
func (t *Tracker) DrainCheckpoint() []TrafficBatch {
	if rows := t.TakeRetry(); len(rows) > 0 {
		return rows
	}
	_, rows := t.FlushVersionedTraffic()
	return rows
}

func (t *Tracker) TakeRetry() []TrafficBatch {
	t.mu.Lock()
	defer t.mu.Unlock()
	rows := t.restoredBatches
	n := min(len(rows), maxReplay)
	for n > 0 && n < len(rows) && rows[n-1].ID == rows[n].ID {
		n--
	}
	for _, r := range rows[:n] {
		total := t.pendingTraffic[r.UserID]
		rest := [2]int64{total[0] - r.Upload, total[1] - r.Download}
		if rest == [2]int64{} {
			delete(t.pendingTraffic, r.UserID)
		} else {
			t.pendingTraffic[r.UserID] = rest
		}
	}
	t.restoredBatches = rows[n:]
	return rows[:n:n]
}

func (t *Tracker) FlushVersionedTraffic() (map[int][2]int64, []TrafficBatch) {
	t.mu.Lock()
	defer t.mu.Unlock()
	traffic := t.pendingTraffic
	t.pendingTraffic = make(map[int][2]int64)
	batches := t.restoredBatches
	t.restoredBatches = nil
	// Keep each ID within one tariff minute, including during retries to
	// an older panel whose deduplication key is (ID, user, generation).
	pending := make([]*TrafficBatch, 0, len(t.pendingBatches))
	for _, b := range t.pendingBatches {
		pending = append(pending, b)
	}
	sort.Slice(pending, func(i, j int) bool { return pending[i].CapturedAt < pending[j].CapturedAt })
	var reportID string
	var minute int64
	var previousOverflow bool
	size := 0
	for _, batch := range pending {
		if size == 0 || size == packetRows || batch.CapturedAt/60 != minute || batch.overflow || previousOverflow {
			var id [16]byte
			rand.Read(id[:])
			reportID = hex.EncodeToString(id[:])
			minute = batch.CapturedAt / 60
			size = 0
		}
		previousOverflow = batch.overflow
		batch.ID = reportID
		batches = append(batches, *batch)
		size++
	}
	t.pendingBatches = make(map[trafficKey]*TrafficBatch)
	return traffic, batches
}

// Failed reports retain IDs and generations across a plan switch.
func (t *Tracker) RestoreVersionedTraffic(traffic map[int][2]int64, batches []TrafficBatch) {
	t.mu.Lock()
	defer t.mu.Unlock()
	for uid, d := range traffic {
		cur := t.pendingTraffic[uid]
		cur[0] += d[0]
		cur[1] += d[1]
		t.pendingTraffic[uid] = cur
	}
	t.restoredBatches = append(t.restoredBatches, batches...)
}
