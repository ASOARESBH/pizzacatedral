<?php
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';

function env_value(string $key, ?string $default = null): ?string {
    static $loaded = false;
    static $values = [];
    if (!$loaded) {
        $loaded = true;
        $file = APP_ROOT . '/.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
                [$name, $value] = explode('=', $line, 2);
                $values[trim($name)] = trim($value, " \t\n\r\0\x0B\"");
            }
        }
    }
    $runtime = getenv($key);
    return $runtime !== false ? (string)$runtime : ($values[$key] ?? $default);
}

date_default_timezone_set(env_value('APP_TIMEZONE', 'America/Sao_Paulo') ?? 'America/Sao_Paulo');

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $driver = strtolower((string)env_value('DB_DRIVER', 'sqlite'));
    if ($driver === 'sqlite') {
        $path = APP_ROOT . '/' . ltrim((string)env_value('DB_PATH', 'storage/pizza.sqlite'), '/');
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
        $pdo = new PDO('sqlite:' . $path);
    } else {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env_value('DB_HOST', '127.0.0.1'), env_value('DB_PORT', '3306'), env_value('DB_DATABASE', 'pizza_catedral'));
        $pdo = new PDO($dsn, env_value('DB_USERNAME', 'root'), env_value('DB_PASSWORD', ''), [PDO::ATTR_EMULATE_PREPARES => false]);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    if ($driver === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
    }
    return $pdo;
}

function now_utc(): string { return gmdate('Y-m-d H:i:s'); }

/**
 * Dia de operação da loja no fuso local (APP_TIMEZONE). As datas do banco ficam em UTC, então
 * "hoje" precisa virar um intervalo UTC. O dia vira às 04h (BUSINESS_DAY_CUTOFF_HOUR) para que o
 * turno da noite que passa da meia-noite (pedidos e entregas até ~01h) continue no mesmo dia.
 * Retorna ['date' => 'Y-m-d' local, 'start' => UTC inclusivo, 'end' => UTC exclusivo].
 */
const BUSINESS_DAY_CUTOFF_HOUR = 4;
function business_day(?int $ts = null): array {
    $tz = new DateTimeZone(date_default_timezone_get());
    $local = (new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone($tz)->modify('-' . BUSINESS_DAY_CUTOFF_HOUR . ' hours');
    $start = new DateTimeImmutable($local->format('Y-m-d') . sprintf(' %02d:00:00', BUSINESS_DAY_CUTOFF_HOUR), $tz);
    $end = $start->modify('+1 day');
    $utc = fn(DateTimeImmutable $d) => gmdate('Y-m-d H:i:s', $d->getTimestamp());
    return ['date' => $local->format('Y-m-d'), 'start' => $utc($start), 'end' => $utc($end), 'cutoff_hour' => BUSINESS_DAY_CUTOFF_HOUR];
}
/** Dia de operação (Y-m-d local) de uma data gravada em UTC. */
function business_date_of(string $utc): string {
    $ts = strtotime($utc . ' UTC');
    return $ts ? business_day($ts)['date'] : substr($utc, 0, 10);
}
/**
 * Condição SQL dos pedidos que entram no faturamento: não cancelados, sem pagamento recusado/estornado
 * e sem Pix/cartão online ainda não pago (cliente que abandonou o pagamento não é venda).
 */
function revenue_order_condition(string $alias = ''): string {
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}status<>'cancelled' AND COALESCE({$a}payment_status,'') NOT IN ('failed','refunded')"
        . " AND NOT (COALESCE({$a}payment_method,'') IN ('mp_pix','mp_card') AND COALESCE({$a}payment_status,'') IN ('pending',''))";
}
function request_id(): string { static $id = null; return $id ??= bin2hex(random_bytes(8)); }
/** Resposta interceptada por capture_response(): leva o corpo que iria para o cliente HTTP. */
final class ResponseCaptured extends RuntimeException {
    public function __construct(public readonly mixed $payload, public readonly int $httpStatus) { parent::__construct('Resposta capturada'); }
}
/**
 * Executa uma rota que termina em ok()/fail() e devolve o resultado em vez de encerrar a requisição.
 * Permite que outro canal (servidor MCP) reuse as mesmas regras da loja.
 * Retorna ['ok' => bool, 'status' => int, 'data' => array, 'message' => string, 'details' => array].
 */
