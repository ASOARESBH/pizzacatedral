<?php
declare(strict_types=1);
/**
 * Financeiro: relatórios de vendas, despesas e conciliação por dia, semana, mês ou período.
 *
 *   GET    finance/report?period=day|week|month|custom&date=Y-m-d[&from=Y-m-d&to=Y-m-d][&format=csv&section=summary|sales|expenses|reconciliation]
 *   POST   finance/expenses            {expense_date, category, description, supplier, amount, payment_method, status, notes}
 *   PUT    finance/expenses/{id}       mesmos campos
 *   DELETE finance/expenses/{id}       arquiva (active=0)
 *   PUT    finance/reconciliation      {date, method, counted, notes}   valor conferido (caixa, maquininha, extrato) de um dia e forma de pagamento
 *
 * Regras (as mesmas da Visão geral): datas do banco em UTC; o dia de operação vira às 04h no fuso da loja
 * (business_day); vendas = revenue_order_condition (sem cancelados e sem Pix/cartão online não pago).
 * Despesas têm data local (DATE). A conciliação compara o vendido em cada forma de pagamento com o valor conferido.
 * O mesmo relatório traz entregas (custo x taxas cobradas), maquininha (cartão presencial, taxa em PUT finance/card-fee),
 * produtividade e valor dos entregadores (entregas concluídas pela hora da entrega) e produtos vendidos.
 */

const FINANCE_ORIGINS = ['online' => 'Loja online', 'whatsapp' => 'WhatsApp (agente)', 'manual' => 'Pedido manual (balcão/telefone)'];
const FINANCE_METHODS = [
    'cash' => 'Dinheiro', 'card' => 'Cartão (maquininha)', 'pix' => 'Pix na entrega/balcão',
    'mp_pix' => 'Pix online (Mercado Pago)', 'mp_card' => 'Cartão online (Mercado Pago)', 'payment_link' => 'Link de pagamento',
];
const FINANCE_EXPENSE_METHODS = ['cash' => 'Dinheiro', 'pix' => 'Pix', 'card' => 'Cartão', 'boleto' => 'Boleto', 'transfer' => 'Transferência', 'other' => 'Outro'];
const FINANCE_EXPENSE_CATEGORIES = ['Insumos', 'Embalagens', 'Bebidas', 'Aluguel', 'Energia, água e gás', 'Salários e diárias', 'Entregadores', 'Marketing', 'Taxas e impostos', 'Manutenção', 'Equipamentos', 'Outros'];

