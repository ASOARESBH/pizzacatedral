<?php
declare(strict_types=1);
/**
 * Loja virtual (e-commerce) — rotas públicas consumidas pela página inicial.
 *
 *   GET  /api/v1/store/bootstrap      configurações públicas, categorias, produtos e áreas de entrega
 *   POST /api/v1/store/checkout       cria o pedido (preço, taxa e desconto calculados no servidor)
 *   GET  /api/v1/store/track/{codigo} status do pedido para o cliente acompanhar
 *   POST /api/v1/orders/manual        pedido lançado pela equipe no painel (porta, telefone, WhatsApp...)
 *   PUT  /api/v1/orders/{id}          edição do pedido pela equipe (bloqueada após sair para entrega ou com pagamento online)
 *
 * A loja é servida pelo mesmo domínio da API, por isso não precisa de token: o servidor
 * nunca confia em preços ou taxas enviados pelo navegador.
 */

const STORE_PUBLIC_SETTINGS = [
    'store_name', 'tagline', 'whatsapp', 'phone_display', 'address', 'city', 'instagram', 'ifood_url',
    'promo_title', 'promo_subtitle', 'promo_note', 'store_open', 'closed_message', 'opening_hours',
    'pickup_enabled', 'delivery_unlisted', 'order_minimum', 'currency', 'logo_url', 'theme_color',
    'combo_label', 'combo_price', 'combo_size_slug', 'combo_product_slug', 'google_business_url', 'delivery_mode', 'pizza_slices',
    'business_hours_enabled', 'business_hours', 'accept_outside_hours',
];

const STORE_WEEKDAYS = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
const STORE_WEEKDAYS_SHORT = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

/** Grade semanal (0 = domingo): ['open' => bool, 'start' => 'HH:MM', 'end' => 'HH:MM']. Fechamento <= abertura = passa da meia-noite. */
function store_hours_schedule(array $settings): array {
    $cfg = json_decode((string)($settings['business_hours'] ?? ''), true);
    $time = fn($v, $d) => is_string($v) && preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $v) ? str_pad($v, 5, '0', STR_PAD_LEFT) : $d;
    $out = [];
    for ($d = 0; $d < 7; $d++) {
        $row = is_array($cfg) && is_array($cfg[$d] ?? null) ? $cfg[$d] : [];
        $out[$d] = ['open' => is_array($cfg) ? !empty($row['open']) : true, 'start' => $time($row['start'] ?? null, '18:00'), 'end' => $time($row['end'] ?? null, '23:30')];
    }
    return $out;
}

function store_hour_label(string $hhmm): string {
    [$h, $m] = explode(':', $hhmm);
    return $h . 'h' . ($m === '00' ? '' : $m);
}

/** Texto do horário para o cliente, agrupando dias seguidos (Seg → Dom) com o mesmo horário. Ex.: "Ter a Dom, 18h às 00h". */
function store_hours_summary(array $schedule): string {
    $groups = [];
    foreach ([1, 2, 3, 4, 5, 6, 0] as $d) {
        $r = $schedule[$d];
        if (!$r['open']) continue;
        $key = $r['start'] . '-' . $r['end'];
        $last = count($groups) - 1;
        if ($last >= 0 && $groups[$last]['key'] === $key && $groups[$last]['to'] === ($d === 0 ? 6 : $d - 1)) $groups[$last]['to'] = $d;
        else $groups[] = ['key' => $key, 'from' => $d, 'to' => $d, 'start' => $r['start'], 'end' => $r['end']];
    }
    if (!$groups) return 'Sem dias de atendimento';
    return implode(' · ', array_map(function ($g) {
        $days = STORE_WEEKDAYS_SHORT[$g['from']];
        if ($g['to'] !== $g['from']) $days .= (($g['to'] - $g['from'] + 7) % 7 === 1 ? ' e ' : ' a ') . STORE_WEEKDAYS_SHORT[$g['to']];
        return $days . ', ' . store_hour_label($g['start']) . ' às ' . store_hour_label($g['end']);
    }, $groups));
}

/**
 * Situação do horário de funcionamento agora.
 * enabled = controle por dias ligado; open_now = dentro do horário; can_order = o cliente pode finalizar
 * (dentro do horário, ou fora dele com "aceitar pedidos fora do horário" marcado).
 */
