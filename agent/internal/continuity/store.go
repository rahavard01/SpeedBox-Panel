// Package continuity stores bounded outage state. The panel token never goes to disk here.
package continuity

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"
)

var ErrTemporary = errors.New("temporary panel failure")
var ErrDenied = errors.New("panel authorization denied")

func Temporary(err error) bool {
	var cert *tls.CertificateVerificationError
	if errors.As(err, &cert) || errors.Is(err, ErrDenied) {
		return false
	}
	var op *net.OpError
	var timeout net.Error
	var transport *url.Error
	return errors.Is(err, ErrTemporary) || errors.As(err, &op) || (errors.As(err, &transport) && (errors.Is(err, io.EOF) || errors.Is(err, io.ErrUnexpectedEOF))) || (errors.As(err, &timeout) && timeout.Timeout())
}

const Root = "/var/lib/speedbox-v2ray/continuity"

type Store struct {
	dir  string
	aead cipher.AEAD
}

func New(root, url, token string, machine, node int) *Store {
	if token == "" || url == "" || (machine <= 0 && node <= 0) {
		return nil
	}
	scope := sha256.Sum256(fmt.Appendf(nil, "v1/%s/%d/%d", strings.TrimRight(url, "/"), machine, node))
	key := sha256.Sum256(append(scope[:], token...))
	block, _ := aes.NewCipher(key[:])
	aead, _ := cipher.NewGCM(block)
	return &Store{filepath.Join(root, fmt.Sprintf("%x", scope)), aead}
}

type envelope struct {
	At   int64
	Data json.RawMessage
}

func (s *Store) Save(name string, v any) error {
	if s == nil {
		return os.ErrInvalid
	}
	data, err := json.Marshal(v)
	if err != nil {
		return err
	}
	raw, err := json.Marshal(envelope{time.Now().Unix(), data})
	if err != nil {
		return err
	}
	nonce := make([]byte, s.aead.NonceSize())
	if _, err = rand.Read(nonce); err != nil {
		return err
	}
	enc := s.aead.Seal(nonce, nonce, raw, []byte(name))
	if err = os.MkdirAll(s.dir, 0700); err != nil {
		return err
	}
	f, err := os.CreateTemp(s.dir, ".checkpoint-*")
	if err != nil {
		return err
	}
	defer os.Remove(f.Name())
	if _, err = f.Write(enc); err == nil {
		err = f.Sync()
	}
	if e := f.Close(); err == nil {
		err = e
	}
	if err != nil {
		return err
	}
	if err = os.Rename(f.Name(), filepath.Join(s.dir, name)); err != nil {
		return err
	}
	return s.flush()
}
func (s *Store) flush() error {
	d, err := os.Open(s.dir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}
func (s *Store) Remove(name string) error {
	if s == nil {
		return os.ErrInvalid
	}
	err := os.Remove(filepath.Join(s.dir, name))
	if os.IsNotExist(err) {
		return nil
	}
	if err != nil {
		return err
	}
	return s.flush()
}
func (s *Store) Load(name string, v any, maxAge time.Duration, consume bool) error {
	if s == nil {
		return os.ErrNotExist
	}
	path := filepath.Join(s.dir, name)
	if consume {
		// Atomically take ownership before exposing any permissions to the kernel.
		tmp, err := os.CreateTemp(s.dir, ".used-*")
		if err != nil {
			return err
		}
		tmp.Close()
		defer os.Remove(tmp.Name())
		if err = os.Rename(path, tmp.Name()); err != nil {
			return err
		}
		if err = s.flush(); err != nil {
			return err
		}
		path = tmp.Name()
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	n := s.aead.NonceSize()
	if len(b) < n {
		return os.ErrInvalid
	}
	raw, err := s.aead.Open(nil, b[:n], b[n:], []byte(name))
	if err != nil {
		return err
	}
	var env envelope
	if err = json.Unmarshal(raw, &env); err != nil {
		return err
	}
	if age := time.Since(time.Unix(env.At, 0)); age < 0 || (maxAge != 0 && age > maxAge) {
		return os.ErrInvalid
	}
	return json.Unmarshal(env.Data, v)
}