function finance_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    try { $pdo->query('SELECT id FROM expenses LIMIT 0'); $pdo->query('SELECT id FROM finance_reconciliations LIMIT 0'); return; }
    catch (Throwable $e) { /* cria abaixo */ }
    $sqlite = strtolower((string)env_value('DB_DRIVER', 'sqlite')) === 'sqlite';
    if ($sqlite) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS expenses (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, expense_date TEXT NOT NULL, category TEXT NOT NULL, description TEXT NOT NULL, supplier TEXT, amount REAL NOT NULL DEFAULT 0, payment_method TEXT, status TEXT NOT NULL DEFAULT \'paid\', notes TEXT, active INTEGER NOT NULL DEFAULT 1, created_by INTEGER, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_expenses_tenant_date ON expenses(tenant_id, expense_date)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS finance_reconciliations (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, business_date TEXT NOT NULL, method TEXT NOT NULL, counted REAL NOT NULL DEFAULT 0, notes TEXT, updated_by INTEGER, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(tenant_id, business_date, method))');
    } else {
        $pdo->exec('CREATE TABLE IF NOT EXISTS expenses (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, expense_date DATE NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(255) NOT NULL, supplier VARCHAR(180) NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, payment_method VARCHAR(30) NULL, status VARCHAR(20) NOT NULL DEFAULT \'paid\', notes TEXT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX idx_expenses_tenant_date (tenant_id, expense_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS finance_reconciliations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, business_date DATE NOT NULL, method VARCHAR(40) NOT NULL, counted DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NULL, updated_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uq_fin_rec (tenant_id, business_date, method)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
    log_debug('finance', 'Tabelas do financeiro criadas');
}

function finance_routes(array $segments): never {
    require_permission('finance.view');
    finance_schema();
    $action = $segments[1] ?? '';
    $id = isset($segments[2]) && ctype_digit($segments[2]) ? (int)$segments[2] : null;
    if ($action === 'report' && method() === 'GET') finance_report();
    if ($action === 'expenses') {
        if (method() === 'POST' && !$id) finance_expense_save(null, request_json());
        if ($id && in_array(method(), ['PUT', 'PATCH'], true)) finance_expense_save($id, request_json());
        if ($id && method() === 'DELETE') {
            $s = db()->prepare('UPDATE expenses SET active=0, updated_at=? WHERE id=? AND tenant_id=? AND active=1'); $s->execute([now_utc(), $id, tid()]);
            if (!$s->rowCount()) fail('Despesa não encontrada.', 404);
            audit('archive', 'expense', $id, [], [], 'panel'); ok(['id' => $id]);
        }
    }
    if ($action === 'reconciliation' && in_array(method(), ['POST', 'PUT'], true)) finance_reconciliation_save(request_json());
    if ($action === 'card-fee' && in_array(method(), ['POST', 'PUT'], true)) finance_card_fee_save(request_json());
    fail('Rota do financeiro inválida.', 404);
}

/* ---------- Período ---------- */

function finance_valid_date(mixed $v): ?string {
    $v = (string)$v;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}

/** Período pedido → datas locais (dias de operação) e intervalo UTC [start, end). */
function finance_period(array $q): array {
    $period = in_array($q['period'] ?? '', ['day', 'week', 'month', 'custom'], true) ? $q['period'] : 'day';
    $ref = new DateTimeImmutable(finance_valid_date($q['date'] ?? '') ?? business_day()['date']);
    if ($period === 'week') { $from = $ref->modify('-' . ((int)$ref->format('N') - 1) . ' days'); $to = $from->modify('+6 days'); }
    elseif ($period === 'month') { $from = $ref->modify('first day of this month'); $to = $ref->modify('last day of this month'); }
    elseif ($period === 'custom') {
        $f = finance_valid_date($q['from'] ?? ''); $t = finance_valid_date($q['to'] ?? '');
        if (!$f || !$t) fail('Informe as datas inicial e final do período.', 422);
        $from = new DateTimeImmutable($f); $to = new DateTimeImmutable($t);
        if ($to < $from) [$from, $to] = [$to, $from];
        if ($from->diff($to)->days > 366) fail('O período pode ter no máximo 1 ano.', 422);
    } else { $from = $ref; $to = $ref; }
    $tz = new DateTimeZone(date_default_timezone_get());
    $edge = fn(DateTimeImmutable $d) => gmdate('Y-m-d H:i:s', (new DateTimeImmutable($d->format('Y-m-d') . sprintf(' %02d:00:00', BUSINESS_DAY_CUTOFF_HOUR), $tz))->getTimestamp());
    return ['period' => $period, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'start' => $edge($from), 'end' => $edge($to->modify('+1 day')), 'cutoff_hour' => BUSINESS_DAY_CUTOFF_HOUR];
}

function finance_method_label(?string $m): string { $m = (string)$m; return FINANCE_METHODS[$m] ?? ($m !== '' ? $m : 'Não informado'); }

/* ---------- Relatório ---------- */

function finance_report_data(array $p): array {
    $t = tid();
    $rev = revenue_order_condition('o');
    $s = db()->prepare("SELECT o.id, o.created_at, o.status, o.subtotal, o.discount, o.delivery_fee, o.total, o.payment_method, o.payment_status, o.source, c.name customer_name,
            CASE WHEN $rev THEN 1 ELSE 0 END is_revenue
        FROM orders o LEFT JOIN customers c ON c.id=o.customer_id AND c.tenant_id=o.tenant_id
        WHERE o.tenant_id=? AND o.created_at>=? AND o.created_at<? ORDER BY o.created_at, o.id");
    $s->execute([$t, $p['start'], $p['end']]);
    $orders = $s->fetchAll();

    $sum = ['orders' => 0, 'revenue' => 0.0, 'products' => 0.0, 'delivery_fees' => 0.0, 'discounts' => 0.0, 'received' => 0.0, 'to_receive' => 0.0, 'cancelled_orders' => 0, 'cancelled_value' => 0.0, 'not_completed_orders' => 0, 'not_completed_value' => 0.0];
    $byMethod = []; $byOrigin = []; $byDay = []; $sales = []; $pending = []; $recExpected = [];
    for ($d = new DateTimeImmutable($p['from']); $d->format('Y-m-d') <= $p['to']; $d = $d->modify('+1 day')) $byDay[$d->format('Y-m-d')] = ['day' => $d->format('Y-m-d'), 'orders' => 0, 'revenue' => 0.0, 'expenses' => 0.0];

    foreach ($orders as $o) {
        $total = (float)$o['total']; $day = business_date_of((string)$o['created_at']);
        $paid = ($o['payment_status'] ?? '') === 'paid';
        $origin = in_array($o['source'] ?? '', ['manual', 'whatsapp'], true) ? $o['source'] : 'online';
        $row = ['id' => (int)$o['id'], 'day' => $day, 'created_at' => $o['created_at'], 'customer' => (string)($o['customer_name'] ?? ''), 'origin' => $origin,
            'status' => $o['status'], 'payment_method' => (string)$o['payment_method'], 'payment_label' => finance_method_label($o['payment_method']), 'payment_status' => (string)$o['payment_status'],
            'subtotal' => money($o['subtotal']), 'discount' => money($o['discount']), 'delivery_fee' => money($o['delivery_fee']), 'total' => money($total), 'counts' => (bool)$o['is_revenue']];
        $sales[] = $row;
        if ($o['status'] === 'cancelled') { $sum['cancelled_orders']++; $sum['cancelled_value'] += $total; continue; }
        if (!(int)$o['is_revenue']) { $sum['not_completed_orders']++; $sum['not_completed_value'] += $total; continue; }
        $sum['orders']++; $sum['revenue'] += $total; $sum['products'] += (float)$o['subtotal']; $sum['delivery_fees'] += (float)$o['delivery_fee']; $sum['discounts'] += (float)$o['discount'];
        if ($paid) $sum['received'] += $total; else $sum['to_receive'] += $total;
        $m = (string)$o['payment_method'];
        $byMethod[$m] ??= ['method' => $m, 'label' => finance_method_label($m), 'orders' => 0, 'total' => 0.0, 'received' => 0.0, 'to_receive' => 0.0];
        $byMethod[$m]['orders']++; $byMethod[$m]['total'] += $total; if ($paid) $byMethod[$m]['received'] += $total; else $byMethod[$m]['to_receive'] += $total;
        $byOrigin[$origin] ??= ['origin' => $origin, 'label' => FINANCE_ORIGINS[$origin], 'orders' => 0, 'total' => 0.0];
        $byOrigin[$origin]['orders']++; $byOrigin[$origin]['total'] += $total;
        if (isset($byDay[$day])) { $byDay[$day]['orders']++; $byDay[$day]['revenue'] += $total; }
        $k = $day . '|' . $m;
        $recExpected[$k] ??= ['day' => $day, 'method' => $m, 'label' => finance_method_label($m), 'orders' => 0, 'expected' => 0.0, 'system_paid' => 0.0];
        $recExpected[$k]['orders']++; $recExpected[$k]['expected'] += $total; if ($paid) $recExpected[$k]['system_paid'] += $total;
        if (!$paid) $pending[] = $row;
    }

    // Despesas (data local)
    $e = db()->prepare('SELECT id, expense_date, category, description, supplier, amount, payment_method, status, notes FROM expenses WHERE tenant_id=? AND active=1 AND expense_date>=? AND expense_date<=? ORDER BY expense_date, id');
    $e->execute([$t, $p['from'], $p['to']]);
    $expenses = []; $expSum = ['total' => 0.0, 'paid' => 0.0, 'pending' => 0.0, 'count' => 0]; $byCategory = [];
    foreach ($e->fetchAll() as $x) {
        $amount = (float)$x['amount']; $date = substr((string)$x['expense_date'], 0, 10);
        $expenses[] = ['id' => (int)$x['id'], 'expense_date' => $date, 'category' => $x['category'], 'description' => $x['description'], 'supplier' => (string)$x['supplier'], 'amount' => money($amount),
            'payment_method' => (string)$x['payment_method'], 'payment_label' => FINANCE_EXPENSE_METHODS[$x['payment_method']] ?? (string)$x['payment_method'], 'status' => $x['status'], 'notes' => (string)$x['notes']];
        $expSum['count']++; $expSum['total'] += $amount; if ($x['status'] === 'pending') $expSum['pending'] += $amount; else $expSum['paid'] += $amount;
        $byCategory[$x['category']] ??= ['category' => $x['category'], 'count' => 0, 'total' => 0.0];
        $byCategory[$x['category']]['count']++; $byCategory[$x['category']]['total'] += $amount;
        if (isset($byDay[$date])) $byDay[$date]['expenses'] += $amount;
    }

    // Conciliação: vendido x conferido, por dia e forma de pagamento
    $r = db()->prepare('SELECT business_date, method, counted, notes, updated_at FROM finance_reconciliations WHERE tenant_id=? AND business_date>=? AND business_date<=?');
    $r->execute([$t, $p['from'], $p['to']]);
    foreach ($r->fetchAll() as $x) {
        $day = substr((string)$x['business_date'], 0, 10); $k = $day . '|' . $x['method'];
        $recExpected[$k] ??= ['day' => $day, 'method' => $x['method'], 'label' => finance_method_label($x['method']), 'orders' => 0, 'expected' => 0.0, 'system_paid' => 0.0];
        $recExpected[$k]['counted'] = (float)$x['counted']; $recExpected[$k]['notes'] = (string)$x['notes']; $recExpected[$k]['checked_at'] = $x['updated_at'];
    }
    $order = array_flip(array_keys(FINANCE_METHODS));
    uasort($recExpected, fn($a, $b) => [$a['day'], $order[$a['method']] ?? 99, $a['method']] <=> [$b['day'], $order[$b['method']] ?? 99, $b['method']]);
    $recSum = ['expected' => 0.0, 'counted' => 0.0, 'difference' => 0.0, 'checked' => 0, 'divergent' => 0, 'unchecked' => 0];
    $rec = [];
    foreach ($recExpected as $x) {
        $x['expected'] = money($x['expected']); $x['system_paid'] = money($x['system_paid']);
        $has = array_key_exists('counted', $x);
        $x['counted'] = $has ? money($x['counted']) : null; $x['notes'] ??= ''; $x['checked_at'] ??= null;
        $x['difference'] = $has ? money($x['counted'] - $x['expected']) : null;
        $x['state'] = !$has ? 'unchecked' : (abs($x['difference']) < 0.005 ? 'ok' : 'divergent');
        $recSum['expected'] += $x['expected'];
        if ($has) { $recSum['counted'] += $x['counted']; $recSum['difference'] += $x['difference']; $recSum['checked']++; }
        if ($x['state'] !== 'ok') $recSum[$x['state']]++;
        $rec[] = $x;
    }

    $round = fn(array $a) => array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $a);
    $sum = $round($sum); $sum['average_ticket'] = $sum['orders'] ? round($sum['revenue'] / $sum['orders'], 2) : 0;
    $expSum = $round($expSum);
    $result = round($sum['revenue'] - $expSum['total'], 2);
    usort($byMethod, fn($a, $b) => $b['total'] <=> $a['total']);
    usort($byCategory, fn($a, $b) => $b['total'] <=> $a['total']);
    return [
        'period' => $p,
        'summary' => $sum + ['expenses' => $expSum['total'], 'result' => $result, 'margin' => $sum['revenue'] > 0 ? round($result / $sum['revenue'] * 100, 1) : null],
        'sales' => ['by_method' => array_map($round, array_values($byMethod)), 'by_origin' => array_map($round, array_values($byOrigin)), 'orders' => $sales],
        'by_day' => array_map(fn($d) => $round($d + ['result' => $d['revenue'] - $d['expenses']]), array_values($byDay)),
        'expenses' => ['summary' => $expSum, 'by_category' => array_map($round, $byCategory), 'items' => $expenses, 'categories' => FINANCE_EXPENSE_CATEGORIES, 'methods' => FINANCE_EXPENSE_METHODS],
        'reconciliation' => ['summary' => $round($recSum), 'rows' => $rec, 'pending_payments' => $pending, 'methods' => FINANCE_METHODS],
    ];
}

function finance_report(): never {
    $p = finance_period($_GET);
    $data = finance_report_data($p);
    $data += finance_ops_data($p, $data);
    if (($_GET['format'] ?? '') === 'csv') finance_csv($data, (string)($_GET['section'] ?? 'summary'));
    ok($data);
}

function finance_csv(array $data, string $section): never {
    $p = $data['period'];
    $br = fn(?string $d) => $d ? implode('/', array_reverse(explode('-', substr($d, 0, 10)))) : '';
    $n = fn($v) => $v === null ? '' : number_format((float)$v, 2, ',', '');
    $local = fn(string $utc) => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m/Y H:i');
    $payStatus = ['paid' => 'Pago', 'pending' => 'Aguardando', 'on_delivery' => 'Na entrega', 'failed' => 'Recusado', 'refunded' => 'Estornado', 'review' => 'Conferir'];
    $rows = [];
    if ($section === 'sales') {
        $rows[] = ['Pedido', 'Dia de operação', 'Data/hora', 'Cliente', 'Origem', 'Situação', 'Forma de pagamento', 'Pagamento', 'Produtos', 'Desconto', 'Taxa de entrega', 'Total', 'Entra nas vendas'];
        foreach ($data['sales']['orders'] as $o) $rows[] = [$o['id'], $br($o['day']), $local($o['created_at']), $o['customer'], ['manual' => 'Manual', 'whatsapp' => 'WhatsApp'][$o['origin']] ?? 'Online', $o['status'], $o['payment_label'], $payStatus[$o['payment_status']] ?? $o['payment_status'], $n($o['subtotal']), $n($o['discount']), $n($o['delivery_fee']), $n($o['total']), $o['counts'] ? 'Sim' : 'Não'];
    } elseif ($section === 'expenses') {
        $rows[] = ['Data', 'Categoria', 'Descrição', 'Fornecedor', 'Forma de pagamento', 'Situação', 'Valor', 'Observações'];
        foreach ($data['expenses']['items'] as $x) $rows[] = [$br($x['expense_date']), $x['category'], $x['description'], $x['supplier'], $x['payment_label'], $x['status'] === 'pending' ? 'A pagar' : 'Pago', $n($x['amount']), $x['notes']];
    } elseif ($section === 'reconciliation') {
        $rows[] = ['Dia', 'Forma de pagamento', 'Pedidos', 'Vendido (esperado)', 'Com baixa no sistema', 'Conferido', 'Diferença', 'Situação', 'Observações'];
        foreach ($data['reconciliation']['rows'] as $x) $rows[] = [$br($x['day']), $x['label'], $x['orders'], $n($x['expected']), $n($x['system_paid']), $n($x['counted']), $n($x['difference']), ['ok' => 'Conferido', 'divergent' => 'Divergente', 'unchecked' => 'Não conferido'][$x['state']], $x['notes']];
        $rows[] = []; $rows[] = ['Pedidos sem baixa de pagamento'];
        $rows[] = ['Pedido', 'Dia', 'Cliente', 'Forma de pagamento', 'Pagamento', 'Total'];
        foreach ($data['reconciliation']['pending_payments'] as $o) $rows[] = [$o['id'], $br($o['day']), $o['customer'], $o['payment_label'], $payStatus[$o['payment_status']] ?? $o['payment_status'], $n($o['total'])];
    } elseif ($section === 'deliveries') {
        $x = $data['deliveries']['summary'];
        $rows[] = ['Despesas com entrega', $br($p['from']) . ($p['from'] !== $p['to'] ? ' a ' . $br($p['to']) : '')];
        foreach ([['Entregas concluídas', $x['deliveries']], ['Taxas cobradas dos clientes', $n($x['fees_charged'])], ['Pago aos entregadores', $n($x['driver_cost'])], ['Outras despesas com entrega', $n($x['other_expenses'])], ['Custo total', $n($x['total_cost'])], ['Custo médio por entrega', $n($x['avg_cost'])], ['Resultado (taxas - custo)', $n($x['result'])]] as $l) $rows[] = $l;
        $rows[] = []; $rows[] = ['Dia', 'Entregas', 'Taxas cobradas', 'Pago aos entregadores', 'Outras despesas', 'Resultado'];
        foreach ($data['deliveries']['by_day'] as $d) $rows[] = [$br($d['day']), $d['deliveries'], $n($d['fees_charged']), $n($d['driver_cost']), $n($d['other_expenses']), $n($d['result'])];
        $rows[] = []; $rows[] = ['Pedido', 'Dia', 'Entregue em', 'Entregador', 'Pagamento', 'Total do pedido', 'Taxa cobrada', 'Valor do entregador', 'TMA (min)'];
        foreach ($data['deliveries']['items'] as $d) $rows[] = [$d['order_id'], $br($d['day']), $local($d['delivered_at']), $d['driver'], $d['payment_label'], $n($d['total']), $n($d['delivery_fee']), $n($d['driver_fee']), $d['tma_min'] === null ? '' : str_replace('.', ',', (string)$d['tma_min'])];
    } elseif ($section === 'card') {
        $c = $data['card'];
        $rows[] = ['Maquininha de cartão', $br($p['from']) . ($p['from'] !== $p['to'] ? ' a ' . $br($p['to']) : ''), 'Taxa usada: ' . str_replace('.', ',', (string)$c['fee_percent']) . '%'];
        $rows[] = ['Dia', 'Pedidos', 'Vendido no cartão', 'Taxa estimada', 'Líquido estimado', 'Conferido na maquininha', 'Diferença'];
        foreach ($c['by_day'] as $d) $rows[] = [$br($d['day']), $d['orders'], $n($d['gross']), $n($d['fee']), $n($d['net']), $n($d['counted']), $n($d['difference'])];
        $rows[] = ['Total', $c['summary']['orders'], $n($c['summary']['gross']), $n($c['summary']['fee']), $n($c['summary']['net']), $n($c['summary']['counted']), ''];
        $rows[] = []; $rows[] = ['Pedido', 'Data/hora', 'Cliente', 'Origem', 'Total'];
        foreach ($c['orders'] as $o) $rows[] = [$o['id'], $local($o['created_at']), $o['customer'], ['manual' => 'Manual', 'whatsapp' => 'WhatsApp'][$o['origin']] ?? 'Online', $n($o['total'])];
    } elseif ($section === 'drivers') {
        $rows[] = ['Entregador', 'Entregas', 'Dias trabalhados', 'Entregas por dia', 'TMA médio (min)', 'Valor a pagar', 'Taxas cobradas dos clientes', 'Dinheiro recebido na entrega', 'Cartão na entrega', 'Pix na entrega'];
        foreach ($data['drivers']['rows'] as $d) $rows[] = [$d['name'], $d['deliveries'], $d['days_worked'], str_replace('.', ',', (string)$d['per_day']), $d['avg_tma_min'] === null ? '' : str_replace('.', ',', (string)$d['avg_tma_min']), $n($d['fees_to_pay']), $n($d['fees_charged']), $n($d['cash_collected']), $n($d['card_collected']), $n($d['pix_collected'])];
        $rows[] = []; $rows[] = ['Pedido', 'Dia', 'Entregue em', 'Entregador', 'Valor do entregador', 'TMA (min)'];
        foreach ($data['deliveries']['items'] as $d) $rows[] = [$d['order_id'], $br($d['day']), $local($d['delivered_at']), $d['driver'], $n($d['driver_fee']), $d['tma_min'] === null ? '' : str_replace('.', ',', (string)$d['tma_min'])];
    } elseif ($section === 'products') {
        $rows[] = ['Produto', 'Quantidade', 'Receita'];
        foreach ($data['products'] as $x) $rows[] = [$x['name'], $x['quantity'], $n($x['revenue'])];
    } else {
        $s = $data['summary']; $section = 'resumo';
        $rows[] = ['Relatório financeiro', $br($p['from']) . ($p['from'] !== $p['to'] ? ' a ' . $br($p['to']) : '')];
        foreach ([['Vendas', $s['revenue']], ['Pedidos', $s['orders']], ['Ticket médio', $s['average_ticket']], ['Produtos', $s['products']], ['Taxas de entrega', $s['delivery_fees']], ['Descontos', $s['discounts']], ['Recebido (com baixa)', $s['received']], ['A receber (sem baixa)', $s['to_receive']], ['Despesas', $s['expenses']], ['Resultado (vendas - despesas)', $s['result']], ['Cancelados (fora das vendas)', $s['cancelled_value']]] as [$l, $v]) $rows[] = [$l, is_int($v) ? $v : $n($v)];
        $rows[] = []; $rows[] = ['Dia', 'Pedidos', 'Vendas', 'Despesas', 'Resultado'];
        foreach ($data['by_day'] as $d) $rows[] = [$br($d['day']), $d['orders'], $n($d['revenue']), $n($d['expenses']), $n($d['result'])];
        $rows[] = []; $rows[] = ['Forma de pagamento', 'Pedidos', 'Vendido', 'Recebido', 'A receber'];
        foreach ($data['sales']['by_method'] as $m) $rows[] = [$m['label'], $m['orders'], $n($m['total']), $n($m['received']), $n($m['to_receive'])];
        $rows[] = []; $rows[] = ['Categoria de despesa', 'Lançamentos', 'Total'];
        foreach ($data['expenses']['by_category'] as $c) $rows[] = [$c['category'], $c['count'], $n($c['total'])];
    }
    $names = ['sales' => 'vendas', 'expenses' => 'despesas', 'reconciliation' => 'conciliacao', 'deliveries' => 'entregas', 'card' => 'maquininha', 'drivers' => 'entregadores', 'products' => 'produtos'];
    $file = 'financeiro-' . ($names[$section] ?? $section) . '-' . $p['from'] . ($p['from'] !== $p['to'] ? '_' . $p['to'] : '') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $file);
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // Excel reconhece acentos
    foreach ($rows as $row) fputcsv($out, $row, ';', '"', '\\');
    exit;
}

