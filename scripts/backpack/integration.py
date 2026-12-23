"""Small, checked integration overlay over an immutable upstream snapshot."""
from pathlib import Path
import shutil
import json

HERE = Path(__file__).resolve().parent


def replace(path, before, after, count=1):
    text = path.read_text()
    if text.count(before) != count:
        raise RuntimeError(f'Pinned source changed: {path.name}: {before[:70]!r}')
    path.write_text(text.replace(before, after))


def apply(source):
    source = Path(source)
    app = source / 'internal/app/app.go'
    for before, after in [('"/root/BackPack"', '"/opt/speedbox-backpack"'),
                          ('"/etc/backpack"', '"/etc/speedbox-backpack"'),
                          ('"backpack-"', '"speedbox-backpack-"'),
                          ('"/usr/local/bin/backpack"', '"/opt/speedbox-backpack/backpack"')]:
        replace(app, before, after)
    replace(source / 'internal/optimize/optimize.go', 'Apply(func(string) {}, reserve)',
            '// SpeedBox applies host-wide tuning only through its explicit maintenance action.')
    p = source / 'cmd/optimization.go'
    replace(p, 'optimize.EngineStartupTuning()', '[][2]string{}')
    replace(p, '"github.com/backpack/backpack/internal/optimize"',
            '_ "github.com/backpack/backpack/internal/optimize"')

    # Keep upstream defaults for ordinary tunnels. Only the isolated SpeedBox
    # interface namespace may use a removed carrier for existing configurations
    # and the private swapped-direction adapter. No other config gains it.
    l3 = source / 'internal/tunnel/l3'
    for path in (HERE / 'compat/l3').glob('*.go'):
        shutil.copy2(path, l3 / ('speedbox_compat_' + path.name))
    replace(l3 / 'config.go', 'c.Carrier = strings.ToLower(strings.TrimSpace(c.Carrier))',
            'c.Carrier = strings.ToLower(strings.TrimSpace(c.Carrier))\n\tif c.Carrier == \"\" && speedboxIface.MatchString(c.Iface) { c.Carrier = CarrierUDP }')
    replace(l3 / 'config.go', 'SockBuf int', 'SockBuf int\n\tMultipath MultipathConfig')
    replace(l3 / 'config.go', 'if !knownCarrier(c.Carrier) {',
            'if !knownCarrier(c.Carrier) && !speedboxLegacyConfig(*c) {')
    replace(l3 / 'config.go', 'if c.Carrier == CarrierPck {',
            'if c.Carrier == CarrierPck && !speedboxLegacyConfig(*c) {')
    replace(l3 / 'config.go', 'SockBuf:        table.SockBuf,',
            'SockBuf:        table.SockBuf,\n\t\tMultipath: MultipathConfig{Paths: table.SpeedboxLegacyPaths},')
    legacy_paths = 'SpeedboxLegacyPaths is the number of paths for legacy SpeedBox UDP configurations.'
    replace(source / 'config/l3.go', 'type L3Config struct {',
            f'type L3Config struct {{\n\t// {legacy_paths}\n\tSpeedboxLegacyPaths int `toml:"paths"`\n')
    replace(source / 'docs/config-reference.md', '| `pck_conns` |',
            f'| `paths` | `int` | {legacy_paths} |\n| `pck_conns` |')
    replace(l3 / 'carrier.go', 'name := strings.ToLower(strings.TrimSpace(cfg.Carrier))',
            'if speedboxLegacyConfig(cfg) { return speedboxOpenLegacy(ctx, cfg) }\n\tname := strings.ToLower(strings.TrimSpace(cfg.Carrier))')
    replace(l3 / 'tunnel.go', 'if cfg.Carrier == CarrierPck {',
            'if cfg.Carrier == CarrierPck && !speedboxLegacyConfig(cfg) {')
    replace(l3 / 'tunnel_handshake.go', 'case CarrierPck, CarrierSNI, CarrierXdi:',
            'case CarrierPck, CarrierSNI, CarrierXdi, CarrierUDP, CarrierQuic:')
    replace(source / 'internal/manage/tunnelspec/directrender.go',
            'if s.Carrier == l3.CarrierPck {',
            'if s.Carrier == l3.CarrierPck && !strings.HasPrefix(s.Iface, "sbp") {', count=2)

    # Existing key-confirmation and private-carrier keepalive remain necessary.
    from l3_confirm import apply as confirm
    confirm(source)
    for name in ['l3_confirm_test.go', 'l3_keepalive.go', 'l3_keepalive_test.go',
                 'legacy.go', 'legacy_test.go']:
        shutil.copy2(HERE / name, l3 / ('speedbox_' + name))

    ct = source / 'internal/manage/conntest.go'
    replace(ct, 'connTestConnectWait = 60 * time.Second', 'connTestConnectWait = 30 * time.Second')
    replace(ct, 'return connTestConnectWait + 30*time.Second', 'return connTestConnectWait + 15*time.Second')
    replace(ct, 'Iface: fmt.Sprintf("bpt%d", i)', 'Iface: speedboxTestIface(id, i)')
    replace(ct, 'spec.Name, spec.Iface = name, fmt.Sprintf("bpt%d", i)',
            'spec.Name, spec.Iface = name, speedboxTestIface(link.ID, i)')
    replace(ct, 'block := ctFreeL3Block(i)',
            'block := ctFreeL3Block(i)\n\t\t\tif l3BlockOwner(block+"1") != "" { c.skip="private network already in use"; s.cases=append(s.cases,c); continue }')
    # Do not shorten the new sustained speed measurement or discard its fields.
    p = source / 'internal/manage/directwebapi.go'
    text = p.read_text(); start = text.index('func l3BlockOwner(addr string) string {')
    p.write_text(text[:start] + text[start:].replace('return ""', 'return speedboxKernelBlockOwner(addr)', 1))
    for src, dst in [('speedbox.go', 'speedbox.go'),
                     ('managed.go', 'internal/manage/speedbox_managed.go'),
                     ('managed_test.go', 'internal/manage/speedbox_managed_test.go'),
                     ('bridge.go', 'internal/manage/speedbox_bridge.go'),
                     ('bridge_test.go', 'internal/manage/speedbox_bridge_test.go')]:
        shutil.copy2(HERE / src, source / dst)
    replace(source / 'internal/helpers/helpers.go', '"/usr/local/lib/backpack/helpers"',
            '"/opt/speedbox-backpack/helpers"')
    replace(source / 'internal/helpers/helpers_test.go', '"/usr/local/lib/backpack/helpers/xray/',
            '"/opt/speedbox-backpack/helpers/xray/')

    # Existing SpeedBox configs retain the compatible engine. A coordinated
    # reconfiguration can opt both ends into the new engine using upstream's
    # authenticated encryption, with no automatic downgrade.
    peer = source / 'internal/utils/network/peerauth.go'
    replace(peer, '"path/filepath"', '"path/filepath"\n\t"regexp"')
    replace(peer, '// PeerPinPath is where', r"""var speedboxPeerName = regexp.MustCompile(`^\.sb-[a-f0-9]{32}\.peer$`)

// SpeedboxManagedPeer identifies a panel-owned tunnel or its companion.
func SpeedboxManagedPeer(pinPath string) bool {
    return speedboxPeerName.MatchString(filepath.Base(pinPath))
}

// PeerPinPath is where""")
    for role, endpoint, arguments in [
        ('server', 's', 'ctx, tr, nil'),
        ('client', 'c', 'ctx, tr, &core.Route{Endpoints: endpoints, Outbound: outbound}, nil'),
    ]:
        path = source / f'internal/{role}/{role}.go'
        if role == 'client':
            replace(path, '"context"', '"context"\n\n\t"github.com/backpack/backpack/internal/plain/core"')
        condition = f'if usesPlainEngine(tr, {endpoint}.config.Naive.Enabled() || {endpoint}.config.Xray.Enabled()) {{'
        replace(path, condition, condition + f"""
        if network.SpeedboxManagedPeer({endpoint}.config.PeerPinPath) {{
            if {endpoint}.config.Encrypted() && config.EncryptionAllowed(tr, {endpoint}.config.EncryptionMode()) {{
                return {endpoint}.startPlain({arguments})
            }}
""" + ('            return s.startEngine(ctx, tr, nil)' if role == 'server'
                    else '            return c.startEngine(ctx, tr, endpoints, outbound)') + """
        }""")

    # Keep the new engine's encrypted framing and require a fresh peer proof
    # before its control or data connection can pass traffic.
    core = source / 'internal/plain/core'
    shutil.copy2(HERE / 'plain_peer_auth.go', core / 'speedbox_peer_auth.go')
    shutil.copy2(HERE / 'plain_peer_auth_test.go', core / 'speedbox_peer_auth_test.go')
    layer = core / 'layer.go'
    replace(layer, 'type Layer struct {',
            'type Layer struct {\n\tpeerGuard *network.PeerGuard\n\tpeerLabel string')
    for starter, client in [('Client', 'true'), ('Server', 'false')]:
        marker = f'func (l *Layer) {starter}(c net.Conn) (net.Conn, error) {{'
        before, body = layer.read_text().split(marker, 1)
        old = 'return l.wrapSplash(w), nil'
        start = body.index(old)
        new = f'''w = l.wrapSplash(w)
	if err := l.authenticateSpeedboxPeer(w, {client}); err != nil {{
		w.Close()
		return nil, err
	}}
	return w, nil'''
        layer.write_text(before + marker + body[:start] + new + body[start + len(old):])
    replace(core / 'wsconn.go', 'return &WSConn{Conn: c, box: box, splash: l.splash}, nil',
            '''wrapped := &WSConn{Conn: c, box: box, splash: l.splash}
	if err := l.authenticateSpeedboxPeer(WSStream(wrapped), client); err != nil {
		c.Close()
		return nil, err
	}
	return wrapped, nil''')
    for role, endpoint, cfg in [('server', 's', 'c'), ('client', 'c', 'cfg')]:
        path = source / f'internal/{role}/plain.go'
        line = next(line for line in path.read_text().splitlines() if 'layer := core.NewLayer(' in line)
        replace(path, line, line + f'''
	if network.SpeedboxManagedPeer({cfg}.PeerPinPath) {{
		layer.RequireSpeedboxPeerProof({endpoint}.guard, string(tr))
	}}''')
        replace(path, '"github.com/backpack/backpack/config"',
                '"github.com/backpack/backpack/config"\n\t"github.com/backpack/backpack/internal/utils/network"')

    # A legacy TCP server marks UDP in the target and uses its own datagram
    # framing. Reuse that engine's relay for these streams instead of trying
    # to read them using the plain engine's framing.
    plain_tcp_client = source / 'internal/plain/client/tcp.go'
    replace(plain_tcp_client, '"github.com/backpack/backpack/internal/plain/core"',
            '"github.com/backpack/backpack/internal/plain/core"\n\tlegacy "github.com/backpack/backpack/internal/client/transport"')
    replace(plain_tcp_client, 'port, resolvedAddr, err := core.ResolveRemoteAddr(remoteAddr)',
            """if transport == core.SG_TCP && legacy.ForwardTaggedUDP(g.ctx, c.config.DialTimeOut, tcpConn,
                remoteAddr, c.logger, g.usageMonitor, c.config.Sniffer) {
                return
            }
            port, resolvedAddr, err := core.ResolveRemoteAddr(remoteAddr)""")
    legacy_udp = source / 'internal/client/transport/udpforward.go'
    replace(legacy_udp, '// udpForwardContext pipes', """// ForwardTaggedUDP handles a UDP stream from the older TCP wire.
func ForwardTaggedUDP(ctx context.Context, timeout time.Duration, stream net.Conn, target string, logger *logrus.Logger, usage *web.Usage, sniffer bool) bool {
    return dialForwardedUDP(ctx, timeout, stream, target, logger, usage, sniffer)
}

// udpForwardContext pipes""")

    lock=json.loads((HERE/'upstream.json').read_text())
    helpers=json.loads((HERE/'helpers.json').read_text())
    generated='package manage\nconst speedboxUpstreamCommit='+json.dumps(lock['commit'])+'\n'
    generated+='var speedboxHelperVersions=map[string]string{'+','.join(json.dumps(k)+':'+json.dumps(v['version']) for k,v in sorted(helpers.items()))+'}\n'
    (source/'internal/manage/speedbox_version.go').write_text(generated)
