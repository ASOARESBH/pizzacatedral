<?php
declare(strict_types=1);
/**
 * Ferramentas do agente de WhatsApp. Todas reusam as regras da loja (store_checkout, delivery_quote, cupons, status);
 * preço, taxa e desconto enviados pelo agente são ignorados.
 */

const MCP_STATUS_TEXT = [
    'new' => 'recebido pela loja', 'received' => 'recebido pela loja', 'confirmed' => 'confirmado', 'preparing' => 'em preparo', 'ready' => 'pronto',
    'out_for_delivery' => 'a caminho', 'delivered' => 'entregue', 'cancelled' => 'cancelado',
];
const MCP_CANCEL_STATUSES = [
    'none' => [], 'received' => ['new', 'received'], 'confirmed' => ['new', 'received', 'confirmed'],
    'preparing' => ['new', 'received', 'confirmed', 'preparing'], 'ready' => ['new', 'received', 'confirmed', 'preparing', 'ready'],
];

/** Catálogo completo. A ordem é fixa (ajuda o cache do agente). */
function mcp_tool_catalog(): array {
    $str = fn(string $d, int $max = 200) => ['type' => 'string', 'description' => $d, 'maxLength' => $max];
    $conversa = $str('Identificador da conversa no hub de atendimento. Use sempre o mesmo durante o atendimento.', 120);
    $telefone = $str('WhatsApp do cliente com DDD, só números. Não envie número mascarado.', 30);
    $items = ['type' => 'array', 'minItems' => 1, 'maxItems' => 40, 'description' => 'Itens do pedido.', 'items' => ['type' => 'object', 'required' => ['flavors', 'size'], 'properties' => [
        'flavors' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 2, 'items' => ['type' => 'integer'], 'description' => 'Id do produto no cardápio. Para pizza meio a meio, dois ids.'],
        'size' => $str('Código do tamanho mostrado no cardápio (ex.: p, m, g, gg, un).', 40),
        'quantity' => ['type' => 'integer', 'description' => 'Quantidade (1 a 20). Padrão 1.', 'minimum' => 1, 'maximum' => 20]]]];
    $address = ['type' => 'object', 'description' => 'Endereço da entrega. Com o CEP, rua e bairro são preenchidos sozinhos. Para endereço salvo, envie só endereco_id.', 'properties' => [
        'endereco_id' => ['type' => 'integer', 'description' => 'Id de um endereço devolvido por cliente.reconhecer.'],
        'cep' => $str('CEP.', 12), 'number' => $str('Número.', 20), 'complement' => $str('Complemento.', 80), 'street' => $str('Rua.', 160), 'neighborhood' => $str('Bairro.', 80),
        'city' => $str('Cidade.', 80), 'state' => $str('UF.', 2), 'reference' => $str('Ponto de referência.', 160)]];
    $fulfillment = ['type' => 'string', 'enum' => ['delivery', 'pickup'], 'description' => 'delivery = entrega, pickup = retirada na loja.'];
    $obj = fn(array $props, array $required = []) => ['type' => 'object', 'properties' => $props ?: new stdClass()] + ($required ? ['required' => $required] : []);
    $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];

    return [
        'loja.status' => ['scope' => 'store.read', 'label' => 'Ver se a loja está aberta', 'title' => 'Situação da loja', 'handler' => 'mcp_tool_store_status',
            'description' => 'Diz se a loja está aberta, horário, formas de pagamento, retirada, pedido mínimo e link do site. Chame no início do atendimento.',
            'inputSchema' => $obj(['conversa' => $conversa]), 'annotations' => $read],
        'cliente.reconhecer' => ['scope' => 'customer.read', 'label' => 'Reconhecer o cliente', 'title' => 'Reconhecer cliente', 'handler' => 'mcp_tool_customer_find',
            'description' => 'Procura o cadastro pelo telefone, ou pelo código de 4 dígitos junto com o nome quando o telefone vier mascarado. Liga o cliente à conversa e devolve os endereços salvos (parcialmente ocultos) com endereco_id.',
            'inputSchema' => $obj(['conversa' => $conversa, 'telefone' => $telefone, 'codigo' => $str('Código de 4 dígitos do cliente.', 4), 'nome' => $str('Primeiro nome do cliente (obrigatório com o código).', 120)], ['conversa']),
            'annotations' => ['readOnlyHint' => false] + $read],
        'cliente.cadastrar' => ['scope' => 'customer.write', 'label' => 'Cadastrar cliente', 'title' => 'Cadastrar cliente', 'handler' => 'mcp_tool_customer_save',
            'description' => 'Cadastra um cliente novo depois que ele autorizar o uso dos dados para o pedido (LGPD). Envie consentimento=true só com o "sim" do cliente.',
            'inputSchema' => $obj(['conversa' => $conversa, 'telefone' => $telefone, 'nome' => $str('Nome do cliente.', 120), 'consentimento' => ['type' => 'boolean', 'description' => 'true quando o cliente autorizou o cadastro.'],
                'aceita_marketing' => ['type' => 'boolean', 'description' => 'true só se o cliente pediu para receber promoções.'], 'email' => $str('E-mail (opcional).', 180), 'address' => $address], ['conversa', 'nome', 'consentimento']), 'annotations' => $write],
        'cardapio.listar' => ['scope' => 'catalog.read', 'label' => 'Mostrar o cardápio', 'title' => 'Cardápio', 'handler' => 'mcp_tool_menu',
            'description' => 'Lista os produtos disponíveis com id, descrição, tamanhos e preços oficiais, e o combo da loja. Use os ids e os códigos de tamanho nos itens do pedido.',
            'inputSchema' => $obj(['conversa' => $conversa, 'categoria' => $str('Filtra por categoria (ex.: pizzas, bebidas).', 80)]), 'annotations' => $read],
        'entrega.cotar' => ['scope' => 'delivery.read', 'label' => 'Calcular taxa e total', 'title' => 'Cotar entrega e total', 'handler' => 'mcp_tool_quote',
            'description' => 'Calcula a taxa de entrega e, com os itens, o total do pedido (subtotal, combo, cupom e taxa), igual ao site. Chame antes de mostrar o resumo ao cliente.',
            'inputSchema' => $obj(['conversa' => $conversa, 'fulfillment' => $fulfillment, 'address' => $address, 'items' => $items, 'coupon_code' => $str('Cupom.', 40)]), 'annotations' => $read],
        'cupom.validar' => ['scope' => 'coupon.read', 'label' => 'Validar cupom', 'title' => 'Validar cupom', 'handler' => 'mcp_tool_coupon',
            'description' => 'Confere se o cupom vale e quanto desconta. Envie os itens para calcular o desconto deste pedido.',
            'inputSchema' => $obj(['conversa' => $conversa, 'coupon_code' => $str('Código do cupom.', 40), 'items' => $items], ['coupon_code']), 'annotations' => $read],
        'pedido.criar' => ['scope' => 'order.create', 'label' => 'Criar pedido e gerar Pix', 'title' => 'Criar pedido da pizzaria', 'handler' => 'mcp_tool_order_create',
            'description' => 'Cria o pedido depois da confirmação explícita do cliente. Recalcula preço, taxa e cupom no servidor. Com payment_method=mp_pix devolve o QR Code em imagem e o copia e cola. Sempre envie idempotency_key: a mesma chave nunca duplica o pedido.',
            'inputSchema' => $obj(['conversa' => $conversa, 'confirmado' => ['type' => 'boolean', 'const' => true, 'description' => 'true só depois que o cliente confirmou o resumo.'],
                'telefone' => $telefone, 'nome' => $str('Nome do cliente (obrigatório se ele ainda não foi reconhecido).', 120), 'fulfillment' => $fulfillment, 'address' => $address,
                'payment_method' => ['type' => 'string', 'enum' => ['mp_pix', 'cash', 'card', 'pix'], 'description' => 'mp_pix = Pix online com QR Code; cash, card e pix = pagar na entrega ou retirada. Use só as formas devolvidas por loja.status.'],
                'change_for' => ['type' => 'number', 'description' => 'Troco para quanto (só com cash).'], 'coupon_code' => $str('Cupom.', 40), 'notes' => $str('Observações (ex.: sem cebola).', 500), 'email' => $str('E-mail (opcional).', 180),
                'items' => $items, 'idempotency_key' => $str('Chave única deste pedido. Repita a mesma chave ao reenviar a mesma chamada.', 120)],
                ['conversa', 'confirmado', 'fulfillment', 'payment_method', 'items', 'idempotency_key']),
            'outputSchema' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string'], 'total' => ['type' => 'number'], 'status' => ['type' => 'string'], 'tracking_url' => ['type' => 'string'], 'duplicate' => ['type' => 'boolean']], 'required' => ['code', 'total']],
            'annotations' => $write],
        'pedido.status' => ['scope' => 'order.read', 'label' => 'Consultar pedido', 'title' => 'Situação do pedido', 'handler' => 'mcp_tool_order_status',
            'description' => 'Situação do pedido e do pagamento. Envie o código do pedido ou só a conversa para consultar o último pedido dela.',
            'inputSchema' => $obj(['conversa' => $conversa, 'codigo' => $str('Código do pedido (8 letras e números).', 20)]), 'annotations' => $read],
        'pedido.cancelar' => ['scope' => 'order.cancel', 'label' => 'Cancelar pedido', 'title' => 'Cancelar pedido', 'handler' => 'mcp_tool_order_cancel',
            'description' => 'Cancela um pedido desta conversa, se a loja ainda permitir. Confirme com o cliente antes e envie confirmado=true.',
            'inputSchema' => $obj(['conversa' => $conversa, 'codigo' => $str('Código do pedido. Sem ele, cancela o último pedido da conversa.', 20), 'confirmado' => ['type' => 'boolean', 'const' => true, 'description' => 'true só depois que o cliente confirmou o cancelamento.']], ['conversa', 'confirmado']),
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false]],
    ];
}