/* ---------- Entregas, maquininha, entregadores e produtos ---------- */

function finance_is_delivery_expense(string $category): bool { $c = function_exists('mb_strtolower') ? mb_strtolower($category) : strtolower($category); return str_contains($c, 'entreg') || str_contains($c, 'motoboy') || str_contains($c, 'combust'); }

function finance_ops_data(array $p, array $base): array {
    drivers_schema();
    $t = tid(); $days = [];
    foreach ($base['by_day'] as $d) $days[$d['day']] = $d['day'];
    $sec = fn(?string $a, ?string $b) => ($a && $b && strtotime($b . ' UTC') >= strtotime($a . ' UTC')) ? strtotime($b . ' UTC') - strtotime($a . ' UTC') : null;

    // Entregas concluídas no período (pela hora da entrega)
    $s = db()->prepare("SELECT de.id, de.order_id, de.driver_id, de.accepted_at, de.delivered_at, de.driver_fee, o.delivery_fee, o.total, o.payment_method, o.payment_status, dr.name driver_name
        FROM deliveries de JOIN orders o ON o.id=de.order_id AND o.tenant_id=de.tenant_id LEFT JOIN drivers dr ON dr.id=de.driver_id AND dr.tenant_id=de.tenant_id
        WHERE de.tenant_id=? AND de.status='delivered' AND de.delivered_at>=? AND de.delivered_at<? ORDER BY de.delivered_at");
    $s->execute([$t, $p['start'], $p['end']]);
    $drivers = []; $delDay = []; $detail = [];
    foreach ($days as $d) $delDay[$d] = ['day' => $d, 'deliveries' => 0, 'fees_charged' => 0.0, 'driver_cost' => 0.0, 'other_expenses' => 0.0];
    foreach ($s->fetchAll() as $r) {
        $day = business_date_of((string)$r['delivered_at']);
        $fee = (float)($r['driver_fee'] ?? $r['delivery_fee']);
        $tma = $sec($r['accepted_at'], $r['delivered_at']);
        $k = (int)($r['driver_id'] ?? 0);
        $drivers[$k] ??= ['driver_id' => $k, 'name' => $r['driver_name'] ?: 'Sem entregador', 'deliveries' => 0, 'days' => [], 'fees_to_pay' => 0.0, 'fees_charged' => 0.0, 'orders_total' => 0.0, 'cash_collected' => 0.0, 'card_collected' => 0.0, 'pix_collected' => 0.0, 'tma' => []];
        $dv = &$drivers[$k];
        $dv['deliveries']++; $dv['days'][$day] = true; $dv['fees_to_pay'] += $fee; $dv['fees_charged'] += (float)$r['delivery_fee']; $dv['orders_total'] += (float)$r['total'];
        if (($r['payment_status'] ?? '') !== 'paid' || in_array($r['payment_method'], ['cash', 'card', 'pix'], true)) {
            if ($r['payment_method'] === 'cash') $dv['cash_collected'] += (float)$r['total'];
            elseif ($r['payment_method'] === 'card') $dv['card_collected'] += (float)$r['total'];
            elseif ($r['payment_method'] === 'pix') $dv['pix_collected'] += (float)$r['total'];
        }
        if ($tma !== null) $dv['tma'][] = $tma;
        unset($dv);
        if (isset($delDay[$day])) { $delDay[$day]['deliveries']++; $delDay[$day]['driver_cost'] += $fee; }
        $detail[] = ['order_id' => (int)$r['order_id'], 'day' => $day, 'delivered_at' => $r['delivered_at'], 'driver' => $r['driver_name'] ?: 'Sem entregador', 'payment_label' => finance_method_label($r['payment_method']), 'total' => money($r['total']), 'delivery_fee' => money($r['delivery_fee']), 'driver_fee' => money($fee), 'tma_min' => $tma === null ? null : round($tma / 60, 1)];
    }
    $driverRows = [];
    foreach ($drivers as $dv) {
        $n = count($dv['days']);
        $driverRows[] = ['driver_id' => $dv['driver_id'], 'name' => $dv['name'], 'deliveries' => $dv['deliveries'], 'days_worked' => $n, 'per_day' => $n ? round($dv['deliveries'] / $n, 1) : 0,
            'avg_tma_min' => $dv['tma'] ? round(array_sum($dv['tma']) / count($dv['tma']) / 60, 1) : null, 'fees_to_pay' => money($dv['fees_to_pay']), 'fees_charged' => money($dv['fees_charged']),
            'orders_total' => money($dv['orders_total']), 'cash_collected' => money($dv['cash_collected']), 'card_collected' => money($dv['card_collected']), 'pix_collected' => money($dv['pix_collected'])];
    }
    usort($driverRows, fn($a, $b) => $b['deliveries'] <=> $a['deliveries']);

    // Taxas cobradas dos clientes (vendas do período) e outras despesas com entrega
    $charged = 0.0; $delivOrders = 0;
    foreach ($base['sales']['orders'] as $o) if ($o['counts'] && $o['delivery_fee'] > 0) { $charged += $o['delivery_fee']; $delivOrders++; if (isset($delDay[$o['day']])) $delDay[$o['day']]['fees_charged'] += $o['delivery_fee']; }
    $other = 0.0; $otherItems = [];
    foreach ($base['expenses']['items'] as $x) if (finance_is_delivery_expense((string)$x['category'])) { $other += $x['amount']; $otherItems[] = $x; if (isset($delDay[$x['expense_date']])) $delDay[$x['expense_date']]['other_expenses'] += $x['amount']; }
    $driverCost = array_sum(array_map(fn($d) => $d['fees_to_pay'], $driverRows));
    $tmaAll = array_filter(array_column($detail, 'tma_min'), fn($v) => $v !== null);

    // Maquininha: vendas no cartão presencial (entrega e balcão)
    $feePct = (float)str_replace(',', '.', (string)tenant_setting('finance_card_fee_percent', '0'));
    $cardDay = []; foreach ($days as $d) $cardDay[$d] = ['day' => $d, 'orders' => 0, 'gross' => 0.0];
    $cardOrders = [];
    foreach ($base['sales']['orders'] as $o) if ($o['counts'] && $o['payment_method'] === 'card') { $cardOrders[] = $o; if (isset($cardDay[$o['day']])) { $cardDay[$o['day']]['orders']++; $cardDay[$o['day']]['gross'] += $o['total']; } }
    $counted = [];
    foreach ($base['reconciliation']['rows'] as $r) if ($r['method'] === 'card' && $r['counted'] !== null) $counted[$r['day']] = $r['counted'];
    $cardRows = []; $cardSum = ['orders' => 0, 'gross' => 0.0, 'fee' => 0.0, 'net' => 0.0, 'counted' => 0.0, 'checked_days' => 0];
    foreach ($cardDay as $d) {
        if (!$d['orders'] && !isset($counted[$d['day']])) continue;
        $fee = round($d['gross'] * $feePct / 100, 2);
        $row = $d + ['fee' => $fee, 'net' => round($d['gross'] - $fee, 2), 'counted' => $counted[$d['day']] ?? null];
        $row['difference'] = $row['counted'] === null ? null : round($row['counted'] - $d['gross'], 2);
        $cardRows[] = array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $row);
        $cardSum['orders'] += $d['orders']; $cardSum['gross'] += $d['gross']; $cardSum['fee'] += $fee; $cardSum['net'] += $row['net'];
        if ($row['counted'] !== null) { $cardSum['counted'] += $row['counted']; $cardSum['checked_days']++; }
    }
    $mpCard = array_sum(array_map(fn($o) => $o['total'], array_filter($base['sales']['orders'], fn($o) => $o['counts'] && $o['payment_method'] === 'mp_card')));

    // Produtos vendidos no período
    $ps = db()->prepare('SELECT oi.name, SUM(oi.quantity) quantity, SUM(oi.line_total) revenue FROM order_items oi JOIN orders o ON o.id=oi.order_id AND o.tenant_id=oi.tenant_id WHERE oi.tenant_id=? AND o.created_at>=? AND o.created_at<? AND ' . revenue_order_condition('o') . ' GROUP BY oi.name ORDER BY quantity DESC, revenue DESC');
    $ps->execute([$t, $p['start'], $p['end']]);
    $products = array_map(fn($r) => ['name' => $r['name'], 'quantity' => (int)$r['quantity'], 'revenue' => money($r['revenue'])], $ps->fetchAll());

    $r2 = fn(array $a) => array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $a);
    return [
        'deliveries' => [
            'summary' => $r2(['deliveries' => count($detail), 'delivery_orders' => $delivOrders, 'fees_charged' => $charged, 'driver_cost' => $driverCost, 'other_expenses' => $other, 'total_cost' => $driverCost + $other, 'result' => $charged - $driverCost - $other, 'avg_cost' => count($detail) ? ($driverCost + $other) / count($detail) : 0, 'avg_tma_min' => $tmaAll ? round(array_sum($tmaAll) / count($tmaAll), 1) : null]),
            'by_day' => array_values(array_map(fn($d) => $r2($d + ['result' => $d['fees_charged'] - $d['driver_cost'] - $d['other_expenses']]), $delDay)),
            'other_items' => $otherItems, 'items' => $detail,
        ],
        'card' => ['fee_percent' => $feePct, 'summary' => $r2($cardSum), 'by_day' => $cardRows, 'orders' => $cardOrders, 'mp_card_total' => round($mpCard, 2)],
        'drivers' => ['rows' => $driverRows, 'summary' => $r2(['deliveries' => count($detail), 'fees_to_pay' => $driverCost, 'cash_collected' => array_sum(array_column($driverRows, 'cash_collected'))])],
        'products' => $products,
    ];
}

