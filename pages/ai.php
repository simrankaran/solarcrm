<?php
/*
 * AI Assistant: chat and AI search over the records the employee can see, the record-level AI actions
 * (summary, notes assistant, lead explanation, document check) and, for auditors, the AI activity log.
 * The AI is read-only: nothing here changes CRM data. Drafts are saved only by the employee, through the normal forms.
 */
$me = (int)uid();
$tab = in_array($_GET['tab'] ?? '', ['chat', 'search', 'activity'], true) ? $_GET['tab'] : 'chat';
if ($tab === 'activity' && !can('activity')) deny();

/** Run a Claude call without holding the session lock (other tabs stay usable), then reopen it for messages. */
$runAi = static function (callable $fn) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    try {
        return $fn();
    } finally {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) @session_start();
    }
};

if ($isPost) {
    $do = (string)($_POST['do'] ?? '');
    if (setting('ai_enabled', '1') !== '1') {
        flash('AI features are switched off for this workspace.', 'error');
        redirect(url('dashboard'));
    }
    if ($do === 'delete_chat') {
        $cid = (int)($_POST['chat'] ?? 0);
        if (val('SELECT COUNT(*) FROM ai_chats WHERE id = ? AND user_id = ?', [$cid, $me])) {
            q('DELETE FROM ai_chat_messages WHERE chat_id = ?', [$cid]);
            q('DELETE FROM ai_chats WHERE id = ?', [$cid]);
            flash('Conversation deleted.');
        }
        redirect(url('ai'));
    }
    if (($why = ai_unavailable_reason()) !== null) {
        flash($why, 'error');
        redirect(url('ai'));
    }

    if ($do === 'ask') {
        $question = trim((string)($_POST['question'] ?? ''));
        $mode = ($_POST['mode'] ?? '') === 'search' ? 'search' : 'chat';
        $cid = (int)($_POST['chat'] ?? 0);
        if ($question === '') redirect(url('ai', ['tab' => $mode, 'chat' => $cid ?: null]));
        $question = mb_substr($question, 0, 2000);
        if (!$cid || !val('SELECT COUNT(*) FROM ai_chats WHERE id = ? AND user_id = ?', [$cid, $me])) {
            q('INSERT INTO ai_chats (user_id, title, mode) VALUES (?, ?, ?)', [$me, enc(mb_substr($question, 0, 90)), $mode]);
            $cid = (int)db()->lastInsertId();
        }
        $res = $runAi(static fn() => ai_chat_ask($cid, $question, $mode));
        if (!$res['ok'] && $res['status'] === 'blocked') flash($res['error'], 'error');
        redirect(url('ai', ['tab' => $mode, 'chat' => $cid]) . '#last');
    }

    // Record-level actions. Each returns to the record with the result shown in its AI panel.
    $mk = (string)($_POST['module'] ?? '');
    $rid = (int)($_POST['id'] ?? 0);
    if (!isset(ai_modules()[$mk]) || !can($mk) || !record_visible($mk, $rid)) {
        flash('Record not found.', 'error');
        redirect(url('ai'));
    }
    $back = static fn(?int $req) => redirect(url($mk, ['a' => 'view', 'id' => $rid] + ($req ? ['ai' => $req] : [])) . '#ai');
    switch ($do) {
        case 'summary':
            $res = $runAi(static fn() => ai_record_summary($mk, $rid));
            break;
        case 'explain_lead':
            if ($mk !== 'leads') $back(null);
            $res = $runAi(static fn() => ai_explain_lead($rid));
            break;
        case 'notes':
            $rough = trim((string)($_POST['rough'] ?? ''));
            if ($rough === '') { flash('Type or paste your rough notes first.', 'error'); $back(null); }
            $res = $runAi(static fn() => ai_notes_draft($mk, $rid, mb_substr($rough, 0, 6000)));
            break;
        case 'document':
            $res = $runAi(static fn() => ai_analyse_document((int)($_POST['doc'] ?? 0)));
            break;
        default:
            $back(null);
    }
    if (empty($res['ok'])) flash($res['error'] ?? 'The AI request failed.', 'error');
    $back($res['request_id'] ?? null);
}

