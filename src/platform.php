<?php
declare(strict_types=1);
/**
 * API da plataforma (super admin): /api/v1/platform/*
 * Gerencia as lojas (tenants), seus domínios, status e credenciais. Não depende do domínio acessado.
 */

function platform_routes(array $s): never {
    // Opcional: restringe o painel da plataforma a domínios específicos (ex.: admin.suaplataforma.com.br)
    $only = array_filter(array_map('normalize_domain', preg_split('/[\s,;]+/', (string)env_value('PLATFORM_DOMAINS', '')) ?: []));
    if ($only && !in_array(request_host(), $only, true)) fail('Endpoint não encontrado.', 404);
    $action = $s[1] ?? '';
    $id = isset($s[2]) && ctype_digit($s[2]) ? (int)$s[2] : null;
    $sub = $s[3] ?? '';

    if ($action === 'login' && method() === 'POST') {
        rate_limit('platform-login:' . client_ip(), 8);
        $d = request_json(); validate_required($d, ['email', 'password']);
        $st = db()->prepare("SELECT u.* FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=? AND u.tenant_id IS NULL AND r.slug='super_admin' AND u.active=1 LIMIT 1");
        $st->execute([strtolower(safe_string($d['email'], 180))]);
        $u = $st->fetch();
        if (!$u || !password_verify((string)$d['password'], (string)$u['password_hash'])) fail('Credenciais inválidas.', 401);
        start_session(); session_regenerate_id(true);
        $_SESSION['platform_user'] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => 'super_admin'];
        audit('login', 'platform_user', (int)$u['id'], [], ['email' => $u['email']], 'platform');
        ok(['user' => $_SESSION['platform_user'], 'csrf_token' => csrf_token()]);
    }
    if ($action === 'me' && method() === 'GET') { start_session(); ok(['user' => $_SESSION['platform_user'] ?? null, 'csrf_token' => csrf_token()]); }
    if ($action === 'logout' && method() === 'POST') { start_session(); unset($_SESSION['platform_user']); ok(); }

    platform_user(true);
    require_csrf();

    if ($action === 'tenants' && !$id && method() === 'GET') platform_list_tenants();
    if ($action === 'tenants' && !$id && method() === 'POST') {
        $d = request_json();
        $d['domains'] = is_array($d['domains'] ?? null) ? $d['domains'] : preg_split('/[\s,;]+/', (string)($d['domains'] ?? ''));
        $d['template_menu'] = !empty($d['template_menu']);
        $result = provision_tenant($d);
        audit('create', 'tenant', $result['tenant_id'], [], ['name' => $d['name'] ?? '', 'domains' => $result['domains']], 'platform');
        ok($result + ['warning' => 'Guarde a senha e as credenciais agora: elas não serão exibidas novamente.'], 201);
    }
    if ($action === 'tenants' && $id) {
        $t = db()->prepare('SELECT * FROM tenants WHERE id=?'); $t->execute([$id]); $tenant = $t->fetch();
        if (!$tenant) fail('Loja não encontrada.', 404);
        if ($sub === 'rotate-keys' && method() === 'POST') { $keys = rotate_tenant_keys($id); audit('rotate_keys', 'tenant', $id, [], [], 'platform'); ok($keys); }
        if ($sub === 'reset-password' && method() === 'POST') {
            $d = request_json(); $email = strtolower(safe_string($d['email'] ?? '', 180));
            $u = db()->prepare('SELECT id FROM users WHERE tenant_id=? AND email=?'); $u->execute([$id, $email]); $uid = (int)$u->fetchColumn();
            if (!$uid) fail('Usuário não encontrado nesta loja.', 404);
            $pass = random_secret(10);
            db()->prepare('UPDATE users SET password_hash=?, active=1, updated_at=? WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), now_utc(), $uid]);
            audit('reset_password', 'user', $uid, [], ['tenant_id' => $id], 'platform');
            ok(['email' => $email, 'password' => $pass]);
        }
        if (method() === 'PUT' || method() === 'PATCH') {
            $d = request_json(); $set = []; $vals = [];
            if (isset($d['name']) && trim((string)$d['name']) !== '') { $set[] = 'name=?'; $vals[] = safe_string($d['name'], 180); }
            if (isset($d['status'])) { if (!in_array($d['status'], ['active', 'suspended'], true)) fail('Status inválido.', 422); $set[] = 'status=?'; $vals[] = $d['status']; }
            foreach (['plan' => 40, 'notes' => 2000, 'webhook_url' => 500] as $f => $max) if (array_key_exists($f, $d)) { $set[] = "$f=?"; $vals[] = safe_string($d[$f], $max); }
            $pdo = db(); $pdo->beginTransaction();
            try {
                if ($set) $pdo->prepare('UPDATE tenants SET ' . implode(',', $set) . ', updated_at=? WHERE id=?')->execute([...$vals, now_utc(), $id]);
                if (array_key_exists('domains', $d)) {
                    $domains = array_values(array_unique(array_filter(array_map('normalize_domain', is_array($d['domains']) ? $d['domains'] : preg_split('/[\s,;]+/', (string)$d['domains'])))));
                    foreach ($domains as $dom) { $o = tenant_find_by_domain($dom); if ($o && (int)$o['id'] !== $id) fail("O domínio $dom já pertence à loja {$o['name']}.", 422); }
                    $pdo->prepare('DELETE FROM tenant_domains WHERE tenant_id=?')->execute([$id]);
                    $ins = $pdo->prepare('INSERT INTO tenant_domains(tenant_id,domain,is_primary,created_at) VALUES(?,?,?,?)');
                    foreach ($domains as $i => $dom) $ins->execute([$id, $dom, $i === 0 ? 1 : 0, now_utc()]);
                }
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            audit('update', 'tenant', $id, ['status' => $tenant['status'], 'name' => $tenant['name']], $d, 'platform');
            platform_list_tenants($id);
        }
        if (method() === 'GET') platform_list_tenants($id);
    }
    fail('Rota da plataforma não encontrada.', 404);
}

function platform_list_tenants(?int $only = null): never {
    $pdo = db();
    $sql = "SELECT t.id,t.name,t.slug,t.status,t.plan,t.notes,t.webhook_url,t.created_at,
        (SELECT COUNT(*) FROM orders o WHERE o.tenant_id=t.id) orders_total,
        (SELECT COUNT(*) FROM orders o WHERE o.tenant_id=t.id AND o.created_at>=?) orders_30d,
        (SELECT COALESCE(SUM(total),0) FROM orders o WHERE o.tenant_id=t.id AND o.status<>'cancelled' AND o.created_at>=?) revenue_30d,
        (SELECT COUNT(*) FROM products p WHERE p.tenant_id=t.id AND p.active=1) products,
        (SELECT COUNT(*) FROM users u WHERE u.tenant_id=t.id AND u.active=1) users
        FROM tenants t" . ($only ? ' WHERE t.id=?' : '') . ' ORDER BY t.name';
    $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $s = $pdo->prepare($sql); $s->execute($only ? [$since, $since, $only] : [$since, $since]);
    $rows = $s->fetchAll();
    $d = $pdo->query('SELECT tenant_id, domain, is_primary FROM tenant_domains ORDER BY is_primary DESC, domain')->fetchAll();
    $u = $pdo->query('SELECT tenant_id, email FROM users WHERE tenant_id IS NOT NULL AND active=1 ORDER BY id')->fetchAll();
    foreach ($rows as &$r) {
        $r['domains'] = array_values(array_map(fn($x) => $x['domain'], array_filter($d, fn($x) => (int)$x['tenant_id'] === (int)$r['id'])));
        $r['admins'] = array_values(array_map(fn($x) => $x['email'], array_filter($u, fn($x) => (int)$x['tenant_id'] === (int)$r['id'])));
        $r['revenue_30d'] = money($r['revenue_30d']);
    }
    ok($only ? ($rows[0] ?? null) : $rows);
}
