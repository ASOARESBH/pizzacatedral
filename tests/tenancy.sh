#!/usr/bin/env bash
# Isolamento multi-tenant: duas lojas em domínios diferentes no mesmo banco.
# Requer instalação com PLATFORM_ADMIN_PASSWORD=plataforma123 e ADMIN_PASSWORD=admin123.
set -euo pipefail
BASE="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
H2='Host: loja2.test'
j() { python3 -c "import json,sys;d=json.load(open('$1'));print(eval(sys.argv[1]))" "$2"; }
code() { curl -sS -o "$TMP/last" -w '%{http_code}' "$@"; }

# 1. Plataforma: login e criação da segunda loja
curl -fsS -c "$TMP/p" -H 'Content-Type: application/json' -d '{"email":"plataforma@pizzacatedral.com.br","password":"plataforma123"}' "${BASE}platform/login" > "$TMP/pl.json"
PCSRF="$(j "$TMP/pl.json" "d['data']['csrf_token']")"
plat() { curl -sS -b "$TMP/p" -H 'Content-Type: application/json' -H "X-CSRF-Token: $PCSRF" "$@"; }
plat -d '{"name":"Pizzaria Teste","domains":"loja2.test www.loja2.test","admin_email":"dono@loja2.test","admin_password":"loja2senha"}' "${BASE}platform/tenants" > "$TMP/t2.json"
T2="$(j "$TMP/t2.json" "d['data']['tenant_id']")"; KEY2="$(j "$TMP/t2.json" "d['data']['api_key']")"
test "$(code -b "$TMP/p" -H 'Content-Type: application/json' -H "X-CSRF-Token: $PCSRF" -d '{"name":"X","domains":"loja2.test","admin_email":"x@x.test"}' "${BASE}platform/tenants")" = 422   # domínio repetido

# 2. Vitrines separadas pelo domínio
curl -fsS "${BASE}store/bootstrap" > "$TMP/b1.json"
curl -fsS -H "$H2" "${BASE}store/bootstrap" > "$TMP/b2.json"
test "$(j "$TMP/b1.json" "len(d['data']['products'])")" -ge 9
test "$(j "$TMP/b2.json" "len(d['data']['products'])")" = 0
test "$(j "$TMP/b2.json" "d['data']['settings']['store_name']")" = 'Pizzaria Teste'
curl -fsS -H 'Host: www.loja2.test' "${BASE}store/bootstrap" | grep -q 'Pizzaria Teste'

# 3. Login só vale na própria loja
test "$(code -H "$H2" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login")" = 401
curl -fsS -c "$TMP/c1" -H 'Content-Type: application/json' -d '{"email":"admin@pizzacatedral.com.br","password":"admin123"}' "${BASE}auth/login" > "$TMP/l1.json"
test "$(code -b "$TMP/c1" -H "$H2" "${BASE}dashboard")" = 401          # sessão da loja 1 não abre a loja 2
test "$(code -b "$TMP/c1" "${BASE}platform/tenants")" = 401            # admin de loja não é admin da plataforma
curl -fsS -c "$TMP/c2" -H "$H2" -H 'Content-Type: application/json' -d '{"email":"dono@loja2.test","password":"loja2senha"}' "${BASE}auth/login" > "$TMP/l2.json"
C2="$(j "$TMP/l2.json" "d['data']['csrf_token']")"
adm2() { curl -sS -b "$TMP/c2" -H "$H2" -H 'Content-Type: application/json' -H "X-CSRF-Token: $C2" "$@"; }

# 4. Loja 2 cadastra o próprio cardápio; loja 1 não enxerga
CAT2="$(adm2 "${BASE}admin/catalog" | python3 -c "import json,sys;print([c['id'] for c in json.load(sys.stdin)['data']['categories'] if c['slug']=='pizzas'][0])")"
adm2 -d "{\"name\":\"Pizza Exclusiva\",\"category_id\":$CAT2,\"available\":1,\"sizes\":[{\"name\":\"Grande\",\"slug\":\"g\",\"price\":\"60\"}]}" "${BASE}admin/catalog" > "$TMP/np.json"
P2="$(j "$TMP/np.json" "d['data']['id']")"
curl -fsS -H "$H2" "${BASE}store/bootstrap" | grep -q 'Pizza Exclusiva'
! curl -fsS "${BASE}store/bootstrap" | grep -q 'Pizza Exclusiva'
# categoria de outra loja é recusada
CAT1="$(j "$TMP/b1.json" "d['data']['categories'][0]['id']")"
test "$(code -b "$TMP/c2" -H "$H2" -H 'Content-Type: application/json' -H "X-CSRF-Token: $C2" -d "{\"name\":\"Invasora\",\"category_id\":$CAT1,\"sizes\":[{\"name\":\"G\",\"price\":\"1\"}]}" "${BASE}admin/catalog")" = 422

# 5. Pedido na loja 1 não aparece na loja 2 e produto da loja 2 não é vendido na loja 1
curl -fsS -H 'Content-Type: application/json' -d '{"customer":{"name":"Cliente 1","phone":"31911112222"},"fulfillment":"pickup","payment_method":"pix","items":[{"flavors":[1],"size":"g"}]}' "${BASE}store/checkout" > "$TMP/o1.json"
O1="$(j "$TMP/o1.json" "d['data']['id']")"; OC1="$(j "$TMP/o1.json" "d['data']['code']")"
test "$(code -b "$TMP/c2" -H "$H2" "${BASE}orders/$O1")" = 404
test "$(code -H "$H2" "${BASE}store/track/$OC1")" = 404
test "$(code -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"X\",\"phone\":\"31911113333\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"items\":[{\"flavors\":[$P2],\"size\":\"g\"}]}" "${BASE}store/checkout")" = 422
curl -fsS -H "$H2" -H 'Content-Type: application/json' -d "{\"customer\":{\"name\":\"Cliente 2\",\"phone\":\"31911112222\"},\"fulfillment\":\"pickup\",\"payment_method\":\"pix\",\"items\":[{\"flavors\":[$P2],\"size\":\"g\"}]}" "${BASE}store/checkout" > "$TMP/o2.json"
test "$(j "$TMP/o2.json" "'%.2f'%d['data']['total']")" = 60.00
test "$(adm2 "${BASE}orders" | python3 -c "import json,sys;print(json.load(sys.stdin)['data']['pagination']['total'])")" = 1

# 6. Chave de API é por loja
test "$(code -H 'Content-Type: application/json' -H 'X-API-Key: change-me-api-key' -H "$H2" -d '{"code":"X","subtotal":1}' "${BASE}coupons/validate")" = 401
test "$(code -H 'Content-Type: application/json' -H "X-API-Key: $KEY2" -H "$H2" -d '{"cep":"1","neighborhood":"Nada","subtotal":1}' "${BASE}delivery")" = 422   # autenticou; bairro não existe

# 7. Suspender a loja tira a vitrine do ar; reativar devolve
plat -X PUT -d '{"status":"suspended"}' "${BASE}platform/tenants/$T2" > /dev/null
test "$(code -H "$H2" "${BASE}store/bootstrap")" = 403
plat -X PUT -d '{"status":"active"}' "${BASE}platform/tenants/$T2" > /dev/null
test "$(code -H "$H2" "${BASE}store/bootstrap")" = 200
plat "${BASE}platform/tenants" > "$TMP/list.json"
test "$(j "$TMP/list.json" "len(d['data'])")" -ge 2

echo "Tenancy tests passed: vitrine por domínio, login/sessão por loja, cardápio, pedidos, chaves e suspensão isolados."
