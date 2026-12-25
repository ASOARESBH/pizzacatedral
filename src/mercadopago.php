<?php
declare(strict_types=1);
/**
 * Mercado Pago (por loja): Pix com QR Code, cartão de crédito/débito (Card Payment Brick),
 * webhook de confirmação e pagamento na entrega.
 *
 * Configurações da loja (tabela settings):
 *   mp_enabled, mp_access_token (secreto), mp_public_key, mp_webhook_secret (secreto),
 *   mp_pix_enabled, mp_card_enabled, mp_max_installments, mp_pix_expiration_min, mp_statement_descriptor,
 *   pay_on_delivery_cash, pay_on_delivery_card, pay_on_delivery_pix
 *
 * O valor cobrado é sempre o total do pedido no banco; o servidor confirma o status consultando
 * a API do Mercado Pago (nunca confia no corpo do webhook nem no navegador).
 */

const MP_SECRET_KEYS = ['mp_access_token', 'mp_webhook_secret'];
const MP_ONLINE_METHODS = ['mp_pix', 'mp_card'];
const DELIVERY_METHODS = ['cash', 'card', 'pix'];

function mp_flag(array $s, string $k, bool $d): bool { return store_flag($s, $k, $d); }
function mp_token(array $s): string { return trim((string)($s['mp_access_token'] ?? '')); }
function mp_ready(array $s): bool { return mp_flag($s, 'mp_enabled', false) && mp_token($s) !== ''; }

/** Formas de pagamento oferecidas na loja. */
function store_payment_options(array $s): array {
    $ready = mp_ready($s);
    $pix = $ready && mp_flag($s, 'mp_pix_enabled', true);
    $card = $ready && mp_flag($s, 'mp_card_enabled', true) && trim((string)($s['mp_public_key'] ?? '')) !== '';
    $delivery = ['cash' => mp_flag($s, 'pay_on_delivery_cash', true), 'card' => mp_flag($s, 'pay_on_delivery_card', true), 'pix' => mp_flag($s, 'pay_on_delivery_pix', true)];
    if (!$pix && !$card && !array_filter($delivery)) $delivery['cash'] = true; // nunca deixa a loja sem forma de pagamento
    return ['online' => ['pix' => $pix, 'card' => $card, 'public_key' => $card ? trim((string)$s['mp_public_key']) : '', 'max_installments' => max(1, min(12, (int)($s['mp_max_installments'] ?? 1)))],
        'delivery' => $delivery];
}
function payment_method_allowed(string $m, array $opt): bool {
    return match ($m) { 'mp_pix' => $opt['online']['pix'], 'mp_card' => $opt['online']['card'], 'cash', 'card', 'pix' => (bool)$opt['delivery'][$m], default => false };
}
function payment_label(string $m): string {
    return ['mp_pix' => 'Pix (Mercado Pago)', 'mp_card' => 'Cartão online (Mercado Pago)', 'cash' => 'Dinheiro na entrega', 'card' => 'Cartão na entrega', 'pix' => 'Pix na entrega'][$m] ?? $m;
}

/* ---------- HTTP ---------- */

function mp_request(string $method, string $path, ?array $body, string $token, string $idempotency = ''): array {
    if (filter_var(env_value('MP_FAKE', '0'), FILTER_VALIDATE_BOOLEAN) && env_value('APP_ENV', 'development') !== 'production') return mp_fake($method, $path, $body);
    $ch = curl_init('https://api.mercadopago.com' . $path);
    $headers = ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'];
    if ($idempotency !== '') $headers[] = 'X-Idempotency-Key: ' . $idempotency;
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 6]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $raw = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    try {
        db()->prepare('INSERT INTO integration_logs(tenant_id,direction,endpoint,method,request_payload,response_payload,status,external_id,error,retry_count,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([tid(), 'outbound', 'mercadopago:' . preg_replace('/\d{6,}/', '{id}', $path), $method, json_encode(redact(mp_redact($body ?? [])), JSON_UNESCAPED_UNICODE), json_encode(redact(mp_redact($data)), JSON_UNESCAPED_UNICODE), (string)$status, (string)($data['id'] ?? ''), $err ?: null, 0, now_utc()]);
    } catch (Throwable $e) { /* log nunca derruba o pagamento */ }
    return ['status' => $status, 'data' => $data, 'error' => $err];
}
function mp_redact(array $a): array {
    foreach ($a as $k => $v) {
        if (in_array($k, ['token', 'qr_code_base64', 'number', 'security_code'], true)) $a[$k] = '***';
        elseif (is_array($v)) $a[$k] = mp_redact($v);
    }
    return $a;
}

