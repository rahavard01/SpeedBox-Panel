#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C

scope=${1:-}
python=${2:-/usr/bin/python3}
fail() { printf 'Runtime prerequisite (%s): %s\n' "$scope" "$*" >&2; exit 1; }
[[ "$python" = /* ]] || fail 'Python must be an absolute interpreter path.'

# A scope owns its package list and the actual import or capability it needs.
case "$scope" in
  panel) checks=('python3-location|import location; assert hasattr(location.Database, "verify")') ;;
  smartdns-host) checks=('python3-dnspython|import dns.asyncquery, dns.edns; assert callable(dns.asyncquery.udp_with_fallback)') ;;
  *) fail 'Unknown scope.' ;;
esac

probe() { "$python" -I -B -c "$1" >/dev/null 2>&1; }
missing=()
if [[ ! -x "$python" ]]; then
  [[ "$python" == /usr/bin/python3 ]] || fail "Interpreter $python is missing."
  missing+=(python3)
else
  probe 'import sys, ssl, sqlite3; assert sys.version_info >= (3, 9)' || fail "Interpreter $python needs Python 3.9+, ssl and sqlite3."
fi

for entry in "${checks[@]}"; do
  package=${entry%%|*}
  probe "${entry#*|}" && continue
  if command -v dpkg-query >/dev/null && [[ $(dpkg-query -W -f='${Status}' "$package" 2>/dev/null || :) == 'install ok installed' ]]; then
    fail "$package is installed but unusable with $python. Check interpreter and distribution package compatibility."
  fi
  missing+=("$package")
done

if (( ${#missing[@]} )); then
  [[ $(id -u) == 0 ]] || fail "Installing ${missing[*]} requires root."
  [[ -r /etc/os-release ]] || fail 'Cannot identify the distribution.'
  # shellcheck source=/etc/os-release
  . /etc/os-release
  case "${ID:-}" in debian|ubuntu) ;; *) fail "Automatic installation is unsupported on ${PRETTY_NAME:-unknown}." ;; esac
  command -v apt-get >/dev/null && command -v apt-cache >/dev/null || fail 'APT is unavailable.'
  export DEBIAN_FRONTEND=noninteractive
  apt=(apt-get -o APT::Get::AllowUnauthenticated=false -o Acquire::AllowInsecureRepositories=false -o Acquire::Retries=0 -o Acquire::http::Timeout=15 -o Acquire::https::Timeout=15 -o DPkg::Lock::Timeout=15)
  "${apt[@]}" -q update >&2 || fail "Cannot refresh signed APT indexes for ${PRETTY_NAME:-$ID}."
  install=()
  for package in "${missing[@]}"; do
    candidate=$(apt-cache policy "$package" | awk '/Candidate:/ && !seen++ {print $2}')
    [[ -n "$candidate" && "$candidate" != '(none)' ]] || fail "No $package candidate on ${PRETTY_NAME:-$ID}. Check the supported distribution repositories."
    install+=("$package=$candidate")
  done
  arguments=(--no-install-recommends --no-upgrade --no-remove install "${install[@]}")
  plan=$("${apt[@]}" --simulate "${arguments[@]}" 2>&1) || fail "APT cannot resolve ${missing[*]}: $plan"
  if grep -Eq '^Remv |^Inst [^ ]+ \[' <<<"$plan"; then
    fail "Refusing package removal or upgrade while installing ${missing[*]}."
  fi
  "${apt[@]}" -qy "${arguments[@]}" >&2 || fail "APT installation failed for ${missing[*]}. Retry after fixing the APT error above."
fi

probe 'import sys, ssl, sqlite3; assert sys.version_info >= (3, 9)' || fail "Interpreter $python failed its post-install check."
for entry in "${checks[@]}"; do
  probe "${entry#*|}" || fail "${entry%%|*} failed its post-install check with $python."
done
printf 'Runtime prerequisites ready (%s).\n' "$scope"
