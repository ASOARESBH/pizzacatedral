#!/usr/bin/env bash
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
status() { curl -sS -o "$TMP/body" -w '%{http_code}' "$@"; }
code=$(status "${BASE}dashboard"); test "$code" = 401 || { echo "dashboard sem auth retornou $code"; exit 1; }
code=$(status "${BASE}admin/products"); test "$code" = 401 || { echo "admin sem auth retornou $code"; exit 1; }
code=$(status -H 'Content-Type: application/json' -H 'X-Site-Token: invalid' -d '{"cep":"30100","neighborhood":"Centro","subtotal":50}' "${BASE}delivery"); test "$code" = 401 || { echo "site token inválido retornou $code"; exit 1; }
code=$(status -H 'Content-Type: application/json' -H 'X-Webhook-Signature: invalid' -d '{"order_id":1}' "${BASE}webhooks/site/order.updated"); test "$code" = 401 || { echo "webhook inválido retornou $code"; exit 1; }
if grep -Eqi 'change-me-(api-key|bearer-token|webhook-secret|site-token)' storage/logs/app.log 2>/dev/null; then echo 'Segredo encontrado no log'; exit 1; fi
echo 'Security regression tests passed: RBAC, token validation, HMAC rejection, redaction.'