function capture_response(callable $fn): array {
    $GLOBALS['__capture'] = ($GLOBALS['__capture'] ?? 0) + 1;
    try { $fn(); throw new LogicException('A rota terminou sem responder.'); }
    catch (ResponseCaptured $r) {
        $p = (array)$r->payload;
        return ['ok' => !empty($p['success']), 'status' => $r->httpStatus, 'data' => (array)($p['data'] ?? []), 'message' => (string)($p['error']['message'] ?? ''), 'details' => (array)($p['error']['details'] ?? [])];
    } finally { $GLOBALS['__capture']--; }
}
function json_response(mixed $data, int $status = 200): never {
    if (!empty($GLOBALS['__capture'])) throw new ResponseCaptured($data, $status);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Request-Id: ' . request_id());
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ok(mixed $data = [], int $status = 200): never { json_response(['success' => true, 'data' => $data, 'request_id' => request_id()], $status); }
function fail(string $message, int $status = 400, array $details = []): never { json_response(['success' => false, 'error' => ['message' => $message, 'details' => $details], 'request_id' => request_id()], $status); }
function method(): string { return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'); }
function request_json(): array {
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) fail('JSON inválido.', 422);
    return $decoded;
}
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45); }
function log_debug(string $module, string $message, array $context = []): void {
    $safe = redact($context);
    $line = json_encode(['timestamp' => now_utc(), 'request_id' => request_id(), 'module' => $module, 'message' => $message, 'context' => $safe], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    $dir = APP_ROOT . '/storage/logs';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    @file_put_contents($dir . '/app.log', $line, FILE_APPEND | LOCK_EX);
}
function redact(mixed $value): mixed {
    if (!is_array($value)) return $value;
    $secretKeys = ['password', 'token', 'api_key', 'api_secret', 'secret', 'authorization', 'card_number', 'cvv'];
    $result = [];
    foreach ($value as $key => $item) {
        $result[$key] = in_array(strtolower((string)$key), $secretKeys, true) ? '[REDACTED]' : (is_array($item) ? redact($item) : $item);
    }
    return $result;
}
function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    if (!empty($GLOBALS['__stateless'])) { $_SESSION = []; return; } // canal por token (MCP): nunca usa a sessão do painel
    session_name('PIZZA_ERP_SESSION');
    session_set_cookie_params(['httponly' => true, 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}
function csrf_token(): string { start_session(); return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32)); }
function require_csrf(): void {
    if (in_array(method(), ['GET', 'HEAD', 'OPTIONS'], true)) return;
    start_session();
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? request_json()['_csrf'] ?? '';
    if (!is_string($provided) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $provided)) fail('Token CSRF inválido ou ausente.', 419);
}
function normalize_slug(string $value): string { $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value; return strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $value), '-')); }
function money(mixed $value): float { return round((float)$value, 2); }
function validate_required(array $data, array $fields): void {
    $missing = [];
    foreach ($fields as $field) if (!isset($data[$field]) || $data[$field] === '') $missing[] = $field;
    if ($missing) fail('Campos obrigatórios ausentes.', 422, ['fields' => $missing]);
}
function audit(string $action, string $entity, ?int $entityId, array $before = [], array $after = [], string $origin = 'api'): void {
    try {
        $user = current_user(false);
        $tenant = current_tenant(false);
        $user = $user ?? platform_user(false);
        $stmt = db()->prepare('INSERT INTO audit_logs (tenant_id, user_id, action, entity, entity_id, before_data, after_data, ip_address, origin, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$tenant['id'] ?? null, $user['id'] ?? null, $action, $entity, $entityId, json_encode(redact($before), JSON_UNESCAPED_UNICODE), json_encode(redact($after), JSON_UNESCAPED_UNICODE), client_ip(), $origin, now_utc()]);
    } catch (Throwable $e) { log_debug('audit', 'Falha ao registrar auditoria', ['error' => $e->getMessage(), 'entity' => $entity]); }
}
function current_user(bool $required = true): ?array {
    start_session();
    // A sessão só vale na loja (domínio) em que o usuário entrou.
    $tenant = current_tenant(false);
    if (!empty($_SESSION['user']) && $tenant && (int)($_SESSION['user']['tenant_id'] ?? 0) === (int)$tenant['id']) return $_SESSION['user'];
    if ($required) fail('Autenticação necessária.', 401);
    return null;
}
function platform_user(bool $required = true): ?array {
    start_session();
    if (!empty($_SESSION['platform_user'])) return $_SESSION['platform_user'];
    if ($required) fail('Acesso restrito ao administrador da plataforma.', 401);
    return null;
}
function has_permission(string $permission): bool {
    $user = current_user(false);
    if (!$user) return false;
    if (($user['role'] ?? '') === 'super_admin') return true;
    return in_array($permission, $user['permissions'] ?? [], true);
}
function require_permission(string $permission): void { current_user(true); if (!has_permission($permission)) fail('Permissão insuficiente.', 403, ['permission' => $permission]); }
function bearer_token(): string {
    // No cPanel (CGI/FastCGI) o Apache pode entregar o cabeçalho com o prefixo REDIRECT_.
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/Bearer\s+(.+)/i', $header, $m) ? trim($m[1]) : '';
}
function verify_site_access(): void { $provided=(string)($_SERVER['HTTP_X_SITE_TOKEN']??''); $expected=(string)(current_tenant()['site_token_hash']??''); if($expected===''||$provided===''||!hash_equals($expected,hash('sha256',$provided))) fail('Token público do site inválido.',401); rate_limit('site-write:'.client_ip(),(int)env_value('API_RATE_LIMIT','120')); }
function verify_api_access(bool $write = false): void {
    $key = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? '');
    $bearer = bearer_token();
    // Cada loja tem a sua chave (guardada como hash). Aceita em X-API-Key ou Authorization: Bearer.
    $expected = (string)(current_tenant()['api_key_hash'] ?? '');
    $valid = $expected !== '' && ((is_string($key) && $key !== '' && hash_equals($expected, hash('sha256', $key))) || ($bearer !== '' && hash_equals($expected, hash('sha256', $bearer))));
    if (!$valid) fail('Credencial de API inválida.', 401);
    rate_limit('api:' . client_ip(), (int)env_value('API_RATE_LIMIT', '120'));
}
function rate_limit(string $key, int $limit): void {
    $file = APP_ROOT . '/storage/logs/rate-limit.json';
    $data = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $now = time(); $entry = $data[$key] ?? ['start' => $now, 'count' => 0];
    if ($now - $entry['start'] >= 60) $entry = ['start' => $now, 'count' => 0];
    $entry['count']++;
    $data[$key] = $entry;
    @file_put_contents($file, json_encode($data), LOCK_EX);
    if ($entry['count'] > $limit) fail('Limite de requisições excedido.', 429);
}
function is_public_read(): bool { return method() === 'GET' && filter_var(env_value('API_PUBLIC_READ', 'true'), FILTER_VALIDATE_BOOLEAN); }
function safe_string(mixed $value, int $max = 255): string { $value = trim((string)$value); return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max); }
function pagination(): array { $page = max(1, (int)($_GET['page'] ?? 1)); $perPage = min(100, max(1, (int)($_GET['per_page'] ?? 25))); return [$page, $perPage, ($page - 1) * $perPage]; }
function table_exists(string $table): bool { return (bool)db()->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . db()->quote($table))->fetchColumn(); }

require_once __DIR__ . '/tenant.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/delivery.php';
require_once __DIR__ . '/mercadopago.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/drivers.php';
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/webhooks.php';
require_once __DIR__ . '/mcp/errors.php';
require_once __DIR__ . '/mcp/auth.php';
require_once __DIR__ . '/mcp/instructions.php';
require_once __DIR__ . '/mcp/tools.php';
require_once __DIR__ . '/mcp/notify.php';
require_once __DIR__ . '/mcp/server.php';
require_once __DIR__ . '/mcp/admin.php';
