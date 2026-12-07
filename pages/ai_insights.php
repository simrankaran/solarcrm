<?php
/*
 * AI Insights: risks, lead scores, data quality, forecasts and an AI management summary.
 * Everything is limited to the records the user's role can see. Findings are suggestions: nothing is changed automatically.
 */
if (setting('ai_enabled', '1') !== '1') {
    layout_header('AI Insights', 'ai_insights');
    echo '<div class="card empty"><h2>AI features are switched off</h2><p>An administrator can switch them on in Settings → AI.</p></div>';
    layout_footer();
    return;
}
$tabs = ['overview' => 'Overview', 'risks' => 'Risks', 'leads' => 'Lead scores', 'quality' => 'Data quality', 'forecast' => 'Forecasts', 'summary' => 'Management summary'];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? (string)$_GET['tab'] : 'overview';
$mine = !empty($_GET['mine']);

if ($isPost && ($_POST['do'] ?? '') === 'summary') {
    if (($why = ai_unavailable_reason()) !== null) {
        flash($why, 'error');
        redirect(url('ai_insights', ['tab' => 'summary']));
    }
    session_write_close();
    $res = ai_management_summary();
    @session_start();
    if (!$res['ok']) flash($res['error'] ?? 'The AI request failed.', 'error');
    redirect(url('ai_insights', ['tab' => 'summary']));
}

$refUrl = static fn(string $mk, int $id) => url($mk, ['a' => 'view', 'id' => $id]);
$sevBadge = static fn(string $s) => '<span class="badge sev-' . e($s) . '">' . e(ucfirst($s)) . '</span>';
$score = static function (int $s): string {
    $tone = $s >= 75 ? 'green' : ($s >= 50 ? 'blue' : ($s >= 30 ? 'amber' : 'red'));
    return '<span class="score score-' . $tone . '">' . $s . '</span>';
};
$refresh = url('ai_insights', ['tab' => $tab, 'refresh' => 1] + ($mine ? ['mine' => 1] : []));

layout_header('AI Insights', 'ai_insights');
?>
<div class="page-head">
    <div>
        <h1><?= icon('radar') ?> AI Insights</h1>
        <p class="muted">Risks, lead priorities, data problems and forecasts across the records your role can see. These are suggestions to review, never automatic changes.</p>
    </div>
    <div class="actions">
        <?php if (ai_on()): ?><a class="btn" href="<?= e(url('ai')) ?>"><?= icon('sparkle') ?> Ask the assistant</a><?php endif; ?>
        <button class="btn" type="button" data-print>Print</button>
    </div>
