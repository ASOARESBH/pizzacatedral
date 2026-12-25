<?php
declare(strict_types=1);
/**
 * Painel → Integrações → Agente de WhatsApp.
 *   GET    admin/mcp              conexões, ferramentas, configurações e últimas chamadas
 *   POST   admin/mcp              cria a conexão (devolve o token uma única vez)
 *   PUT    admin/mcp/{id}         nome, situação, limite por minuto e ferramentas liberadas
 *   POST   admin/mcp/{id}/rotate  novo token (o antigo para na hora)
 *   DELETE admin/mcp/{id}         remove a conexão
 *   PUT    admin/mcp/settings     configurações do agente e dos avisos
 *   POST   admin/mcp/test-notify  envia um aviso de teste ao hub
 */
function admin_mcp_route(array $segments): never {
    require_permission('integrations.manage');
    mcp_schema();
    $id = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : 0;
    $op = $id ? ($segments[3] ?? '') : ($segments[2] ?? '');
    if (method() === 'GET') ok(mcp_admin_view());
    require_permission('admin.manage');
    $d = request_json();

    if (!$id && $op === '' && method() === 'POST') {
        $name = safe_string($d['name'] ?? '', 120);
        if ($name === '') fail('Dê um nome para a conexão (ex.: Minasbyte).', 422, ['field' => 'name']);
        $token = mcp_new_token((string)current_tenant()['slug']);
        db()->prepare('INSERT INTO mcp_clients(tenant_id,name,token_hash,token_hint,rate_limit,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([tid(), $name, hash('sha256', $token), substr($token, -4), 60, 'active', now_utc(), now_utc()]);
        $newId = (int)db()->lastInsertId();
        audit('create', 'mcp_client', $newId, [], ['name' => $name], 'panel');
        ok(['id' => $newId, 'token' => $token, 'url' => mcp_endpoint_url()], 201);
    }
    if (!$id && $op === 'settings' && method() === 'PUT') mcp_admin_save_settings($d);
    if (!$id && $op === 'test-notify' && method() === 'POST') {
        if (trim(mcp_config()['mcp_notify_url']) === '') fail('Salve a URL dos avisos antes de testar.', 422);
        $wid = mcp_notify_send('test', ['event' => 'test', 'conversa' => 'teste', 'telefone' => '', 'texto' => 'Aviso de teste da loja ' . current_tenant()['name'] . '.', 'enviado_em' => gmdate(DATE_ATOM)], true);
        if (webhook_deliver($wid, 8)) ok(['delivered' => true]);
        $s = db()->prepare('SELECT last_error FROM webhooks WHERE id=?'); $s->execute([$wid]); $err = (string)$s->fetchColumn();
        db()->prepare("UPDATE webhooks SET status='failed' WHERE id=?")->execute([$wid]); // teste não fica tentando de novo
        fail('O hub não aceitou o aviso: ' . ($err ?: 'sem resposta') . '.', 422);
    }
    if ($id) {
        $s = db()->prepare('SELECT * FROM mcp_clients WHERE id=? AND tenant_id=?'); $s->execute([$id, tid()]);
        $client = $s->fetch() ?: fail('Conexão não encontrada.', 404);
        if ($op === 'rotate' && method() === 'POST') {
            $token = mcp_new_token((string)current_tenant()['slug']);
            db()->prepare('UPDATE mcp_clients SET token_hash=?, token_hint=?, failures=0, circuit_until=NULL, updated_at=? WHERE id=? AND tenant_id=?')->execute([hash('sha256', $token), substr($token, -4), now_utc(), $id, tid()]);
            audit('rotate_token', 'mcp_client', $id, [], ['name' => $client['name']], 'panel');
            ok(['id' => $id, 'token' => $token, 'url' => mcp_endpoint_url()]);
        }
        if ($op === '' && method() === 'DELETE') {
            db()->prepare('DELETE FROM mcp_clients WHERE id=? AND tenant_id=?')->execute([$id, tid()]);
            audit('delete', 'mcp_client', $id, ['name' => $client['name']], [], 'panel');
            ok(['deleted' => true]);
        }
        if ($op === '' && method() === 'PUT') {
            $set = [];
            if (isset($d['name'])) { $set['name'] = safe_string($d['name'], 120); if ($set['name'] === '') fail('Dê um nome para a conexão.', 422); }
            if (isset($d['status'])) { if (!in_array($d['status'], ['active', 'inactive'], true)) fail('Situação inválida.', 422); $set['status'] = $d['status']; }
            if (isset($d['rate_limit'])) { $set['rate_limit'] = (int)$d['rate_limit']; if ($set['rate_limit'] < 5 || $set['rate_limit'] > 600) fail('O limite precisa ficar entre 5 e 600 chamadas por minuto.', 422); }
            if (array_key_exists('tools', $d)) {
                $all = array_keys(mcp_tool_catalog()); $tools = array_values(array_intersect($all, (array)$d['tools']));
                if (!$tools) fail('Deixe pelo menos uma ferramenta liberada ou pause a conexão.', 422);
                $set['tools_allowlist'] = count($tools) === count($all) ? null : json_encode($tools);
            }
            if (!$set) fail('Nenhum campo válido.', 422);
            db()->prepare('UPDATE mcp_clients SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($set))) . ', updated_at=? WHERE id=? AND tenant_id=?')->execute([...array_values($set), now_utc(), $id, tid()]);
            audit('update', 'mcp_client', $id, array_intersect_key($client, $set), $set, 'panel');
            ok(mcp_admin_view());
        }
    }
    fail('Ação inválida.', 404);
}

function mcp_endpoint_url(): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $local = (bool)preg_match('/^(localhost|127\.)/', $host);
    return ($local ? 'http://' : 'https://') . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/v1/index.php'), '/\\') . '/index.php?route=mcp';
}

function mcp_admin_view(): array {
    $catalog = mcp_tool_catalog(); $cfg = mcp_config();
    $clients = array_map(function ($c) use ($catalog) {
        $until = utc_to_ts($c['circuit_until']);
        return ['id' => (int)$c['id'], 'name' => $c['name'], 'token_hint' => $c['token_hint'], 'status' => $c['status'], 'rate_limit' => (int)$c['rate_limit'], 'tools' => json_decode((string)$c['tools_allowlist'], true) ?? array_keys($catalog),
            'circuit_open' => $until && $until > time(), 'last_seen_at' => $c['last_seen_at'], 'created_at' => $c['created_at']];
    }, tenant_query('SELECT * FROM mcp_clients WHERE tenant_id=? ORDER BY id'));
    $calls = array_map(function ($r) {
        $q = json_decode((string)$r['request_payload'], true) ?: [];
        return ['created_at' => $r['created_at'], 'tool' => substr((string)$r['endpoint'], 4), 'client' => $q['conexao'] ?? '', 'conversa' => $r['external_id'], 'duration_ms' => $q['duration_ms'] ?? null, 'error' => $r['error'], 'request_id' => (json_decode((string)$r['response_payload'], true) ?: [])['request_id'] ?? ''];
    }, tenant_query("SELECT * FROM integration_logs WHERE tenant_id=? AND direction='inbound' AND endpoint LIKE 'mcp:%' ORDER BY id DESC LIMIT 20"));
    $notices = array_map(fn($r) => ['created_at' => $r['created_at'], 'event' => substr((string)$r['event'], 9), 'pedido' => (json_decode((string)$r['payload'], true) ?: [])['pedido'] ?? null, 'status' => $r['status'], 'error' => $r['last_error']],
        tenant_query("SELECT * FROM webhooks WHERE tenant_id=? AND event LIKE 'whatsapp.%' ORDER BY id DESC LIMIT 10"));
    $hasToken = trim($cfg['mcp_notify_token']) !== '';
    unset($cfg['mcp_notify_token']);
    return ['url' => mcp_endpoint_url(), 'clients' => $clients, 'tools' => array_map(fn($n, $t) => ['name' => $n, 'label' => $t['label'], 'write' => !$t['annotations']['readOnlyHint']], array_keys($catalog), $catalog),
        'settings' => $cfg + ['has_notify_token' => $hasToken], 'calls' => $calls, 'notices' => $notices, 'pix_online' => store_payment_options(store_settings())['online']['pix']];
}

function mcp_admin_save_settings(array $d): never {
    $save = [];
    foreach (array_keys(MCP_CONFIG_DEFAULTS) as $k) if (isset($d[$k]) && is_scalar($d[$k])) $save[$k] = trim((string)$d[$k]);
    if (($save['mcp_notify_token'] ?? null) === '') unset($save['mcp_notify_token']); // vazio = manter
    if (!empty($d['clear_notify_token'])) $save['mcp_notify_token'] = '';
    foreach (['mcp_simple_names', 'mcp_qr_image', 'mcp_notify_enabled'] as $k) if (isset($save[$k])) $save[$k] = $save[$k] === '1' ? '1' : '0';
    if (isset($save['mcp_cancel_until']) && !isset(MCP_CANCEL_STATUSES[$save['mcp_cancel_until']])) fail('Regra de cancelamento inválida.', 422);
    if (($save['mcp_pix_email'] ?? '') !== '' && !filter_var($save['mcp_pix_email'], FILTER_VALIDATE_EMAIL)) fail('E-mail do Pix inválido.', 422);
    foreach (['mcp_header_conversation', 'mcp_header_phone'] as $k) if (isset($save[$k])) {
        if ($save[$k] === '') $save[$k] = MCP_CONFIG_DEFAULTS[$k];
        if (!preg_match('/^X-[A-Za-z0-9-]{2,60}$/', $save[$k])) fail('O nome do cabeçalho precisa começar com X- e ter só letras, números e hífen.', 422);
    }
    if (mb_strlen($save['mcp_extra_instructions'] ?? '') > 3000) fail('As orientações podem ter até 3.000 caracteres.', 422);
    if (($save['mcp_notify_url'] ?? '') !== '' && (!filter_var($save['mcp_notify_url'], FILTER_VALIDATE_URL) || (!str_starts_with($save['mcp_notify_url'], 'https://') && env_value('APP_ENV', 'development') === 'production'))) fail('A URL dos avisos precisa começar com https://.', 422);
    if (($save['mcp_notify_enabled'] ?? '') === '1' && ($save['mcp_notify_url'] ?? mcp_config()['mcp_notify_url']) === '') fail('Informe a URL que recebe os avisos.', 422);
    if (!$save) fail('Nenhum campo válido.', 422);
    $pdo = db(); $before = mcp_config();
    $sel = $pdo->prepare('SELECT id FROM settings WHERE tenant_id=? AND setting_key=?');
    $upd = $pdo->prepare('UPDATE settings SET setting_value=?, updated_at=? WHERE tenant_id=? AND setting_key=?');
    $ins = $pdo->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,0,?)');
    foreach ($save as $k => $v) { $sel->execute([tid(), $k]); if ($sel->fetchColumn()) $upd->execute([$v, now_utc(), tid(), $k]); else $ins->execute([tid(), $k, $v, now_utc()]); }
    $hide = fn(array $a) => array_replace($a, array_intersect_key(['mcp_notify_token' => '(alterado)'], $a));
    audit('update', 'mcp_settings', null, $hide(array_intersect_key($before, $save)), $hide($save), 'panel');
    ok(mcp_admin_view());
}
