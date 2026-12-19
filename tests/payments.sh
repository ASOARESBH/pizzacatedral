#!/usr/bin/env bash
# Mercado Pago (simulado com MP_FAKE=1): configuração no painel, Pix, cartão, webhook, pagamento na entrega.
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
j() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
code() { curl -sS -o "$TMP/last" -w '%{http_code}' "$@"; }
FAKE="storage/cache/mp_fake.json"

curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/l.json"
C="$(j "$TMP/l.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $C" "$@"; }

# Sem Mercado Pago configurado: só pagamento na entrega
curl -fsS "${BASE}store/bootstrap" > "$TMP/b0.json"
test "$(j "$TMP/b0.json" "d['data']['payments']['online']['pix']")" = False
test "$(code -H 'Content-Type: application/json' -d '{"customer":{"name":"A","phone":"31900000001","email":"a@a.com"},"fulfillment":"pickup","payment_method":"mp_pix","items":[{"flavors":[2],"size":"g"}]}' "${BASE}store/checkout")" = 422

# Configuração: token inválido é recusado; token válido fica mascarado e fora das configurações gerais
test "$(code -b "$TMP/c" -X PUT -H 'Content-Type: application/json' -H "X-CSRF-Token: $C" -d '{"mp_access_token":"abc"}' "${BASE}admin/mercadopago")" = 422
adm -X PUT -d '{"mp_enabled":"1","mp_access_token":"TEST-1234567890123456-121912-abcdefabcdefabcdefabcdefabcdef12-999","mp_public_key":"TEST-aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee","mp_webhook_secret":"segredo-webhook","mp_max_installments":"3"}' "${BASE}admin/mercadopago" > "$TMP/mp.json"
test "$(j "$TMP/mp.json" "d['data']['sandbox']")" = True
grep -q '•' "$TMP/mp.json"; ! grep -q 'abcdefabcdefabcdef' "$TMP/mp.json"
adm "${BASE}admin/settings" > "$TMP/st.json"; ! grep -q 'mp_access_token' "$TMP/st.json"
adm -X POST "${BASE}admin/mercadopago&action=test" > "$TMP/t.json"; test "$(j "$TMP/t.json" "d['data']['account']")" = LOJA_TESTE
curl -fsS "${BASE}store/bootstrap" > "$TMP/b1.json"
test "$(j "$TMP/b1.json" "d['data']['payments']['online']['card']")" = True
! grep -q 'TEST-1234567890' "$TMP/b1.json"        # Access Token nunca vai para a loja

# Pix: precisa de e-mail; gera QR Code; webhook aprova
test "$(code -H 'Content-Type: application/json' -d '{"customer":{"name":"Pix","phone":"31900000002"},"fulfillment":"pickup","payment_method":"mp_pix","items":[{"flavors":[2],"size":"g"}]}' "${BASE}store/checkout")" = 422
curl -fsS -H 'Content-Type: application/json' -d '{"customer":{"name":"Pix","phone":"31900000002","email":"pix@cliente.com"},"fulfillment":"pickup","payment_method":"mp_pix","items":[{"flavors":[2],"size":"g"}]}' "${BASE}store/checkout" > "$TMP/o1.json"
OC="$(j "$TMP/o1.json" "d['data']['code']")"
test "$(j "$TMP/o1.json" "d['data']['payment']['payment_status']")" = pending
j "$TMP/o1.json" "d['data']['payment']['pix']['qr_code']" | grep -q '^00020126'
MPID="$(j "$TMP/o1.json" "d['data']['payment']['id']")"
# webhook com assinatura errada é recusado
test "$(code -H 'x-signature: ts=1,v1=errado' -H 'x-request-id: r1' -H 'Content-Type: application/json' -d "{\"type\":\"payment\",\"data\":{\"id\":\"$MPID\"}}" "${BASE}payments/mercadopago&data.id=$MPID&type=payment")" = 401
# aprova no "Mercado Pago" e envia webhook assinado
python3 - "$FAKE" "$MPID" <<'PY'
import json,sys; f,i=sys.argv[1],sys.argv[2]; d=json.load(open(f)); d[i]['status']='approved'; d[i]['status_detail']='accredited'; json.dump(d,open(f,'w'))
PY
TS=1734600000; SIG=$(printf 'id:%s;request-id:r2;ts:%s;' "$MPID" "$TS" | openssl dgst -sha256 -hmac 'segredo-webhook' | awk '{print $2}')
curl -fsS -H "x-signature: ts=$TS,v1=$SIG" -H 'x-request-id: r2' -H 'Content-Type: application/json' -d "{\"type\":\"payment\",\"data\":{\"id\":\"$MPID\"}}" "${BASE}payments/mercadopago&data.id=$MPID&type=payment" > "$TMP/wh.json"
test "$(j "$TMP/wh.json" "d['data']['payment_status']")" = paid
curl -fsS "${BASE}store/payment/$OC" > "$TMP/ps.json"; test "$(j "$TMP/ps.json" "d['data']['payment_status']")" = paid