/** Ferramentas liberadas para a conexão (escopos + lista de permissões). */
function mcp_tools_for(array $client): array {
    $scopes = json_decode((string)$client['scopes'], true);
    $allow = json_decode((string)$client['tools_allowlist'], true);
    return array_filter(mcp_tool_catalog(), fn($t, $name) => (!is_array($scopes) || in_array($t['scope'], $scopes, true)) && (!is_array($allow) || in_array($name, $allow, true)), ARRAY_FILTER_USE_BOTH);
}

/** Aceita pedido.criar e pedido_criar, qualquer que seja o formato publicado. */
function mcp_tool_resolve(string $name): string {
    foreach (array_keys(mcp_tool_catalog()) as $n) if ($name === $n || $name === str_replace('.', '_', $n)) return $n;
    return $name;
}

/** Validação do inputSchema (só o que usamos). Número em texto é aceito, porque alguns agentes mandam assim. */
function mcp_validate(array $schema, mixed $v, string $path = ''): mixed {
    $bad = fn(string $m) => new McpError('INVALID_ARGS', $m, ['field' => $path]);
    $where = $path === '' ? 'os argumentos' : $path;
    switch ($schema['type'] ?? '') {
        case 'object':
            if (!is_array($v) || ($v && array_is_list($v))) throw $bad("Formato inválido em $where: envie um objeto.");
            foreach ($schema['required'] ?? [] as $k) if (!array_key_exists($k, $v) || $v[$k] === null || $v[$k] === '') {
                if ($k === 'confirmado') throw new McpError('INVALID_ARGS', 'Antes de continuar, confirme com o cliente e envie confirmado=true.', ['field' => $k]);
                throw new McpError('INVALID_ARGS', 'Faltou o campo ' . ($path === '' ? $k : "$path.$k") . '.', ['field' => $k]);
            }
            $out = [];
            foreach ((array)($schema['properties'] ?? []) as $k => $sub) if (isset($v[$k])) $out[$k] = mcp_validate($sub, $v[$k], $path === '' ? $k : "$path.$k");
            return $out;
        case 'array':
            if (!is_array($v) || !array_is_list($v)) throw $bad("Formato inválido em $where: envie uma lista.");
            if (count($v) < ($schema['minItems'] ?? 0) || count($v) > ($schema['maxItems'] ?? PHP_INT_MAX)) throw $bad("Quantidade inválida em $where.");
            return array_map(fn($x, $i) => mcp_validate($schema['items'] ?? [], $x, $path . '[' . $i . ']'), $v, array_keys($v));
        case 'integer':
            if (!is_int($v) && !(is_string($v) && ctype_digit($v)) && !(is_float($v) && floor($v) === $v)) throw $bad("$where precisa ser um número inteiro.");
            $v = (int)$v;
            if ($v < ($schema['minimum'] ?? PHP_INT_MIN) || $v > ($schema['maximum'] ?? PHP_INT_MAX)) throw $bad("$where está fora do permitido.");
            return $v;
        case 'number':
            if (is_string($v)) $v = str_replace(',', '.', $v);
            if (!is_numeric($v)) throw $bad("$where precisa ser um número.");
            return (float)$v;
        case 'boolean':
            if ($v === 'true') $v = true; elseif ($v === 'false') $v = false;
            if (!is_bool($v)) throw $bad("$where precisa ser verdadeiro ou falso.");
            if (array_key_exists('const', $schema) && $v !== $schema['const']) throw $bad('Antes de continuar, confirme com o cliente e envie confirmado=true.');
            return $v;
        case 'string':
            if (!is_string($v) && !is_int($v) && !is_float($v)) throw $bad("$where precisa ser um texto.");
            $v = trim((string)$v);
            if (isset($schema['maxLength']) && mb_strlen($v) > $schema['maxLength']) throw $bad("$where passou do tamanho permitido.");
            if (isset($schema['enum']) && !in_array($v, $schema['enum'], true)) throw $bad("$where inválido. Use: " . implode(', ', $schema['enum']) . '.');
            return $v;
    }
    return $v;
}

