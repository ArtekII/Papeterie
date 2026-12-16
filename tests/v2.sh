#!/usr/bin/env bash
set -euo pipefail
OUTPUT="${1:?Specify a disposable output directory}"
source "$(dirname "$0")/Api/http.sh"

request 01-list 200 GET '/api/v2/commandes?page=1&limite=5&statut=validated'
request 02-empty 200 GET '/api/v2/commandes?statut=draft'
request 03-one 200 GET /api/v2/commandes/1
request 04-missing 404 GET /api/v2/commandes/99999
request 05-create 201 POST /api/v2/commandes '{"client_id":1,"lines":[{"product_id":1,"quantity":2}]}'
grep -qi '^Location: /api/v2/commandes/2' "$OUTPUT/05-create.headers"
request 06-validation 400 POST /api/v2/commandes '{"client_id":1,"lines":[{"product_id":1,"quantity":-5}]}'
request 07-update 200 PUT /api/v2/commandes/2 '{"lines":[{"product_id":1,"quantity":3}]}'
request 08-delete 204 DELETE /api/v2/commandes/2
request 09-deleted 404 GET /api/v2/commandes/2
request 10-query 400 GET '/api/v2/commandes?page=0&statut=payee'
request 11-json 400 POST /api/v2/commandes '{'
request 12-route 404 GET /api/v2/inconnu
request 13-method 405 PATCH /api/v2/commandes/1
API_TOKEN=wrong request 14-auth 401 GET /api/v2/commandes

php "$(dirname "$0")/Api/assert-v2.php" "$OUTPUT"
