<?php
declare(strict_types=1);
/**
 * Servidor MCP (Model Context Protocol) da loja: POST /api/v1/mcp, JSON-RPC 2.0 sobre Streamable HTTP, sem sessão HTTP.
 * Atende clientes da versão 2026-07-28 (sem handshake, _meta por requisição) e das versões anteriores (initialize).
 * A loja vem do token; tenant_id enviado nos argumentos é ignorado.
 */

const MCP_MODERN_VERSIONS = ['2026-07-28'];
const MCP_LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const MCP_SERVER_VERSION = '1.0.0';
const MCP_META = 'io.modelcontextprotocol/';

function mcp_route(): never {
    $GLOBALS['__stateless'] = true;
    header('Cache-Control: no-store');
    header('X-LiteSpeed-Cache-Control: no-cache');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if (env_value('APP_ENV', 'development') === 'production' && !$https) mcp_http(403, mcp_rpc_error(null, -32000, 'Use HTTPS para acessar o servidor MCP.'));
    if (method() !== 'POST') { header('Allow: POST'); mcp_http(405, mcp_rpc_error(null, -32000, 'Use POST. Este servidor não abre canal de eventos (GET).')); }

    mcp_schema();
    $client = mcp_authenticate();
    if (!$client) {
        // Freia tentativas de adivinhar o token pelo IP; chamadas válidas não entram nesta conta.
        $r = capture_response(function () { rate_limit('mcp-auth:' . client_ip(), 30); ok(); });
        header('WWW-Authenticate: Bearer realm="mcp"');
        mcp_http($r['ok'] ? 401 : 429, mcp_rpc_error(null, -32001, 'Token ausente, inválido ou desativado.', ['error_code' => 'AUTH_INVALID']));
    }

    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body) || !$body) mcp_http(400, mcp_rpc_error(null, -32700, 'JSON inválido.'));
    if (array_is_list($body)) { // lote (versões antigas do protocolo)
        if (count($body) > 20) mcp_http(400, mcp_rpc_error(null, -32600, 'Lote grande demais.'));
        $out = array_values(array_filter(array_map(fn($m) => mcp_handle($client, is_array($m) ? $m : [])[1], $body)));
        $out ? mcp_http(200, $out) : mcp_http(202, null);
    }
    [$status, $response] = mcp_handle($client, $body);
    mcp_http($status, $response);
}

function mcp_http(int $status, ?array $body): never {
    http_response_code($status);
    header('X-Request-Id: ' . request_id());
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }
    exit;
}

function mcp_rpc_error(mixed $id, int $code, string $message, ?array $data = null): array {
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data ? ['data' => $data] : [])];
}

/** Trata uma mensagem. Retorna [status HTTP, resposta ou null quando é notificação]. */
function mcp_handle(array $client, array $m): array {
    $id = $m['id'] ?? null; $name = $m['method'] ?? null;
    if (($m['jsonrpc'] ?? '') !== '2.0' || !is_string($name) || (isset($m['params']) && !is_array($m['params'])) || !(is_null($id) || is_string($id) || is_int($id) || is_float($id))) {
        return isset($m['result']) || isset($m['error']) ? [202, null] : [400, mcp_rpc_error(null, -32600, 'Requisição inválida.')];
    }
    if (!array_key_exists('id', $m)) return [202, null]; // notificação: só confirma
    $params = $m['params'] ?? [];
    $version = $params['_meta'][MCP_META . 'protocolVersion'] ?? null;
    $modern = $version !== null;
    try {
        if ($modern) {
            $header = (string)($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '');
            $methodHeader = (string)($_SERVER['HTTP_MCP_METHOD'] ?? '');
            if (!in_array($version, MCP_MODERN_VERSIONS, true)) throw new McpRpcError(-32022, 'Unsupported protocol version', 400, ['supported' => [...MCP_MODERN_VERSIONS, ...MCP_LEGACY_VERSIONS], 'requested' => $version]);
            if (($header !== '' && $header !== $version) || ($methodHeader !== '' && $methodHeader !== $name)) throw new McpRpcError(-32020, 'Header mismatch', 400);
        }
        $result = mcp_dispatch($client, $name, $params);
        if ($modern) {
            $result = ['resultType' => 'complete'] + $result;
            $result['_meta'] = ($result['_meta'] ?? []) + [MCP_META . 'serverInfo' => mcp_server_info()];
            if (in_array($name, ['server/discover', 'tools/list', 'prompts/list', 'resources/list', 'resources/read', 'resources/templates/list'], true)) $result += ['ttlMs' => $name === 'resources/read' ? 0 : 300000, 'cacheScope' => 'private'];
        }
        return [200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]];
    } catch (McpRpcError $e) {
        return [$modern && $e->rpc === -32601 ? 404 : $e->http, mcp_rpc_error($id, $e->rpc, $e->getMessage(), $e->data)];
    } catch (McpError $e) { // fora de tools/call (ex.: limite em tools/list)
        return [$e->http() === 429 ? 429 : 200, mcp_rpc_error($id, MCP_ERRORS[$e->errorCode]['rpc'], $e->getMessage(), ['error_code' => $e->errorCode] + $e->extra)];
    } catch (Throwable $e) {
        mcp_register_failure($client);
        log_debug('mcp', 'Erro não tratado', ['method' => $name, 'error' => $e->getMessage(), 'trace' => substr($e->getTraceAsString(), 0, 1500)]);
        return [200, mcp_rpc_error($id, -32603, 'Estamos com instabilidade no sistema da loja.', ['error_code' => 'INTERNAL', 'request_id' => request_id()])];
    }
}

