package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"encoding/binary"
	"io"
	"net"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func proxyHeaderForTest(source string, port int) []byte {
	ip := netip.MustParseAddr(source)
	addr := ip.AsSlice()
	family := byte(0x21)
	if ip.Is4() {
		family = 0x11
	}
	header := append([]byte(proxySignature), 0x21, family, 0, byte(len(addr)*2+4))
	header = append(header, addr...)
	header = append(header, addr...)
	header = binary.BigEndian.AppendUint16(header, 56123)
	return binary.BigEndian.AppendUint16(header, uint16(port))
}

func TestProxyHeaderLeavesPayloadUnread(t *testing.T) {
	for _, want := range []string{"198.18.11.2", "2001:db8::2", "::ffff:198.18.11.2"} {
		r := bytes.NewReader(append(proxyHeaderForTest(want, 10010), []byte("data")...))
		ip, target, err := readProxyV2(r)
		if err != nil || ip != netip.MustParseAddr(want).Unmap() || target != 10010 {
			t.Fatalf("unexpected PROXY metadata: %v, %d, %v", ip, target, err)
		}
		left, _ := io.ReadAll(r)
		if string(left) != "data" {
			t.Fatal("PROXY parser read ahead into the application stream")
		}
	}
	invalid := proxyHeaderForTest("198.18.11.2", 10010)
	invalid[13] = 0x12
	if _, _, err := readProxyV2(bytes.NewReader(invalid)); err == nil {
		t.Fatal("accepted a UDP header on TCP")
	}
}

func TestProxyReceiverProbeGateAndBrokerLease(t *testing.T) {
	listen := func() net.Listener {
		ln, err := net.Listen("tcp4", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { ln.Close() })
		return ln
	}
	broker := newContractBroker(t)
	defer broker.close()
	backend, front := listen(), listen()
	probePort := front.Addr().(*net.TCPAddr).Port
	target := backend.Addr().(*net.TCPAddr).Port
	const public = 10010
	stage := filepath.Join(t.TempDir(), "pending")
	if err := os.WriteFile(stage, nil, 0600); err != nil {
		t.Fatal(err)
	}
	s, err := newServer(Config{Role: "proxy", Secret: strings.Repeat("ab", 32), TCP: true,
		Listen: front.Addr().String(), Proxy: &ProxyConfig{
			Pending: stage, ProbePort: probePort, Routes: []ProxyRoute{{public, target}},
		}})
	if err != nil {
		t.Fatal(err)
	}
	s.brokerDial = broker.dial
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go func() {
		for {
			c, err := front.Accept()
			if err != nil {
				return
			}
			go func() { defer c.Close(); s.relayProxy(ctx, c) }()
		}
	}()
	dial := func() *net.TCPConn {
		c, err := net.DialTimeout("tcp4", front.Addr().String(), time.Second)
		if err != nil {
			t.Fatal(err)
		}
		c.SetDeadline(time.Now().Add(3 * time.Second))
		t.Cleanup(func() { c.Close() })
		return c.(*net.TCPConn)
	}
	p := dial()
	nonce := bytes.Repeat([]byte{7}, 32)
	_, _ = p.Write(append(proxyHeaderForTest("127.0.0.1", probePort), nonce...))
	answer, err := io.ReadAll(p)
	if err != nil || !hmac.Equal(answer, s.mac([]byte(proxyProbeLabel), nonce)) {
		t.Fatalf("private probe did not authenticate while staged: %d bytes, %v", len(answer), err)
	}
	blocked := dial()
	_, _ = blocked.Write(proxyHeaderForTest("198.18.11.2", public))
	if b, _ := io.ReadAll(blocked); len(b) != 0 {
		t.Fatal("staged receiver forwarded user traffic")
	}
	if err := os.Remove(stage); err != nil {
		t.Fatal(err)
	}
	c := dial()
	_, _ = c.Write(append(proxyHeaderForTest("198.18.11.2", public), []byte("ping")...))
	_ = c.CloseWrite()
	_ = backend.(*net.TCPListener).SetDeadline(time.Now().Add(3 * time.Second))
	node, err := backend.Accept()
	if err != nil {
		t.Fatal(err)
	}
	defer node.Close()
	node.SetDeadline(time.Now().Add(3 * time.Second))
	sourcePort := uint16(node.RemoteAddr().(*net.TCPAddr).Port)
	if ip, err := broker.lookup(sourcePort, uint16(target)); err != nil || ip != "198.18.11.2" {
		t.Fatalf("node did not receive a registered source IP: %q %v", ip, err)
	}
	if data, err := io.ReadAll(node); err != nil || string(data) != "ping" {
		t.Fatalf("request or half-close lost: %q %v", data, err)
	}
	_, _ = node.Write([]byte("pong"))
	_ = node.(*net.TCPConn).CloseWrite()
	if data, err := io.ReadAll(c); err != nil || string(data) != "pong" {
		t.Fatalf("response lost: %q %v", data, err)
	}
	eventually(t, func() bool { _, err := broker.lookup(sourcePort, uint16(target)); return err != nil })
}
