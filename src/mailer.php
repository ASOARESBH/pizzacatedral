<?php
declare(strict_types=1);
/**
 * Envio de e-mail da loja (códigos de acesso dos entregadores e, no futuro, acompanhamento do pedido).
 *
 *   1. Brevo (API transacional), quando a loja cadastra a chave em Integrações → E-mail.
 *   2. Senão, mail() do PHP (funciona na HostGator com remetente do próprio domínio).
 *   Testes: MAIL_FAKE=1 fora de produção grava as mensagens em storage/logs/mail-outbox.json.
 */

const MAIL_SECRET_KEYS = ['brevo_api_key'];

function mail_sender(): array {
    $host = preg_replace('/^www\./', '', request_host()) ?: 'localhost';
    $from = strtolower(trim((string)tenant_setting('mail_from', '')));
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) $from = 'nao-responda@' . $host;
    $name = trim((string)tenant_setting('mail_from_name', '')) ?: (string)(current_tenant(false)['name'] ?? 'Loja');
    return [$from, $name];
}

/** Envia um e-mail. Retorna true quando o provedor aceitou a mensagem. */
function send_mail(string $to, string $subject, string $html, string $text = ''): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    [$from, $name] = mail_sender();
    $text = $text !== '' ? $text : trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));

    if (filter_var(env_value('MAIL_FAKE', '0'), FILTER_VALIDATE_BOOLEAN) && env_value('APP_ENV', 'development') !== 'production') {
        $file = APP_ROOT . '/storage/logs/mail-outbox.json';
        $box = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
        $box[] = ['to' => $to, 'from' => $from, 'subject' => $subject, 'text' => $text, 'at' => now_utc()];
        @file_put_contents($file, json_encode(array_slice($box, -50), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        return true;
    }

    $brevo = trim((string)tenant_setting('brevo_api_key', ''));
    if ($brevo !== '' && function_exists('curl_init')) {
        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['accept: application/json', 'content-type: application/json', 'api-key: ' . $brevo],
            CURLOPT_POSTFIELDS => json_encode(['sender' => ['name' => $name, 'email' => $from], 'to' => [['email' => $to]], 'subject' => $subject, 'htmlContent' => $html, 'textContent' => $text], JSON_UNESCAPED_UNICODE)]);
        $body = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($status >= 200 && $status < 300) return true;
        log_debug('mail', 'Brevo recusou o envio', ['status' => $status, 'body' => substr((string)$body, 0, 300)]);
        return false;
    }

    $encodedName = '=?UTF-8?B?' . base64_encode($name) . '?=';
    $boundary = 'b' . bin2hex(random_bytes(8));
    $headers = "From: $encodedName <$from>\r\nReply-To: $from\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n$text\r\n--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n$html\r\n--$boundary--";
    $sent = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
    if (!$sent) log_debug('mail', 'mail() falhou', ['to' => $to]);
    return $sent;
}

/** Painel → Integrações → E-mail: remetente, chave do Brevo (mascarada) e envio de teste. */
function admin_mail_route(): never {
    require_permission('integrations.manage');
    $view = function (): array {
        [$from, $name] = mail_sender();
        $key = (string)tenant_setting('brevo_api_key', '');
        return ['mail_from' => (string)tenant_setting('mail_from', ''), 'mail_from_name' => (string)tenant_setting('mail_from_name', ''), 'effective_from' => $from, 'effective_name' => $name,
            'has_brevo_key' => $key !== '', 'brevo_masked' => $key === '' ? '' : substr($key, 0, 8) . '••••••••' . substr($key, -4), 'provider' => $key !== '' ? 'brevo' : 'php_mail'];
    };
    if (method() === 'GET') ok($view());
    if (method() === 'POST' && ($_GET['action'] ?? '') === 'test') {
        $d = request_json(); $to = strtolower(safe_string($d['to'] ?? '', 180));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('Informe um e-mail válido para o teste.', 422);
        rate_limit('mail-test:' . tid(), 5);
        $store = htmlspecialchars((string)current_tenant()['name'], ENT_QUOTES, 'UTF-8');
        if (!send_mail($to, 'Teste de e-mail · ' . current_tenant()['name'], "<p>Este é um e-mail de teste do painel da <b>$store</b>.</p><p>Se chegou, o envio de códigos para os entregadores está funcionando.</p>")) fail('O e-mail não foi enviado. Confira o remetente e a chave do Brevo.', 502);
        ok(['sent' => true]);
    }
    if (method() !== 'PUT') fail('Método não suportado.', 405);
    $d = request_json();
    $save = [];
    if (array_key_exists('mail_from', $d)) {
        $from = strtolower(safe_string($d['mail_from'], 180));
        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) fail('E-mail do remetente inválido.', 422);
        $save['mail_from'] = $from;
    }
    if (array_key_exists('mail_from_name', $d)) $save['mail_from_name'] = safe_string($d['mail_from_name'], 80);
    if (isset($d['brevo_api_key']) && is_string($d['brevo_api_key']) && trim($d['brevo_api_key']) !== '' && !str_contains($d['brevo_api_key'], '•')) {
        if (!preg_match('/^xkeysib-[\w-]{20,}$/', trim($d['brevo_api_key']))) fail('Chave do Brevo inválida: ela começa com xkeysib-.', 422);
        $save['brevo_api_key'] = trim($d['brevo_api_key']);
    }
    if (!empty($d['clear_brevo_key'])) $save['brevo_api_key'] = '';
    foreach ($save as $k => $v) settings_put($k, $v);
    audit('update', 'mail', null, [], array_map(fn($k) => $k === 'brevo_api_key' ? '(alterado)' : $save[$k], array_combine(array_keys($save), array_keys($save))), 'panel');
    ok($view());
}

/** Grava uma configuração (privada) da loja atual. */
function settings_put(string $key, string $value): void {
    $s = db()->prepare('UPDATE settings SET setting_value=?, updated_at=? WHERE tenant_id=? AND setting_key=?');
    $s->execute([$value, now_utc(), tid(), $key]);
    if (!$s->rowCount()) {
        $chk = db()->prepare('SELECT COUNT(*) FROM settings WHERE tenant_id=? AND setting_key=?'); $chk->execute([tid(), $key]);
        if (!(int)$chk->fetchColumn()) db()->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,0,?)')->execute([tid(), $key, $value, now_utc()]);
    }
}
