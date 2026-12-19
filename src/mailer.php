<?php
declare(strict_types=1);
/**
 * Envio de e-mail da loja (códigos de acesso dos entregadores e, no futuro, acompanhamento do pedido).
 *
 *   1. Brevo (API transacional), quando a loja cadastra a chave em Integrações → E-mail.
 *   2. SMTP autenticado (ex.: Titan da HostGator: smtp.titan.email, porta 465, SSL), com a conta de e-mail da loja.
 *      É o caminho certo quando o e-mail do domínio fica em outro provedor: o SPF só autoriza esse provedor.
 *   3. Senão, mail() do PHP (só entrega bem se o e-mail do domínio estiver na própria hospedagem).
 *   Testes: MAIL_FAKE=1 fora de produção grava as mensagens em storage/logs/mail-outbox.json.
 */

const MAIL_SECRET_KEYS = ['brevo_api_key', 'smtp_password'];

function mail_sender(): array {
    $host = preg_replace('/^www\./', '', request_host()) ?: 'localhost';
    $from = strtolower(trim((string)tenant_setting('mail_from', '')));
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) $from = strtolower(trim((string)tenant_setting('smtp_user', '')));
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
        $GLOBALS['mail_last_error'] = 'Brevo respondeu HTTP ' . $status . ': ' . substr((string)$body, 0, 200);
        return false;
    }

    $smtp = mail_smtp_config();
    if ($smtp) {
        $err = smtp_send($smtp, $from, $name, $to, $subject, $html, $text);
        if ($err === null) return true;
        $GLOBALS['mail_last_error'] = $err;
        log_debug('mail', 'SMTP recusou o envio', ['host' => $smtp['host'], 'error' => $err]);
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

/** Configuração SMTP da loja (null = não configurado). */
function mail_smtp_config(): ?array {
    $host = trim((string)tenant_setting('smtp_host', ''));
    $user = trim((string)tenant_setting('smtp_user', ''));
    $pass = (string)tenant_setting('smtp_password', '');
    if ($host === '' || $user === '' || $pass === '') return null;
    $secure = (string)tenant_setting('smtp_secure', 'ssl');
    $port = (int)tenant_setting('smtp_port', $secure === 'ssl' ? '465' : '587');
    return ['host' => $host, 'port' => $port ?: 465, 'secure' => in_array($secure, ['ssl', 'tls', 'none'], true) ? $secure : 'ssl', 'user' => $user, 'pass' => $pass];
}

/** Envia por SMTP autenticado (AUTH LOGIN). Retorna null se o servidor aceitou, ou a mensagem de erro. */
function smtp_send(array $c, string $from, string $name, string $to, string $subject, string $html, string $text): ?string {
    $target = ($c['secure'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $c['host']]]);
    $fp = @stream_socket_client($target, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return "Não conectou em {$c['host']}:{$c['port']} ($errstr)";
    stream_set_timeout($fp, 15);
    $read = function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) { $data .= $line; if (strlen($line) < 4 || $line[3] !== '-') break; }
        return [(int)substr($data, 0, 3), trim($data)];
    };
    $cmd = function (string $line, array $ok) use ($fp, $read): ?string {
        fwrite($fp, $line . "\r\n");
        [$code, $msg] = $read();
        return in_array($code, $ok, true) ? null : ($msg ?: 'sem resposta do servidor');
    };
    try {
        [$code, $msg] = $read();
        if ($code !== 220) return 'Servidor SMTP: ' . $msg;
        $helo = preg_replace('/[^a-z0-9.-]/i', '', request_host()) ?: 'localhost';
        if ($e = $cmd("EHLO $helo", [250])) return 'EHLO: ' . $e;
        if ($c['secure'] === 'tls') {
            if ($e = $cmd('STARTTLS', [220])) return 'STARTTLS: ' . $e;
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) return 'Falha ao iniciar TLS';
            if ($e = $cmd("EHLO $helo", [250])) return 'EHLO: ' . $e;
        }
        if ($e = $cmd('AUTH LOGIN', [334])) return 'AUTH: ' . $e;
        if ($e = $cmd(base64_encode($c['user']), [334])) return 'Usuário recusado: ' . $e;
        if ($e = $cmd(base64_encode($c['pass']), [235])) return 'Login recusado (confira e-mail e senha): ' . $e;
        if ($e = $cmd("MAIL FROM:<$from>", [250])) return 'Remetente recusado: ' . $e;
        if ($e = $cmd("RCPT TO:<$to>", [250, 251])) return 'Destinatário recusado: ' . $e;
        if ($e = $cmd('DATA', [354])) return 'DATA: ' . $e;
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $boundary = 'b' . bin2hex(random_bytes(8));
        $msg = 'Date: ' . date('r') . "\r\n"
            . 'From: =?UTF-8?B?' . base64_encode($name) . "?= <$from>\r\nTo: <$to>\r\n"
            . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n"
            . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
            . "--$boundary--\r\n";
        if ($e = $cmd($msg . "\r\n.", [250])) return 'Mensagem recusada: ' . $e;
        $cmd('QUIT', [221]);
        return null;
    } finally { fclose($fp); }
}

