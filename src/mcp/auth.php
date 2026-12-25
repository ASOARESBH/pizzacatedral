<?php
declare(strict_types=1);
/**
 * Autenticação do servidor MCP: o token identifica a loja. Também guarda o estado da conversa
 * (mcp_sessions), o limite de chamadas e o circuito, tudo por conexão (mcp_clients).
 */

const MCP_SECRET_KEYS = ['mcp_notify_token'];
const MCP_SESSION_HOURS = 24;
const MCP_CIRCUIT_FAILURES = 5;   // falhas em MCP_CIRCUIT_SECONDS que abrem o circuito
const MCP_CIRCUIT_SECONDS = 60;
const MCP_CODE_ATTEMPTS = 5;      // tentativas do código de 4 dígitos por conversa

const MCP_CONFIG_DEFAULTS = [
    'mcp_cancel_until' => 'received',    // até qual status o agente pode cancelar
    'mcp_simple_names' => '0',           // 1 = pedido_criar em vez de pedido.criar e schema sem "const"
    'mcp_qr_image' => '1',               // envia o QR Code do Pix como imagem no resultado
    'mcp_pix_email' => '',               // e-mail usado no Pix quando o cliente não informa
    'mcp_extra_instructions' => '',
    'mcp_header_conversation' => 'X-Minasbyte-Conversation-Id',
    'mcp_header_phone' => 'X-Minasbyte-Contact-Phone',
    'mcp_notify_enabled' => '0', 'mcp_notify_url' => '', 'mcp_notify_token' => '',
];

/** Tabelas do módulo (criadas sozinhas na 1ª chamada, também em produção). */
function mcp_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    try { foreach (['mcp_clients', 'mcp_sessions', 'mcp_orders', 'mcp_customer_codes'] as $t) $pdo->query("SELECT 1 FROM $t LIMIT 0"); return; }
    catch (Throwable $e) { /* cria abaixo */ }
    $sqlite = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite';
    $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $ref = $sqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
    $end = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_clients (id $id, tenant_id $ref NOT NULL, name VARCHAR(120) NOT NULL, token_hash VARCHAR(64) NOT NULL UNIQUE, token_hint VARCHAR(12) NOT NULL DEFAULT '',
        scopes TEXT NULL, tools_allowlist TEXT NULL, rate_limit INTEGER NOT NULL DEFAULT 60, status VARCHAR(20) NOT NULL DEFAULT 'active',
        failures INTEGER NOT NULL DEFAULT 0, failures_since DATETIME NULL, circuit_until DATETIME NULL, last_seen_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        FOREIGN KEY(tenant_id) REFERENCES tenants(id))$end");
    // A chave inclui a loja: a mesma conversa em duas lojas nunca compartilha estado.
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_sessions (tenant_id $ref NOT NULL, conversa_id VARCHAR(120) NOT NULL, mcp_client_id $ref NOT NULL, customer_id $ref NULL, phone VARCHAR(30) NULL, draft TEXT NULL,
        last_order_code VARCHAR(20) NULL, verified INTEGER NOT NULL DEFAULT 0, attempts INTEGER NOT NULL DEFAULT 0, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        PRIMARY KEY(tenant_id, conversa_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id))$end");
    // Liga o pedido à conversa (dono do pedido, repetição da mesma mensagem e avisos).
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_orders (order_id $ref NOT NULL PRIMARY KEY, tenant_id $ref NOT NULL, mcp_client_id $ref NOT NULL, conversa_id VARCHAR(120) NOT NULL, fingerprint VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL, FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(order_id) REFERENCES orders(id))$end");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_customer_codes (customer_id $ref NOT NULL PRIMARY KEY, tenant_id $ref NOT NULL, code VARCHAR(4) NOT NULL, created_at DATETIME NOT NULL,
        FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(customer_id) REFERENCES customers(id))$end");
    log_debug('mcp', 'Tabelas do agente de WhatsApp criadas');
}

function mcp_config(): array {
    $all = store_settings();
    $out = [];
    foreach (MCP_CONFIG_DEFAULTS as $k => $default) $out[$k] = (string)($all[$k] ?? $default);
    return $out;
}

/** Endereço público da loja atual (domínio principal). */
function mcp_store_url(): string {
    $s = db()->prepare('SELECT domain FROM tenant_domains WHERE tenant_id=? ORDER BY is_primary DESC, id LIMIT 1');
    $s->execute([tid()]);
    return 'https://' . ((string)$s->fetchColumn() ?: request_host()) . '/';
}
function mcp_order_url(string $code): string { return mcp_store_url() . '?pedido=' . $code; }

/** O Mercado Pago exige um e-mail do pagador. Sem o do cliente, usa o configurado ou um endereço técnico da loja. */
function mcp_pix_email(array $settings, string $code): string {
    $email = trim((string)($settings['mcp_pix_email'] ?? ''));
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) return $email;
    return 'pedido-' . strtolower($code) . '@' . (parse_url(mcp_store_url(), PHP_URL_HOST) ?: 'localhost');
}