function store_hours_status(array $settings, ?int $ts = null): array {
    $schedule = store_hours_schedule($settings);
    $enabled = store_flag($settings, 'business_hours_enabled', false);
    $acceptOutside = store_flag($settings, 'accept_outside_hours', false);
    $summary = store_hours_summary($schedule);
    $base = ['enabled' => $enabled, 'accept_outside' => $acceptOutside, 'summary' => $summary, 'schedule' => $schedule];
    if (!$enabled) return $base + ['open_now' => true, 'can_order' => true, 'closes_at' => null, 'next_open' => null, 'message' => ''];

    $now = (new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $window = function (DateTimeImmutable $day, array $r): array {
        [$sh, $sm] = array_map('intval', explode(':', $r['start'])); [$eh, $em] = array_map('intval', explode(':', $r['end']));
        $start = $day->setTime($sh, $sm); $end = $day->setTime($eh, $em);
        if ($end <= $start) $end = $end->modify('+1 day'); // horário que passa da meia-noite (ex.: 18h às 00h)
        return [$start, $end];
    };
    foreach ([-1, 0] as $offset) {
        $day = $now->setTime(0, 0)->modify("$offset day"); $r = $schedule[(int)$day->format('w')];
        if (!$r['open']) continue;
        [$start, $end] = $window($day, $r);
        if ($now >= $start && $now < $end) return $base + ['open_now' => true, 'can_order' => true, 'closes_at' => $end->format('H:i'), 'next_open' => null, 'message' => ''];
    }
    $next = null; $nextAt = null;
    for ($offset = 0; $offset <= 7 && !$next; $offset++) {
        $day = $now->setTime(0, 0)->modify("+$offset day"); $r = $schedule[(int)$day->format('w')];
        if (!$r['open']) continue;
        [$start] = $window($day, $r);
        if ($start > $now) $nextAt = $start->format(DATE_ATOM);
        if ($start > $now) $next = ($offset === 0 ? 'hoje' : ($offset === 1 ? 'amanhã' : ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'][(int)$day->format('w')])) . ' às ' . store_hour_label($start->format('H:i'));
    }
    $message = 'Estamos fora do horário de atendimento.' . ($next ? " Retornaremos $next." : '') . " Horário da loja: $summary.";
    return $base + ['open_now' => false, 'can_order' => $acceptOutside, 'closes_at' => null, 'next_open' => $next, 'next_open_at' => $nextAt, 'message' => $message];
}

/** Campos opcionais do formulário de pedido: hidden (não aparece), optional ou required. Nome, WhatsApp e endereço são sempre obrigatórios. */
const CHECKOUT_FIELDS = ['email' => 'optional', 'complement' => 'optional', 'reference' => 'optional', 'notes' => 'optional', 'coupon_code' => 'optional'];
const CHECKOUT_FIELD_RULES = ['email' => ['hidden', 'optional', 'required'], 'complement' => ['hidden', 'optional', 'required'], 'reference' => ['hidden', 'optional', 'required'], 'notes' => ['hidden', 'optional', 'required'], 'coupon_code' => ['hidden', 'optional']];

function checkout_fields(array $settings): array {
    $cfg = json_decode((string)($settings['checkout_fields'] ?? ''), true);
    $out = [];
    foreach (CHECKOUT_FIELDS as $k => $def) {
        $v = is_array($cfg) ? (string)($cfg[$k] ?? $def) : $def;
        $out[$k] = in_array($v, CHECKOUT_FIELD_RULES[$k], true) ? $v : $def;
    }
    return $out;
}

/** Sequência do pedido: 'free' (cliente navega pelas abas) ou 'sequence' (ao adicionar um item, vai para a próxima categoria). */
function order_flow(array $settings, array $categories): array {
    $mode = ($settings['order_flow_mode'] ?? 'free') === 'sequence' ? 'sequence' : 'free';
    $valid = array_column($categories, 'slug');
    $steps = [];
    foreach (explode(',', (string)($settings['order_flow'] ?? '')) as $slug) {
        $slug = trim($slug);
        if ($slug !== '' && in_array($slug, $valid, true) && !in_array($slug, $steps, true)) $steps[] = $slug;
    }
    if (count($steps) < 2) $mode = 'free';
    return ['mode' => $mode, 'steps' => $steps];
}

function store_routes(array $segments): never {
    $action = $segments[1] ?? '';
    rate_limit('store:' . tid() . ':' . client_ip(), (int)env_value('STORE_RATE_LIMIT', '90'));
    if ($action === 'bootstrap' && method() === 'GET') store_bootstrap();
    if ($action === 'checkout' && method() === 'POST') store_checkout(request_json());
    if ($action === 'cep' && method() === 'GET') store_cep_route((string)($segments[2] ?? $_GET['cep'] ?? ''));
    if ($action === 'delivery-quote' && method() === 'POST') store_quote_route(request_json());
    if ($action === 'payment') store_payment_route((string)($segments[2] ?? ''));
    if ($action === 'track' && method() === 'GET') store_track((string)($segments[2] ?? $_GET['code'] ?? ''));
    fail('Rota da loja não encontrada.', 404);
}

function tenant_query(string $sql, array $params = []): array { $s = db()->prepare($sql); $s->execute([tid(), ...$params]); return $s->fetchAll(); }

function store_settings(): array {
    $q = db()->prepare('SELECT setting_key, setting_value FROM settings WHERE tenant_id=?'); $q->execute([tid()]); $rows = $q->fetchAll();
    $all = [];
    foreach ($rows as $row) $all[$row['setting_key']] = (string)$row['setting_value'];
    return $all;
}

function store_flag(array $settings, string $key, bool $default): bool {
    if (!array_key_exists($key, $settings) || $settings[$key] === '') return $default;
    return filter_var($settings[$key], FILTER_VALIDATE_BOOLEAN);
}

function store_bootstrap(): never { ok(store_bootstrap_data()); }

/** Dados da vitrine da loja atual (também embutidos no HTML pelo index.php). */
function store_bootstrap_data(): array {
    $settings = store_settings();
    $public = [];
    foreach (STORE_PUBLIC_SETTINGS as $key) if (array_key_exists($key, $settings)) $public[$key] = $settings[$key];
    $hours = store_hours_status($settings);
    unset($hours['schedule']);
    if ($hours['enabled']) $public['opening_hours'] = $hours['summary']; // com a grade ligada, a loja mostra o horário dos dias configurados

    $categories = tenant_query('SELECT id,name,slug,display_order FROM categories WHERE tenant_id=? AND active=1 ORDER BY display_order,name');
    $products = tenant_query('SELECT p.id,p.category_id,p.name,p.slug,p.description,p.image_url,p.featured,p.display_order,c.slug category_slug FROM products p LEFT JOIN categories c ON c.id=p.category_id AND c.tenant_id=p.tenant_id WHERE p.tenant_id=? AND p.active=1 AND p.available=1 AND (c.id IS NULL OR c.active=1) ORDER BY c.display_order,p.display_order,p.name');
    $sizes = tenant_query('SELECT id,product_id,name,slug,price,display_order FROM product_sizes WHERE tenant_id=? AND active=1 ORDER BY display_order,price');
    $byProduct = [];
    foreach ($sizes as $s) { $s['price'] = money($s['price']); $byProduct[(int)$s['product_id']][] = $s; }
    $catalog = [];
    foreach ($products as $p) {
        $p['sizes'] = $byProduct[(int)$p['id']] ?? [];
        if ($p['sizes']) $catalog[] = $p;
    }
    $areas = tenant_query('SELECT id,name,neighborhood,cep,delivery_fee,minimum_order,estimated_min,estimated_max FROM delivery_areas WHERE tenant_id=? AND active=1 ORDER BY name');
    foreach ($areas as &$a) { $a['delivery_fee'] = money($a['delivery_fee']); $a['minimum_order'] = money($a['minimum_order']); }
    return ['settings' => $public, 'categories' => $categories, 'products' => $catalog, 'delivery_areas' => $areas, 'payments' => store_payment_options($settings),
        'checkout_fields' => checkout_fields($settings), 'order_flow' => order_flow($settings, $categories), 'hours' => $hours];
}

function store_normalize(string $value): string {
    $value = function_exists('mb_strtolower') ? mb_strtolower(trim($value)) : strtolower(trim($value));
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    return preg_replace('/[^a-z0-9]+/', ' ', $ascii !== false ? $ascii : $value) ?? '';
}

/** Encontra a área de entrega pelo bairro (sem acento/maiúscula) ou pelo prefixo do CEP. */
function store_find_area(string $neighborhood, string $cep): ?array {
    $areas = tenant_query('SELECT * FROM delivery_areas WHERE tenant_id=? AND active=1');
    $n = trim(store_normalize($neighborhood));
    $digits = preg_replace('/\D/', '', $cep) ?? '';
    foreach ($areas as $area) {
        if ($n !== '' && ($n === trim(store_normalize((string)$area['neighborhood'])) || $n === trim(store_normalize((string)$area['name'])))) return $area;
    }
    foreach ($areas as $area) {
        $prefix = preg_replace('/\D/', '', (string)$area['cep']) ?? '';
        if ($prefix !== '' && $digits !== '' && str_starts_with($digits, $prefix)) return $area;
    }
    return null;
}

/** Monta os itens com preços oficiais. Pizza meio a meio cobra o maior preço entre os sabores. */
function store_build_items(PDO $pdo, array $items): array {
    if (!$items || count($items) > 40) fail('O pedido precisa ter de 1 a 40 itens.', 422);
    $sizeStmt = $pdo->prepare('SELECT ps.id size_id, ps.name size_name, ps.slug size_slug, ps.price, p.id product_id, p.name product_name, p.slug product_slug, (SELECT c.slug FROM categories c WHERE c.id=p.category_id) category_slug FROM product_sizes ps JOIN products p ON p.id=ps.product_id AND p.tenant_id=ps.tenant_id WHERE p.tenant_id=? AND p.id=? AND p.active=1 AND p.available=1 AND ps.active=1 AND (ps.slug=? OR ps.id=?) LIMIT 1');
    $result = []; $subtotal = 0.0;
    foreach ($items as $item) {
        if (!is_array($item)) fail('Item inválido.', 422);
        $flavors = array_values(array_unique(array_map('intval', (array)($item['flavors'] ?? [$item['product_id'] ?? 0]))));
        $flavors = array_values(array_filter($flavors));
        if (count($flavors) < 1 || count($flavors) > 2) fail('Cada pizza pode ter 1 ou 2 sabores.', 422);
        $sizeKey = safe_string($item['size'] ?? '', 40);
        $qty = max(1, min(20, (int)($item['quantity'] ?? 1)));
        $parts = [];
        foreach ($flavors as $productId) {
            $sizeStmt->execute([tid(), $productId, $sizeKey, ctype_digit($sizeKey) ? (int)$sizeKey : 0]);
            $row = $sizeStmt->fetch();
            if (!$row) fail('Um dos itens não está disponível nesse tamanho.', 422, ['product_id' => $productId, 'size' => $sizeKey]);
            $parts[] = $row;
        }
        if (count($parts) === 2 && $parts[0]['size_slug'] !== $parts[1]['size_slug']) fail('Os dois sabores precisam ser do mesmo tamanho.', 422);
        $unit = money(max(array_map(fn($p) => (float)$p['price'], $parts)));
        if ($unit <= 0) fail('Item sem preço cadastrado.', 422);
        $name = count($parts) === 2
            ? sprintf('½ %s + ½ %s', $parts[0]['product_name'], $parts[1]['product_name'])
            : $parts[0]['product_name'];
        $name .= ' (' . $parts[0]['size_name'] . ')';
        $line = money($unit * $qty);
        $subtotal += $line;
        $result[] = ['product_id' => (int)$parts[0]['product_id'], 'size_id' => (int)$parts[0]['size_id'], 'name' => $name, 'quantity' => $qty, 'unit_price' => $unit, 'line_total' => $line,
            'size_slug' => $parts[0]['size_slug'], 'product_slug' => count($parts) === 1 ? $parts[0]['product_slug'] : '', 'is_pizza' => $parts[0]['category_slug'] === 'pizzas'];
    }
    return [$result, money($subtotal)];
}

/**
 * Combo da loja (configurações combo_*): cada par "pizza do tamanho X + produto Y" sai pelo preço do combo.
 * Ex.: Pizza Grande + Coca-Cola 2 L por R$ 63,00. Devolve [desconto, quantidade de combos].
 */
function store_combo_discount(array $items, array $settings): array {
    $price = money(str_replace(',', '.', (string)($settings['combo_price'] ?? '')));
    $size = (string)($settings['combo_size_slug'] ?? ''); $prod = (string)($settings['combo_product_slug'] ?? '');
    if ($price <= 0 || $size === '' || $prod === '') return [0.0, 0];
    $pizzas = []; $extras = [];
    foreach ($items as $it) {
        if (!empty($it['is_pizza']) && $it['size_slug'] === $size) for ($i = 0; $i < $it['quantity']; $i++) $pizzas[] = (float)$it['unit_price'];
        if (($it['product_slug'] ?? '') === $prod) for ($i = 0; $i < $it['quantity']; $i++) $extras[] = (float)$it['unit_price'];
    }
    rsort($pizzas); rsort($extras);
    $n = min(count($pizzas), count($extras)); $discount = 0.0;
    for ($i = 0; $i < $n; $i++) $discount += max(0, $pizzas[$i] + $extras[$i] - $price);
    return [money($discount), $n];
}

/** Canais de um pedido manual (lançado pela equipe no painel). */
const MANUAL_CHANNELS = ['balcao' => 'Balcão / porta', 'telefone' => 'Telefone', 'whatsapp' => 'WhatsApp', 'outro' => 'Outro'];

/** POST orders/manual: mesmo cadastro do pedido online, lançado pela equipe; entra com origem "manual". */
function admin_manual_order(array $data): never {
    require_permission('orders.manage');
    store_checkout($data, true);
}

/** Motivo pelo qual o pedido não pode mais ser editado, ou null se pode. */
function order_edit_lock(array $order): ?string {
    if (in_array($order['status'], ['out_for_delivery', 'delivered'], true)) return 'O pedido já saiu para entrega e não pode mais ser editado.';
    if ($order['status'] === 'cancelled') return 'Pedido cancelado não pode ser editado.';
    if (in_array((string)$order['payment_method'], MP_ONLINE_METHODS, true)) return 'Pedido com pagamento online (Mercado Pago) não pode ser editado.';
    $s = db()->prepare("SELECT 1 FROM deliveries WHERE tenant_id=? AND order_id=? AND status IN ('accepted','delivered') LIMIT 1");
    $s->execute([tid(), (int)$order['id']]);
    if ($s->fetchColumn()) return 'O entregador já aceitou a entrega; o pedido não pode mais ser editado.';
    return null;
}

/** PUT orders/{id}: a equipe edita itens, cliente, entrega e pagamento com as mesmas regras do pedido manual. */
function admin_edit_order(int $id, array $data): never {
    require_permission('orders.manage');
    $s = db()->prepare('SELECT * FROM orders WHERE id=? AND tenant_id=?');
    $s->execute([$id, tid()]);
    $order = $s->fetch();
    if (!$order) fail('Pedido não encontrado.', 404);
    if ($lock = order_edit_lock($order)) fail($lock, 409, ['locked' => true]);
    store_checkout($data, true, $order);
}

/**
 * Cria o pedido com preços, taxa e desconto calculados no servidor.
 * $manual = true quando a equipe lança o pedido no painel: vale com a loja fechada, sem pedido mínimo,
 * pagamento presencial (dinheiro, cartão ou Pix), telefone opcional na retirada e taxa de entrega informada à mão.
 * $edit = pedido existente: recalcula tudo com as mesmas regras e atualiza o pedido em vez de criar outro.
 * $origin = canal do pedido do cliente: 'loja' (site) ou 'whatsapp' (agente via MCP, onde o e-mail é sempre opcional).
 */
function store_checkout(array $data, bool $manual = false, ?array $edit = null, string $origin = 'loja'): never {
    $whatsapp = !$manual && $origin === 'whatsapp';
    $settings = store_settings();
    $editMeta = $edit ? (json_decode((string)$edit['delivery_address'], true) ?: []) : [];
    $manualSource = $edit ? $edit['source'] === 'manual' : $manual; // origem do pedido (a edição não muda Online/Manual)
    if (!$manual && !store_flag($settings, 'store_open', true)) fail($settings['closed_message'] ?? 'A loja está fechada no momento.', 423);
    if (!$manual && !($hours = store_hours_status($settings))['can_order']) fail($hours['message'], 423, ['outside_hours' => true, 'next_open' => $hours['next_open']]);

    $fulfillment = ($data['fulfillment'] ?? 'delivery') === 'pickup' ? 'pickup' : 'delivery';
    $customer = (array)($data['customer'] ?? []);
    $name = safe_string($customer['name'] ?? '', 120);
    $phone = preg_replace('/\D/', '', (string)($customer['phone'] ?? '')) ?? '';
    if ($name === '') fail($manual ? 'Informe o nome do cliente.' : 'Informe seu nome.', 422, ['field' => 'name']);
    $phoneOptional = $manual && $fulfillment === 'pickup' && $phone === '';
    if (!$phoneOptional && (strlen($phone) < 10 || strlen($phone) > 13)) fail('Informe um telefone com DDD.', 422, ['field' => 'phone']);

    if (!$manual && $fulfillment === 'pickup' && !store_flag($settings, 'pickup_enabled', true)) fail('Retirada no local indisponível.', 422);
    $payment = (string)($data['payment_method'] ?? '');
    $payOptions = store_payment_options($settings);
    $allowed = $manual ? in_array($payment, DELIVERY_METHODS, true) : payment_method_allowed($payment, $payOptions);
    if (!$allowed) fail('Escolha a forma de pagamento.', 422, ['field' => 'payment_method']);
    $online = in_array($payment, MP_ONLINE_METHODS, true);
    $channel = $manualSource ? (string)($data['channel'] ?? $editMeta['canal'] ?? 'balcao') : '';
    if ($manualSource && !isset(MANUAL_CHANNELS[$channel])) $channel = 'outro';
    $paidNow = $manual && !empty($data['paid']);
    $feeOverride = $manual && isset($data['delivery_fee']) && trim((string)$data['delivery_fee']) !== '' ? money(str_replace(',', '.', (string)$data['delivery_fee'])) : null;
    $email = strtolower(safe_string($customer['email'] ?? '', 180));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('E-mail inválido.', 422, ['field' => 'email']);
    $fields = checkout_fields($settings);
    // No pedido manual todos os campos opcionais ficam disponíveis e nenhum é obrigatório.
    if ($manual) $fields = array_map(fn() => 'optional', $fields);
    if ($fields['email'] === 'hidden' && $payment !== 'mp_pix') $email = '';
    if ($payment === 'mp_pix' && $email === '' && !$whatsapp) fail('Informe seu e-mail para receber o Pix do Mercado Pago.', 422, ['field' => 'email']);
    if ($fields['email'] === 'required' && $email === '' && !$whatsapp) fail('Informe seu e-mail para acompanhar o pedido.', 422, ['field' => 'email']);
    $customerNotes = $fields['notes'] === 'hidden' ? '' : safe_string($data['notes'] ?? '', 500);
    if ($fields['notes'] === 'required' && $customerNotes === '') fail('Preencha as observações do pedido.', 422, ['field' => 'notes']);
    if ($fields['coupon_code'] === 'hidden') $data['coupon_code'] = '';
    $changeFor = $payment === 'cash' && isset($data['change_for']) && $data['change_for'] !== '' ? money(str_replace(',', '.', (string)$data['change_for'])) : null;

    $pdo = db();
    [$items, $subtotal] = store_build_items($pdo, (array)($data['items'] ?? []));
    $minimum = money($settings['order_minimum'] ?? 0);
    if (!$manual && $minimum > 0 && $subtotal < $minimum) fail('Pedido abaixo do valor mínimo de ' . number_format($minimum, 2, ',', '.') . '.', 422, ['error_code' => 'BELOW_MINIMUM', 'minimum_order' => $minimum]);

    $address = []; $area = null; $deliveryFee = 0.0; $feePending = false;
    if ($fulfillment === 'delivery') {
        $a = (array)($data['address'] ?? []);
        foreach (['street' => 'rua', 'number' => 'número', 'neighborhood' => 'bairro'] as $field => $label) {
            if (trim((string)($a[$field] ?? '')) === '') fail("Informe o $label do endereço.", 422, ['field' => $field]);
        }
        $address = [
            'street' => safe_string($a['street'], 160), 'number' => safe_string($a['number'], 20),
            'complement' => safe_string($a['complement'] ?? '', 80), 'neighborhood' => safe_string($a['neighborhood'], 80),
            'reference' => safe_string($a['reference'] ?? '', 160), 'cep' => safe_string(preg_replace('/\D/', '', (string)($a['cep'] ?? '')), 8),
            'city' => safe_string($a['city'] ?? 'Belo Horizonte', 80), 'state' => safe_string($a['state'] ?? 'MG', 2),
        ];
        foreach (['complement' => 'o complemento', 'reference' => 'o ponto de referência'] as $field => $label) {
            if ($fields[$field] === 'hidden') $address[$field] = '';
            elseif ($fields[$field] === 'required' && trim($address[$field]) === '') fail("Informe $label do endereço.", 422, ['field' => $field]);
        }
        // Taxa oficial calculada no servidor (distância → área → a confirmar); valores do navegador são ignorados.
        $quote = delivery_quote($address, $phone, $subtotal, $settings);
        if (in_array($quote['method'], ['fora_do_raio', 'recusado'], true) && $feeOverride === null) fail($quote['message'] . ($manual ? ' Para lançar mesmo assim, informe a taxa de entrega.' : ''), 422, ['field' => 'neighborhood', 'error_code' => 'OUT_OF_AREA']);
        $area = $quote['area'];
        $deliveryFee = money($quote['fee']);
        $feePending = (bool)$quote['pending'];
        if ($feeOverride !== null) { $deliveryFee = $feeOverride; $feePending = false; }
        if ($online && $feePending) fail('Para pagar online precisamos calcular a taxa de entrega do seu endereço. Confira o CEP e o número ou escolha pagar na entrega.', 422, ['field' => 'payment_method']);
        if (!$manual && $area && $subtotal < (float)$area['minimum_order']) fail('Pedido abaixo do mínimo para ' . $area['name'] . ' (' . number_format((float)$area['minimum_order'], 2, ',', '.') . ').', 422, ['error_code' => 'BELOW_MINIMUM', 'minimum_order' => money($area['minimum_order'])]);
        $address['entrega'] = array_filter(['metodo' => $quote['method'], 'km' => $quote['km'], 'km_total' => $quote['km_total'], 'ida_e_volta' => $quote['round_trip'],
            'valor_km' => $quote['price_per_km'], 'nivel' => $quote['level'], 'entregas_nivel' => $quote['level_count'] ?? null, 'rota' => $quote['route'] ?? null,
            'precisao' => $quote['precision'], 'lat' => $quote['lat'] ?? null, 'lng' => $quote['lng'] ?? null, 'taxa_manual' => $feeOverride !== null ? true : null], fn($v) => $v !== null);
    }

    $discount = 0.0; $coupon = null; $oldRedemption = null;
    if ($edit) {
        $s = $pdo->prepare('SELECT cr.id, cr.coupon_id, c.code FROM coupon_redemptions cr JOIN coupons c ON c.id=cr.coupon_id AND c.tenant_id=cr.tenant_id WHERE cr.tenant_id=? AND cr.order_id=? LIMIT 1');
        $s->execute([tid(), (int)$edit['id']]);
        $oldRedemption = $s->fetch() ?: null;
    }
    $couponCode = strtoupper(safe_string($data['coupon_code'] ?? '', 40));
    if ($couponCode !== '') {
        $coupon = coupon_for_code($couponCode);
        $alreadyHere = $coupon && $oldRedemption && (int)$oldRedemption['coupon_id'] === (int)$coupon['id']; // o próprio pedido já usou este cupom
        if (!$coupon || (!$alreadyHere && $coupon['usage_limit'] !== null && (int)$coupon['usage_count'] >= (int)$coupon['usage_limit'])) fail('Cupom inválido ou esgotado.', 422, ['field' => 'coupon_code']);
        $discount = calculate_discount($coupon, $subtotal);
        if ($discount <= 0) fail('Esse cupom exige pedido mínimo de ' . number_format((float)$coupon['minimum_order'], 2, ',', '.') . '.', 422, ['field' => 'coupon_code']);
    }
    $couponDiscount = $discount;
    [$comboDiscount, $combos] = store_combo_discount($items, $settings);
    $discount = money($discount + $comboDiscount);
    $total = max(0, money($subtotal - $discount + $deliveryFee));

    $notes = [];
    if ($manualSource) $notes[] = 'PEDIDO MANUAL (' . MANUAL_CHANNELS[$channel] . ')';
    if ($whatsapp || ($edit && $edit['source'] === 'whatsapp')) $notes[] = 'PEDIDO PELO WHATSAPP (agente)';
    if ($combos) $notes[] = $combos . 'x ' . ($settings['combo_label'] ?: 'Combo') . ' (-R$ ' . number_format($comboDiscount, 2, ',', '.') . ')';
    $notes[] = $fulfillment === 'pickup' ? 'RETIRADA NO LOCAL' : 'ENTREGA';
    if ($feePending) $notes[] = 'Taxa de entrega a confirmar (bairro não cadastrado)';
    if ($changeFor) $notes[] = 'Troco para R$ ' . number_format($changeFor, 2, ',', '.');
    if ($customerNotes !== '') $notes[] = 'Obs.: ' . $customerNotes;

    $code = strtoupper(bin2hex(random_bytes(4)));
    $idem = safe_string($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $data['idempotency_key'] ?? '', 120);

    if ($edit) store_update_order($edit, $editMeta, compact('name', 'phone', 'email', 'address', 'fulfillment', 'feePending', 'changeFor', 'customerNotes', 'channel', 'manualSource',
        'paidNow', 'payment', 'items', 'subtotal', 'discount', 'deliveryFee', 'total', 'area', 'notes', 'coupon', 'couponDiscount', 'oldRedemption', 'comboDiscount', 'combos'));

    $pdo->beginTransaction();
    try {
        if ($idem !== '') {
            $s = $pdo->prepare('SELECT id, external_order_id, total FROM orders WHERE tenant_id=? AND idempotency_key=? LIMIT 1');
            $s->execute([tid(), $idem]);
            if ($found = $s->fetch()) { $pdo->rollBack(); ok(['id' => (int)$found['id'], 'code' => substr((string)$found['external_order_id'], 5), 'total' => money($found['total']), 'duplicate' => true]); }
        }
        $customerId = 0;
        if ($phone !== '') { // sem telefone (retirada no balcão) não dá para reconhecer o cliente: cria um cadastro novo
            $s = $pdo->prepare('SELECT id FROM customers WHERE tenant_id=? AND phone=? LIMIT 1');
            $s->execute([tid(), $phone]);
            $customerId = (int)($s->fetchColumn() ?: 0);
        }
        if ($customerId) {
            $pdo->prepare('UPDATE customers SET name=?, whatsapp=?, email=COALESCE(NULLIF(?,\'\'),email), updated_at=? WHERE id=? AND tenant_id=?')->execute([$name, $phone, $email, now_utc(), $customerId, tid()]);
        } else {
            $pdo->prepare('INSERT INTO customers(tenant_id,name,phone,whatsapp,email,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([tid(), $name, $phone, $phone, $email ?: null, now_utc(), now_utc()]);
            $customerId = (int)$pdo->lastInsertId();
        }
        if ($address) {
            $s = $pdo->prepare('SELECT id FROM customer_addresses WHERE tenant_id=? AND customer_id=? AND street=? AND number=? LIMIT 1');
            $s->execute([tid(), $customerId, $address['street'], $address['number']]);
            if (!$s->fetchColumn()) {
                $pdo->prepare('INSERT INTO customer_addresses(tenant_id,customer_id,label,street,number,complement,neighborhood,city,state,cep,reference,is_default,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([tid(), $customerId, $manual ? 'Pedido manual' : ($whatsapp ? 'WhatsApp' : 'Loja virtual'), $address['street'], $address['number'], $address['complement'], $address['neighborhood'], $address['city'], $address['state'], $address['cep'], $address['reference'], 1, now_utc()]);
            }
        }
        $snapshot = $address + ['fulfillment' => $fulfillment, 'fee_pending' => $feePending, 'change_for' => $changeFor, 'obs' => $customerNotes] + ($manual ? ['canal' => $channel, 'lancado_por' => (string)(current_user(false)['name'] ?? '')] : []);
        $source = $manual ? 'manual' : ($whatsapp ? 'whatsapp' : 'loja');
        $payStatus = $online ? 'pending' : ($paidNow ? 'paid' : 'on_delivery');
        $pdo->prepare('INSERT INTO orders(tenant_id,external_order_id,idempotency_key,customer_id,status,subtotal,discount,delivery_fee,total,payment_method,payment_status,delivery_area_id,delivery_address,notes,source,utm,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([tid(), 'loja-' . $code, $idem ?: null, $customerId, 'received', $subtotal, $discount, $deliveryFee, $total, $payment, $payStatus, $area['id'] ?? null, json_encode($snapshot, JSON_UNESCAPED_UNICODE), implode(' | ', $notes), $source, json_encode(array_map(fn($v) => safe_string($v, 80), (array)($data['utm'] ?? [])), JSON_UNESCAPED_UNICODE), now_utc(), now_utc()]);
        $orderId = (int)$pdo->lastInsertId();
        $itemStmt = $pdo->prepare('INSERT INTO order_items(tenant_id,order_id,product_id,size_id,name,quantity,unit_price,line_total,created_at) VALUES(?,?,?,?,?,?,?,?,?)');
        foreach ($items as $it) $itemStmt->execute([tid(), $orderId, $it['product_id'], $it['size_id'], $it['name'], $it['quantity'], $it['unit_price'], $it['line_total'], now_utc()]);
        // Pagamento na entrega fica registrado já; o online é criado no Mercado Pago logo após gravar o pedido.
        if (!$online) $pdo->prepare('INSERT INTO payments(tenant_id,order_id,method,status,amount,paid_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([tid(), $orderId, $payment, $payStatus, $total, $paidNow ? now_utc() : null, now_utc(), now_utc()]);
        if ($coupon) {
            $pdo->prepare('UPDATE coupons SET usage_count=usage_count+1, updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), $coupon['id'], tid()]);
            $pdo->prepare('INSERT INTO coupon_redemptions(tenant_id,coupon_id,order_id,customer_id,discount,created_at) VALUES(?,?,?,?,?,?)')->execute([tid(), $coupon['id'], $orderId, $customerId, $couponDiscount, now_utc()]);
        }
        $pdo->prepare('UPDATE customers SET total_orders=total_orders+1,last_order_at=?,updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), now_utc(), $customerId, tid()]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }

    audit('create', 'order', $orderId, [], ['total' => $total, 'source' => $source] + ($manual ? ['channel' => $channel] : []), $manual ? 'panel' : ($whatsapp ? 'mcp' : 'store'));
    enqueue_webhook('order.created', ['order_id' => $orderId, 'status' => 'received', 'source' => $source]);
    log_debug('store', $manual ? 'Pedido manual lançado no painel' : 'Pedido criado pela loja', ['order_id' => $orderId, 'items' => count($items)]);
    $pay = ['payment_method' => $payment, 'payment_label' => payment_label($payment), 'payment_status' => $payStatus];
    if ($payment === 'mp_pix') {
        $r = mp_create_pix(mp_order_by_code($code), $settings, $email !== '' ? $email : mcp_pix_email($settings, $code));
        $pay = array_merge($pay, $r);
    } elseif ($payment === 'mp_card') {
        $pay += ['need_card' => true, 'public_key' => $payOptions['online']['public_key'], 'max_installments' => $payOptions['online']['max_installments']];
    }
    ok([
        'payment' => $pay,
        'id' => $orderId, 'code' => $code, 'status' => 'received', 'source' => $source, 'channel' => $channel ?: null, 'items' => $items,
        'subtotal' => $subtotal, 'discount' => $discount, 'combo_discount' => $comboDiscount, 'combos' => $combos, 'delivery_fee' => $deliveryFee, 'fee_pending' => $feePending,
        'total' => $total, 'fulfillment' => $fulfillment,
        'area' => $area ? ['name' => $area['name'], 'estimated_min' => (int)$area['estimated_min'], 'estimated_max' => (int)$area['estimated_max']] : null,
    ], 201);
}

/** Grava a edição de um pedido (chamado por store_checkout com os valores já recalculados). */
function store_update_order(array $order, array $meta, array $v): never {
    $pdo = db(); $orderId = (int)$order['id']; $user = current_user(false);
    $wasPaid = $order['payment_status'] === 'paid';
    $payStatus = ($v['paidNow'] || ($wasPaid && $v['payment'] === $order['payment_method'] && (float)$order['total'] === (float)$v['total'])) ? 'paid' : 'on_delivery';
    $pdo->beginTransaction();
    try {
        // cliente: pelo telefone, como no pedido novo; sem telefone mantém o cadastro do próprio pedido
        $customerId = 0;
        if ($v['phone'] !== '') {
            $s = $pdo->prepare('SELECT id FROM customers WHERE tenant_id=? AND phone=? LIMIT 1');
            $s->execute([tid(), $v['phone']]);
            $customerId = (int)($s->fetchColumn() ?: 0);
        } elseif ($order['customer_id']) $customerId = (int)$order['customer_id'];
        if ($customerId) {
            $pdo->prepare('UPDATE customers SET name=?, whatsapp=COALESCE(NULLIF(?,\'\'),whatsapp), email=COALESCE(NULLIF(?,\'\'),email), updated_at=? WHERE id=? AND tenant_id=?')->execute([$v['name'], $v['phone'], $v['email'], now_utc(), $customerId, tid()]);
        } else {
            $pdo->prepare('INSERT INTO customers(tenant_id,name,phone,whatsapp,email,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([tid(), $v['name'], $v['phone'], $v['phone'], $v['email'] ?: null, now_utc(), now_utc()]);
            $customerId = (int)$pdo->lastInsertId();
        }
        if ($customerId !== (int)$order['customer_id']) {
            if ($order['customer_id']) $pdo->prepare('UPDATE customers SET total_orders=CASE WHEN total_orders>0 THEN total_orders-1 ELSE 0 END, updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), $order['customer_id'], tid()]);
            $pdo->prepare('UPDATE customers SET total_orders=total_orders+1,last_order_at=?,updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), now_utc(), $customerId, tid()]);
        }
        $a = $v['address'];
        if ($a) {
            $s = $pdo->prepare('SELECT id FROM customer_addresses WHERE tenant_id=? AND customer_id=? AND street=? AND number=? LIMIT 1');
            $s->execute([tid(), $customerId, $a['street'], $a['number']]);
            if (!$s->fetchColumn()) $pdo->prepare('INSERT INTO customer_addresses(tenant_id,customer_id,label,street,number,complement,neighborhood,city,state,cep,reference,is_default,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([tid(), $customerId, 'Pedido editado', $a['street'], $a['number'], $a['complement'], $a['neighborhood'], $a['city'], $a['state'], $a['cep'], $a['reference'], 0, now_utc()]);
        }
        $keep = array_intersect_key($meta, array_flip(['canal', 'lancado_por']));
        if ($v['manualSource']) $keep['canal'] = $v['channel'];
        $snapshot = $a + ['fulfillment' => $v['fulfillment'], 'fee_pending' => $v['feePending'], 'change_for' => $v['changeFor'], 'obs' => $v['customerNotes']] + $keep
            + ['editado_por' => (string)($user['name'] ?? ''), 'editado_em' => now_utc()];
        $pdo->prepare('UPDATE orders SET customer_id=?, subtotal=?, discount=?, delivery_fee=?, total=?, payment_method=?, payment_status=?, delivery_area_id=?, delivery_address=?, notes=?, updated_at=? WHERE id=? AND tenant_id=?')
            ->execute([$customerId, $v['subtotal'], $v['discount'], $v['deliveryFee'], $v['total'], $v['payment'], $payStatus, $v['area']['id'] ?? null, json_encode($snapshot, JSON_UNESCAPED_UNICODE), implode(' | ', $v['notes']), now_utc(), $orderId, tid()]);
        $pdo->prepare('DELETE FROM order_item_addons WHERE tenant_id=? AND order_item_id IN (SELECT id FROM order_items WHERE tenant_id=? AND order_id=?)')->execute([tid(), tid(), $orderId]);
        $pdo->prepare('DELETE FROM order_items WHERE tenant_id=? AND order_id=?')->execute([tid(), $orderId]);
        $itemStmt = $pdo->prepare('INSERT INTO order_items(tenant_id,order_id,product_id,size_id,name,quantity,unit_price,line_total,created_at) VALUES(?,?,?,?,?,?,?,?,?)');
        foreach ($v['items'] as $it) $itemStmt->execute([tid(), $orderId, $it['product_id'], $it['size_id'], $it['name'], $it['quantity'], $it['unit_price'], $it['line_total'], now_utc()]);
        // pagamento presencial: um registro só, acompanhando forma, valor e baixa
        $s = $pdo->prepare('SELECT id FROM payments WHERE tenant_id=? AND order_id=? ORDER BY id DESC LIMIT 1');
        $s->execute([tid(), $orderId]);
        $paidAt = $payStatus === 'paid' ? now_utc() : null;
        if ($pid = $s->fetchColumn()) $pdo->prepare('UPDATE payments SET method=?, status=?, amount=?, paid_at=CASE WHEN ?=\'paid\' THEN COALESCE(paid_at,?) ELSE NULL END, updated_at=? WHERE id=? AND tenant_id=?')->execute([$v['payment'], $payStatus, $v['total'], $payStatus, $paidAt, now_utc(), $pid, tid()]);
        else $pdo->prepare('INSERT INTO payments(tenant_id,order_id,method,status,amount,paid_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([tid(), $orderId, $v['payment'], $payStatus, $v['total'], $paidAt, now_utc(), now_utc()]);
        // cupom: troca ou remove sem contar o uso duas vezes
        $old = $v['oldRedemption']; $new = $v['coupon'];
        if ($old && (!$new || (int)$new['id'] !== (int)$old['coupon_id'])) {
            $pdo->prepare('DELETE FROM coupon_redemptions WHERE id=? AND tenant_id=?')->execute([$old['id'], tid()]);
            $pdo->prepare('UPDATE coupons SET usage_count=CASE WHEN usage_count>0 THEN usage_count-1 ELSE 0 END, updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), $old['coupon_id'], tid()]);
            $old = null;
        }
        if ($new && $old) $pdo->prepare('UPDATE coupon_redemptions SET discount=?, customer_id=? WHERE id=? AND tenant_id=?')->execute([$v['couponDiscount'], $customerId, $old['id'], tid()]);
        elseif ($new) {
            $pdo->prepare('UPDATE coupons SET usage_count=usage_count+1, updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), $new['id'], tid()]);
            $pdo->prepare('INSERT INTO coupon_redemptions(tenant_id,coupon_id,order_id,customer_id,discount,created_at) VALUES(?,?,?,?,?,?)')->execute([tid(), $new['id'], $orderId, $customerId, $v['couponDiscount'], now_utc()]);
        }
        // pedido de entrega que virou retirada sai da fila do entregador
        if ($v['fulfillment'] === 'pickup') $pdo->prepare("UPDATE deliveries SET status='cancelled', route_notes='Pedido alterado para retirada', updated_at=? WHERE tenant_id=? AND order_id=? AND status IN ('pending','assigned','released')")->execute([now_utc(), tid(), $orderId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }

    audit('update', 'order', $orderId, ['total' => money($order['total']), 'payment_method' => $order['payment_method']], ['total' => $v['total'], 'payment_method' => $v['payment'], 'items' => count($v['items'])], 'panel');
    enqueue_webhook('order.updated', ['order_id' => $orderId, 'status' => $order['status']]);
    ok(['id' => $orderId, 'status' => $order['status'], 'source' => $order['source'], 'items' => $v['items'], 'subtotal' => $v['subtotal'], 'discount' => $v['discount'], 'combo_discount' => $v['comboDiscount'],
        'combos' => $v['combos'], 'delivery_fee' => $v['deliveryFee'], 'fee_pending' => $v['feePending'], 'total' => $v['total'], 'fulfillment' => $v['fulfillment'], 'payment_status' => $payStatus, 'updated' => true]);
}

function store_track(string $code): never {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    if (strlen($code) !== 8) fail('Código de pedido inválido.', 422);
    $s = db()->prepare('SELECT id,status,total,delivery_fee,created_at,updated_at,delivery_address,payment_method,payment_status FROM orders WHERE tenant_id=? AND external_order_id=? LIMIT 1');
    $s->execute([tid(), 'loja-' . $code]);
    $order = $s->fetch();
    if (!$order) fail('Pedido não encontrado.', 404);
    $snapshot = json_decode((string)$order['delivery_address'], true) ?: [];
    $i = db()->prepare('SELECT name,quantity,line_total FROM order_items WHERE tenant_id=? AND order_id=?');
    $i->execute([tid(), $order['id']]);
    ok(['id' => (int)$order['id'], 'code' => $code, 'status' => $order['status'], 'total' => money($order['total']), 'created_at' => $order['created_at'], 'updated_at' => $order['updated_at'], 'fulfillment' => $snapshot['fulfillment'] ?? 'delivery', 'items' => $i->fetchAll(), 'payment_method' => $order['payment_method'], 'payment_label' => payment_label((string)$order['payment_method']), 'payment_status' => $order['payment_status']]);
}

/* ---------- Painel: cardápio, configurações e mídia (estilo WordPress) ---------- */

function admin_catalog(): never {
    require_permission('catalog.view');
    $products = tenant_query('SELECT p.*, c.name category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id AND c.tenant_id=p.tenant_id WHERE p.tenant_id=? AND p.active=1 ORDER BY c.display_order,p.display_order,p.name');
    $sizes = tenant_query('SELECT * FROM product_sizes WHERE tenant_id=? AND active=1 ORDER BY display_order,price');
    $by = [];
    foreach ($sizes as $s) $by[(int)$s['product_id']][] = $s;
    foreach ($products as &$p) $p['sizes'] = $by[(int)$p['id']] ?? [];
    $categories = tenant_query('SELECT * FROM categories WHERE tenant_id=? AND active=1 ORDER BY display_order,name');
    ok(['products' => $products, 'categories' => $categories]);
}

/** Grava produto + tamanhos/preços de uma vez (PUT admin/catalog/{id} ou POST admin/catalog). */
function admin_catalog_save(?int $id): never {
    require_permission('catalog.manage');
    $d = request_json();
    $pdo = db();
    $fields = ['category_id' => (int)($d['category_id'] ?? 0) ?: null, 'name' => safe_string($d['name'] ?? '', 120), 'description' => safe_string($d['description'] ?? '', 600), 'image_url' => safe_string($d['image_url'] ?? '', 255), 'available' => !empty($d['available']) ? 1 : 0, 'featured' => !empty($d['featured']) ? 1 : 0, 'display_order' => (int)($d['display_order'] ?? 0)];
    if ($fields['name'] === '') fail('Informe o nome do produto.', 422);
    if ($fields['category_id']) { $c = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE id=? AND tenant_id=?'); $c->execute([$fields['category_id'], tid()]); if (!(int)$c->fetchColumn()) fail('Categoria inválida.', 422); }
    $sizes = array_values(array_filter((array)($d['sizes'] ?? []), fn($s) => is_array($s) && trim((string)($s['name'] ?? '')) !== ''));
    if (!$sizes) fail('Cadastre pelo menos um tamanho com preço.', 422);
    $pdo->beginTransaction();
    try {
        $before = [];
        if ($id) {
            $s = $pdo->prepare('SELECT * FROM products WHERE id=? AND tenant_id=? AND active=1'); $s->execute([$id, tid()]); $before = $s->fetch() ?: fail('Produto não encontrado.', 404);
            $set = implode(',', array_map(fn($k) => "$k=?", array_keys($fields)));
            $pdo->prepare("UPDATE products SET $set, updated_at=? WHERE id=? AND tenant_id=?")->execute([...array_values($fields), now_utc(), $id, tid()]);
        } else {
            $slug = normalize_slug($fields['name']); $base = $slug; $n = 2;
            $chk = $pdo->prepare('SELECT COUNT(*) FROM products WHERE tenant_id=? AND slug=?');
            while (true) { $chk->execute([tid(), $slug]); if (!(int)$chk->fetchColumn()) break; $slug = $base . '-' . $n++; }
            $cols = array_keys($fields);
            $pdo->prepare('INSERT INTO products(tenant_id,' . implode(',', $cols) . ',slug,created_at,updated_at) VALUES(?,' . implode(',', array_fill(0, count($cols), '?')) . ',?,?,?)')->execute([tid(), ...array_values($fields), $slug, now_utc(), now_utc()]);
            $id = (int)$pdo->lastInsertId();
        }
        $keep = [];
        foreach ($sizes as $i => $s) {
            $sname = safe_string($s['name'], 60); $price = money(str_replace(',', '.', (string)($s['price'] ?? 0)));
            if ($price <= 0) fail("Informe o preço do tamanho $sname.", 422);
            $sslug = normalize_slug(safe_string($s['slug'] ?? '', 40) ?: $sname) ?: 'unico';
            $sid = (int)($s['id'] ?? 0);
            if ($sid) {
                $u = $pdo->prepare('UPDATE product_sizes SET name=?, slug=?, price=?, display_order=?, active=1, updated_at=? WHERE id=? AND product_id=? AND tenant_id=?'); $u->execute([$sname, $sslug, $price, $i + 1, now_utc(), $sid, $id, tid()]);
                if (!$u->rowCount()) { $chk2 = $pdo->prepare('SELECT COUNT(*) FROM product_sizes WHERE id=? AND product_id=? AND tenant_id=?'); $chk2->execute([$sid, $id, tid()]); if (!(int)$chk2->fetchColumn()) fail('Tamanho inválido.', 422); }
            } else {
                $pdo->prepare('INSERT INTO product_sizes(tenant_id,product_id,name,slug,price,display_order,active,created_at,updated_at) VALUES(?,?,?,?,?,?,1,?,?)')->execute([tid(), $id, $sname, $sslug, $price, $i + 1, now_utc(), now_utc()]);
                $sid = (int)$pdo->lastInsertId();
            }
            $keep[] = $sid;
        }
        $marks = implode(',', array_fill(0, count($keep), '?'));
        $pdo->prepare("UPDATE product_sizes SET active=0, updated_at=? WHERE tenant_id=? AND product_id=? AND id NOT IN ($marks)")->execute([now_utc(), tid(), $id, ...$keep]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    audit($before ? 'update' : 'create', 'product', $id, $before, $d, 'panel');
    ok(['id' => $id], $before ? 200 : 201);
}

/** Aplica o mesmo preço a todos os produtos de um tamanho (ex.: promoção "qualquer sabor"). */
function admin_bulk_price(): never {
    require_permission('catalog.manage');
    $d = request_json(); validate_required($d, ['size_slug', 'price']);
    $price = money(str_replace(',', '.', (string)$d['price']));
    if ($price <= 0) fail('Preço inválido.', 422);
    $categoryId = (int)($d['category_id'] ?? 0);
    $sql = 'UPDATE product_sizes SET price=?, updated_at=? WHERE tenant_id=? AND active=1 AND slug=?' . ($categoryId ? ' AND product_id IN (SELECT id FROM products WHERE tenant_id=? AND category_id=?)' : '');
    $s = db()->prepare($sql);
    $s->execute($categoryId ? [$price, now_utc(), tid(), normalize_slug((string)$d['size_slug']), tid(), $categoryId] : [$price, now_utc(), tid(), normalize_slug((string)$d['size_slug'])]);
    audit('bulk_price', 'product_sizes', null, [], $d, 'panel');
    ok(['updated' => $s->rowCount()]);
}

function admin_settings(): never {
    require_permission('admin.manage');
    if (method() === 'GET') { $all = store_settings(); ok(array_diff_key($all, array_flip([...MP_SECRET_KEYS, ...MAIL_SECRET_KEYS, ...MCP_SECRET_KEYS])) + ['hours_status' => store_hours_status($all)]); }
    if (method() !== 'PUT' && method() !== 'POST') fail('Método não suportado.', 405);
    $d = array_diff_key(request_json(), array_flip([...MP_SECRET_KEYS, ...MAIL_SECRET_KEYS, ...MCP_SECRET_KEYS])); // segredos só pelas telas de integração
    $pdo = db(); $before = store_settings();
    $sel = $pdo->prepare('SELECT id FROM settings WHERE tenant_id=? AND setting_key=?');
    $upd = $pdo->prepare('UPDATE settings SET setting_value=?, updated_at=? WHERE tenant_id=? AND setting_key=?');
    $ins = $pdo->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,?,?)');
    $changed = [];
    foreach ($d as $key => $value) {
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{1,59}$/', $key) || is_array($value) || $key === 'hours_status') continue;
        $value = safe_string((string)$value, 1000);
        $sel->execute([tid(), $key]);
        if ($sel->fetchColumn()) $upd->execute([$value, now_utc(), tid(), $key]);
        else $ins->execute([tid(), $key, $value, in_array($key, STORE_PUBLIC_SETTINGS, true) ? 1 : 0, now_utc()]);
        $changed[$key] = $value;
    }
    audit('update', 'settings', null, array_intersect_key($before, $changed), $changed, 'panel');
    ok(store_settings());
}

/** Upload de imagem para a biblioteca de mídia (assets/uploads). */
function admin_upload(): never {
    require_permission('catalog.manage');
    if (method() !== 'POST' || empty($_FILES['file'])) fail('Envie um arquivo de imagem.', 422);
    $f = $_FILES['file'];
    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) fail('Falha no envio do arquivo.', 422);
    if ((int)$f['size'] > 4 * 1024 * 1024) fail('A imagem deve ter no máximo 4 MB.', 422);
    $info = @getimagesize($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
    if (!$info || !$ext) fail('Formato aceito: JPG, PNG ou WEBP.', 422);
    $slug = preg_replace('/[^a-z0-9-]/', '', (string)current_tenant()['slug']) ?: 'loja';
    $dir = APP_ROOT . '/assets/uploads/' . $slug;
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = gmdate('Ymd') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) fail('Não foi possível salvar a imagem.', 500);
    audit('upload', 'media', null, [], ['file' => $name], 'panel');
    ok(['url' => 'assets/uploads/' . $slug . '/' . $name], 201);
}

/** Credenciais de integração da loja (API key, token do site, segredo de webhook). */
function admin_integration(): never {
    require_permission('integrations.manage');
    $t = current_tenant();
    if (method() === 'GET') {
        $d = db()->prepare('SELECT domain, is_primary FROM tenant_domains WHERE tenant_id=? ORDER BY is_primary DESC, domain'); $d->execute([$t['id']]);
        ok(['tenant' => ['name' => $t['name'], 'slug' => $t['slug'], 'plan' => $t['plan']], 'domains' => $d->fetchAll(), 'webhook_url' => $t['webhook_url'], 'has_api_key' => (bool)$t['api_key_hash']]);
    }
    if (method() === 'POST' && ($_GET['action'] ?? '') === 'rotate') {
        require_permission('admin.manage');
        $keys = rotate_tenant_keys((int)$t['id']);
        audit('rotate_keys', 'tenant', (int)$t['id'], [], [], 'panel');
        ok($keys + ['warning' => 'Guarde estas credenciais agora: elas não serão exibidas novamente.']);
    }
    if (method() === 'PUT') {
        $d = request_json(); $url = safe_string($d['webhook_url'] ?? '', 500);
        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) fail('URL de webhook inválida.', 422);
        db()->prepare('UPDATE tenants SET webhook_url=?, updated_at=? WHERE id=?')->execute([$url, now_utc(), $t['id']]);
        ok(['webhook_url' => $url]);
    }
    fail('Método não suportado.', 405);
}
