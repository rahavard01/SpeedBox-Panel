#!/usr/bin/env bash
# Run from a checkout of the private Panel-SpeedBox test branch on a raw host.
set -euo pipefail

root="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
if [[ "$EUID" -eq 0 && "${1:-}" != --private-mounts ]]; then
  if [[ -n "${BACKPACK_LAB_RETRY:-}" ]]; then
    lab="$BACKPACK_LAB_RETRY"
    [[ "$lab" = /tmp/speedbox-backpack-lab.* && -O "$lab" && ! -L "$lab" && -d "$lab/source/BackPack" ]] || { echo "Invalid previous lab directory"; exit 1; }
  else
    lab="$(mktemp -d "${TMPDIR:-/tmp}/speedbox-backpack-lab.XXXXXX")"
  fi
  echo "Lab logs: $lab"
  exec unshare --mount --propagation private --fork -- bash "$0" --private-mounts "$lab"
fi
lab="${2:-$(mktemp -d "${TMPDIR:-/tmp}/speedbox-backpack-lab.XXXXXX")}"
if [[ -n "${BACKPACK_LAB_RETRY:-}" && "$EUID" -ne 0 ]]; then
  echo "Run the isolated retry as root."
  exit 1
fi
previous=075060040d834d7f668c578fd361879f8439fbc5
compatible=e2c8c8a1521f331d82e3104f791af86bb1470c25
export GOFLAGS=-buildvcs=false
case "$(uname -m)" in
  x86_64) arch=amd64 ;;
  aarch64|arm64) arch=arm64 ;;
  *) echo "Unsupported test architecture: $(uname -m)"; exit 1 ;;
esac
for tool in python3 git go gzip openssl ip unshare nc bc tc tcpdump iptables ping; do
  command -v "$tool" >/dev/null || { echo "Missing lab dependency: $tool"; exit 1; }
done
if [[ "$EUID" -eq 0 ]]; then
  # Root can create the network and mount namespaces itself. Avoid subordinate
  # UID/GID mapping when upstream's Go fixtures invoke unshare by name.
  export BACKPACK_LAB_REAL_UNSHARE="$(command -v unshare)"
  mkdir -p "$lab/bin"
  cat > "$lab/bin/unshare" <<'SH'
#!/usr/bin/env bash
args=()
while (($#)); do
  case "$1" in
    --map-auto|--map-root-user) shift ;;
    --) args+=("$@"); break ;;
    *) args+=("$1"); shift ;;
  esac
done
exec "$BACKPACK_LAB_REAL_UNSHARE" "${args[@]}"
SH
  chmod 700 "$lab/bin/unshare"
  export PATH="$lab/bin:$PATH"
fi
if ! unshare --map-auto --map-root-user --net --mount --fork -- ip link set lo up; then
  echo "Unable to create an isolated test network. Check the unshare error above."
  exit 1
fi
if [[ "$EUID" -eq 0 ]]; then
  # Sandbox the paths used by the bundled binary and managed helpers. The
  # bind mounts are private to the runner and disappear when the lab exits.
  for target in /etc/speedbox-backpack /opt/speedbox-backpack /run/backpack; do
    mkdir -p "$target" "$lab/private$target"
    mount --bind "$lab/private$target" "$target"
  done
fi

echo "Lab logs: $lab"
python3 "$root/scripts/verify-backpack.py"
if [[ -n "${BACKPACK_LAB_RETRY:-}" ]]; then
  gzip -dc "$root/backpack-dist/backpack-linux-$arch.gz" | cmp - "$lab/current"
  [[ -x "$lab/previous" && -x "$lab/compatible" ]]
else
  gzip -dc "$root/backpack-dist/backpack-linux-$arch.gz" > "$lab/current"
  git -C "$root" fetch --no-tags --depth=1 origin "$previous"
  git -C "$root" show "$previous:backpack-dist/backpack-linux-$arch.gz" | gzip -dc > "$lab/previous"
  git -C "$root" fetch --no-tags --depth=1 origin "$compatible"
  git -C "$root" show "$compatible:backpack-dist/backpack-linux-$arch.gz" | gzip -dc > "$lab/compatible"
  chmod 700 "$lab/current" "$lab/previous" "$lab/compatible"
  go version -m "$lab/current" > "$lab/build-modules.log"
fi

status=0
run_test() {
  local section="$1"
  shift
  if "$@" > "$lab/$section.log" 2>&1; then
    echo "$section: PASS"
  else
    echo "$section: FAIL"
    tail -n 35 "$lab/$section.log"
    status=1
  fi
}

managed_https() {
  local installer
  installer="$(mktemp -d "$PWD/cmd/speedbox-lab-helpers.XXXXXX")" || return
  cat > "$installer/main.go" <<'GO'
package main

import (
	"fmt"
	"log"
	"time"

	"github.com/backpack/backpack/internal/helpers"
)

func main() {
	for _, tool := range []string{"xray", "sing-box", "naive"} {
		path, err := helpers.Install(tool, helpers.Direct(3*time.Minute), func(line string) { fmt.Println(line) })
		if err != nil {
			log.Fatalf("%s: %v", tool, err)
		}
		fmt.Println("Verified helper:", path)
	}
}
GO
  go run "$installer/main.go" || return
  env BP_CONNTEST_HELPERS=1 go test ./internal/manage -run '^(TestEachHTTPSHelperCarriesEachEncryptionInsideIt|TestVisionCoverSelectionAuthenticatesWithThePinnedHelper)$' -v -count=1 -timeout=25m
}

run_test migration python3 "$root/scripts/tests/backpack-engine-migration.test.py" "$lab/previous" "$lab/compatible" "$lab/current"
if [[ -z "${BACKPACK_LAB_RETRY:-}" ]]; then
  python3 "$root/scripts/backpack/build.py" --prepare-only "$lab/source"
fi
cd "$lab/source/BackPack"
export CGO_ENABLED=0
export BACKPACK_CURRENT_BINARY="$lab/current" BP_L3_LIVE=1
if [[ -n "${BACKPACK_LAB_RETRY:-}" ]]; then
  run_test managed-https managed_https
  echo "Lab logs: $lab"
  exit "$status"
fi
run_test peer-auth go test ./internal/plain/core ./internal/utils/network -run '^(TestSpeedboxMutualPeerProof|TestTheGuardRemembersAProvedPeerAcrossRestarts)$' -v -count=1 -timeout=5m
run_test connection-lifecycle go test ./internal/client/transport ./internal/server/transport ./internal/utils/network -short -count=1 -timeout=10m
run_test speed-metrics go test ./internal/manage -run '^(TestSpeedPeakIsTheBestSecondNotTheBestTick|TestSpeedRunsEveryStageAndReportsAMaximum|TestConnTestEchoCloseOwnsActiveAndLateSockets)$' -v -count=1 -timeout=5m
run_test pck-xdi-direct go test ./internal/e2e -run '^TestL3CarriersOverARealTUN$/^(pck|xdi)' -v -count=1 -timeout=40m
run_test pck-xdi-reverse go test ./internal/e2e -run '^TestReverse(Pck|Xdi)OverARealPath$' -v -count=1 -timeout=20m
run_test ipv6-speed-test go test ./internal/manage -run '^TestTheConnectionTestAcrossAnIPv6OnlyPath$' -v -count=1 -timeout=20m
run_test managed-https managed_https
echo "Lab logs: $lab"
exit "$status"
