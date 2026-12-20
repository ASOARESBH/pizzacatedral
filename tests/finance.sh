#!/usr/bin/env bash
# Financeiro e relatórios: vendas, despesas, conciliação, entregas, maquininha e entregadores por dia, semana, mês ou período.
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
sql() { php -r 'require "src/bootstrap.php"; db()->exec($argv[1]);' "$1"; }
fail() { echo "falhou: $*" >&2; exit 1; }

test "$(curl -sS -o /dev/null -w '%{http_code}' "${BASE}finance/report")" = 401 || fail sem login
curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
code() { local f="$1"; shift; adm -o "$TMP/$f" -w '%{http_code}' "$@"; }
manual() { adm -o "$TMP/$1.json" -d "{\"channel\":\"balcao\",\"customer\":{\"name\":\"Fin $1\",\"phone\":\"3194444000$2\"},\"fulfillment\":\"pickup\",\"payment_method\":\"$4\",\"items\":[{\"flavors\":[1],\"size\":\"$3\"}]}" "${BASE}orders/manual"; json "$TMP/$1.json" "d['data']['id']"; }

# Um ano no passado para não misturar com os pedidos dos outros testes (semana de seg 09/11 a dom 15/11).
Y=2025
adm "${BASE}finance/report" > /dev/null   # cria as tabelas novas, se preciso
php -r 'require "src/bootstrap.php"; drivers_schema(); $p = db(); $w = "SELECT id FROM orders WHERE created_at LIKE '"'"'2025-11-%'"'"'";
  $p->exec("DELETE FROM order_item_addons WHERE order_item_id IN (SELECT id FROM order_items WHERE order_id IN (SELECT id FROM ($w) x))");
  foreach (["deliveries", "payments", "order_items", "coupon_redemptions"] as $t) $p->exec("DELETE FROM $t WHERE order_id IN (SELECT id FROM ($w) x)");
  $p->exec("DELETE FROM orders WHERE id IN (SELECT id FROM ($w) x)"); $p->exec("DELETE FROM expenses WHERE expense_date LIKE '"'"'2025-11-%'"'"'"); $p->exec("DELETE FROM finance_reconciliations WHERE business_date LIKE '"'"'2025-11-%'"'"'");'   # repetível
A="$(manual a 1 g cash)"   # 49,99 dinheiro, 10/11 15h local
B="$(manual b 2 p card)"   # 35,00 cartão, 10/11 23h30 local (já é dia 11 em UTC)
C="$(manual c 3 m card)"   # 43,00 cartão, cancelado
D="$(manual d 4 g card)"   # 49,99 cartão, 11/11 05h local (dia seguinte)
P="$(manual p 5 m cash)"   # Pix online não pago: não é venda
sql "UPDATE orders SET created_at='$Y-11-10 18:00:00' WHERE id=$A"
sql "UPDATE orders SET created_at='$Y-11-11 02:30:00', delivery_fee=7, total=total+7 WHERE id=$B"
sql "UPDATE orders SET created_at='$Y-11-10 19:00:00', status='cancelled' WHERE id=$C"
sql "UPDATE orders SET created_at='$Y-11-11 08:00:00' WHERE id=$D"
sql "UPDATE orders SET created_at='$Y-11-10 20:00:00', payment_method='mp_pix', payment_status='pending' WHERE id=$P"
adm -d '{"payment_status":"paid"}' "${BASE}orders/$A/payment" > /dev/null

# Entregador e entrega do pedido B (aceite 22h05, entrega 22h25 local = TMA 20 min)
sql "INSERT INTO drivers(tenant_id,name,phone,status,active,created_at,updated_at) VALUES(1,'Fin Entregador','31900001111','available',1,'$Y-11-01 00:00:00','$Y-11-01 00:00:00')"
DRV="$(php -r 'require "src/bootstrap.php"; echo db()->query("SELECT MAX(id) FROM drivers")->fetchColumn();')"
sql "INSERT INTO deliveries(tenant_id,order_id,driver_id,status,assigned_at,accepted_at,delivered_at,driver_fee,created_at,updated_at) VALUES(1,$B,$DRV,'delivered','$Y-11-11 01:00:00','$Y-11-11 01:05:00','$Y-11-11 01:25:00',6.5,'$Y-11-11 01:00:00','$Y-11-11 01:25:00')"

