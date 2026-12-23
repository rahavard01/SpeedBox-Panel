package main

import (
	"crypto/rand"
	"encoding/binary"
	"fmt"
	"io"
	"net"
	"net/netip"
	"sync"
	"sync/atomic"
	"time"

	dns "golang.org/x/net/dns/dnsmessage"
)

// Only the four plaintext resolvers used by the Outline client are candidates.
// Probe fixed public names, never real user queries.
var resolvers = [...]netip.Addr{
	netip.MustParseAddr("1.1.1.1"), netip.MustParseAddr("9.9.9.9"),
	netip.MustParseAddr("208.67.222.222"), netip.MustParseAddr("208.67.220.220"),
}

const udpDNS = 0
const tcpDNS = 1

var protocols = [2]string{"udp", "tcp"}

type dnsHealth [2][len(resolvers)]bool
type dnsRouting struct {
	current  atomic.Pointer[dnsHealth]
	rerouted [2]atomic.Uint64
}

func probe(network, addr, name string) bool {
	deadline := time.Now().Add(800 * time.Millisecond)
	c, err := net.DialTimeout(network, addr, time.Until(deadline))
	if err != nil {
		return false
	}
	defer c.Close()
	if c.SetDeadline(deadline) != nil {
		return false
	}
	var id [2]byte
	rand.Read(id[:])
	q := dns.Question{Name: dns.MustNewName(name), Type: dns.TypeA, Class: dns.ClassINET}
	req := dns.Message{Header: dns.Header{ID: binary.BigEndian.Uint16(id[:]), RecursionDesired: true}, Questions: []dns.Question{q}}
	data, err := req.Pack()
	if err != nil {
		return false
	}
	if network == "tcp" {
		data = append(binary.BigEndian.AppendUint16(nil, uint16(len(data))), data...)
	}
	if n, e := c.Write(data); e != nil || n != len(data) {
		return false
	}
	var buf [4096]byte
	var n int
	if network == "tcp" {
		if _, err = io.ReadFull(c, buf[:2]); err != nil {
			return false
		}
		n = int(binary.BigEndian.Uint16(buf[:2]))
		if n > len(buf) {
			return false
		}
		_, err = io.ReadFull(c, buf[:n])
	} else {
		n, err = c.Read(buf[:])
	}
	var res dns.Message
	if err != nil || res.Unpack(buf[:n]) != nil || res.ID != req.ID || !res.Response || res.Truncated || res.RCode != dns.RCodeSuccess || len(res.Questions) != 1 || res.Questions[0] != q {
		return false
	}
	for _, a := range res.Answers {
		if ip, ok := a.Body.(*dns.AResource); ok && a.Header.Name == q.Name && a.Header.Class == dns.ClassINET {
			v := netip.AddrFrom4(ip.A)
			if v.IsGlobalUnicast() && !v.IsPrivate() {
				return true
			}
		}
	}
	return false
}
func (d *dnsRouting) refresh(test func(string, string, string) bool) {
	var next dnsHealth
	var wg sync.WaitGroup
	for p, network := range protocols {
		for i, ip := range resolvers {
			wg.Go(func() {
				addr := netip.AddrPortFrom(ip, 53).String()
				next[p][i] = test(network, addr, "example.com.") || test(network, addr, "example.org.")
			})
		}
	}
	wg.Wait()
	d.current.Store(&next)
}
func (d *dnsRouting) run() {
	for {
		interval := 5 * time.Minute
		for _, h := range *d.current.Load() {
			if h == [len(resolvers)]bool{} {
				interval = 30 * time.Second
			}
		}
		time.Sleep(interval)
		d.refresh(probe)
	}
}
func (d *dnsRouting) route(p int, ip netip.Addr) netip.Addr {
	h := d.current.Load()
	if h == nil {
		return ip
	}
	for i, a := range resolvers {
		if a != ip {
			continue
		}
		if !h[p][i] {
			for j, ok := range h[p] {
				if ok {
					return resolvers[j]
				}
			}
		}
		break
	}
	return ip
}
func (d *dnsRouting) tcp(addr string) string {
	a, e := netip.ParseAddrPort(addr)
	if e != nil || a.Port() != 53 {
		return addr
	}
	ip := a.Addr().Unmap()
	if v := d.route(tcpDNS, ip); v != ip {
		d.rerouted[tcpDNS].Add(1)
		return netip.AddrPortFrom(v, 53).String()
	}
	return addr
}
func (d *dnsRouting) metrics(w io.Writer) {
	if h := d.current.Load(); h != nil {
		for p, name := range protocols {
			for i, ip := range resolvers {
				ok := 0
				if h[p][i] {
					ok = 1
				}
				fmt.Fprintf(w, "speedbox_dns_healthy{proto=%q,resolver=%q} %d\n", name, ip.String(), ok)
			}
			fmt.Fprintf(w, "speedbox_dns_rerouted{proto=%q} %d\n", name, d.rerouted[p].Load())
		}
	}
}

