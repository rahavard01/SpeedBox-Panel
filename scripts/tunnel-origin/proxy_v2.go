package main

import (
	"context"
	"encoding/binary"
	"errors"
	"io"
	"net"
	"net/netip"
	"os"
	"path/filepath"
	"time"
)

const proxySignature = "\r\n\r\n\x00\r\nQUIT\n"
const proxyProbeLabel = "speedbox-private-proxy\x00"

type ProxyRoute struct {
	PublicPort int `json:"public_port"`
	TargetPort int `json:"target_port"`
}

type ProxyConfig struct {
	Routes    []ProxyRoute `json:"routes"`
	ProbePort int          `json:"probe_port"`
	Pending   string       `json:"pending_file"`
}

func (s *server) configureProxy() error {
	p := s.cfg.Proxy
	if !s.cfg.TCP || s.cfg.UDP || p == nil || !filepath.IsAbs(p.Pending) || len(p.Routes) < 1 || len(p.Routes) > 256 {
		return errors.New("invalid private PROXY configuration")
	}
	listen, err := netip.ParseAddrPort(s.cfg.Listen)
	if err != nil || listen.Addr() != netip.AddrFrom4([4]byte{127, 0, 0, 1}) ||
		int(listen.Port()) != p.ProbePort || p.ProbePort < 1024 {
		return errors.New("invalid private PROXY listener")
	}
	s.proxyPorts = make(map[int]int, len(p.Routes))
	for _, route := range p.Routes {
		if route.PublicPort < 1 || route.PublicPort > 65535 || route.PublicPort == p.ProbePort ||
			route.TargetPort < 1 || route.TargetPort > 65535 || route.TargetPort == p.ProbePort ||
			s.proxyPorts[route.PublicPort] != 0 {
			return errors.New("invalid private PROXY route")
		}
		s.proxyPorts[route.PublicPort] = route.TargetPort
		s.targets[route.TargetPort] = true
	}
	return nil
}

func readProxyV2(r io.Reader) (netip.Addr, int, error) {
	var header [16]byte
	if _, err := io.ReadFull(r, header[:]); err != nil {
		return netip.Addr{}, 0, err
	}
	size := 0
	switch header[13] {
	case 0x11:
		size = 4
	case 0x21:
		size = 16
	}
	length := int(binary.BigEndian.Uint16(header[14:]))
	if string(header[:12]) != proxySignature || header[12] != 0x21 || size == 0 ||
		length < 2*size+4 || length > 512 {
		return netip.Addr{}, 0, errors.New("invalid TCP PROXY header")
	}
	var addresses [512]byte
	if _, err := io.ReadFull(r, addresses[:length]); err != nil {
		return netip.Addr{}, 0, err
	}
	source, _ := netip.AddrFromSlice(addresses[:size])
	return source.Unmap(), int(binary.BigEndian.Uint16(addresses[2*size+2:])), nil
}

func (s *server) relayProxy(ctx context.Context, c net.Conn) {
	p := s.cfg.Proxy
	_ = c.SetReadDeadline(time.Now().Add(3 * time.Second))
	ip, port, err := readProxyV2(c)
	if err != nil {
		return
	}
	if port == p.ProbePort && ip.IsLoopback() {
		var nonce [32]byte
		_ = c.SetDeadline(time.Now().Add(3 * time.Second))
		if _, err := io.ReadFull(c, nonce[:]); err == nil {
			_, _ = c.Write(s.mac([]byte(proxyProbeLabel), nonce[:]))
		}
		return
	}
	target := s.proxyPorts[port]
	if target == 0 || ip.IsLoopback() || ip.IsUnspecified() || ip.IsMulticast() {
		return
	}
	if _, err := os.Stat(p.Pending); !os.IsNotExist(err) {
		return
	}
	_ = c.SetReadDeadline(time.Time{})
	backend, err := s.backendTCP(ctx, target, ip.String())
	if err != nil {
		return
	}
	defer backend.Close()
	// Header parsing does not read ahead. The lease stays open and watches
	// the same TCP socket while the raw sockets use the existing splice path.
	stop := context.AfterFunc(ctx, func() { c.Close(); backend.Close() })
	defer stop()
	pipe(c, backend.Conn)
}