# Despesas
test "$(code e0.json -d '{"expense_date":"","category":"Insumos","description":"x","amount":"10"}' "${BASE}finance/expenses")" = 422 || fail despesa sem data
test "$(code e1.json -d "{\"expense_date\":\"$Y-11-10\",\"category\":\"Insumos\",\"description\":\"Muçarela\",\"supplier\":\"Laticínio\",\"amount\":\"100,50\",\"payment_method\":\"pix\",\"status\":\"paid\"}" "${BASE}finance/expenses")" = 201 || { cat "$TMP/e1.json"; fail despesa; }
E1="$(json "$TMP/e1.json" "d['data']['id']")"
test "$(code e2.json -d "{\"expense_date\":\"$Y-11-12\",\"category\":\"Entregadores\",\"description\":\"Diária\",\"amount\":\"20\",\"status\":\"pending\"}" "${BASE}finance/expenses")" = 201 || fail despesa 2
test "$(code e3.json -d "{\"expense_date\":\"$Y-11-13\",\"category\":\"Outros\",\"description\":\"Apagar\",\"amount\":\"5\"}" "${BASE}finance/expenses")" = 201 || fail despesa 3
test "$(code x.json -X PUT -d "{\"expense_date\":\"$Y-11-10\",\"category\":\"Insumos\",\"description\":\"Muçarela 10 kg\",\"amount\":\"100.00\",\"payment_method\":\"pix\"}" "${BASE}finance/expenses/$E1")" = 200 || fail editar
test "$(code x.json -X DELETE "${BASE}finance/expenses/$(json "$TMP/e3.json" "d['data']['id']")")" = 200 || fail excluir

# Conciliação e taxa da maquininha
test "$(code x.json -X PUT -d "{\"date\":\"$Y-11-10\",\"method\":\"card\",\"counted\":\"40,00\",\"notes\":\"extrato\"}" "${BASE}finance/reconciliation")" = 200 || fail conciliacao
test "$(code x.json -X PUT -d "{\"date\":\"$Y-11-10\",\"method\":\"cash\",\"counted\":\"49.99\"}" "${BASE}finance/reconciliation")" = 200 || fail conciliacao 2
test "$(code x.json -X PUT -d '{"fee_percent":"2,5"}' "${BASE}finance/card-fee")" = 200 || fail taxa

