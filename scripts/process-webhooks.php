<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/bootstrap.php';

// Multi-tenant: cada loja tem a sua URL e o seu segredo de webhook (tabela tenants)
$s = db()->prepare("SELECT id FROM webhooks WHERE direction='outbound' AND (status IN ('pending','retry') OR (status='sending' AND updated_at<?)) AND retry_count < ? ORDER BY id ASC LIMIT 50");
$s->execute([gmdate('Y-m-d H:i:s', time() - 300), WEBHOOK_MAX_ATTEMPTS]);
$ids = $s->fetchAll(PDO::FETCH_COLUMN);
if (!$ids) { echo "Nenhum webhook pendente.\n"; exit; }
foreach ($ids as $id) webhook_deliver((int)$id, (int)env_value('SITE_WEBHOOK_TIMEOUT', '8'));
