// SpeedBox embeds the official Outline v1.9.2 service. Configuration changes
// replace credentials, never the TCP/UDP listeners. No client IP policy.
package main

import (
	"container/list"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"regexp"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"github.com/Jigsaw-Code/outline-sdk/transport"
	ss "github.com/Jigsaw-Code/outline-sdk/transport/shadowsocks"
	onet "github.com/Jigsaw-Code/outline-ss-server/net"
	"github.com/Jigsaw-Code/outline-ss-server/service"
	"github.com/Jigsaw-Code/outline-ss-server/service/metrics"
)

const version = "sb2"

type key struct{ ID, Cipher, Secret string }
type listener struct{ Type, Address string }
type config struct {
	Services []struct {
		Listeners []listener
		Keys      []key
	}
}
type counter struct {
	up, down atomic.Uint64
	last     atomic.Int64
}
type access struct {
	secret   string
	total    *counter
	sessions map[*session]struct{}
}
type view struct {
	keys   map[string]*access
	digest string
	tcp    service.StreamHandler
	udp    service.AssociationHandler
}
type server struct {
	dns                                                      dnsRouting
	mu                                                       sync.Mutex
	active                                                   atomic.Pointer[view]
	totals                                                   map[string]*counter
	address                                                  string
	replay                                                   service.ReplayCache
	dial                                                     transport.StreamDialer
	packets                                                  transport.PacketListener
	errors, connected, udpOut, udpIn                         atomic.Uint64
	httpsAttempts, httpsConnected, httpsReply, dnsOut, dnsIn atomic.Uint64
}

func newServer() *server {
	return &server{totals: map[string]*counter{}, replay: service.NewReplayCache(10000),
		dial:    service.MakeValidatingTCPStreamDialer(onet.RequirePublicIP, 0),
		packets: service.MakeTargetUDPListener(5*time.Minute, 0)}
}

var idPattern = regexp.MustCompile("^[A-Za-z0-9_-]{32,80}$")
var secretPattern = regexp.MustCompile("^[A-Za-z0-9_-]{32,80}$")

func (s *server) load(raw []byte) error {
	var c config
	if json.Unmarshal(raw, &c) != nil || len(c.Services) != 1 {
		return errors.New("invalid configuration")
	}
	conf := c.Services[0]
	if len(conf.Listeners) != 2 || conf.Listeners[0].Type != "tcp" || conf.Listeners[1].Type != "udp" || conf.Listeners[0].Address != conf.Listeners[1].Address {
		return errors.New("invalid listeners")
	}
	addr := conf.Listeners[0].Address
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.address != "" && s.address != addr {
		return errors.New("port change requires restart")
	}
	old := s.active.Load()
	v := &view{keys: map[string]*access{}, digest: fmt.Sprintf("%x", sha256.Sum256(raw))}
	if old != nil && old.digest == v.digest {
		return nil
	}
	pool := list.New()
	for _, k := range conf.Keys {
		if !idPattern.MatchString(k.ID) || !secretPattern.MatchString(k.Secret) || k.Cipher != "chacha20-ietf-poly1305" || v.keys[k.ID] != nil {
			return errors.New("invalid key list")
		}
		cipher, err := ss.NewEncryptionKey(k.Cipher, k.Secret)
		if err != nil {
			return errors.New("invalid cipher")
		}
		entry := service.MakeCipherEntry(k.ID, cipher, k.Secret)
		pool.PushBack(&entry)
		if old != nil && old.keys[k.ID] != nil && old.keys[k.ID].secret == k.Secret {
			v.keys[k.ID] = old.keys[k.ID]
			continue
		}
		total := s.totals[k.ID]
		if total == nil {
			total = &counter{}
		}
		v.keys[k.ID] = &access{k.Secret, total, make(map[*session]struct{})}
	}
	cl := service.NewCipherList()
	cl.Update(pool)
	v.tcp, v.udp = service.NewShadowsocksHandlers(service.WithCiphers(cl), service.WithReplayCache(&s.replay),
		service.WithStreamDialer(transport.FuncStreamDialer(s.connect)), service.WithPacketListener(s))
	for id, k := range v.keys {
		s.totals[id] = k.total
	}
	s.address = addr
	s.active.Store(v)
	if old != nil {
		for id, prior := range old.keys {
			if prior != v.keys[id] {
				for f := range prior.sessions {
					f.stop()
				}
			}
		}
	}
	return nil
}

