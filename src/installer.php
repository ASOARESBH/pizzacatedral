<?php
declare(strict_types=1);
/**
 * Instalação multi-tenant (usada pelo terminal em database/install.php e pelo navegador em /instalar/).
 * $o aceita: admin_email, admin_password, platform_email, platform_password, domains, tenant_name.
 * Valores ausentes vêm do .env. Pode rodar de novo sem apagar dados.
 */
function run_installer(array $o = []): array {
    $opt = fn(string $k, string $env, string $def = '') => (string)(($o[$k] ?? '') !== '' ? $o[$k] : env_value($env, $def));
    $pdo = db();
    $driver = strtolower((string)env_value('DB_DRIVER', 'sqlite'));
    $schema = file_get_contents(APP_ROOT . '/database/' . ($driver === 'sqlite' ? 'schema.sqlite.sql' : 'schema.sql'));
    if ($schema === false) throw new RuntimeException('Schema não encontrado.');
    if ($driver !== 'sqlite') {
        $schema = preg_replace('/^CREATE DATABASE.*?;\s*/is', '', $schema);
        $schema = preg_replace('/^USE .*?;\s*/im', '', $schema);
    }
    foreach (preg_split('/;\s*(?:\n|$)/', (string)$schema) as $statement) {
        $statement = trim($statement);
        if ($statement === '') continue;
        try { $pdo->exec($statement); }
        catch (PDOException $e) { if (!(str_starts_with($statement, 'CREATE INDEX') && str_contains($e->getMessage(), 'Duplicate'))) throw $e; }
    }

    $insert = $driver === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    $now = now_utc();
    $roles = [['Super Admin (plataforma)', 'super_admin'], ['Administrador', 'admin'], ['Gerente', 'manager'], ['Atendente', 'attendant'], ['Cozinha', 'kitchen'], ['Expedição', 'dispatch'], ['Entregador', 'driver'], ['Financeiro', 'finance'], ['Estoque', 'inventory'], ['Consulta', 'viewer']];
    $stmt = $pdo->prepare("$insert INTO roles(name,slug,created_at) VALUES(?,?,?)"); foreach ($roles as $r) $stmt->execute([$r[0], $r[1], $now]);
    $permissions = ['dashboard.view', 'orders.view', 'orders.manage', 'customers.view', 'customers.manage', 'catalog.view', 'catalog.manage', 'delivery.manage', 'inventory.manage', 'finance.view', 'reports.view', 'integrations.manage', 'admin.manage', 'audit.view'];
    $stmt = $pdo->prepare("$insert INTO permissions(name,slug,created_at) VALUES(?,?,?)"); foreach ($permissions as $p) $stmt->execute([$p, $p, $now]);
    $permissionIds = array_flip($pdo->query('SELECT id,slug FROM permissions')->fetchAll(PDO::FETCH_KEY_PAIR));
    $rolePermissions = [
        'super_admin' => array_keys($permissionIds), 'admin' => array_keys($permissionIds),
        'manager' => ['dashboard.view', 'orders.view', 'orders.manage', 'customers.view', 'customers.manage', 'catalog.view', 'catalog.manage', 'delivery.manage', 'inventory.manage', 'finance.view', 'reports.view', 'integrations.manage'],
        'attendant' => ['dashboard.view', 'orders.view', 'orders.manage', 'customers.view', 'customers.manage', 'catalog.view'],
        'kitchen' => ['dashboard.view', 'orders.view', 'orders.manage'], 'dispatch' => ['dashboard.view', 'orders.view', 'orders.manage', 'delivery.manage'],
        'driver' => ['orders.view', 'delivery.manage'], 'finance' => ['dashboard.view', 'orders.view', 'finance.view', 'reports.view'],
        'inventory' => ['dashboard.view', 'catalog.view', 'inventory.manage', 'reports.view'], 'viewer' => ['dashboard.view', 'orders.view', 'customers.view', 'catalog.view', 'reports.view'],
    ];
    $rp = $pdo->prepare("$insert INTO role_permissions(role_id,permission_id) VALUES(?,?)");
    $rid = $pdo->prepare('SELECT id FROM roles WHERE slug=?');
    foreach ($rolePermissions as $slug => $slugs) { $rid->execute([$slug]); $roleId = (int)$rid->fetchColumn(); foreach ($slugs as $perm) $rp->execute([$roleId, $permissionIds[$perm]]); }

    $out = ['success' => true, 'message' => 'Banco instalado/atualizado com sucesso.', 'driver' => $driver];

    // Administrador da plataforma (tenant_id NULL)
    $platformEmail = strtolower($opt('platform_email', 'PLATFORM_ADMIN_EMAIL', 'plataforma@pizzacatedral.com.br'));
    $check = $pdo->prepare('SELECT id FROM users WHERE email=?'); $check->execute([$platformEmail]);
    if (!$check->fetchColumn()) {
        $pass = $opt('platform_password', 'PLATFORM_ADMIN_PASSWORD');
        $generated = $pass === ''; if ($generated) $pass = random_secret(10);
        $rid->execute(['super_admin']);
        $pdo->prepare('INSERT INTO users(tenant_id,role_id,name,email,password_hash,active,created_at,updated_at) VALUES(NULL,?,?,?,?,1,?,?)')->execute([(int)$rid->fetchColumn(), 'Administrador da plataforma', $platformEmail, password_hash($pass, PASSWORD_DEFAULT), $now, $now]);
        $out['plataforma'] = ['painel' => '/plataforma/', 'email' => $platformEmail, 'senha' => $generated ? $pass . '  (gerada agora: anote)' : '(a senha que você definiu)'];
    } else {
        $out['plataforma'] = ['painel' => '/plataforma/', 'email' => $platformEmail, 'senha' => 'já existia, mantida'];
    }

    // Primeira loja
    if (!(int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn()) {
        // Valores de exemplo (change-me...) nunca viram credencial real, a menos que ALLOW_DEMO_KEYS=1 (testes)
        $demo = filter_var(env_value('ALLOW_DEMO_KEYS', '0'), FILTER_VALIDATE_BOOLEAN);
        $env = fn(string $k) => ($v = (string)env_value($k, '')) !== '' && ($demo || !str_starts_with($v, 'change-me')) ? $v : '';
        $domains = preg_split('/[\s,;]+/', $opt('domains', 'FIRST_TENANT_DOMAINS', 'pizzacatedral.com.br')) ?: [];
        $result = provision_tenant([
            'name' => $opt('tenant_name', 'FIRST_TENANT_NAME', 'Pizza Catedral'),
            'slug' => (string)env_value('DEFAULT_TENANT', 'pizza-catedral') ?: 'pizza-catedral',
            'domains' => $domains, 'template_menu' => true,
            'admin_email' => $opt('admin_email', 'ADMIN_EMAIL', 'admin@pizzacatedral.com.br'),
            'admin_password' => $opt('admin_password', 'ADMIN_PASSWORD'),
            'api_key' => $env('ERP_API_KEY'),
            'site_token' => $env('SITE_PUBLIC_TOKEN'),
            'webhook_secret' => $env('ERP_WEBHOOK_SECRET'),
            'webhook_url' => (string)env_value('SITE_WEBHOOK_URL', ''),
            'settings' => [
                'logo_url' => 'assets/images/logo.jpg', 'tagline' => 'Sabor Divino!', 'city' => 'Belo Horizonte - MG', 'whatsapp' => '5531982573496', 'phone' => '5531982573496', 'phone_display' => '(31) 98257-3496',
                'address' => 'Rua Geraldo Ferreira de Abreu, 383 – Jardim Guanabara – BH', 'instagram' => 'pizzacatedralbh',
                'google_business_url' => 'https://www.google.com/search?q=Pizza+Catedral+BH&stick=H4sIAAAAAAAA_-NgU1I2qEg0szA1TTEztEhKMzWztDKoME82TTRJTjE0NTQ2NU82Sl3EKhiQWVWVqOCcWJKaUpSYo-DkAQC4h4xjOwAAAA&hl=pt-BR', 'combo_label' => 'Combo: Pizza Grande + Coca-Cola 2 L', 'combo_price' => '63.00', 'combo_size_slug' => 'g', 'combo_product_slug' => 'coca-cola-2l', 'promo_title' => 'Preço promocional de inauguração', 'promo_subtitle' => 'Qualquer sabor', 'promo_note' => 'Preços promocionais por tempo limitado.',
            ],
        ]);
        $out['primeira_loja'] = [
            'nome' => $opt('tenant_name', 'FIRST_TENANT_NAME', 'Pizza Catedral'), 'dominios' => $result['domains'], 'painel' => '/painel/',
            'email' => $result['admin_email'], 'senha' => $result['admin_password'] ? $result['admin_password'] . '  (gerada agora: anote)' : '(a senha que você definiu)',
            'api_key' => $result['api_key'], 'site_token' => $result['site_token'], 'webhook_secret' => $result['webhook_secret'],
        ];
    }

    log_debug('installer', 'Banco instalado', ['driver' => $driver]);
    return $out;
}

function system_installed(): bool {
    try { return (int)db()->query('SELECT COUNT(*) FROM tenants')->fetchColumn() > 0; } catch (Throwable $e) { return false; }
}