/* ---------- Conexão (token → loja) ---------- */

function mcp_new_token(string $slug): string { return 'mcp_' . $slug . '_' . random_secret(24); }

function mcp_request_token(): string {
    foreach ([bearer_token(), $_SERVER['HTTP_X_MCP_TOKEN'] ?? '', $_SERVER['HTTP_X_API_KEY'] ?? ''] as $t) if (is_string($t) && trim($t) !== '') return trim($t);
    return '';
}

/** Valida o token e fixa a loja da requisição. Retorna a conexão ou null. */
function mcp_authenticate(): ?array {
    $token = mcp_request_token();
    if (!str_starts_with($token, 'mcp_')) return null;
    $s = db()->prepare("SELECT * FROM mcp_clients WHERE token_hash=? AND status='active' LIMIT 1");
    $s->execute([hash('sha256', $token)]);
    $client = $s->fetch();
    if (!$client) return null;
    $t = db()->prepare('SELECT * FROM tenants WHERE id=?');
    $t->execute([$client['tenant_id']]);
    $tenant = $t->fetch();
    if (!$tenant) return null;
    set_current_tenant($tenant);
    db()->prepare('UPDATE mcp_clients SET last_seen_at=? WHERE id=?')->execute([now_utc(), $client['id']]);
    return $client;
}

/** Limite por minuto da conexão. Lança RATE_LIMITED. */
function mcp_check_rate(array $client): void {
    $r = capture_response(function () use ($client) { rate_limit('mcp:' . $client['id'], max(1, (int)$client['rate_limit'])); ok(); });
    if (!$r['ok']) throw mcp_error_from_store($r);
}

function mcp_check_circuit(array $client): void {
    $until = utc_to_ts($client['circuit_until']);
    if ($until && $until > time()) throw new McpError('CIRCUIT_OPEN', 'Estamos com instabilidade no sistema da loja. Tente de novo em um minuto ou peça pelo site: ' . mcp_store_url(), ['retry_after' => $until - time(), 'store_url' => mcp_store_url()]);
}

/** Conta uma falha de banco ou Mercado Pago; na 5ª em 60 s abre o circuito só desta conexão. */
function mcp_register_failure(array $client): void {
    try {
        $s = db()->prepare('SELECT failures, failures_since FROM mcp_clients WHERE id=?');
        $s->execute([$client['id']]);
        $row = $s->fetch();
        $inWindow = $row && ($since = utc_to_ts($row['failures_since'])) && $since > time() - MCP_CIRCUIT_SECONDS;
        $count = $inWindow ? (int)$row['failures'] + 1 : 1;
        $open = $count >= MCP_CIRCUIT_FAILURES;
        db()->prepare('UPDATE mcp_clients SET failures=?, failures_since=?, circuit_until=?, updated_at=? WHERE id=?')
            ->execute([$open ? 0 : $count, $inWindow && !$open ? $row['failures_since'] : now_utc(), $open ? gmdate('Y-m-d H:i:s', time() + MCP_CIRCUIT_SECONDS) : null, now_utc(), $client['id']]);
        if ($open) log_debug('mcp', 'Circuito aberto', ['mcp_client_id' => $client['id'], 'tenant_id' => tid()]);
    } catch (Throwable $e) { log_debug('mcp', 'Falha ao contar erro do circuito', ['error' => $e->getMessage()]); }
}

/* ---------- Telefone e cliente ---------- */

/**
 * Formas em que o mesmo celular pode estar gravado: com/sem 55 e com/sem o 9º dígito
 * (o WhatsApp entrega muitos números de MG sem o 9: 5531 9999-0000).
 */
function mcp_phone_variants(string $phone): array {
    $k = phone_key($phone);
    $keys = [$k];
    if (strlen($k) === 10 && $k[2] >= '6') $keys[] = substr($k, 0, 2) . '9' . substr($k, 2);
    if (strlen($k) === 11 && $k[2] === '9') $keys[] = substr($k, 0, 2) . substr($k, 3);
    return array_merge($keys, array_map(fn($x) => '55' . $x, $keys));
}
/** Celular com DDD no formato gravado pela loja (11 dígitos), ou '' se não for um telefone completo (ex.: mascarado). */
function mcp_phone_normalize(mixed $phone): string {
    $raw = trim((string)$phone);
    if ($raw === '' || preg_match('/[*•xX#]/u', $raw)) return '';
    $k = phone_key($raw);
    if (strlen($k) === 10 && $k[2] >= '6') $k = substr($k, 0, 2) . '9' . substr($k, 2);
    return in_array(strlen($k), [10, 11], true) ? $k : '';
}
function mcp_same_phone(string $a, string $b): bool { return (bool)array_intersect(mcp_phone_variants($a), mcp_phone_variants($b)); }

function customer_lookup_by_phone(string $phone): ?array {
    $v = mcp_phone_variants($phone);
    $marks = implode(',', array_fill(0, count($v), '?'));
    $clean = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,'(',''),')',''),'-',''),' ',''),'+','')";
    $s = db()->prepare("SELECT * FROM customers WHERE tenant_id=? AND $clean IN ($marks) ORDER BY total_orders DESC, id LIMIT 1");
    $s->execute([tid(), ...$v]);
    return $s->fetch() ?: null;
}

