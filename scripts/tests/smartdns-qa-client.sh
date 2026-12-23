#!/usr/bin/env bash
# Run only from a consenting test subscriber, against the operator's exact small QA endpoint.
set -euo pipefail
: "${DNS_TEST:?Set the IPv4 address of the test DNS server}"
: "${QA_ENTRY:?Set the IPv4 of the expected TLS entry}"
: "${QA_HOST:?Set the authorized exact hostname}"
: "${QA_PATH:?Set the public, small, read-only test path}"
case "${1:-}" in direct|proxy) mode="$1";; *) echo 'Use direct or proxy as the first argument.' >&2; exit 2;; esac
[[ "$QA_HOST" =~ ^[a-zA-Z0-9.-]+$ && "$QA_PATH" == /* && "$QA_PATH" != *'?'* && "$QA_PATH" != *'#'* ]]
for address in "$DNS_TEST" "$QA_ENTRY"; do
  python3 -c 'import ipaddress,sys; ipaddress.IPv4Address(sys.argv[1])' "$address"
done
answers="$(dig -4 +short +time=2 +tries=1 @"$DNS_TEST" "$QA_HOST" A)"
candidate="$(python3 -c 'import ipaddress,sys
for item in sys.stdin:
    try:
        ip = ipaddress.IPv4Address(item.strip())
    except ValueError:
        continue
    if ip.is_global:
        print(ip)
        break' <<< "$answers")"
[[ -n "$candidate" ]] || { echo 'No usable A record.' >&2; exit 1; }
if [[ "$mode" == proxy && "$candidate" != "$QA_ENTRY" ]] || [[ "$mode" == direct && "$candidate" == "$QA_ENTRY" ]]; then
  echo 'DNS did not advertise the expected test path.' >&2
  exit 1
fi
# Pin only the address just returned to this subscriber. Keep normal hostname and CA checks.
receipt="$(curl --disable --noproxy '*' --proto '=https' --max-time 8 --max-filesize 16384 --fail --silent --show-error \
  --output /dev/null --resolve "$QA_HOST:443:$candidate" \
  --write-out 'remote=%{remote_ip} http=%{http_code} cert=%{ssl_verify_result} tls=%{time_appconnect} total=%{time_total}\n' \
  "https://$QA_HOST$QA_PATH")"
printf '%s\n' "$receipt"
[[ "$receipt" =~ [[:space:]]http=2[0-9][0-9][[:space:]]cert=0[[:space:]] ]] || {
  echo 'Expected a 2xx response with a verified destination certificate.' >&2
  exit 1
}