// Session registration and key publication share a lock. A handshake that
// raced with revocation cannot register against a reissued credential.
type session struct {
	owner  *server
	view   *view
	access *access
	client net.Conn
	target io.Closer
	ctx    context.Context
	cancel context.CancelFunc
	before uint64
}
type ctxKey struct{}

func (s *server) begin(ctx context.Context, conn net.Conn) *session {
	f := &session{owner: s, view: s.active.Load(), client: conn}
	f.ctx, f.cancel = context.WithCancel(context.WithValue(ctx, ctxKey{}, f))
	return f
}
func (f *session) AddAuthentication(id string) {
	f.owner.mu.Lock()
	defer f.owner.mu.Unlock()
	k := f.view.keys[id]
	if k == nil || f.owner.active.Load().keys[id] != k || f.ctx.Err() != nil {
		f.stop()
		return
	}
	f.view = nil
	f.access = k
	k.sessions[f] = struct{}{}
	k.total.up.Add(f.before)
	k.total.last.Store(time.Now().Unix())
}
func (f *session) attach(c io.Closer) error {
	f.owner.mu.Lock()
	defer f.owner.mu.Unlock()
	if f.access == nil || f.ctx.Err() != nil {
		c.Close()
		return net.ErrClosed
	}
	f.target = c
	return nil
}
func (f *session) stop() {
	f.cancel()
	f.client.Close()
	if f.target != nil {
		f.target.Close()
	}
}
func (f *session) end() {
	f.owner.mu.Lock()
	if f.access != nil {
		delete(f.access.sessions, f)
	}
	f.stop()
	f.view = nil
	f.owner.mu.Unlock()
}
func (s *server) connect(ctx context.Context, addr string) (transport.StreamConn, error) {
	f := ctx.Value(ctxKey{}).(*session)
	if ctx.Err() != nil {
		return nil, net.ErrClosed
	}
	_, port, _ := net.SplitHostPort(addr)
	if port == "443" {
		s.httpsAttempts.Add(1)
	}
	dialCtx, cancel := context.WithTimeout(ctx, 12*time.Second)
	defer cancel()
	c, err := s.dial.DialStream(dialCtx, s.dns.tcp(addr))
	if err != nil {
		s.errors.Add(1)
		return nil, err
	}
	if err = f.attach(c); err != nil {
		return nil, err
	}
	s.connected.Add(1)
	if port == "443" {
		s.httpsConnected.Add(1)
		return &webConn{StreamConn: c, s: s}, nil
	}
	return c, nil
}
func (s *server) ListenPacket(ctx context.Context) (net.PacketConn, error) {
	f := ctx.Value(ctxKey{}).(*session)
	if ctx.Err() != nil {
		return nil, net.ErrClosed
	}
	pc, err := s.packets.ListenPacket(ctx)
	if err != nil {
		return nil, err
	}
	if err = f.attach(pc); err != nil {
		return nil, err
	}
	return &dnsConn{PacketConn: pc, s: s}, nil
}

// Aggregate only. No destination, source address or DNS payload is recorded.
type webConn struct {
	transport.StreamConn
	s       *server
	replied bool
}

func (c *webConn) Read(p []byte) (int, error) {
	n, e := c.StreamConn.Read(p)
	if n > 0 && !c.replied {
		c.s.httpsReply.Add(1)
		c.replied = true
	}
	return n, e
}

// Count wire bytes once while the connection is live. Socket lifetime does
// not advance last activity. In particular an idle UDP mapping is not usage.
type stream struct {
	transport.StreamConn
	f *session
}

func (c *stream) Read(p []byte) (int, error) {
	n, e := c.StreamConn.Read(p)
	if n > 0 {
		if a := c.f.access; a == nil {
			c.f.before += uint64(n)
		} else {
			a.total.up.Add(uint64(n))
			a.total.last.Store(time.Now().Unix())
		}
	}
	return n, e
}
func (c *stream) Write(p []byte) (int, error) {
	n, e := c.StreamConn.Write(p)
	if a := c.f.access; a != nil && n > 0 {
		a.total.down.Add(uint64(n))
		a.total.last.Store(time.Now().Unix())
	}
	return n, e
}

type tcpStats struct{ *session }

func (t tcpStats) AddProbe(string, string, int64)                       {}
func (t tcpStats) AddClose(string, metrics.ProxyMetrics, time.Duration) {}

type udpStats struct{ *session }

