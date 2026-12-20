#!/usr/bin/env bash
# Horário de funcionamento: dias e horas por dia da semana, texto na loja, bloqueio fora do horário e "aceitar pedidos fora do horário".
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }

curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
put() { adm -X PUT -d "$1" "${BASE}admin/settings" > /dev/null; }
boot() { curl -fsS "${BASE}store/bootstrap" > "$TMP/boot.json"; }
ORDER='{"customer":{"name":"Cliente Horario","phone":"31977771234"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[1],"size":"g"}]}'
checkout() { curl -sS -o "$TMP/$1" -w '%{http_code}' -H 'Content-Type: application/json' -d "$ORDER" "${BASE}store/checkout"; }
week() { python3 -c "import json,sys;o,s,e=sys.argv[1:];print(json.dumps(json.dumps({str(d):{'open':o[d]=='1','start':s,'end':e} for d in range(7)})))" "$@"; }

# desligado: loja segue só o "Loja aberta para pedidos"
put '{"store_open":"1","business_hours_enabled":"0","accept_outside_hours":"0","order_minimum":"0"}'
boot; test "$(json "$TMP/boot.json" "d['data']['hours']['enabled']")" = False
test "$(checkout o0.json)" = 201

# texto para o cliente: segunda fechada, terça a domingo 18h às 00h (passa da meia-noite)
put "{\"business_hours_enabled\":\"1\",\"business_hours\":$(week 1011111 18:00 00:00)}"
boot
test "$(json "$TMP/boot.json" "d['data']['hours']['summary']")" = 'Ter a Dom, 18h às 00h'
test "$(json "$TMP/boot.json" "d['data']['settings']['opening_hours']")" = 'Ter a Dom, 18h às 00h'
test "$(json "$TMP/boot.json" "'schedule' in d['data']['hours']")" = False

# todos os dias fechados e sem aceitar fora do horário: recusa ao finalizar com o aviso e o horário da loja
put "{\"business_hours\":$(week 0000000 18:00 23:30)}"
boot
test "$(json "$TMP/boot.json" "d['data']['hours']['open_now']")" = False
test "$(json "$TMP/boot.json" "d['data']['hours']['can_order']")" = False
test "$(checkout o1.json)" = 423
json "$TMP/o1.json" "d['error']['message']" | grep -q 'Estamos fora do horário de atendimento.'
test "$(json "$TMP/o1.json" "d['error']['details']['outside_hours']")" = True

# só amanhã às 03h: avisa quando retorna
TOMORROW="$(TZ=America/Sao_Paulo python3 -c "import datetime;print((datetime.datetime.now().isoweekday()+1)%7)")"
DAYS="$(python3 -c "print(''.join('1' if d==$TOMORROW else '0' for d in range(7)))")"
put "{\"business_hours\":$(week "$DAYS" 03:00 05:00)}"
test "$(checkout o2.json)" = 423
json "$TMP/o2.json" "d['error']['message']" | grep -q 'Retornaremos amanhã às 03h.'
test "$(json "$TMP/o2.json" "d['error']['details']['next_open']")" = 'amanhã às 03h'

# o pedido manual no painel continua liberado fora do horário
code=$(adm -o "$TMP/m.json" -w '%{http_code}' -d '{"channel":"balcao","customer":{"name":"Balcao"},"fulfillment":"pickup","payment_method":"cash","items":[{"flavors":[1],"size":"g"}]}' "${BASE}orders/manual")
test "$code" = 201 || { cat "$TMP/m.json"; exit 1; }

# marcado "aceitar pedidos fora do horário": o cliente consegue finalizar
put '{"accept_outside_hours":"1"}'
boot; test "$(json "$TMP/boot.json" "d['data']['hours']['can_order']")" = True
test "$(checkout o3.json)" = 201

# aberto 24h (fechamento = abertura): dentro do horário mesmo sem aceitar fora
put "{\"accept_outside_hours\":\"0\",\"business_hours\":$(week 1111111 00:00 00:00)}"
boot; test "$(json "$TMP/boot.json" "d['data']['hours']['open_now']")" = True
test "$(checkout o4.json)" = 201

# "Loja aberta para pedidos" desmarcado continua fechando a loja, mesmo dentro do horário
put '{"store_open":"0"}'
test "$(checkout o5.json)" = 423
json "$TMP/o5.json" "d['error']['message']" | grep -qv 'horário'

# o painel vê a situação calculada
adm "${BASE}admin/settings" > "$TMP/st.json"
test "$(json "$TMP/st.json" "d['data']['hours_status']['summary']")" = 'Seg a Dom, 00h às 00h'

put '{"store_open":"1","business_hours_enabled":"0","accept_outside_hours":"0"}'
echo "store_hours ok"