# Cartão: recusado → mensagem; tentar de novo aprovado; parcelas limitadas ao máximo configurado
curl -fsS -H 'Content-Type: application/json' -d '{"customer":{"name":"Card","phone":"31900000003"},"fulfillment":"pickup","payment_method":"mp_card","items":[{"flavors":[2],"size":"g"}]}' "${BASE}store/checkout" > "$TMP/o2.json"
OC2="$(j "$TMP/o2.json" "d['data']['code']")"
test "$(j "$TMP/o2.json" "d['data']['payment']['need_card']")" = True
curl -fsS -H 'Content-Type: application/json' -d '{"method":"mp_card","card":{"token":"recusar","payment_method_id":"master","installments":1,"payer":{"email":"c@c.com"}}}' "${BASE}store/payment/$OC2" > "$TMP/c1.json"
test "$(j "$TMP/c1.json" "d['data']['payment_status']")" = failed
grep -q 'limite insuficiente' "$TMP/c1.json"
curl -fsS -H 'Content-Type: application/json' -d '{"method":"mp_card","card":{"token":"approved","payment_method_id":"master","installments":12,"payer":{"email":"c@c.com","identification":{"type":"CPF","number":"12345678909"}}}}' "${BASE}store/payment/$OC2" > "$TMP/c2.json"
test "$(j "$TMP/c2.json" "d['data']['payment_status']")" = paid
python3 -c "import json;d=json.load(open('$FAKE'));print(max(v.get('installments',0) for v in d.values()))" | grep -qx 3

# Trocar para pagar na entrega (ex.: cliente desistiu do Pix)
curl -fsS -H 'Content-Type: application/json' -d '{"customer":{"name":"Troca","phone":"31900000004","email":"t@t.com"},"fulfillment":"pickup","payment_method":"mp_pix","items":[{"flavors":[2],"size":"m"}]}' "${BASE}store/checkout" > "$TMP/o3.json"
OC3="$(j "$TMP/o3.json" "d['data']['code']")"; OID3="$(j "$TMP/o3.json" "d['data']['id']")"
curl -fsS -H 'Content-Type: application/json' -d '{"method":"cash"}' "${BASE}store/payment/$OC3" > "$TMP/d.json"
test "$(j "$TMP/d.json" "d['data']['payment_status']")" = on_delivery
# Painel marca como pago ao receber
adm -d '{"payment_status":"paid"}' "${BASE}orders/$OID3/payment" > "$TMP/mk.json"; test "$(j "$TMP/mk.json" "d['data']['payment_status']")" = paid

# Pagamento na entrega direto no checkout
curl -fsS -H 'Content-Type: application/json' -d '{"customer":{"name":"Entrega","phone":"31900000005"},"fulfillment":"pickup","payment_method":"card","items":[{"flavors":[2],"size":"p"}]}' "${BASE}store/checkout" > "$TMP/o4.json"
test "$(j "$TMP/o4.json" "d['data']['payment']['payment_status']")" = on_delivery

adm -X PUT -d '{"mp_enabled":"0"}' "${BASE}admin/mercadopago" > /dev/null
echo "Payment tests passed: configuração protegida, Pix + webhook assinado, cartão recusado/aprovado, parcelas, troca para entrega, baixa manual."