func (u udpStats) AddClose() {}
func (u udpStats) AddPacketFromClient(status string, n, _ int64) {
	if u.access != nil && n > 0 && status == "OK" {
		u.access.total.up.Add(uint64(n))
		u.access.total.last.Store(time.Now().Unix())
		u.owner.udpOut.Add(1)
	}
}
func (u udpStats) AddPacketFromTarget(status string, _, n int64) {
	if u.access != nil && n > 0 && status == "OK" {
		u.access.total.down.Add(uint64(n))
		u.access.total.last.Store(time.Now().Unix())
		u.owner.udpIn.Add(1)
	}
}
func (s *server) AddNATEntry()    {}
func (s *server) RemoveNATEntry() {}
func (s *server) handleTCP(ctx context.Context, c transport.StreamConn) {
	f := s.begin(ctx, c)
	defer f.end()
	f.view.tcp.HandleStream(f.ctx, &stream{c, f}, tcpStats{f})
}
func (s *server) handleUDP(ctx context.Context, c net.Conn) {
	f := s.begin(ctx, c)
	defer f.end()
	f.view.udp.HandleAssociation(f.ctx, c, udpStats{f})
}

type row struct {
	id       string
	up, down uint64
	last     int64
}

func (s *server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method != "GET" || r.URL.Path != "/metrics" {
		http.NotFound(w, r)
		return
	}
	s.mu.Lock()
	v := s.active.Load()
	rows := make([]row, 0, len(s.totals))
	for id, c := range s.totals {
		if last := c.last.Load(); last != 0 {
			rows = append(rows, row{id, c.up.Load(), c.down.Load(), last})
		}
	}
	s.mu.Unlock()
	w.Header().Set("Content-Type", "text/plain")
	fmt.Fprintf(w, "shadowsocks_keys %d\nspeedbox_outline_info{version=%q,digest=%q} 1\n", len(v.keys), version, v.digest)
	fmt.Fprintf(w, "speedbox_tcp_ok %d\nspeedbox_tcp_failed %d\nspeedbox_udp_sent %d\nspeedbox_udp_received %d\n", s.connected.Load(), s.errors.Load(), s.udpOut.Load(), s.udpIn.Load())
	fmt.Fprintf(w, "speedbox_https_attempts %d\nspeedbox_https_connected %d\nspeedbox_https_reply %d\nspeedbox_dns_sent %d\nspeedbox_dns_received %d\n", s.httpsAttempts.Load(), s.httpsConnected.Load(), s.httpsReply.Load(), s.dnsOut.Load(), s.dnsIn.Load())
	s.dns.metrics(w)
	for _, x := range rows {
		fmt.Fprintf(w, "shadowsocks_data_bytes{access_key=%q,dir=\"c>p\"} %d\nshadowsocks_data_bytes{access_key=%q,dir=\"c<p\"} %d\nspeedbox_activity{access_key=%q} %d\n", x.id, x.up, x.id, x.down, x.id, x.last)
	}
}
func main() {
	path := flag.String("config", "", "listener JSON")
	address := flag.String("metrics", "", "loopback metrics address")
	flag.Int("replay_history", 10000, "compatibility flag")
	check := flag.Bool("check", false, "validate configuration and exit")
	flag.Parse()
	s := newServer()
	reload := func() error {
		raw, e := os.ReadFile(*path)
		if e != nil {
			return e
		}
		return s.load(raw)
	}
	if err := reload(); err != nil {
		log.Fatal(err)
	}
	if *check {
		return
	}
	host, _, err := net.SplitHostPort(*address)
	if err != nil || !net.ParseIP(host).IsLoopback() {
		log.Fatal("loopback metrics required")
	}
	s.dns.refresh(probe)
	go s.dns.run()
	hup := make(chan os.Signal, 1)
	signal.Notify(hup, syscall.SIGHUP)
	a, err := net.ResolveTCPAddr("tcp", s.address)
	if err != nil {
		log.Fatal(err)
	}
	tcp, err := net.ListenTCP("tcp", a)
	if err != nil {
		log.Fatal(err)
	}
	udp, err := net.ListenUDP("udp", &net.UDPAddr{IP: a.IP, Port: a.Port})
	if err != nil {
		log.Fatal(err)
	}
	go func() { service.StreamServe(service.WrapStreamAcceptFunc(tcp.AcceptTCP), s.handleTCP); os.Exit(1) }()
	go func() { service.PacketServe(udp, s.handleUDP, s); os.Exit(1) }()
	api := http.Server{Addr: *address, Handler: s, ReadHeaderTimeout: 3 * time.Second, WriteTimeout: 5 * time.Second, IdleTimeout: 10 * time.Second}
	go func() { log.Fatal(api.ListenAndServe()) }()
	for range hup {
		if e := reload(); e != nil {
			log.Print("configuration rejected: ", e)
		}
	}
}
