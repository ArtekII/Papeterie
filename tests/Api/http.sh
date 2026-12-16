#!/usr/bin/env bash
set -euo pipefail

: "${API_TEST_URL:?Use tests/Api/run.ps1 to start the isolated fixture}"
: "${API_TOKEN:?Missing isolated test token}"
mkdir -p "$OUTPUT"

request() {
  local label="$1" expected="$2" method="$3" path="$4" body="${5-}" status
  local args=(-sS --connect-timeout 5 --max-time 15 -X "$method"
    -H "Authorization: Bearer $API_TOKEN"
    -D "$OUTPUT/$label.headers" -o "$OUTPUT/$label.json" -w '%{http_code}')
  if [[ -n "$body" ]]; then
    status=$(printf '%s' "$body" | curl "${args[@]}" -H 'Content-Type: application/json' --data-binary @- "$API_TEST_URL$path")
  else
    status=$(curl "${args[@]}" "$API_TEST_URL$path")
  fi
  printf '%s\n' "$status" > "$OUTPUT/$label.status"
  if [[ "$status" != "$expected" ]]; then
    printf '%s: expected HTTP %s, got %s\n' "$label" "$expected" "$status" >&2
    cat "$OUTPUT/$label.json" >&2
    exit 1
  fi
}

# Refuse to exercise writes against the user's normal application/database.
request probe 200 GET /api/v1/commandes
if ! grep -qi '^X-Papeterie-Test-Fixture: isolated' "$OUTPUT/probe.headers"; then
  echo 'Refusing writes: this is not the isolated API fixture.' >&2
  exit 1
fi