/* ------------------------------ AI activity (auditors) ------------------------------ */
if ($tab === 'activity') {
    $detail = (int)($_GET['req'] ?? 0);
    if ($detail) {
        $r = row('SELECT r.*, u.name AS user_name FROM ai_requests r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = ?', [$detail]);
        if (!$r) redirect(url('ai', ['tab' => 'activity']));
        audit('Viewed AI request #' . $detail, null, null, 'Asked by ' . ($r['user_name'] ?? 'unknown') . ' · ' . (AI_FEATURES[$r['feature']] ?? $r['feature']), null, 'security');
    }
    $f = ['user' => (int)($_GET['user'] ?? 0), 'feature' => isset(AI_FEATURES[$_GET['feature'] ?? '']) ? (string)$_GET['feature'] : ''];
    $where = ['1=1'];
    $params = [];
    if ($f['user']) { $where[] = 'r.user_id = ?'; $params[] = $f['user']; }
    if ($f['feature'] !== '') { $where[] = 'r.feature = ?'; $params[] = $f['feature']; }
    $list = rows('SELECT r.*, u.name AS user_name FROM ai_requests r LEFT JOIN users u ON u.id = r.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY r.id DESC LIMIT 200', $params);
    $month = row("SELECT COUNT(*) n, COALESCE(SUM(input_tokens + cache_read_tokens + cache_write_tokens),0) tin, COALESCE(SUM(output_tokens),0) tout, SUM(status = 'ok') ok,
                         COALESCE(SUM(records_read),0) recs FROM ai_requests WHERE created_at >= ?", [date('Y-m-01')]);
    $byUser = rows('SELECT u.name, COUNT(*) n, SUM(r.input_tokens + r.output_tokens + r.cache_read_tokens + r.cache_write_tokens) t FROM ai_requests r LEFT JOIN users u ON u.id = r.user_id WHERE r.created_at >= ? GROUP BY r.user_id, u.name ORDER BY n DESC LIMIT 10', [date('Y-m-01')]);
}

/* ------------------------------ Chat data ------------------------------ */
$chatId = (int)($_GET['chat'] ?? 0);
$chat = $chatId ? row('SELECT * FROM ai_chats WHERE id = ? AND user_id = ?', [$chatId, $me]) : null;
if ($chat && $tab !== 'activity') $tab = $chat['mode'] === 'search' ? 'search' : 'chat';
$messages = $chat ? rows('SELECT m.*, r.records_json, r.tool_calls, r.id AS rid FROM ai_chat_messages m LEFT JOIN ai_requests r ON r.id = m.request_id WHERE m.chat_id = ? ORDER BY m.id', [$chat['id']]) : [];
$chats = rows('SELECT id, title, mode, updated_at FROM ai_chats WHERE user_id = ? ORDER BY updated_at DESC LIMIT 40', [$me]);
$why = ai_unavailable_reason();
$prefill = trim((string)($_GET['q'] ?? ''));

layout_header('AI Assistant', 'ai');
?>
<div class="page-head">
    <div>
        <h1><?= icon('sparkle') ?> AI Assistant</h1>
        <p class="muted">Answers from the CRM records <b>you</b> can access. It can explain, summarise and suggest, but it is read-only: it never creates, changes, approves or sends anything.</p>
    </div>
    <div class="actions">
        <?php if (can('ai_insights')): ?><a class="btn" href="<?= e(url('ai_insights')) ?>"><?= icon('radar') ?> AI Insights</a><?php endif; ?>
    </div>
</div>
<div class="tabs">
    <a class="<?= $tab === 'chat' ? 'active' : '' ?>" href="<?= e(url('ai')) ?>">Assistant</a>
    <a class="<?= $tab === 'search' ? 'active' : '' ?>" href="<?= e(url('ai', ['tab' => 'search'])) ?>">AI search</a>
    <?php if (can('activity')): ?><a class="<?= $tab === 'activity' ? 'active' : '' ?>" href="<?= e(url('ai', ['tab' => 'activity'])) ?>">AI activity log</a><?php endif; ?>
</div>

<?php if ($tab === 'activity'): ?>
    <?php stat_row([
        'Requests this month' => number_format((int)$month['n']),
        'Succeeded' => number_format((int)$month['ok']),
        'Input tokens' => number_format((int)$month['tin']),
        'Output tokens' => number_format((int)$month['tout']),
        'Records read' => number_format((int)$month['recs']),
    ]); ?>
    <?php if (!empty($r) && $detail): ?>
        <div class="card">
            <div class="card-head"><h3 class="card-title">Request #<?= (int)$r['id'] ?> · <?= e(AI_FEATURES[$r['feature']] ?? $r['feature']) ?></h3><a href="<?= e(url('ai', ['tab' => 'activity'])) ?>">Close</a></div>
            <dl class="details">
                <div><dt>Asked by</dt><dd><?= e($r['user_name'] ?? '—') ?></dd></div>
                <div><dt>When</dt><dd><?= e(fdatetime($r['created_at'])) ?></dd></div>
                <div><dt>Model</dt><dd><?= e($r['model']) ?></dd></div>
                <div><dt>Status</dt><dd><?= badge($r['status'] === 'ok' ? 'OK' : ucfirst($r['status'])) ?> <?= e($r['error'] ?? '') ?></dd></div>
                <div><dt>Tokens (in / out / cached)</dt><dd><?= number_format($r['input_tokens']) ?> / <?= number_format($r['output_tokens']) ?> / <?= number_format($r['cache_read_tokens']) ?></dd></div>
                <div><dt>Duration</dt><dd><?= number_format(((int)$r['duration_ms']) / 1000, 1) ?> s</dd></div>
                <div class="full"><dt>Records read</dt><dd><?php
                    $json = json_decode((string)$r['records_json'], true) ?: [];
                    if (!$json) echo '<span class="muted">none</span>';
                    foreach ($json as $m => $ids) {
                        echo '<div><b>' . e(modules()[$m]['title'] ?? $m) . '</b>: ' . ($ids ? implode(', ', array_map(static fn($i) => '#' . (int)$i, array_slice($ids, 0, 100))) . (count($ids) > 100 ? ' …' : '') : 'totals only') . '</div>';
                    } ?></dd></div>
                <div class="full"><dt>Question / input</dt><dd><pre class="ai-pre"><?= e($r['prompt'] ? dec($r['prompt']) : '') ?></pre></dd></div>
                <div class="full"><dt>Answer</dt><dd><div class="ai-answer"><?= $r['response'] ? ai_render((string)dec($r['response'])) : '<span class="muted">—</span>' ?></div></dd></div>
            </dl>
        </div>
    <?php endif; ?>
    <div class="card">
        <form method="get" class="filters">
            <input type="hidden" name="p" value="ai"><input type="hidden" name="tab" value="activity">
            <select name="user" class="autosubmit"><option value="">All users</option>
                <?php foreach (rows('SELECT id, name FROM users ORDER BY name') as $uu): ?><option value="<?= (int)$uu['id'] ?>" <?= $f['user'] === (int)$uu['id'] ? 'selected' : '' ?>><?= e($uu['name']) ?></option><?php endforeach; ?>
            </select>
            <select name="feature" class="autosubmit"><option value="">All features</option>
                <?php foreach (AI_FEATURES as $fk => $fl): ?><option value="<?= e($fk) ?>" <?= $f['feature'] === $fk ? 'selected' : '' ?>><?= e($fl) ?></option><?php endforeach; ?>
            </select>
        </form>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>When</th><th>User</th><th>Feature</th><th>Record</th><th>Status</th><th class="num">Records read</th><th class="num">Tokens</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($list as $l): ?>
                <tr>
                    <td><?= e(fdatetime($l['created_at'])) ?></td>
                    <td><?= e($l['user_name'] ?? '—') ?></td>
                    <td><?= e(AI_FEATURES[$l['feature']] ?? $l['feature']) ?></td>
                    <td><?= $l['entity_type'] ? e($l['entity_type'] . ' #' . $l['entity_id']) : '<span class="muted">—</span>' ?></td>
                    <td><?= badge($l['status'] === 'ok' ? 'OK' : ucfirst($l['status'])) ?></td>
                    <td class="num"><?= number_format((int)$l['records_read']) ?></td>
                    <td class="num"><?= number_format($l['input_tokens'] + $l['output_tokens'] + $l['cache_read_tokens'] + $l['cache_write_tokens']) ?></td>
                    <td><a href="<?= e(url('ai', ['tab' => 'activity', 'req' => $l['id']] + array_filter($f))) ?>">Details</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$list): ?><tr><td colspan="8" class="muted">No AI requests yet.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <?php if ($byUser): ?><h3 class="section-title">This month by user</h3><?php bar_chart(array_column($byUser, 'n', 'name')); ?><?php endif; ?>
        <p class="muted small">Every AI request is also in the Audit Log (category "AI assistant"). Questions and answers are stored encrypted; opening a request's details is itself audited.</p>
    </div>
    <?php layout_footer(); return; ?>
