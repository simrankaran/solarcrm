<?php
/* Record detail page: fields, line items, module extras, related lists, timeline, tasks and documents. */

function post_button(string $href, string $label, string $class = 'btn', string $confirm = '', array $hidden = []): string
{
    $h = '<form method="post" action="' . e($href) . '" class="inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field();
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h . '<button type="submit" class="' . e($class) . '">' . e($label) . '</button></form>';
}

function stat_row(array $stats): void
{
    echo '<div class="mini-stats">';
    foreach ($stats as $label => $value) {
        echo '<div><span>' . e($label) . '</span><b>' . $value . '</b></div>';
    }
    echo '</div>';
}

function crud_view(string $mkey, array $mod, int $id): void
{
    $r = row("SELECT * FROM `{$mod['table']}` WHERE id = ? AND " . scope_sql($mkey), [$id]);
    if (!$r) {
        echo '<div class="card empty"><p>Record not found.</p><a class="btn" href="' . e(url($mkey)) . '">Back to ' . e($mod['title']) . '</a></div>';
        return;
    }
    $self = ['a' => 'view', 'id' => $id];
    $title = (string)($r[$mod['name']] ?? '') ?: ($mod['singular'] . ' #' . $id);
    if (!empty($mod['items']) || in_array($mkey, ['tickets', 'amc'], true)) {
        $second = $r['title'] ?? ($r['subject'] ?? ($r['plan_name'] ?? ''));
        $no = $r[$mod['auto'][0]] ?? '';
        $title = trim($no . ($second && $second !== $no ? ' · ' . $second : ''));
    }
    ?>
    <div class="page-head">
        <div>
            <a class="crumb" href="<?= e(url($mkey)) ?>">← <?= e($mod['title']) ?></a>
            <h1><?= e($title) ?> <?= isset($r['status']) ? cell($mkey, 'status', $mod['fields']['status'], $r) : '' ?></h1>
            <p class="muted"><?= !empty($mod['auto']) && !empty($r[$mod['auto'][0]]) ? e($r[$mod['auto'][0]]) . ' · ' : '' ?>Created <?= e(fdate($r['created_at'] ?? '')) ?></p>
        </div>
        <div class="actions">
            <?php
            if ($mkey === 'leads') {
                if (empty($r['customer_id']) && can('leads', 'edit') && can('customers', 'create')) {
                    echo post_button(url('leads', ['a' => 'convert', 'id' => $id]), 'Convert to customer', 'btn btn-success', 'Mark this lead as Won and create a customer record?');
                }
                if (can('surveys', 'create')) echo '<a class="btn" href="' . e(url('surveys', ['a' => 'new', 'lead_id' => $id, 'customer_id' => $r['customer_id'], 'site_address' => trim($r['address'] . ' ' . $r['city'])])) . '">Schedule survey</a>';
                if (can('quotes', 'create')) echo '<a class="btn" href="' . e(url('quotes', ['a' => 'new', 'lead_id' => $id, 'customer_id' => $r['customer_id'], 'system_size_kw' => $r['system_size_kw'], 'system_type' => $r['system_type'], 'title' => trim(num($r['system_size_kw']) . ' kW ' . $r['system_type'] . ' Solar System')])) . '">New quotation</a>';
            }
            if ($mkey === 'customers' && can('projects', 'create')) {
                echo '<a class="btn" href="' . e(url('projects', ['a' => 'new', 'customer_id' => $id, 'address' => $r['address'], 'city' => $r['city']])) . '">New project</a>';
            }
            if ($mkey === 'quotes') {
                echo '<a class="btn" target="_blank" href="' . e(url('quotes', ['a' => 'print', 'id' => $id])) . '">Print / PDF</a>';
                if (can('quotes', 'edit') && can('projects', 'create')) echo post_button(url('quotes', ['a' => 'to_project', 'id' => $id]), 'Create project', 'btn btn-success', 'Mark this quotation as Accepted and create a project?');
                if (can('quotes', 'edit') && can('invoices', 'create')) echo post_button(url('quotes', ['a' => 'to_invoice', 'id' => $id]), 'Create invoice', 'btn', 'Create a draft invoice from this quotation?');
            }
            if ($mkey === 'invoices') {
                echo '<a class="btn" target="_blank" href="' . e(url('invoices', ['a' => 'print', 'id' => $id])) . '">Print / PDF</a>';
                $bal = (float)$r['total'] - (float)$r['amount_paid'];
                if ($bal > 0.005 && $r['status'] !== 'Cancelled' && can('payments', 'create')) {
                    echo '<a class="btn btn-success" href="' . e(url('payments', ['a' => 'new', 'invoice_id' => $id, 'customer_id' => $r['customer_id'], 'amount' => round($bal, 2)])) . '">Record payment</a>';
                }
            }
            if ($mkey === 'projects' && can('invoices', 'create')) {
                echo '<a class="btn" href="' . e(url('invoices', ['a' => 'new', 'project_id' => $id, 'customer_id' => $r['customer_id'], 'title' => $r['name']])) . '">New invoice</a>';
            }
            if ($mkey === 'users' && can('roles') && $r['role_id']) {
                echo '<a class="btn" href="' . e(url('roles', ['a' => 'edit', 'id' => $r['role_id']])) . '">View role</a>';
            }
            if (empty($mod['noedit']) && can($mkey, 'edit')) echo '<a class="btn btn-primary" href="' . e(url($mkey, ['a' => 'edit', 'id' => $id])) . '">Edit</a>';
            if (can($mkey, 'delete')) echo post_button(url($mkey, ['a' => 'delete', 'id' => $id]), 'Delete', 'btn btn-danger', 'Delete this ' . strtolower($mod['singular']) . ' permanently? This cannot be undone.');
            ?>
        </div>
    </div>

    <div class="<?= !empty($mod['timeline']) ? 'view-grid' : '' ?>">
        <div class="view-main">
            <?php view_extras_top($mkey, $r); ?>
            <div class="card">
                <h3 class="card-title">Details</h3>
                <dl class="details">
                    <?php foreach ($mod['fields'] as $key => $f):
                        if ($f['type'] === 'password' || !can_field($f) || ($r[$key] ?? '') === '' || $r[$key] === null) continue;
                        if ($key === 'related_id') continue;
                        $wide = $f['type'] === 'textarea' || !empty($f['full']); ?>
                        <div class="<?= $wide ? 'full' : '' ?>"><dt><?= e($f['label']) ?></dt><dd><?= cell($mkey, $key, $f, $r) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </div>

            <?php if (!empty($mod['items'])):
                $items = rows("SELECT * FROM `{$mod['items']}` WHERE parent_id = ? ORDER BY id", [$id]); ?>
                <div class="card">
                    <h3 class="card-title">Line items</h3>
                    <div class="table-wrap"><table class="table">
                        <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th>Unit</th><th class="num">Rate</th><th class="num">Tax %</th><th class="num">Amount</th></tr></thead>
                        <tbody>
                        <?php foreach ($items as $i => $it): ?>
                            <tr><td><?= $i + 1 ?></td><td><?= e($it['description']) ?></td><td class="num"><?= e(num($it['qty'])) ?></td><td><?= e($it['unit']) ?></td>
                                <td class="num"><?= e(money($it['unit_price'], 2)) ?></td><td class="num"><?= e(num($it['tax_rate'])) ?: '0' ?></td><td class="num"><?= e(money($it['line_total'], 2)) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                    <table class="totals right">
                        <tr><td>Subtotal</td><td class="num"><?= e(money($r['subtotal'], 2)) ?></td></tr>
                        <?php if ((float)$r['discount'] > 0): ?><tr><td>Discount</td><td class="num">− <?= e(money($r['discount'], 2)) ?></td></tr><?php endif; ?>
                        <tr><td>Tax</td><td class="num"><?= e(money($r['tax_total'], 2)) ?></td></tr>
                        <tr class="grand"><td>Grand total</td><td class="num"><?= e(money($r['total'], 2)) ?></td></tr>
                        <?php if ($mkey === 'invoices'): ?>
                            <tr><td>Paid</td><td class="num"><?= e(money($r['amount_paid'], 2)) ?></td></tr>
                            <tr class="grand"><td>Balance due</td><td class="num"><?= e(money((float)$r['total'] - (float)$r['amount_paid'], 2)) ?></td></tr>
                        <?php elseif ((float)($r['subsidy_amount'] ?? 0) > 0): ?>
                            <tr><td>Expected subsidy</td><td class="num">− <?= e(money($r['subsidy_amount'], 2)) ?></td></tr>
                            <tr class="grand"><td>Net cost to customer</td><td class="num"><?= e(money((float)$r['total'] - (float)$r['subsidy_amount'], 2)) ?></td></tr>
                        <?php endif; ?>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($mkey === 'projects') view_milestones($id); ?>

            <?php foreach ($mod['related'] ?? [] as [$rkey, $fkcol, $rtitle]):
                if (!can($rkey)) continue;
                $rmod = modules()[$rkey];
                $rrows = rows("SELECT * FROM `{$rmod['table']}` WHERE `$fkcol` = ? AND " . scope_sql($rkey) . ' ORDER BY id DESC LIMIT 25', [$id]);
                $cols = array_slice(array_values(array_filter($rmod['list'], static fn($c) => $c !== $fkcol)), 0, 6);
                $prefill = ['a' => 'new', $fkcol => $id];
                if ($fkcol !== 'customer_id' && isset($rmod['fields']['customer_id']) && !empty($r['customer_id'])) $prefill['customer_id'] = $r['customer_id'];
                if ($rkey === 'stock' && $fkcol === 'project_id') $prefill['movement_type'] = 'Out';
                if ($rkey === 'stock' && $fkcol === 'supplier_id') $prefill['movement_type'] = 'In'; ?>
                <div class="card">
                    <div class="card-head">
                        <h3 class="card-title"><?= e($rtitle) ?> <span class="count"><?= count($rrows) ?></span></h3>
                        <?php if (can($rkey, 'create')): ?><a class="btn btn-sm" href="<?= e(url($rkey, $prefill)) ?>"><?= icon('plus') ?> Add</a><?php endif; ?>
                    </div>
                    <?php if ($rrows): ?>
                        <div class="table-wrap"><table class="table">
                            <thead><tr><?php foreach ($cols as $c): ?><th class="<?= in_array($rmod['fields'][$c]['type'], ['money', 'number'], true) ? 'num' : '' ?>"><?= e($rmod['fields'][$c]['label']) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                            <?php foreach ($rrows as $rr): ?>
                                <tr><?php foreach ($cols as $i => $c): ?>
                                    <td class="<?= in_array($rmod['fields'][$c]['type'], ['money', 'number'], true) ? 'num' : '' ?>">
                                        <?php if ($i === 0): ?><a class="strong" href="<?= e(url($rkey, ['a' => 'view', 'id' => $rr['id']])) ?>"><?= ($rr[$c] ?? '') === '' || $rr[$c] === null ? '#' . (int)$rr['id'] : strip_tags(cell($rkey, $c, $rmod['fields'][$c], $rr)) ?></a>
                                        <?php else: ?><?= cell($rkey, $c, $rmod['fields'][$c], $rr) ?><?php endif; ?>
                                    </td>
                                <?php endforeach; ?></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php else: ?>
                        <p class="muted pad">Nothing here yet.</p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($mod['timeline'])): ?>
            <div class="view-side">
                <?php view_ai_panel($mkey, $mod, $id, $r); ?>
                <?php view_timeline($mkey, $mod, $id, $r); ?>
                <?php view_tasks($mod, $id); ?>
                <?php view_documents($mod, $id); ?>
                <?php view_history($mod, $id); ?>
            </div>
        <?php else: ?>
            <?php view_history($mod, $id); ?>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * AI panel on a record: rule-based insights (lead score, risks, document checklist) and Claude actions
 * (summary, lead explanation, notes assistant). Read-only: drafts are saved by the employee through the normal note form.
 */
