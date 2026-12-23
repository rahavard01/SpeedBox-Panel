# SpeedBox Outline runtime sb2

The managed Linux listener uses the Outline Shadowsocks service and its existing
JSON listener/key format. The panel still issues the same device credentials.
Only the local supervisor and a loopback metrics endpoint are required while
serving. The endpoint includes per-key counters and must stay on loopback.

The first apply checks the candidate before restarting each old instance.
An existing legacy binary is kept for fallback. Later key changes use SIGHUP
and verify a SHA-256 digest of the loaded file, including for equal key counts.
A port change or an unconfirmed reload can still require a restart.

The activity window is 20 seconds from authentication or a data transfer.
An idle tunnel can appear offline. Its UDP association is not closed just to
update presence. Wire counters include Shadowsocks framing. The historical
process totals remain available after a key is removed so the host can sample
its final bytes. No IP admission policy or bandwidth shaping is added.

## Build and verify

From this directory with Go 1.26.11 on Linux and GNU gzip, run

    go test -race .
    bash build.sh
    (cd .. && sha256sum -c engine.sha256 --ignore-missing)
    gzip -dc ../engine-linux-amd64.gz | sha256sum
    gzip -dc ../engine-linux-arm64.gz | sha256sum

Check the last two digests against the amd64 and arm64 rows in the manifest.
Commit the manifest and both archives with the source. Use a new versioned
executable name, marker and reported version for any incompatible upgrade.
No compiler is needed on the managed server.

The integration tests use loopback targets only. The test TCP dialer and UDP
validator overrides are confined to main_test.go. The production dialer and
UDP handler retain the upstream public destination checks.

## Sources and changes

* third_party/up contains the service subset of OutlineFoundation/tunnel-server
  v1.9.2 (be0f6d744f43514c476f91d40ac0e0fdf5f39753).
  service/udp.go keeps the first decrypted buffer until its send completes,
  releases closed NAT entries and handles cancellation of a target socket.
* third_party/sdk contains OutlineFoundation/outline-sdk at faffebb12629.
* third_party/socks contains shadowsocks/go-shadowsocks2 v0.1.5.
* Local module manifests have been reduced to the imported packages.
  Each directory retains the upstream license. Go module dependency versions
  and hashes are pinned in go.mod and go.sum. See third_party/GO-LICENSE.

The speedbox_https counters count attempts, successful TCP connections and
connections with data received on port 443. They cannot verify TLS, browser
rendering or delivery to the device. The speedbox_dns counters cover UDP
port 53 only. No active probe, domain logging or traffic decryption is used
to collect these aggregate counts.

## Resolver availability

At startup and every five minutes per running instance, check example.com A
over UDP and TCP independently on the four Outline public DNS endpoints.
Retry a failed probe with example.org. Each probe has an 800 ms deadline.
If an entire transport has no healthy resolver, retry after 30 seconds and
leave destinations unchanged for that transport in the meantime.

Only port 53 traffic for those four addresses can be redirected. The first
healthy endpoint in client list order is preferred. An explicit query to
one of these addresses is indistinguishable from automatic client DNS.
The alternate operator sees the query and its filtering policy applies.
DoH, DoT, other resolvers and host DNS settings are unchanged. A successful
probe restores the original route for subsequent datagrams and new TCP
connections. No user query is used as a health check.

Loopback metrics speedbox_dns_healthy and speedbox_dns_rerouted expose
probe state and routing counts. No query names are logged.
