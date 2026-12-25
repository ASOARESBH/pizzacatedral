#!/usr/bin/env bash
# Agente de WhatsApp (servidor MCP) com um cliente MCP falso: token e loja, protocolo, ferramentas, pedido com Pix,
# repetição sem duplicar, cancelamento, isolamento entre clientes e lojas, limite, circuito e avisos ao hub.
# Servidor de teste com MP_FAKE=1 GEO_FIXTURES=tests/fixtures/geo.json. Rode depois de uma instalação limpa.
# HUB_PORT: porta local usada pelo hub falso que recebe os avisos (o servidor de teste precisa alcançá-la).
set -euo pipefail
cd "$(dirname "$0")/.."
BASE_URL="${BASE_URL:-http://127.0.0.1:8080/api/v1/index.php?route=}" HUB_PORT="${HUB_PORT:-8099}" python3 - <<'PY'
import hashlib, hmac, http.cookiejar, json, os, subprocess, threading, time, urllib.error, urllib.request
from http.server import BaseHTTPRequestHandler, HTTPServer
BASE = os.environ['BASE_URL']; PORT = int(os.environ['HUB_PORT'])
checks = 0
def ok(cond, what, ctx=''):
    global checks
    checks += 1
    if not cond: raise SystemExit(f'FALHOU: {what}\n{json.dumps(ctx, ensure_ascii=False, indent=1) if not isinstance(ctx, str) else ctx}')

class Panel:
    def __init__(s, email, password, host=None, login='auth/login'):
        s.o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())); s.csrf = ''; s.host = host
        s.csrf = s('POST', login, {'email': email, 'password': password})[1]['data']['csrf_token']
    def __call__(s, m, route, body=None, q=''):
        h = {'Content-Type': 'application/json', 'X-CSRF-Token': s.csrf}
        if s.host: h['Host'] = s.host
        r = urllib.request.Request(BASE + route + q, method=m, headers=h, data=None if body is None else json.dumps(body).encode())
        try:
            with s.o.open(r) as x: return x.status, json.load(x)
        except urllib.error.HTTPError as e: return e.code, json.load(e)

