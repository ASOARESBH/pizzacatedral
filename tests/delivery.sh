#!/usr/bin/env bash
# Taxa por distância: CEP, localização da loja, km ida/volta, níveis e fallbacks.
# O servidor precisa rodar com GEO_FIXTURES=tests/fixtures/geo.json (respostas simuladas das APIs).
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
j() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
code() { curl -sS -o "$TMP/last" -w '%{http_code}' "$@"; }

# CEP
curl -fsS "${BASE}store/cep/31610-400" > "$TMP/cep.json"
test "$(j "$TMP/cep.json" "d['data']['neighborhood']")" = 'Venda Nova'
test "$(code "${BASE}store/cep/99999999")" = 404

curl -fsS -c "$TMP/c" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/l.json"
C="$(j "$TMP/l.json" "d['data']['csrf_token']")"
adm() { curl -sS -b "$TMP/c" -H 'Content-Type: application/json' -H "X-CSRF-Token: $C" "$@"; }

# Localizar a base: coordenadas, link do Google e endereço
adm -d '{"input":"-19.8563, -43.9312"}' "${BASE}admin/delivery/locate" > "$TMP/loc1.json"
test "$(j "$TMP/loc1.json" "d['data']['lat']")" = -19.8563
adm -d '{"input":"https://www.google.com/maps/place/Pizza/@-19.80,-43.90,17z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d-19.8563!4d-43.9312"}' "${BASE}admin/delivery/locate" > "$TMP/loc2.json"
test "$(j "$TMP/loc2.json" "d['data']['lng']")" = -43.9312     # usa o pino (!3d!4d), não o centro do mapa
adm -d '{"input":"Rua Geraldo Ferreira de Abreu, 383, Belo Horizonte"}' "${BASE}admin/delivery/locate" > "$TMP/loc3.json"
test "$(j "$TMP/loc3.json" "d['data']['lat']")" = -19.8563

# Configuração: distância, ida e volta, R$ 1,00/km padrão, mínimo R$ 5, raio 20 km,
# níveis por entregas do cliente: 0–10 → 1,50 ; 16+ → 1,20 (11–15 cai no padrão)
adm -X PUT -d '{"delivery_mode":"distance","delivery_origin_lat":"-19.8563","delivery_origin_lng":"-43.9312","delivery_round_trip":"1","delivery_km_price":"1,00","delivery_min_fee":"5","delivery_max_km":"20","delivery_routing":"osrm","delivery_level_basis":"customer","delivery_levels":"[{\"name\":\"Nível 1\",\"min\":0,\"max\":10,\"price\":\"1,50\"},{\"name\":\"Nível 2\",\"min\":16,\"max\":\"\",\"price\":\"1,20\"}]"}' "${BASE}admin/settings" > /dev/null

ADDR='{"cep":"31610400","street":"Rua Padre Pedro Pinto","number":"100","neighborhood":"Venda Nova","city":"Belo Horizonte","state":"MG"}'
curl -fsS -H 'Content-Type: application/json' -d "{\"address\":$ADDR,\"phone\":\"31955550000\",\"subtotal\":50}" "${BASE}store/delivery-quote" > "$TMP/q1.json"
test "$(j "$TMP/q1.json" "d['data']['method']")" = distancia
test "$(j "$TMP/q1.json" "'%.1f'%d['data']['km_total']")" = 10.0          # 5 km pela rota × ida e volta
test "$(j "$TMP/q1.json" "d['data']['level']")" = 'Nível 1'               # cliente novo: 0 entregas
test "$(j "$TMP/q1.json" "'%.2f'%d['data']['fee']")" = 15.00               # 10 km × 1,50

# Só ida e sem nível (nível só para clientes com 50+ entregas) → valor padrão 1,00 → 5 km × 1,00 = 5,00
adm -X PUT -d '{"delivery_round_trip":"0","delivery_levels":"[{\"min\":50,\"price\":\"0,90\"}]"}' "${BASE}admin/settings" > /dev/null
curl -fsS -H 'Content-Type: application/json' -d "{\"address\":$ADDR,\"phone\":\"31955550000\",\"subtotal\":50}" "${BASE}store/delivery-quote" > "$TMP/q2.json"
test "$(j "$TMP/q2.json" "d['data']['level']")" = None
test "$(j "$TMP/q2.json" "'%.2f'%d['data']['fee']")" = 5.00
# Taxa mínima: 5 km × 0,50 = 2,50 → sobe para o mínimo 5,00
adm -X PUT -d '{"delivery_km_price":"0,50"}' "${BASE}admin/settings" > /dev/null
curl -fsS -H 'Content-Type: application/json' -d "{\"address\":$ADDR,\"phone\":\"\",\"subtotal\":50}" "${BASE}store/delivery-quote" > "$TMP/q3.json"
test "$(j "$TMP/q3.json" "'%.2f'%d['data']['fee']")" = 5.00

