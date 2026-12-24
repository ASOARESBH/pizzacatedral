<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/platform.php';

const ADMIN_RESOURCES = [
    'products' => ['table' => 'products', 'perm' => 'catalog.manage', 'fields' => ['category_id', 'name', 'slug', 'description', 'image_url', 'cost', 'available', 'featured', 'display_order']],
    'categories' => ['table' => 'categories', 'perm' => 'catalog.manage', 'fields' => ['name', 'slug', 'display_order', 'active']],
    'addons' => ['table' => 'addons', 'perm' => 'catalog.manage', 'fields' => ['type', 'name', 'description', 'price', 'cost', 'available', 'display_order']],
    'combos' => ['table' => 'combos', 'perm' => 'catalog.manage', 'fields' => ['name', 'slug', 'description', 'price', 'valid_from', 'valid_until', 'available', 'display_order']],
    'delivery-areas' => ['table' => 'delivery_areas', 'perm' => 'delivery.manage', 'fields' => ['name', 'slug', 'city', 'state', 'cep', 'neighborhood', 'latitude', 'longitude', 'radius', 'delivery_fee', 'minimum_order', 'estimated_min', 'estimated_max', 'active']],
    'drivers' => ['table' => 'drivers', 'perm' => 'delivery.manage', 'fields' => ['name', 'phone', 'status', 'document', 'notes', 'active']],
    'deliveries' => ['table' => 'deliveries', 'perm' => 'delivery.manage', 'fields' => ['order_id', 'driver_id', 'status', 'route_notes']],
    'customers' => ['table' => 'customers', 'perm' => 'customers.manage', 'fields' => ['name', 'phone', 'whatsapp', 'email', 'cpf', 'notes', 'consent_marketing']],
    'coupons' => ['table' => 'coupons', 'perm' => 'catalog.manage', 'fields' => ['code', 'type', 'value', 'minimum_order', 'valid_from', 'valid_until', 'usage_limit', 'active']],
    'ingredients' => ['table' => 'ingredients', 'perm' => 'inventory.manage', 'fields' => ['name', 'unit', 'minimum_stock', 'average_cost', 'active']],
];
// Chaves estrangeiras que precisam pertencer à mesma loja
const ADMIN_FOREIGN = ['category_id' => 'categories', 'order_id' => 'orders', 'driver_id' => 'drivers', 'customer_id' => 'customers', 'product_id' => 'products'];


/*
 * API REST v1 — multi-tenant.
 * A loja é resolvida pelo domínio da requisição (tenant_domains); toda consulta filtra por tid().
 * Rotas /platform/* são do administrador da plataforma e não dependem de loja.
 */

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    // CORS só para o próprio domínio, domínios da mesma loja ou SITE_ORIGIN
    $originHost = normalize_domain($origin);
    $allowed = $originHost === request_host() || normalize_domain((string)env_value('SITE_ORIGIN', '')) === $originHost || (tenant_find_by_domain($originHost)['id'] ?? -1) === (current_tenant(false)['id'] ?? -2);
    if ($allowed) { header('Access-Control-Allow-Origin: ' . $origin); header('Access-Control-Allow-Credentials: true'); header('Vary: Origin'); }
}
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key, X-CSRF-Token, X-Site-Token, Idempotency-Key');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
if (method() === 'OPTIONS') { http_response_code(204); exit; }

$route = trim((string)($_GET['route'] ?? ''), '/');
if ($route === '') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    $route = trim(preg_replace('#^.*?/api/v1(?:/index\.php)?#', '', $path) ?? '', '/');
}
$segments = $route === '' ? [] : explode('/', $route);
$resource = $segments[0] ?? '';
$id = isset($segments[1]) && ctype_digit($segments[1]) ? (int)$segments[1] : null;
$sub = $segments[2] ?? '';