// An association may carry concurrent queries to different resolvers. Keep
// each original source and ID until its response, even across a health change.
type dnsKey struct {
	ip netip.Addr
	id uint16
}
type pendingDNS struct {
	source netip.Addr
	id     uint16
	until  time.Time
}
type dnsConn struct {
	net.PacketConn
	s       *server
	mu      sync.Mutex
	pending map[dnsKey]pendingDNS
}

func (c *dnsConn) request(b []byte, addr *net.UDPAddr) *net.UDPAddr {
	if len(b) < 12 || b[2]&0x80 != 0 {
		return addr
	}
	src := addr.AddrPort().Addr().Unmap()
	if src != resolvers[0] && src != resolvers[1] && src != resolvers[2] && src != resolvers[3] {
		return addr
	}
	dst := c.s.dns.route(udpDNS, src)
	id := binary.BigEndian.Uint16(b)
	key := dnsKey{dst, id}
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.pending == nil {
		c.pending = make(map[dnsKey]pendingDNS)
	}
	now := time.Now()
	if len(c.pending) >= 256 {
		for k, v := range c.pending {
			if !now.Before(v.until) {
				delete(c.pending, k)
			}
		}
		if len(c.pending) >= 256 {
			return nil
		}
	}
	for {
		if _, ok := c.pending[key]; !ok {
			break
		}
		key.id++
	}
	c.pending[key] = pendingDNS{src, id, now.Add(17 * time.Second)}
	binary.BigEndian.PutUint16(b, key.id)
	if dst != src {
		c.s.dns.rerouted[udpDNS].Add(1)
		return net.UDPAddrFromAddrPort(netip.AddrPortFrom(dst, 53))
	}
	return addr
}
func (c *dnsConn) response(b []byte, addr *net.UDPAddr) *net.UDPAddr {
	if len(b) < 12 || b[2]&0x80 == 0 {
		return addr
	}
	key := dnsKey{addr.AddrPort().Addr().Unmap(), binary.BigEndian.Uint16(b)}
	c.mu.Lock()
	pending, ok := c.pending[key]
	if ok {
		delete(c.pending, key)
	}
	c.mu.Unlock()
	if !ok || time.Now().After(pending.until) {
		return addr
	}
	binary.BigEndian.PutUint16(b, pending.id)
	if pending.source == key.ip {
		return addr
	}
	return net.UDPAddrFromAddrPort(netip.AddrPortFrom(pending.source, 53))
}
func (c *dnsConn) WriteTo(b []byte, a net.Addr) (int, error) {
	target, ok := a.(*net.UDPAddr)
	if !ok || target.Port != 53 {
		return c.PacketConn.WriteTo(b, a)
	}
	dest := c.request(b, target)
	if dest == nil {
		return 0, fmt.Errorf("too many outstanding DNS queries")
	}
	n, e := c.PacketConn.WriteTo(b, dest)
	if n > 0 {
		c.s.dnsOut.Add(1)
	}
	return n, e
}
func (c *dnsConn) ReadFrom(b []byte) (int, net.Addr, error) {
	n, a, e := c.PacketConn.ReadFrom(b)
	if target, ok := a.(*net.UDPAddr); ok && target.Port == 53 && n > 0 {
		c.s.dnsIn.Add(1)
		a = c.response(b[:n], target)
	}
	return n, a, e
}
