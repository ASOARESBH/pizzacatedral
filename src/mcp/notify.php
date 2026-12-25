<?php
declare(strict_types=1);
/**
 * Avisos ao cliente que pediu pelo WhatsApp (Pix aprovado, pronto, a caminho, entregue, cancelado).
 * O MCP não permite que a loja comece a conversa, então o aviso sai como webhook assinado para o hub, na hora,
 * com o texto pronto e o identificador da conversa. Sem URL configurada, o agente responde quando o cliente perguntar.
 */

const MCP_NOTIFY_EVENTS = ['payment.approved', 'order.ready', 'order.out-for-delivery', 'order.delivered', 'order.cancelled'];

function mcp_notify_text(string $event, array $order, bool $pickup): string {
    $n = '#' . $order['id'];
    return match ($event) {
        'payment.approved' => "Recebemos o seu Pix! O pedido $n está pago e já vai para a cozinha.",
        'order.ready' => $pickup ? "Seu pedido $n está pronto! Pode vir buscar." : "Seu pedido $n ficou pronto e sai para entrega em instantes.",
        'order.out-for-delivery' => "Seu pedido $n está a caminho!",
        'order.delivered' => $pickup ? "Pedido $n retirado. Bom apetite!" : "Seu pedido $n chegou. Bom apetite!",
        'order.cancelled' => "Seu pedido $n foi cancelado. Se tiver dúvida, é só responder aqui.",
        default => '',
    };
}

/** Chamado por enqueue_webhook() a cada evento de pedido. Nunca interrompe a operação da loja. */
function mcp_notify_event(string $event, array $payload): void {
    if (!in_array($event, MCP_NOTIFY_EVENTS, true) || empty($payload['order_id'])) return;
    if ($event === 'order.cancelled' && !empty($GLOBALS['__stateless'])) return; // o próprio agente cancelou e já respondeu
    try {
        $cfg = mcp_config();
        if ($cfg['mcp_notify_enabled'] !== '1' || trim($cfg['mcp_notify_url']) === '') return;
        mcp_schema();
        $s = db()->prepare('SELECT o.id, o.external_order_id, o.status, o.total, o.delivery_address, c.phone, c.name, m.conversa_id FROM mcp_orders m JOIN orders o ON o.id=m.order_id AND o.tenant_id=m.tenant_id LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id WHERE m.tenant_id=? AND m.order_id=?');
        $s->execute([tid(), (int)$payload['order_id']]);
        $o = $s->fetch();
        if (!$o) return; // pedido do site ou do balcão
        $pickup = (json_decode((string)$o['delivery_address'], true)['fulfillment'] ?? '') === 'pickup';
        $code = substr((string)$o['external_order_id'], 5);
        mcp_notify_send($event, ['event' => $event, 'conversa' => $o['conversa_id'], 'telefone' => '55' . phone_key($o['phone']), 'nome' => mcp_first_name((string)$o['name']), 'pedido' => (int)$o['id'], 'codigo' => $code, 'status' => $o['status'],
            'texto' => mcp_notify_text($event, $o, $pickup), 'link' => mcp_order_url($code), 'enviado_em' => gmdate(DATE_ATOM)]);
    } catch (Throwable $e) { log_debug('mcp', 'Falha ao preparar aviso de WhatsApp', ['event' => $event, 'error' => $e->getMessage()]); }
}

/** Coloca o aviso na fila e envia assim que a requisição atual terminar. */
function mcp_notify_send(string $event, array $payload, bool $now = false): int {
    db()->prepare('INSERT INTO webhooks(tenant_id,direction,event,payload,status,retry_count,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([tid(), 'outbound', 'whatsapp.' . $event, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'pending', 0, now_utc(), now_utc()]);
    $id = (int)db()->lastInsertId();
    if (!$now) webhook_deliver_soon($id);
    return $id;
}
