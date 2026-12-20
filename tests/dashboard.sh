#!/usr/bin/env bash
# Visão geral: faturamento, entregues e ticket do dia de operação no fuso da loja (datas do banco em UTC).
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
sql() { php -r 'require "src/bootstrap.php"; db()->exec($argv[1]);' "$1"; }   # mesmo banco do .env (SQLite ou MySQL)
shift_utc() { python3 -c "import datetime,sys;print((datetime.datetime.fromisoformat(sys.argv[1])+datetime.timedelta(minutes=int(sys.argv[2]))).strftime('%Y-%m-%d %H:%M:%S'))" "$1" "$2"; }

# 1) Regra do dia de operação (America/Sao_Paulo, vira às 04h)
php -r 'require "src/bootstrap.php";
  $c = fn($local) => business_day((new DateTimeImmutable($local, new DateTimeZone("America/Sao_Paulo")))->getTimestamp());
  $d = $c("2026-12-19 22:30"); assert_ok($d["date"] === "2026-12-19" && $d["start"] === "2026-12-19 07:00:00" && $d["end"] === "2026-12-20 07:00:00", "22h30");
  $d = $c("2026-12-20 00:40"); assert_ok($d["date"] === "2026-12-19", "00h40 continua no dia anterior");
  $d = $c("2026-12-20 04:00"); assert_ok($d["date"] === "2026-12-20", "04h vira o dia");
  assert_ok(business_date_of("2026-12-20 01:30:00") === "2026-12-19", "22h30 local gravado em UTC");
  function assert_ok($ok, $m) { if (!$ok) { fwrite(STDERR, "falhou: $m\n"); exit(1); } }'

curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
manual() { adm -o "$TMP/$1.json" -d "{\"channel\":\"balcao\",\"customer\":{\"name\":\"Dash $1\",\"phone\":\"3193333000$2\"},\"fulfillment\":\"pickup\",\"payment_method\":\"cash\",\"items\":[{\"flavors\":[1],\"size\":\"$3\"}]}" "${BASE}orders/manual"; json "$TMP/$1.json" "d['data']['id']"; }

adm "${BASE}dashboard" > "$TMP/d0.json"
R0="$(json "$TMP/d0.json" "d['data']['stats']['revenue_today']")"; N0="$(json "$TMP/d0.json" "d['data']['stats']['orders_today']")"
E0="$(json "$TMP/d0.json" "d['data']['stats']['delivered_today']")"
START="$(json "$TMP/d0.json" "d['data']['business_day']['start']")"; END="$(json "$TMP/d0.json" "d['data']['business_day']['end']")"

A="$(manual a 1 g)"   # 49,99 hoje
B="$(manual b 2 p)"   # 35,00 feito no fim da noite (depois das 21h = outro dia em UTC)
C="$(manual c 3 m)"   # 43,00 cancelado
Y="$(manual y 4 g)"   # 49,99 de ontem, entregue hoje
sql "UPDATE orders SET created_at='$(shift_utc "$END" -10)' WHERE id=$B"
sql "UPDATE orders SET created_at='$(shift_utc "$START" -30)' WHERE id=$Y"
adm -d '{"status":"cancelled"}' "${BASE}orders/$C/status" > /dev/null
adm -d '{"status":"delivered"}' "${BASE}orders/$Y/status" > /dev/null
adm -d '{"status":"delivered"}' "${BASE}orders/$A/status" > /dev/null

# Pix online abandonado (aguardando pagamento) não é venda
P="$(manual p 5 g)"; sql "UPDATE orders SET payment_method='mp_pix', payment_status='pending' WHERE id=$P"
# Pix online pago é venda
Q="$(manual q 6 p)"; sql "UPDATE orders SET payment_method='mp_pix', payment_status='paid' WHERE id=$Q"

adm "${BASE}dashboard" > "$TMP/d1.json"
st() { json "$TMP/d1.json" "d['data']['stats']['$1']"; }
python3 - "$R0" "$(st revenue_today)" "$N0" "$(st orders_today)" "$E0" "$(st delivered_today)" "$(st average_ticket)" "$(st cancelled_today)" <<'PY'
import sys
r0,r1,n0,n1,e0,e1,tk,canc = sys.argv[1:]
r0,r1,tk = float(r0),float(r1),float(tk); n0,n1,e0,e1,canc = int(n0),int(n1),int(e0),int(e1),int(canc)
assert abs((r1-r0) - (49.99+35.00+35.00)) < 0.005, ("faturamento", r0, r1)   # A + B + Q
assert n1-n0 == 3, ("pedidos no faturamento", n0, n1)
assert e1-e0 == 2, ("entregues hoje pela hora da entrega", e0, e1)          # A e Y
assert abs(tk - round(r1/n1, 2)) < 0.005, ("ticket = faturamento / pedidos", tk, r1, n1)
assert canc >= 1
PY

# Pedidos recentes trazem origem e pagamento (antes a coluna Pagamento ficava "—" e tudo parecia Online)
test "$(json "$TMP/d1.json" "[o for o in d['data']['latest_orders'] if o['id']==$Q][0]['payment_status']")" = paid
test "$(json "$TMP/d1.json" "[o for o in d['data']['latest_orders'] if o['id']==$Q][0]['source']")" = manual

# Relatório de vendas por dia usa o mesmo dia de operação e a mesma regra
adm "${BASE}reports&type=sales" > "$TMP/r.json"
DAY="$(json "$TMP/d1.json" "d['data']['business_day']['date']")"
test "$(json "$TMP/r.json" "'%.2f' % [x for x in d['data']['rows'] if x['day']=='$DAY'][0]['revenue']")" = "$(python3 -c "print('%.2f' % $(st revenue_today))")"
echo "dashboard ok"
