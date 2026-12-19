#!/usr/bin/env bash
# Sequência do pedido e campos do formulário configuráveis (painel → loja → checkout).
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
j() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
code() { curl -sS -o "$TMP/last" -w '%{http_code}' "$@"; }
curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/l.json"
C="$(j "$TMP/l.json" "d['data']['csrf_token']")"
adm() { curl -fsS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $C" "$@"; }
ORDER='"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[2],"size":"g"}]'

# Padrão: navegação livre, e-mail opcional
curl -fsS "${BASE}store/bootstrap" > "$TMP/b0.json"
test "$(j "$TMP/b0.json" "d['data']['order_flow']['mode']")" = free
test "$(j "$TMP/b0.json" "d['data']['checkout_fields']['email']")" = optional
test "$(code -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"Sem email\",\"phone\":\"31911110001\"},$ORDER}" "${BASE}store/checkout")" = 201

# Sequência com categoria inexistente ignorada; uma só categoria válida volta para livre
adm -X PUT -d '{"order_flow_mode":"sequence","order_flow":"pizzas,nao-existe"}' "${BASE}admin/settings" >/dev/null
curl -fsS "${BASE}store/bootstrap" > "$TMP/b1.json"
test "$(j "$TMP/b1.json" "d['data']['order_flow']['mode']")" = free
adm -X PUT -d '{"order_flow_mode":"sequence","order_flow":"pizzas,bebidas,sobremesas"}' "${BASE}admin/settings" >/dev/null
curl -fsS "${BASE}store/bootstrap" > "$TMP/b2.json"
test "$(j "$TMP/b2.json" "d['data']['order_flow']['mode']")" = sequence
test "$(j "$TMP/b2.json" "','.join(d['data']['order_flow']['steps'])")" = "pizzas,bebidas,sobremesas"

# E-mail obrigatório: sem e-mail recusa, e-mail inválido recusa, válido grava no cliente
adm -X PUT -d '{"checkout_fields":"{\"email\":\"required\",\"notes\":\"hidden\",\"coupon_code\":\"hidden\",\"reference\":\"required\"}"}' "${BASE}admin/settings" >/dev/null
curl -fsS "${BASE}store/bootstrap" > "$TMP/b3.json"
test "$(j "$TMP/b3.json" "d['data']['checkout_fields']['email']")" = required
test "$(code -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"X\",\"phone\":\"31911110002\"},$ORDER}" "${BASE}store/checkout")" = 422
grep -q '"field":"email"' "$TMP/last"
test "$(code -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"X\",\"phone\":\"31911110002\",\"email\":\"nao-e-email\"},$ORDER}" "${BASE}store/checkout")" = 422
# observações e cupom ocultos são ignorados (cupom inexistente não bloqueia)
curl -fsS -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"Ana\",\"phone\":\"31911110003\",\"email\":\"Ana@Exemplo.com\"},\"notes\":\"oculto\",\"coupon_code\":\"NAOEXISTE\",$ORDER}" "${BASE}store/checkout" > "$TMP/o.json"
OID="$(j "$TMP/o.json" "d['data']['id']")"
adm "${BASE}orders/$OID" > "$TMP/od.json"; ! grep -q 'oculto' "$TMP/od.json"
CID="$(j "$TMP/od.json" "d['data'].get('customer_id') or d['data']['order']['customer_id']")"
adm "${BASE}customers/$CID" > "$TMP/cu.json"; grep -q 'ana@exemplo.com' "$TMP/cu.json"
# referência obrigatória na entrega
test "$(code -H 'Content-Type: application/json' -d '{"customer":{"name":"B","phone":"31911110004","email":"b@b.com"},"fulfillment":"delivery","address":{"street":"Rua A","number":"10","neighborhood":"Jardim Guanabara"},"payment_method":"cash","items":[{"flavors":[2],"size":"g"}]}' "${BASE}store/checkout")" = 422
grep -q '"field":"reference"' "$TMP/last"

# Valor inválido no ajuste cai no padrão
adm -X PUT -d '{"checkout_fields":"{\"email\":\"qualquer\",\"coupon_code\":\"required\"}","order_flow_mode":"free"}' "${BASE}admin/settings" >/dev/null
curl -fsS "${BASE}store/bootstrap" > "$TMP/b4.json"
test "$(j "$TMP/b4.json" "d['data']['checkout_fields']['email']+d['data']['checkout_fields']['coupon_code']")" = optionaloptional
adm -X PUT -d '{"checkout_fields":""}' "${BASE}admin/settings" >/dev/null
echo "Order flow tests passed: sequência por categoria, campos ocultos/opcionais/obrigatórios, e-mail no cliente."