try {
    log_debug('api', 'Requisição recebida', ['method' => method(), 'route' => $route, 'host' => request_host()]);
    if ($resource === 'health') ok(['status' => 'ok', 'time' => now_utc()]);
    if ($resource === 'platform') platform_routes($segments);
    if ($resource === 'mcp') mcp_route(); // agente de WhatsApp: a loja vem do token, não do domínio

    // Daqui em diante tudo pertence a uma loja.
    $tenant = current_tenant(true);
    if ($resource === 'auth') auth_routes($segments);
    if ($tenant['status'] !== 'active' && !current_user(false)) fail('Esta loja está temporariamente indisponível.', 403);
    if ($resource === 'payments' && ($segments[1] ?? '') === 'mercadopago') mp_webhook_route();
    if ($resource === 'store') store_routes($segments);
    if ($resource === 'driver') driver_app_routes($segments);
    if ($resource === 'webhooks') incoming_webhook($segments);

    $publicGet = method() === 'GET' && in_array($resource, ['products', 'categories', 'addons', 'combos', 'settings', 'delivery-areas', 'menu'], true);
    if ($publicGet) {
        if (!is_public_read()) verify_api_access(false);
        else rate_limit('public:' . tid() . ':' . client_ip(), (int)env_value('API_RATE_LIMIT', '120'));
    } elseif (in_array($resource, ['orders', 'customers', 'coupons', 'delivery'], true) && !current_user(false)) {
        if (!empty($_SERVER['HTTP_X_SITE_TOKEN'])) verify_site_access(); else verify_api_access(method() !== 'GET');
    } else {
        current_user(true);
        if (!in_array($resource, ['orders', 'customers', 'coupons', 'delivery'], true) || method() !== 'GET') require_csrf();
    }

    switch ($resource) {
        case 'products': catalog_products(); break;
        case 'categories': catalog_categories(); break;
        case 'addons': catalog_addons(); break;
        case 'combos': catalog_combos(); break;
        case 'settings': catalog_settings(); break;
        case 'delivery-areas': catalog_delivery_areas(); break;
        case 'menu': catalog_products(); break;
        case 'customers': customers_route($id, $sub); break;
        case 'orders': if (($segments[1] ?? '') === 'manual' && method() === 'POST') admin_manual_order(request_json()); orders_route($id, $sub); break;
        case 'coupons': coupons_route($segments[1] ?? $sub); break;
        case 'delivery': delivery_check(); break;
        case 'dashboard': dashboard(); break;
        case 'reports': reports_route(); break;
        case 'finance': finance_routes($segments); break;
        case 'admin':
            $action = $segments[1] ?? '';
            $sid = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : null;
            if ($action === 'catalog') { if (method() === 'GET' && !$sid) admin_catalog(); if (in_array(method(), ['POST', 'PUT'], true)) admin_catalog_save($sid); }
            if ($action === 'bulk-price' && method() === 'POST') admin_bulk_price();
            if ($action === 'settings') admin_settings();
            if ($action === 'upload') admin_upload();
            if ($action === 'integration') admin_integration();
            if ($action === 'delivery') admin_delivery_route($segments);
            if ($action === 'mercadopago') admin_mercadopago_route();
            if ($action === 'mail') admin_mail_route();
            if ($action === 'mcp') admin_mcp_route($segments);
            if ($action === 'dispatch') admin_dispatch_route($segments);
            if ($action === 'driver-panel') admin_driver_panel_route($segments);
            admin_route($segments); break;
        case 'sync': sync_route(); break;
        default: fail('Endpoint não encontrado.', 404);
    }
} catch (Throwable $e) {
    log_debug('api', 'Erro não tratado', ['error' => $e->getMessage(), 'trace' => substr($e->getTraceAsString(), 0, 2000)]);
    fail(env_value('APP_ENV', 'development') === 'production' ? 'Erro interno.' : $e->getMessage(), 500);
}

/* ---------------- Autenticação do painel da loja ---------------- */

