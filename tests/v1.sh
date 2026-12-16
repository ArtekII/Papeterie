#!/usr/bin/env bash
set -euo pipefail
MODE="${1:-compare}"
OUTPUT="${2:?Specify a disposable output directory}"
REFERENCE="$(dirname "$0")/Api/expected-v1"
source "$(dirname "$0")/Api/http.sh"

request 01-list 200 GET /api/v1/commandes
request 02-one 200 GET /api/v1/commandes/1
request 03-missing 404 GET /api/v1/commandes/99999
request 04-create 201 POST /api/v1/commandes '{"client_id":1,"lines":[{"product_id":1,"quantity":2}]}'
grep -qi '^Location: /api/v1/commandes/2' "$OUTPUT/04-create.headers"
request 05-validation 400 POST /api/v1/commandes '{"client_id":1,"lines":[{"product_id":1,"quantity":-5}]}'
request 06-update 200 PUT /api/v1/commandes/2 '{"lines":[{"product_id":1,"quantity":3}]}'
request 07-delete 204 DELETE /api/v1/commandes/2
request 08-deleted 404 GET /api/v1/commandes/2

if [[ "$MODE" == record ]]; then
  mkdir -p "$REFERENCE"
  cp "$OUTPUT"/0*.json "$OUTPUT"/0*.status "$REFERENCE/"
  echo 'Recorded v1 response bodies and statuses.'
elif [[ "$MODE" == compare ]]; then
  for file in "$REFERENCE"/*.json "$REFERENCE"/*.status; do
    diff -u "$file" "$OUTPUT/$(basename "$file")"
  done
  echo 'v1: all 8 response bodies and statuses are identical.'
else
  echo 'Usage: tests/v1.sh record|compare OUTPUT' >&2
  exit 1
fi
