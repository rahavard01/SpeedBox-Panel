package core

import (
	"crypto/subtle"
	"errors"
	"net"
	"time"

	"github.com/backpack/backpack/internal/utils"
	"github.com/backpack/backpack/internal/utils/network"
)

var errSpeedboxPeerProof = errors.New("tunnel peer did not complete mutual authentication")

// RequireSpeedboxPeerProof adds the upstream peer proof inside the encrypted
// carrier. It is enabled on both ends when the panel selects the new engine.
func (l *Layer) RequireSpeedboxPeerProof(guard *network.PeerGuard, transport string) *Layer {
	if l != nil {
		l.peerGuard = guard
		l.peerLabel = "speedbox/plain/" + transport
	}
	return l
}

func (l *Layer) authenticateSpeedboxPeer(conn net.Conn, client bool) error {
	if l.peerGuard == nil {
		return nil
	}
	if err := conn.SetDeadline(time.Now().Add(layerHandshakeTimeout)); err != nil {
		return err
	}
	key := l.peerGuard.Key()
	var err error
	if client {
		err = proveSpeedboxServer(conn, key, l.peerLabel)
	} else {
		err = proveSpeedboxClient(conn, key, l.peerLabel)
	}
	if err != nil {
		return err
	}
	if err := conn.SetDeadline(time.Time{}); err != nil {
		return err
	}
	l.peerGuard.Proved()
	return nil
}

func proveSpeedboxServer(conn net.Conn, key network.PeerKey, label string) error {
	hello, err := key.NewPeerHello(label)
	if err != nil {
		return err
	}
	if err := utils.SendBinaryString(conn, hello.Encode()); err != nil {
		return err
	}
	message, err := utils.ReceiveBinaryString(conn)
	if err != nil {
		return err
	}
	reply, ok := network.DecodePeerReply(message)
	if !ok {
		return errSpeedboxPeerProof
	}
	session, ok := key.CheckReply(hello, reply, label)
	if !ok {
		return errSpeedboxPeerProof
	}
	if err := utils.SendBinaryString(conn, session.Confirm()); err != nil {
		return err
	}
	ack, err := utils.ReceiveBinaryString(conn)
	if err != nil {
		return err
	}
	if subtle.ConstantTimeCompare([]byte(ack), []byte(session.PoolTag())) != 1 {
		return errSpeedboxPeerProof
	}
	return nil
}

func proveSpeedboxClient(conn net.Conn, key network.PeerKey, label string) error {
	message, err := utils.ReceiveBinaryString(conn)
	if err != nil {
		return err
	}
	hello, ok := network.DecodePeerHello(message)
	if !ok || !key.VerifyHello(hello, label) {
		return errSpeedboxPeerProof
	}
	reply, session, err := key.Reply(hello, label)
	if err != nil {
		return err
	}
	if err := utils.SendBinaryString(conn, reply.Encode()); err != nil {
		return err
	}
	confirm, err := utils.ReceiveBinaryString(conn)
	if err != nil {
		return err
	}
	if !session.CheckConfirm(confirm) {
		return errSpeedboxPeerProof
	}
	return utils.SendBinaryString(conn, session.PoolTag())
}
