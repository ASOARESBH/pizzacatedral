<?php
declare(strict_types=1);
/**
 * Entrega dos webhooks de saída (tabela webhooks). Usado pelo worker do cron (scripts/process-webhooks.php)
 * e pelo envio imediato dos avisos de WhatsApp.
 *
 * Eventos comuns vão para a URL da loja (tenants.webhook_url), assinados com tenants.webhook_secret.
 * Eventos "whatsapp.*" vão para a URL do hub de atendimento (Integrações → Agente de WhatsApp).
 */

const WEBHOOK_MAX_ATTEMPTS = 5;

/** URL, segredo e cabeçalhos extras do destino de uma linha da fila. */
function webhook_target(array $row): array {
    if (!str_starts_with((string)$row['event'], 'whatsapp.')) {
        return ['url' => trim((string)($row['webhook_url'] ?? '')), 'event' => $row['event'], 'headers' => []];
    }
    $s = db()->prepare("SELECT setting_key, setting_value FROM settings WHERE tenant_id=? AND setting_key IN ('mcp_notify_url','mcp_notify_token')");
    $s->execute([$row['tenant_id']]);
    $cfg = $s->fetchAll(PDO::FETCH_KEY_PAIR);
    $token = trim((string)($cfg['mcp_notify_token'] ?? ''));
    return ['url' => trim((string)($cfg['mcp_notify_url'] ?? '')), 'event' => substr((string)$row['event'], 9), 'headers' => $token !== '' ? ['Authorization: Bearer ' . $token] : []];
}

/** Envia uma linha da fila. Retorna true se o destino aceitou (2xx). */
function webhook_deliver(int $id, int $timeout): bool {
    $pdo = db();
    // Reserva a linha: o cron e o envio imediato nunca mandam o mesmo aviso duas vezes.
    $claim = $pdo->prepare("UPDATE webhooks SET status='sending', updated_at=? WHERE id=? AND direction='outbound' AND (status IN ('pending','retry') OR (status='sending' AND updated_at<?))");
    $claim->execute([now_utc(), $id, gmdate('Y-m-d H:i:s', time() - 300)]);
    if (!$claim->rowCount()) return false;
    $s = $pdo->prepare('SELECT w.*, t.webhook_url, t.webhook_secret FROM webhooks w JOIN tenants t ON t.id=w.tenant_id WHERE w.id=?');
    $s->execute([$id]);
    $row = $s->fetch();
    $payload = (string)$row['payload']; $attempt = (int)$row['retry_count'] + 1;
    $target = webhook_target($row);
    if ($target['url'] === '') {
        $pdo->prepare('UPDATE webhooks SET status=?,last_error=?,retry_count=?,updated_at=? WHERE id=?')->execute(['skipped', 'URL de webhook da loja não configurada', $attempt, now_utc(), $id]);
        log_debug('webhook-worker', 'Webhook ignorado por falta de endpoint', ['webhook_id' => $id, 'event' => $row['event']]);
        return false;
    }
    $signature = hash_hmac('sha256', $payload, (string)$row['webhook_secret']);
    $ch = curl_init($target['url']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Webhook-Event: ' . $target['event'], 'X-Webhook-Id: ' . $id, 'X-Webhook-Signature: ' . $signature, ...$target['headers']]]);
    $body = curl_exec($ch); $error = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $success = !$error && $status >= 200 && $status < 300;
    $message = $error ?: ($success ? null : 'HTTP ' . $status);
    $pdo->prepare('INSERT INTO integration_logs(tenant_id,direction,endpoint,method,request_payload,response_payload,status,external_id,error,retry_count,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$row['tenant_id'], 'outbound', safe_string($target['url'], 500), 'POST', json_encode(redact(json_decode($payload, true) ?: []), JSON_UNESCAPED_UNICODE),
            json_encode(redact(json_decode((string)$body, true) ?: ['raw' => safe_string(mb_scrub((string)$body), 2000)]), JSON_UNESCAPED_UNICODE), $status, null, $message, $attempt, now_utc()]);
    if ($success) {
        $pdo->prepare('UPDATE webhooks SET status=?,signature=?,last_error=NULL,processed_at=?,retry_count=?,updated_at=? WHERE id=?')->execute(['delivered', $signature, now_utc(), $attempt, now_utc(), $id]);
        log_debug('webhook-worker', 'Webhook entregue', ['webhook_id' => $id, 'event' => $row['event'], 'status' => $status]);
        return true;
    }
    $next = $attempt >= WEBHOOK_MAX_ATTEMPTS ? 'failed' : 'retry';
    $pdo->prepare('UPDATE webhooks SET status=?,signature=?,last_error=?,retry_count=?,updated_at=? WHERE id=?')->execute([$next, $signature, $message, $attempt, now_utc(), $id]);
    log_debug('webhook-worker', 'Falha na entrega; retry controlado', ['webhook_id' => $id, 'attempt' => $attempt, 'next_status' => $next, 'error' => $message]);
    return false;
}

/** Envia logo depois de responder a requisição atual (sem esperar o cron). Se falhar, o cron tenta de novo. */
function webhook_deliver_soon(int $id): void {
    register_shutdown_function(function () use ($id) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
        try { webhook_deliver($id, 4); }
        catch (Throwable $e) { log_debug('webhook-worker', 'Falha no envio imediato', ['webhook_id' => $id, 'error' => $e->getMessage()]); }
    });
}
