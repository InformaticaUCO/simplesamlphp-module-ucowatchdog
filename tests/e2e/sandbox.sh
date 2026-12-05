#!/bin/bash
# Fires each diagnostic against the sandbox and checks what reaches Spotlight: docker compose up -d --wait first.
set -euo pipefail

base="${SANDBOX_URL:-http://localhost:8080}/simplesaml"
spotlight="${SPOTLIGHT_URL:-http://localhost:8969}"
jar=$(mktemp)
trap 'rm -f "$jar"' EXIT
fetch() { curl -sS -b "$jar" -c "$jar" "$@"; }
fail() { echo "e2e: $1" >&2; exit 1; }

curl -fsS -X DELETE -o /dev/null "$spotlight/clear"

form_url=$(fetch -fL -o /dev/null -w '%{url_effective}' "$base/module.php/ucowatchdog/diagnostics")
page=$(fetch -fL "$form_url" --data-urlencode username=admin --data-urlencode password=admin)
token=$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' <<< "$page" | head -1)
[[ -n "$token" ]] || fail "no diagnostics page after the admin login"

for type in log exception saml ignored; do
    fetch -o /dev/null "$base/module.php/ucowatchdog/diagnostics/trigger" \
        --data-urlencode "csrf_token=$token" --data-urlencode "type=$type"
done

# Events leave after the response, with fastcgi_finish_request.
sleep 2
events=$(curl -sN --max-time 3 "$spotlight/stream" || true)

for expected in 'Diagnostic error log triggered' 'Diagnostic unhandled exception triggered' 'watchdog-test'; do
    grep -q "$expected" <<< "$events" || fail "no event with '$expected'"
done
# Matched as a JSON field: the line also appears as source context in the other events.
if grep -q '"message":"ucowatchdog diagnostic breadcrumb before ignored NoState' <<< "$events"; then
    fail "the ignored NOSTATE error was reported"
fi

echo "e2e: ok"