function auth_routes(array $segments): never {
    $action = $segments[1] ?? '';
    if ($action === 'login' && method() === 'POST') {
        $data = request_json(); validate_required($data, ['email', 'password']);
        rate_limit('login:' . tid() . ':' . client_ip(), 10);
        $stmt = db()->prepare('SELECT u.*, r.slug role FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.email = ? AND u.tenant_id = ? AND u.active = 1 LIMIT 1');
        $stmt->execute([strtolower(safe_string($data['email'], 180)), tid()]);
        $user = $stmt->fetch();
        if (!$user || !password_verify((string)$data['password'], (string)$user['password_hash'])) fail('Credenciais inválidas.', 401);
        start_session();
        session_regenerate_id(true);
        $permissions = db()->prepare('SELECT p.slug FROM permissions p INNER JOIN role_permissions rp ON rp.permission_id = p.id WHERE rp.role_id = ?');
        $permissions->execute([(int)$user['role_id']]);
        $_SESSION['user'] = ['id' => (int)$user['id'], 'tenant_id' => tid(), 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role'] ?? 'viewer', 'permissions' => array_column($permissions->fetchAll(), 'slug')];
        db()->prepare('UPDATE users SET last_login_at=? WHERE id=?')->execute([now_utc(), $user['id']]);
        audit('login', 'user', (int)$user['id'], [], ['email' => $user['email']], 'panel');
        ok(['user' => $_SESSION['user'], 'tenant' => tenant_public(), 'csrf_token' => csrf_token()]);
    }
    if ($action === 'logout' && method() === 'POST') { $user = current_user(false); if ($user) audit('logout', 'user', (int)$user['id']); unset($_SESSION['user']); ok(); }
    if ($action === 'me' && method() === 'GET') ok(['user' => current_user(false), 'tenant' => tenant_public(), 'csrf_token' => csrf_token()]);
    if ($action === 'csrf' && method() === 'GET') ok(['csrf_token' => csrf_token()]);
    if ($action === 'password' && method() === 'POST') {
        $user = current_user(true); require_csrf();
        $d = request_json(); validate_required($d, ['current_password', 'new_password']);
        if (strlen((string)$d['new_password']) < 8) fail('A nova senha precisa ter pelo menos 8 caracteres.', 422);
        $s = db()->prepare('SELECT password_hash FROM users WHERE id=? AND tenant_id=?'); $s->execute([$user['id'], tid()]);
        if (!password_verify((string)$d['current_password'], (string)$s->fetchColumn())) fail('Senha atual incorreta.', 422);
        db()->prepare('UPDATE users SET password_hash=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([password_hash((string)$d['new_password'], PASSWORD_DEFAULT), now_utc(), $user['id'], tid()]);
        audit('password_change', 'user', (int)$user['id'], [], [], 'panel');
        ok(['changed' => true]);
    }
    fail('Ação de autenticação inválida.', 404);
}

function tenant_public(): array { $t = current_tenant(); return ['id' => (int)$t['id'], 'name' => $t['name'], 'slug' => $t['slug'], 'status' => $t['status'], 'logo_url' => (tenant_setting('logo_url', '') ?: 'assets/images/loja-padrao.svg')]; }

/* ---------------- Catálogo (leitura) ---------------- */

function tenant_rows(string $sql, array $params = []): array { $s = db()->prepare($sql); $s->execute([tid(), ...$params]); return $s->fetchAll(); }
function catalog_products(): never {
    $where = ['p.tenant_id = ?', 'p.active = 1']; $params = [tid()];
    if (!empty($_GET['category'])) { $where[] = 'c.slug = ?'; $params[] = safe_string($_GET['category']); }
    $stmt = db()->prepare('SELECT p.id,p.category_id,p.name,p.slug,p.description,p.image_url,p.cost,p.available,p.featured,p.display_order,c.name category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id AND c.tenant_id=p.tenant_id WHERE ' . implode(' AND ', $where) . ' ORDER BY p.featured DESC,p.display_order,p.name');
    $stmt->execute($params); $products = $stmt->fetchAll();
    $sizes = tenant_rows('SELECT * FROM product_sizes WHERE tenant_id=? AND active=1 ORDER BY display_order,name');
    foreach ($products as &$product) $product['sizes'] = array_values(array_filter($sizes, fn($x) => (int)$x['product_id'] === (int)$product['id']));
    ok($products);
}
function catalog_categories(): never { ok(tenant_rows('SELECT * FROM categories WHERE tenant_id=? AND active=1 ORDER BY display_order,name')); }
function catalog_addons(): never { ok(tenant_rows('SELECT * FROM addons WHERE tenant_id=? AND active=1 ORDER BY type,display_order,name')); }
function catalog_combos(): never { ok(tenant_rows('SELECT c.*, GROUP_CONCAT(ci.product_id) product_ids FROM combos c LEFT JOIN combo_items ci ON ci.combo_id=c.id AND ci.tenant_id=c.tenant_id WHERE c.tenant_id=? AND c.active=1 GROUP BY c.id ORDER BY c.display_order,c.name')); }
function catalog_settings(): never { $data = []; foreach (tenant_rows('SELECT setting_key, setting_value FROM settings WHERE tenant_id=? AND is_public=1') as $row) $data[$row['setting_key']] = $row['setting_value']; ok($data); }
function catalog_delivery_areas(): never { ok(tenant_rows('SELECT id,name,slug,city,state,cep,latitude,longitude,radius,delivery_fee,minimum_order,estimated_min,estimated_max,active FROM delivery_areas WHERE tenant_id=? AND active=1 ORDER BY name')); }

/* ---------------- Clientes ---------------- */

function customers_route(?int $id, string $sub): never {
    $pdo = db();
    if ($id && $sub === 'loyalty' && method() === 'GET') {
        $stmt = $pdo->prepare('SELECT la.*, (SELECT COALESCE(SUM(points),0) FROM loyalty_transactions lt WHERE lt.account_id=la.id AND lt.tenant_id=la.tenant_id) balance FROM loyalty_accounts la WHERE la.customer_id=? AND la.tenant_id=?');
        $stmt->execute([$id, tid()]); ok($stmt->fetch() ?: ['customer_id' => $id, 'balance' => 0]);
    }
    if ($id && method() === 'GET') {
        $stmt = $pdo->prepare('SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id=c.id AND o.tenant_id=c.tenant_id) order_count, (SELECT MAX(created_at) FROM orders o WHERE o.customer_id=c.id AND o.tenant_id=c.tenant_id) last_order_at FROM customers c WHERE c.id=? AND c.tenant_id=?');
        $stmt->execute([$id, tid()]); $customer = $stmt->fetch(); if (!$customer) fail('Cliente não encontrado.', 404);
        $a = $pdo->prepare('SELECT * FROM customer_addresses WHERE customer_id=? AND tenant_id=? ORDER BY is_default DESC,id DESC'); $a->execute([$id, tid()]);
        $customer['addresses'] = $a->fetchAll(); ok($customer);
    }
    if (method() === 'POST') {
        $data = request_json(); validate_required($data, ['name', 'phone']);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT id FROM customers WHERE tenant_id=? AND (phone=? OR (email IS NOT NULL AND email<>'' AND email=?)) LIMIT 1");
            $stmt->execute([tid(), safe_string($data['phone'], 30), safe_string($data['email'] ?? '', 180)]);
            $existing = $stmt->fetchColumn();
            $vals = [safe_string($data['name']), safe_string($data['whatsapp'] ?? $data['phone'], 30), safe_string($data['email'] ?? '', 180), safe_string($data['cpf'] ?? '', 20), safe_string($data['notes'] ?? '', 1000), (int)($data['consent_marketing'] ?? 0)];
            if ($existing) {
                $customerId = (int)$existing;
                $pdo->prepare('UPDATE customers SET name=?, whatsapp=?, email=?, cpf=?, notes=?, consent_marketing=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([...$vals, now_utc(), $customerId, tid()]);
            } else {
                $pdo->prepare('INSERT INTO customers(tenant_id,phone,name,whatsapp,email,cpf,notes,consent_marketing,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([tid(), safe_string($data['phone'], 30), ...$vals, now_utc(), now_utc()]);
                $customerId = (int)$pdo->lastInsertId();
            }
            if (!empty($data['address'])) save_address($customerId, (array)$data['address']);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        audit('upsert', 'customer', $customerId, [], ['name' => $data['name'], 'phone' => $data['phone']]);
        ok(['id' => $customerId], 201);
    }
    fail('Rota de clientes inválida.', 404);
}
function save_address(int $customerId, array $a): void {
    validate_required($a, ['street', 'number', 'neighborhood', 'city', 'state']);
    db()->prepare('INSERT INTO customer_addresses(tenant_id,customer_id,label,street,number,complement,neighborhood,city,state,cep,reference,is_default,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([tid(), $customerId, safe_string($a['label'] ?? 'Principal'), safe_string($a['street']), safe_string($a['number'], 30), safe_string($a['complement'] ?? '', 120), safe_string($a['neighborhood']), safe_string($a['city']), safe_string($a['state'], 2), safe_string($a['cep'] ?? '', 12), safe_string($a['reference'] ?? '', 255), (int)($a['is_default'] ?? 1), now_utc()]);
}

/* ---------------- Pedidos ---------------- */

function orders_route(?int $id, string $sub): never {
    if ($id && $sub === 'cancel' && method() === 'POST') transition_order($id, 'cancelled');
    if ($id && $sub === 'payment' && method() === 'POST') { current_user(true); admin_order_payment($id, request_json()); }
    if ($id && $sub === 'status' && method() === 'POST') { $d = request_json(); validate_required($d, ['status']); transition_order($id, safe_string($d['status'], 30)); }
    if ($id && $sub === '' && method() === 'PUT') { current_user(true); admin_edit_order($id, request_json()); }
    if ($id && method() === 'GET') {
        $stmt = db()->prepare('SELECT o.*,c.name customer_name,c.phone customer_phone,c.email customer_email,(SELECT cp.code FROM coupon_redemptions cr JOIN coupons cp ON cp.id=cr.coupon_id AND cp.tenant_id=cr.tenant_id WHERE cr.order_id=o.id AND cr.tenant_id=o.tenant_id LIMIT 1) coupon_code,da.name delivery_area_name,d.name driver_name FROM orders o LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id LEFT JOIN delivery_areas da ON da.id=o.delivery_area_id AND da.tenant_id=o.tenant_id LEFT JOIN deliveries de ON de.order_id=o.id AND de.tenant_id=o.tenant_id LEFT JOIN drivers d ON d.id=de.driver_id AND d.tenant_id=o.tenant_id WHERE o.id=? AND o.tenant_id=?');
        $stmt->execute([$id, tid()]); $order = $stmt->fetch(); if (!$order) fail('Pedido não encontrado.', 404);
        $i = db()->prepare('SELECT oi.*,p.name product_name,ps.name size_name FROM order_items oi LEFT JOIN products p ON p.id=oi.product_id LEFT JOIN product_sizes ps ON ps.id=oi.size_id WHERE oi.order_id=? AND oi.tenant_id=?');
        $i->execute([$id, tid()]); $order['items'] = $i->fetchAll();
        $order['edit_lock'] = order_edit_lock($order); $order['editable'] = $order['edit_lock'] === null; ok($order);
    }
    if (method() === 'GET') {
        [$page, $per, $offset] = pagination();
        $where = ['o.tenant_id=?']; $params = [tid()];
        if (!empty($_GET['status'])) { $where[] = 'o.status=?'; $params[] = safe_string($_GET['status'], 30); }
        $origin = (string)($_GET['source'] ?? '');
        if ($origin === 'manual') $where[] = "o.source='manual'";
        elseif ($origin === 'whatsapp') $where[] = "o.source='whatsapp'";
        elseif ($origin === 'online') $where[] = "(o.source IS NULL OR o.source NOT IN ('manual','whatsapp'))";
        $w = ' WHERE ' . implode(' AND ', $where);
        $count = db()->prepare('SELECT COUNT(*) FROM orders o' . $w); $count->execute($params);
        $stmt = db()->prepare('SELECT o.*,c.name customer_name,c.phone customer_phone FROM orders o LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id' . $w . ' ORDER BY o.id DESC LIMIT ' . $per . ' OFFSET ' . $offset);
        $stmt->execute($params);
        ok(['items' => $stmt->fetchAll(), 'pagination' => ['page' => $page, 'per_page' => $per, 'total' => (int)$count->fetchColumn()]]);
    }
    if (method() === 'POST') create_order(request_json());
    fail('Rota de pedidos inválida.', 404);
}

function normalize_item_addons(PDO $pdo, array $addons, int $itemQuantity): array {
    $total = 0.0; $normalized = [];
    $s = $pdo->prepare('SELECT id,name,price FROM addons WHERE id=? AND tenant_id=? AND active=1 AND available=1');
    foreach ($addons as $addon) {
        $addonId = is_array($addon) ? (int)($addon['addon_id'] ?? $addon['id'] ?? 0) : (int)$addon;
        $quantity = max(1, min(10, (int)(is_array($addon) ? ($addon['quantity'] ?? 1) : 1)));
        $s->execute([$addonId, tid()]); $row = $s->fetch();
        if (!$row) fail('Adicional indisponível.', 422, ['addon_id' => $addonId]);
        $unit = money($row['price']); $line = money($unit * $quantity * $itemQuantity); $total += $line;
        $normalized[] = ['addon_id' => $addonId, 'quantity' => $quantity, 'unit_price' => $unit, 'line_total' => $line];
    }
    return ['total' => $total, 'items' => $normalized];
}

/** Pedido criado por integração (API key / token do site). A loja própria usa store/checkout. */
function create_order(array $data): never {
    validate_required($data, ['items', 'payment_method']);
    if (!is_array($data['items']) || count($data['items']) < 1) fail('O pedido precisa ter itens.', 422);
    $pdo = db(); $t = tid(); $pdo->beginTransaction();
    try {
        $external = safe_string($data['external_order_id'] ?? '', 120);
        $idem = safe_string($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $data['idempotency_key'] ?? '', 120);
        if ($external !== '' || $idem !== '') {
            $s = $pdo->prepare('SELECT id FROM orders WHERE tenant_id=? AND ((external_order_id IS NOT NULL AND external_order_id=?) OR (idempotency_key IS NOT NULL AND idempotency_key=?)) LIMIT 1');
            $s->execute([$t, $external, $idem]);
            if ($found = $s->fetchColumn()) { $pdo->rollBack(); ok(['id' => (int)$found, 'duplicate' => true]); }
        }
        $customerId = (int)($data['customer_id'] ?? 0);
        if ($customerId) { $s = $pdo->prepare('SELECT id FROM customers WHERE id=? AND tenant_id=?'); $s->execute([$customerId, $t]); if (!$s->fetchColumn()) fail('Cliente não encontrado.', 422); }
        if (!$customerId && isset($data['customer'])) {
            $cp = (array)$data['customer'];
            $s = $pdo->prepare('SELECT id FROM customers WHERE tenant_id=? AND phone=? LIMIT 1'); $s->execute([$t, safe_string($cp['phone'] ?? '', 30)]);
            $customerId = (int)($s->fetchColumn() ?: 0);
            if (!$customerId) {
                $pdo->prepare('INSERT INTO customers(tenant_id,name,phone,whatsapp,email,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$t, safe_string($cp['name'] ?? 'Cliente'), safe_string($cp['phone'] ?? '', 30), safe_string($cp['whatsapp'] ?? '', 30), safe_string($cp['email'] ?? '', 180), now_utc(), now_utc()]);
                $customerId = (int)$pdo->lastInsertId();
            }
        }
        $subtotal = 0.0; $normalized = [];
        $q = $pdo->prepare('SELECT p.name,p.available,ps.price FROM products p LEFT JOIN product_sizes ps ON ps.product_id=p.id AND ps.id=? AND ps.tenant_id=p.tenant_id WHERE p.id=? AND p.tenant_id=? AND p.active=1');
        foreach ($data['items'] as $item) {
            $qty = max(1, min(99, (int)($item['quantity'] ?? 1)));
            $productId = (int)($item['product_id'] ?? 0); $sizeId = (int)($item['size_id'] ?? 0);
            $q->execute([$sizeId, $productId, $t]); $row = $q->fetch();
            if (!$row || !(int)$row['available']) fail('Produto indisponível.', 422, ['product_id' => $productId]);
            $unit = money($row['price']);
            if ($unit <= 0) fail('Item sem preço oficial.', 422, ['item' => $row['name']]);
            $addonData = normalize_item_addons($pdo, (array)($item['addons'] ?? []), $qty);
            $line = money($unit * $qty + $addonData['total']); $subtotal += $line;
            $normalized[] = ['product_id' => $productId, 'size_id' => $sizeId ?: null, 'name' => $row['name'], 'quantity' => $qty, 'unit_price' => $unit, 'line_total' => $line, 'addons' => $addonData['items']];
        }
        $discount = 0.0;
        if (!empty($data['coupon_code'])) { $coupon = coupon_for_code(safe_string($data['coupon_code'])); if ($coupon) $discount = calculate_discount($coupon, $subtotal); }
        // Taxa: se houver área cadastrada para o bairro, ela prevalece sobre o valor enviado.
        $address = (array)($data['delivery_address'] ?? []);
        $area = store_find_area((string)($address['neighborhood'] ?? ''), (string)($address['cep'] ?? ''));
        $deliveryFee = $area ? money($area['delivery_fee']) : money($data['delivery_fee'] ?? 0);
        $total = max(0, money($subtotal - $discount + $deliveryFee));
        $pdo->prepare('INSERT INTO orders(tenant_id,external_order_id,idempotency_key,customer_id,status,subtotal,discount,delivery_fee,total,payment_method,payment_status,delivery_area_id,delivery_address,notes,source,utm,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$t, $external ?: null, $idem ?: null, $customerId ?: null, 'received', $subtotal, $discount, $deliveryFee, $total, safe_string($data['payment_method'], 30), 'pending', $area['id'] ?? null, json_encode($address, JSON_UNESCAPED_UNICODE), safe_string($data['notes'] ?? '', 1000), safe_string($data['source'] ?? 'site', 40), json_encode($data['utm'] ?? [], JSON_UNESCAPED_UNICODE), now_utc(), now_utc()]);
        $orderId = (int)$pdo->lastInsertId();
        $itemStmt = $pdo->prepare('INSERT INTO order_items(tenant_id,order_id,product_id,size_id,name,quantity,unit_price,line_total,created_at) VALUES(?,?,?,?,?,?,?,?,?)');
        $addonStmt = $pdo->prepare('INSERT INTO order_item_addons(tenant_id,order_item_id,addon_id,quantity,unit_price) VALUES(?,?,?,?,?)');
        foreach ($normalized as $item) {
            $itemStmt->execute([$t, $orderId, $item['product_id'] ?: null, $item['size_id'], $item['name'], $item['quantity'], $item['unit_price'], $item['line_total'], now_utc()]);
            $itemId = (int)$pdo->lastInsertId();
            foreach ($item['addons'] as $addon) $addonStmt->execute([$t, $itemId, $addon['addon_id'], $addon['quantity'], $addon['unit_price']]);
        }
        $pdo->prepare('INSERT INTO payments(tenant_id,order_id,method,status,amount,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$t, $orderId, safe_string($data['payment_method'], 30), 'pending', $total, now_utc(), now_utc()]);
        if ($customerId) $pdo->prepare('UPDATE customers SET total_orders=total_orders+1,last_order_at=?,updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), now_utc(), $customerId, $t]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    audit('create', 'order', $orderId, [], ['total' => $total, 'source' => $data['source'] ?? 'site']);
    enqueue_webhook('order.created', ['order_id' => $orderId, 'status' => 'received']);
    ok(['id' => $orderId, 'status' => 'received', 'subtotal' => $subtotal, 'discount' => $discount, 'delivery_fee' => $deliveryFee, 'total' => $total], 201);
}

function transition_order(int $id, string $status): never {
    $allowed = ['new', 'received', 'confirmed', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'cancelled'];
    if (!in_array($status, $allowed, true)) fail('Status inválido.', 422);
    $s = db()->prepare('SELECT * FROM orders WHERE id=? AND tenant_id=?'); $s->execute([$id, tid()]); $order = $s->fetch();
    if (!$order) fail('Pedido não encontrado.', 404);
    $set = ['status=?', 'updated_at=?']; $params = [$status, now_utc()];
    $timestampColumns = ['delivered' => 'delivered_at', 'out_for_delivery' => 'out_for_delivery_at', 'ready' => 'ready_at', 'cancelled' => 'cancelled_at'];
    if (isset($timestampColumns[$status])) { $set[] = $timestampColumns[$status] . '=?'; $params[] = now_utc(); }
    $params[] = $id; $params[] = tid();
    db()->prepare('UPDATE orders SET ' . implode(',', $set) . ' WHERE id=? AND tenant_id=?')->execute($params);
    audit('status_change', 'order', $id, ['status' => $order['status']], ['status' => $status]);
    enqueue_webhook('order.' . str_replace('_', '-', $status), ['order_id' => $id, 'status' => $status]);
    dispatch_on_order_status($id, $status);
    ok(['id' => $id, 'status' => $status]);
}

/* ---------------- Cupons e entrega ---------------- */

function coupons_route(string $sub): never {
    if ($sub === 'validate' && method() === 'POST') {
        $d = request_json(); validate_required($d, ['code', 'subtotal']);
        $coupon = coupon_for_code(safe_string($d['code'])); if (!$coupon) fail('Cupom inválido ou expirado.', 422);
        ok(['valid' => true, 'discount' => calculate_discount($coupon, money($d['subtotal'])), 'coupon' => $coupon]);
    }
    fail('Rota de cupons inválida.', 404);
}
function coupon_for_code(string $code): ?array {
    $s = db()->prepare('SELECT * FROM coupons WHERE tenant_id=? AND UPPER(code)=UPPER(?) AND active=1 AND (valid_from IS NULL OR valid_from<=?) AND (valid_until IS NULL OR valid_until>=?) LIMIT 1');
    $s->execute([tid(), $code, now_utc(), now_utc()]);
    return $s->fetch() ?: null;
}
function calculate_discount(array $coupon, float $subtotal): float {
    if ($subtotal < (float)$coupon['minimum_order']) return 0.0;
    return $coupon['type'] === 'percent' ? round($subtotal * (float)$coupon['value'] / 100, 2) : min($subtotal, (float)$coupon['value']);
}
function delivery_check(): never {
    $d = method() === 'GET' ? $_GET : request_json(); validate_required($d, ['subtotal']);
    $area = store_find_area(safe_string($d['neighborhood'] ?? '', 120), safe_string($d['cep'] ?? '', 12));
    if (!$area) fail('Endereço fora da área de entrega.', 422);
    if (money($d['subtotal']) < (float)$area['minimum_order']) fail('Pedido abaixo do mínimo da área.', 422, ['minimum_order' => (float)$area['minimum_order']]);
    ok(['available' => true, 'area' => $area]);
}

/* ---------------- Painel: dashboard e relatórios ---------------- */

function dashboard(): never {
    require_permission('dashboard.view');
    $pdo = db(); $t = tid(); $day = business_day(); $from = $day['start']; $to = $day['end'];
    $one = function (string $sql, array $p = []) use ($pdo, $t) { $s = $pdo->prepare($sql); $s->execute([$t, ...$p]); return $s->fetchColumn(); };
    $paid = revenue_order_condition();
    $stats = [];
    $stats['orders_now'] = (int)$one("SELECT COUNT(*) FROM orders WHERE tenant_id=? AND status NOT IN ('delivered','cancelled')");
    foreach (['preparing', 'ready', 'out_for_delivery'] as $st) $stats[$st] = (int)$one('SELECT COUNT(*) FROM orders WHERE tenant_id=? AND status=?', [$st]);
    // Entregues no dia: pela hora da entrega (não pela hora do pedido), no fuso da loja.
    $stats['delivered_today'] = (int)$one("SELECT COUNT(*) FROM orders WHERE tenant_id=? AND status='delivered' AND COALESCE(delivered_at,updated_at)>=? AND COALESCE(delivered_at,updated_at)<?", [$from, $to]);
    // Faturamento do dia: pedidos feitos no dia de operação que contam como venda (ver revenue_order_condition).
    $stats['orders_today'] = (int)$one("SELECT COUNT(*) FROM orders WHERE tenant_id=? AND created_at>=? AND created_at<? AND $paid", [$from, $to]);
    $stats['revenue_today'] = round((float)$one("SELECT COALESCE(SUM(total),0) FROM orders WHERE tenant_id=? AND created_at>=? AND created_at<? AND $paid", [$from, $to]), 2);
    $stats['cancelled_today'] = (int)$one("SELECT COUNT(*) FROM orders WHERE tenant_id=? AND created_at>=? AND created_at<? AND status='cancelled'", [$from, $to]);
    $stats['average_ticket'] = $stats['orders_today'] ? round($stats['revenue_today'] / $stats['orders_today'], 2) : 0;
    $prep = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite' ? '(julianday(ready_at)-julianday(created_at))*1440' : 'TIMESTAMPDIFF(MINUTE,created_at,ready_at)';
    $stats['avg_prep_min'] = (float)$one("SELECT COALESCE(AVG($prep),0) FROM orders WHERE tenant_id=? AND ready_at IS NOT NULL AND ready_at>=? AND ready_at<?", [$from, $to]);
    $latest = tenant_rows('SELECT o.*,c.name customer_name,c.phone customer_phone FROM orders o LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id WHERE o.tenant_id=? ORDER BY o.id DESC LIMIT 12');
    ok(['stats' => $stats, 'business_day' => $day, 'latest_orders' => $latest]);
}

function reports_route(): never {
    require_permission('reports.view');
    $type = safe_string($_GET['type'] ?? 'sales');
    if ($type === 'products') $rows = tenant_rows("SELECT oi.name,SUM(oi.quantity) quantity,SUM(oi.line_total) revenue FROM order_items oi JOIN orders o ON o.id=oi.order_id AND o.tenant_id=oi.tenant_id WHERE oi.tenant_id=? AND " . revenue_order_condition('o') . " GROUP BY oi.name ORDER BY quantity DESC");
    elseif ($type === 'customers') $rows = tenant_rows('SELECT c.name,c.phone,COUNT(o.id) orders,COALESCE(SUM(o.total),0) revenue FROM customers c LEFT JOIN orders o ON o.customer_id=c.id AND o.tenant_id=c.tenant_id WHERE c.tenant_id=? GROUP BY c.id,c.name,c.phone ORDER BY revenue DESC');
    else {
        // Vendas por dia de operação no fuso da loja (as datas do banco estão em UTC).
        $since = gmdate('Y-m-d H:i:s', strtotime(business_day()['start'] . ' UTC') - 90 * 86400);
        $byDay = [];
        foreach (tenant_rows('SELECT created_at,total FROM orders WHERE tenant_id=? AND created_at>=? AND ' . revenue_order_condition(), [$since]) as $o) {
            $d = business_date_of((string)$o['created_at']);
            $byDay[$d] ??= ['day' => $d, 'orders' => 0, 'revenue' => 0.0];
            $byDay[$d]['orders']++; $byDay[$d]['revenue'] += (float)$o['total'];
        }
        krsort($byDay);
        $rows = array_map(fn($r) => ['day' => $r['day'], 'orders' => $r['orders'], 'revenue' => round($r['revenue'], 2), 'average_ticket' => round($r['revenue'] / $r['orders'], 2)], array_values($byDay));
    }
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=relatorio-' . $type . '.csv');
        $out = fopen('php://output', 'w'); if ($rows) fputcsv($out, array_keys($rows[0])); foreach ($rows as $row) fputcsv($out, $row); exit;
    }
    ok(['type' => $type, 'rows' => $rows]);
}

/* ---------------- Painel: cadastros genéricos ---------------- */

function admin_route(array $segments): never {
    $resource = $segments[1] ?? '';
    $id = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : null;
    if (!isset(ADMIN_RESOURCES[$resource])) fail('Recurso administrativo não suportado.', 404);
    $cfg = ADMIN_RESOURCES[$resource]; $table = $cfg['table'];
    require_permission($cfg['perm']);
    $t = tid();
    if (method() === 'GET') {
        if ($id) { $s = db()->prepare("SELECT * FROM $table WHERE id=? AND tenant_id=?"); $s->execute([$id, $t]); $row = $s->fetch(); if (!$row) fail('Registro não encontrado.', 404); ok($row); }
        [$page, $per, $offset] = pagination();
        $s = db()->prepare("SELECT * FROM $table WHERE tenant_id=? ORDER BY id DESC LIMIT $per OFFSET $offset"); $s->execute([$t]);
        ok(['items' => $s->fetchAll(), 'pagination' => ['page' => $page, 'per_page' => $per]]);
    }
    if ($id && method() === 'DELETE') {
        $s = db()->prepare("UPDATE $table SET active=0,updated_at=? WHERE id=? AND tenant_id=?"); $s->execute([now_utc(), $id, $t]);
        if (!$s->rowCount()) fail('Registro não encontrado.', 404);
        audit('archive', $table, $id); ok(['id' => $id]);
    }
    $data = request_json();
    if (method() === 'POST') {
        if (in_array('slug', $cfg['fields'], true) && trim((string)($data['slug'] ?? '')) === '' && !empty($data['name'])) $data['slug'] = (string)$data['name'];
        if ($table === 'coupons' && isset($data['code'])) $data['code'] = strtoupper(trim((string)$data['code']));
        if ($table === 'delivery_areas') {
            $data['city'] = ($data['city'] ?? '') !== '' ? $data['city'] : 'Belo Horizonte';
            $data['state'] = ($data['state'] ?? '') !== '' ? $data['state'] : 'MG';
            if (($data['neighborhood'] ?? '') === '') $data['neighborhood'] = $data['name'] ?? '';
        }
    }
    $columns = []; $values = [];
    foreach ($cfg['fields'] as $field) {
        if (!array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === null || is_array($data[$field])) continue;
        $value = $field === 'slug' ? normalize_slug((string)$data[$field]) : $data[$field];
        if (isset(ADMIN_FOREIGN[$field])) {
            $chk = db()->prepare('SELECT COUNT(*) FROM ' . ADMIN_FOREIGN[$field] . ' WHERE id=? AND tenant_id=?'); $chk->execute([(int)$value, $t]);
            if (!(int)$chk->fetchColumn()) fail("Referência inválida em $field.", 422, ['field' => $field]);
        }
        $columns[] = $field; $values[] = $value;
    }
    if (!$columns) fail('Nenhum campo válido.', 422);
    if (method() === 'POST') {
        $marks = implode(',', array_fill(0, count($columns), '?'));
        db()->prepare("INSERT INTO $table (tenant_id," . implode(',', $columns) . ",created_at,updated_at) VALUES (?,$marks,?,?)")->execute([$t, ...$values, now_utc(), now_utc()]);
        $newId = (int)db()->lastInsertId(); audit('create', $table, $newId, [], $data); ok(['id' => $newId], 201);
    }
    if ($id && (method() === 'PUT' || method() === 'PATCH')) {
        $set = implode(',', array_map(fn($c) => "$c=?", $columns));
        $s = db()->prepare("UPDATE $table SET $set,updated_at=? WHERE id=? AND tenant_id=?"); $s->execute([...$values, now_utc(), $id, $t]);
        if (!$s->rowCount()) fail('Registro não encontrado.', 404);
        audit('update', $table, $id, [], $data); ok(['id' => $id]);
    }
    fail('Método não suportado.', 405);
}

function sync_route(): never { require_permission('integrations.manage'); if (safe_string($_GET['resource'] ?? 'menu') === 'menu') catalog_products(); fail('Sincronização não suportada.', 404); }

/* ---------------- Webhooks ---------------- */

function incoming_webhook(array $segments): never {
    if (method() !== 'POST') fail('Método não suportado.', 405);
    $signature = (string)($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');
    $payload = file_get_contents('php://input') ?: '';
    $secret = (string)(current_tenant()['webhook_secret'] ?? '');
    if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) fail('Assinatura de webhook inválida.', 401);
    $data = json_decode($payload, true) ?: [];
    db()->prepare('INSERT INTO webhooks(tenant_id,direction,event,payload,signature,status,retry_count,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([tid(), 'inbound', safe_string($segments[1] ?? 'unknown', 120), json_encode(redact($data), JSON_UNESCAPED_UNICODE), $signature, 'received', 0, now_utc(), now_utc()]);
    ok(['received' => true], 202);
}
function enqueue_webhook(string $event, array $payload): void {
    try {
        db()->prepare('INSERT INTO webhooks(tenant_id,direction,event,payload,status,retry_count,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([tid(), 'outbound', $event, json_encode($payload, JSON_UNESCAPED_UNICODE), 'pending', 0, now_utc(), now_utc()]);
    } catch (Throwable $e) { log_debug('webhook', 'Falha ao enfileirar webhook', ['error' => $e->getMessage()]); }
    mcp_notify_event($event, $payload); // aviso ao cliente que pediu pelo WhatsApp
}