</div>
<div class="tabs">
    <?php foreach ($tabs as $k => $label): ?><a class="<?= $tab === $k ? 'active' : '' ?>" href="<?= e(url('ai_insights', ['tab' => $k])) ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'overview'):
    $risks = ai_cached('risks', static fn() => ai_risks());
    $quality = ai_cached('quality', static fn() => ai_data_quality());
    $recs = ai_cached('recs', static fn() => ai_recommendations(8));
    $top = ai_cached('topleads', static fn() => top_lead_scores(8));
    $sev = array_count_values(array_column($risks, 'severity'));
    ?>
    <p class="muted small"><?= cache_note($refresh) ?></p>
    <?= ai_label('engine') ?>
    <?php stat_row([
        'High risks' => '<span class="text-red">' . (int)($sev['high'] ?? 0) . '</span>',
        'Medium risks' => (int)($sev['medium'] ?? 0),
        'Low risks' => (int)($sev['low'] ?? 0),
        'Data-quality issues' => number_format(array_sum(array_column($quality, 'count'))),
        'Your next actions' => count($recs),
    ]); ?>
    <div class="grid-2">
        <div class="card">
            <div class="card-head"><h3 class="card-title">Your next best actions</h3></div>
            <?php if (!$recs): ?><p class="muted">Nothing urgent in your own records.</p><?php endif; ?>
            <ul class="ai-list">
                <?php foreach ($recs as $r): ?>
                    <li><a href="<?= e($refUrl($r['module'], $r['id'])) ?>"><b><?= e($r['label']) ?></b></a><span><?= e($r['action']) ?></span><small class="muted"><?= e($r['reason']) ?></small></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Top risks</h3><a href="<?= e(url('ai_insights', ['tab' => 'risks'])) ?>">All risks →</a></div>
            <?php if (!$risks): ?><p class="muted">No risks found in the records you can see.</p><?php endif; ?>
            <ul class="ai-list">
                <?php foreach (array_slice($risks, 0, 8) as $r): ?>
                    <li><span><?= $sevBadge($r['severity']) ?> <b><?= e($r['type']) ?></b> · <a href="<?= e($refUrl($r['module'], $r['id'])) ?>"><?= e($r['label']) ?></a></span><small class="muted"><?= e($r['reason']) ?></small></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Highest-potential open leads</h3><a href="<?= e(url('ai_insights', ['tab' => 'leads'])) ?>">All scores →</a></div>
            <?php if (!$top): ?><p class="muted">No open leads to score.</p><?php endif; ?>
            <ul class="ai-list">
                <?php foreach ($top as $t): ?>
                    <li><span><?= $score($t['score']) ?> <a href="<?= e($refUrl('leads', $t['id'])) ?>"><b><?= e($t['lead']['name']) ?></b></a> · <?= badge($t['lead']['status']) ?></span><small class="muted"><?= e($t['recommendation']) ?></small></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Data quality</h3><a href="<?= e(url('ai_insights', ['tab' => 'quality'])) ?>">Details →</a></div>
            <?php if (!$quality): ?><p class="muted">No data-quality problems found.</p><?php endif; ?>
            <ul class="ai-list">
                <?php foreach (array_slice($quality, 0, 8) as $i): ?>
                    <li><span><?= $sevBadge($i['severity']) ?> <b><?= number_format($i['count']) ?></b> · <?= e($i['title']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

<?php elseif ($tab === 'risks'):
    $risks = ai_cached('risks' . ($mine ? ':mine' : ''), static fn() => ai_risks($mine));
    $types = array_count_values(array_column($risks, 'type'));
    $ft = (string)($_GET['type'] ?? '');
    $fs = (string)($_GET['sev'] ?? '');
    $shown = array_values(array_filter($risks, static fn($r) => ($ft === '' || $r['type'] === $ft) && ($fs === '' || $r['severity'] === $fs)));
    ?>
    <form method="get" class="filters">
        <input type="hidden" name="p" value="ai_insights"><input type="hidden" name="tab" value="risks">
        <select name="sev" class="autosubmit"><option value="">All severities</option><?php foreach (['high', 'medium', 'low'] as $s): ?><option value="<?= $s ?>" <?= $fs === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select>
        <select name="type" class="autosubmit"><option value="">All types</option><?php foreach ($types as $t => $n): ?><option value="<?= e($t) ?>" <?= $ft === $t ? 'selected' : '' ?>><?= e($t) ?> (<?= $n ?>)</option><?php endforeach; ?></select>
        <label class="check"><input type="checkbox" name="mine" value="1" class="autosubmit" <?= $mine ? 'checked' : '' ?>> Only my records</label>
        <span class="muted small"><?= cache_note($refresh) ?></span>
    </form>
    <?= ai_label('engine') ?>
    <div class="card">
        <?php if (!$shown): ?><p class="muted">No risks found.</p><?php endif; ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Severity</th><th>Risk</th><th>Record</th><th>Why</th><th>Suggested next step</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($shown, 0, 300) as $r): ?>
                <tr>
                    <td><?= $sevBadge($r['severity']) ?></td>
                    <td><b><?= e($r['type']) ?></b></td>
                    <td><a href="<?= e($refUrl($r['module'], $r['id'])) ?>"><?= e($r['label']) ?></a><small class="muted block"><?= e(modules()[$r['module']]['singular']) ?></small></td>
                    <td><?= e($r['reason']) ?><?php foreach ($r['facts'] as $fact): ?><small class="muted block"><?= e($fact) ?></small><?php endforeach; ?></td>
                    <td><?= e($r['next']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (count($shown) > 300): ?><p class="muted small">Showing the first 300 of <?= count($shown) ?>. Filter by type or severity to narrow the list.</p><?php endif; ?>
    </div>

<?php elseif ($tab === 'leads'):
    if (!can('leads')) { echo '<div class="card empty"><p>Your role does not include Leads.</p></div>'; layout_footer(); return; }
    $top = ai_cached('leadscores' . ($mine ? ':mine' : ''), static fn() => top_lead_scores(100, $mine));
    ?>
    <form method="get" class="filters">
        <input type="hidden" name="p" value="ai_insights"><input type="hidden" name="tab" value="leads">
        <label class="check"><input type="checkbox" name="mine" value="1" class="autosubmit" <?= $mine ? 'checked' : '' ?>> Only my leads</label>
        <span class="muted small"><?= cache_note($refresh) ?></span>
    </form>
    <?= ai_label('engine') ?>
    <div class="card">
        <p class="muted small">Score out of 100 from requirement details (20), deal size (15), engagement (25), stage (20), lead temperature (10) and contact details (10), minus penalties for overdue follow-ups, inactivity and passed close dates. Open a lead to see its full breakdown.</p>
        <div class="table-wrap"><table class="table">
            <thead><tr><th class="num">Score</th><th>Lead</th><th>Stage</th><th>Missing information</th><th>Suggested next step</th></tr></thead>
            <tbody>
            <?php foreach ($top as $t): ?>
                <tr>
                    <td class="num"><?= $score($t['score']) ?></td>
                    <td><a href="<?= e($refUrl('leads', $t['id'])) ?>"><b><?= e($t['lead']['name']) ?></b></a><small class="muted block"><?= e($t['band']) ?><?= (float)$t['lead']['estimated_value'] > 0 ? ' · ' . e(money($t['lead']['estimated_value'])) : '' ?></small></td>
                    <td><?= badge($t['lead']['status']) ?></td>
                    <td class="small"><?= e(implode(', ', array_slice($t['missing'], 0, 4))) ?: '<span class="muted">—</span>' ?></td>
                    <td><?= e($t['recommendation']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$top): ?><tr><td colspan="5" class="muted">No open leads to score.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>

<?php elseif ($tab === 'quality'):
    $quality = ai_cached('quality', static fn() => ai_data_quality());
    ?>
    <p class="muted small"><?= cache_note($refresh) ?></p>
    <?= ai_label('engine') ?>
    <?php if (!$quality): ?><div class="card empty"><p>No duplicates, missing information or conflicting records found.</p></div><?php endif; ?>
    <?php foreach ($quality as $i): ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title"><?= $sevBadge($i['severity']) ?> <?= e($i['title']) ?> <span class="count"><?= number_format($i['count']) ?></span></h3><span class="muted small"><?= e($i['category']) ?></span></div>
            <p class="small"><b>How to fix:</b> <?= e($i['fix']) ?> <span class="muted">(Changes are made by you, on the record.)</span></p>
            <ul class="ai-list compact">
                <?php foreach ($i['examples'] as $x): ?>
                    <li><a href="<?= e($refUrl($x['module'], $x['id'])) ?>"><?= e($x['label']) ?></a><?php if ($x['detail']): ?> <small class="muted"><?= e($x['detail']) ?></small><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($i['count'] > count($i['examples'])): ?><p class="muted small">Showing <?= count($i['examples']) ?> of <?= number_format($i['count']) ?>.</p><?php endif; ?>
        </div>
    <?php endforeach; ?>

<?php elseif ($tab === 'forecast'):
    $fc = ai_cached('forecast', static fn() => ai_forecasts());
    ?>
    <p class="muted small"><?= cache_note($refresh) ?></p>
    <?= ai_label('engine') ?>
    <?php if ($fc['sales']): $s = $fc['sales']; ?>
        <div class="card">
            <h3 class="card-title">Sales forecast · next 3 months</h3>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Month</th><th class="num">Leads closing</th><th class="num">Pipeline value</th><th class="num">Weighted forecast</th><th class="num">Trend estimate</th></tr></thead>
                <tbody>
                <?php foreach ($s['months'] as $m => $b): ?>
                    <tr><td><?= e(date('F Y', strtotime($m . '-01'))) ?></td><td class="num"><?= (int)$b['leads'] ?></td><td class="num"><?= e(money($b['pipeline'])) ?></td><td class="num"><b><?= e(money($b['weighted'])) ?></b></td><td class="num"><?= e(money($s['trend'][$m] ?? 0)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="muted small"><?= e($s['method']) ?> Win rate (12 months): <?= $s['win_rate'] !== null ? (int)$s['win_rate'] . '%' : 'not enough closed deals' ?>. Confidence: <b><?= e($s['confidence']) ?></b> (<?= (int)$s['won_deals_12m'] ?> won deals in 12 months).
                <?php if ($s['no_date']['n']): ?><?= (int)$s['no_date']['n'] ?> open leads (<?= e(money($s['no_date']['v'])) ?>) have no expected close date and are not in the monthly figures.<?php endif; ?></p>
            <h3 class="section-title">Won business, last 12 months</h3>
            <?php column_chart(array_combine(array_map(static fn($m) => date('M y', strtotime($m . '-01')), array_keys($s['history'])), array_values($s['history'])), [], ['Won value']); ?>
        </div>
    <?php endif; ?>
    <?php if ($fc['workload']): $w = $fc['workload']; ?>
        <div class="grid-2">
            <div class="card">
                <h3 class="card-title">Project workload by target month</h3>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Month</th><th class="num">Projects due</th><th class="num">kW to install</th></tr></thead>
                    <tbody><?php foreach ($w['months'] as $m => $b): ?><tr><td><?= e(date('F Y', strtotime($m . '-01'))) ?></td><td class="num"><?= (int)$b['projects'] ?></td><td class="num"><?= e(num($b['kw']) ?: '0') ?></td></tr><?php endforeach; ?></tbody>
                </table></div>
                <?php if ($w['late_included']): ?><p class="muted small"><?= (int)$w['late_included'] ?> overdue project(s) are counted in the current month.</p><?php endif; ?>
            </div>
            <div class="card">
                <h3 class="card-title">Active projects by installation lead</h3>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>Installation lead</th><th class="num">Active projects</th><th class="num">kW</th></tr></thead>
                    <tbody><?php foreach ($w['installers'] as $r): ?><tr><td><?= e($r['name']) ?><?= $r['overloaded'] ? ' ' . badge('High') : '' ?></td><td class="num"><?= (int)$r['n'] ?></td><td class="num"><?= e(num($r['kw']) ?: '0') ?></td></tr><?php endforeach; ?></tbody>
                </table></div>
                <p class="muted small"><?= e($w['method']) ?></p>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($fc['inventory']): $inv = $fc['inventory']; ?>
        <div class="card">
            <h3 class="card-title">Inventory requirements</h3>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Product</th><th class="num">In stock</th><th class="num">Committed (active projects)</th><th class="num">Pipeline (weighted)</th><th class="num">Reorder level</th><th class="num">Suggested to order</th></tr></thead>
                <tbody>
                <?php foreach ($inv['items'] as $it): ?>
                    <tr><td><a href="<?= e($refUrl('products', $it['id'])) ?>"><?= e($it['name']) ?></a></td><td class="num"><?= e(num($it['stock']) ?: '0') ?></td><td class="num"><?= e(num($it['committed']) ?: '0') ?></td><td class="num"><?= e(num($it['pipeline']) ?: '0') ?></td><td class="num"><?= e(num($it['reorder']) ?: '0') ?></td>
                        <td class="num"><?= $it['shortfall'] > 0 ? '<b class="text-red">' . e(num($it['shortfall'])) . ' ' . e($it['unit']) . '</b>' : '<span class="muted">—</span>' ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$inv['items']): ?><tr><td colspan="6" class="muted">No product demand from projects or open quotations.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
            <p class="muted small"><?= e($inv['method']) ?> A buyer should confirm quantities with project managers before ordering.</p>
        </div>
    <?php endif; ?>
    <?php if (!$fc['sales'] && !$fc['workload'] && !$fc['inventory']): ?><div class="card empty"><p>Your role does not include the modules used for forecasting.</p></div><?php endif; ?>

<?php else: /* summary */
    $last = row("SELECT * FROM ai_requests WHERE user_id = ? AND feature = 'management' AND status = 'ok' ORDER BY id DESC LIMIT 1", [uid()]);
    $why = ai_unavailable_reason();
    ?>
    <div class="card">
        <div class="card-head">
            <h3 class="card-title">Management summary</h3>
            <form method="post" action="<?= e(url('ai_insights', ['tab' => 'summary'])) ?>" class="inline" data-busy="Writing the summary… this can take up to a minute."><?= csrf_field() ?>
                <input type="hidden" name="do" value="summary">
                <button class="btn btn-primary" type="submit" <?= $why ? 'disabled' : '' ?>><?= icon('sparkle') ?> <?= $last ? 'Regenerate' : 'Generate' ?> summary</button>
            </form>
        </div>
        <?php if ($why): ?><div class="alert alert-error"><?= e($why) ?></div><?php endif; ?>
        <p class="muted small">Claude writes the summary from this month's headline figures, forecasts, risks and data-quality counts for the modules your role can see. Individual customer records are not sent.</p>
        <?php if ($last): ?>
            <?= ai_label() ?>
            <p class="muted small">Generated <?= e(fdatetime($last['created_at'])) ?></p>
            <div class="ai-answer"><?= ai_render((string)dec($last['response'])) ?></div>
        <?php elseif (!$why): ?>
            <p class="muted">No summary yet. Generate one to get a written overview of sales, operations, finance, service and risks.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php layout_footer(); ?>
