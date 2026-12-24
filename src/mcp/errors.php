<?php
declare(strict_types=1);
/**
 * Erros do servidor MCP. Erro de negócio volta como resultado da ferramenta (isError: true), com um texto em
 * português que o agente pode repassar ao cliente e structuredContent.error_code para o agente decidir.
 */

/** rpc = código numérico citado no roteiro do agente; http = valor gravado no registro de chamadas. */
const MCP_ERRORS = [
    'AUTH_INVALID' => ['rpc' => -32001, 'http' => 401, 'retryable' => false],
    'TENANT_MISMATCH' => ['rpc' => -32003, 'http' => 403, 'retryable' => false],
    'RATE_LIMITED' => ['rpc' => -32005, 'http' => 429, 'retryable' => true],
    'CIRCUIT_OPEN' => ['rpc' => -32004, 'http' => 503, 'retryable' => true],
    'STORE_CLOSED' => ['rpc' => -32010, 'http' => 423, 'retryable' => false],
    'OUT_OF_AREA' => ['rpc' => -32011, 'http' => 422, 'retryable' => false],
    'BELOW_MINIMUM' => ['rpc' => -32012, 'http' => 422, 'retryable' => false],
    'INVALID_ARGS' => ['rpc' => -32602, 'http' => 422, 'retryable' => true],
    'NOT_FOUND' => ['rpc' => -32013, 'http' => 404, 'retryable' => false],
    'CANCEL_NOT_ALLOWED' => ['rpc' => -32014, 'http' => 409, 'retryable' => false],
    'INTERNAL' => ['rpc' => -32004, 'http' => 500, 'retryable' => true],
];

final class McpError extends RuntimeException {
    public function __construct(public readonly string $errorCode, string $message, public readonly array $extra = []) { parent::__construct($message); }
    public function http(): int { return MCP_ERRORS[$this->errorCode]['http']; }
    public function toResult(): array {
        $e = MCP_ERRORS[$this->errorCode];
        return ['isError' => true, 'content' => [['type' => 'text', 'text' => $this->getMessage()]],
            'structuredContent' => ['error_code' => $this->errorCode, 'code' => $e['rpc'], 'retryable' => $e['retryable'], 'request_id' => request_id()] + $this->extra];
    }
}

/** Erro do protocolo JSON-RPC (método desconhecido, parâmetros quebrados). */
final class McpRpcError extends RuntimeException {
    public function __construct(public readonly int $rpc, string $message, public readonly int $http = 200, public readonly ?array $data = null) { parent::__construct($message); }
}

/** Converte uma recusa das regras da loja (capture_response) no erro MCP correspondente. */
function mcp_error_from_store(array $r): McpError {
    if ($r['status'] === 429) return new McpError('RATE_LIMITED', 'Um instante, estou com muitos atendimentos agora. Já continuo.', ['retry_after' => 60]);
    if ($r['status'] === 423) return mcp_closed_error();
    if ($r['status'] >= 500) return mcp_internal_error();
    $code = (string)($r['details']['error_code'] ?? '');
    $extra = array_intersect_key($r['details'], array_flip(['field', 'minimum_order', 'product_id', 'size']));
    return new McpError(isset(MCP_ERRORS[$code]) ? $code : ($r['status'] === 404 ? 'NOT_FOUND' : 'INVALID_ARGS'), $r['message'], $extra);
}

function mcp_closed_error(): McpError {
    $s = store_settings();
    $h = store_hours_status($s);
    if (!store_flag($s, 'store_open', true)) return new McpError('STORE_CLOSED', ($s['closed_message'] ?? '') ?: 'A loja está fechada no momento.', ['next_open' => null]);
    return new McpError('STORE_CLOSED', $h['message'] . ' Quer ver o cardápio enquanto isso?', ['next_open' => $h['next_open_at'] ?? null]);
}

function mcp_internal_error(): McpError {
    return new McpError('INTERNAL', 'Estamos com instabilidade no sistema da loja. Você também pode pedir pelo site: ' . mcp_store_url(), ['store_url' => mcp_store_url()]);
}
