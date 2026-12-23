package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rsa"
	"testing"

	"github.com/go-acme/lego/v4/certcrypto"
)

func TestACMEConfigGeneratesFreshCertificateKey(t *testing.T) {
	config, err := acmeConfig(&account{}, "")
	if err != nil {
		t.Fatal(err)
	}
	key, err := certcrypto.GeneratePrivateKey(config.Certificate.KeyType)
	if err != nil {
		t.Fatalf("generate certificate key: %v", err)
	}
	ec, ok := key.(*ecdsa.PrivateKey)
	if !ok || ec.Curve != elliptic.P256() {
		t.Fatalf("expected an ECDSA P-256 certificate key, got %T", key)
	}
}

func TestACMEConfigGeneratesRSAKeyForIKEv2(t *testing.T) {
	config, err := acmeConfig(&account{}, "rsa2048")
	if err != nil {
		t.Fatal(err)
	}
	key, err := certcrypto.GeneratePrivateKey(config.Certificate.KeyType)
	if err != nil {
		t.Fatalf("generate certificate key: %v", err)
	}
	if rsaKey, ok := key.(*rsa.PrivateKey); !ok || rsaKey.N.BitLen() != 2048 {
		t.Fatal("expected an RSA-2048 certificate key")
	}
}