function view_ai_panel(string $mkey, array $mod, int $id, array $r): void
{
    if (!ai_on() || !isset(ai_modules()[$mkey])) return;
    $result = !empty($_GET['ai']) ? ai_result((int)$_GET['ai']) : null;
    if ($result && ($result['entity_type'] !== $mod['singular'] || (int)$result['entity_id'] !== $id)) $result = null;
    $open = !in_array($r['status'] ?? '', ['Won', 'Lost'], true);
    $ins = read_only(static function () use ($mkey, $id, $r, $open) {
        return [
            'risks' => ai_risks(false, $mkey, $id),
            'score' => $mkey === 'leads' && $open ? (lead_scores([$r])[$id] ?? null) : null,
            'docs' => $mkey === 'projects' ? (project_doc_status([$r])[$id] ?? null) : null,
        ];
    });
    $ready = ai_llm_ready();
    $self = url($mkey, ['a' => 'view', 'id' => $id]);
    $sev = static fn(string $s) => '<span class="badge sev-' . e($s) . '">' . e(ucfirst($s)) . '</span>';
    ?>
    <div class="card ai-panel" id="ai">
        <div class="card-head"><h3 class="card-title"><?= icon('sparkle') ?> AI assistant</h3><span class="muted small">read-only</span></div>

        <?php if ($result): ?>
            <div class="ai-result">
                <?php if ($result['feature'] === 'notes' && $result['status'] === 'ok'): ?>
                    <form method="post" action="<?= e(url('do', ['a' => 'note_add'])) ?>" class="note-form"><?= csrf_field() ?>
                        <input type="hidden" name="entity_type" value="<?= e($mod['singular']) ?>">
                        <input type="hidden" name="entity_id" value="<?= $id ?>">
                        <input type="hidden" name="ai_assisted" value="1">
                        <div class="ai-label"><?= icon('sparkle') ?> <b>AI draft</b> · review and edit it. Nothing is saved until you click Save.</div>
                        <textarea name="body" rows="10" required><?= e($result['text']) ?></textarea>
                        <div class="note-row">
                            <select name="itype"><?php foreach (['Meeting', 'Call', 'Site Visit', 'Note', 'Email', 'WhatsApp'] as $t): ?><option><?= $t ?></option><?php endforeach; ?></select>
                            <?php if ($mkey === 'leads' && can('leads', 'edit')): ?><input type="date" name="next_follow_up" title="Set next follow-up date"><?php endif; ?>
                            <button class="btn btn-primary" type="submit">Save to timeline</button>
                            <a class="btn" href="<?= e($self) ?>">Discard</a>
                        </div>
                    </form>
                <?php else: ?>
                    <?= ai_label() ?>
                    <div class="ai-answer"><?= ai_render($result['text']) ?></div>
                    <?= ai_sources_html($result) ?>
                    <a class="small" href="<?= e($self) ?>">Close</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($ins['score']): $s = $ins['score']; $tone = $s['score'] >= 75 ? 'green' : ($s['score'] >= 50 ? 'blue' : ($s['score'] >= 30 ? 'amber' : 'red')); ?>
            <div class="lead-score">
                <div class="score-big score-<?= $tone ?>"><b><?= (int)$s['score'] ?></b><small>/100</small></div>
                <div><b>Lead score: <?= e($s['band']) ?></b><div class="small"><?= e($s['recommendation']) ?></div></div>
            </div>
            <details class="ai-details">
                <summary>Why this score</summary>
                <ul class="factor-list">
                    <?php foreach ($s['factors'] as $f): ?>
                        <li><span><?= e($f['label']) ?> <small class="muted"><?= e(implode(', ', $f['detail'])) ?></small></span><b><?= (int)$f['points'] ?>/<?= (int)$f['max'] ?></b></li>
                    <?php endforeach; ?>
                    <?php foreach ($s['penalties'] as [$label, $pts]): ?><li class="text-red"><span><?= e($label) ?></span><b><?= (int)$pts ?></b></li><?php endforeach; ?>
                </ul>
                <?php if ($s['missing']): ?><p class="small"><b>Missing information:</b> <?= e(implode(', ', $s['missing'])) ?></p><?php endif; ?>
                <?php if ($s['hidden']): ?><p class="small muted">Your role cannot see <?= e(implode(' or ', $s['hidden'])) ?>, so they were not counted.</p><?php endif; ?>
            </details>
        <?php endif; ?>

        <?php if ($ins['docs'] && $ins['docs']['required']): $d = $ins['docs']; ?>
            <div class="ai-docs">
                <b class="small">Documents expected at this stage</b>
                <ul class="doc-check">
                    <?php foreach ($d['required'] as $type): $ok = in_array($type, $d['present'], true); ?>
                        <li class="<?= $ok ? 'ok' : 'missing' ?>"><?= $ok ? '✔' : '✕' ?> <?= e($type) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($d['missing']): ?><small class="muted">Upload missing files below (on this project or the customer) and choose their document type.</small><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($ins['risks']): ?>
            <ul class="ai-list compact">
                <?php foreach ($ins['risks'] as $rk): ?>
                    <li><span><?= $sev($rk['severity']) ?> <b><?= e($rk['type']) ?></b></span><small><?= e($rk['reason']) ?></small><small class="muted">Suggestion: <?= e($rk['next']) ?></small></li>
                <?php endforeach; ?>
            </ul>
        <?php elseif (!$ins['score'] && !$ins['docs']): ?>
            <p class="muted small">No risks detected on this record.</p>
        <?php endif; ?>
        <?php if ($ins['score'] || $ins['risks'] || $ins['docs']): ?><p class="muted tiny">AI insight, calculated in your CRM from the records you can see. A suggestion, not a decision.</p><?php endif; ?>

        <?php if ($ready): ?>
            <div class="ai-actions">
                <form method="post" action="<?= e(url('ai')) ?>" class="inline" data-busy="Summarising…"><?= csrf_field() ?>
                    <input type="hidden" name="do" value="summary"><input type="hidden" name="module" value="<?= e($mkey) ?>"><input type="hidden" name="id" value="<?= $id ?>">
                    <button class="btn btn-sm" type="submit">Summarise record</button>
                </form>
                <?php if ($ins['score']): ?>
                    <form method="post" action="<?= e(url('ai')) ?>" class="inline" data-busy="Explaining…"><?= csrf_field() ?>
                        <input type="hidden" name="do" value="explain_lead"><input type="hidden" name="module" value="leads"><input type="hidden" name="id" value="<?= $id ?>">
                        <button class="btn btn-sm" type="submit">Explain score</button>
                    </form>
                <?php endif; ?>
            </div>
            <details class="ai-details" <?= $result && $result['feature'] === 'notes' && $result['status'] !== 'ok' ? 'open' : '' ?>>
                <summary>Notes assistant</summary>
                <form method="post" action="<?= e(url('ai')) ?>" data-busy="Writing a draft…"><?= csrf_field() ?>
                    <input type="hidden" name="do" value="notes"><input type="hidden" name="module" value="<?= e($mkey) ?>"><input type="hidden" name="id" value="<?= $id ?>">
                    <textarea name="rough" rows="4" maxlength="6000" required placeholder="Paste rough notes from a call, meeting or site visit. The AI suggests a structured note; you review it before saving."></textarea>
                    <button class="btn btn-sm" type="submit"><?= icon('sparkle') ?> Draft a structured note</button>
                </form>
            </details>
        <?php elseif (($why = ai_unavailable_reason()) !== null): ?>
            <p class="muted tiny"><?= e($why) ?></p>
        <?php endif; ?>
    </div>
    <?php
}

