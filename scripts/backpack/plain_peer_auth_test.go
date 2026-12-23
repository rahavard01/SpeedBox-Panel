package core

import (
	"net"
	"path/filepath"
	"testing"

	"github.com/backpack/backpack/config"
	"github.com/backpack/backpack/internal/utils/network"
)

func TestSpeedboxMutualPeerProof(t *testing.T) {
	const token = "speedbox-peer-proof-fixture"
	for _, trial := range []struct {
		name        string
		serverLabel string
		require     bool
	}{
		{"both ends prove the same transport", "tcp", true},
		{"different transport proof is rejected", "tcpmux", true},
		{"encryption without a peer proof is rejected", "tcp", false},
	} {
		t.Run(trial.name, func(t *testing.T) {
			dir := t.TempDir()
			clientPin := filepath.Join(dir, "client")
			serverPin := filepath.Join(dir, "server")
			clientGuard := network.NewPeerGuard(token, "", clientPin)
			serverGuard := network.NewPeerGuard(token, "", serverPin)
			enc := config.EncryptionConfig{Encryption: config.EncStealth}
			client := NewLayer(enc, token).RequireSpeedboxPeerProof(clientGuard, "tcp")
			server := NewLayer(enc, token)
			if trial.require {
				server.RequireSpeedboxPeerProof(serverGuard, trial.serverLabel)
			}
			left, right := net.Pipe()
			defer left.Close()
			defer right.Close()
			serverDone := make(chan error, 1)
			go func() {
				conn, err := server.Server(right)
				if err == nil && !trial.require {
					conn.Close()
				}
				serverDone <- err
			}()
			_, clientErr := client.Client(left)
			serverErr := <-serverDone
			want := trial.require && trial.serverLabel == "tcp"
			if (clientErr == nil) != want || trial.require && (serverErr == nil) != want {
				t.Fatalf("client: %v, server: %v, authenticated: %t", clientErr, serverErr, want)
			}
			if network.NewPeerGuard(token, "", clientPin).Strict() != want ||
				network.NewPeerGuard(token, "", serverPin).Strict() != want {
				t.Fatal("only a completed proof should pin the peer across restarts")
			}
		})
	}
}