# Checkout usa a mesma taxa (ignora qualquer valor enviado pelo navegador)
adm -X PUT -d '{"delivery_round_trip":"1","delivery_km_price":"1,00","delivery_levels":"[{\"name\":\"Nível 1\",\"min\":0,\"max\":10,\"price\":\"1,50\"}]"}' "${BASE}admin/settings" > /dev/null
curl -fsS -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"Km\",\"phone\":\"31955550000\"},\"fulfillment\":\"delivery\",\"address\":$ADDR,\"payment_method\":\"pix\",\"delivery_fee\":0,\"items\":[{\"flavors\":[2],\"size\":\"p\"}]}" "${BASE}store/checkout" > "$TMP/o.json"
test "$(j "$TMP/o.json" "'%.2f'%d['data']['delivery_fee']")" = 15.00
test "$(j "$TMP/o.json" "'%.2f'%d['data']['total']")" = 50.00             # 35,00 + 15,00

# Fora do raio (São Paulo) → recusa com mensagem
test "$(code -H 'Content-Type: application/json' -d '{"customer":{"name":"SP","phone":"11955550000"},"fulfillment":"delivery","address":{"cep":"01001000","street":"Praça da Sé","number":"1","neighborhood":"Sé","city":"São Paulo","state":"SP"},"payment_method":"pix","items":[{"flavors":[2],"size":"p"}]}' "${BASE}store/checkout")" = 422
grep -q 'Entregamos até' "$TMP/last"

# Fallback: endereço que não dá para localizar → área do bairro → "a confirmar"
adm -d '{"name":"Bairro Teste","delivery_fee":"7","minimum_order":"0"}' "${BASE}admin/delivery-areas" > /dev/null
curl -fsS -H 'Content-Type: application/json' -d '{"address":{"street":"Rua Sem Mapa","number":"1","neighborhood":"Bairro Teste"},"subtotal":50}' "${BASE}store/delivery-quote" > "$TMP/f1.json"
test "$(j "$TMP/f1.json" "d['data']['method']")" = area
test "$(j "$TMP/f1.json" "'%.2f'%d['data']['fee']")" = 7.00
curl -fsS -H 'Content-Type: application/json' -d '{"address":{"street":"Rua Sem Mapa","number":"1","neighborhood":"Lugar Nenhum"},"subtotal":50}' "${BASE}store/delivery-quote" > "$TMP/f2.json"
test "$(j "$TMP/f2.json" "d['data']['pending']")" = True

# CEP com coordenada errada (serviço devolve o centro da cidade): descarta e usa o centro do bairro informado
curl -fsS -H 'Content-Type: application/json' -d '{"address":{"cep":"31748036","street":"Rua Capitã Flaviana de Oliveira","number":"393","neighborhood":"Jaqueline","city":"Belo Horizonte","state":"MG"},"subtotal":50}' "${BASE}store/delivery-quote" > "$TMP/cj.json"
test "$(j "$TMP/cj.json" "d['data']['precision']")" = bairro || { cat "$TMP/cj.json"; echo "FALHOU: CEP com centro da cidade"; exit 1; }
test "$(j "$TMP/cj.json" "d['data']['km'] < 8")" = True

# Sem bairro para conferir, a coordenada da BrasilAPI não é usada (taxa "a confirmar" em vez de errada)
curl -fsS -H 'Content-Type: application/json' -d '{"address":{"cep":"31748999","street":"Rua Sem Bairro No Mapa","number":"5","neighborhood":"Bairro Fantasma","city":"Belo Horizonte","state":"MG"},"subtotal":50}' "${BASE}store/delivery-quote" > "$TMP/cf.json"
test "$(j "$TMP/cf.json" "d['data']['method']")" != distancia || { cat "$TMP/cf.json"; echo "FALHOU: BrasilAPI sem bairro"; exit 1; }
# Simulador do painel
adm -d '{"address":{"cep":"31610400","number":"100"},"phone":"31955550000"}' "${BASE}admin/delivery/simulate" > "$TMP/s.json"
test "$(j "$TMP/s.json" "d['data']['address']['street']")" = 'Rua Padre Pedro Pinto'
test "$(j "$TMP/s.json" "d['data']['quote']['method']")" = distancia

# Taxa sempre redonda para cima: 10 km × 1,37 = 13,70 → 14,00
adm -X PUT -d '{"delivery_round_trip":"1","delivery_km_price":"1,37","delivery_levels":"[]","delivery_min_fee":"0","delivery_free_above":""}' "${BASE}admin/settings" > /dev/null
curl -fsS -H 'Content-Type: application/json' -d "{\"address\":$ADDR,\"phone\":\"\",\"subtotal\":50}" "${BASE}store/delivery-quote" > "$TMP/rd.json"
test "$(j "$TMP/rd.json" "'%.2f'%d['data']['fee']")" = 14.00 || { cat "$TMP/rd.json"; echo "FALHOU: taxa redonda"; exit 1; }

adm -X PUT -d '{"delivery_mode":"area"}' "${BASE}admin/settings" > /dev/null
echo "Delivery tests passed: CEP, localização da loja, km ida/volta, níveis, mínimo, raio máximo, checkout e fallbacks."