/** Simulação para testes (MP_FAKE=1, fora de produção). Estado em storage/cache/mp_fake.json. */
function mp_fake(string $method, string $path, ?array $body): array {
    $file = APP_ROOT . '/storage/cache/mp_fake.json';
    @mkdir(dirname($file), 0775, true);
    $db = json_decode((string)@file_get_contents($file), true) ?: [];
    if ($path === '/users/me') return ['status' => 200, 'data' => ['id' => 123, 'nickname' => 'LOJA_TESTE', 'site_id' => 'MLB'], 'error' => ''];
    if ($method === 'POST' && $path === '/v1/payments') {
        $id = (string)random_int(10000000, 99999999);
        $p = ['id' => (int)$id, 'transaction_amount' => $body['transaction_amount'], 'external_reference' => $body['external_reference'], 'payment_method_id' => $body['payment_method_id'] ?? 'pix'];
        if (($body['payment_method_id'] ?? '') === 'pix') {
            $p += ['status' => 'pending', 'status_detail' => 'pending_waiting_transfer', 'point_of_interaction' => ['transaction_data' => ['qr_code' => '00020126580014br.gov.bcb.pix0136teste-' . $id . '5204000053039865802BR6304ABCD', 'qr_code_base64' => base64_encode('png-fake'), 'ticket_url' => 'https://www.mercadopago.com.br/payments/' . $id . '/ticket']], 'date_of_expiration' => $body['date_of_expiration'] ?? null];
        } else {
            $ok = ($body['token'] ?? '') === 'approved';
            $p += ['status' => $ok ? 'approved' : 'rejected', 'status_detail' => $ok ? 'accredited' : 'cc_rejected_insufficient_amount', 'installments' => $body['installments'] ?? 1];
        }
        $db[$id] = $p; file_put_contents($file, json_encode($db));
        return ['status' => 201, 'data' => $p, 'error' => ''];
    }
    if ($method === 'GET' && preg_match('#^/v1/payments/(\d+)$#', $path, $m)) {
        return isset($db[$m[1]]) ? ['status' => 200, 'data' => $db[$m[1]], 'error' => ''] : ['status' => 404, 'data' => ['message' => 'not found'], 'error' => ''];
    }
    if ($method === 'PUT' && preg_match('#^/v1/payments/(\d+)$#', $path, $m) && isset($db[$m[1]]) && ($body['status'] ?? '') === 'cancelled') {
        if ($db[$m[1]]['status'] !== 'pending') return ['status' => 400, 'data' => ['message' => 'invalid status'], 'error' => ''];
        $db[$m[1]]['status'] = 'cancelled'; file_put_contents($file, json_encode($db));
        return ['status' => 200, 'data' => $db[$m[1]], 'error' => ''];
    }
    return ['status' => 400, 'data' => ['message' => 'fake: rota não simulada'], 'error' => ''];
}

/* ---------- Pagamentos ---------- */

