<?php
declare(strict_types=1);
/**
 * Plataforma dos entregadores (/entregadores) + distribuição das entregas na Expedição.
 *
 * App do entregador (rotas driver/*, sem senha):
 *   POST driver/register  {name,cpf,phone,email}  1º acesso: confere com o cadastro do painel (CPF, celular ou e-mail)
 *                                                  e envia um código de 6 números para o e-mail cadastrado.
 *                                                  Sem cadastro: cria um pedido de cadastro que a loja habilita.
 *   POST driver/start     {phone}                  iniciar turno: envia o código para ficar online
 *   POST driver/verify    {phone,code}             valida o código → online (cookie próprio, um aparelho por vez)
 *   GET  driver/me | driver/deliveries             situação, entregas liberadas e resumo do dia
 *   POST driver/deliveries/{id}/accept|delivered   aceitar (mostra o endereço e começa o TMA) e finalizar
 *   POST driver/logout                             sair = offline (sempre exige novo código para voltar)
 *
 * Entregas: assigned (vinculada: aparece no app como "aguardando liberação") → released (liberada pela expedição, pode aceitar) → accepted (em rota, TMA correndo)
 *           → delivered. cancelled = removida do entregador. TMA = aceite → entrega.
 * Distribuição: manual (a expedição escolhe) ou fila automática (rodízio pela ordem de cadastro entre os online,
 * dando preferência a quem está livre). O turno segue o horário configurado em Entregadores.
 */

const DRIVER_COOKIE = 'PC_ENTREGADOR';
const DRIVER_CONFIG_DEFAULTS = [
    'driver_dispatch_mode' => 'manual', 'driver_auto_release' => '0',
    'driver_shift_enabled' => '0', 'driver_shift_days' => '0,1,2,3,4,5,6', 'driver_shift_start' => '18:00', 'driver_shift_end' => '23:30', 'driver_login_early_min' => '30',
    'driver_fee_mode' => 'delivery_fee', 'driver_fee_fixed' => '0',
];
const DRIVER_WEEKDAYS = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];
const DRIVER_PAY_ON_DELIVERY = ['cash' => 'Dinheiro', 'card' => 'Cartão (maquininha)', 'pix' => 'Pix na entrega'];

/* ---------- Banco: colunas e tabela novas (criadas sozinhas na 1ª chamada, também em produção) ---------- */

function drivers_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    try { $pdo->query('SELECT session_token FROM drivers LIMIT 0'); $pdo->query('SELECT accepted_at FROM deliveries LIMIT 0'); $pdo->query('SELECT id FROM driver_codes LIMIT 0'); return; }
    catch (Throwable $e) { /* migra abaixo */ }
    $sqlite = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite';
    $alters = [
        'drivers' => ['email VARCHAR(180) NULL', 'cpf VARCHAR(14) NULL', 'online INTEGER NOT NULL DEFAULT 0', 'online_at DATETIME NULL', 'last_seen_at DATETIME NULL', 'session_token VARCHAR(64) NULL'],
        'deliveries' => ['released_at DATETIME NULL', 'accepted_at DATETIME NULL', 'driver_fee DECIMAL(10,2) NULL', 'dispatch_mode VARCHAR(10) NULL'],
    ];
    foreach ($alters as $table => $columns) {
        foreach ($columns as $definition) {
            try { $pdo->exec("ALTER TABLE $table ADD COLUMN $definition"); }
            catch (Throwable $e) { if (!preg_match('/duplicate|exists/i', $e->getMessage())) throw $e; }
        }
    }
    $pdo->exec($sqlite
        ? 'CREATE TABLE IF NOT EXISTS driver_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, driver_id INTEGER NOT NULL, purpose TEXT NOT NULL, code_hash TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, expires_at TEXT NOT NULL, used_at TEXT, ip_address TEXT, created_at TEXT NOT NULL)'
        : 'CREATE TABLE IF NOT EXISTS driver_codes (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, driver_id BIGINT UNSIGNED NOT NULL, purpose VARCHAR(20) NOT NULL, code_hash VARCHAR(64) NOT NULL, attempts INT NOT NULL DEFAULT 0, expires_at DATETIME NOT NULL, used_at DATETIME NULL, ip_address VARCHAR(45), created_at DATETIME NOT NULL, INDEX(tenant_id, driver_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    log_debug('drivers', 'Tabelas de entregadores atualizadas');
}

/* ---------- Utilidades ---------- */

