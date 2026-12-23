package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"github.com/Jigsaw-Code/outline-sdk/transport"
	ss "github.com/Jigsaw-Code/outline-sdk/transport/shadowsocks"
	"github.com/Jigsaw-Code/outline-ss-server/service"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func check(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}
func cfg(chars string) []byte {
	var keys []key
	for _, c := range chars {
		keys = append(keys, key{strings.Repeat(string(c), 32), "chacha20-ietf-poly1305", strings.Repeat(string(c), 48)})
	}
	b, _ := json.Marshal(map[string]any{"services": []any{map[string]any{"keys": keys, "listeners": []listener{{"tcp", "[::]:8388"}, {"udp", "[::]:8388"}}}}})
	return b
}
func cryptoKey(t *testing.T, c string) *ss.EncryptionKey {
	k, err := ss.NewEncryptionKey("chacha20-ietf-poly1305", strings.Repeat(c, 48))
	check(t, err)
	return k
}
func TestHTTPSAndRevocation(t *testing.T) {
	payload := bytes.Repeat([]byte("0123456789abcdef"), 8192)
	origin := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.Write(payload) }))
	defer origin.Close()
	roots := x509.NewCertPool()
	roots.AddCert(origin.Certificate())
	s := newServer()
	s.dial = transport.FuncStreamDialer(func(ctx context.Context, addr string) (transport.StreamConn, error) {
		if addr != "192.0.2.1:443" {
			return nil, fmt.Errorf("unexpected target %v", addr)
		}
		return (&transport.TCPEndpoint{Address: origin.Listener.Addr().String()}).ConnectStream(ctx)
	})
	check(t, s.load(cfg("ab")))
	l, e := net.ListenTCP("tcp4", &net.TCPAddr{IP: net.IPv4(127, 0, 0, 1)})
	check(t, e)
	defer l.Close()
	go service.StreamServe(service.WrapStreamAcceptFunc(l.AcceptTCP), s.handleTCP)
	dial := func(id string) *tls.Conn {
		d, e := ss.NewStreamDialer(&transport.TCPEndpoint{Address: l.Addr().String()}, cryptoKey(t, id))
		check(t, e)
		c, e := d.DialStream(context.Background(), "192.0.2.1:443")
		check(t, e)
		c.SetDeadline(time.Now().Add(5 * time.Second))
		tc := tls.Client(c, &tls.Config{RootCAs: roots, ServerName: "example.com"})
		check(t, tc.Handshake())
		return tc
	}
	get := func(c *tls.Conn) {
		_, e := io.WriteString(c, "GET / HTTP/1.1\r\nHost: example.com\r\n\r\n")
		check(t, e)
		r, e := http.ReadResponse(bufio.NewReader(c), nil)
		check(t, e)
		body, e := io.ReadAll(r.Body)
		r.Body.Close()
		check(t, e)
		if !bytes.Equal(body, payload) {
			t.Fatal("truncated response")
		}
	}
	a, b := dial("a"), dial("b")
	defer a.Close()
	defer b.Close()
	get(a)
	get(b)
	counter := s.totals[strings.Repeat("a", 32)]
	if counter.down.Load() < uint64(len(payload)) || counter.up.Load() == 0 {
		t.Fatal("missing live counters")
	}
	if s.load(cfg("aa")) == nil {
		t.Fatal("accepted duplicate ID")
	}
	get(b)
	check(t, s.load(cfg("ac")))
	b.SetReadDeadline(time.Now().Add(time.Second))
	_, e = b.Read(make([]byte, 1))
	if e == nil || isTimeout(e) {
		t.Fatalf("revoked client still active: %v", e)
	}
	get(a)
	if s.httpsReply.Load() != 2 || s.httpsConnected.Load() != 2 {
		t.Fatal("unexpected aggregate counts")
	}
	req := httptest.NewRequest(http.MethodGet, "/metrics", nil)
	w := httptest.NewRecorder()
	s.ServeHTTP(w, req)
	if strings.Contains(w.Body.String(), strings.Repeat("a", 48)) || strings.Contains(w.Body.String(), "192.0.2.1") {
		t.Fatal("sensitive information in metrics")
	}
}
func isTimeout(e error) bool { n, ok := e.(net.Error); return ok && n.Timeout() }
func TestUDP(t *testing.T) {
	origin, e := net.ListenPacket("udp4", "127.0.0.1:0")
	check(t, e)
	defer origin.Close()
	go func() {
		buf := make([]byte, 2048)
		for {
			n, a, e := origin.ReadFrom(buf)
			if e != nil {
				return
			}
			origin.WriteTo(buf[:n], a)
		}
	}()
	s := newServer()
	check(t, s.load(cfg("ab")))
	s.active.Load().udp.SetTargetIPValidator(func(ip net.IP) error {
		if ip.IsLoopback() {
			return nil
		}
		return fmt.Errorf("unexpected address")
	})
	l, e := net.ListenPacket("udp4", "127.0.0.1:0")
	check(t, e)
	defer l.Close()
	go service.PacketServe(l, s.handleUDP, s)
	dial := func(id string) net.PacketConn {
		d, e := ss.NewPacketListener(transport.UDPEndpoint{Address: l.LocalAddr().String()}, cryptoKey(t, id))
		check(t, e)
		c, e := d.ListenPacket(context.Background())
		check(t, e)
		return c
	}
	roundtrip := func(c net.PacketConn) {
		c.SetDeadline(time.Now().Add(2 * time.Second))
		data := bytes.Repeat([]byte("data"), 300)
		_, e := c.WriteTo(data, origin.LocalAddr())
		check(t, e)
		b := make([]byte, 2048)
		n, _, e := c.ReadFrom(b)
		check(t, e)
		if !bytes.Equal(data, b[:n]) {
			t.Fatal("wrong UDP packet")
		}
	}
	a, b := dial("a"), dial("b")
	defer a.Close()
	defer b.Close()
	roundtrip(a)
	roundtrip(b)
	check(t, s.load(cfg("a")))
	roundtrip(a)
	b.SetDeadline(time.Now().Add(150 * time.Millisecond))
	b.WriteTo([]byte("removed"), origin.LocalAddr())
	_, _, e = b.ReadFrom(make([]byte, 2048))
	if !isTimeout(e) {
		t.Fatal("revoked UDP still active", e)
	}
	if s.udpIn.Load() != 3 || s.udpOut.Load() != 3 {
		t.Fatal("unexpected datagram count")
	}
	check(t, s.load(cfg("")))
}
func TestStaleAuth(t *testing.T) {
	s := newServer()
	check(t, s.load(cfg("a")))
	a, b := net.Pipe()
	defer b.Close()
	f := s.begin(context.Background(), a)
	defer f.end()
	check(t, s.load(cfg("")))
	check(t, s.load(cfg("a")))
	f.AddAuthentication(strings.Repeat("a", 32))
	if f.ctx.Err() == nil || f.access != nil {
		t.Fatal("stale auth accepted")
	}
}