adm "${BASE}finance/report&period=day&date=$Y-11-10" > "$TMP/day.json"
adm "${BASE}finance/report&period=week&date=$Y-11-12" > "$TMP/week.json"
adm "${BASE}finance/report&period=month&date=$Y-11-20" > "$TMP/month.json"
adm "${BASE}finance/report&period=custom&from=$Y-11-11&to=$Y-11-10" > "$TMP/custom.json"
python3 - "$TMP" <<'PY'
import json,sys
t=sys.argv[1]; L=lambda n: json.load(open(f"{t}/{n}.json"))['data']
near=lambda a,b: abs(a-b)<0.005
d=L('day'); s=d['summary']
assert d['period']['from']==d['period']['to']=='2025-11-10', d['period']
assert d['period']['start']=='2025-11-10 07:00:00' and d['period']['end']=='2025-11-11 07:00:00', d['period']
assert s['orders']==2 and near(s['revenue'],49.99+42.00), s          # A + B (35 + 7 de entrega)
assert near(s['delivery_fees'],7) and near(s['received'],49.99) and near(s['to_receive'],42.00), s
assert s['cancelled_orders']==1 and s['not_completed_orders']==1, s
assert near(s['expenses'],100.00) and near(s['result'],91.99-100.00), s
m={x['method']:x for x in d['sales']['by_method']}; assert near(m['card']['total'],42) and near(m['cash']['received'],49.99)
rec={x['method']:x for x in d['reconciliation']['rows']}
assert rec['card']['state']=='divergent' and near(rec['card']['difference'],-2.00), rec['card']
assert rec['cash']['state']=='ok', rec['cash']
assert [o['id'] for o in d['reconciliation']['pending_payments']]==[x['id'] for x in d['sales']['orders'] if x['payment_method']=='card' and x['counts']]
c=d['card']; assert c['fee_percent']==2.5 and near(c['summary']['gross'],42) and near(c['summary']['fee'],1.05) and near(c['summary']['net'],40.95) and near(c['summary']['counted'],40), c['summary']
dl=d['deliveries']['summary']; assert dl['deliveries']==1 and near(dl['fees_charged'],7) and near(dl['driver_cost'],6.5) and near(dl['result'],0.5) and dl['avg_tma_min']==20.0, dl
dr=d['drivers']['rows']; assert len(dr)==1 and dr[0]['name']=='Fin Entregador' and near(dr[0]['fees_to_pay'],6.5) and dr[0]['avg_tma_min']==20.0 and near(dr[0]['card_collected'],42), dr
assert sum(p['quantity'] for p in d['products'])==2, d['products']
w=L('week'); s=w['summary']
assert w['period']['from']=='2025-11-10' and w['period']['to']=='2025-11-16', w['period']   # 10/11/2025 é segunda
assert s['orders']==3 and near(s['revenue'],91.99+49.99) and near(s['expenses'],120.00), s
assert len(w['by_day'])==7 and w['by_day'][1]['orders']==1
assert near(w['deliveries']['summary']['other_expenses'],20) and near(w['deliveries']['summary']['total_cost'],26.5)
assert len(w['expenses']['items'])==2 and near(w['expenses']['summary']['pending'],20)
mo=L('month'); assert mo['period']['from']=='2025-11-01' and mo['period']['to']=='2025-11-30' and near(mo['summary']['revenue'],141.98)
cu=L('custom'); assert cu['period']['from']=='2025-11-10' and cu['period']['to']=='2025-11-11' and cu['summary']['orders']==3
PY

# Apagar a conferência volta para "não conferido"
adm -X PUT -d "{\"date\":\"$Y-11-10\",\"method\":\"cash\",\"counted\":\"\"}" "${BASE}finance/reconciliation" > /dev/null
adm "${BASE}finance/report&period=day&date=$Y-11-10" > "$TMP/day2.json"
test "$(json "$TMP/day2.json" "[x['state'] for x in d['data']['reconciliation']['rows'] if x['method']=='cash'][0]")" = unchecked || fail desfazer conferencia

# CSV (Excel pt-BR: BOM, ponto e vírgula e vírgula decimal)
for sec in summary sales expenses reconciliation deliveries card drivers products; do
  adm -D "$TMP/h" "${BASE}finance/report&period=week&date=$Y-11-12&format=csv&section=$sec" > "$TMP/$sec.csv"
  grep -qi 'text/csv' "$TMP/h" || fail "csv $sec"
  head -c 3 "$TMP/$sec.csv" | od -An -tx1 | grep -q 'ef bb bf' || fail "bom $sec"
done
grep -q '100,00' "$TMP/expenses.csv" || fail csv despesas
grep -q '"Fin Entregador";1;1;1;20;6,50' "$TMP/drivers.csv" || { cat "$TMP/drivers.csv"; fail csv entregadores; }
grep -q 'Muçarela 10 kg' "$TMP/expenses.csv" || fail csv acento
test "$(code x.json "${BASE}finance/report&period=custom&from=2020-01-01&to=2025-01-01")" = 422 || fail periodo longo
echo "finance ok"