/** Field-by-field change history for one record, from the audit log. */
function view_history(array $mod, int $id): void
{
    $entries = rows('SELECT * FROM audit_log WHERE entity_type = ? AND entity_id = ? ORDER BY id DESC LIMIT 30', [$mod['singular'], $id]);
    if (!$entries) return;
    $canAudit = can('activity');
    ?>
    <div class="card">
        <div class="card-head">
            <h3 class="card-title">Change history</h3>
            <?php if ($canAudit): ?><a href="<?= e(url('activity', ['entity' => $mod['singular'], 'eid' => $id])) ?>">Full audit →</a><?php endif; ?>
        </div>
        <ul class="history">
            <?php foreach ($entries as $h): $changes = json_decode((string)$h['changes'], true) ?: []; ?>
                <li>
                    <div class="tl-head"><b><?= e($h['action']) ?></b><span class="muted"><?= e($h['user_name'] ?? 'System') ?> · <?= e(fdatetime($h['created_at'])) ?><?= $h['via'] && $h['via'] !== 'web' ? ' · ' . e($h['via']) : '' ?></span></div>
                    <?php if ($changes && strpos($h['action'], 'Created') !== 0 && strpos($h['action'], 'Deleted') !== 0): ?>
                        <table class="diff">
                            <?php foreach (array_slice($changes, 0, 12, true) as $field => [$before, $after]): ?>
                                <tr><td><?= e($field) ?></td><td class="old"><?= e($before) === '' ? '<span class="muted">empty</span>' : e($before) ?></td><td>→</td><td class="new"><?= e($after) === '' ? '<span class="muted">empty</span>' : e($after) ?></td></tr>
                            <?php endforeach; ?>
                        </table>
                    <?php elseif ($h['summary'] && strpos($h['action'], 'Created') !== 0): ?>
                        <div class="muted small"><?= e($h['summary']) ?></div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php
}

