#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
for arch in amd64 arm64; do
    CGO_ENABLED=0 GOOS=linux GOARCH="$arch" go build -mod=readonly -trimpath -buildvcs=false -ldflags="-s -w -buildid=" -o "$tmp/$arch" .
    gzip -n -9 -c "$tmp/$arch" > "$tmp/engine-linux-$arch.gz"
    (cd "$tmp" && sha256sum "$arch" "engine-linux-$arch.gz") >> "$tmp/engine.sha256"
done
mv "$tmp"/engine-*gz "$tmp/engine.sha256" ../