function finance_card_fee_save(array $d): never {
    require_permission('finance.view');
    $raw = str_replace(',', '.', trim((string)($d['fee_percent'] ?? '')));
    if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 30) fail('Taxa da maquininha inválida (0 a 30%).', 422);
    $v = (string)round((float)$raw, 2);
    $s = db()->prepare('UPDATE settings SET setting_value=?, updated_at=? WHERE tenant_id=? AND setting_key=?'); $s->execute([$v, now_utc(), tid(), 'finance_card_fee_percent']);
    $c = db()->prepare('SELECT COUNT(*) FROM settings WHERE tenant_id=? AND setting_key=?'); $c->execute([tid(), 'finance_card_fee_percent']);
    if (!(int)$c->fetchColumn()) db()->prepare('INSERT INTO settings(tenant_id,setting_key,setting_value,is_public,updated_at) VALUES(?,?,?,0,?)')->execute([tid(), 'finance_card_fee_percent', $v, now_utc()]);
    audit('update', 'setting', null, [], ['finance_card_fee_percent' => $v], 'panel');
    ok(['fee_percent' => (float)$v]);
}

/* ---------- Despesas ---------- */

function finance_expense_save(?int $id, array $d): never {
    $date = finance_valid_date($d['expense_date'] ?? '');
    if (!$date) fail('Informe a data da despesa.', 422, ['fields' => ['expense_date']]);
    $category = safe_string($d['category'] ?? '', 80); $description = safe_string($d['description'] ?? '', 255);
    if ($category === '' || $description === '') fail('Informe a categoria e a descrição.', 422, ['fields' => ['category', 'description']]);
    $amount = money(str_replace(',', '.', (string)($d['amount'] ?? '0')));
    if ($amount <= 0) fail('Informe um valor maior que zero.', 422, ['fields' => ['amount']]);
    $method = (string)($d['payment_method'] ?? ''); if (!isset(FINANCE_EXPENSE_METHODS[$method])) $method = 'other';
    $status = ($d['status'] ?? 'paid') === 'pending' ? 'pending' : 'paid';
    $vals = [$date, $category, $description, safe_string($d['supplier'] ?? '', 180), $amount, $method, $status, safe_string($d['notes'] ?? '', 1000)];
    if ($id) {
        $s = db()->prepare('UPDATE expenses SET expense_date=?, category=?, description=?, supplier=?, amount=?, payment_method=?, status=?, notes=?, updated_at=? WHERE id=? AND tenant_id=? AND active=1');
        $s->execute([...$vals, now_utc(), $id, tid()]);
        if (!$s->rowCount()) { $c = db()->prepare('SELECT COUNT(*) FROM expenses WHERE id=? AND tenant_id=? AND active=1'); $c->execute([$id, tid()]); if (!(int)$c->fetchColumn()) fail('Despesa não encontrada.', 404); }
        audit('update', 'expense', $id, [], ['amount' => $amount, 'category' => $category], 'panel');
        ok(['id' => $id]);
    }
    db()->prepare('INSERT INTO expenses (tenant_id, expense_date, category, description, supplier, amount, payment_method, status, notes, active, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,1,?,?,?)')
        ->execute([tid(), ...$vals, current_user()['id'] ?? null, now_utc(), now_utc()]);
    $newId = (int)db()->lastInsertId();
    audit('create', 'expense', $newId, [], ['amount' => $amount, 'category' => $category], 'panel');
    ok(['id' => $newId], 201);
}

