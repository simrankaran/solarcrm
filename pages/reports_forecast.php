<?php
/* Weighted forecast, conversion funnel and sales velocity. Included from reports.php. */
$probs = json_decode(setting('stage_probabilities', '{}'), true) ?: [];
extract(cache_remember('reports:forecast:' . md5(json_encode($probs)) . ':' . date('Y-m-d'), (int)REPORT_CACHE_SECONDS, static function () use ($probs) {
$probCase = 'CASE status';
foreach (LEAD_STATUSES as $s) $probCase .= ' WHEN ' . db()->quote($s) . ' THEN ' . (int)($probs[$s] ?? 0);
$probCase .= ' ELSE 0 END';
$open = "status NOT IN ('Won','Lost')";

$totals = row("SELECT COUNT(*) n, COALESCE(SUM(estimated_value),0) v, COALESCE(SUM(estimated_value * ($probCase) / 100),0) w FROM leads WHERE $open");
$byStage = rows("SELECT status, COUNT(*) n, COALESCE(SUM(estimated_value),0) v FROM leads WHERE $open GROUP BY status");
$stageMap = array_column($byStage, null, 'status');

$months = [];
for ($i = 0; $i < 6; $i++) $months[date('Y-m', strtotime("first day of +$i month"))] = ['n' => 0, 'v' => 0.0, 'w' => 0.0];
$overdue = ['n' => 0, 'v' => 0.0, 'w' => 0.0];
$noDate = ['n' => 0, 'v' => 0.0, 'w' => 0.0];
$later = ['n' => 0, 'v' => 0.0, 'w' => 0.0];
foreach (rows("SELECT DATE_FORMAT(expected_close, '%Y-%m') m, expected_close d, COUNT(*) n, COALESCE(SUM(estimated_value),0) v, COALESCE(SUM(estimated_value * ($probCase) / 100),0) w
               FROM leads WHERE $open GROUP BY m, d") as $r) {
    if ($r['m'] === null) $bucket = &$noDate;
    elseif ($r['d'] < date('Y-m-d')) $bucket = &$overdue;
    elseif (isset($months[$r['m']])) $bucket = &$months[$r['m']];
    else $bucket = &$later;
    $bucket['n'] += (int)$r['n'];
    $bucket['v'] += (float)$r['v'];
    $bucket['w'] += (float)$r['w'];
    unset($bucket);
}
$byRep = rows("SELECT COALESCE(u.name, 'Unassigned') rep, COUNT(*) n, COALESCE(SUM(l.estimated_value),0) v,
                      COALESCE(SUM(l.estimated_value * (" . str_replace('status', 'l.status', $probCase) . ") / 100),0) w
               FROM leads l LEFT JOIN users u ON u.id = l.assigned_to WHERE l.status NOT IN ('Won','Lost') GROUP BY rep ORDER BY w DESC");

/* Velocity: last 12 months of closed deals */
$closed = row("SELECT SUM(status = 'Won') won, SUM(status = 'Lost') lost,
                      AVG(CASE WHEN status = 'Won' THEN estimated_value END) avg_deal,
                      AVG(CASE WHEN status = 'Won' THEN DATEDIFF(closed_at, created_at) END) cycle
               FROM leads WHERE closed_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)");
$won = (int)$closed['won'];
$lost = (int)$closed['lost'];
$winRate = $won + $lost > 0 ? $won / ($won + $lost) : 0;
$cycle = (float)($closed['cycle'] ?? 0);
$velocity = $cycle > 0 ? (int)$totals['n'] * $winRate * (float)$closed['avg_deal'] / $cycle : 0;

$wonTrend = [];
for ($i = 11; $i >= 0; $i--) $wonTrend[date('M y', strtotime("first day of -$i month"))] = 0;
foreach (rows("SELECT DATE_FORMAT(closed_at, '%b %y') m, SUM(estimated_value) v FROM leads WHERE status = 'Won' AND closed_at >= ? GROUP BY m",
    [date('Y-m-01', strtotime('first day of -11 month'))]) as $r) {
    if (isset($wonTrend[$r['m']])) $wonTrend[$r['m']] = (float)$r['v'];
}

/* Funnel: how far leads created in the last 12 months have progressed */
$stageIndex = array_flip(LEAD_STATUSES);
$reached = array_fill_keys(array_diff(LEAD_STATUSES, ['Lost']), 0);
foreach (rows("SELECT status, COUNT(*) n FROM leads WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) GROUP BY status") as $r) {
    $idx = $r['status'] === 'Lost' ? 0 : ($stageIndex[$r['status']] ?? 0);
    foreach ($reached as $stage => $_) {
        if ($stageIndex[$stage] <= $idx) $reached[$stage] += (int)$r['n'];
    }
}

return get_defined_vars();
}));
layout_header('Reports', 'reports');
?>
<div class="page-head">
    <div><h1>Forecast &amp; pipeline</h1><p class="muted">Open leads weighted by the win probability of their stage (set the probabilities in Settings). <?= cache_note(url('reports', ['tab' => 'forecast', 'refresh' => 1])) ?></p></div>
    <div class="actions"><button class="btn" type="button" data-print>Print</button></div>
</div>
<?php report_tabs('forecast'); ?>
<?php stat_row([
    'Open leads' => number_format((int)$totals['n']),
    'Pipeline value' => e(money($totals['v'])),
    'Weighted forecast' => '<span class="text-green">' . e(money($totals['w'])) . '</span>',
    'Win rate (12 months)' => $won + $lost ? round($winRate * 100) . '%' : '–',
    'Average deal (won)' => e(money($closed['avg_deal'] ?? 0)),
    'Average sales cycle' => $cycle > 0 ? e(num(round($cycle, 1))) . ' days' : '–',
    'Pipeline velocity' => e(money($velocity)) . ' <small class="muted">/ day</small>',
]); ?>
<div class="grid-2">
    <div class="card">
        <h3 class="card-title">Forecast by expected close month</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Month</th><th class="num">Leads</th><th class="num">Value</th><th class="num">Weighted</th></tr></thead>
            <tbody>
            <?php if ($overdue['n']): ?><tr class="text-red"><td>Past expected date</td><td class="num"><?= $overdue['n'] ?></td><td class="num"><?= e(money($overdue['v'])) ?></td><td class="num"><?= e(money($overdue['w'])) ?></td></tr><?php endif; ?>
            <?php foreach ($months as $m => $b): ?><tr><td><?= e(date('F Y', strtotime($m . '-01'))) ?></td><td class="num"><?= $b['n'] ?></td><td class="num"><?= e(money($b['v'])) ?></td><td class="num"><b><?= e(money($b['w'])) ?></b></td></tr><?php endforeach; ?>
            <?php if ($later['n']): ?><tr><td>Later</td><td class="num"><?= $later['n'] ?></td><td class="num"><?= e(money($later['v'])) ?></td><td class="num"><?= e(money($later['w'])) ?></td></tr><?php endif; ?>
            <tr class="muted"><td>No expected date</td><td class="num"><?= $noDate['n'] ?></td><td class="num"><?= e(money($noDate['v'])) ?></td><td class="num"><?= e(money($noDate['w'])) ?></td></tr>
            </tbody>
        </table></div>
        <?php if ($noDate['n']): ?><p class="muted small">Tip: set "Expected close date" on leads to place them in the monthly forecast. <a href="<?= e(url('leads', ['view' => 'open'])) ?>">Open leads →</a></p><?php endif; ?>
    </div>
    <div class="card">
        <h3 class="card-title">By stage</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Stage</th><th class="num">Leads</th><th class="num">Value</th><th class="num">Probability</th><th class="num">Weighted</th></tr></thead>
            <tbody>
            <?php foreach (array_diff(LEAD_STATUSES, ['Won', 'Lost']) as $s): $r = $stageMap[$s] ?? ['n' => 0, 'v' => 0]; $p = (int)($probs[$s] ?? 0); ?>
                <tr><td><?= badge($s) ?></td><td class="num"><?= (int)$r['n'] ?></td><td class="num"><?= e(money($r['v'])) ?></td><td class="num"><?= $p ?>%</td><td class="num"><?= e(money((float)$r['v'] * $p / 100)) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <div class="card">
        <h3 class="card-title">By salesperson</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Salesperson</th><th class="num">Open leads</th><th class="num">Value</th><th class="num">Weighted</th></tr></thead>
            <tbody>
            <?php foreach ($byRep as $r): ?><tr><td><?= e($r['rep']) ?></td><td class="num"><?= (int)$r['n'] ?></td><td class="num"><?= e(money($r['v'])) ?></td><td class="num"><b><?= e(money($r['w'])) ?></b></td></tr><?php endforeach; ?>
            <?php if (!$byRep): ?><tr><td colspan="4" class="muted">No open leads.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
    <div class="card">
        <h3 class="card-title">Conversion funnel · leads created in the last 12 months</h3>
        <?php $first = max(1, reset($reached) ?: 1); $prev = null; ?>
        <div class="bars">
            <?php foreach ($reached as $stage => $n): $pctOfPrev = $prev ? ($prev > 0 ? round($n / $prev * 100) : 0) : 100; ?>
                <div class="bar-row"><span class="bar-label"><?= e($stage) ?></span><span class="bar-track"><span class="bar-fill tone-blue" style="width:<?= max(1, round($n / $first * 100)) ?>%"></span></span>
                    <span class="bar-value"><?= $n ?> <small class="muted"><?= $prev !== null ? $pctOfPrev . '%' : '' ?></small></span></div>
            <?php $prev = $n; endforeach; ?>
        </div>
        <p class="muted small">Percentages show how many leads reached each stage from the stage before.</p>
    </div>
</div>
<div class="card">
    <h3 class="card-title">Won business by month</h3>
    <?php column_chart($wonTrend, [], ['Won value']); ?>
</div>
<?php layout_footer(); ?>