function view_extras_top(string $mkey, array $r): void
{
    $id = (int)$r['id'];
    if ($mkey === 'users') {
        $role = $r['role_id'] ? row('SELECT * FROM roles WHERE id = ?', [$r['role_id']]) : null;
        echo '<div class="card"><div class="card-head"><h3 class="card-title">Access · ' . e($role['name'] ?? 'No role') . '</h3>'
            . ($role && can('roles') ? '<a href="' . e(url('roles', ['a' => 'edit', 'id' => $role['id']])) . '">Edit role →</a>' : '') . '</div>';
        if (!$role) {
            echo '<p class="muted">This user has no role, so they can only see the dashboard and calendar.</p>';
        } else {
            if ($role['description']) echo '<p class="muted">' . e($role['description']) . '</p>';
            perm_matrix(load_role_perms((int)$role['id']), false, (int)$role['is_system'] === 1);
        }
        echo '</div>';
    }
    if ($mkey === 'customers' && can('invoices')) {
        $inv = row("SELECT COALESCE(SUM(total),0) t, COALESCE(SUM(amount_paid),0) p FROM invoices WHERE customer_id = ? AND status <> 'Cancelled'", [$id]);
        $kw = val("SELECT COALESCE(SUM(system_size_kw),0) FROM projects WHERE customer_id = ? AND status <> 'Cancelled'", [$id]);
        stat_row([
            'Installed / planned capacity' => e(num($kw) ?: '0') . ' kW',
            'Total invoiced' => e(money($inv['t'])),
            'Received' => e(money($inv['p'])),
            'Outstanding' => '<span class="' . ((float)$inv['t'] - (float)$inv['p'] > 0.005 ? 'text-red' : '') . '">' . e(money((float)$inv['t'] - (float)$inv['p'])) . '</span>',
        ]);
    }
    if ($mkey === 'projects' && can('invoices')) {
        $invoiced = (float)val("SELECT COALESCE(SUM(total),0) FROM invoices WHERE project_id = ? AND status <> 'Cancelled'", [$id]);
        $received = (float)val("SELECT COALESCE(SUM(amount_paid),0) FROM invoices WHERE project_id = ? AND status <> 'Cancelled'", [$id]);
        $expenses = (float)val('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE project_id = ?', [$id]);
        $material = (float)val("SELECT COALESCE(SUM(sm.qty * COALESCE(sm.unit_cost, p.purchase_price, 0)),0) FROM stock_movements sm JOIN products p ON p.id = sm.product_id WHERE sm.project_id = ? AND sm.movement_type = 'Out'", [$id]);
        $contract = (float)$r['contract_value'];
        $margin = $contract - $expenses - $material;
        $stats = [
            'Contract value' => e(money($contract)),
            'Invoiced' => e(money($invoiced)),
            'Received' => e(money($received)),
        ];
        if (can('costs')) {
            $stats['Expenses + material'] = e(money($expenses + $material));
            $stats['Estimated margin'] = '<span class="' . ($margin < 0 ? 'text-red' : 'text-green') . '">' . e(money($margin)) . ($contract > 0 ? ' (' . round($margin / $contract * 100) . '%)' : '') . '</span>';
        }
        stat_row($stats);
    }
    if ($mkey === 'leads' && (float)$r['monthly_bill'] > 0) {
        $tariff = (float)setting('tariff_per_unit', '8');
        $gen = (float)setting('units_per_kw_day', '4') * 30;
        $kw = $tariff > 0 && $gen > 0 ? (float)$r['monthly_bill'] / $tariff / $gen : 0;
        stat_row([
            'Monthly bill' => e(money($r['monthly_bill'])),
            'Estimated usage' => e(num($tariff > 0 ? (float)$r['monthly_bill'] / $tariff : 0)) . ' kWh / month',
            'Suggested system' => e(num(ceil($kw * 2) / 2)) . ' kW',
            'Budget estimate' => e(money(ceil($kw * 2) / 2 * (float)setting('cost_per_kw', '55000'))),
        ]);
    }
}

