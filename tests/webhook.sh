#!/usr/bin/env bash
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
PAYLOAD='{"order_id":1,"status":"confirmed"}'
SIGNATURE="$(printf '%s' "$PAYLOAD" | openssl dgst -sha256 -hmac 'change-me-webhook-secret' | awk '{print $2}')"
TMP="$(mktemp)"
trap 'rm -f "$TMP"' EXIT
CODE="$(curl -sS -o "$TMP" -w '%{http_code}' -H 'Content-Type: application/json' -H "X-Webhook-Signature: $SIGNATURE" -d "$PAYLOAD" "${BASE}webhooks/order.updated")"
test "$CODE" = 202 || { cat "$TMP"; echo "Webhook válido retornou $CODE"; exit 1; }
grep -q '"received":true' "$TMP"
echo 'Positive webhook signature test passed.'
