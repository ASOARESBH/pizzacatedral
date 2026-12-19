#!/usr/bin/env bash
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
ROOT="${BASE_URL_ROOT:-http://127.0.0.1:8080}"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

assert_success() { local file="$1"; grep -q '"success":true' "$file" || { echo "Falha: $file"; cat "$file"; exit 1; }; }

curl -fsS "${BASE}health" > "$TMP/health.json"
assert_success "$TMP/health.json"
curl -fsS "${BASE}menu" > "$TMP/menu.json"
assert_success "$TMP/menu.json"
grep -q 'Calabresa' "$TMP/menu.json"

curl -fsS -c "$TMP/cookies" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
assert_success "$TMP/login.json"
CSRF="$(grep -o '"csrf_token":"[^"]*"' "$TMP/login.json" | head -1 | cut -d'"' -f4)"
test -n "$CSRF"

curl -fsS -b "$TMP/cookies" "${BASE}dashboard" > "$TMP/dashboard.json"
# Dados de teste criados pelo painel (o seed não traz cupom nem área com taxa fictícia)
curl -sS -b "$TMP/cookies" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" -d '{"code":"BEMVINDO","type":"percent","value":"10","minimum_order":"40"}' "${BASE}admin/coupons" > /dev/null
curl -sS -b "$TMP/cookies" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" -d '{"name":"Centro","cep":"30100","neighborhood":"Centro","delivery_fee":"5","minimum_order":"30"}' "${BASE}admin/delivery-areas" > /dev/null
assert_success "$TMP/dashboard.json"

PAYLOAD='{"external_order_id":"smoke-order-001","idempotency_key":"smoke-key-001","customer":{"name":"Cliente Smoke","phone":"31999990000"},"items":[{"product_id":1,"size_id":3,"quantity":1}],"payment_method":"pix","delivery_fee":5,"delivery_address":{"street":"Rua Smoke, 10","neighborhood":"Centro"},"source":"smoke-test","utm":{"source":"test"}}'
curl -fsS -H 'Content-Type: application/json' -H 'X-API-Key: change-me-api-key' -d "$PAYLOAD" "${BASE}orders" > "$TMP/order.json"
assert_success "$TMP/order.json"
ORDER_ID="$(grep -o '"id":[0-9]*' "$TMP/order.json" | head -1 | cut -d: -f2)"
test -n "$ORDER_ID"
curl -fsS -H 'Content-Type: application/json' -H 'X-API-Key: change-me-api-key' -H 'Idempotency-Key: smoke-key-001' -d "$PAYLOAD" "${BASE}orders" > "$TMP/duplicate.json"
grep -q '"duplicate":true' "$TMP/duplicate.json"
curl -fsS -b "$TMP/cookies" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" -d '{"status":"confirmed"}' "${BASE}orders/${ORDER_ID}/status" > "$TMP/status.json"
assert_success "$TMP/status.json"
curl -fsS -H 'Content-Type: application/json' -H 'X-API-Key: change-me-api-key' -d '{"code":"BEMVINDO","subtotal":50}' "${BASE}coupons/validate" > "$TMP/coupon.json"
assert_success "$TMP/coupon.json"
curl -fsS -H 'Content-Type: application/json' -H 'X-API-Key: change-me-api-key' -d '{"cep":"30100","neighborhood":"Centro","subtotal":50}' "${BASE}delivery" > "$TMP/delivery.json"
assert_success "$TMP/delivery.json"
curl -fsS -b "$TMP/cookies" "${BASE}admin/products" > "$TMP/admin-products.json"
assert_success "$TMP/admin-products.json"
curl -fsS -b "$TMP/cookies" "${BASE}reports&type=products" > "$TMP/report.json"
assert_success "$TMP/report.json"
curl -fsS -H 'Content-Type: application/json' -H 'X-Site-Token: change-me-site-token' -d '{"cep":"30100","neighborhood":"Centro","subtotal":50}' "${BASE}delivery" > "$TMP/site-delivery.json"
assert_success "$TMP/site-delivery.json"

echo "Smoke tests passed: health, menu, auth, dashboard, order, idempotency, status, coupon, delivery."
