<?php
function report_tabs(string $current): void
{
    echo '<div class="tabs">';
    foreach (['overview' => 'Overview', 'forecast' => 'Forecast & pipeline', 'builder' => 'Report builder'] as $k => $label) {
        echo '<a class="' . ($current === $k ? 'active' : '') . '" href="' . e(url('reports', ['tab' => $k])) . '">' . e($label) . '</a>';
    }
    echo '</div>';
}
$rtab = in_array($_GET['tab'] ?? '', ['overview', 'forecast', 'builder'], true) ? $_GET['tab'] : 'overview';
if ($rtab !== 'overview') {
    require __DIR__ . '/reports_' . $rtab . '.php';
    return;
}
$valid = static function ($v, string $default): string {
    $d = is_string($v) ? DateTime::createFromFormat('Y-m-d', $v) : null;
    return $d && $d->format('Y-m-d') === $v ? $v : $default;
};
$from = $valid($_GET['from'] ?? null, date('Y-01-01'));
$to = $valid($_GET['to'] ?? null, date('Y-m-d'));
$range = [$from, $to . ' 23:59:59'];
$dr = [$from, $to];

// Company-wide figures are reused for REPORT_CACHE_SECONDS (default 5 minutes); "Refresh" rebuilds them.
extract(cache_remember('reports:overview:' . $from . ':' . $to, (int)REPORT_CACHE_SECONDS, static function () use ($range, $dr) {
/* Sales: one pass over the period's leads */
$s = row("SELECT COUNT(*) total, SUM(status = 'Won') won, SUM(status = 'Lost') lost, COALESCE(SUM(CASE WHEN status = 'Won' THEN estimated_value END),0) won_value
          FROM leads WHERE created_at BETWEEN ? AND ?", $range);
$leadTotal = (int)$s['total'];
$leadWon = (int)$s['won'];
$leadLost = (int)$s['lost'];
$wonValue = (float)$s['won_value'];
$bySource = rows("SELECT COALESCE(NULLIF(source,''),'Unknown') label, COUNT(*) total, SUM(status = 'Won') won, COALESCE(SUM(CASE WHEN status = 'Won' THEN estimated_value END),0) value
                  FROM leads WHERE created_at BETWEEN ? AND ? GROUP BY label ORDER BY total DESC", $range);
$byRep = rows("SELECT COALESCE(u.name,'Unassigned') label, COUNT(*) total, SUM(l.status = 'Won') won, SUM(l.status NOT IN ('Won','Lost')) open_leads,
                      COALESCE(SUM(CASE WHEN l.status = 'Won' THEN l.estimated_value END),0) value
               FROM leads l LEFT JOIN users u ON u.id = l.assigned_to WHERE l.created_at BETWEEN ? AND ? GROUP BY label ORDER BY value DESC, total DESC", $range);
$quoteStats = row("SELECT COUNT(*) c, COALESCE(SUM(total),0) v, SUM(status = 'Accepted') acc, COALESCE(SUM(CASE WHEN status = 'Accepted' THEN total END),0) accv FROM quotes WHERE quote_date BETWEEN ? AND ?", $dr);

/* Finance */
$invoiced = (float)val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE status <> 'Cancelled' AND invoice_date BETWEEN ? AND ?", $dr);
$collected = (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_date BETWEEN ? AND ?', $dr);
$expenses = (float)val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ?', $dr);
$outstanding = (float)val("SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices WHERE status IN ('Sent','Partially Paid')");
$taxCollected = (float)val("SELECT COALESCE(SUM(tax_total),0) FROM invoices WHERE status <> 'Cancelled' AND invoice_date BETWEEN ? AND ?", $dr);
$expByCat = [];
foreach (rows("SELECT COALESCE(NULLIF(category,''),'Uncategorised') c, SUM(amount) v FROM expenses WHERE expense_date BETWEEN ? AND ? GROUP BY c ORDER BY v DESC", $dr) as $r) $expByCat[$r['c']] = (float)$r['v'];
$payByMethod = [];
foreach (rows("SELECT COALESCE(NULLIF(method,''),'Unspecified') c, SUM(amount) v FROM payments WHERE payment_date BETWEEN ? AND ? GROUP BY c ORDER BY v DESC", $dr) as $r) $payByMethod[$r['c']] = (float)$r['v'];
$aging = row("SELECT COALESCE(SUM(CASE WHEN due_date >= CURDATE() OR due_date IS NULL THEN total - amount_paid END),0) cur,
                     COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 1 AND 30 THEN total - amount_paid END),0) d30,
                     COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 31 AND 60 THEN total - amount_paid END),0) d60,
                     COALESCE(SUM(CASE WHEN DATEDIFF(CURDATE(), due_date) > 60 THEN total - amount_paid END),0) d90
              FROM invoices WHERE status IN ('Sent','Partially Paid')");
$debtors = rows("SELECT c.id, c.name, SUM(i.total - i.amount_paid) due, COUNT(*) n FROM invoices i JOIN customers c ON c.id = i.customer_id
                 WHERE i.status IN ('Sent','Partially Paid') GROUP BY c.id, c.name ORDER BY due DESC LIMIT 10");

/* Operations */
$projStats = row("SELECT COUNT(*) c, COALESCE(SUM(system_size_kw),0) kw, COALESCE(SUM(contract_value),0) v FROM projects WHERE status <> 'Cancelled' AND created_at BETWEEN ? AND ?", $range);
$commissioned = row("SELECT COUNT(*) c, COALESCE(SUM(system_size_kw),0) kw FROM projects WHERE completion_date BETWEEN ? AND ?", $dr);
$byStage = [];
$tmp = [];
foreach (rows('SELECT status, COUNT(*) c FROM projects GROUP BY status') as $r) $tmp[$r['status']] = (int)$r['c'];
foreach (PROJECT_STATUSES as $s) if (isset($tmp[$s])) $byStage[$s] = $tmp[$s];
$byType = [];
foreach (rows("SELECT COALESCE(NULLIF(system_type,''),'Unspecified') t, COALESCE(SUM(system_size_kw),0) kw FROM projects WHERE status <> 'Cancelled' GROUP BY t") as $r) $byType[$r['t']] = (float)$r['kw'];
$profit = rows("SELECT p.id, p.project_no, p.name, p.contract_value,
                       (SELECT COALESCE(SUM(amount),0) FROM expenses e WHERE e.project_id = p.id) exp,
                       (SELECT COALESCE(SUM(sm.qty * COALESCE(sm.unit_cost, pr.purchase_price, 0)),0) FROM stock_movements sm JOIN products pr ON pr.id = sm.product_id WHERE sm.project_id = p.id AND sm.movement_type = 'Out') mat,
                       (SELECT COALESCE(SUM(amount_paid),0) FROM invoices i WHERE i.project_id = p.id AND i.status <> 'Cancelled') recv
                FROM projects p WHERE p.status <> 'Cancelled' AND p.created_at BETWEEN ? AND ? ORDER BY p.id DESC LIMIT 25", $range);

/* Inventory + service */
$stockValue = (float)val('SELECT COALESCE(SUM(stock_qty * purchase_price),0) FROM products');
$stockByCat = [];
foreach (rows("SELECT COALESCE(NULLIF(category,''),'Other') c, SUM(stock_qty * purchase_price) v FROM products GROUP BY c HAVING v > 0 ORDER BY v DESC") as $r) $stockByCat[$r['c']] = (float)$r['v'];
$tk = row("SELECT COUNT(*) c, SUM(status IN ('Resolved','Closed')) done, AVG(CASE WHEN resolved_date IS NOT NULL AND opened_date IS NOT NULL THEN DATEDIFF(resolved_date, opened_date) END) days
           FROM tickets WHERE opened_date BETWEEN ? AND ?", $dr);
$tkByCat = [];
foreach (rows("SELECT COALESCE(NULLIF(category,''),'Other') c, COUNT(*) n FROM tickets WHERE opened_date BETWEEN ? AND ? GROUP BY c ORDER BY n DESC", $dr) as $r) $tkByCat[$r['c']] = (int)$r['n'];

return get_defined_vars();
}));
layout_header('Reports', 'reports');
$pct = static fn($a, $b) => $b > 0 ? round($a / $b * 100) . '%' : '–';
?>
<div class="page-head">
    <div>
        <h1>Reports</h1>
        <p class="muted"><?= e(fdate($from)) ?> to <?= e(fdate($to)) ?> · <?= cache_note(url('reports', ['from' => $from, 'to' => $to, 'refresh' => 1])) ?></p>
    </div>
    <div class="actions">
        <form method="get" action="index.php" class="filters compact">
            <input type="hidden" name="p" value="reports">
            <input type="date" name="from" value="<?= e($from) ?>">
            <input type="date" name="to" value="<?= e($to) ?>">
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="<?= e(url('reports', ['from' => date('Y-m-01'), 'to' => date('Y-m-d')])) ?>">This month</a>
            <input type="hidden" name="tab" value="overview">
            <button class="btn" type="button" data-print>Print</button>
        </form>
    </div>
</div>
<?php report_tabs('overview'); $seeCosts = can('costs'); ?>

<h2 class="report-h">Sales</h2>
<?php stat_row([
    'New leads' => number_format($leadTotal),
    'Won' => number_format($leadWon) . ' <small class="muted">(' . $pct($leadWon, $leadTotal) . ' of leads)</small>',
    'Lost' => number_format($leadLost),
    'Won value' => e(money($wonValue)),
    'Quotations sent' => number_format($quoteStats['c']) . ' <small class="muted">· ' . e(money($quoteStats['v'])) . '</small>',
    'Quotations accepted' => number_format((int)$quoteStats['acc']) . ' <small class="muted">· ' . e(money($quoteStats['accv'])) . '</small>',
]); ?>
<div class="grid-2">
    <div class="card">
        <h3 class="card-title">Lead sources</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Source</th><th class="num">Leads</th><th class="num">Won</th><th class="num">Conversion</th><th class="num">Won value</th></tr></thead>
            <tbody>
            <?php foreach ($bySource as $r): ?><tr><td><?= e($r['label']) ?></td><td class="num"><?= (int)$r['total'] ?></td><td class="num"><?= (int)$r['won'] ?></td><td class="num"><?= $pct((int)$r['won'], (int)$r['total']) ?></td><td class="num"><?= e(money($r['value'])) ?></td></tr><?php endforeach; ?>
            <?php if (!$bySource): ?><tr><td colspan="5" class="muted">No leads in this period.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
    <div class="card">
        <h3 class="card-title">Salesperson performance</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Salesperson</th><th class="num">Leads</th><th class="num">Open</th><th class="num">Won</th><th class="num">Conversion</th><th class="num">Won value</th></tr></thead>
            <tbody>
            <?php foreach ($byRep as $r): ?><tr><td><?= e($r['label']) ?></td><td class="num"><?= (int)$r['total'] ?></td><td class="num"><?= (int)$r['open_leads'] ?></td><td class="num"><?= (int)$r['won'] ?></td><td class="num"><?= $pct((int)$r['won'], (int)$r['total']) ?></td><td class="num"><?= e(money($r['value'])) ?></td></tr><?php endforeach; ?>
            <?php if (!$byRep): ?><tr><td colspan="6" class="muted">No leads in this period.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
</div>

<h2 class="report-h">Finance</h2>
<?php stat_row([
    'Invoiced' => e(money($invoiced)),
    'Collected' => '<span class="text-green">' . e(money($collected)) . '</span>',
    'Expenses' => e(money($expenses)),
    'Net cash flow' => '<span class="' . ($collected - $expenses < 0 ? 'text-red' : 'text-green') . '">' . e(money($collected - $expenses)) . '</span>',
    'Tax invoiced' => e(money($taxCollected)),
    'Total outstanding (today)' => '<span class="text-red">' . e(money($outstanding)) . '</span>',
]); ?>
<div class="grid-2">
    <div class="card"><h3 class="card-title">Expenses by category</h3><?php bar_chart($expByCat, true, 'amber'); ?></div>
    <div class="card"><h3 class="card-title">Collections by payment method</h3><?php bar_chart($payByMethod, true, 'green'); ?></div>
    <div class="card">
        <h3 class="card-title">Receivables ageing (today)</h3>
        <?php bar_chart(['Not yet due' => $aging['cur'], '1–30 days overdue' => $aging['d30'], '31–60 days overdue' => $aging['d60'], '60+ days overdue' => $aging['d90']], true, 'red'); ?>
    </div>
    <div class="card">
        <h3 class="card-title">Top outstanding customers</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Customer</th><th class="num">Invoices</th><th class="num">Amount due</th></tr></thead>
            <tbody>
            <?php foreach ($debtors as $r): ?><tr><td><a href="<?= e(url('customers', ['a' => 'view', 'id' => $r['id']])) ?>"><?= e($r['name']) ?></a></td><td class="num"><?= (int)$r['n'] ?></td><td class="num"><?= e(money($r['due'])) ?></td></tr><?php endforeach; ?>
            <?php if (!$debtors): ?><tr><td colspan="3" class="muted">Nothing outstanding.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
</div>

<h2 class="report-h">Projects</h2>
<?php stat_row([
    'Projects started' => number_format($projStats['c']),
    'Capacity booked' => e(num($projStats['kw']) ?: '0') . ' kW',
    'Contract value' => e(money($projStats['v'])),
    'Commissioned' => number_format($commissioned['c']) . ' <small class="muted">· ' . e(num($commissioned['kw']) ?: '0') . ' kW</small>',
]); ?>
<div class="grid-2">
    <div class="card"><h3 class="card-title">All projects by stage</h3><?php bar_chart($byStage, false, 'amber'); ?></div>
    <div class="card"><h3 class="card-title">Capacity by system type (kW)</h3><?php bar_chart($byType, false, 'green'); ?></div>
</div>
<?php if ($seeCosts): ?>
<div class="card">
    <h3 class="card-title">Project profitability</h3>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Project</th><th class="num">Contract</th><th class="num">Received</th><th class="num">Material</th><th class="num">Expenses</th><th class="num">Margin</th><th class="num">Margin %</th></tr></thead>
        <tbody>
        <?php foreach ($profit as $r): $margin = (float)$r['contract_value'] - (float)$r['exp'] - (float)$r['mat']; ?>
            <tr><td><a href="<?= e(url('projects', ['a' => 'view', 'id' => $r['id']])) ?>"><?= e($r['project_no'] . ' · ' . $r['name']) ?></a></td>
                <td class="num"><?= e(money($r['contract_value'])) ?></td><td class="num"><?= e(money($r['recv'])) ?></td><td class="num"><?= e(money($r['mat'])) ?></td><td class="num"><?= e(money($r['exp'])) ?></td>
                <td class="num <?= $margin < 0 ? 'text-red' : '' ?>"><?= e(money($margin)) ?></td><td class="num"><?= $pct($margin, (float)$r['contract_value']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$profit): ?><tr><td colspan="7" class="muted">No projects in this period.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<h2 class="report-h">Inventory and service</h2>
<?php stat_row(($seeCosts ? ['Stock value (at cost)' => e(money($stockValue))] : []) + [
    'Tickets opened' => number_format($tk['c']),
    'Tickets resolved' => number_format((int)$tk['done']) . ' <small class="muted">(' . $pct((int)$tk['done'], (int)$tk['c']) . ')</small>',
    'Avg. resolution time' => $tk['days'] !== null ? e(num(round((float)$tk['days'], 1))) . ' days' : '–',
]); ?>
<div class="grid-2">
    <?php if ($seeCosts): ?><div class="card"><h3 class="card-title">Stock value by category</h3><?php bar_chart($stockByCat, true, 'blue'); ?></div><?php endif; ?>
    <div class="card"><h3 class="card-title">Service tickets by category</h3><?php bar_chart($tkByCat, false, 'violet'); ?></div>
</div>
<?php layout_footer(); ?>