function mcp_server_info(): array { return ['name' => 'pizza-catedral-mcp', 'title' => 'Pedidos ' . current_tenant()['name'], 'version' => MCP_SERVER_VERSION]; }

function mcp_dispatch(array $client, string $method, array $p): array {
    $capabilities = ['tools' => ['listChanged' => false], 'resources' => ['listChanged' => false], 'prompts' => ['listChanged' => false]];
    if ($method !== 'tools/call') mcp_check_rate($client); // em tools/call o limite volta como resultado da ferramenta
    switch ($method) {
        case 'initialize':
            $asked = (string)($p['protocolVersion'] ?? '');
            return ['protocolVersion' => in_array($asked, MCP_LEGACY_VERSIONS, true) ? $asked : MCP_LEGACY_VERSIONS[0], 'capabilities' => $capabilities, 'serverInfo' => mcp_server_info(), 'instructions' => mcp_instructions()];
        case 'server/discover':
            return ['supportedVersions' => [...MCP_MODERN_VERSIONS, ...MCP_LEGACY_VERSIONS], 'capabilities' => $capabilities, 'instructions' => mcp_instructions()];
        case 'ping': return ['_meta' => ['ok' => true]];
        case 'tools/list': return mcp_tools_list($client);
        case 'tools/call': return mcp_tools_call($client, $p);
        case 'resources/list': return ['resources' => isset(mcp_tools_for($client)['cardapio.listar']) ? [['uri' => 'cardapio://atual', 'name' => 'cardapio', 'title' => 'Cardápio atual', 'description' => 'Produtos, tamanhos e preços disponíveis agora.', 'mimeType' => 'application/json']] : []];
        case 'resources/templates/list': return ['resourceTemplates' => isset(mcp_tools_for($client)['pedido.status']) ? [['uriTemplate' => 'pedido://{codigo}', 'name' => 'pedido', 'title' => 'Situação do pedido', 'description' => 'Situação de um pedido da loja pelo código de 8 letras e números.', 'mimeType' => 'application/json']] : []];
        case 'resources/read': return mcp_resource_read($client, (string)($p['uri'] ?? ''));
        case 'prompts/list':
            $prompts = mcp_prompts();
            return ['prompts' => array_map(fn($n, $x) => ['name' => $n, 'description' => $x['description']], array_keys($prompts), $prompts)];
        case 'prompts/get':
            $x = mcp_prompts()[(string)($p['name'] ?? '')] ?? throw new McpRpcError(-32602, 'Prompt não encontrado.');
            return ['description' => $x['description'], 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $x['text']]]]];
    }
    throw new McpRpcError(-32601, "Método não suportado: $method");
}

