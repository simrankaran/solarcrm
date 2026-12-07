<?php
$term = trim((string)($_GET['q'] ?? ''));
$results = [];
if (mb_strlen($term) >= 2) {
    foreach (['leads', 'customers', 'projects', 'quotes', 'invoices', 'tickets', 'products', 'suppliers', 'amc', 'surveys'] as $mk) {
        if (!can($mk)) continue;
        $m = $mods[$mk];
        $parts = [];
        $params = [];
        foreach ($m['search'] as $c) {
            $parts[] = "`$c` LIKE ?";
            $params[] = '%' . $term . '%';
        }
        $found = rows("SELECT * FROM `{$m['table']}` WHERE (" . implode(' OR ', $parts) . ') AND ' . scope_sql($mk) . ' ORDER BY id DESC LIMIT 10', $params);
        if ($found) $results[$mk] = $found;
    }
}
layout_header('Search', 'search');
?>
<div class="page-head"><div><h1>Search</h1><p class="muted"><?= $term === '' ? 'Type in the search box above.' : 'Results for “' . e($term) . '”' ?></p></div>
    <?php if (ai_on() && $term !== ''): ?><div class="actions"><a class="btn btn-ai" href="<?= e(url('ai', ['tab' => 'search', 'q' => $term])) ?>"><?= icon('sparkle') ?> Search with AI</a></div><?php endif; ?>
</div>
<?php if (ai_on() && $term !== ''): ?><p class="muted small">Keyword search matches names and numbers. For questions like “hot commercial leads with no survey yet”, use <a href="<?= e(url('ai', ['tab' => 'search', 'q' => $term])) ?>">AI search</a>.</p><?php endif; ?>
<?php if ($term !== '' && !$results): ?>
    <div class="card empty"><p>No matches found<?= mb_strlen($term) < 2 ? ' — type at least 2 characters' : '' ?>.</p></div>
<?php endif; ?>
<?php foreach ($results as $mk => $found): $m = $mods[$mk]; $cols = array_slice($m['list'], 0, 5); ?>
    <div class="card">
        <div class="card-head"><h3 class="card-title"><?= e($m['title']) ?> <span class="count"><?= count($found) ?></span></h3><a href="<?= e(url($mk, ['q' => $term])) ?>">See all →</a></div>
        <div class="table-wrap"><table class="table">
            <thead><tr><?php foreach ($cols as $c): ?><th><?= e($m['fields'][$c]['label']) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($found as $r): ?>
                <tr><?php foreach ($cols as $i => $c): ?>
                    <td><?php if ($i === 0): ?><a class="strong" href="<?= e(url($mk, ['a' => 'view', 'id' => $r['id']])) ?>"><?= ($r[$c] ?? '') === '' ? '#' . (int)$r['id'] : strip_tags(cell($mk, $c, $m['fields'][$c], $r)) ?></a><?php else: ?><?= cell($mk, $c, $m['fields'][$c], $r) ?><?php endif; ?></td>
                <?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
<?php endforeach; ?>
<?php layout_footer(); ?>
