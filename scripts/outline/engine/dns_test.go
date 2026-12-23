package main

import (
	"encoding/binary"
	dns "golang.org/x/net/dns/dnsmessage"
	"io"
	"net"
	"net/netip"
	"testing"
	"time"
)

func TestProbeWire(t *testing.T) {
	for _, network := range protocols {
		for _, code := range []dns.RCode{dns.RCodeSuccess, dns.RCodeRefused, dns.RCodeServerFailure} {
			t.Run(network+code.String(), func(t *testing.T) {
				answer := func(b []byte) []byte {
					var m dns.Message
					if m.Unpack(b) != nil {
						return nil
					}
					m.Response = true
					m.RCode = code
					if code == dns.RCodeSuccess {
						m.Answers = []dns.Resource{{Header: dns.ResourceHeader{Name: m.Questions[0].Name, Type: dns.TypeA, Class: dns.ClassINET}, Body: &dns.AResource{A: [4]byte{93, 184, 216, 34}}}}
					}
					out, _ := m.Pack()
					return out
				}
				var addr string
				if network == "udp" {
					l, e := net.ListenPacket("udp4", "127.0.0.1:0")
					check(t, e)
					defer l.Close()
					addr = l.LocalAddr().String()
					go func() {
						buf := make([]byte, 1500)
						n, a, e := l.ReadFrom(buf)
						if e == nil {
							l.WriteTo(answer(buf[:n]), a)
						}
					}()
				} else {
					l, e := net.Listen("tcp4", "127.0.0.1:0")
					check(t, e)
					defer l.Close()
					addr = l.Addr().String()
					go func() {
						c, e := l.Accept()
						if e != nil {
							return
						}
						defer c.Close()
						c.SetDeadline(time.Now().Add(time.Second))
						var h [2]byte
						if _, e = io.ReadFull(c, h[:]); e != nil {
							return
						}
						b := make([]byte, binary.BigEndian.Uint16(h[:]))
						if _, e = io.ReadFull(c, b); e != nil {
							return
						}
						out := answer(b)
						c.Write(append(binary.BigEndian.AppendUint16(nil, uint16(len(out))), out...))
					}()
				}
				if probe(network, addr, "example.com.") != (code == dns.RCodeSuccess) {
					t.Fatal("wrong probe status")
				}
			})
		}
	}
}
func TestFranceRecovery(t *testing.T) {
	s := newServer()
	d := &s.dns
	d.refresh(func(_, a, _ string) bool { return a == "1.1.1.1:53" })
	c := &dnsConn{s: s}
	var replies [][]byte
	to := func(i int) *net.UDPAddr { return net.UDPAddrFromAddrPort(netip.AddrPortFrom(resolvers[i], 53)) }
	for i := range resolvers {
		if d.tcp(to(i).String()) != "1.1.1.1:53" {
			t.Fatal("tcp", i)
		}
		b := make([]byte, 12)
		binary.BigEndian.PutUint16(b, 65535)
		if c.request(b, to(i)).String() != to(0).String() {
			t.Fatal("udp", i)
		}
		b[2] = 128
		replies = append(replies, b)
	}
	d.refresh(func(_, _, name string) bool { return name == "example.org." })
	for i := len(replies) - 1; i >= 0; i-- {
		b := replies[i]
		if c.response(b, to(0)).String() != to(i).String() || binary.BigEndian.Uint16(b) != 65535 {
			t.Fatal("wrong source or ID", i)
		}
		if d.tcp(to(i).String()) != to(i).String() || c.request(make([]byte, 12), to(i)).String() != to(i).String() {
			t.Fatal("recovery", i)
		}
	}
	if d.rerouted[udpDNS].Load() != 3 || d.rerouted[tcpDNS].Load() != 3 {
		t.Fatal("incorrect count")
	}
	d.refresh(func(network, a, _ string) bool { return network == "tcp" && a == "1.1.1.1:53" })
	if d.tcp("9.9.9.9:53") != "1.1.1.1:53" || d.route(udpDNS, resolvers[1]) != resolvers[1] {
		t.Fatal("crossed protocols")
	}
	for _, a := range []string{"9.9.9.9:443", "208.67.220.220:853", "8.8.8.8:53", "example.com:53", "[::1]:53"} {
		if d.tcp(a) != a {
			t.Fatal("out of scope", a)
		}
	}
	d.refresh(func(_, _, _ string) bool { return false })
	if d.tcp("9.9.9.9:53") != "9.9.9.9:53" {
		t.Fatal("all unavailable")
	}
}