function view_milestones(int $projectId): void
{
    $ms = rows('SELECT * FROM project_milestones WHERE project_id = ? ORDER BY sort_order, id', [$projectId]);
    $canEdit = can('projects', 'edit');
    $done = count(array_filter($ms, static fn($m) => $m['status'] === 'Done'));
    $pct = $ms ? (int)round($done / count($ms) * 100) : 0;
    ?>
    <div class="card" id="milestones">
        <div class="card-head">
            <h3 class="card-title">Installation milestones <span class="count"><?= $done ?>/<?= count($ms) ?></span></h3>
            <span class="muted"><?= $pct ?>% complete</span>
        </div>
        <div class="progress"><span style="width:<?= $pct ?>%"></span></div>
        <ul class="milestones">
            <?php foreach ($ms as $m):
                $late = $m['status'] !== 'Done' && $m['due_date'] && $m['due_date'] < date('Y-m-d'); ?>
                <li class="ms-<?= e(strtolower(str_replace(' ', '-', $m['status']))) ?>">
                    <span class="ms-dot"></span>
                    <span class="ms-name"><?= e($m['name']) ?>
                        <?php if ($m['done_date']): ?><small class="muted">done <?= e(fdate($m['done_date'])) ?></small><?php endif; ?>
                        <?php if ($late): ?><small class="text-red">overdue</small><?php endif; ?>
                    </span>
                    <?php if ($canEdit): ?>
                        <form method="post" action="<?= e(url('do', ['a' => 'ms_update'])) ?>" class="ms-form"><?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                            <input type="date" name="due_date" value="<?= e($m['due_date']) ?>" title="Due date" class="autosubmit">
                            <select name="status" class="autosubmit">
                                <?php foreach (['Pending', 'In Progress', 'Done'] as $s): ?><option <?= $m['status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
                            </select>
                        </form>
                        <?= post_button(url('do', ['a' => 'ms_delete']), '✕', 'link', 'Remove this milestone?', ['id' => $m['id']]) ?>
                    <?php else: ?>
                        <small class="muted"><?= e($m['due_date'] ? fdate($m['due_date']) : '') ?></small> <?= badge($m['status'] === 'Done' ? 'Done' : $m['status']) ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($canEdit): ?>
            <form method="post" action="<?= e(url('do', ['a' => 'ms_add'])) ?>" class="inline-form"><?= csrf_field() ?>
                <input type="hidden" name="project_id" value="<?= $projectId ?>">
                <input type="text" name="name" placeholder="Add a milestone..." maxlength="150" required>
                <button class="btn" type="submit">Add</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
}

function view_timeline(string $mkey, array $mod, int $id, array $r): void
{
    $notes = rows('SELECT i.*, u.name AS user_name FROM interactions i LEFT JOIN users u ON u.id = i.user_id WHERE i.entity_type = ? AND i.entity_id = ? ORDER BY i.id DESC LIMIT 100', [$mod['singular'], $id]);
    $me = user();
    ?>
    <div class="card">
        <h3 class="card-title">Activity timeline</h3>
        <form method="post" action="<?= e(url('do', ['a' => 'note_add'])) ?>" class="note-form"><?= csrf_field() ?>
            <input type="hidden" name="entity_type" value="<?= e($mod['singular']) ?>">
            <input type="hidden" name="entity_id" value="<?= $id ?>">
            <textarea name="body" rows="3" placeholder="Log a call, meeting or note..." required></textarea>
            <div class="note-row">
                <select name="itype">
                    <?php foreach (['Note', 'Call', 'Email', 'Meeting', 'WhatsApp', 'Site Visit'] as $t): ?><option><?= $t ?></option><?php endforeach; ?>
                </select>
                <?php if ($mkey === 'leads'): ?>
                    <input type="date" name="next_follow_up" title="Set next follow-up date" value="">
                <?php endif; ?>
                <button class="btn btn-primary" type="submit">Add</button>
            </div>
            <?php if ($mkey === 'leads'): ?><small class="muted">Optional date sets the next follow-up<?= $r['next_follow_up'] ? ' (currently ' . e(fdate($r['next_follow_up'])) . ')' : '' ?>.</small><?php endif; ?>
        </form>
        <ul class="timeline">
            <?php foreach ($notes as $n): ?>
                <li>
                    <div class="tl-head"><span class="tl-type tl-<?= e(strtolower(str_replace(' ', '', $n['itype']))) ?>"><?= e($n['itype']) ?></span>
                        <?php if (!empty($n['ai_assisted'])): ?><span class="tl-ai" title="Drafted with the AI notes assistant, reviewed and saved by <?= e($n['user_name'] ?? 'the user') ?>"><?= icon('sparkle') ?> AI-assisted</span><?php endif; ?>
                        <span class="muted"><?= e($n['user_name'] ?? 'System') ?> · <?= e(fdatetime($n['created_at'])) ?></span>
                        <?php if ((int)$n['user_id'] === (int)$me['id'] || can($mkey, 'delete')): ?>
                            <?= post_button(url('do', ['a' => 'note_delete']), '✕', 'link', 'Delete this entry?', ['id' => $n['id']]) ?>
                        <?php endif; ?>
                    </div>
                    <div class="tl-body"><?= nl2br(e($n['body'])) ?></div>
                </li>
            <?php endforeach; ?>
            <?php if (!$notes): ?><li class="muted">No activity logged yet.</li><?php endif; ?>
        </ul>
    </div>
    <?php
}

function view_tasks(array $mod, int $id): void
{
    if (!can('tasks')) return;
    $tasks = rows("SELECT t.*, u.name AS user_name FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.related_type = ? AND t.related_id = ? AND " . scope_sql('tasks', 't') . " ORDER BY (t.status = 'Completed'), t.due_date IS NULL, t.due_date LIMIT 30", [$mod['singular'], $id]);
    ?>
    <div class="card">
        <div class="card-head">
            <h3 class="card-title">Tasks <span class="count"><?= count($tasks) ?></span></h3>
            <?php if (can('tasks', 'create')): ?><a class="btn btn-sm" href="<?= e(url('tasks', ['a' => 'new', 'related_type' => $mod['singular'], 'related_id' => $id])) ?>"><?= icon('plus') ?> Add</a><?php endif; ?>
        </div>
        <ul class="task-list">
            <?php foreach ($tasks as $t): $late = $t['status'] !== 'Completed' && $t['due_date'] && $t['due_date'] < date('Y-m-d'); ?>
                <li class="<?= $t['status'] === 'Completed' ? 'done' : '' ?>">
                    <?php if ($t['status'] !== 'Completed' && can('tasks', 'edit')): ?>
                        <?= post_button(url('do', ['a' => 'task_done']), '○', 'link task-check', '', ['id' => $t['id']]) ?>
                    <?php elseif ($t['status'] !== 'Completed'): ?><span class="task-check">○</span>
                    <?php else: ?><span class="task-check text-green">●</span><?php endif; ?>
                    <div><a href="<?= e(url('tasks', ['a' => 'view', 'id' => $t['id']])) ?>"><?= e($t['title']) ?></a>
                        <small class="<?= $late ? 'text-red' : 'muted' ?>"><?= e($t['due_date'] ? fdate($t['due_date']) : 'No due date') ?><?= $t['user_name'] ? ' · ' . e($t['user_name']) : '' ?></small></div>
                </li>
            <?php endforeach; ?>
            <?php if (!$tasks): ?><li class="muted">No tasks.</li><?php endif; ?>
        </ul>
    </div>
    <?php
}

function view_documents(array $mod, int $id): void
{
    $docs = rows('SELECT * FROM documents WHERE entity_type = ? AND entity_id = ? ORDER BY id DESC', [$mod['singular'], $id]);
    $mk = module_by_singular($mod['singular']);
    $canEdit = can($mk, 'edit');
    $aiDocs = ai_llm_ready() && setting('ai_documents', '1') === '1';
    ?>
    <div class="card">
        <h3 class="card-title">Documents <span class="count"><?= count($docs) ?></span></h3>
        <ul class="doc-list">
            <?php foreach ($docs as $d):
                $ext = strtolower(pathinfo($d['original_name'], PATHINFO_EXTENSION)); ?>
                <li>
                    <a href="<?= e(url('do', ['a' => 'doc_download', 'id' => $d['id']])) ?>"><?= e($d['title']) ?></a>
                    <small class="muted"><?= e(strtoupper($ext)) ?> · <?= number_format($d['file_size'] / 1024) ?> KB · <?= e(fdate($d['created_at'])) ?></small>
                    <?php if ($canEdit): ?>
                        <form method="post" action="<?= e(url('do', ['a' => 'doc_type'])) ?>" class="inline doc-type-form"><?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                            <select name="doc_type" class="autosubmit" title="Document type" aria-label="Document type">
                                <option value=""><?= $d['doc_type'] ? 'No type' : 'Set type…' ?></option>
                                <?php foreach (DOC_TYPES as $t): ?><option <?= $d['doc_type'] === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
                            </select>
                        </form>
                    <?php elseif ($d['doc_type']): ?><small class="doc-type"><?= e($d['doc_type']) ?></small><?php endif; ?>
                    <?php if ($aiDocs && in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'txt', 'csv'], true)): ?>
                        <form method="post" action="<?= e(url('ai')) ?>" class="inline" data-busy="Reading the document…"><?= csrf_field() ?>
                            <input type="hidden" name="do" value="document"><input type="hidden" name="module" value="<?= e($mk) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="doc" value="<?= (int)$d['id'] ?>">
                            <button class="link" type="submit" title="Read this document with AI: extract details, compare with the record, list what is missing"><?= icon('sparkle') ?> AI check</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($canEdit): ?><?= post_button(url('do', ['a' => 'doc_delete']), '✕', 'link', 'Delete this document?', ['id' => $d['id']]) ?><?php endif; ?>
                </li>
            <?php endforeach; ?>
            <?php if (!$docs): ?><li class="muted">Site photos, electricity bills, ID proofs, agreements...</li><?php endif; ?>
        </ul>
        <form method="post" enctype="multipart/form-data" action="<?= e(url('do', ['a' => 'doc_upload'])) ?>" class="upload-form"><?= csrf_field() ?>
            <input type="hidden" name="entity_type" value="<?= e($mod['singular']) ?>">
            <input type="hidden" name="entity_id" value="<?= $id ?>">
            <input type="text" name="title" placeholder="Title (optional)" maxlength="180">
            <select name="doc_type" aria-label="Document type"><option value="">Document type (optional)</option><?php foreach (DOC_TYPES as $t): ?><option><?= e($t) ?></option><?php endforeach; ?></select>
            <input type="file" name="file" required>
            <button class="btn" type="submit">Upload</button>
        </form>
    </div>
    <?php
}
