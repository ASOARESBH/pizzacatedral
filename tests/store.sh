#!/usr/bin/env bash
# Testes da loja virtual: catálogo, checkout (inteira, meio a meio, taxa, cupom), acompanhamento e painel.
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
post() { curl -sS -o "$TMP/$1" -w '%{http_code}' -H 'Content-Type: application/json' "${@:3}" -d "$2" "${BASE}store/checkout"; }

curl -fsS "${BASE}store/bootstrap" > "$TMP/boot.json"
test "$(json "$TMP/boot.json" "len(d['data']['products'])")" -ge 9
test "$(json "$TMP/boot.json" "d['data']['settings']['whatsapp']")" = 5531982573496

# login no painel
curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
adm -d '{"name":"Jardim Guanabara","delivery_fee":"6","minimum_order":"0","estimated_min":"30","estimated_max":"45"}' "${BASE}admin/delivery-areas" > /dev/null
adm -d '{"code":"LOJA5","type":"fixed","value":"5","minimum_order":"40","usage_limit":"1"}' "${BASE}admin/coupons" > /dev/null

ITEMS='[{"flavors":[1,2],"size":"g","quantity":1},{"flavors":[3],"size":"p","quantity":2}]'
code=$(post o1.json "{\"customer\":{\"name\":\"Loja Teste\",\"phone\":\"(31) 97777-1111\"},\"fulfillment\":\"delivery\",\"address\":{\"street\":\"Rua A\",\"number\":\"1\",\"neighborhood\":\"jardim guanabara\"},\"payment_method\":\"cash\",\"change_for\":\"200\",\"coupon_code\":\"loja5\",\"items\":$ITEMS}" -H 'Idempotency-Key: loja-teste-1')
test "$code" = 201 || { cat "$TMP/o1.json"; exit 1; }
test "$(json "$TMP/o1.json" "'%.2f'%d['data']['subtotal']")" = 119.99      # 49,99 (meio a meio) + 2 x 35,00
test "$(json "$TMP/o1.json" "'%.2f'%d['data']['delivery_fee']")" = 6.00     # taxa do bairro, não do navegador
test "$(json "$TMP/o1.json" "'%.2f'%d['data']['total']")" = 120.99         # 119,99 - 5 + 6
ORDER_CODE="$(json "$TMP/o1.json" "d['data']['code']")"; ORDER_ID="$(json "$TMP/o1.json" "d['data']['id']")"

# mesma chave idempotente não duplica
post dup.json "{\"customer\":{\"name\":\"Loja Teste\",\"phone\":\"31977771111\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"items\":$ITEMS}" -H 'Idempotency-Key: loja-teste-1' > /dev/null
test "$(json "$TMP/dup.json" "d['data']['duplicate']")" = True
# cupom com limite 1 já foi usado
test "$(post c2.json "{\"customer\":{\"name\":\"B\",\"phone\":\"31977772222\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"coupon_code\":\"LOJA5\",\"items\":$ITEMS}")" = 422
# preço enviado pelo navegador é ignorado; tamanho inexistente é recusado
test "$(post bad.json '{"customer":{"name":"C","phone":"31977773333"},"fulfillment":"pickup","payment_method":"pix","items":[{"flavors":[1],"size":"gigante","price":1}]}')" = 422
# bairro sem cadastro: aceito com taxa a confirmar
post o2.json '{"customer":{"name":"D","phone":"31977774444"},"fulfillment":"delivery","address":{"street":"Rua B","number":"2","neighborhood":"Bairro Novo"},"payment_method":"card","items":[{"flavors":[2],"size":"m"}]}' > /dev/null
test "$(json "$TMP/o2.json" "d['data']['fee_pending']")" = True

# bebidas e combo (Pizza Grande + Coca-Cola 2 L por 63,00): desconto calculado no servidor
COKE="$(json "$TMP/boot.json" "[p['id'] for p in d['data']['products'] if p['slug']=='coca-cola-2l'][0]")"
GUA="$(json "$TMP/boot.json" "[p['id'] for p in d['data']['products'] if p['slug']=='guarana-2l'][0]")"
post cb1.json "{\"customer\":{\"name\":\"Combo\",\"phone\":\"31966660001\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"items\":[{\"flavors\":[2],\"size\":\"g\"},{\"flavors\":[$COKE],\"size\":\"un\"}]}" > /dev/null
test "$(json "$TMP/cb1.json" "'%.2f'%d['data']['total']")" = 63.00
post cb2.json "{\"customer\":{\"name\":\"Combo\",\"phone\":\"31966660001\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"items\":[{\"flavors\":[1,2],\"size\":\"g\",\"quantity\":2},{\"flavors\":[$COKE],\"size\":\"un\"},{\"flavors\":[$GUA],\"size\":\"un\"}]}" > /dev/null
test "$(json "$TMP/cb2.json" "d['data']['combos']")" = 1                                  # só 1 Coca 2 L = 1 combo
test "$(json "$TMP/cb2.json" "'%.2f'%d['data']['total']")" = 124.99                         # 2x49,99 + 15 + 12 - 1,99
post cb3.json "{\"customer\":{\"name\":\"Combo\",\"phone\":\"31966660001\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"items\":[{\"flavors\":[2],\"size\":\"m\"},{\"flavors\":[$COKE],\"size\":\"un\"}]}" > /dev/null
test "$(json "$TMP/cb3.json" "'%.2f'%d['data']['total']")" = 58.00                          # média não entra no combo

# acompanhamento público
curl -fsS "${BASE}store/track/${ORDER_CODE}" > "$TMP/t.json"
test "$(json "$TMP/t.json" "d['data']['status']")" = received
adm -d '{"status":"preparing"}' "${BASE}orders/${ORDER_ID}/status" > /dev/null
curl -fsS "${BASE}store/track/${ORDER_CODE}" > "$TMP/t2.json"
test "$(json "$TMP/t2.json" "d['data']['status']")" = preparing

# painel: cardápio, preço único por tamanho, configurações e loja fechada
adm "${BASE}admin/catalog" > "$TMP/cat.json"; test "$(json "$TMP/cat.json" "len(d['data']['products'])")" -ge 9
adm -d '{"size_slug":"g","price":"52,90","category_id":"1"}' "${BASE}admin/bulk-price" > "$TMP/bulk.json"
test "$(json "$TMP/bulk.json" "d['data']['updated']")" -ge 9
adm -X PUT -d '{"store_open":"0"}' "${BASE}admin/settings" > /dev/null
test "$(post closed.json '{"customer":{"name":"E","phone":"31977775555"},"fulfillment":"pickup","payment_method":"pix","items":[{"flavors":[1],"size":"g"}]}')" = 423
adm -X PUT -d '{"store_open":"1"}' "${BASE}admin/settings" > /dev/null
adm -d '{"size_slug":"g","price":"49,99","category_id":"1"}' "${BASE}admin/bulk-price" > /dev/null
# sem login o painel recusa
test "$(curl -sS -o /dev/null -w '%{http_code}' "${BASE}admin/catalog")" = 401
test "$(curl -sS -o /dev/null -w '%{http_code}' -X PUT -H 'Content-Type: application/json' -d '{"store_open":"0"}' "${BASE}admin/settings")" = 401

echo "Store tests passed: catálogo, checkout, meio a meio, taxa, cupom, idempotência, acompanhamento, painel."