function mcp_tools_list(array $client): array {
    $simple = mcp_config()['mcp_simple_names'] === '1';
    $tools = [];
    foreach (mcp_tools_for($client) as $name => $t) {
        if ($simple) foreach ($t['inputSchema']['properties'] as $k => $_) unset($t['inputSchema']['properties'][$k]['const']); // alguns modelos recusam "const"
        $tools[] = ['name' => $simple ? str_replace('.', '_', $name) : $name] + array_intersect_key($t, array_flip(['title', 'description', 'inputSchema', 'outputSchema', 'annotations']));
    }
    return ['tools' => $tools, '_meta' => ['schema_hash' => hash('sha256', json_encode($tools))]];
}

function mcp_resource_read(array $client, string $uri): array {
    $allowed = mcp_tools_for($client); $data = null;
    if ($uri === 'cardapio://atual' && isset($allowed['cardapio.listar'])) $data = mcp_menu_data();
    elseif (preg_match('#^pedido://([A-Za-z0-9]{8})$#', $uri, $m) && isset($allowed['pedido.status'])) {
        try { [, $data] = mcp_order_status_data(mcp_find_order(['session' => null], $m[1])); } catch (McpError $e) { /* não encontrado */ }
    }
    if ($data === null) throw new McpRpcError(-32602, 'Recurso não encontrado.', 200, ['uri' => $uri]);
    return ['contents' => [['uri' => $uri, 'mimeType' => 'application/json', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]];
}

/** Executa a ferramenta. Todo erro vira resultado com isError e fica no registro de chamadas. */
function mcp_tools_call(array $client, array $p): array {
    $start = microtime(true);
    $name = mcp_tool_resolve((string)($p['name'] ?? ''));
    $args = is_array($p['arguments'] ?? null) ? $p['arguments'] : [];
    $tool = mcp_tools_for($client)[$name] ?? null;
    if (!$tool) throw new McpRpcError(-32602, 'Ferramenta desconhecida ou não liberada para esta conexão: ' . safe_string($p['name'] ?? '', 80));
    $error = null; $conversa = is_scalar($args['conversa'] ?? null) ? safe_string($args['conversa'], 120) : '';
    try {
        mcp_check_rate($client);
        mcp_check_circuit($client);
        if (current_tenant()['status'] !== 'active') throw new McpError('STORE_CLOSED', 'A loja está temporariamente indisponível.', ['next_open' => null]);
        // Quando o hub manda a conversa no cabeçalho, o argumento deixa de ser obrigatório.
        $ctx = mcp_context($client, $args);
        $conversa = $ctx['conversa'];
        if ($conversa !== '') $args['conversa'] = $conversa;
        $result = ($tool['handler'])($ctx, mcp_validate($tool['inputSchema'], $args));
    } catch (McpError $e) { $error = $e; }
    catch (Throwable $e) {
        mcp_register_failure($client);
        log_debug('mcp', 'Erro não tratado', ['tool' => $name, 'error' => $e->getMessage(), 'trace' => substr($e->getTraceAsString(), 0, 1500)]);
        $error = mcp_internal_error();
    }
    mcp_log_call($client, $name, $conversa, (int)round((microtime(true) - $start) * 1000), $error);
    return $error ? $error->toResult() : $result;
}

/** Registro da chamada (sem os argumentos, que têm dados pessoais). Aparece no painel em Integrações. */
function mcp_log_call(array $client, string $tool, string $conversa, int $ms, ?McpError $error): void {
    $ctx = ['mcp_client_id' => (int)$client['id'], 'tenant_id' => tid(), 'conversa' => $conversa, 'tool' => $tool, 'duration_ms' => $ms, 'error_code' => $error?->errorCode];
    log_debug('mcp', 'Chamada de ferramenta', $ctx);
    try {
        db()->prepare('INSERT INTO integration_logs(tenant_id,direction,endpoint,method,request_payload,response_payload,status,external_id,error,retry_count,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([tid(), 'inbound', 'mcp:' . $tool, 'tools/call', json_encode(['mcp_client_id' => (int)$client['id'], 'conexao' => $client['name'], 'duration_ms' => $ms], JSON_UNESCAPED_UNICODE), json_encode(['request_id' => request_id()]),
                $error ? $error->http() : 200, $conversa ?: null, $error?->errorCode, 0, now_utc()]);
    } catch (Throwable $e) { log_debug('mcp', 'Falha ao registrar chamada', ['error' => $e->getMessage()]); }
}
