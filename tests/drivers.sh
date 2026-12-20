#!/usr/bin/env bash
# Plataforma dos entregadores: cadastro, código por e-mail, online/offline, liberação, aceite (TMA), fila automática e turno.
# Servidor de teste com MAIL_FAKE=1 (e-mails gravados em storage/logs/mail-outbox.json, ignorado em produção).
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
OUTBOX="$(dirname "$0")/../storage/logs/mail-outbox.json"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
json() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
last_mail() { python3 -c "import json,sys,re;m=json.load(open('$OUTBOX'))[-1];print(m['to'] if sys.argv[1]=='to' else re.search(r'\b(\d{6})\b',m['text']).group(1))" "$1"; }
fail() { echo "FALHOU: $*"; exit 1; }

curl -fsS -c "$TMP/adm" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/login.json"
CSRF="$(json "$TMP/login.json" "d['data']['csrf_token']")"
adm() { local out="$1"; shift; curl -sS -o "$TMP/$out" -w '%{http_code}' -b "$TMP/adm" -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" "$@"; }
# app do entregador: $1 = pote de cookies, $2 = arquivo de saída
drv() { local jar="$1" out="$2"; shift 2; curl -sS -o "$TMP/$out" -w '%{http_code}' -b "$TMP/$jar" -c "$TMP/$jar" -H 'Content-Type: application/json' -H 'X-Driver-App: 1' "$@"; }
order() { curl -sS -o "$TMP/$1" -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"Cliente $1\",\"phone\":\"3197000$2\",\"email\":\"c$2@teste.com\"},\"fulfillment\":\"${3:-delivery}\",\"address\":{\"street\":\"Rua das Flores\",\"number\":\"$2\",\"neighborhood\":\"Jardim Guanabara\",\"complement\":\"apto 2\"},\"payment_method\":\"cash\",\"change_for\":\"100\",\"items\":[{\"flavors\":[1],\"size\":\"g\"}]}" "${BASE}store/checkout"; json "$TMP/$1" "d['data']['id']"; }

adm a.json -d '{"name":"Jardim Guanabara","delivery_fee":"7","minimum_order":"0"}' "${BASE}admin/delivery-areas" > /dev/null
adm cfg0.json -X PUT -d '{"driver_dispatch_mode":"manual","driver_auto_release":"0","driver_shift_enabled":"0","driver_fee_mode":"delivery_fee"}' "${BASE}admin/driver-panel/config" > /dev/null

# --- cadastro pelo painel ---
test "$(adm d1.json -d '{"name":"Ana Entregadora","cpf":"529.982.247-25","phone":"(31) 98888-0001","email":"ana@teste.com"}' "${BASE}admin/driver-panel")" = 201 || { cat "$TMP/d1.json"; fail cadastro A; }
ANA="$(json "$TMP/d1.json" "d['data']['id']")"
test "$(adm d2.json -d '{"name":"Beto Motoboy","cpf":"111.444.777-35","phone":"31988880002","email":"beto@teste.com"}' "${BASE}admin/driver-panel")" = 201 || fail cadastro B
BETO="$(json "$TMP/d2.json" "d['data']['id']")"
test "$(adm bad.json -d '{"name":"Cpf Errado","cpf":"123.456.789-00","phone":"31988880009","email":"x@teste.com"}' "${BASE}admin/driver-panel")" = 422 || fail cpf invalido
test "$(adm dup.json -d '{"name":"Repetido","phone":"5531988880001","email":"y@teste.com"}' "${BASE}admin/driver-panel")" = 409 || fail celular repetido

# --- app: proteções e cadastro desconhecido ---
test "$(drv x me.json "${BASE}driver/me")" = 200; test "$(json "$TMP/me.json" "d['data']['driver']")" = None
test "$(curl -sS -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' -d '{"phone":"31988880001"}' "${BASE}driver/start")" = 400 || fail sem cabecalho do app
test "$(drv x s0.json -d '{"phone":"31911112222"}' "${BASE}driver/start")" = 404 || fail celular desconhecido
test "$(drv x r0.json -d '{"name":"Carlos Novo","cpf":"390.533.447-05","phone":"31977776666","email":"carlos@teste.com"}' "${BASE}driver/register")" = 200
test "$(json "$TMP/r0.json" "d['data']['step']")" = pending || fail cadastro novo pendente
test "$(drv x s1.json -d '{"phone":"31977776666"}' "${BASE}driver/start")" = 403 || fail pendente nao entra
adm p.json "${BASE}admin/driver-panel" > /dev/null
CARLOS="$(json "$TMP/p.json" "[x['id'] for x in d['data']['drivers'] if x['name']=='Carlos Novo'][0]")"
test "$(json "$TMP/p.json" "[x['pending'] for x in d['data']['drivers'] if x['id']==$CARLOS][0]")" = True

# --- 1º acesso: só o CPF bate → código vai para o e-mail do cadastro, não para o digitado ---
test "$(drv ana r1.json -d '{"name":"Ana","cpf":"52998224725","phone":"31900000000","email":"outro@teste.com"}' "${BASE}driver/register")" = 200 || { cat "$TMP/r1.json"; fail register A; }
test "$(json "$TMP/r1.json" "d['data']['step']")" = code
test "$(last_mail to)" = ana@teste.com || fail codigo para email cadastrado
CODE="$(last_mail code)"
test "$(drv ana r2.json -d '{"phone":"31988880001"}' "${BASE}driver/start")" = 429 || fail reenvio imediato bloqueado
WRONG=$([ "$CODE" = 000000 ] && echo 111111 || echo 000000)
test "$(drv ana v0.json -d "{\"phone\":\"31988880001\",\"code\":\"$WRONG\"}" "${BASE}driver/verify")" = 422 || fail codigo errado
test "$(drv ana v1.json -d "{\"phone\":\"(31) 98888-0001\",\"code\":\"$CODE\"}" "${BASE}driver/verify")" = 200 || { cat "$TMP/v1.json"; fail verify A; }
test "$(json "$TMP/v1.json" "d['data']['driver']['id']")" = "$ANA"
test "$(drv ana v2.json -d "{\"phone\":\"31988880001\",\"code\":\"$CODE\"}" "${BASE}driver/verify")" = 422 || fail codigo reutilizado

# Beto inicia turno pelo celular
test "$(drv beto s2.json -d '{"phone":"31988880002"}' "${BASE}driver/start")" = 200 || { cat "$TMP/s2.json"; fail start B; }
drv beto v3.json -d "{\"phone\":\"31988880002\",\"code\":\"$(last_mail code)\"}" "${BASE}driver/verify" > /dev/null
test "$(json "$TMP/v3.json" "d['data']['driver']['name']")" = "Beto Motoboy"

# --- distribuição manual: vincular mostra como "aguardando liberação"; liberar permite aceitar sem endereço; aceitar mostra endereço e começa o TMA ---
O1="$(order o1.json 1001)"
adm dp.json "${BASE}admin/dispatch" > /dev/null
test "$(json "$TMP/dp.json" "any(o['id']==$O1 for o in d['data']['orders'])")" = True
test "$(json "$TMP/dp.json" "sum(1 for x in d['data']['drivers'] if x['online'])")" = 2
test "$(adm as.json -d "{\"driver_id\":$ANA}" "${BASE}admin/dispatch/$O1/assign")" = 200 || { cat "$TMP/as.json"; fail assign; }
drv ana l0.json "${BASE}driver/deliveries" > /dev/null
test "$(json "$TMP/l0.json" "len(d['data']['deliveries'])")" = 1 || fail vinculado aparece para o entregador
test "$(json "$TMP/l0.json" "d['data']['deliveries'][0]['status']")" = assigned
test "$(json "$TMP/l0.json" "d['data']['deliveries'][0]['address']")" = None || fail endereco escondido antes da liberacao
L0="$(json "$TMP/l0.json" "d['data']['deliveries'][0]['id']")"
test "$(drv ana x0.json -d '{}' "${BASE}driver/deliveries/$L0/accept")" != 200 || fail aceitar antes de liberar
test "$(adm rl.json -d '{}' "${BASE}admin/dispatch/$O1/release")" = 200 || fail release
drv ana l1.json "${BASE}driver/deliveries" > /dev/null
test "$(json "$TMP/l1.json" "d['data']['deliveries'][0]['status']")" = released
test "$(json "$TMP/l1.json" "d['data']['deliveries'][0]['address']")" = None || fail endereco escondido antes do aceite
test "$(json "$TMP/l1.json" "'%.2f'%d['data']['deliveries'][0]['driver_fee']")" = "$(json "$TMP/o1.json" "'%.2f'%d['data']['delivery_fee']")" # taxa do pedido
test "$(json "$TMP/l1.json" "'%.2f'%d['data']['deliveries'][0]['collect']['change_for']")" = 100.00
DEL="$(json "$TMP/l1.json" "d['data']['deliveries'][0]['id']")"
test "$(drv beto x.json -d '{}' "${BASE}driver/deliveries/$DEL/accept")" = 404 || fail outro entregador nao aceita
test "$(drv ana ac.json -d '{}' "${BASE}driver/deliveries/$DEL/accept")" = 200
test "$(json "$TMP/ac.json" "'Rua das Flores' in d['data']['deliveries'][0]['address']['line']")" = True
test "$(json "$TMP/ac.json" "d['data']['deliveries'][0]['address']['google_maps'].startswith('https://www.google.com/maps/dir/')")" = True
test "$(json "$TMP/ac.json" "d['data']['deliveries'][0]['address']['waze'].startswith('https://waze.com/ul?')")" = True
test "$(json "$TMP/ac.json" "d['data']['deliveries'][0]['accepted_at'] is not None")" = True
adm st.json "${BASE}orders/$O1" > /dev/null; test "$(json "$TMP/st.json" "d['data']['status']")" = out_for_delivery
test "$(drv ana lo.json -d '{}' "${BASE}driver/logout")" = 409 || fail sair com entrega em rota
test "$(drv ana dv.json -d '{}' "${BASE}driver/deliveries/$DEL/delivered")" = 200
test "$(json "$TMP/dv.json" "d['data']['today']['count']")" = 1
adm st.json "${BASE}orders/$O1" > /dev/null; test "$(json "$TMP/st.json" "d['data']['status']")" = delivered

# --- rota sugerida: todas as vinculadas aparecem, da mais perto da loja para a mais longe ---
adm org.json -X PUT -d '{"delivery_origin_lat":"-19.8563","delivery_origin_lng":"-43.9312"}' "${BASE}admin/settings" > /dev/null
street_order() { curl -sS -o "$TMP/$1" -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"Cliente $3\",\"phone\":\"3197000$2\"},\"fulfillment\":\"delivery\",\"address\":{\"street\":\"Rua $3\",\"number\":\"$2\",\"neighborhood\":\"Jardim Guanabara\"},\"payment_method\":\"cash\",\"items\":[{\"flavors\":[1],\"size\":\"g\"}]}" "${BASE}store/checkout"; json "$TMP/$1" "d['data']['id']"; }
OL="$(street_order ol.json 2103 Longe)"; OPT="$(street_order opt.json 2101 Perto)"; OM="$(street_order om.json 2102 Media)"
for O in $OL $OPT $OM; do test "$(adm x.json -d "{\"driver_id\":$ANA}" "${BASE}admin/dispatch/$O/assign")" = 200 || { cat "$TMP/x.json"; fail assign rota; }; done
adm x.json -d '{}' "${BASE}admin/dispatch/$OL/release" > /dev/null; adm x.json -d '{}' "${BASE}admin/dispatch/$OPT/release" > /dev/null
drv ana rt.json "${BASE}driver/deliveries" > /dev/null
test "$(json "$TMP/rt.json" "[x['order_id'] for x in d['data']['deliveries']]")" = "[$OPT, $OM, $OL]" || { cat "$TMP/rt.json"; fail ordem mais perto para mais longe; }
test "$(json "$TMP/rt.json" "[x['suggested'] for x in d['data']['deliveries']]")" = "[1, 2, 3]"
test "$(json "$TMP/rt.json" "[x['status'] for x in d['data']['deliveries']]")" = "['released', 'assigned', 'released']"
test "$(json "$TMP/rt.json" "d['data']['deliveries'][0]['distance_km'] < d['data']['deliveries'][2]['distance_km']")" = True
test "$(json "$TMP/rt.json" "d['data']['origin']['source']")" = taxa_de_entrega
test "$(json "$TMP/rt.json" "d['data']['route_url']")" = None || fail rota so com entregas aceitas
# o entregador escolhe: aceita primeiro a mais longe, depois a mais perto; a rota completa segue a ordem sugerida
DL="$(json "$TMP/rt.json" "d['data']['deliveries'][2]['id']")"; DP="$(json "$TMP/rt.json" "d['data']['deliveries'][0]['id']")"
test "$(drv ana x.json -d '{}' "${BASE}driver/deliveries/$DL/accept")" = 200 || fail escolher a mais longe
drv ana rt2.json -d '{}' "${BASE}driver/deliveries/$DP/accept" > /dev/null
test "$(json "$TMP/rt2.json" "'origin=-19.8563' in d['data']['route_url'] and 'Rua%20Perto' in d['data']['route_url'].split('waypoints=')[1] and 'Rua%20Longe' in d['data']['route_url'].split('destination=')[1].split('&')[0]")" = True || { cat "$TMP/rt2.json"; fail link da rota completa; }
drv ana x.json -d '{}' "${BASE}driver/deliveries/$DP/delivered" > /dev/null; drv ana x.json -d '{}' "${BASE}driver/deliveries/$DL/delivered" > /dev/null
adm x.json -d '{}' "${BASE}admin/dispatch/$OM/unassign" > /dev/null

# retirada no local não vai para entregador
OP="$(order op.json 1009 pickup)"
test "$(adm pk.json -d "{\"driver_id\":$ANA}" "${BASE}admin/dispatch/$OP/assign")" = 422 || fail retirada

# --- fila automática + liberação automática: pedido pronto é distribuído em rodízio ---
adm cfg.json -X PUT -d '{"driver_dispatch_mode":"auto","driver_auto_release":"1"}' "${BASE}admin/driver-panel/config" > /dev/null
O2="$(order o2.json 1002)"; O3="$(order o3.json 1003)"
adm s.json -d '{"status":"ready"}' "${BASE}orders/$O2/status" > /dev/null
adm s.json -d '{"status":"ready"}' "${BASE}orders/$O3/status" > /dev/null
drv ana la.json "${BASE}driver/deliveries" > /dev/null; drv beto lb.json "${BASE}driver/deliveries" > /dev/null
test "$(json "$TMP/la.json" "len(d['data']['deliveries'])")" = 1 || { cat "$TMP/la.json"; fail rodizio A; }
test "$(json "$TMP/lb.json" "len(d['data']['deliveries'])")" = 1 || fail rodizio B
test "$(json "$TMP/la.json" "d['data']['deliveries'][0]['status']")" = released
# Ana sai sem aceitar: a entrega volta e a fila passa para o Beto
ANA_ORDER="$(json "$TMP/la.json" "d['data']['deliveries'][0]['order_id']")"
test "$(drv ana lo2.json -d '{}' "${BASE}driver/logout")" = 200
test "$(drv ana me2.json "${BASE}driver/deliveries")" = 401 || fail offline exige novo codigo
adm dp2.json "${BASE}admin/dispatch" > /dev/null
test "$(json "$TMP/dp2.json" "[o['delivery']['driver_id'] for o in d['data']['orders'] if o['id']==$ANA_ORDER][0]")" = "$BETO" || fail redistribuicao

# --- turno: fora do horário ninguém entra; quem está em rota termina e depois sai sozinho ---
drv beto lb2.json "${BASE}driver/deliveries" > /dev/null
B1="$(json "$TMP/lb2.json" "d['data']['deliveries'][0]['id']")"
drv beto acb.json -d '{}' "${BASE}driver/deliveries/$B1/accept" > /dev/null
H=$(TZ=America/Sao_Paulo date -d '+3 hours' +%H:00); H2=$(TZ=America/Sao_Paulo date -d '+4 hours' +%H:00)
adm cfg2.json -X PUT -d "{\"driver_shift_enabled\":\"1\",\"driver_shift_start\":\"$H\",\"driver_shift_end\":\"$H2\",\"driver_login_early_min\":\"0\",\"driver_shift_days\":\"0,1,2,3,4,5,6\"}" "${BASE}admin/driver-panel/config" > /dev/null
test "$(json "$TMP/cfg2.json" "d['data']['shift']['login_allowed']")" = False
test "$(drv ana s3.json -d '{"phone":"31988880001"}' "${BASE}driver/start")" = 423 || fail fora do turno
test "$(drv beto lb3.json "${BASE}driver/deliveries")" = 200 || fail em rota continua apos o turno
drv beto dvb.json -d '{}' "${BASE}driver/deliveries/$B1/delivered" > /dev/null
test "$(drv beto lb4.json "${BASE}driver/deliveries")" = 401 || fail logout automatico no fim do turno
test "$(json "$TMP/lb4.json" "d['error']['details']['reason']")" = shift_ended

# --- painel: habilitar, desabilitar, resumo do dia ---
test "$(adm en.json -d '{}' "${BASE}admin/driver-panel/$CARLOS/enable")" = 200
adm p2.json "${BASE}admin/driver-panel" > /dev/null
test "$(json "$TMP/p2.json" "[x['active'] for x in d['data']['drivers'] if x['id']==$CARLOS][0]")" = True
test "$(json "$TMP/p2.json" "[x['today']['count'] for x in d['data']['drivers'] if x['id']==$ANA][0]")" = 3
test "$(adm di.json -d '{}' "${BASE}admin/driver-panel/$CARLOS/disable")" = 200
adm cfg3.json -X PUT -d '{"driver_shift_enabled":"0","driver_dispatch_mode":"manual","driver_auto_release":"0"}' "${BASE}admin/driver-panel/config" > /dev/null
echo "drivers ok"