function mcp_brl(mixed $v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function mcp_result(string $text, array $data, array $extraContent = []): array { return ['content' => [['type' => 'text', 'text' => $text], ...$extraContent], 'structuredContent' => $data, 'isError' => false]; }
function mcp_first_name(string $name): string { return explode(' ', trim($name))[0] ?: 'cliente'; }

/* ---------- Loja e cardápio ---------- */

function mcp_payment_methods(array $settings): array {
    $o = store_payment_options($settings);
    $out = [];
    if ($o['online']['pix']) $out['mp_pix'] = 'Pix online (QR Code)';
    foreach (['cash' => 'Dinheiro na entrega ou retirada', 'card' => 'Cartão na maquininha', 'pix' => 'Pix na entrega ou retirada'] as $k => $l) if ($o['delivery'][$k]) $out[$k] = $l;
    return $out;
}

function mcp_store_open(array $settings): bool { return store_flag($settings, 'store_open', true) && store_hours_status($settings)['can_order']; }

function mcp_tool_store_status(array $ctx, array $a): array {
    $s = store_settings(); $h = store_hours_status($s); $open = mcp_store_open($s);
    $pay = mcp_payment_methods($s); $min = money($s['order_minimum'] ?? 0); $pickup = store_flag($s, 'pickup_enabled', true);
    $name = ($s['store_name'] ?? '') ?: current_tenant()['name'];
    $hours = $h['enabled'] ? $h['summary'] : (string)($s['opening_hours'] ?? '');
    $notes = checkout_fields($s)['notes'];
    $lines = [$open ? "$name está recebendo pedidos agora." . (!$h['open_now'] ? ' ' . $h['message'] . ' O pedido pode ser feito, mas será preparado quando a loja abrir.' : ($h['closes_at'] ? ' Fecha às ' . $h['closes_at'] . '.' : '')) : mcp_closed_error()->getMessage()];
    if ($hours !== '') $lines[] = "Horário: $hours.";
    $lines[] = 'Pagamento: ' . implode(', ', array_map(fn($k, $l) => "$l [$k]", array_keys($pay), $pay)) . '.';
    $lines[] = $pickup ? 'Retirada na loja: sim' . (!empty($s['address']) ? ' (' . $s['address'] . ').' : '.') : 'Retirada na loja: não.';
    if ($min > 0) $lines[] = 'Pedido mínimo: ' . mcp_brl($min) . '.';
    if ($notes === 'hidden') $lines[] = 'A loja não aceita observações no pedido.';
    $lines[] = 'Site: ' . mcp_store_url();
    return mcp_result(implode("\n", $lines), ['open' => $open, 'open_now' => $h['open_now'], 'next_open' => $open ? null : ($h['next_open_at'] ?? null), 'hours' => $hours, 'payment_methods' => $pay, 'pickup_enabled' => $pickup,
        'order_minimum' => $min, 'notes_accepted' => $notes !== 'hidden', 'store_url' => mcp_store_url()]);
}

function mcp_menu_data(string $category = ''): array {
    $d = store_bootstrap_data(); $st = $d['settings'];
    $names = array_column($d['categories'], 'name', 'slug');
    $want = trim(store_normalize($category));
    $out = [];
    foreach ($d['products'] as $p) {
        $slug = (string)$p['category_slug']; $cat = $names[$slug] ?? 'Outros';
        if ($want !== '' && !str_starts_with(trim(store_normalize($cat)), rtrim($want, 's')) && trim(store_normalize($slug)) !== $want) continue;
        $out[$cat][] = ['id' => (int)$p['id'], 'name' => $p['name'], 'description' => (string)$p['description'], 'sizes' => array_map(fn($z) => ['size' => $z['slug'], 'name' => $z['name'], 'price' => money($z['price'])], $p['sizes'])];
    }
    $combo = null; $price = money(str_replace(',', '.', (string)($st['combo_price'] ?? '')));
    foreach ($d['products'] as $p) if ($price > 0 && $p['slug'] === ($st['combo_product_slug'] ?? '') && ($st['combo_size_slug'] ?? '') !== '') $combo = ['label' => ($st['combo_label'] ?? '') ?: 'Combo', 'price' => $price, 'size' => $st['combo_size_slug'], 'product_id' => (int)$p['id'], 'product' => $p['name']];
    return ['categories' => $out, 'combo' => $combo];
}

function mcp_menu_text(array $menu): string {
    $lines = [];
    foreach ($menu['categories'] as $cat => $products) {
        $lines[] = mb_strtoupper($cat);
        foreach ($products as $p) {
            $lines[] = "[{$p['id']}] {$p['name']}: " . implode(' | ', array_map(fn($z) => "{$z['name']} ({$z['size']}) " . mcp_brl($z['price']), $p['sizes'])) . ($p['description'] !== '' ? " — {$p['description']}" : '');
        }
        $lines[] = '';
    }
    if ($c = $menu['combo']) $lines[] = "COMBO {$c['label']}: 1 pizza tamanho {$c['size']} + 1 {$c['product']} por " . mcp_brl($c['price']) . ' (o desconto entra sozinho).';
    $lines[] = 'Pizza meio a meio: 2 sabores do mesmo tamanho, pelo preço do sabor mais caro.';
    return implode("\n", $lines);
}

function mcp_tool_menu(array $ctx, array $a): array {
    $menu = mcp_menu_data((string)($a['categoria'] ?? ''));
    if (!$menu['categories']) throw new McpError('NOT_FOUND', 'Não encontrei essa categoria no cardápio. Consulte de novo sem o filtro.');
    return mcp_result(mcp_menu_text($menu), ['categories' => $menu['categories'], 'combo' => $menu['combo']]);
}

/* ---------- Cliente ---------- */

/** Endereços salvos. Sem o telefone confirmado pelo hub, a rua aparece incompleta e o número não aparece. */
function mcp_addresses(int $customerId, bool $full): array {
    $s = db()->prepare('SELECT id, street, number, neighborhood FROM customer_addresses WHERE tenant_id=? AND customer_id=? ORDER BY is_default DESC, id DESC LIMIT 5');
    $s->execute([tid(), $customerId]);
    return array_map(function ($r) use ($full) {
        $street = $full ? $r['street'] . ', ' . $r['number'] : mb_substr((string)$r['street'], 0, max(4, (int)floor(mb_strlen((string)$r['street']) / 2))) . '…';
        return ['endereco_id' => (int)$r['id'], 'label' => $street . ', ' . $r['neighborhood']];
    }, $s->fetchAll());
}

function mcp_loyalty(int $customerId): ?int {
    $s = db()->prepare('SELECT (SELECT COALESCE(SUM(points),0) FROM loyalty_transactions lt WHERE lt.account_id=la.id AND lt.tenant_id=la.tenant_id) FROM loyalty_accounts la WHERE la.customer_id=? AND la.tenant_id=?');
    $s->execute([$customerId, tid()]);
    $v = $s->fetchColumn();
    return $v === false ? null : (int)$v;
}

function mcp_tool_customer_find(array $ctx, array $a): array {
    mcp_require_conversa($ctx);
    $code = only_digits($a['codigo'] ?? ''); $customer = null; $verified = false;
    if ($ctx['session'] && $ctx['session']['customer_id']) {
        $customer = mcp_customer((int)$ctx['session']['customer_id']);
        $verified = (bool)(int)$ctx['session']['verified'] || $ctx['trusted_phone'] !== '';
    }
    if (!$customer && $ctx['phone'] !== '') {
        $customer = customer_lookup_by_phone($ctx['phone']);
        $verified = $ctx['trusted_phone'] !== '';
        if (!$customer) {
            mcp_session_save($ctx, ['phone' => $ctx['phone'], 'verified' => $verified ? 1 : 0]);
            return mcp_result('Cliente novo, ainda sem cadastro. Peça o nome e a autorização para cadastrar.', ['found' => false]);
        }
    }
    if (!$customer && $code !== '') {
        $first = trim(store_normalize(mcp_first_name((string)($a['nome'] ?? ''))));
        if (strlen($code) !== 4 || trim((string)($a['nome'] ?? '')) === '') throw new McpError('INVALID_ARGS', 'Para identificar pelo código, envie os 4 dígitos e o nome do cliente.', ['field' => 'codigo']);
        if ((int)($ctx['session']['attempts'] ?? 0) >= MCP_CODE_ATTEMPTS) throw new McpError('RATE_LIMITED', 'Muitas tentativas de código nesta conversa. Peça o WhatsApp do cadastro ou siga como cliente novo.', ['retry_after' => MCP_SESSION_HOURS * 3600]);
        $s = db()->prepare('SELECT c.* FROM mcp_customer_codes k JOIN customers c ON c.id=k.customer_id AND c.tenant_id=k.tenant_id WHERE k.tenant_id=? AND k.code=?');
        $s->execute([tid(), $code]);
        $match = array_values(array_filter($s->fetchAll(), fn($c) => trim(store_normalize(mcp_first_name((string)$c['name']))) === $first));
        if (count($match) !== 1) {
            mcp_session_save($ctx, ['attempts' => (int)($ctx['session']['attempts'] ?? 0) + 1]);
            return mcp_result('Não encontrei um cadastro com esse código e nome. Confira com o cliente ou peça o WhatsApp do cadastro.', ['found' => false]);
        }
        $customer = $match[0]; $verified = true;
        $ctx['phone'] = mcp_phone_normalize($customer['phone']);
    }
    if (!$customer) throw new McpError('INVALID_ARGS', 'O telefone veio mascarado ou incompleto. Peça ao cliente o WhatsApp do cadastro com DDD, ou o código de 4 dígitos e o nome.', ['field' => 'telefone']);

    $draft = json_decode((string)($ctx['session']['draft'] ?? ''), true) ?: null;
    mcp_session_save($ctx, ['customer_id' => (int)$customer['id'], 'phone' => $ctx['phone'] ?: null, 'verified' => $verified ? 1 : 0]);
    $addresses = mcp_addresses((int)$customer['id'], $ctx['trusted_phone'] !== '');
    $first = mcp_first_name((string)$customer['name']);
    $data = ['found' => true, 'first_name' => $first, 'verified' => $verified, 'orders' => (int)$customer['total_orders'], 'addresses' => $addresses];
    $text = "Cliente reconhecido: $first, " . ((int)$customer['total_orders'] ? (int)$customer['total_orders'] . ' pedido(s) na loja.' : 'ainda sem pedidos.');
    if ($addresses) $text .= "\nEndereços salvos (pergunte se é um destes):\n" . implode("\n", array_map(fn($x) => "- [endereco_id {$x['endereco_id']}] {$x['label']}", $addresses));
    if ($verified) {
        $data['customer_code'] = mcp_customer_code((int)$customer['id']);
        if (($points = mcp_loyalty((int)$customer['id'])) !== null) { $data['loyalty_points'] = $points; $text .= "\nPontos de fidelidade: $points."; }
    }
    if ($draft) { $data['draft'] = $draft; $text .= "\nHá um pedido em andamento nesta conversa: " . implode(', ', $draft['labels'] ?? []) . '.'; }
    return mcp_result($text, $data);
}

function mcp_tool_customer_save(array $ctx, array $a): array {
    mcp_require_conversa($ctx);
    if ($a['consentimento'] !== true) throw new McpError('INVALID_ARGS', 'O cliente precisa autorizar o cadastro. Explique que os dados serão usados só para o pedido e pergunte se pode cadastrar.', ['field' => 'consentimento']);
    if ($ctx['phone'] === '') throw new McpError('INVALID_ARGS', 'Peça o WhatsApp do cliente com DDD para fazer o cadastro.', ['field' => 'telefone']);
    $email = strtolower((string)($a['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new McpError('INVALID_ARGS', 'O e-mail informado não é válido.', ['field' => 'email']);
    $address = !empty($a['address']) ? mcp_address($ctx, $a['address']) : null;
    $existing = $ctx['session'] && $ctx['session']['customer_id'] ? mcp_customer((int)$ctx['session']['customer_id']) : customer_lookup_by_phone($ctx['phone']);
    $created = !$existing;
    if ($created) {
        db()->prepare('INSERT INTO customers(tenant_id,name,phone,whatsapp,email,consent_marketing,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([tid(), $a['nome'], $ctx['phone'], $ctx['phone'], $email ?: null, !empty($a['aceita_marketing']) ? 1 : 0, now_utc(), now_utc()]);
        $id = (int)db()->lastInsertId();
    } else {
        // Cadastro que já existe: o agente só atualiza a preferência de promoções; os dados pessoais ficam como a loja gravou.
        $id = (int)$existing['id'];
        if (isset($a['aceita_marketing'])) db()->prepare('UPDATE customers SET consent_marketing=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([$a['aceita_marketing'] ? 1 : 0, now_utc(), $id, tid()]);
    }
    $addressId = null;
    if ($address) {
        $s = db()->prepare('SELECT id FROM customer_addresses WHERE tenant_id=? AND customer_id=? AND street=? AND number=? LIMIT 1');
        $s->execute([tid(), $id, $address['street'], $address['number']]);
        if (!($addressId = (int)$s->fetchColumn())) { save_address($id, ['label' => 'WhatsApp'] + $address); $addressId = (int)db()->lastInsertId(); }
    }
    audit('consent', 'customer', $id, [], ['cadastro' => true, 'marketing' => $a['aceita_marketing'] ?? null, 'conversa' => $ctx['conversa'], 'novo' => $created], 'mcp');
    mcp_session_save($ctx, ['customer_id' => $id, 'phone' => $ctx['phone'], 'verified' => $created || $ctx['trusted_phone'] !== '' ? 1 : (int)($ctx['session']['verified'] ?? 0)]);
    $data = ['created' => $created, 'first_name' => mcp_first_name($created ? $a['nome'] : (string)$existing['name'])];
    if ($addressId) $data['endereco_id'] = $addressId;
    $text = $created ? "Cadastro feito para {$data['first_name']}." : "{$data['first_name']} já tinha cadastro. Pode seguir com o pedido.";
    if ($created) { $data['customer_code'] = mcp_customer_code($id); $text .= " Código do cliente: {$data['customer_code']} (serve para se identificar em outra conversa)."; }
    return mcp_result($text, $data);
}

/* ---------- Endereço, cotação e cupom ---------- */

/** Endereço completo a partir do endereço salvo, do CEP ou dos campos enviados. */
function mcp_address(array $ctx, array $a): array {
    if (!empty($a['endereco_id'])) {
        $s = db()->prepare('SELECT street,number,complement,neighborhood,city,state,cep,reference FROM customer_addresses WHERE id=? AND tenant_id=? AND customer_id=?');
        $s->execute([$a['endereco_id'], tid(), (int)($ctx['session']['customer_id'] ?? 0)]);
        $row = $s->fetch();
        if (!$row) throw new McpError('NOT_FOUND', 'Esse endereço salvo não é deste cliente. Peça o CEP e o número.', ['field' => 'endereco_id']);
        return array_map('strval', $row);
    }
    $cep = only_digits($a['cep'] ?? '');
    if ($cep !== '' && $info = cep_lookup($cep)) foreach (['street', 'neighborhood', 'city', 'state'] as $k) if (trim((string)($a[$k] ?? '')) === '') $a[$k] = (string)$info[$k];
    $missing = [];
    foreach (['street' => 'a rua', 'number' => 'o número', 'neighborhood' => 'o bairro'] as $k => $label) if (trim((string)($a[$k] ?? '')) === '') $missing[$k] = $label;
    if ($missing) throw new McpError('INVALID_ARGS', 'Para a entrega, peça ao cliente ' . implode(' e ', $missing) . '.', ['field' => array_key_first($missing), 'missing' => array_keys($missing)]);
    return ['street' => $a['street'], 'number' => $a['number'], 'complement' => $a['complement'] ?? '', 'neighborhood' => $a['neighborhood'], 'city' => ($a['city'] ?? '') ?: 'Belo Horizonte', 'state' => ($a['state'] ?? '') ?: 'MG', 'cep' => $cep, 'reference' => $a['reference'] ?? ''];
}

/** Itens, subtotal e descontos com as mesmas regras do checkout. */
function mcp_cart(array $items, string $couponCode, array $settings): array {
    $r = capture_response(function () use ($items) { [$list, $subtotal] = store_build_items(db(), $items); ok(['items' => $list, 'subtotal' => $subtotal]); });
    if (!$r['ok']) throw mcp_error_from_store($r);
    ['items' => $list, 'subtotal' => $subtotal] = $r['data'];
    [$combo] = store_combo_discount($list, $settings);
    $coupon = $couponCode !== '' ? mcp_coupon_discount($couponCode, $subtotal, $settings) : 0.0;
    return ['items' => $list, 'subtotal' => $subtotal, 'combo_discount' => $combo, 'coupon_discount' => $coupon, 'discount' => money($combo + $coupon)];
}

function mcp_coupon_discount(string $code, float $subtotal, array $settings): float {
    $c = checkout_fields($settings)['coupon_code'] === 'hidden' ? null : coupon_for_code($code);
    if (!$c || ($c['usage_limit'] !== null && (int)$c['usage_count'] >= (int)$c['usage_limit'])) throw new McpError('INVALID_ARGS', 'Esse cupom não existe, venceu ou já foi todo usado.', ['field' => 'coupon_code']);
    $discount = calculate_discount($c, $subtotal);
    if ($discount <= 0) throw new McpError('BELOW_MINIMUM', 'Esse cupom vale para pedidos a partir de ' . mcp_brl($c['minimum_order']) . '.', ['field' => 'coupon_code', 'minimum_order' => money($c['minimum_order'])]);
    return money($discount);
}

function mcp_tool_quote(array $ctx, array $a): array {
    $settings = store_settings();
    $fulfillment = $a['fulfillment'] ?? 'delivery';
    if ($fulfillment === 'pickup' && !store_flag($settings, 'pickup_enabled', true)) throw new McpError('INVALID_ARGS', 'A loja não está com retirada disponível. Só entrega.', ['field' => 'fulfillment']);
    if ($fulfillment === 'pickup' && empty($a['items'])) throw new McpError('INVALID_ARGS', 'Para calcular a retirada, envie os itens.', ['field' => 'items']);
    $cart = !empty($a['items']) ? mcp_cart($a['items'], (string)($a['coupon_code'] ?? ''), $settings) : null;
    $subtotal = $cart['subtotal'] ?? 0.0;
    $data = ['fulfillment' => $fulfillment, 'delivery_fee' => 0.0, 'fee_pending' => false, 'estimated_minutes' => null]; $lines = [];
    $min = money($settings['order_minimum'] ?? 0);
    if ($fulfillment === 'delivery') {
        if (empty($a['address'])) throw new McpError('INVALID_ARGS', 'Peça o CEP e o número para calcular a entrega.', ['field' => 'address']);
        $address = mcp_address($ctx, $a['address']);
        $q = delivery_quote($address, mcp_checkout_phone($ctx), $subtotal, $settings);
        if (in_array($q['method'], ['fora_do_raio', 'recusado'], true)) throw new McpError('OUT_OF_AREA', $q['message']);
        $area = $q['area'] ?: store_find_area($address['neighborhood'], $address['cep']);
        if ($q['area']) $min = max($min, money($q['area']['minimum_order']));
        $data['delivery_fee'] = money($q['fee']); $data['fee_pending'] = (bool)$q['pending'];
        $data['neighborhood'] = $address['neighborhood'];
        if ($area && (int)$area['estimated_max'] > 0) $data['estimated_minutes'] = ['min' => (int)$area['estimated_min'], 'max' => (int)$area['estimated_max']];
        $lines[] = $q['pending'] ? 'Taxa de entrega: a loja confirma depois do pedido (não dá para pagar online).' : 'Taxa de entrega: ' . ($q['fee'] > 0 ? mcp_brl($q['fee']) : 'grátis') . '.';
        $lines[] = $data['estimated_minutes'] ? "Prazo: {$data['estimated_minutes']['min']} a {$data['estimated_minutes']['max']} minutos." : 'Prazo: não cadastrado para este endereço; diga que a loja confirma.';
    }
    if ($cart) {
        if ($min > 0 && $subtotal < $min) throw new McpError('BELOW_MINIMUM', 'O pedido mínimo é ' . mcp_brl($min) . ' e os itens somam ' . mcp_brl($subtotal) . '. Quer adicionar mais alguma coisa?', ['minimum_order' => $min, 'subtotal' => $subtotal]);
        $total = max(0, money($subtotal - $cart['discount'] + $data['delivery_fee']));
        $labels = array_map(fn($i) => $i['quantity'] . 'x ' . $i['name'], $cart['items']);
        $lines = array_merge(array_map(fn($i) => $i['quantity'] . 'x ' . $i['name'] . ': ' . mcp_brl($i['line_total']), $cart['items']), ['Subtotal: ' . mcp_brl($subtotal)],
            $cart['combo_discount'] > 0 ? ['Desconto do combo: -' . mcp_brl($cart['combo_discount'])] : [], $cart['coupon_discount'] > 0 ? ['Cupom: -' . mcp_brl($cart['coupon_discount'])] : [], $lines,
            ['TOTAL: ' . mcp_brl($total) . ($data['fee_pending'] ? ' + taxa de entrega' : '')]);
        $data += ['items' => array_map(fn($i) => ['name' => $i['name'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'line_total' => $i['line_total']], $cart['items']), 'subtotal' => $subtotal,
            'combo_discount' => $cart['combo_discount'], 'coupon_discount' => $cart['coupon_discount'], 'discount' => $cart['discount'], 'total' => $total];
        mcp_session_save($ctx, ['draft' => json_encode(['labels' => $labels, 'items' => $a['items'], 'fulfillment' => $fulfillment, 'coupon_code' => $a['coupon_code'] ?? ''], JSON_UNESCAPED_UNICODE)]);
    }
    return mcp_result(implode("\n", $lines), $data);
}

function mcp_tool_coupon(array $ctx, array $a): array {
    $settings = store_settings();
    if (!empty($a['items'])) {
        $cart = mcp_cart($a['items'], $a['coupon_code'], $settings);
        return mcp_result('Cupom válido: desconto de ' . mcp_brl($cart['coupon_discount']) . ' neste pedido.', ['valid' => true, 'discount' => $cart['coupon_discount'], 'subtotal' => $cart['subtotal']]);
    }
    mcp_coupon_discount($a['coupon_code'], PHP_INT_MAX, $settings);
    $c = coupon_for_code($a['coupon_code']);
    $value = $c['type'] === 'percent' ? number_format((float)$c['value'], 0, ',', '.') . '%' : mcp_brl($c['value']);
    return mcp_result("Cupom válido: $value de desconto" . ((float)$c['minimum_order'] > 0 ? ' em pedidos a partir de ' . mcp_brl($c['minimum_order']) : '') . '.', ['valid' => true, 'type' => $c['type'], 'value' => money($c['value']), 'minimum_order' => money($c['minimum_order'])]);
}

/* ---------- Pedido ---------- */

/** Telefone como está no cadastro, para o checkout encontrar o mesmo cliente. */
function mcp_checkout_phone(array $ctx): string {
    $c = !empty($ctx['session']['customer_id']) ? mcp_customer((int)$ctx['session']['customer_id']) : ($ctx['phone'] !== '' ? customer_lookup_by_phone($ctx['phone']) : null);
    return $c ? only_digits($c['phone']) : $ctx['phone'];
}

function mcp_order_by_idem(string $idem): ?array {
    $s = db()->prepare('SELECT o.*, m.fingerprint, m.conversa_id FROM orders o LEFT JOIN mcp_orders m ON m.order_id=o.id AND m.tenant_id=o.tenant_id WHERE o.tenant_id=? AND o.idempotency_key=?');
    $s->execute([tid(), $idem]);
    return $s->fetch() ?: null;
}

function mcp_order_link(array $ctx, int $orderId, string $fingerprint): void {
    $insert = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    db()->prepare("$insert INTO mcp_orders(order_id,tenant_id,mcp_client_id,conversa_id,fingerprint,created_at) VALUES(?,?,?,?,?,?)")->execute([$orderId, tid(), $ctx['client']['id'], $ctx['conversa'], $fingerprint, now_utc()]);
}

function mcp_tool_order_create(array $ctx, array $a): array {
    mcp_require_conversa($ctx);
    $settings = store_settings();
    // A chave é isolada por conversa: a chave de um cliente nunca devolve o pedido de outro.
    $idem = 'mcp-' . hash('sha256', tid() . '|' . $ctx['conversa'] . '|' . $a['idempotency_key']);
    $address = $a['fulfillment'] === 'delivery' ? mcp_address($ctx, $a['address'] ?? []) : [];
    $items = array_map(fn($i) => ['flavors' => $i['flavors'], 'size' => $i['size'], 'quantity' => $i['quantity'] ?? 1], $a['items']);
    $fingerprint = hash('sha256', json_encode([$a['fulfillment'], $address['street'] ?? '', $address['number'] ?? '', $items, strtoupper((string)($a['coupon_code'] ?? ''))], JSON_UNESCAPED_UNICODE));

    if ($found = mcp_order_by_idem($idem)) {
        if ($found['fingerprint'] !== null && $found['fingerprint'] !== $fingerprint) throw new McpError('INVALID_ARGS', 'Essa idempotency_key já foi usada em outro pedido desta conversa. Para um pedido novo, gere uma chave nova.', ['field' => 'idempotency_key']);
        mcp_order_link($ctx, (int)$found['id'], $fingerprint);
        return mcp_order_result($ctx, $found, $settings, true, $a['payment_method']);
    }
    // Mesmo pedido repetido em seguida com outra chave (o hub reenviou a mensagem): devolve o que já existe.
    $s = db()->prepare("SELECT o.* FROM mcp_orders m JOIN orders o ON o.id=m.order_id AND o.tenant_id=m.tenant_id WHERE m.tenant_id=? AND m.conversa_id=? AND m.fingerprint=? AND m.created_at>=? AND o.status<>'cancelled' ORDER BY o.id DESC LIMIT 1");
    $s->execute([tid(), $ctx['conversa'], $fingerprint, gmdate('Y-m-d H:i:s', time() - 120)]);
    if ($recent = $s->fetch()) return mcp_order_result($ctx, $recent, $settings, true, $a['payment_method']);

    if (!mcp_store_open($settings)) throw mcp_closed_error();
    if ($ctx['phone'] === '') throw new McpError('INVALID_ARGS', 'Peça o WhatsApp do cliente com DDD para concluir o pedido.', ['field' => 'telefone']);
    $customer = !empty($ctx['session']['customer_id']) ? mcp_customer((int)$ctx['session']['customer_id']) : customer_lookup_by_phone($ctx['phone']);
    $name = $customer ? (string)$customer['name'] : (string)($a['nome'] ?? '');
    if ($name === '') throw new McpError('INVALID_ARGS', 'Pergunte o nome do cliente para concluir o pedido.', ['field' => 'nome']);

    $data = ['customer' => ['name' => $name, 'phone' => mcp_checkout_phone($ctx), 'email' => $a['email'] ?? ''], 'fulfillment' => $a['fulfillment'], 'address' => $address, 'payment_method' => $a['payment_method'],
        'change_for' => $a['change_for'] ?? '', 'coupon_code' => $a['coupon_code'] ?? '', 'notes' => $a['notes'] ?? '', 'items' => $items, 'idempotency_key' => $idem, 'utm' => ['source' => 'whatsapp', 'medium' => 'agente']];
    unset($_SERVER['HTTP_IDEMPOTENCY_KEY']);
    try { $r = capture_response(fn() => store_checkout($data, false, null, 'whatsapp')); }
    catch (PDOException $e) {
        // Duas entregas da mesma mensagem ao mesmo tempo: a segunda bate na chave única e devolve o pedido da primeira.
        if ((string)$e->getCode() !== '23000' || !($found = mcp_order_by_idem($idem))) throw $e;
        return mcp_order_result($ctx, $found, $settings, true, $a['payment_method']);
    }
    if (!$r['ok']) throw mcp_error_from_store($r);
    mcp_order_link($ctx, (int)$r['data']['id'], $fingerprint);
    $order = mcp_order_by_idem($idem);
    $pixError = (string)($r['data']['payment']['error'] ?? '');
    if ($pixError !== '') mcp_register_failure($ctx['client']);
    if (!$customer) $ctx = mcp_session_save($ctx, ['verified' => 1]); // cadastro nasceu nesta conversa
    return mcp_order_result($ctx, $order, $settings, !empty($r['data']['duplicate']), $a['payment_method'], $pixError, $r['data']['area'] ?? null);
}

/** Resposta de pedido.criar. Em repetição, reaproveita o Pix válido ou troca para pagamento na entrega. */
function mcp_order_result(array $ctx, array $order, array $settings, bool $duplicate, string $method, string $pixError = '', ?array $area = null): array {
    $code = substr((string)$order['external_order_id'], 5);
    mcp_session_save($ctx, ['last_order_code' => $code, 'customer_id' => (int)$order['customer_id'], 'phone' => $ctx['phone'] ?: null, 'draft' => null]);
    $open = $order['status'] !== 'cancelled' && $order['payment_status'] !== 'paid';
    if ($duplicate && $open && $order['payment_method'] === 'mp_pix' && in_array($method, DELIVERY_METHODS, true) && payment_method_allowed($method, store_payment_options($settings))) {
        mp_cancel_pending($order, $settings);
        order_pay_on_delivery($order, $method, 'mcp');
    }
    $order = mp_order_by_code($code);
    $url = mcp_order_url($code); $extra = []; $pix = null;
    if ($order['payment_method'] === 'mp_pix' && $open && $pixError === '') {
        $p = mp_create_pix($order, $settings, filter_var($order['customer_email'] ?? '', FILTER_VALIDATE_EMAIL) ?: mcp_pix_email($settings, $code));
        if (!empty($p['error'])) { $pixError = $p['error']; mcp_register_failure($ctx['client']); } else $pix = $p;
    }
    $snapshot = json_decode((string)$order['delivery_address'], true) ?: [];
    $data = ['id' => (int)$order['id'], 'code' => $code, 'status' => $order['status'], 'duplicate' => $duplicate, 'subtotal' => money($order['subtotal']), 'discount' => money($order['discount']), 'delivery_fee' => money($order['delivery_fee']),
        'fee_pending' => !empty($snapshot['fee_pending']), 'total' => money($order['total']), 'payment_method' => $order['payment_method'], 'payment_status' => $order['payment_status'], 'tracking_url' => $url];
    $lines = [($duplicate ? 'Este pedido já estava registrado' : 'Pedido criado') . ": #{$order['id']}, código $code.", 'Total: ' . mcp_brl($order['total']) . ($data['fee_pending'] ? ' + taxa de entrega, que a loja vai confirmar.' : '.'), 'Pagamento: ' . payment_label((string)$order['payment_method']) . '.'];
    if ($area && $area['estimated_max'] > 0) { $data['estimated_minutes'] = ['min' => $area['estimated_min'], 'max' => $area['estimated_max']]; $lines[] = "Prazo: {$area['estimated_min']} a {$area['estimated_max']} minutos."; }
    if ($order['status'] === 'cancelled') $lines[] = 'Atenção: este pedido está cancelado. Para pedir de novo, use outra idempotency_key.';
    if ($pix) {
        $data['pix'] = ['copy_paste' => $pix['pix']['qr_code'], 'ticket_url' => $pix['pix']['ticket_url'] ?? '', 'expires_at' => $pix['expires_at']];
        $lines[] = 'Pix copia e cola (envie em uma mensagem separada):'; $lines[] = $pix['pix']['qr_code'];
        if ($pix['expires_at'] && $ts = strtotime((string)$pix['expires_at'])) $lines[] = 'O Pix vale até ' . date('H:i', $ts) . '.';
        if ($ctx['cfg']['mcp_qr_image'] === '1' && !empty($pix['pix']['qr_code_base64'])) $extra[] = ['type' => 'image', 'data' => $pix['pix']['qr_code_base64'], 'mimeType' => 'image/png'];
    }
    if ($pixError !== '') {
        $data['pix_error'] = true;
        $alt = array_diff_key(mcp_payment_methods($settings), ['mp_pix' => 1]);
        $lines[] = 'O pedido foi criado, mas o Pix não foi gerado agora. O cliente pode pagar pelo link do pedido' . ($alt ? ' ou pagar na entrega: chame a ferramenta de novo com a mesma idempotency_key e payment_method ' . implode(', ', array_keys($alt)) . '.' : '.');
    }
    $lines[] = "Acompanhar: $url";
    return mcp_result(implode("\n", $lines), $data, $extra);
}

/** Pedido pelo código ou, sem código, o último da conversa (ou do cliente confirmado). */
function mcp_find_order(array $ctx, string $code): array {
    if ($code === '') $code = (string)($ctx['session']['last_order_code'] ?? '');
    if ($code === '' && !empty($ctx['session']['customer_id']) && (int)$ctx['session']['verified']) {
        $s = db()->prepare("SELECT external_order_id FROM orders WHERE tenant_id=? AND customer_id=? AND external_order_id LIKE 'loja-%' ORDER BY id DESC LIMIT 1");
        $s->execute([tid(), $ctx['session']['customer_id']]);
        $code = substr((string)$s->fetchColumn(), 5);
    }
    if ($code === '') throw new McpError('NOT_FOUND', 'Não encontrei pedido nesta conversa. Peça o código do pedido (8 letras e números).');
    $r = capture_response(fn() => ok(mp_order_by_code($code)));
    if (!$r['ok']) throw new McpError('NOT_FOUND', 'Não encontrei um pedido com esse código. Confira com o cliente.');
    return $r['data'];
}

function mcp_order_status_data(array $order): array {
    $settings = store_settings();
    mp_refresh_order($order, $settings);
    $code = substr((string)$order['external_order_id'], 5);
    $track = capture_response(fn() => store_track($code))['data'];
    $pickup = $track['fulfillment'] === 'pickup';
    $status = MCP_STATUS_TEXT[$track['status']] ?? $track['status'];
    if ($track['status'] === 'ready') $status = $pickup ? 'pronto para retirada' : 'pronto, aguardando sair para entrega';
    if ($track['status'] === 'delivered' && $pickup) $status = 'retirado';
    $pay = ['paid' => 'pago', 'pending' => 'aguardando pagamento', 'on_delivery' => $pickup ? 'paga na retirada' : 'paga na entrega', 'failed' => 'pagamento não aprovado ou vencido', 'refunded' => 'estornado', 'review' => 'em conferência pela loja'][$track['payment_status']] ?? $track['payment_status'];
    $text = "Pedido #{$track['id']} ($code): $status.\nItens: " . implode(', ', array_map(fn($i) => $i['quantity'] . 'x ' . $i['name'], $track['items'])) . "\nTotal: " . mcp_brl($track['total']) . ", {$track['payment_label']}, $pay.\nAcompanhar: " . mcp_order_url($code);
    return [$text, ['id' => $track['id'], 'code' => $code, 'status' => $track['status'], 'status_text' => $status, 'fulfillment' => $track['fulfillment'], 'payment_method' => $track['payment_method'], 'payment_status' => $track['payment_status'],
        'total' => $track['total'], 'items' => array_map(fn($i) => ['name' => $i['name'], 'quantity' => (int)$i['quantity']], $track['items']), 'created_at' => gmdate(DATE_ATOM, utc_to_ts($track['created_at'])), 'updated_at' => gmdate(DATE_ATOM, utc_to_ts($track['updated_at'])), 'tracking_url' => mcp_order_url($code)]];
}

function mcp_tool_order_status(array $ctx, array $a): array {
    [$text, $data] = mcp_order_status_data(mcp_find_order($ctx, (string)($a['codigo'] ?? '')));
    return mcp_result($text, $data);
}

function mcp_tool_order_cancel(array $ctx, array $a): array {
    mcp_require_conversa($ctx);
    $order = mcp_find_order($ctx, (string)($a['codigo'] ?? ''));
    $s = db()->prepare('SELECT conversa_id FROM mcp_orders WHERE tenant_id=? AND order_id=?');
    $s->execute([tid(), $order['id']]);
    $sameChat = (string)$s->fetchColumn() === $ctx['conversa'];
    $owner = !empty($ctx['session']['customer_id']) && (int)$ctx['session']['verified'] && (int)$ctx['session']['customer_id'] === (int)$order['customer_id'];
    if (!$sameChat && !$owner) throw mcp_mismatch($ctx);
    $code = substr((string)$order['external_order_id'], 5);
    if ($order['status'] === 'cancelled') return mcp_result("O pedido #{$order['id']} já estava cancelado.", ['code' => $code, 'status' => 'cancelled']);
    $settings = store_settings();
    mp_refresh_order($order, $settings);
    $order = mp_order_by_code($code);
    $limit = $ctx['cfg']['mcp_cancel_until'];
    if (!in_array($order['status'], MCP_CANCEL_STATUSES[$limit] ?? MCP_CANCEL_STATUSES['received'], true)) {
        $status = MCP_STATUS_TEXT[$order['status']] ?? $order['status'];
        throw new McpError('CANCEL_NOT_ALLOWED', "O pedido #{$order['id']} está $status e não pode mais ser cancelado por aqui. Quer que eu chame alguém da loja?", ['status' => $order['status']]);
    }
    if (in_array($order['payment_method'], MP_ONLINE_METHODS, true) && in_array($order['payment_status'], ['paid', 'review'], true)) {
        throw new McpError('CANCEL_NOT_ALLOWED', "O pedido #{$order['id']} já foi pago online. O cancelamento com devolução é feito por uma pessoa da loja. Quer que eu chame alguém?", ['status' => $order['status'], 'payment_status' => $order['payment_status']]);
    }
    $r = capture_response(fn() => transition_order((int)$order['id'], 'cancelled'));
    if (!$r['ok']) throw mcp_error_from_store($r);
    mp_cancel_pending($order, $settings);
    return mcp_result("Pedido #{$order['id']} cancelado.", ['code' => $code, 'status' => 'cancelled']);
}