function only_digits(mixed $v): string { return preg_replace('/\D/', '', (string)$v) ?? ''; }
/** Celular comparável: só números, sem o 55 do Brasil. */
function phone_key(mixed $v): string { $d = only_digits($v); if (strlen($d) >= 12 && str_starts_with($d, '55')) $d = substr($d, 2); return $d; }
function cpf_valid(string $cpf): bool {
    $c = only_digits($cpf);
    if (strlen($c) !== 11 || preg_match('/^(\d)\1{10}$/', $c)) return false;
    for ($t = 9; $t < 11; $t++) {
        $sum = 0;
        for ($i = 0; $i < $t; $i++) $sum += (int)$c[$i] * ($t + 1 - $i);
        if ((int)$c[$t] !== ((10 * $sum) % 11) % 10) return false;
    }
    return true;
}
function cpf_format(string $cpf): string { $c = only_digits($cpf); return strlen($c) === 11 ? substr($c, 0, 3) . '.' . substr($c, 3, 3) . '.' . substr($c, 6, 3) . '-' . substr($c, 9) : $c; }
function mask_email(string $email): string {
    [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return substr($user, 0, min(2, strlen($user))) . str_repeat('•', max(3, strlen($user) - 2)) . '@' . $domain;
}
function utc_to_ts(?string $v): ?int { return $v ? (strtotime($v . ' UTC') ?: null) : null; }
/** Início do dia local (fuso da loja) em UTC, para resumos "de hoje". */
function local_day_start_utc(): string { return gmdate('Y-m-d H:i:s', (new DateTimeImmutable('today'))->getTimestamp()); }

function driver_config(): array {
    $out = DRIVER_CONFIG_DEFAULTS;
    $s = db()->prepare("SELECT setting_key, setting_value FROM settings WHERE tenant_id=? AND setting_key LIKE 'driver%'");
    $s->execute([tid()]);
    foreach ($s->fetchAll() as $row) if (array_key_exists($row['setting_key'], $out)) $out[$row['setting_key']] = (string)$row['setting_value'];
    return $out;
}

/**
 * Situação do turno agora. login_allowed: pode ficar online (inclui a antecedência configurada).
 * Sem horário configurado o turno fica sempre liberado.
 */
function driver_shift(?int $ts = null): array {
    $c = driver_config();
    if ($c['driver_shift_enabled'] !== '1') return ['enabled' => false, 'login_allowed' => true, 'in_shift' => true, 'label' => 'Turno livre (sem horário definido)', 'ends_at' => null];
    $now = (new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $days = array_map('intval', array_filter(explode(',', $c['driver_shift_days']), fn($d) => $d !== ''));
    [$sh, $sm] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', $c['driver_shift_start']) ? $c['driver_shift_start'] : '18:00'));
    [$eh, $em] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', $c['driver_shift_end']) ? $c['driver_shift_end'] : '23:30'));
    $early = max(0, min(240, (int)$c['driver_login_early_min']));
    $window = function (DateTimeImmutable $day) use ($sh, $sm, $eh, $em): array {
        $start = $day->setTime($sh, $sm); $end = $day->setTime($eh, $em);
        if ($end <= $start) $end = $end->modify('+1 day'); // turno que passa da meia-noite
        return [$start, $end];
    };
    $hours = sprintf('%02d:%02d às %02d:%02d', $sh, $sm, $eh, $em);
    foreach ([-1, 0] as $offset) {
        $day = $now->setTime(0, 0)->modify("$offset day");
        if (!in_array((int)$day->format('w'), $days, true)) continue;
        [$start, $end] = $window($day);
        if ($now >= $start->modify("-$early minutes") && $now < $end) {
            return ['enabled' => true, 'login_allowed' => true, 'in_shift' => $now >= $start, 'label' => "Turno de hoje: $hours", 'starts_at' => $start->format(DATE_ATOM), 'ends_at' => $end->format(DATE_ATOM)];
        }
    }
    for ($offset = 0; $offset <= 7; $offset++) {
        $day = $now->setTime(0, 0)->modify("+$offset day");
        if (!in_array((int)$day->format('w'), $days, true)) continue;
        [$start] = $window($day);
        $open = $start->modify("-$early minutes");
        if ($open > $now) {
            $when = $offset === 0 ? 'hoje' : ($offset === 1 ? 'amanhã' : DRIVER_WEEKDAYS[(int)$day->format('w')]);
            return ['enabled' => true, 'login_allowed' => false, 'in_shift' => false, 'label' => "Fora do horário. Próximo turno: $when, $hours (entrada a partir de " . $open->format('H:i') . ')', 'next_login_at' => $open->format(DATE_ATOM), 'ends_at' => null];
        }
    }
    return ['enabled' => true, 'login_allowed' => false, 'in_shift' => false, 'label' => 'Nenhum dia de turno configurado.', 'ends_at' => null];
}

function driver_rows(): array { $s = db()->prepare('SELECT * FROM drivers WHERE tenant_id=? ORDER BY id'); $s->execute([tid()]); return $s->fetchAll(); }

/** Cadastros que batem com CPF, celular ou e-mail (comparação normalizada). */
function driver_matches(string $cpf = '', string $phone = '', string $email = ''): array {
    $cpf = only_digits($cpf); $phone = phone_key($phone); $email = strtolower(trim($email));
    return array_values(array_filter(driver_rows(), fn($d) =>
        ($cpf !== '' && only_digits($d['cpf'] ?? '') === $cpf) || ($phone !== '' && phone_key($d['phone'] ?? '') === $phone) || ($email !== '' && strtolower((string)($d['email'] ?? '')) === $email)));
}

function driver_blocked_message(array $d): string {
    return ($d['status'] ?? '') === 'pending' ? 'Seu cadastro foi recebido e está aguardando a loja habilitar. Assim que liberar, toque em Iniciar turno.' : 'Seu cadastro está desativado. Fale com a loja.';
}

function driver_send_code(array $driver, string $purpose): array {
    $email = strtolower((string)$driver['email']);
    $s = db()->prepare('SELECT created_at FROM driver_codes WHERE tenant_id=? AND driver_id=? ORDER BY id DESC LIMIT 1');
    $s->execute([tid(), $driver['id']]);
    $last = utc_to_ts($s->fetchColumn() ?: null);
    if ($last && time() - $last < 45) fail('Já enviamos um código agora há pouco. Confira seu e-mail (e o spam) ou aguarde um minuto para pedir outro.', 429, ['retry_after' => 45 - (time() - $last)]);
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    db()->prepare('UPDATE driver_codes SET used_at=? WHERE tenant_id=? AND driver_id=? AND used_at IS NULL')->execute([now_utc(), tid(), $driver['id']]);
    db()->prepare('INSERT INTO driver_codes(tenant_id,driver_id,purpose,code_hash,attempts,expires_at,ip_address,created_at) VALUES(?,?,?,?,0,?,?,?)')
        ->execute([tid(), $driver['id'], $purpose, hash('sha256', $driver['id'] . '|' . $code), gmdate('Y-m-d H:i:s', time() + 600), client_ip(), now_utc()]);
    $store = (string)current_tenant()['name'];
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $first = explode(' ', trim((string)$driver['name']))[0];
    $html = '<div style="font-family:Arial,sans-serif;max-width:420px;margin:auto;color:#222"><p>Olá, ' . $e($first) . '!</p><p>Seu código para entrar na plataforma de entregadores da <b>' . $e($store) . '</b> é:</p>'
        . '<p style="font-size:34px;letter-spacing:8px;font-weight:bold;text-align:center;background:#f5f1ea;border-radius:12px;padding:14px">' . $code . '</p>'
        . '<p>O código vale por 10 minutos. Se não foi você, ignore este e-mail.</p></div>';
    if (!send_mail($email, "$code é seu código de entregador · $store", $html, "Seu código de entregador da $store: $code (vale 10 minutos).")) fail('Não conseguimos enviar o e-mail agora. Tente de novo em instantes ou avise a loja.', 502);
    audit('code_sent', 'driver', (int)$driver['id'], [], ['purpose' => $purpose], 'driver_app');
    return ['step' => 'code', 'email' => mask_email($email), 'phone' => phone_key($driver['phone']), 'expires_in' => 600];
}

/* ---------- Sessão do entregador (cookie próprio; vale até sair ou o turno acabar) ---------- */

function driver_set_cookie(string $token, int $ttl): void {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (!headers_sent()) setcookie(DRIVER_COOKIE, $token, ['expires' => $ttl > 0 ? time() + $ttl : time() - 3600, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
}

function driver_go_offline(array $driver, string $reason): void {
    $pdo = db();
    // Entregas liberadas e ainda não aceitas voltam para a expedição redistribuir.
    $back = $pdo->prepare("UPDATE deliveries SET status='cancelled', route_notes=?, updated_at=? WHERE tenant_id=? AND driver_id=? AND status IN ('assigned','released')");
    $back->execute(['Devolvida: entregador ficou offline (' . $reason . ')', now_utc(), tid(), $driver['id']]);
    $pdo->prepare('UPDATE drivers SET online=0, session_token=NULL, updated_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), $driver['id'], tid()]);
    audit('offline', 'driver', (int)$driver['id'], [], ['reason' => $reason, 'returned' => $back->rowCount()], 'driver_app');
}

function driver_active_count(int $driverId, array $statuses = ['accepted']): int {
    $marks = implode(',', array_fill(0, count($statuses), '?'));
    $s = db()->prepare("SELECT COUNT(*) FROM deliveries WHERE tenant_id=? AND driver_id=? AND status IN ($marks)");
    $s->execute([tid(), $driverId, ...$statuses]);
    return (int)$s->fetchColumn();
}

/** Entregador logado. Fecha o turno sozinho quando o horário acaba (se não houver entrega em rota). */
function driver_current(bool $required = true): ?array {
    $token = (string)($_COOKIE[DRIVER_COOKIE] ?? '');
    $driver = null;
    if ($token !== '' && strlen($token) <= 100) {
        $s = db()->prepare('SELECT * FROM drivers WHERE tenant_id=? AND session_token=? AND online=1 AND active=1 LIMIT 1');
        $s->execute([tid(), hash('sha256', $token)]);
        $driver = $s->fetch() ?: null;
    }
    if ($driver) {
        $shift = driver_shift();
        if (!$shift['login_allowed'] && !driver_active_count((int)$driver['id'])) {
            driver_go_offline($driver, 'fim do turno');
            driver_set_cookie('', 0);
            if ($required) fail('Seu turno terminou. ' . $shift['label'], 401, ['reason' => 'shift_ended']);
            return null;
        }
        db()->prepare('UPDATE drivers SET last_seen_at=? WHERE id=? AND tenant_id=?')->execute([now_utc(), $driver['id'], tid()]);
    } elseif ($token !== '') {
        driver_set_cookie('', 0);
    }
    if (!$driver && $required) fail('Você está offline. Toque em Iniciar turno para entrar.', 401, ['reason' => 'offline']);
    return $driver;
}

/* ---------- Rotas do app ---------- */

function driver_app_routes(array $segments): never {
    drivers_schema();
    header('Cache-Control: no-store');
    $action = $segments[1] ?? '';
    rate_limit('driver:' . tid() . ':' . client_ip(), 90);
    // Proteção contra envio por outros sites: o app sempre manda este cabeçalho (exige CORS do próprio domínio).
    if (method() !== 'GET' && ($_SERVER['HTTP_X_DRIVER_APP'] ?? '') !== '1') fail('Requisição inválida.', 400);
    $d = method() === 'POST' ? request_json() : [];

    if ($action === 'me' && method() === 'GET') {
        $driver = driver_current(false);
        ok(driver_state_payload($driver));
    }
    if ($action === 'register' && method() === 'POST') {
        $name = safe_string($d['name'] ?? '', 120); $cpf = only_digits($d['cpf'] ?? ''); $phone = phone_key($d['phone'] ?? ''); $email = strtolower(safe_string($d['email'] ?? '', 180));
        if (strlen($name) < 3) fail('Informe seu nome completo.', 422, ['field' => 'name']);
        if (!cpf_valid($cpf)) fail('CPF inválido. Confira os números.', 422, ['field' => 'cpf']);
        if (strlen($phone) < 10 || strlen($phone) > 11) fail('Informe o celular com DDD.', 422, ['field' => 'phone']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('E-mail inválido.', 422, ['field' => 'email']);
        rate_limit('driver-code:' . tid() . ':' . client_ip(), 20);
        $matches = driver_matches($cpf, $phone, $email);
        if (count($matches) > 1) fail('Esses dados aparecem em mais de um cadastro. Fale com a loja para corrigir.', 409);
        if (!$matches) {
            db()->prepare("INSERT INTO drivers(tenant_id,name,phone,status,document,cpf,email,notes,active,online,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,0,0,?,?)")
                ->execute([tid(), $name, $phone, 'pending', cpf_format($cpf), cpf_format($cpf), $email, 'Cadastro feito pelo app do entregador', now_utc(), now_utc()]);
            audit('self_register', 'driver', (int)db()->lastInsertId(), [], ['name' => $name], 'driver_app');
            ok(['step' => 'pending', 'message' => 'Cadastro enviado! A loja precisa habilitar seu acesso. Depois disso, toque em Iniciar turno.']);
        }
        $driver = $matches[0];
        if (!(int)$driver['active']) ok(['step' => 'pending', 'message' => driver_blocked_message($driver)]);
        if (!filter_var((string)($driver['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            // Cadastro do painel sem e-mail: só aceita o e-mail digitado se CPF e celular conferem juntos.
            if (only_digits($driver['cpf'] ?? '') !== $cpf || phone_key($driver['phone'] ?? '') !== $phone) fail('Seu cadastro na loja está sem e-mail. Peça para a loja incluir seu e-mail em Entregadores.', 422);
            db()->prepare('UPDATE drivers SET email=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([$email, now_utc(), $driver['id'], tid()]);
            $driver['email'] = $email;
        }
        $shift = driver_shift(); if (!$shift['login_allowed']) fail($shift['label'], 423, ['reason' => 'out_of_shift']);
        ok(driver_send_code($driver, 'register'));
    }
    if ($action === 'start' && method() === 'POST') {
        $phone = phone_key($d['phone'] ?? '');
        if (strlen($phone) < 10 || strlen($phone) > 11) fail('Informe o celular com DDD.', 422, ['field' => 'phone']);
        $shift = driver_shift(); if (!$shift['login_allowed']) fail($shift['label'], 423, ['reason' => 'out_of_shift']);
        rate_limit('driver-code:' . tid() . ':' . client_ip(), 20);
        $matches = driver_matches('', $phone, '');
        if (!$matches) fail('Não encontramos esse celular. Se é seu primeiro acesso, toque em Novo cadastro.', 404, ['field' => 'phone']);
        $active = array_values(array_filter($matches, fn($m) => (int)$m['active']));
        if (!$active) fail(driver_blocked_message($matches[0]), 403);
        $driver = $active[0];
        if (!filter_var((string)($driver['email'] ?? ''), FILTER_VALIDATE_EMAIL)) fail('Seu cadastro está sem e-mail. Toque em Novo cadastro e informe seus dados.', 422);
        ok(driver_send_code($driver, 'start'));
    }
    if ($action === 'verify' && method() === 'POST') {
        $phone = phone_key($d['phone'] ?? ''); $code = only_digits($d['code'] ?? '');
        if (strlen($code) !== 6) fail('Digite os 6 números do código.', 422, ['field' => 'code']);
        rate_limit('driver-verify:' . tid() . ':' . client_ip(), 12);
        $driver = array_values(array_filter(driver_matches('', $phone, ''), fn($m) => (int)$m['active']))[0] ?? null;
        if (!$driver) fail('Código inválido ou expirado.', 422, ['field' => 'code']);
        $s = db()->prepare('SELECT * FROM driver_codes WHERE tenant_id=? AND driver_id=? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
        $s->execute([tid(), $driver['id']]); $row = $s->fetch();
        if (!$row || (utc_to_ts($row['expires_at']) ?? 0) < time()) fail('Código expirado. Peça um novo.', 422, ['field' => 'code']);
        if ((int)$row['attempts'] >= 5) fail('Muitas tentativas. Peça um novo código.', 429, ['field' => 'code']);
        if (!hash_equals((string)$row['code_hash'], hash('sha256', $driver['id'] . '|' . $code))) {
            db()->prepare('UPDATE driver_codes SET attempts=attempts+1 WHERE id=?')->execute([$row['id']]);
            fail('Código incorreto. Confira o e-mail e tente de novo.', 422, ['field' => 'code', 'attempts_left' => max(0, 4 - (int)$row['attempts'])]);
        }
        $shift = driver_shift(); if (!$shift['login_allowed']) fail($shift['label'], 423, ['reason' => 'out_of_shift']);
        db()->prepare('UPDATE driver_codes SET used_at=? WHERE id=?')->execute([now_utc(), $row['id']]);
        $token = random_secret(32);
        db()->prepare("UPDATE drivers SET online=1, online_at=?, last_seen_at=?, session_token=?, status='available', updated_at=? WHERE id=? AND tenant_id=?")
            ->execute([now_utc(), now_utc(), hash('sha256', $token), now_utc(), $driver['id'], tid()]);
        driver_set_cookie($token, 20 * 3600);
        $_COOKIE[DRIVER_COOKIE] = $token;
        audit('online', 'driver', (int)$driver['id'], [], ['purpose' => $row['purpose']], 'driver_app');
        dispatch_auto_fill();
        ok(driver_state_payload(driver_current(true)));
    }
    if ($action === 'logout' && method() === 'POST') {
        $driver = driver_current(false);
        if ($driver) {
            if (driver_active_count((int)$driver['id'])) fail('Você tem uma entrega em rota. Confirme a entrega antes de sair.', 409);
            driver_go_offline($driver, 'saiu pelo app');
        }
        driver_set_cookie('', 0);
        ok(['online' => false]);
    }
    if ($action === 'deliveries') {
        $driver = driver_current(true);
        $id = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : 0;
        $op = $segments[3] ?? '';
        if (method() === 'GET' && !$id) { dispatch_auto_fill(); ok(driver_state_payload($driver)); }
        if ($id && method() === 'POST' && in_array($op, ['accept', 'delivered'], true)) {
            $s = db()->prepare('SELECT * FROM deliveries WHERE id=? AND tenant_id=? AND driver_id=?'); $s->execute([$id, tid(), $driver['id']]); $row = $s->fetch();
            if (!$row) fail('Entrega não encontrada.', 404);
            if ($op === 'accept') {
                if ($row['status'] === 'accepted') ok(driver_state_payload($driver));
                if ($row['status'] !== 'released') fail('Esta entrega não está mais liberada para você.', 409);
                db()->prepare("UPDATE deliveries SET status='accepted', accepted_at=?, picked_up_at=?, updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), now_utc(), now_utc(), $id, tid()]);
                order_set_status((int)$row['order_id'], 'out_for_delivery', 'driver_app');
                audit('accept', 'delivery', $id, [], ['order_id' => (int)$row['order_id']], 'driver_app');
            } else {
                if ($row['status'] !== 'accepted') fail('Aceite a entrega antes de finalizar.', 409);
                db()->prepare("UPDATE deliveries SET status='delivered', delivered_at=?, updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), now_utc(), $id, tid()]);
                order_set_status((int)$row['order_id'], 'delivered', 'driver_app');
                audit('delivered', 'delivery', $id, [], ['order_id' => (int)$row['order_id']], 'driver_app');
            }
            ok(driver_state_payload($driver));
        }
    }
    fail('Rota do entregador não encontrada.', 404);
}

/** Tudo que a tela do app precisa: loja, turno, entregador, entregas liberadas e resumo do dia. */
function driver_state_payload(?array $driver): array {
    $t = current_tenant();
    $base = ['store' => ['name' => $t['name'], 'logo_url' => tenant_setting('logo_url', '') ?: 'assets/images/loja-padrao.svg'], 'shift' => driver_shift(), 'server_time' => gmdate(DATE_ATOM), 'driver' => null];
    if (!$driver) return $base;
    $s = db()->prepare("SELECT de.*, o.status order_status, o.total, o.delivery_fee, o.payment_method, o.payment_status, o.delivery_address, o.notes order_notes, c.name customer_name, c.phone customer_phone
        FROM deliveries de JOIN orders o ON o.id=de.order_id AND o.tenant_id=de.tenant_id LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id
        WHERE de.tenant_id=? AND de.driver_id=? AND de.status IN ('assigned','released','accepted') ORDER BY de.id");
    $s->execute([tid(), $driver['id']]);
    $origin = driver_store_origin();
    $deliveries = array_map(fn($r) => driver_delivery_view($r, $origin), $s->fetchAll());
    // Rota sugerida: da entrega mais perto da loja para a mais longe (sem distância conhecida vai para o fim).
    usort($deliveries, fn($a, $b) => [$a['distance_km'] === null, $a['distance_km'] ?? 0, $a['order_id']] <=> [$b['distance_km'] === null, $b['distance_km'] ?? 0, $b['order_id']]);
    foreach ($deliveries as $i => &$dv) $dv['suggested'] = $i + 1;
    unset($dv);
    $route = driver_route_link($origin, array_values(array_filter($deliveries, fn($d) => $d['status'] === 'accepted')));
    $sum = db()->prepare("SELECT accepted_at, delivered_at, driver_fee FROM deliveries WHERE tenant_id=? AND driver_id=? AND status='delivered' AND delivered_at>=?");
    $sum->execute([tid(), $driver['id'], local_day_start_utc()]);
    $done = $sum->fetchAll();
    $tmas = array_values(array_filter(array_map(fn($r) => utc_to_ts($r['accepted_at']) && utc_to_ts($r['delivered_at']) ? utc_to_ts($r['delivered_at']) - utc_to_ts($r['accepted_at']) : null, $done), fn($v) => $v !== null));
    return array_merge($base, ['driver' => ['id' => (int)$driver['id'], 'name' => $driver['name'], 'online' => true, 'online_at' => $driver['online_at'] ? gmdate(DATE_ATOM, utc_to_ts($driver['online_at'])) : null],
        'deliveries' => $deliveries, 'origin' => $origin ? ['label' => $origin['label'], 'source' => $origin['source']] : null, 'route_url' => $route,
        'today' => ['count' => count($done), 'fees' => money(array_sum(array_map(fn($r) => (float)$r['driver_fee'], $done))), 'avg_tma_sec' => $tmas ? (int)round(array_sum($tmas) / count($tmas)) : null]]);
}

/**
 * Ponto de saída das entregas = endereço principal da loja.
 * 1º o ponto de saída da Taxa de entrega (coordenadas da sede); senão o endereço das Configurações da loja,
 * localizado uma vez e guardado (refaz só se o endereço mudar).
 */
function driver_store_origin(): ?array {
    static $cache = null;
    if ($cache !== null) return $cache ?: null;
    $address = trim((string)tenant_setting('address', ''));
    $lat = tenant_setting('delivery_origin_lat'); $lng = tenant_setting('delivery_origin_lng');
    if (valid_coords($lat, $lng)) return $cache = ['lat' => (float)$lat, 'lng' => (float)$lng, 'label' => trim((string)tenant_setting('delivery_origin_label', '')) ?: ($address ?: 'Loja'), 'source' => 'taxa_de_entrega'];
    if ($address === '') { $cache = []; return null; }
    $saved = json_decode((string)tenant_setting('driver_origin_cache', ''), true) ?: [];
    if (($saved['address'] ?? '') === $address && valid_coords($saved['lat'] ?? null, $saved['lng'] ?? null)) return $cache = ['lat' => (float)$saved['lat'], 'lng' => (float)$saved['lng'], 'label' => $address, 'source' => 'endereco_da_loja'];
    $city = trim((string)tenant_setting('city', ''));
    // Se não achou, espera 1 hora antes de tentar de novo (o app consulta a cada 15 s).
    if (($saved['address'] ?? '') === $address && ($saved['failed_at'] ?? 0) > time() - 3600) { $cache = []; return null; }
    $geo = geocode_text($address . ($city !== '' && stripos($address, explode(' - ', $city)[0]) === false ? ', ' . $city : ''));
    if (!$geo) { settings_put('driver_origin_cache', json_encode(['address' => $address, 'failed_at' => time()])); $cache = []; return null; }
    settings_put('driver_origin_cache', json_encode(['address' => $address, 'lat' => $geo['lat'], 'lng' => $geo['lng']]));
    return $cache = ['lat' => $geo['lat'], 'lng' => $geo['lng'], 'label' => $address, 'source' => 'endereco_da_loja'];
}

/** Coordenadas guardadas no pedido (calculadas no checkout ou na hora de vincular). */
function delivery_coords(array $a): ?array {
    $e = $a['entrega'] ?? [];
    return valid_coords($e['lat'] ?? null, $e['lng'] ?? null) ? ['lat' => (float)$e['lat'], 'lng' => (float)$e['lng']] : null;
}

/** Localiza o endereço do pedido uma vez (ao vincular) e grava no pedido, para a rota sugerida não depender de serviço externo. */
function dispatch_ensure_coords(int $orderId): void {
    try {
        $s = db()->prepare('SELECT delivery_address FROM orders WHERE id=? AND tenant_id=?'); $s->execute([$orderId, tid()]);
        $a = json_decode((string)$s->fetchColumn(), true) ?: [];
        if (delivery_coords($a) || empty($a['street'])) return;
        $a['city'] = $a['city'] ?? (explode(' - ', (string)tenant_setting('city', 'Belo Horizonte - MG'))[0] ?: 'Belo Horizonte');
        $geo = geocode_address($a);
        if (!$geo) return;
        $a['entrega'] = array_merge($a['entrega'] ?? [], ['lat' => $geo['lat'], 'lng' => $geo['lng'], 'precisao' => $geo['precision']]);
        db()->prepare('UPDATE orders SET delivery_address=? WHERE id=? AND tenant_id=?')->execute([json_encode($a, JSON_UNESCAPED_UNICODE), $orderId, tid()]);
    } catch (Throwable $e) { log_debug('dispatch', 'Falha ao localizar endereço', ['order_id' => $orderId, 'error' => $e->getMessage()]); }
}

/** Link do Google Maps com todas as entregas aceitas, na ordem sugerida, saindo da loja. */
function driver_route_link(?array $origin, array $accepted): ?string {
    $stops = array_values(array_filter(array_map(fn($d) => $d['address']['full'] ?? null, $accepted)));
    if (!$stops) return null;
    $q = ['api' => '1', 'travelmode' => 'driving', 'destination' => array_pop($stops)];
    if ($origin) $q['origin'] = $origin['lat'] . ',' . $origin['lng'];
    if ($stops) $q['waypoints'] = implode('|', $stops);
    return 'https://www.google.com/maps/dir/?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

function driver_delivery_view(array $r, ?array $origin = null): array {
    $a = json_decode((string)$r['delivery_address'], true) ?: [];
    $coords = delivery_coords($a);
    // Distância da loja: km da rota calculada no checkout (mesma origem); senão linha reta × 1,3.
    $dist = isset($a['entrega']['km']) && is_numeric($a['entrega']['km']) ? (float)$a['entrega']['km'] : ($origin && $coords ? round(haversine_km($origin['lat'], $origin['lng'], $coords['lat'], $coords['lng']) * 1.3, 1) : null);
    $accepted = $r['status'] === 'accepted';
    $collect = null;
    if ($r['payment_status'] !== 'paid' && isset(DRIVER_PAY_ON_DELIVERY[$r['payment_method']])) {
        $collect = ['amount' => money($r['total']), 'method' => DRIVER_PAY_ON_DELIVERY[$r['payment_method']], 'change_for' => isset($a['change_for']) && $a['change_for'] ? money($a['change_for']) : null];
    }
    $view = ['id' => (int)$r['id'], 'order_id' => (int)$r['order_id'], 'status' => $r['status'], 'customer_name' => (string)($r['customer_name'] ?: 'Cliente'),
        'driver_fee' => money($r['driver_fee'] ?? $r['delivery_fee']), 'collect' => $collect, 'paid_online' => $r['payment_status'] === 'paid',
        'km' => $dist, 'distance_km' => $dist, 'neighborhood' => (string)($a['neighborhood'] ?? ''),
        'released_at' => $r['released_at'] ? gmdate(DATE_ATOM, utc_to_ts($r['released_at'])) : null, 'accepted_at' => $r['accepted_at'] ? gmdate(DATE_ATOM, utc_to_ts($r['accepted_at'])) : null, 'address' => null];
    if ($accepted) {
        // Endereço, telefone e rotas só depois de aceitar.
        $line = trim(($a['street'] ?? '') . ', ' . ($a['number'] ?? ''), ' ,');
        $full = implode(' - ', array_filter([$line, $a['neighborhood'] ?? '', trim(($a['city'] ?? '') . ($a['state'] ?? '' ? '/' . $a['state'] : ''), '/')]));
        if (!empty($a['cep'])) $full .= ', ' . $a['cep'];
        $precise = ($a['entrega']['precisao'] ?? '') === 'endereco' && isset($a['entrega']['lat'], $a['entrega']['lng']);
        $q = rawurlencode($full);
        $view['address'] = ['line' => $line, 'complement' => $a['complement'] ?? '', 'neighborhood' => $a['neighborhood'] ?? '', 'reference' => $a['reference'] ?? '', 'cep' => $a['cep'] ?? '', 'full' => $full,
            'google_maps' => 'https://www.google.com/maps/dir/?api=1&travelmode=driving&destination=' . $q,
            'waze' => $precise ? 'https://waze.com/ul?ll=' . $a['entrega']['lat'] . ',' . $a['entrega']['lng'] . '&navigate=yes' : 'https://waze.com/ul?q=' . $q . '&navigate=yes'];
        $view['customer_phone'] = only_digits($r['customer_phone'] ?? '');
        $obs = array_values(array_filter(array_map('trim', explode('|', (string)$r['order_notes'])), fn($n) => str_starts_with($n, 'Obs.:')));
        $view['notes'] = $obs ? substr($obs[0], 5) : '';
    }
    return $view;
}

/* ---------- Status do pedido (usado pelo app e pela expedição) ---------- */

function order_set_status(int $id, string $status, string $origin = 'api'): void {
    $s = db()->prepare('SELECT status FROM orders WHERE id=? AND tenant_id=?'); $s->execute([$id, tid()]);
    $before = $s->fetchColumn();
    if ($before === false || $before === $status || in_array($before, ['delivered', 'cancelled'], true)) return;
    $cols = ['delivered' => 'delivered_at', 'out_for_delivery' => 'out_for_delivery_at', 'ready' => 'ready_at', 'cancelled' => 'cancelled_at'];
    $set = 'status=?, updated_at=?' . (isset($cols[$status]) ? ', ' . $cols[$status] . '=?' : '');
    $params = [$status, now_utc()]; if (isset($cols[$status])) $params[] = now_utc();
    db()->prepare("UPDATE orders SET $set WHERE id=? AND tenant_id=?")->execute([...$params, $id, tid()]);
    audit('status_change', 'order', $id, ['status' => $before], ['status' => $status], $origin);
    if (function_exists('enqueue_webhook')) enqueue_webhook('order.' . str_replace('_', '-', $status), ['order_id' => $id, 'status' => $status]);
}

/* ---------- Distribuição (expedição) ---------- */

function dispatch_is_pickup(array $order): bool { return ((json_decode((string)($order['delivery_address'] ?? ''), true) ?: [])['fulfillment'] ?? 'delivery') === 'pickup'; }

function dispatch_active_row(int $orderId): ?array {
    $s = db()->prepare("SELECT * FROM deliveries WHERE tenant_id=? AND order_id=? AND status IN ('pending','assigned','released','accepted') ORDER BY id DESC LIMIT 1");
    $s->execute([tid(), $orderId]);
    return $s->fetch() ?: null;
}

/** Próximo da fila: rodízio pela ordem de cadastro entre os online, preferindo quem não tem entrega aberta. */
function dispatch_next_driver(): ?array {
    $s = db()->prepare("SELECT d.*, (SELECT COUNT(*) FROM deliveries de WHERE de.tenant_id=d.tenant_id AND de.driver_id=d.id AND de.status IN ('assigned','released','accepted')) busy FROM drivers d WHERE d.tenant_id=? AND d.active=1 AND d.online=1 ORDER BY d.id");
    $s->execute([tid()]);
    $online = $s->fetchAll();
    if (!$online) return null;
    $free = array_values(array_filter($online, fn($d) => !(int)$d['busy']));
    $pool = $free ?: $online;
    $last = (int)tenant_setting('driver_queue_last', '0');
    $next = null;
    foreach ($pool as $d) if ((int)$d['id'] > $last) { $next = $d; break; }
    $next ??= $pool[0];
    settings_put('driver_queue_last', (string)$next['id']);
    return $next;
}

function dispatch_fee_for(array $order): float {
    $c = driver_config();
    return $c['driver_fee_mode'] === 'fixed' ? money(str_replace(',', '.', $c['driver_fee_fixed'])) : money($order['delivery_fee']);
}

/** Vincula (ou troca) o entregador do pedido. Libera junto quando a loja configurou liberação automática e o pedido está pronto. */
function dispatch_assign(array $order, array $driver, string $mode): array {
    $row = dispatch_active_row((int)$order['id']);
    if ($row && $row['status'] === 'accepted') fail('Este pedido já está em rota com o entregador.', 409);
    $fee = dispatch_fee_for($order);
    if ($row) {
        db()->prepare("UPDATE deliveries SET driver_id=?, status='assigned', assigned_at=?, released_at=NULL, driver_fee=?, dispatch_mode=?, updated_at=? WHERE id=? AND tenant_id=?")
            ->execute([$driver['id'], now_utc(), $fee, $mode, now_utc(), $row['id'], tid()]);
        $deliveryId = (int)$row['id'];
    } else {
        db()->prepare("INSERT INTO deliveries(tenant_id,order_id,driver_id,status,assigned_at,driver_fee,dispatch_mode,created_at,updated_at) VALUES(?,?,?,'assigned',?,?,?,?,?)")
            ->execute([tid(), $order['id'], $driver['id'], now_utc(), $fee, $mode, now_utc(), now_utc()]);
        $deliveryId = (int)db()->lastInsertId();
    }
    audit('assign', 'delivery', $deliveryId, [], ['order_id' => (int)$order['id'], 'driver_id' => (int)$driver['id'], 'mode' => $mode], $mode === 'auto' ? 'dispatch_auto' : 'panel');
    dispatch_ensure_coords((int)$order['id']);
    if (driver_config()['driver_auto_release'] === '1' && $order['status'] === 'ready') dispatch_release($deliveryId);
    return ['delivery_id' => $deliveryId];
}

function dispatch_release(int $deliveryId): void {
    db()->prepare("UPDATE deliveries SET status='released', released_at=?, updated_at=? WHERE id=? AND tenant_id=? AND status='assigned' AND driver_id IS NOT NULL")->execute([now_utc(), now_utc(), $deliveryId, tid()]);
}

/** Fila automática: distribui pedidos prontos sem entregador e libera os vinculados (se configurado). */
function dispatch_auto_fill(): void {
    $c = driver_config();
    if ($c['driver_dispatch_mode'] !== 'auto' && $c['driver_auto_release'] !== '1') return;
    $s = db()->prepare("SELECT o.* FROM orders o WHERE o.tenant_id=? AND o.status='ready' AND NOT EXISTS (SELECT 1 FROM deliveries de WHERE de.tenant_id=o.tenant_id AND de.order_id=o.id AND de.status IN ('assigned','released','accepted','delivered')) ORDER BY o.ready_at, o.id LIMIT 20");
    if ($c['driver_dispatch_mode'] === 'auto') {
        $s->execute([tid()]);
        foreach ($s->fetchAll() as $order) {
            if (dispatch_is_pickup($order)) continue;
            $driver = dispatch_next_driver();
            if (!$driver) break;
            dispatch_assign($order, $driver, 'auto');
        }
    }
    if ($c['driver_auto_release'] === '1') {
        $r = db()->prepare("SELECT de.id FROM deliveries de JOIN orders o ON o.id=de.order_id AND o.tenant_id=de.tenant_id WHERE de.tenant_id=? AND de.status='assigned' AND de.driver_id IS NOT NULL AND o.status='ready'");
        $r->execute([tid()]);
        foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $id) dispatch_release((int)$id);
    }
}

/** Chamado quando o pedido muda de status pelo painel (cozinha, pedidos). */
function dispatch_on_order_status(int $orderId, string $status): void {
    try {
        drivers_schema();
        if ($status === 'ready') dispatch_auto_fill();
        if ($status === 'cancelled') db()->prepare("UPDATE deliveries SET status='cancelled', route_notes='Pedido cancelado', updated_at=? WHERE tenant_id=? AND order_id=? AND status IN ('pending','assigned','released','accepted')")->execute([now_utc(), tid(), $orderId]);
        if ($status === 'delivered') db()->prepare("UPDATE deliveries SET status='delivered', delivered_at=?, updated_at=? WHERE tenant_id=? AND order_id=? AND status IN ('assigned','released','accepted')")->execute([now_utc(), now_utc(), tid(), $orderId]);
    } catch (Throwable $e) { log_debug('dispatch', 'Falha ao sincronizar entrega', ['order_id' => $orderId, 'error' => $e->getMessage()]); }
}

function dispatch_drivers_view(): array {
    $s = db()->prepare("SELECT d.id, d.name, d.phone, d.online, d.online_at, d.last_seen_at,
        (SELECT COUNT(*) FROM deliveries de WHERE de.tenant_id=d.tenant_id AND de.driver_id=d.id AND de.status IN ('assigned','released')) waiting,
        (SELECT COUNT(*) FROM deliveries de WHERE de.tenant_id=d.tenant_id AND de.driver_id=d.id AND de.status='accepted') on_route
        FROM drivers d WHERE d.tenant_id=? AND d.active=1 ORDER BY d.online DESC, d.id");
    $s->execute([tid()]);
    $last = (int)tenant_setting('driver_queue_last', '0');
    $rows = $s->fetchAll();
    $online = array_values(array_filter($rows, fn($d) => (int)$d['online']));
    // posição na fila: próximo depois do último que recebeu, em rodízio
    usort($online, fn($a, $b) => ((int)$a['id'] <= $last) <=> ((int)$b['id'] <= $last) ?: (int)$a['id'] <=> (int)$b['id']);
    $pos = []; foreach ($online as $i => $d) $pos[(int)$d['id']] = $i + 1;
    return array_map(fn($d) => ['id' => (int)$d['id'], 'name' => $d['name'], 'phone' => $d['phone'], 'online' => (bool)(int)$d['online'], 'waiting' => (int)$d['waiting'], 'on_route' => (int)$d['on_route'],
        'queue_position' => $pos[(int)$d['id']] ?? null, 'last_seen_at' => $d['last_seen_at'] ? gmdate(DATE_ATOM, utc_to_ts($d['last_seen_at'])) : null], $rows);
}

/** GET/POST admin/dispatch[/{pedido}/assign|release|unassign|next|delivered] */
function admin_dispatch_route(array $segments): never {
    require_permission('delivery.manage');
    drivers_schema();
    $orderId = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : 0;
    $op = $segments[3] ?? '';
    if (method() === 'GET' && !$orderId) {
        dispatch_auto_fill();
        $s = db()->prepare("SELECT o.id, o.status, o.total, o.delivery_fee, o.payment_method, o.payment_status, o.delivery_address, o.created_at, o.ready_at, o.delivered_at,
            c.name customer_name, c.phone customer_phone, de.id delivery_id, de.driver_id, de.status delivery_status, de.assigned_at, de.released_at, de.accepted_at, de.delivered_at delivery_delivered_at, de.driver_fee, de.dispatch_mode, d.name driver_name
            FROM orders o LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id
            LEFT JOIN deliveries de ON de.id=(SELECT MAX(x.id) FROM deliveries x WHERE x.tenant_id=o.tenant_id AND x.order_id=o.id AND x.status<>'cancelled')
            LEFT JOIN drivers d ON d.id=de.driver_id AND d.tenant_id=o.tenant_id
            WHERE o.tenant_id=? AND (o.status IN ('new','received','confirmed','preparing','ready','out_for_delivery') OR (o.status='delivered' AND o.delivered_at>=?))
            ORDER BY o.id DESC LIMIT 200");
        $s->execute([tid(), local_day_start_utc()]);
        $orders = [];
        foreach ($s->fetchAll() as $o) {
            if (dispatch_is_pickup($o)) continue;
            $a = json_decode((string)$o['delivery_address'], true) ?: [];
            $iso = fn($v) => $v ? gmdate(DATE_ATOM, utc_to_ts($v)) : null;
            $orders[] = ['id' => (int)$o['id'], 'status' => $o['status'], 'total' => money($o['total']), 'delivery_fee' => money($o['delivery_fee']), 'payment_method' => $o['payment_method'], 'payment_status' => $o['payment_status'],
                'customer_name' => $o['customer_name'], 'customer_phone' => $o['customer_phone'], 'neighborhood' => $a['neighborhood'] ?? '', 'km' => $a['entrega']['km'] ?? null,
                'created_at' => $iso($o['created_at']), 'ready_at' => $iso($o['ready_at']),
                'delivery' => $o['delivery_id'] ? ['id' => (int)$o['delivery_id'], 'driver_id' => $o['driver_id'] ? (int)$o['driver_id'] : null, 'driver_name' => $o['driver_name'], 'status' => $o['delivery_status'], 'mode' => $o['dispatch_mode'],
                    'assigned_at' => $iso($o['assigned_at']), 'released_at' => $iso($o['released_at']), 'accepted_at' => $iso($o['accepted_at']), 'delivered_at' => $iso($o['delivery_delivered_at']), 'driver_fee' => $o['driver_fee'] !== null ? money($o['driver_fee']) : null] : null];
        }
        ok(['orders' => $orders, 'drivers' => dispatch_drivers_view(), 'config' => driver_config(), 'shift' => driver_shift(), 'server_time' => gmdate(DATE_ATOM)]);
    }
    if (!$orderId || method() !== 'POST') fail('Rota da expedição inválida.', 404);
    $s = db()->prepare('SELECT * FROM orders WHERE id=? AND tenant_id=?'); $s->execute([$orderId, tid()]); $order = $s->fetch();
    if (!$order) fail('Pedido não encontrado.', 404);
    if (in_array($order['status'], ['delivered', 'cancelled'], true) && $op !== 'delivered') fail('Pedido já finalizado.', 409);
    if (dispatch_is_pickup($order)) fail('Pedido de retirada no local não vai para entregador.', 422);
    $d = request_json();
    if ($op === 'assign' || $op === 'next') {
        if ($op === 'next') { $driver = dispatch_next_driver(); if (!$driver) fail('Nenhum entregador online agora.', 409); }
        else {
            $q = db()->prepare('SELECT * FROM drivers WHERE id=? AND tenant_id=? AND active=1'); $q->execute([(int)($d['driver_id'] ?? 0), tid()]); $driver = $q->fetch();
            if (!$driver) fail('Selecione um entregador habilitado.', 422);
        }
        $r = dispatch_assign($order, $driver, $op === 'next' ? 'auto' : 'manual');
        if (!empty($d['release'])) dispatch_release($r['delivery_id']);
        ok(['delivery_id' => $r['delivery_id'], 'driver' => ['id' => (int)$driver['id'], 'name' => $driver['name'], 'online' => (bool)(int)$driver['online']]]);
    }
    $row = dispatch_active_row($orderId);
    if ($op === 'release') {
        if (!$row || !$row['driver_id']) fail('Vincule um entregador antes de liberar.', 422);
        if ($row['status'] !== 'assigned') fail('Esta entrega já foi liberada.', 409);
        dispatch_release((int)$row['id']);
        audit('release', 'delivery', (int)$row['id'], [], ['order_id' => $orderId], 'panel');
        ok(['released' => true]);
    }
    if ($op === 'unassign') {
        if (!$row) fail('Pedido sem entregador.', 422);
        db()->prepare("UPDATE deliveries SET status='cancelled', route_notes='Removida pela expedição', updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), $row['id'], tid()]);
        if ($row['status'] === 'accepted' && $order['status'] === 'out_for_delivery') db()->prepare("UPDATE orders SET status='ready', updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), $orderId, tid()]);
        audit('unassign', 'delivery', (int)$row['id'], [], ['order_id' => $orderId], 'panel');
        ok(['removed' => true]);
    }
    if ($op === 'delivered') {
        if ($row) db()->prepare("UPDATE deliveries SET status='delivered', delivered_at=?, updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), now_utc(), $row['id'], tid()]);
        order_set_status($orderId, 'delivered', 'panel');
        ok(['delivered' => true]);
    }
    fail('Ação da expedição inválida.', 404);
}

/* ---------- Painel → Entregadores ---------- */

function admin_driver_panel_route(array $segments): never {
    require_permission('delivery.manage');
    drivers_schema();
    $id = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : 0;
    $op = $id ? ($segments[3] ?? '') : ($segments[2] ?? '');
    if (method() === 'GET') {
        $since = local_day_start_utc();
        $stats = db()->prepare("SELECT driver_id, accepted_at, delivered_at, driver_fee FROM deliveries WHERE tenant_id=? AND status='delivered' AND delivered_at>=?");
        $stats->execute([tid(), $since]);
        $by = [];
        foreach ($stats->fetchAll() as $r) {
            $k = (int)$r['driver_id']; $by[$k] ??= ['count' => 0, 'fees' => 0.0, 'tma' => []];
            $by[$k]['count']++; $by[$k]['fees'] += (float)$r['driver_fee'];
            if (utc_to_ts($r['accepted_at']) && utc_to_ts($r['delivered_at'])) $by[$k]['tma'][] = utc_to_ts($r['delivered_at']) - utc_to_ts($r['accepted_at']);
        }
        $queue = array_column(dispatch_drivers_view(), null, 'id');
        $drivers = array_map(function ($d) use ($by, $queue) {
            $st = $by[(int)$d['id']] ?? ['count' => 0, 'fees' => 0.0, 'tma' => []];
            return ['id' => (int)$d['id'], 'name' => $d['name'], 'cpf' => cpf_format((string)($d['cpf'] ?: $d['document'])), 'phone' => $d['phone'], 'email' => $d['email'], 'notes' => $d['notes'],
                'active' => (bool)(int)$d['active'], 'pending' => $d['status'] === 'pending', 'online' => (bool)(int)$d['online'] && (bool)(int)$d['active'],
                'online_at' => $d['online_at'] ? gmdate(DATE_ATOM, utc_to_ts($d['online_at'])) : null, 'last_seen_at' => $d['last_seen_at'] ? gmdate(DATE_ATOM, utc_to_ts($d['last_seen_at'])) : null,
                'queue_position' => $queue[(int)$d['id']]['queue_position'] ?? null, 'waiting' => $queue[(int)$d['id']]['waiting'] ?? 0, 'on_route' => $queue[(int)$d['id']]['on_route'] ?? 0,
                'today' => ['count' => $st['count'], 'fees' => money($st['fees']), 'avg_tma_sec' => $st['tma'] ? (int)round(array_sum($st['tma']) / count($st['tma'])) : null]];
        }, driver_rows());
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        ok(['drivers' => $drivers, 'config' => driver_config(), 'shift' => driver_shift(), 'app_url' => ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? request_host()) . '/entregadores/']);
    }
    if ($op === 'config' && in_array(method(), ['PUT', 'POST'], true)) {
        $d = request_json(); $c = driver_config(); $save = [];
        foreach (DRIVER_CONFIG_DEFAULTS as $k => $_) if (array_key_exists($k, $d) && !is_array($d[$k])) $save[$k] = safe_string($d[$k], 40);
        if (isset($save['driver_dispatch_mode']) && !in_array($save['driver_dispatch_mode'], ['manual', 'auto'], true)) fail('Modo de distribuição inválido.', 422);
        if (isset($save['driver_fee_mode']) && !in_array($save['driver_fee_mode'], ['delivery_fee', 'fixed'], true)) fail('Forma da taxa do entregador inválida.', 422);
        foreach (['driver_shift_start', 'driver_shift_end'] as $k) if (isset($save[$k]) && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $save[$k])) fail('Horário inválido (use HH:MM).', 422, ['field' => $k]);
        if (isset($save['driver_shift_days'])) $save['driver_shift_days'] = implode(',', array_values(array_unique(array_filter(array_map('intval', explode(',', $save['driver_shift_days'])), fn($n) => $n >= 0 && $n <= 6))));
        foreach (['driver_auto_release', 'driver_shift_enabled'] as $k) if (isset($save[$k])) $save[$k] = in_array($save[$k], ['1', 'true', 'on'], true) ? '1' : '0';
        if (isset($save['driver_fee_fixed'])) $save['driver_fee_fixed'] = (string)money(str_replace(',', '.', $save['driver_fee_fixed']));
        if (isset($save['driver_login_early_min'])) $save['driver_login_early_min'] = (string)max(0, min(240, (int)$save['driver_login_early_min']));
        foreach ($save as $k => $v) settings_put($k, $v);
        audit('update', 'driver_config', null, array_intersect_key($c, $save), $save, 'panel');
        dispatch_auto_fill();
        ok(['config' => driver_config(), 'shift' => driver_shift()]);
    }
    if (method() === 'POST' && !$op || ($id && method() === 'PUT' && $op === '')) {
        $d = request_json();
        $name = safe_string($d['name'] ?? '', 120); $cpf = only_digits($d['cpf'] ?? ''); $phone = phone_key($d['phone'] ?? ''); $email = strtolower(safe_string($d['email'] ?? '', 180));
        if (strlen($name) < 3) fail('Informe o nome do entregador.', 422, ['field' => 'name']);
        if ($cpf !== '' && !cpf_valid($cpf)) fail('CPF inválido.', 422, ['field' => 'cpf']);
        if (strlen($phone) < 10 || strlen($phone) > 11) fail('Informe o celular com DDD.', 422, ['field' => 'phone']);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('E-mail inválido.', 422, ['field' => 'email']);
        if ($email === '') fail('Informe o e-mail: é para ele que vai o código de acesso.', 422, ['field' => 'email']);
        $dupes = array_filter(driver_matches($cpf, $phone, $email), fn($m) => (int)$m['id'] !== $id);
        if ($dupes) fail('Já existe entregador com esse CPF, celular ou e-mail: ' . reset($dupes)['name'] . '.', 409);
        if ($id) {
            $s = db()->prepare('UPDATE drivers SET name=?, cpf=?, document=?, phone=?, email=?, notes=?, updated_at=? WHERE id=? AND tenant_id=?');
            $s->execute([$name, cpf_format($cpf), cpf_format($cpf), $phone, $email, safe_string($d['notes'] ?? '', 500), now_utc(), $id, tid()]);
            if (!$s->rowCount()) fail('Entregador não encontrado.', 404);
            audit('update', 'driver', $id, [], ['name' => $name], 'panel'); ok(['id' => $id]);
        }
        db()->prepare("INSERT INTO drivers(tenant_id,name,cpf,document,phone,email,notes,status,active,online,created_at,updated_at) VALUES(?,?,?,?,?,?,?,'available',1,0,?,?)")
            ->execute([tid(), $name, cpf_format($cpf), cpf_format($cpf), $phone, $email, safe_string($d['notes'] ?? '', 500), now_utc(), now_utc()]);
        $newId = (int)db()->lastInsertId();
        audit('create', 'driver', $newId, [], ['name' => $name], 'panel'); ok(['id' => $newId], 201);
    }
    if ($id && method() === 'POST' && in_array($op, ['enable', 'disable', 'logout'], true)) {
        $s = db()->prepare('SELECT * FROM drivers WHERE id=? AND tenant_id=?'); $s->execute([$id, tid()]); $driver = $s->fetch();
        if (!$driver) fail('Entregador não encontrado.', 404);
        if ($op === 'enable') {
            if (!filter_var((string)$driver['email'], FILTER_VALIDATE_EMAIL)) fail('Cadastre o e-mail do entregador antes de habilitar.', 422);
            db()->prepare("UPDATE drivers SET active=1, status='available', updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), $id, tid()]);
        } else {
            driver_go_offline($driver, $op === 'disable' ? 'desabilitado pela loja' : 'saída forçada pela loja');
            if ($op === 'disable') db()->prepare("UPDATE drivers SET active=0, status='disabled', updated_at=? WHERE id=? AND tenant_id=?")->execute([now_utc(), $id, tid()]);
        }
        audit($op, 'driver', $id, [], [], 'panel');
        ok(['id' => $id]);
    }
    fail('Rota de entregadores inválida.', 404);
}