/* ---------- Conciliação ---------- */

function finance_reconciliation_save(array $d): never {
    $date = finance_valid_date($d['date'] ?? '');
    $method = safe_string($d['method'] ?? '', 40);
    if (!$date || $method === '') fail('Informe o dia e a forma de pagamento.', 422);
    $raw = trim(str_replace(',', '.', (string)($d['counted'] ?? '')));
    $pdo = db(); $t = tid();
    if ($raw === '') { // apagar a conferência
        $pdo->prepare('DELETE FROM finance_reconciliations WHERE tenant_id=? AND business_date=? AND method=?')->execute([$t, $date, $method]);
        audit('delete', 'finance_reconciliation', null, [], ['date' => $date, 'method' => $method], 'panel');
        ok(['date' => $date, 'method' => $method, 'counted' => null]);
    }
    if (!is_numeric($raw) || (float)$raw < 0) fail('Valor conferido inválido.', 422);
    $counted = money($raw); $notes = safe_string($d['notes'] ?? '', 500); $user = current_user()['id'] ?? null;
    $s = $pdo->prepare('SELECT id FROM finance_reconciliations WHERE tenant_id=? AND business_date=? AND method=?'); $s->execute([$t, $date, $method]);
    if ($rid = $s->fetchColumn()) $pdo->prepare('UPDATE finance_reconciliations SET counted=?, notes=?, updated_by=?, updated_at=? WHERE id=? AND tenant_id=?')->execute([$counted, $notes, $user, now_utc(), $rid, $t]);
    else $pdo->prepare('INSERT INTO finance_reconciliations (tenant_id, business_date, method, counted, notes, updated_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$t, $date, $method, $counted, $notes, $user, now_utc(), now_utc()]);
    audit('upsert', 'finance_reconciliation', $rid ? (int)$rid : (int)$pdo->lastInsertId(), [], ['date' => $date, 'method' => $method, 'counted' => $counted], 'panel');
    ok(['date' => $date, 'method' => $method, 'counted' => $counted]);
}
