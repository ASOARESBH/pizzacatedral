#!/usr/bin/env bash
# Pedido manual no painel (porta, telefone, WhatsApp): mesmo cadastro da loja, origem "manual" e filtro Online/Manual.
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }

curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
manual() { adm -o "$TMP/$1" -w '%{http_code}' -d "$2" "${@:3}" "${BASE}orders/manual"; }

# sem login não lança pedido manual
test "$(curl -sS -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d '{}' "${BASE}orders/manual")" = 401

# vale mesmo com a loja fechada; retirada no balcão sem telefone; pago na hora
adm -X PUT -d '{"store_open":"0","order_minimum":"500"}' "${BASE}admin/settings" > /dev/null
code=$(manual m1.json '{"channel":"balcao","customer":{"name":"Cliente da Porta"},"fulfillment":"pickup","payment_method":"cash","paid":true,"notes":"aguardando no balcão","items":[{"flavors":[1,2],"size":"g","quantity":1},{"flavors":[3],"size":"p","quantity":2}]}' -H 'Idempotency-Key: manual-teste-1')
test "$code" = 201 || { cat "$TMP/m1.json"; exit 1; }
test "$(json "$TMP/m1.json" "d['data']['source']")" = manual
test "$(json "$TMP/m1.json" "d['data']['channel']")" = balcao
test "$(json "$TMP/m1.json" "'%.2f'%d['data']['total']")" = 119.99      # mesmos preços da loja: 49,99 + 2 x 35,00
test "$(json "$TMP/m1.json" "d['data']['payment']['payment_status']")" = paid
M1="$(json "$TMP/m1.json" "d['data']['id']")"
# a mesma chave não duplica
manual dup.json '{"channel":"balcao","customer":{"name":"Cliente da Porta"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[1],"size":"g"}]}' -H 'Idempotency-Key: manual-teste-1' > /dev/null
test "$(json "$TMP/dup.json" "d['data']['duplicate']")" = True
# a loja online continua fechada para o cliente
test "$(curl -sS -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d '{"customer":{"name":"E","phone":"31977775555"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[1],"size":"g"}]}' "${BASE}store/checkout")" = 423
adm -X PUT -d '{"store_open":"1","order_minimum":"0"}' "${BASE}admin/settings" > /dev/null

# entrega por telefone: telefone obrigatório, taxa calculada como no site ou informada à mão
test "$(manual bad.json '{"channel":"telefone","customer":{"name":"Sem Fone"},"fulfillment":"delivery","address":{"street":"Rua A","number":"1","neighborhood":"Jardim Guanabara"},"payment_method":"card","items":[{"flavors":[2],"size":"m"}]}')" = 422
# pagamento online (Mercado Pago) não é aceito no lançamento manual
test "$(manual bad2.json '{"channel":"telefone","customer":{"name":"X","phone":"31955550000"},"fulfillment":"pickup","payment_method":"mp_pix","items":[{"flavors":[2],"size":"m"}]}')" = 422
code=$(manual m2.json '{"channel":"telefone","customer":{"name":"Cliente Telefone","phone":"(31) 95555-1111"},"fulfillment":"delivery","address":{"street":"Rua B","number":"20","neighborhood":"Bairro Sem Cadastro"},"delivery_fee":"9,50","payment_method":"pix","items":[{"flavors":[2],"size":"m"}]}')
test "$code" = 201 || { cat "$TMP/m2.json"; exit 1; }
test "$(json "$TMP/m2.json" "'%.2f'%d['data']['delivery_fee']")" = 9.50
test "$(json "$TMP/m2.json" "d['data']['fee_pending']")" = False
test "$(json "$TMP/m2.json" "d['data']['payment']['payment_status']")" = on_delivery
M2="$(json "$TMP/m2.json" "d['data']['id']")"

# pedido online para comparar
curl -sS -o "$TMP/o1.json" -H 'Content-Type: application/json' -d '{"customer":{"name":"Cliente Online","phone":"31955552222"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[1],"size":"g"}]}' "${BASE}store/checkout"
O1="$(json "$TMP/o1.json" "d['data']['id']")"

# detalhe e lista mostram a origem; filtro Online/Manual
adm "${BASE}orders/${M1}" > "$TMP/d1.json"
test "$(json "$TMP/d1.json" "d['data']['source']")" = manual
test "$(json "$TMP/d1.json" "json.loads(d['data']['delivery_address'])['canal']")" = balcao
test "$(json "$TMP/d1.json" "d['data']['payment_status']")" = paid
adm "${BASE}orders&source=manual&per_page=100" > "$TMP/lm.json"
test "$(json "$TMP/lm.json" "all(o['source']=='manual' for o in d['data']['items']) and {$M1,$M2} <= {int(o['id']) for o in d['data']['items']}")" = True
adm "${BASE}orders&source=online&per_page=100" > "$TMP/lo.json"
test "$(json "$TMP/lo.json" "all(o['source']!='manual' for o in d['data']['items']) and $O1 in [int(o['id']) for o in d['data']['items']]")" = True

# segue o mesmo fluxo de status do pedido online
adm -d '{"status":"preparing"}' "${BASE}orders/${M1}/status" > "$TMP/st.json"
test "$(json "$TMP/st.json" "d['data']['status']")" = preparing

echo "Manual order tests passed: login, loja fechada, balcão sem telefone, pago, idempotência, entrega com taxa manual, origem e filtro."