/** Painel → Integrações → E-mail: remetente, chave do Brevo (mascarada) e envio de teste. */
function admin_mail_route(): never {
    require_permission('integrations.manage');
    $view = function (): array {
        [$from, $name] = mail_sender();
        $key = (string)tenant_setting('brevo_api_key', '');
        $provider = $key !== '' ? 'brevo' : (mail_smtp_config() ? 'smtp' : 'php_mail');
        return ['mail_from' => (string)tenant_setting('mail_from', ''), 'mail_from_name' => (string)tenant_setting('mail_from_name', ''), 'effective_from' => $from, 'effective_name' => $name,
            'has_brevo_key' => $key !== '', 'brevo_masked' => $key === '' ? '' : substr($key, 0, 8) . '••••••••' . substr($key, -4), 'provider' => $provider,
            'smtp_host' => (string)tenant_setting('smtp_host', ''), 'smtp_port' => (string)tenant_setting('smtp_port', ''), 'smtp_secure' => (string)tenant_setting('smtp_secure', 'ssl'),
            'smtp_user' => (string)tenant_setting('smtp_user', ''), 'has_smtp_password' => (string)tenant_setting('smtp_password', '') !== ''];
    };
    if (method() === 'GET') ok($view());
    if (method() === 'POST' && ($_GET['action'] ?? '') === 'test') {
        $d = request_json(); $to = strtolower(safe_string($d['to'] ?? '', 180));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('Informe um e-mail válido para o teste.', 422);
        rate_limit('mail-test:' . tid(), 5);
        $store = htmlspecialchars((string)current_tenant()['name'], ENT_QUOTES, 'UTF-8');
        if (!send_mail($to, 'Teste de e-mail · ' . current_tenant()['name'], "<p>Este é um e-mail de teste do painel da <b>$store</b>.</p><p>Se chegou, o envio de códigos para os entregadores está funcionando.</p>")) fail('O e-mail não foi enviado. ' . ($GLOBALS['mail_last_error'] ?? 'Confira o remetente e a configuração de envio.'), 502);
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
    if (array_key_exists('smtp_host', $d)) {
        $host = strtolower(safe_string($d['smtp_host'], 120));
        if ($host !== '' && !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) fail('Servidor SMTP inválido (ex.: smtp.titan.email).', 422);
        $save['smtp_host'] = $host;
    }
    if (array_key_exists('smtp_secure', $d)) $save['smtp_secure'] = in_array($d['smtp_secure'], ['ssl', 'tls', 'none'], true) ? (string)$d['smtp_secure'] : 'ssl';
    if (array_key_exists('smtp_port', $d)) $save['smtp_port'] = (string)max(0, min(65535, (int)$d['smtp_port']));
    if (array_key_exists('smtp_user', $d)) {
        $u = strtolower(safe_string($d['smtp_user'], 180));
        if ($u !== '' && !filter_var($u, FILTER_VALIDATE_EMAIL)) fail('Usuário SMTP: use o e-mail completo da conta.', 422);
        $save['smtp_user'] = $u;
    }
    if (isset($d['smtp_password']) && is_string($d['smtp_password']) && $d['smtp_password'] !== '' && !str_contains($d['smtp_password'], '•')) $save['smtp_password'] = $d['smtp_password'];
    if (!empty($d['clear_smtp'])) { $save['smtp_password'] = ''; $save['smtp_host'] = ''; }
    foreach ($save as $k => $v) settings_put($k, $v);
    audit('update', 'mail', null, [], array_map(fn($k) => in_array($k, MAIL_SECRET_KEYS, true) ? '(alterado)' : $save[$k], array_combine(array_keys($save), array_keys($save))), 'panel');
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