<?php endif; ?>

<div class="ai-layout">
    <aside class="card ai-chats">
        <a class="btn btn-primary block" href="<?= e(url('ai', ['tab' => $tab])) ?>"><?= icon('plus') ?> New <?= $tab === 'search' ? 'search' : 'conversation' ?></a>
        <ul>
            <?php foreach ($chats as $c): ?>
                <li class="<?= $chat && (int)$chat['id'] === (int)$c['id'] ? 'active' : '' ?>">
                    <a href="<?= e(url('ai', ['chat' => $c['id']])) ?>"><?= $c['mode'] === 'search' ? '🔍 ' : '' ?><?= e((string)dec($c['title']) ?: 'Conversation') ?><small class="muted block"><?= e(fdatetime($c['updated_at'])) ?></small></a>
                </li>
            <?php endforeach; ?>
            <?php if (!$chats): ?><li class="muted small pad">Your conversations appear here. Only you can see them.</li><?php endif; ?>
        </ul>
    </aside>
    <section class="card ai-chat">
        <?php if ($why !== null): ?>
            <div class="alert alert-error"><?= e($why) ?><?php if (can('settings') && setting('ai_enabled', '1') === '1'): ?> <a href="<?= e(url('settings')) ?>#ai">Open Settings → AI</a><?php endif; ?></div>
            <p class="muted">The rule-based AI insights (lead scores, risks, recommendations) still work without a Claude connection<?= can('ai_insights') ? ' — see <a href="' . e(url('ai_insights')) . '">AI Insights</a>' : '' ?>.</p>
        <?php endif; ?>
        <?php if ($chat): ?>
            <div class="card-head">
                <h3 class="card-title"><?= e((string)dec($chat['title'])) ?></h3>
                <?= post_button(url('ai'), 'Delete conversation', 'link', 'Delete this conversation?', ['do' => 'delete_chat', 'chat' => $chat['id']]) ?>
            </div>
        <?php endif; ?>
        <div class="ai-thread">
            <?php if (!$messages): ?>
                <div class="ai-empty">
                    <?php if ($tab === 'search'): ?>
                        <p><b>Describe what you are looking for in plain words.</b> The AI searches the modules your role can see and lists the best matches with a reason for each.</p>
                        <?php $ideas = ['Commercial leads above 50 kW that went quiet this month', 'Customers in Pune with an inverter fault ticket', 'Projects waiting for net metering approval', 'Unpaid invoices for projects commissioned last quarter']; ?>
                    <?php else: ?>
                        <p><b>Ask about your customers, leads, projects, service and finances.</b> The assistant looks up the records your role can see, explains its reasoning, and says when data is missing.</p>
                        <?php $ideas = ['Which projects are waiting for commissioning, and what is missing?', 'Which of my leads should I call first today, and why?', 'Which invoices are more than 30 days overdue?', 'Summarise this month\'s sales pipeline and how it compares with last month.', 'Which AMC contracts or warranties expire in the next 60 days?', 'Are there duplicate customers or leads I should clean up?']; ?>
                    <?php endif; ?>
                    <div class="ai-ideas"><?php foreach ($ideas as $idea): ?><button type="button" class="chip" data-fill="#ai-question"><?= e($idea) ?></button><?php endforeach; ?></div>
                </div>
            <?php endif; ?>
            <?php $lastIdx = count($messages) - 1; foreach ($messages as $i => $m): $text = (string)dec($m['content']); ?>
                <div class="ai-msg ai-<?= e($m['role']) ?>"<?= $i === $lastIdx ? ' id="last"' : '' ?>>
                    <?php if ($m['role'] === 'user'): ?>
                        <div class="ai-bubble"><?= nl2br(e(trim(preg_replace('/^<context>.*?<\/context>\s*/s', '', $text)))) ?></div>
                    <?php elseif ($m['role'] === 'assistant'): ?>
                        <div class="ai-bubble">
                            <?= ai_label() ?>
                            <div class="ai-answer"><?= ai_render($text) ?></div>
                            <?= ai_sources_html(['records_json' => $m['records_json'], 'tool_calls' => $m['tool_calls'], 'id' => $m['rid']]) ?>
                        </div>
                    <?php else: ?>
                        <div class="ai-bubble ai-error"><?= e($text) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <form method="post" action="<?= e(url('ai')) ?>" class="ai-form" data-busy="The AI is reading your CRM records… this can take up to a minute.">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="ask">
            <input type="hidden" name="mode" value="<?= e($tab) ?>">
            <input type="hidden" name="chat" value="<?= (int)($chat['id'] ?? 0) ?>">
            <textarea id="ai-question" name="question" rows="3" maxlength="2000" required <?= $why !== null ? 'disabled' : '' ?>
                placeholder="<?= $tab === 'search' ? 'e.g. hot residential leads in Bengaluru with a site survey done' : ($chat ? 'Ask a follow-up question…' : 'Ask a question about your CRM…') ?>"><?= e($prefill) ?></textarea>
            <div class="ai-form-row">
                <small class="muted">Uses only records you can open. Answers are AI-generated: check them before acting.</small>
                <button class="btn btn-primary" type="submit" <?= $why !== null ? 'disabled' : '' ?>><?= icon('sparkle') ?> <?= $tab === 'search' ? 'Search' : 'Ask' ?></button>
            </div>
        </form>
    </section>
</div>
<?php layout_footer(); ?>