def raw(token, body, headers=None, method='POST'):
    h = {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream', **({'Authorization': 'Bearer ' + token} if token else {}), **(headers or {})}
    r = urllib.request.Request(BASE + 'mcp', method=method, headers=h, data=json.dumps(body).encode() if body is not None else None)
    try: x = urllib.request.urlopen(r)
    except urllib.error.HTTPError as e: x = e
    t = x.read().decode(); return x.status, (json.loads(t) if t else None), dict(x.headers)
def rpc(token, m, params=None, headers=None): return raw(token, {'jsonrpc': '2.0', 'id': 1, 'method': m, 'params': params or {}}, headers)[1]
def call(token, tool, headers=None, **a):
    b = rpc(token, 'tools/call', {'name': tool, 'arguments': a}, headers)
    ok('result' in b, tool, b); return b['result']
def good(r, what): ok(not r['isError'], what, r); return r['structuredContent']
def err(r, code, what): ok(r['isError'] and r['structuredContent']['error_code'] == code, f'{what} (esperado {code})', r); return r

adm = Panel('admin@pizzacatedral.com.br', 'admin123')
adm('PUT', 'admin/settings', {'store_open': '1', 'business_hours_enabled': '0', 'delivery_mode': 'area', 'delivery_unlisted': 'accept', 'order_minimum': '0', 'pickup_enabled': '1'})
adm('POST', 'admin/delivery-areas', {'name': 'Jardim Guanabara', 'delivery_fee': '7', 'minimum_order': '40', 'estimated_min': '30', 'estimated_max': '45'})
adm('POST', 'admin/coupons', {'code': 'ZAP5', 'type': 'fixed', 'value': '5', 'minimum_order': '40'})
adm('PUT', 'admin/mercadopago', {'mp_enabled': '1', 'mp_pix_enabled': '1', 'mp_access_token': 'TEST-1234567890123456-121912-abcdefabcdefabcdefabcdefabcdef12-999', 'mp_public_key': 'TEST-aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'})
adm('PUT', 'admin/mcp/settings', {'mcp_cancel_until': 'received', 'mcp_simple_names': '0', 'mcp_qr_image': '1', 'mcp_notify_enabled': '0'})

# --- painel: token aparece uma vez, só o hash fica guardado
s, r = adm('POST', 'admin/mcp', {'name': 'Minasbyte'}); ok(s == 201, 'criar conexão', r)
T, CID = r['data']['token'], r['data']['id']; ok(T.startswith('mcp_pizza-catedral_'), 'formato do token', T)
adm('PUT', f'admin/mcp/{CID}', {'rate_limit': 600})
ok(T not in json.dumps(adm('GET', 'admin/mcp')[1]), 'token não volta na listagem')
ok(raw(None, None, method='GET')[0] == 405, 'GET não abre canal')
req = urllib.request.Request(BASE + 'admin/mcp')
try: urllib.request.urlopen(req); ok(False, 'painel sem login')
except urllib.error.HTTPError as e: ok(e.code == 401, 'painel exige login')

# --- token e protocolo
for bad in (None, 'errado', T[:-1] + ('a' if T[-1] != 'a' else 'b')):
    s, b, _ = raw(bad, {'jsonrpc': '2.0', 'id': 1, 'method': 'initialize', 'params': {}}); ok(s == 401 and b['error']['data']['error_code'] == 'AUTH_INVALID', 'token inválido dá 401', b)
s, b, h = raw(T, {'jsonrpc': '2.0', 'id': 'a', 'method': 'initialize', 'params': {'protocolVersion': '2025-06-18'}})
ok(s == 200 and b['id'] == 'a' and b['result']['protocolVersion'] == '2025-06-18' and 'pedido.criar' in b['result']['instructions'], 'initialize', b)
ok('Set-Cookie' not in h and h.get('Cache-Control') == 'no-store', 'sem cookie e sem cache', h)
ok(raw(T, {'jsonrpc': '2.0', 'method': 'notifications/initialized'})[0] == 202, 'notificação')
ok(rpc(T, 'initialize', {'protocolVersion': '1999-01-01'})['result']['protocolVersion'] == '2025-11-25', 'versão desconhecida negocia a mais nova com handshake')
meta = lambda v: {'_meta': {'io.modelcontextprotocol/protocolVersion': v, 'io.modelcontextprotocol/clientCapabilities': {}}}
b = rpc(T, 'server/discover', meta('2026-07-28'), {'MCP-Protocol-Version': '2026-07-28', 'Mcp-Method': 'server/discover'})['result']
ok('2026-07-28' in b['supportedVersions'] and b['resultType'] == 'complete' and b['cacheScope'] == 'private', 'server/discover', b)
s, b, _ = raw(T, {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list', 'params': meta('1900-01-01')}); ok(s == 400 and b['error']['code'] == -32022, 'versão nova não suportada', b)
s, b, _ = raw(T, {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list', 'params': meta('2026-07-28')}, {'Mcp-Method': 'tools/call'}); ok(s == 400 and b['error']['code'] == -32020, 'cabeçalho divergente', b)
ok(rpc(T, 'nao/existe')['error']['code'] == -32601, 'método desconhecido')
s, b, _ = raw(T, [{'jsonrpc': '2.0', 'id': 1, 'method': 'ping'}, {'jsonrpc': '2.0', 'method': 'notifications/x'}]); ok(s == 200 and len(b) == 1, 'lote', b)
tl = rpc(T, 'tools/list')['result']; names = [t['name'] for t in tl['tools']]
ok(names == ['loja.status', 'cliente.reconhecer', 'cliente.cadastrar', 'cardapio.listar', 'entrega.cotar', 'cupom.validar', 'pedido.criar', 'pedido.status', 'pedido.cancelar'] and len(tl['_meta']['schema_hash']) == 64, 'tools/list', names)
ok(len(rpc(T, 'prompts/list')['result']['prompts']) == 3 and rpc(T, 'prompts/get', {'name': 'montar_pedido'})['result']['messages'], 'prompts')
ok(rpc(T, 'resources/list')['result']['resources'][0]['uri'] == 'cardapio://atual' and rpc(T, 'resources/templates/list')['result']['resourceTemplates'], 'resources')
ok('Calabresa' in rpc(T, 'resources/read', {'uri': 'cardapio://atual'})['result']['contents'][0]['text'], 'ler cardápio')
adm('PUT', 'admin/mcp/settings', {'mcp_simple_names': '1'})
tl2 = rpc(T, 'tools/list')['result']['tools']; ok(any(t['name'] == 'pedido_criar' for t in tl2) and '"const"' not in json.dumps(tl2), 'nomes sem ponto')
adm('PUT', 'admin/mcp/settings', {'mcp_simple_names': '0'}); ok(not call(T, 'loja_status')['isError'], 'os dois formatos funcionam na chamada')

# --- loja, cardápio e cotação iguais ao site
st = good(call(T, 'loja.status'), 'loja.status'); ok(st['open'] and 'mp_pix' in st['payment_methods'], 'loja aberta com Pix', st)
menu = call(T, 'cardapio.listar'); ok('[2] Calabresa' in menu['content'][0]['text'], 'cardápio em texto com id', menu)
coke = [p['id'] for c in menu['structuredContent']['categories'].values() for p in c if p['name'] == 'Coca-Cola 2 L'][0]
ok('Bebidas' in good(call(T, 'cardapio.listar', categoria='bebida'), 'filtro')['categories'], 'filtro por categoria')
ADDR = {'cep': '31742-330', 'number': '10'}
q = good(call(T, 'entrega.cotar', conversa='c1', address=ADDR, items=[{'flavors': [1, 2], 'size': 'g'}, {'flavors': [coke], 'size': 'un'}], coupon_code='zap5'), 'cotar')
ok(q['delivery_fee'] == 7 and q['combo_discount'] > 0 and q['coupon_discount'] == 5 and q['estimated_minutes'] == {'min': 30, 'max': 45}, 'cotação com CEP, combo, cupom e prazo', q)
err(call(T, 'entrega.cotar', address={'cep': '31742330'}), 'INVALID_ARGS', 'sem número')
err(call(T, 'entrega.cotar', address=ADDR, items=[{'flavors': [1], 'size': 'p'}]), 'BELOW_MINIMUM', 'abaixo do mínimo da área')
err(call(T, 'entrega.cotar', fulfillment='pickup', items=[{'flavors': [1], 'size': 'gigante'}]), 'INVALID_ARGS', 'tamanho inexistente')
adm('PUT', 'admin/settings', {'delivery_unlisted': 'reject'}); err(call(T, 'entrega.cotar', address={'cep': '01001-000', 'street': 'Praça da Sé', 'number': '1'}), 'OUT_OF_AREA', 'fora da área'); adm('PUT', 'admin/settings', {'delivery_unlisted': 'accept'})
ok(good(call(T, 'cupom.validar', coupon_code='ZAP5'), 'cupom')['value'] == 5, 'cupom'); err(call(T, 'cupom.validar', coupon_code='NADA'), 'INVALID_ARGS', 'cupom inexistente')

# --- cliente: cadastro com consentimento, telefone (com e sem 55 e 9º dígito), código e máscara
F = '3199' + str(int(time.time()))[-7:]   # telefone novo a cada execução
err(call(T, 'cliente.reconhecer', conversa='c1', telefone='5531****0000'), 'INVALID_ARGS', 'telefone mascarado')
ok(good(call(T, 'cliente.reconhecer', conversa='c1', telefone='55' + F), 'novo')['found'] is False, 'cliente novo')
err(call(T, 'cliente.cadastrar', conversa='c1', nome='Marina Souza', consentimento=False), 'INVALID_ARGS', 'sem consentimento')
c = good(call(T, 'cliente.cadastrar', conversa='c1', nome='Marina Souza', consentimento=True, address=ADDR), 'cadastrar'); CODE = c['customer_code']; ok(c['created'] and len(CODE) == 4, 'cadastro', c)
r = call(T, 'cliente.reconhecer', conversa='c2', telefone='55' + F[:2] + F[3:]); f = good(r, 'sem o 9'); ok(f['found'] and f['first_name'] == 'Marina' and not f['verified'], 'reconhece sem o 9º dígito', f)
ok('Souza' not in json.dumps(r) and 'Geraldo Ferreira de Abreu' not in json.dumps(r, ensure_ascii=False) and 'customer_code' not in f, 'telefone digitado não revela dados completos', r)
f = good(call(T, 'cliente.reconhecer', headers={'X-Minasbyte-Contact-Phone': '55' + F, 'X-Minasbyte-Conversation-Id': 'hdr1'}), 'cabeçalho do hub'); ok(f['verified'] and ', 10' in f['addresses'][0]['label'] and f['customer_code'] == CODE, 'cabeçalho do hub confirma o telefone', f)
err(call(T, 'cliente.reconhecer', conversa='x', telefone='31988887777', headers={'X-Minasbyte-Contact-Phone': '55' + F}), 'TENANT_MISMATCH', 'cabeçalho vale mais que o argumento')
f = good(call(T, 'cliente.reconhecer', conversa='c3', codigo=CODE, nome='marina'), 'código'); ok(f['found'] and f['verified'], 'reconhece pelo código e nome', f)
wrong = f'{(int(CODE) + 1) % 10000:04d}'
for _ in range(5): ok(good(call(T, 'cliente.reconhecer', conversa='c4', codigo=wrong, nome='Marina'), 'código errado')['found'] is False, 'código errado')
err(call(T, 'cliente.reconhecer', conversa='c4', codigo=CODE, nome='Marina'), 'RATE_LIMITED', 'bloqueia depois de 5 tentativas')
err(call(T, 'cliente.reconhecer', conversa='c1', telefone='31988887777'), 'TENANT_MISMATCH', 'conversa não troca de cliente')

# --- pedido
base = dict(conversa='c1', confirmado=True, fulfillment='delivery', address=ADDR, payment_method='mp_pix', items=[{'flavors': [1, 2], 'size': 'g', 'quantity': 1, 'price': 1}], idempotency_key='k1', tenant_id=999, total=1, delivery_fee=0)
err(call(T, 'pedido.criar', **{**base, 'confirmado': False}), 'INVALID_ARGS', 'sem confirmação')
err(call(T, 'pedido.criar', **{k: v for k, v in base.items() if k != 'idempotency_key'}), 'INVALID_ARGS', 'sem chave')
r = call(T, 'pedido.criar', **base); o = good(r, 'pedido.criar')
site = json.load(urllib.request.urlopen(urllib.request.Request(BASE + 'store/checkout', headers={'Content-Type': 'application/json'}, data=json.dumps({'customer': {'name': 'Site', 'phone': '31933332222'}, 'fulfillment': 'delivery', 'address': {'cep': '31742330', 'street': 'Rua Geraldo Ferreira de Abreu', 'number': '10', 'neighborhood': 'Jardim Guanabara'}, 'payment_method': 'cash', 'items': [{'flavors': [1, 2], 'size': 'g'}]}).encode())))['data']
ok(o['total'] == site['total'] and o['delivery_fee'] == 7, 'mesmo total do site; valores do agente ignorados', o)
ok(o['pix']['copy_paste'].startswith('00020126') and [x for x in r['content'] if x['type'] == 'image'] and o['tracking_url'].endswith('?pedido=' + o['code']), 'Pix sem e-mail, com imagem e link', r)
d = good(call(T, 'pedido.criar', **base), 'repetição'); ok(d['duplicate'] and d['id'] == o['id'] and d['pix']['copy_paste'] == o['pix']['copy_paste'], 'mesma chave não duplica e devolve o mesmo Pix', d)
d = good(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k1b'}), 'reenvio'); ok(d['id'] == o['id'], 'reenvio imediato com outra chave não duplica', d)
err(call(T, 'pedido.criar', **{**base, 'items': [{'flavors': [3], 'size': 'g'}]}), 'INVALID_ARGS', 'chave reutilizada em outro pedido')
order = adm('GET', f"orders/{o['id']}")[1]['data']; ok(order['source'] == 'whatsapp' and order['status'] == 'received' and order['customer_name'] == 'Marina Souza' and not order['customer_email'], 'pedido no painel como Recebido, origem WhatsApp', order)
ok(o['id'] in [x['id'] for x in adm('GET', 'orders', q='&source=whatsapp')[1]['data']['items']] and o['id'] not in [x['id'] for x in adm('GET', 'orders', q='&source=online')[1]['data']['items']], 'filtro de origem')
sw = good(call(T, 'pedido.criar', **{**base, 'payment_method': 'cash'}), 'trocar pagamento'); ok(sw['id'] == o['id'] and sw['payment_method'] == 'cash' and sw['payment_status'] == 'on_delivery', 'troca o Pix por dinheiro no mesmo pedido', sw)

# --- status e cancelamento
p = good(call(T, 'pedido.status', conversa='c1'), 'status'); ok(p['code'] == o['code'] and p['status'] == 'received', 'último pedido da conversa', p)
err(call(T, 'pedido.status', conversa='c2'), 'NOT_FOUND', 'telefone só digitado não lista pedidos')
err(call(T, 'pedido.cancelar', conversa='c9', codigo=o['code'], confirmado=True), 'TENANT_MISMATCH', 'outra conversa não cancela')
adm('POST', f"orders/{o['id']}/status", {'status': 'confirmed'}); err(call(T, 'pedido.cancelar', conversa='c1', confirmado=True), 'CANCEL_NOT_ALLOWED', 'só até Recebido')
adm('PUT', 'admin/mcp/settings', {'mcp_cancel_until': 'confirmed'}); ok(good(call(T, 'pedido.cancelar', conversa='c1', confirmado=True), 'cancelar')['status'] == 'cancelled', 'regra configurável')
adm('PUT', 'admin/mcp/settings', {'mcp_cancel_until': 'received'})
o2 = good(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k2', 'fulfillment': 'pickup'}), 'retirada')
FAKE = 'storage/cache/mp_fake.json'
def pays():
    return json.load(open(FAKE))
ref = lambda oid: [k for k, v in pays().items() if v['external_reference'].endswith(f'-o{oid}')][-1]
good(call(T, 'pedido.cancelar', conversa='c1', confirmado=True), 'cancelar Pix pendente'); ok(pays()[ref(o2['id'])]['status'] == 'cancelled', 'Pix pendente é cancelado no Mercado Pago')

# --- avisos ao hub: assinados, na hora e só dos pedidos do WhatsApp
got = []
class Hub(BaseHTTPRequestHandler):
    def do_POST(s):
        b = s.rfile.read(int(s.headers['Content-Length'])); got.append((s.headers, b)); s.send_response(200); s.end_headers(); s.wfile.write(b'{}')
    def log_message(s, *a): pass
hub = HTTPServer(('127.0.0.1', PORT), Hub); threading.Thread(target=hub.serve_forever, daemon=True).start()
sec = adm('POST', 'admin/integration', q='&action=rotate')[1]['data']['webhook_secret']
s, r = adm('PUT', 'admin/mcp/settings', {'mcp_notify_enabled': '1', 'mcp_notify_url': f'http://127.0.0.1:{PORT}/x', 'mcp_notify_token': 'segredo-hub'}); ok(s == 200 and 'segredo-hub' not in json.dumps(r), 'token do hub não volta', r)
ok('segredo-hub' not in json.dumps(adm('GET', 'admin/settings')[1]), 'token do hub fora das configurações gerais')
ok(adm('POST', 'admin/mcp/test-notify')[0] == 200 and len(got) == 1, 'aviso de teste'); got.clear()
o3 = good(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k3'}), 'pedido para aviso')
db = pays(); db[ref(o3['id'])]['status'] = 'approved'; json.dump(db, open(FAKE, 'w')); time.sleep(5)
ok(good(call(T, 'pedido.status', conversa='c1'), 'pago')['payment_status'] == 'paid', 'Pix aprovado')
err(call(T, 'pedido.cancelar', conversa='c1', confirmado=True), 'CANCEL_NOT_ALLOWED', 'pedido pago não cancela sozinho')
for st in ('ready', 'out_for_delivery', 'delivered'): adm('POST', f"orders/{o3['id']}/status", {'status': st})
adm('POST', f"orders/{site['id']}/status", {'status': 'ready'}); time.sleep(1)
ev = [json.loads(b) for _, b in got]; ok(sorted(e['event'] for e in ev) == ['order.delivered', 'order.out-for-delivery', 'order.ready', 'payment.approved'], 'avisos na hora, só do pedido do WhatsApp', ev)
ok(all(e['conversa'] == 'c1' and e['codigo'] == o3['code'] and e['telefone'] == '55' + F and e['texto'] for e in ev), 'aviso na conversa certa', ev)
ok(all(h['X-Webhook-Signature'] == hmac.new(sec.encode(), b, hashlib.sha256).hexdigest() and h['Authorization'] == 'Bearer segredo-hub' for h, b in got), 'avisos assinados')
hub.shutdown(); hub.server_close()
o4 = good(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k4', 'payment_method': 'cash', 'fulfillment': 'pickup'}), 'hub fora do ar')
ok(adm('POST', f"orders/{o4['id']}/status", {'status': 'ready'})[0] == 200, 'hub fora do ar não trava a loja'); time.sleep(.5)
ok(adm('GET', 'admin/mcp')[1]['data']['notices'][0]['status'] == 'retry', 'aviso fica na fila para nova tentativa')
adm('PUT', 'admin/mcp/settings', {'mcp_notify_enabled': '0'})

# --- loja fechada
adm('PUT', 'admin/settings', {'store_open': '0'}); err(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k5', 'items': [{'flavors': [4], 'size': 'g'}]}), 'STORE_CLOSED', 'loja fechada')
ok(good(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k3'}), 'repetição com a loja fechada')['duplicate'], 'pedido já criado continua consultável'); adm('PUT', 'admin/settings', {'store_open': '1'})
wd = (time.localtime().tm_wday + 1) % 7
adm('PUT', 'admin/settings', {'business_hours_enabled': '1', 'accept_outside_hours': '0', 'business_hours': json.dumps([{'open': d == (wd + 3) % 7, 'start': '18:00', 'end': '19:00'} for d in range(7)])})
x = err(call(T, 'pedido.criar', **{**base, 'idempotency_key': 'k6', 'items': [{'flavors': [4], 'size': 'g'}]}), 'STORE_CLOSED', 'fora do horário'); ok('T18:00:00' in x['structuredContent']['next_open'], 'horário de retorno', x)
adm('PUT', 'admin/settings', {'business_hours_enabled': '0'})

# --- permissões, isolamento entre lojas, sessão do painel, limite e circuito
adm('PUT', f'admin/mcp/{CID}', {'tools': ['loja.status', 'cardapio.listar']}); ok(len(rpc(T, 'tools/list')['result']['tools']) == 2 and 'error' in rpc(T, 'tools/call', {'name': 'pedido.criar', 'arguments': base}), 'ferramenta não liberada')
adm('PUT', f'admin/mcp/{CID}', {'tools': names})
plat = Panel('plataforma@pizzacatedral.com.br', 'plataforma123', login='platform/login'); u = str(int(time.time()))
s, r = plat('POST', 'platform/tenants', {'name': 'Loja MCP ' + u, 'domains': f'mcp{u}.test', 'admin_email': f'dono{u}@mcp.test', 'admin_password': 'loja2senha'}); ok(s == 201, 'segunda loja', r)
a2 = Panel(f'dono{u}@mcp.test', 'loja2senha', host=f'mcp{u}.test'); T2 = a2('POST', 'admin/mcp', {'name': 'B'})[1]['data']['token']
ok(call(T2, 'cardapio.listar')['isError'], 'loja B não vê o cardápio da A (mesmo pelo domínio da A)')
err(call(T2, 'pedido.status', codigo=o['code']), 'NOT_FOUND', 'loja B não vê pedido da A'); ok(good(call(T2, 'cliente.reconhecer', conversa='c1', telefone=F), 'B')['found'] is False, 'conversa e cliente não cruzam lojas')
ok(a2('PUT', f'admin/mcp/{CID}', {'name': 'x'})[0] == 404, 'loja B não altera a conexão da A')
adm('PUT', f'admin/mcp/{CID}', {'rate_limit': 5}); r = [call(T, 'loja.status') for _ in range(6)][-1]; err(r, 'RATE_LIMITED', 'limite por minuto'); ok(not call(T2, 'loja.status')['isError'], 'limite é por conexão')
new = adm('POST', f'admin/mcp/{CID}/rotate')[1]['data']['token']; ok(raw(T, {'jsonrpc': '2.0', 'id': 1, 'method': 'ping'})[0] == 401, 'token antigo para na hora'); adm('PUT', f'admin/mcp/{CID}', {'rate_limit': 600}); T = new
s, r = adm('POST', 'admin/mcp', {'name': 'Circuito'}); TC = r['data']['token']; CC = r['data']['id']; adm('PUT', f'admin/mcp/{CC}', {'rate_limit': 600})
for i in range(5):
    p = subprocess.run(['php', '-r', f'require "src/bootstrap.php"; mcp_register_failure(["id" => {CC}]);'], env={**os.environ, 'TENANT': 'pizza-catedral'}, capture_output=True, text=True); ok(p.returncode == 0, 'contar falha', p.stdout + p.stderr)
x = err(call(TC, 'loja.status'), 'CIRCUIT_OPEN', 'circuito abre com 5 falhas'); ok(x['structuredContent']['retry_after'] <= 60 and x['structuredContent']['code'] == -32004, 'circuito', x)
ok(not call(T2, 'loja.status')['isError'], 'circuito é por conexão')
adm('DELETE', f'admin/mcp/{CC}'); ok(raw(TC, {'jsonrpc': '2.0', 'id': 1, 'method': 'ping'})[0] == 401, 'conexão removida')
calls = adm('GET', 'admin/mcp')[1]['data']['calls']; ok(calls and all(c['request_id'] for c in calls) and 'Marina' not in json.dumps(calls), 'registro de chamadas sem dados pessoais', calls)
adm('DELETE', f'admin/mcp/{CID}'); adm('PUT', 'admin/mercadopago', {'mp_enabled': '0'})
print(f'MCP tests passed ({checks} verificações): token por loja, protocolo novo e antigo, cardápio, cotação, cliente, pedido com Pix sem duplicar, status, cancelamento, avisos assinados, isolamento, limite e circuito.')
PY
