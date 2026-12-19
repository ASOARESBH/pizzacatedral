<?php
declare(strict_types=1);
/**
 * Multi-tenant: cada loja (tenant) é identificada pelo domínio da requisição.
 * Todas as tabelas de negócio têm tenant_id e toda consulta filtra por tid().
 */

function normalize_domain(string $domain): string {
    $domain = strtolower(trim($domain));
    $domain = preg_replace('#^[a-z]+://#', '', $domain) ?? '';
    $domain = explode('/', $domain)[0];
    $domain = preg_replace('/:\d+$/', '', $domain) ?? '';
    $domain = rtrim($domain, '.');
    return str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;
}

function request_host(): string { return normalize_domain((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')); }

function tenant_find_by_domain(string $domain): ?array {
    $domain = normalize_domain($domain);
    if ($domain === '') return null;
    $s = db()->prepare('SELECT t.* FROM tenant_domains d JOIN tenants t ON t.id=d.tenant_id WHERE d.domain=? LIMIT 1');
    $s->execute([$domain]);
    return $s->fetch() ?: null;
}

function tenant_find_by_slug(string $slug): ?array {
    $s = db()->prepare('SELECT * FROM tenants WHERE slug=? LIMIT 1');
    $s->execute([$slug]);
    return $s->fetch() ?: null;
}

/** Loja da requisição atual; domínio não cadastrado usa a loja principal (DEFAULT_TENANT). */
function current_tenant(bool $required = true): ?array {
    if (array_key_exists('tenant', $GLOBALS['__tenant_ctx'] ?? [])) {
        $t = $GLOBALS['__tenant_ctx']['tenant'];
    } else {
        $t = null;
        if (PHP_SAPI === 'cli') {
            $slug = (string)env_value('TENANT', (string)env_value('DEFAULT_TENANT', ''));
            if ($slug !== '') $t = tenant_find_by_slug($slug);
        } else {
            $host = request_host();
            $t = tenant_find_by_domain($host);
            // Domínio não cadastrado (ex.: alias, IP, endereço temporário da hospedagem) abre a loja principal.
            if (!$t) {
                $slug = (string)env_value('DEFAULT_TENANT', '');
                if ($slug !== '') $t = tenant_find_by_slug($slug);
            }
        }
        $GLOBALS['__tenant_ctx']['tenant'] = $t;
    }
    if (!$t && $required) fail('Loja não encontrada para este endereço.', 404, ['host' => request_host()]);
    return $t;
}

function set_current_tenant(?array $tenant): void { $GLOBALS['__tenant_ctx']['tenant'] = $tenant; }
function tid(): int { return (int)current_tenant(true)['id']; }
function tenant_active(?array $t = null): bool { $t ??= current_tenant(false); return $t !== null && ($t['status'] ?? '') === 'active'; }

function random_secret(int $bytes = 24): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }

/** Valor de configuração da loja atual (tabela settings). */
function tenant_setting(string $key, ?string $default = null): ?string {
    $s = db()->prepare('SELECT setting_value FROM settings WHERE tenant_id=? AND setting_key=?');
    $s->execute([tid(), $key]);
    $v = $s->fetchColumn();
    return $v === false ? $default : (string)$v;
}

const TENANT_DEFAULT_SIZES = [['Pequena 25 cm', 'p', 35.00], ['Média 30 cm', 'm', 43.00], ['Grande 35 cm', 'g', 49.99]];
const TENANT_TEMPLATE_PIZZAS = [
    ['À Moda da Casa', 'a-moda-da-casa', 'Molho, muçarela, presunto, calabresa, bacon, tomate, cebola, pimentão e orégano.', 'moda-da-casa.jpg', 1],
    ['Calabresa', 'calabresa', 'Molho, muçarela, calabresa, cebola e orégano.', 'calabresa.jpg', 1],
    ['Napolitana', 'napolitana', 'Molho, muçarela, presunto e orégano.', 'napolitana.jpg', 0],
    ['3 Queijos', '3-queijos', 'Molho, muçarela, requeijão cremoso, queijo minas e orégano.', '3-queijos.jpg', 0],
    ['Portuguesa', 'portuguesa', 'Molho, muçarela, presunto, tomate, azeitona, ovo e orégano.', 'portuguesa.jpg', 0],
    ['Caipira', 'caipira', 'Molho, muçarela, milho, bacon, azeitona e orégano.', 'caipira.jpg', 0],
    ['Muçarela', 'mucarela', 'Molho, muçarela, tomate e orégano.', 'mucarela.jpg', 0],
    ['Lombinho', 'lombinho', 'Molho, muçarela, lombinho, cheddar e orégano.', 'lombinho.jpg', 0],
    ['Frango com Requeijão', 'frango-com-requeijao', 'Molho, muçarela, frango desfiado, requeijão cremoso e orégano.', 'frango-requeijao.jpg', 0],
];

// Bebidas do cardápio de inauguração (nome, slug, descrição, imagem, preço)
const TENANT_TEMPLATE_DRINKS = [
    ['Coca-Cola 2 L', 'coca-cola-2l', 'Garrafa 2 litros, gelada.', 'cola-2l.jpg', 15.00],
    ['Coca-Cola Zero 2 L', 'coca-cola-zero-2l', 'Garrafa 2 litros, gelada.', 'cola-zero-2l.jpg', 15.00],
    ['Guaraná 2 L', 'guarana-2l', 'Garrafa 2 litros, gelada.', 'guarana-2l.jpg', 12.00],
    ['Guarapan 2 L', 'guarapan-2l', 'Garrafa 2 litros, gelada.', 'guarapan-2l.jpg', 12.00],
    ['Kuat 2 L', 'kuat-2l', 'Garrafa 2 litros, gelada.', '', 9.00],
    ['Coca-Cola 1 L', 'coca-cola-1l', 'Garrafa individual 1 litro, gelada.', 'cola-2l.jpg', 10.00],
    ['Coca-Cola Zero 600 ml', 'coca-cola-zero-600ml', 'Garrafa individual 600 ml, gelada.', 'cola-zero-2l.jpg', 10.00],
    ['Coca-Cola lata', 'coca-cola-lata', 'Lata 350 ml, gelada.', 'cola-lata.jpg', 6.00],
    ['Coca-Cola Zero lata', 'coca-cola-zero-lata', 'Lata 350 ml, gelada.', 'cola-zero-lata.jpg', 6.00],
];

/**
 * Cria uma loja completa: tenant, domínios, configurações, categorias, (opcional) cardápio modelo
 * e o primeiro usuário administrador. Devolve as credenciais em texto puro UMA única vez.
 */
function provision_tenant(array $d): array {
    $pdo = db();
    $name = safe_string($d['name'] ?? '', 180);
    $slug = normalize_slug(trim((string)($d['slug'] ?? '')) !== '' ? (string)$d['slug'] : $name);
    if ($name === '' || $slug === '') fail('Informe o nome da loja.', 422, ['field' => 'name']);
    if (tenant_find_by_slug($slug)) fail('Já existe uma loja com esse identificador.', 422, ['field' => 'slug']);
    $domains = array_values(array_unique(array_filter(array_map('normalize_domain', (array)($d['domains'] ?? [])))));
    foreach ($domains as $dom) {
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$|^localhost$/', $dom)) fail("Domínio inválido: $dom", 422, ['field' => 'domains']);
        if (tenant_find_by_domain($dom)) fail("O domínio $dom já pertence a outra loja.", 422, ['field' => 'domains']);
    }
    $adminEmail = strtolower(safe_string($d['admin_email'] ?? '', 180));
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) fail('Informe um e-mail válido para o administrador da loja.', 422, ['field' => 'admin_email']);
    $chk = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email=?'); $chk->execute([$adminEmail]);
    if ((int)$chk->fetchColumn()) fail('Esse e-mail já é usado por outro usuário.', 422, ['field' => 'admin_email']);
    $password = (string)($d['admin_password'] ?? '');
    $generated = $password === '';
    if ($generated) $password = random_secret(10);
    if (strlen($password) < 8) fail('A senha precisa ter pelo menos 8 caracteres.', 422, ['field' => 'admin_password']);

    $apiKey = (string)($d['api_key'] ?? '') ?: 'pk_' . random_secret(24);
    $siteToken = (string)($d['site_token'] ?? '') ?: 'st_' . random_secret(18);
    $webhookSecret = (string)($d['webhook_secret'] ?? '') ?: random_secret(24);
    $now = now_utc();
    $insert = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO tenants(name,slug,status,api_key_hash,site_token_hash,webhook_secret,webhook_url,plan,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$name, $slug, 'active', hash('sha256', $apiKey), hash('sha256', $siteToken), $webhookSecret, safe_string($d['webhook_url'] ?? '', 500), safe_string($d['plan'] ?? 'padrao', 40), $now, $now]);
        $tenantId = (int)$pdo->lastInsertId();
        $ds = $pdo->prepare('INSERT INTO tenant_domains(tenant_id,domain,is_primary,created_at) VALUES(?,?,?,?)');
        foreach ($domains as $i => $dom) $ds->execute([$tenantId, $dom, $i === 0 ? 1 : 0, $now]);

        $cs = $pdo->prepare("$insert INTO categories(tenant_id,name,slug,display_order,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?)");
        foreach ([['Pizzas', 'pizzas', 1], ['Bebidas', 'bebidas', 2], ['Sobremesas', 'sobremesas', 3]] as $c) $cs->execute([$tenantId, $c[0], $c[1], $c[2], 1, $now, $now]);

        if (!empty($d['template_menu'])) {
            $catId = (int)$pdo->query('SELECT id FROM categories WHERE tenant_id=' . $tenantId . " AND slug='pizzas'")->fetchColumn();
            $ps = $pdo->prepare('INSERT INTO products(tenant_id,category_id,name,slug,description,image_url,featured,display_order,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)');
            $ss = $pdo->prepare('INSERT INTO product_sizes(tenant_id,product_id,name,slug,price,display_order,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)');
            foreach (TENANT_TEMPLATE_PIZZAS as $i => $p) {
                $ps->execute([$tenantId, $catId, $p[0], $p[1], $p[2], 'assets/images/cardapio/' . $p[3], $p[4], $i + 1, $now, $now]);
                $pid = (int)$pdo->lastInsertId();
                foreach (TENANT_DEFAULT_SIZES as $o => $sz) $ss->execute([$tenantId, $pid, $sz[0], $sz[1], $sz[2], $o + 1, $now, $now]);
            }
            $drinkCat = (int)$pdo->query('SELECT id FROM categories WHERE tenant_id=' . $tenantId . " AND slug='bebidas'")->fetchColumn();
            foreach (TENANT_TEMPLATE_DRINKS as $i => $d2) {
                $ps->execute([$tenantId, $drinkCat, $d2[0], $d2[1], $d2[2], $d2[3] ? 'assets/images/bebidas/' . $d2[3] : '', 0, $i + 1, $now, $now]);
                $ss->execute([$tenantId, (int)$pdo->lastInsertId(), 'Unidade', 'un', $d2[4], 1, $now, $now]);
            }
        }

        $settings = array_merge([
            'store_name' => $name, 'tagline' => '', 'city' => '', 'whatsapp' => '', 'phone' => '', 'phone_display' => '', 'address' => '',
            'instagram' => '', 'ifood_url' => '', 'logo_url' => 'assets/images/loja-padrao.svg', 'promo_title' => '', 'promo_subtitle' => '', 'promo_note' => '',
            'store_open' => '1', 'closed_message' => 'Estamos fechados no momento. Volte mais tarde!', 'opening_hours' => '',
            'pickup_enabled' => '1', 'delivery_unlisted' => 'accept', 'delivery_mode' => 'area', 'delivery_origin_link' => '', 'delivery_origin_lat' => '', 'delivery_origin_lng' => '', 'delivery_round_trip' => '1', 'delivery_km_price' => '', 'delivery_min_fee' => '', 'delivery_max_km' => '', 'delivery_free_above' => '', 'delivery_road_factor' => '1.3', 'delivery_routing' => 'osrm', 'delivery_level_basis' => 'customer', 'delivery_levels' => '[]', 'mp_enabled' => '0', 'mp_pix_enabled' => '1', 'mp_card_enabled' => '1', 'mp_max_installments' => '1', 'mp_pix_expiration_min' => '30', 'mp_statement_descriptor' => '', 'pay_on_delivery_cash' => '1', 'pay_on_delivery_card' => '1', 'pay_on_delivery_pix' => '1', 'google_business_url' => '', 'order_flow_mode' => 'free', 'order_flow' => '', 'checkout_fields' => '{"email":"optional","complement":"optional","reference":"optional","notes":"optional","coupon_code":"optional"}', 'combo_label' => '', 'combo_price' => '', 'combo_size_slug' => 'g', 'combo_product_slug' => '', 'order_minimum' => '0', 'currency' => 'BRL', 'theme_color' => '#7a0d0d',
        ], array_map('strval', (array)($d['settings'] ?? [])));
        $st = $pdo->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,?,?)');
        foreach ($settings as $k => $v) $st->execute([$tenantId, $k, safe_string($v, 1000), in_array($k, STORE_PUBLIC_SETTINGS, true) ? 1 : 0, $now]);

        $roleId = (int)$pdo->query("SELECT id FROM roles WHERE slug='admin'")->fetchColumn();
        $pdo->prepare('INSERT INTO users(tenant_id,role_id,name,email,password_hash,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$tenantId, $roleId ?: null, safe_string($d['admin_name'] ?? ('Administrador ' . $name), 180), $adminEmail, password_hash($password, PASSWORD_DEFAULT), 1, $now, $now]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }

    return ['tenant_id' => $tenantId, 'slug' => $slug, 'domains' => $domains, 'admin_email' => $adminEmail,
        'admin_password' => $generated ? $password : null, 'api_key' => $apiKey, 'site_token' => $siteToken, 'webhook_secret' => $webhookSecret];
}

/** Gera novas credenciais de integração da loja (as antigas deixam de funcionar). */
function rotate_tenant_keys(int $tenantId): array {
    $apiKey = 'pk_' . random_secret(24); $siteToken = 'st_' . random_secret(18); $secret = random_secret(24);
    db()->prepare('UPDATE tenants SET api_key_hash=?, site_token_hash=?, webhook_secret=?, updated_at=? WHERE id=?')
        ->execute([hash('sha256', $apiKey), hash('sha256', $siteToken), $secret, now_utc(), $tenantId]);
    return ['api_key' => $apiKey, 'site_token' => $siteToken, 'webhook_secret' => $secret];
}