function mcp_customer(int $id): ?array {
    $s = db()->prepare('SELECT * FROM customers WHERE id=? AND tenant_id=?');
    $s->execute([$id, tid()]);
    return $s->fetch() ?: null;
}

/** Código de 4 dígitos do cliente (criado no primeiro uso). */
function mcp_customer_code(int $customerId): string {
    $s = db()->prepare('SELECT code FROM mcp_customer_codes WHERE customer_id=? AND tenant_id=?');
    $s->execute([$customerId, tid()]);
    if ($code = $s->fetchColumn()) return (string)$code;
    $code = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    db()->prepare('INSERT INTO mcp_customer_codes(customer_id,tenant_id,code,created_at) VALUES(?,?,?,?)')->execute([$customerId, tid(), $code, now_utc()]);
    return $code;
}

/* ---------- Conversa ---------- */

/**
 * Contexto da chamada. Cabeçalho do hub vale mais que o argumento; o telefone do cabeçalho é confiável
 * porque só chega junto com um token válido.
 */
function mcp_context(array $client, array $args): array {
    $cfg = mcp_config();
    $header = function (string $name): string {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', trim($name)));
        return trim((string)($_SERVER[$key] ?? ''));
    };
    $conversa = safe_string($header($cfg['mcp_header_conversation']) ?: (is_scalar($args['conversa'] ?? null) ? $args['conversa'] : ''), 120);
    $trusted = mcp_phone_normalize($header($cfg['mcp_header_phone']));
    $given = mcp_phone_normalize($args['telefone'] ?? '');
    $ctx = ['client' => $client, 'cfg' => $cfg, 'conversa' => $conversa, 'trusted_phone' => $trusted, 'phone' => $trusted ?: $given, 'session' => null];
    if ($trusted !== '' && $given !== '' && !mcp_same_phone($trusted, $given)) throw mcp_mismatch($ctx);
    if ($conversa === '') return $ctx;
    $s = db()->prepare('SELECT * FROM mcp_sessions WHERE tenant_id=? AND conversa_id=?');
    $s->execute([tid(), $conversa]);
    $session = $s->fetch() ?: null;
    if ($session && (utc_to_ts($session['expires_at']) ?? 0) < time()) {
        db()->prepare('DELETE FROM mcp_sessions WHERE tenant_id=? AND conversa_id=?')->execute([tid(), $conversa]);
        $session = null;
    }
    $ctx['session'] = $session;
    if ($session && $session['phone']) {
        if ($ctx['phone'] !== '' && !mcp_same_phone((string)$session['phone'], $ctx['phone'])) throw mcp_mismatch($ctx);
        $ctx['phone'] = (string)$session['phone'];
    }
    return $ctx;
}

function mcp_mismatch(array $ctx): McpError {
    log_debug('mcp', 'ALERTA: telefone diferente do cliente da conversa', ['mcp_client_id' => $ctx['client']['id'], 'tenant_id' => tid(), 'conversa' => $ctx['conversa']]);
    return new McpError('TENANT_MISMATCH', 'Este atendimento já está ligado a outro telefone. Por segurança, continue com o telefone do início da conversa ou fale com a loja.');
}

function mcp_require_conversa(array $ctx): void {
    if ($ctx['conversa'] === '') throw new McpError('INVALID_ARGS', 'Faltou o identificador da conversa. Envie o argumento conversa.', ['field' => 'conversa']);
}

/** Grava campos na sessão da conversa e devolve o contexto atualizado. */
function mcp_session_save(array $ctx, array $fields): array {
    if ($ctx['conversa'] === '') return $ctx;
    $now = now_utc(); $expires = gmdate('Y-m-d H:i:s', time() + MCP_SESSION_HOURS * 3600);
    if (!$ctx['session']) {
        $insert = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        db()->prepare("$insert INTO mcp_sessions(tenant_id,conversa_id,mcp_client_id,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?)")->execute([tid(), $ctx['conversa'], $ctx['client']['id'], $expires, $now, $now]);
        if (random_int(1, 50) === 1) db()->prepare('DELETE FROM mcp_sessions WHERE expires_at<?')->execute([$now]);
    }
    $fields += ['mcp_client_id' => $ctx['client']['id'], 'expires_at' => $expires, 'updated_at' => $now];
    $set = implode(',', array_map(fn($k) => "$k=?", array_keys($fields)));
    db()->prepare("UPDATE mcp_sessions SET $set WHERE tenant_id=? AND conversa_id=?")->execute([...array_values($fields), tid(), $ctx['conversa']]);
    $s = db()->prepare('SELECT * FROM mcp_sessions WHERE tenant_id=? AND conversa_id=?');
    $s->execute([tid(), $ctx['conversa']]);
    $ctx['session'] = $s->fetch() ?: null;
    return $ctx;
}
