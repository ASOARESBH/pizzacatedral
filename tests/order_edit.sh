#!/usr/bin/env bash
# Edição de pedido no painel: recalcula com as regras da loja e fica bloqueada após sair para entrega ou com pagamento online.
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }

curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
edit() { adm -o "$TMP/$1" -w '%{http_code}' -X PUT -d "$3" "${BASE}orders/$2"; }
adm -d '{"code":"EDIT5","type":"fixed","value":"5","minimum_order":"0","usage_limit":"1"}' "${BASE}admin/coupons" > /dev/null

# pedido online pago na entrega: pode editar
curl -sS -o "$TMP/o1.json" -H 'Content-Type: application/json' -d '{"customer":{"name":"Online Edit","phone":"31944441111"},"fulfillment":"pickup","payment_method":"cash","coupon_code":"EDIT5","items":[{"flavors":[1],"size":"g"}]}' "${BASE}store/checkout"
O1="$(json "$TMP/o1.json" "d['data']['id']")"
test "$(json "$TMP/o1.json" "'%.2f'%d['data']['total']")" = 44.99
adm "${BASE}orders/${O1}" > "$TMP/d0.json"
test "$(json "$TMP/d0.json" "d['data']['editable']")" = True
test "$(json "$TMP/d0.json" "d['data']['coupon_code']")" = EDIT5

# sem login não edita
test "$(curl -sS -o /dev/null -w '%{http_code}' -X PUT -H 'Content-Type: application/json' -d '{}' "${BASE}orders/${O1}")" = 401

# troca itens (meio a meio + 2 pequenas), vira entrega com taxa do bairro, mantém o cupom já usado (limite 1) e paga em cartão
adm -d '{"name":"Jardim Guanabara","delivery_fee":"6","minimum_order":"0","estimated_min":"30","estimated_max":"45"}' "${BASE}admin/delivery-areas" > /dev/null
code=$(edit e1.json "$O1" '{"customer":{"name":"Online Editado","phone":"31944441111"},"fulfillment":"delivery","address":{"street":"Rua A","number":"1","neighborhood":"jardim guanabara"},"payment_method":"card","coupon_code":"EDIT5","notes":"sem cebola","items":[{"flavors":[1,2],"size":"g"},{"flavors":[3],"size":"p","quantity":2}]}')
test "$code" = 200 || { cat "$TMP/e1.json"; exit 1; }
test "$(json "$TMP/e1.json" "'%.2f'%d['data']['total']")" = 120.99      # 49,99 + 70 - 5 + 6
adm "${BASE}orders/${O1}" > "$TMP/d1.json"
test "$(json "$TMP/d1.json" "len(d['data']['items'])")" = 2
test "$(json "$TMP/d1.json" "d['data']['source']")" = loja            # continua Online
test "$(json "$TMP/d1.json" "d['data']['payment_method']")" = card
test "$(json "$TMP/d1.json" "d['data']['customer_name']")" = "Online Editado"
test "$(json "$TMP/d1.json" "json.loads(d['data']['delivery_address'])['obs']")" = "sem cebola"
# remover o cupom libera o uso dele
code=$(edit e2.json "$O1" '{"customer":{"name":"Online Editado","phone":"31944441111"},"fulfillment":"pickup","payment_method":"pix","items":[{"flavors":[1],"size":"g"}]}')
test "$code" = 200 || { cat "$TMP/e2.json"; exit 1; }
test "$(json "$TMP/e2.json" "'%.2f'%d['data']['total']")" = 49.99
curl -sS -o "$TMP/o2.json" -H 'Content-Type: application/json' -d '{"customer":{"name":"Outro","phone":"31944442222"},"fulfillment":"pickup","payment_method":"cash","coupon_code":"EDIT5","items":[{"flavors":[1],"size":"g"}]}' "${BASE}store/checkout"
test "$(json "$TMP/o2.json" "'%.2f'%d['data']['total']")" = 44.99

# pedido manual: edita e mantém origem Manual e canal
adm -o "$TMP/m1.json" -d '{"channel":"telefone","customer":{"name":"Manual Edit","phone":"31944443333"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[2],"size":"m"}]}' "${BASE}orders/manual"
M1="$(json "$TMP/m1.json" "d['data']['id']")"
test "$(edit e3.json "$M1" '{"channel":"whatsapp","customer":{"name":"Manual Edit","phone":"31944443333"},"fulfillment":"pickup","payment_method":"cash","paid":true,"items":[{"flavors":[2],"size":"g","quantity":2}]}')" = 200
adm "${BASE}orders/${M1}" > "$TMP/d3.json"
test "$(json "$TMP/d3.json" "d['data']['source']")" = manual
test "$(json "$TMP/d3.json" "json.loads(d['data']['delivery_address'])['canal']")" = whatsapp
test "$(json "$TMP/d3.json" "d['data']['payment_status']")" = paid
test "$(json "$TMP/d3.json" "'%.2f'%float(d['data']['total'])")" = 99.98

# saiu para entrega: bloqueado
adm -d '{"status":"out_for_delivery"}' "${BASE}orders/${M1}/status" > /dev/null
test "$(edit e4.json "$M1" '{"customer":{"name":"X","phone":"31944443333"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[2],"size":"m"}]}')" = 409
adm "${BASE}orders/${M1}" > "$TMP/d4.json"
test "$(json "$TMP/d4.json" "d['data']['editable']")" = False
adm -d '{"status":"delivered"}' "${BASE}orders/${M1}/status" > /dev/null
test "$(edit e5.json "$M1" '{"customer":{"name":"X","phone":"31944443333"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[2],"size":"m"}]}')" = 409

# pagamento online (Pix Mercado Pago): bloqueado
adm -X PUT -d '{"mp_enabled":"1","mp_access_token":"TEST-1234567890123456-121912-abcdefabcdefabcdefabcdefabcdef12-999","mp_public_key":"TEST-aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"}' "${BASE}admin/mercadopago" > /dev/null
curl -sS -o "$TMP/px.json" -H 'Content-Type: application/json' -d '{"customer":{"name":"Pix","phone":"31944444444","email":"pix@example.com"},"fulfillment":"pickup","payment_method":"mp_pix","items":[{"flavors":[1],"size":"g"}]}' "${BASE}store/checkout"
PX="$(json "$TMP/px.json" "d['data']['id']")"
test "$(edit e6.json "$PX" '{"customer":{"name":"Pix","phone":"31944444444"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[1],"size":"m"}]}')" = 409
grep -q 'online' "$TMP/e6.json"
adm -X PUT -d '{"mp_enabled":"0"}' "${BASE}admin/mercadopago" > /dev/null

echo "Order edit tests passed: edição recalculada, cupom, origem mantida, bloqueio após saída para entrega e com Pix online."