function mp_order_by_code(string $code): array {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    $s = db()->prepare('SELECT o.*, c.name customer_name, c.email customer_email FROM orders o LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id WHERE o.tenant_id=? AND o.external_order_id=? LIMIT 1');
    $s->execute([tid(), 'loja-' . $code]);
    return $s->fetch() ?: fail('Pedido não encontrado.', 404);
}
function mp_reference(array $order): string { return 't' . tid() . '-o' . (int)$order['id']; }
function mp_notification_url(): ?string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || preg_match('/^(localhost|127\.|\[::1\])/', $host)) return null; // MP exige URL pública
    return 'https://' . $host . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/v1/index.php')), '/\\') . '/v1/index.php?route=payments/mercadopago';
}
function mp_description(array $order, array $s): string { return ($s['store_name'] ?? 'Pedido') . ' – pedido #' . $order['id']; }

/** Atualiza pagamento e pedido a partir do pagamento lido na API do Mercado Pago. */
function mp_apply_payment(array $order, array $p): array {
    $map = ['approved' => 'paid', 'authorized' => 'pending', 'pending' => 'pending', 'in_process' => 'pending', 'in_mediation' => 'pending',
        'rejected' => 'failed', 'cancelled' => 'failed', 'refunded' => 'refunded', 'charged_back' => 'refunded'];
    $status = $map[$p['status'] ?? ''] ?? 'pending';
    if ($status === 'paid' && abs((float)($p['transaction_amount'] ?? 0) - (float)$order['total']) > 0.01) {
        $status = 'review'; // valor pago diferente do pedido: conferir manualmente
        log_debug('mercadopago', 'Valor divergente', ['order' => $order['id'], 'pago' => $p['transaction_amount'] ?? null, 'pedido' => $order['total']]);
    }
    $now = now_utc(); $pdo = db();
    $meta = ['mp_status' => $p['status'] ?? null, 'status_detail' => $p['status_detail'] ?? null, 'payment_method_id' => $p['payment_method_id'] ?? null, 'installments' => $p['installments'] ?? null,
        'pix' => isset($p['point_of_interaction']['transaction_data']) ? array_intersect_key($p['point_of_interaction']['transaction_data'], array_flip(['qr_code', 'qr_code_base64', 'ticket_url'])) : null,
        'expires_at' => $p['date_of_expiration'] ?? null];
    $u = $pdo->prepare('UPDATE payments SET status=?, amount=?, paid_at=?, metadata=?, updated_at=? WHERE tenant_id=? AND provider=? AND transaction_id=?');
    $u->execute([$status, money($p['transaction_amount'] ?? $order['total']), $status === 'paid' ? $now : null, json_encode($meta, JSON_UNESCAPED_UNICODE), $now, tid(), 'mercadopago', (string)$p['id']]);
    if (!$u->rowCount()) {
        $pdo->prepare('INSERT INTO payments(tenant_id,order_id,method,status,provider,transaction_id,amount,paid_at,metadata,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([tid(), $order['id'], ($p['payment_method_id'] ?? '') === 'pix' ? 'mp_pix' : 'mp_card', $status, 'mercadopago', (string)$p['id'], money($p['transaction_amount'] ?? $order['total']), $status === 'paid' ? $now : null, json_encode($meta, JSON_UNESCAPED_UNICODE), $now, $now]);
    }
    if ($order['payment_status'] !== 'paid' || $status === 'refunded') {
        $pdo->prepare('UPDATE orders SET payment_status=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([$status, $now, $order['id'], tid()]);
        if ($status !== $order['payment_status']) {
            audit('payment_' . $status, 'order', (int)$order['id'], ['payment_status' => $order['payment_status']], ['payment_status' => $status, 'mp_id' => $p['id']], 'mercadopago');
            if ($status === 'paid') {
                enqueue_webhook('order.paid', ['order_id' => (int)$order['id'], 'amount' => (float)$order['total']]);
                enqueue_webhook('payment.approved', ['order_id' => (int)$order['id'], 'amount' => (float)$order['total'], 'method' => $order['payment_method']]);
            }
        }
    }
    return ['payment_status' => $status, 'mp_status' => $p['status'] ?? null, 'status_detail' => $p['status_detail'] ?? null, 'id' => $p['id']];
}

/** Cria (ou reaproveita, se ainda válido) o Pix do pedido. */
function mp_create_pix(array $order, array $s, string $email): array {
    $prev = db()->prepare("SELECT transaction_id, metadata FROM payments WHERE tenant_id=? AND order_id=? AND provider='mercadopago' AND method='mp_pix' AND status='pending' ORDER BY id DESC LIMIT 1");
    $prev->execute([tid(), $order['id']]);
    if ($row = $prev->fetch()) {
        $meta = json_decode((string)$row['metadata'], true) ?: [];
        if (!empty($meta['pix']['qr_code']) && (empty($meta['expires_at']) || strtotime((string)$meta['expires_at']) > time() + 60)) return ['pix' => $meta['pix'], 'expires_at' => $meta['expires_at'], 'payment_status' => 'pending', 'id' => $row['transaction_id']];
    }
    $minutes = max(5, min(1440, (int)($s['mp_pix_expiration_min'] ?? 30)));
    $body = ['transaction_amount' => (float)money($order['total']), 'description' => mp_description($order, $s), 'payment_method_id' => 'pix',
        'external_reference' => mp_reference($order), 'date_of_expiration' => (new DateTime('+' . $minutes . ' minutes', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i:s.vP'),
        'payer' => ['email' => $email, 'first_name' => explode(' ', trim((string)$order['customer_name']))[0] ?: 'Cliente']];
    if ($url = mp_notification_url()) $body['notification_url'] = $url;
    $r = mp_request('POST', '/v1/payments', $body, mp_token($s), 'pix-' . tid() . '-' . $order['id'] . '-' . bin2hex(random_bytes(4)));
    if ($r['status'] >= 300 || empty($r['data']['id'])) return ['error' => mp_error_message($r)];
    $applied = mp_apply_payment($order, $r['data']);
    $td = $r['data']['point_of_interaction']['transaction_data'] ?? [];
    db()->prepare('UPDATE orders SET payment_method=?, updated_at=? WHERE id=? AND tenant_id=?')->execute(['mp_pix', now_utc(), $order['id'], tid()]);
    return ['pix' => ['qr_code' => $td['qr_code'] ?? '', 'qr_code_base64' => $td['qr_code_base64'] ?? '', 'ticket_url' => $td['ticket_url'] ?? ''], 'expires_at' => $r['data']['date_of_expiration'] ?? null] + $applied;
}

/** Cancela no Mercado Pago os Pix ainda não pagos do pedido, para o cliente não pagar um pedido cancelado. */
function mp_cancel_pending(array $order, array $s): void {
    if (!mp_token($s)) return;
    $q = db()->prepare("SELECT transaction_id FROM payments WHERE tenant_id=? AND order_id=? AND provider='mercadopago' AND status='pending'");
    $q->execute([tid(), $order['id']]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $r = mp_request('PUT', '/v1/payments/' . (int)$id, ['status' => 'cancelled'], mp_token($s));
        if ($r['status'] === 200) db()->prepare("UPDATE payments SET status='cancelled', updated_at=? WHERE tenant_id=? AND transaction_id=?")->execute([now_utc(), tid(), $id]);
        else log_debug('mercadopago', 'Pix pendente não foi cancelado', ['order_id' => $order['id'], 'status' => $r['status']]);
    }
}

function mp_create_card(array $order, array $s, array $f): array {
    foreach (['token', 'payment_method_id'] as $k) if (empty($f[$k])) fail('Dados do cartão incompletos.', 422);
    $payer = (array)($f['payer'] ?? []);
    $email = filter_var($payer['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: (filter_var($order['customer_email'] ?? '', FILTER_VALIDATE_EMAIL) ?: null);
    if (!$email) fail('Informe um e-mail válido.', 422);
    $body = ['transaction_amount' => (float)money($order['total']), 'token' => (string)$f['token'], 'description' => mp_description($order, $s),
        'installments' => max(1, min(max(1, (int)($s['mp_max_installments'] ?? 1)), (int)($f['installments'] ?? 1))), 'payment_method_id' => (string)$f['payment_method_id'],
        'external_reference' => mp_reference($order), 'payer' => ['email' => $email], 'binary_mode' => true,
        'statement_descriptor' => substr(preg_replace('/[^A-Z0-9 ]/', '', strtoupper((string)($s['mp_statement_descriptor'] ?? 'PIZZARIA'))) ?: 'PIZZARIA', 0, 13)];
    if (!empty($f['issuer_id'])) $body['issuer_id'] = (string)$f['issuer_id'];
    if (!empty($payer['identification']['number'])) $body['payer']['identification'] = ['type' => (string)($payer['identification']['type'] ?? 'CPF'), 'number' => preg_replace('/\D/', '', (string)$payer['identification']['number'])];
    if ($url = mp_notification_url()) $body['notification_url'] = $url;
    $r = mp_request('POST', '/v1/payments', $body, mp_token($s), 'card-' . tid() . '-' . $order['id'] . '-' . substr(sha1((string)$f['token']), 0, 16));
    if ($r['status'] >= 300 || empty($r['data']['id'])) return ['error' => mp_error_message($r)];
    db()->prepare('UPDATE orders SET payment_method=?, updated_at=? WHERE id=? AND tenant_id=?')->execute(['mp_card', now_utc(), $order['id'], tid()]);
    $applied = mp_apply_payment($order, $r['data']);
    if ($applied['payment_status'] === 'failed') $applied['message'] = mp_reject_message((string)($r['data']['status_detail'] ?? ''));
    return $applied;
}

function mp_error_message(array $r): string {
    $msg = (string)($r['data']['message'] ?? $r['error'] ?? '');
    if ($r['status'] === 401 || str_contains($msg, 'access_token')) return 'Pagamento online indisponível (credenciais do Mercado Pago inválidas). Escolha pagar na entrega.';
    return 'Não foi possível gerar o pagamento agora. Tente de novo ou escolha pagar na entrega.';
}
function mp_reject_message(string $d): string {
    return [
        'cc_rejected_insufficient_amount' => 'Cartão recusado: saldo ou limite insuficiente.',
        'cc_rejected_bad_filled_security_code' => 'Código de segurança inválido.',
        'cc_rejected_bad_filled_date' => 'Data de validade inválida.',
        'cc_rejected_bad_filled_other' => 'Confira os dados do cartão.',
        'cc_rejected_call_for_authorize' => 'Autorize o pagamento com o banco do cartão e tente de novo.',
        'cc_rejected_card_disabled' => 'Cartão desativado. Fale com o banco ou use outro cartão.',
        'cc_rejected_duplicated_payment' => 'Pagamento duplicado: esse valor já foi pago com este cartão.',
        'cc_rejected_high_risk' => 'Pagamento recusado por segurança. Use Pix ou outro cartão.',
        'cc_rejected_max_attempts' => 'Limite de tentativas atingido. Use outro cartão ou Pix.',
    ][$d] ?? 'Pagamento recusado. Tente outro cartão, Pix ou pague na entrega.';
}

/** Consulta o Mercado Pago e atualiza o último pagamento pendente do pedido (usado no acompanhamento). */
function mp_refresh_order(array $order, array $s): void {
    if (!mp_token($s) || in_array($order['payment_status'], ['paid', 'on_delivery', 'refunded'], true)) return;
    $q = db()->prepare("SELECT transaction_id, updated_at FROM payments WHERE tenant_id=? AND order_id=? AND provider='mercadopago' AND status IN ('pending','review') ORDER BY id DESC LIMIT 1");
    $q->execute([tid(), $order['id']]); $row = $q->fetch();
    if (!$row || strtotime((string)$row['updated_at'] . ' UTC') > time() - 4) return;
    $r = mp_request('GET', '/v1/payments/' . (int)$row['transaction_id'], null, mp_token($s));
    if ($r['status'] === 200 && ($r['data']['external_reference'] ?? '') === mp_reference($order)) mp_apply_payment($order, $r['data']);
    else db()->prepare('UPDATE payments SET updated_at=? WHERE tenant_id=? AND transaction_id=?')->execute([now_utc(), tid(), $row['transaction_id']]);
}

function mp_payment_view(array $order): array {
    $q = db()->prepare("SELECT method, status, transaction_id, metadata FROM payments WHERE tenant_id=? AND order_id=? ORDER BY id DESC LIMIT 1");
    $q->execute([tid(), $order['id']]); $row = $q->fetch() ?: [];
    $meta = json_decode((string)($row['metadata'] ?? ''), true) ?: [];
    $out = ['payment_method' => $order['payment_method'], 'payment_label' => payment_label((string)$order['payment_method']), 'payment_status' => $order['payment_status'], 'total' => money($order['total'])];
    if ($order['payment_method'] === 'mp_pix' && $order['payment_status'] !== 'paid' && !empty($meta['pix']['qr_code'])) $out += ['pix' => $meta['pix'], 'expires_at' => $meta['expires_at'] ?? null];
    if (!empty($meta['status_detail']) && $order['payment_status'] === 'failed') $out['message'] = mp_reject_message((string)$meta['status_detail']);
    return $out;
}

/* ---------- Rotas públicas (loja) ---------- */

/** Troca a forma de pagamento de um pedido ainda não pago para dinheiro, cartão ou Pix na entrega. */
function order_pay_on_delivery(array $order, string $method, string $origin): void {
    db()->prepare('UPDATE orders SET payment_method=?, payment_status=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([$method, 'on_delivery', now_utc(), $order['id'], tid()]);
    db()->prepare("UPDATE payments SET status='cancelled', updated_at=? WHERE tenant_id=? AND order_id=? AND status IN ('pending','failed')")->execute([now_utc(), tid(), $order['id']]);
    db()->prepare('INSERT INTO payments(tenant_id,order_id,method,status,amount,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([tid(), $order['id'], $method, 'on_delivery', money($order['total']), now_utc(), now_utc()]);
    audit('payment_method_change', 'order', (int)$order['id'], ['payment_method' => $order['payment_method']], ['payment_method' => $method], $origin);
}

/** GET store/payment/{code}: status (atualiza com o Mercado Pago) · POST store/payment/{code}: pagar ou trocar a forma. */
function store_payment_route(string $code): never {
    $s = store_settings();
    $order = mp_order_by_code($code);
    if (method() === 'GET') {
        mp_refresh_order($order, $s);
        ok(mp_payment_view(mp_order_by_code($code)));
    }
    if (method() !== 'POST') fail('Método não suportado.', 405);
    if ($order['payment_status'] === 'paid') ok(mp_payment_view($order) + ['already_paid' => true]);
    if ($order['status'] === 'cancelled') fail('Pedido cancelado.', 422);
    $d = request_json(); $method = (string)($d['method'] ?? '');
    $opt = store_payment_options($s);
    if (!payment_method_allowed($method, $opt)) fail('Forma de pagamento indisponível.', 422);
    $snapshot = json_decode((string)$order['delivery_address'], true) ?: [];
    if (in_array($method, MP_ONLINE_METHODS, true) && !empty($snapshot['fee_pending'])) fail('A taxa de entrega deste pedido ainda será confirmada. Escolha pagar na entrega.', 422);
    if ($method === 'mp_pix') {
        $email = filter_var($d['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: (filter_var($order['customer_email'] ?? '', FILTER_VALIDATE_EMAIL) ?: '');
        if (!$email) fail('Informe seu e-mail para gerar o Pix.', 422, ['field' => 'email']);
        $r = mp_create_pix($order, $s, $email);
        if (!empty($r['error'])) fail($r['error'], 502);
        ok($r + ['payment_method' => 'mp_pix']);
    }
    if ($method === 'mp_card') {
        $r = mp_create_card($order, $s, (array)($d['card'] ?? []));
        if (!empty($r['error'])) fail($r['error'], 502);
        ok($r + ['payment_method' => 'mp_card']);
    }
    order_pay_on_delivery($order, $method, 'store');
    ok(['payment_method' => $method, 'payment_label' => payment_label($method), 'payment_status' => 'on_delivery']);
}

/** Webhook do Mercado Pago: valida a assinatura (se configurada) e confirma consultando a API. */
function mp_webhook_route(): never {
    $s = store_settings();
    $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $type = (string)($_GET['type'] ?? $body['type'] ?? $_GET['topic'] ?? $body['topic'] ?? '');
    $id = (string)($_GET['data_id'] ?? $_GET['data.id'] ?? $body['data']['id'] ?? $_GET['id'] ?? '');
    if (!in_array($type, ['payment', ''], true) || !ctype_digit($id)) ok(['ignored' => true]);
    $secret = trim((string)($s['mp_webhook_secret'] ?? ''));
    if ($secret !== '') {
        $sig = (string)($_SERVER['HTTP_X_SIGNATURE'] ?? ''); $req = (string)($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        $parts = []; foreach (explode(',', $sig) as $kv) { [$k, $v] = array_map('trim', explode('=', $kv, 2) + [1 => '']); $parts[$k] = $v; }
        $manifest = 'id:' . strtolower($id) . ';' . ($req !== '' ? 'request-id:' . $req . ';' : '') . 'ts:' . ($parts['ts'] ?? '') . ';';
        if (empty($parts['v1']) || !hash_equals(hash_hmac('sha256', $manifest, $secret), $parts['v1'])) { log_debug('mercadopago', 'Webhook com assinatura inválida', ['id' => $id]); fail('Assinatura inválida.', 401); }
    }
    if (!mp_token($s)) ok(['ignored' => true]);
    $r = mp_request('GET', '/v1/payments/' . $id, null, mp_token($s));
    if ($r['status'] !== 200) fail('Pagamento não encontrado no Mercado Pago.', 404);
    if (!preg_match('/^t' . tid() . '-o(\d+)$/', (string)($r['data']['external_reference'] ?? ''), $m)) ok(['ignored' => true]);
    $o = db()->prepare('SELECT * FROM orders WHERE id=? AND tenant_id=?'); $o->execute([(int)$m[1], tid()]);
    $order = $o->fetch(); if (!$order) ok(['ignored' => true]);
    ok(mp_apply_payment($order, $r['data']));
}

/* ---------- Painel ---------- */

function admin_mercadopago_route(): never {
    require_permission('integrations.manage');
    $s = store_settings();
    $mask = fn(string $v) => $v === '' ? '' : substr($v, 0, 8) . str_repeat('•', 8) . substr($v, -4);
    $keys = ['mp_enabled', 'mp_public_key', 'mp_pix_enabled', 'mp_card_enabled', 'mp_max_installments', 'mp_pix_expiration_min', 'mp_statement_descriptor', 'pay_on_delivery_cash', 'pay_on_delivery_card', 'pay_on_delivery_pix'];
    $view = function (array $s) use ($mask, $keys) {
        $out = []; foreach ($keys as $k) $out[$k] = $s[$k] ?? '';
        $token = mp_token($s);
        return $out + ['mp_access_token_masked' => $mask($token), 'has_access_token' => $token !== '', 'sandbox' => str_starts_with($token, 'TEST-'),
            'has_webhook_secret' => trim((string)($s['mp_webhook_secret'] ?? '')) !== '', 'webhook_url' => mp_notification_url() ?? '(disponível no domínio público da loja)'];
    };
    if (method() === 'GET') ok($view($s));
    if (method() === 'POST' && ($_GET['action'] ?? '') === 'test') {
        if (!mp_token($s)) fail('Salve o Access Token antes de testar.', 422);
        $r = mp_request('GET', '/users/me', null, mp_token($s));
        if ($r['status'] !== 200) fail('O Mercado Pago recusou o Access Token (HTTP ' . $r['status'] . '). Confira se copiou o token completo.', 422);
        ok(['ok' => true, 'account' => $r['data']['nickname'] ?? '', 'user_id' => $r['data']['id'] ?? null, 'sandbox' => str_starts_with(mp_token($s), 'TEST-')]);
    }
    if (method() !== 'PUT') fail('Método não suportado.', 405);
    require_permission('admin.manage');
    $d = request_json(); $save = [];
    foreach ($keys as $k) if (array_key_exists($k, $d) && is_scalar($d[$k])) $save[$k] = trim((string)$d[$k]);
    foreach (MP_SECRET_KEYS as $k) if (isset($d[$k]) && is_string($d[$k]) && trim($d[$k]) !== '' && !str_contains($d[$k], '•')) $save[$k] = trim($d[$k]);
    if (isset($save['mp_access_token']) && !preg_match('/^(APP_USR|TEST)-[\w-]{20,}$/', $save['mp_access_token'])) fail('Access Token inválido: ele começa com APP_USR- (produção) ou TEST- (testes).', 422);
    if (isset($save['mp_public_key']) && $save['mp_public_key'] !== '' && !preg_match('/^(APP_USR|TEST)-[\w-]{20,}$/', $save['mp_public_key'])) fail('Public Key inválida: ela começa com APP_USR- ou TEST-.', 422);
    if (!empty($d['clear_webhook_secret'])) $save['mp_webhook_secret'] = '';
    $pdo = db();
    $sel = $pdo->prepare('SELECT id FROM settings WHERE tenant_id=? AND setting_key=?');
    $upd = $pdo->prepare('UPDATE settings SET setting_value=?, updated_at=? WHERE tenant_id=? AND setting_key=?');
    $ins = $pdo->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,0,?)');
    foreach ($save as $k => $v) { $sel->execute([tid(), $k]); if ($sel->fetchColumn()) $upd->execute([$v, now_utc(), tid(), $k]); else $ins->execute([tid(), $k, $v, now_utc()]); }
    audit('update', 'mercadopago', null, [], array_map(fn($k) => in_array($k, MP_SECRET_KEYS, true) ? '(alterado)' : $save[$k], array_combine(array_keys($save), array_keys($save))), 'panel');
    ok($view(store_settings()));
}

/** Painel: marcar pagamento manualmente (ex.: recebido na entrega). */
function admin_order_payment(int $orderId, array $d): never {
    require_permission('orders.manage');
    $status = (string)($d['payment_status'] ?? '');
    if (!in_array($status, ['paid', 'on_delivery', 'pending', 'refunded'], true)) fail('Status de pagamento inválido.', 422);
    $o = db()->prepare('SELECT * FROM orders WHERE id=? AND tenant_id=?'); $o->execute([$orderId, tid()]); $order = $o->fetch() ?: fail('Pedido não encontrado.', 404);
    db()->prepare('UPDATE orders SET payment_status=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([$status, now_utc(), $orderId, tid()]);
    if ($status === 'paid') db()->prepare("UPDATE payments SET status='paid', paid_at=?, updated_at=? WHERE tenant_id=? AND order_id=? AND status IN ('pending','on_delivery','review')")->execute([now_utc(), now_utc(), tid(), $orderId]);
    audit('payment_' . $status, 'order', $orderId, ['payment_status' => $order['payment_status']], ['payment_status' => $status], 'panel');
    ok(['id' => $orderId, 'payment_status' => $status]);
}
