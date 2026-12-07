<?php
/*
 * AI insights engine: lead scoring, risk detection, next-best-action recommendations, data quality and forecasting.
 *
 *  - Runs inside the CRM: no data leaves the server, and it works without an AI provider.
 *  - Read-only: callers wrap it in read_only(), so every query runs on the read-only connection.
 *  - Respects the signed-in user's permissions: module access, data scope (own / team / all) and field permissions.
 *  - Every result explains itself (the factors or facts behind it) and lists missing or uncertain data.
 */

const LEAD_STAGE_POINTS = ['New' => 2, 'Contacted' => 6, 'Qualified' => 10, 'Site Survey' => 13, 'Proposal Sent' => 16, 'Negotiation' => 20];
const SEVERITY_ORDER = ['high' => 0, 'medium' => 1, 'low' => 2];

/**
 * Insight results are reused for REPORT_CACHE_SECONDS per user and permission set (they depend on what the user can see).
 * The computation runs on the read-only connection.
 */
function ai_cached(string $kind, callable $fn)
{
    $u = user();
    $key = 'ai:' . $kind . ':' . $u['id'] . ':' . md5(serialize([$u['role_id'], $u['is_system'], my_perms(), team_ids()])) . ':' . date('Y-m-d');
    return cache_remember($key, (int)REPORT_CACHE_SECONDS, static fn() => read_only($fn));
}

/** SQL condition: records the signed-in user personally owns (assigned, created, manages...). */
function own_sql(string $mkey, string $alias = ''): string
{
    $me = (int)uid();
    $p = $alias !== '' ? $alias . '.' : '';
    $owner = modules()[$mkey]['owner'] ?? [];
    if ($owner) return '(' . implode(' OR ', array_map(static fn($c) => "$p`$c` = $me", $owner)) . ')';
    if (isset(modules()[$mkey]['fields']['project_id'])) {
        return "{$p}project_id IN (SELECT id FROM projects WHERE manager_id = $me OR installer_id = $me)";
    }
    return '1=0';
}

function days_between(?string $from, ?string $to = null): int
{
    if (!$from) return 0;
    return (int)floor((strtotime($to ?? date('Y-m-d')) - strtotime(substr($from, 0, 10))) / 86400);
}

/* =============================== Lead scoring =============================== */

/** Activity, surveys and quotes for many leads in a few grouped queries (only what the user may see). */
function lead_score_context(array $ids): array
{
    $ctx = [];
    $ids = array_values(array_unique(array_map('intval', $ids)));
    foreach ($ids as $id) $ctx[$id] = ['notes' => 0, 'notes14' => 0, 'last_note' => null, 'survey' => null, 'quote' => null];
    $surveys = can('surveys') ? scope_sql('surveys') : null;
    $quotes = can('quotes') ? scope_sql('quotes') : null;
    foreach (array_chunk($ids, 1000) as $chunk) {
        $in = implode(',', $chunk);
        foreach (rows("SELECT entity_id, COUNT(*) n, SUM(created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)) n14, MAX(created_at) last
                       FROM interactions WHERE entity_type = 'Lead' AND entity_id IN ($in) GROUP BY entity_id") as $r) {
            $ctx[(int)$r['entity_id']]['notes'] = (int)$r['n'];
            $ctx[(int)$r['entity_id']]['notes14'] = (int)$r['n14'];
            $ctx[(int)$r['entity_id']]['last_note'] = $r['last'];
        }
        if ($surveys !== null) {
            foreach (rows("SELECT lead_id, MAX(status = 'Completed') done, MAX(status = 'Scheduled') sched FROM site_surveys WHERE lead_id IN ($in) AND $surveys GROUP BY lead_id") as $r) {
                $ctx[(int)$r['lead_id']]['survey'] = (int)$r['done'] ? 'Completed' : ((int)$r['sched'] ? 'Scheduled' : null);
            }
        }
        if ($quotes !== null) {
            foreach (rows("SELECT lead_id, MAX(status = 'Accepted') acc, MAX(status = 'Sent') sent, MAX(status = 'Draft') draft, MAX(quote_date) qd FROM quotes WHERE lead_id IN ($in) AND $quotes GROUP BY lead_id") as $r) {
                $ctx[(int)$r['lead_id']]['quote'] = (int)$r['acc'] ? 'Accepted' : ((int)$r['sent'] ? 'Sent' : ((int)$r['draft'] ? 'Draft' : null));
                $ctx[(int)$r['lead_id']]['quote_date'] = $r['qd'];
            }
        }
    }
    $ctx['_hidden'] = array_keys(array_filter(['site surveys' => $surveys === null, 'quotations' => $quotes === null]));
    return $ctx;
}

/**
 * Score one open lead 0-100 from the data on record and explain why.
 * Returns score, band, factors [label, points, max, detail], penalties, missing data, recommendation.
 */
function lead_score(array $l, array $c, array $hidden = []): array
{
    $today = date('Y-m-d');
    $factors = [];
    $missing = [];
    $add = static function (string $label, int $pts, int $max, array $detail) use (&$factors) {
        $factors[] = ['label' => $label, 'points' => max(0, min($max, $pts)), 'max' => $max, 'detail' => $detail];
    };

    // Requirement details (20)
    $p = 0; $d = [];
    if ((float)$l['monthly_bill'] > 0) { $p += 6; $d[] = 'electricity bill recorded'; } else $missing[] = 'Monthly electricity bill';
    if ((float)$l['system_size_kw'] > 0) { $p += 6; $d[] = 'system size ' . num($l['system_size_kw']) . ' kW'; } else $missing[] = 'Proposed system size';
    if (!empty($l['roof_type']) || (float)$l['roof_area_sqft'] > 0) { $p += 4; $d[] = 'roof details'; } else $missing[] = 'Roof type / area';
    if (!empty($l['system_type'])) { $p += 2; $d[] = $l['system_type']; } else $missing[] = 'System type';
    if ((float)$l['sanctioned_load_kw'] > 0) { $p += 2; $d[] = 'sanctioned load'; } else $missing[] = 'Sanctioned load';
    $add('Requirement details', $p, 20, $d);

    // Deal size (15)
    $kw = (float)$l['system_size_kw'];
    $p = $kw >= 50 ? 15 : ($kw >= 10 ? 11 : ($kw >= 3 ? 7 : ($kw > 0 ? 4 : ((float)$l['estimated_value'] > 0 ? 5 : 0))));
    $d = [];
    if ($kw > 0) $d[] = num($kw) . ' kW';
    if ((float)$l['estimated_value'] > 0) $d[] = 'value ' . money($l['estimated_value']); else $missing[] = 'Estimated deal value';
    if (in_array($l['customer_type'], ['Commercial', 'Industrial', 'Institutional', 'Housing Society'], true)) {
        $p += 3;
        $d[] = strtolower((string)$l['customer_type']) . ' customer';
    }
    $add('Deal size', $p, 15, $d);

    // Engagement (25)
    $p = 0; $d = [];
    if ($c['notes14'] > 0) { $p += 10; $d[] = $c['notes14'] . ' interaction(s) in the last 14 days'; }
    elseif ($c['last_note'] && days_between($c['last_note']) <= 30) { $p += 5; $d[] = 'last contact ' . days_between($c['last_note']) . ' days ago'; }
    if ($c['notes'] >= 3) { $p += 5; $d[] = $c['notes'] . ' logged interactions'; } elseif ($c['notes'] >= 1) { $p += 3; $d[] = $c['notes'] . ' logged interaction(s)'; }
    if ($c['survey'] === 'Completed') { $p += 6; $d[] = 'site survey completed'; } elseif ($c['survey'] === 'Scheduled') { $p += 3; $d[] = 'site survey scheduled'; }
    if (in_array($c['quote'], ['Sent', 'Accepted'], true)) { $p += 4; $d[] = 'proposal ' . strtolower($c['quote']); }
    if (!$d) $d[] = 'no logged activity yet';
    $add('Engagement', $p, 25, $d);

    // Stage progress (20)
    $add('Stage progress', LEAD_STAGE_POINTS[$l['status']] ?? 0, 20, ['stage: ' . $l['status']]);

    // Temperature (10)
    $temp = (string)($l['priority'] ?? '');
    if ($temp === '') $missing[] = 'Lead temperature';
    $add('Lead temperature', ['Hot' => 10, 'Warm' => 6, 'Cold' => 1][$temp] ?? 3, 10, [$temp !== '' ? $temp : 'not set']);

    // Contact and decision-maker details (10)
    $p = 0; $d = [];
    if (!empty($l['phone'])) { $p += 4; $d[] = 'phone'; } else $missing[] = 'Phone number';
    if (!empty($l['email'])) { $p += 3; $d[] = 'email'; } else $missing[] = 'Email';
    $business = in_array($l['customer_type'], ['Commercial', 'Industrial', 'Institutional', 'Housing Society'], true);
    if ($business ? !empty($l['company']) : (!empty($l['address']) || !empty($l['city']))) { $p += 3; $d[] = $business ? 'organisation recorded' : 'address recorded'; }
    else $missing[] = $business ? 'Organisation / decision-maker' : 'Address';
    $add('Contact details', $p, 10, $d);

    // Penalties
    $penalties = [];
    if (!empty($l['next_follow_up']) && $l['next_follow_up'] < $today) {
        $late = days_between($l['next_follow_up']);
        $penalties[] = ['Follow-up overdue by ' . $late . ' day' . ($late === 1 ? '' : 's'), $late > 14 ? -10 : ($late > 3 ? -5 : -2)];
    } elseif (empty($l['next_follow_up'])) {
        $missing[] = 'Next follow-up date';
        $penalties[] = ['No follow-up date set', -3];
    }
    $lastTouch = $c['last_note'] ?: ($l['updated_at'] ?? $l['created_at'] ?? null);
    if ($lastTouch && days_between($lastTouch) > 30 && days_between($l['created_at'] ?? $today) > 30) {
        $penalties[] = ['No activity for ' . days_between($lastTouch) . ' days', -8];
    }
    if (!empty($l['expected_close']) && $l['expected_close'] < $today) {
        $penalties[] = ['Expected close date (' . fdate($l['expected_close']) . ') has passed', -5];
    } elseif (empty($l['expected_close'])) {
        $missing[] = 'Expected close date';
    }

    $score = array_sum(array_column($factors, 'points')) + array_sum(array_column($penalties, 1));
    $score = max(0, min(100, $score));
    $band = $score >= 75 ? 'High potential' : ($score >= 50 ? 'Medium potential' : ($score >= 30 ? 'Low potential' : 'Very low potential'));

    // Recommended next step (first rule that applies)
    $rec = 'Keep in touch and set the next follow-up date.';
    if (!empty($l['next_follow_up']) && $l['next_follow_up'] < $today) {
        $rec = 'Follow up now: the follow-up was due ' . days_between($l['next_follow_up']) . ' day(s) ago.';
    } elseif ($l['status'] === 'New' && $c['notes'] === 0) {
        $rec = 'Make first contact and qualify the requirement (bill, roof, budget, decision-maker).';
    } elseif ((float)$l['monthly_bill'] <= 0 && (float)$l['system_size_kw'] <= 0) {
        $rec = 'Collect a recent electricity bill so the system can be sized and priced.';
    } elseif (in_array($l['status'], ['Contacted', 'Qualified'], true) && $c['survey'] === null && !in_array('site surveys', $hidden, true)) {
        $rec = 'Schedule a site survey / technical assessment.';
    } elseif ($c['survey'] === 'Completed' && $c['quote'] === null && !in_array('quotations', $hidden, true)) {
        $rec = 'Prepare and send a proposal based on the completed survey.';
    } elseif ($c['quote'] === 'Sent' && (!$c['last_note'] || days_between($c['last_note']) > 7)) {
        $rec = 'Follow up on the proposal that was sent; ask about questions or objections.';
    } elseif ($l['status'] === 'Negotiation') {
        $rec = 'Resolve open objections, agree terms and confirm the expected close date.';
    } elseif ($score >= 75) {
        $rec = 'Prioritise this lead: book a technical assessment or a decision meeting.';
    }

    return [
        'score' => $score, 'band' => $band, 'factors' => $factors, 'penalties' => $penalties,
        'missing' => array_values(array_unique($missing)), 'recommendation' => $rec,
        'hidden' => $hidden,
    ];
}

/** Scores for a set of lead rows (one grouped query per related table). id => score result. */
function lead_scores(array $leads): array
{
    $open = array_filter($leads, static fn($l) => !in_array($l['status'], ['Won', 'Lost'], true));
    if (!$open) return [];
    $ctx = lead_score_context(array_column($open, 'id'));
    $out = [];
    foreach ($open as $l) $out[(int)$l['id']] = lead_score($l, $ctx[(int)$l['id']], $ctx['_hidden']);
    return $out;
}

/** The highest-scoring open leads the user can see (or owns, with $mine). */
function top_lead_scores(int $limit = 20, bool $mine = false): array
{
    if (!can('leads')) return [];
    $where = "status NOT IN ('Won','Lost') AND " . scope_sql('leads') . ($mine ? ' AND ' . own_sql('leads') : '');
    $leads = rows("SELECT * FROM leads WHERE $where ORDER BY updated_at DESC LIMIT 3000");
    $scores = lead_scores($leads);
    $byId = array_column($leads, null, 'id');
    uasort($scores, static fn($a, $b) => $b['score'] <=> $a['score']);
    $out = [];
    foreach (array_slice($scores, 0, $limit, true) as $id => $s) {
        $out[] = ['id' => $id, 'lead' => $byId[$id]] + $s;
    }
    return $out;
}

/* =============================== Documents checklist =============================== */

function project_stage_index(string $status): int
{
    $order = ['Planning', 'Design', 'Permitting', 'Procurement', 'Installation', 'Inspection', 'Net Metering', 'Commissioned', 'Completed'];
    $i = array_search($status, $order, true);
    return $i === false ? -1 : (int)$i;
}

/** For each project: required document types for its stage, those present (on the project or its customer) and missing. */
function project_doc_status(array $projects): array
{
    $out = [];
    if (!$projects) return $out;
    $pids = array_map('intval', array_column($projects, 'id'));
    $cids = array_values(array_filter(array_map('intval', array_column($projects, 'customer_id'))));
    $have = [];
    foreach (array_chunk($pids, 1000) as $chunk) {
        foreach (rows("SELECT entity_id, doc_type FROM documents WHERE entity_type = 'Project' AND doc_type IS NOT NULL AND entity_id IN (" . implode(',', $chunk) . ')') as $d) {
            $have['p' . $d['entity_id']][$d['doc_type']] = true;
        }
    }
    foreach (array_chunk($cids, 1000) as $chunk) {
        foreach (rows("SELECT entity_id, doc_type FROM documents WHERE entity_type = 'Customer' AND doc_type IS NOT NULL AND entity_id IN (" . implode(',', $chunk) . ')') as $d) {
            $have['c' . $d['entity_id']][$d['doc_type']] = true;
        }
    }
    foreach ($projects as $p) {
        $stage = project_stage_index((string)$p['status']);
        $required = [];
        foreach (PROJECT_DOC_RULES as $type => $from) {
            if ($stage >= 0 && $stage >= project_stage_index($from)) $required[] = $type;
        }
        $present = array_keys(($have['p' . $p['id']] ?? []) + ($have['c' . (int)$p['customer_id']] ?? []));
        $out[(int)$p['id']] = ['required' => $required, 'present' => $present, 'missing' => array_values(array_diff($required, $present))];
    }
    return $out;
}

/* =============================== Risk detection =============================== */

/**
 * Possible problems in the records the user can see.
 * $mine: only records the user owns. $module + $id: only that one record.
 * Each risk: severity, type, title, module, id, label, reason, facts[], next (a suggested step; nothing is done automatically).
 */
function ai_risks(bool $mine = false, ?string $module = null, ?int $id = null): array
{
    $risks = [];
    $today = date('Y-m-d');
    $only = static fn(string $m) => ($module === null || $module === $m) && can($m);
    $cond = static function (string $m, string $alias = '') use ($mine, $module, $id): string {
        $c = scope_sql($m, $alias);
        if ($mine) $c .= ' AND ' . own_sql($m, $alias);
        if ($module === $m && $id) $c .= ' AND ' . ($alias !== '' ? $alias . '.' : '') . 'id = ' . (int)$id;
        return $c;
    };
    $push = static function (string $sev, string $type, string $mkey, array $r, string $reason, array $facts, string $next) use (&$risks) {
        $risks[] = ['severity' => $sev, 'type' => $type, 'module' => $mkey, 'id' => (int)$r['id'], 'label' => record_title($mkey, $r),
            'title' => $type . ': ' . record_title($mkey, $r), 'reason' => $reason, 'facts' => $facts, 'next' => $next];
    };

    if ($only('projects')) {
        $active = "p.status NOT IN ('Completed','Commissioned','Cancelled','On Hold')";
        foreach (rows("SELECT p.* FROM projects p WHERE $active AND p.target_date < CURDATE() AND " . $cond('projects', 'p') . ' ORDER BY p.target_date LIMIT 200') as $p) {
            $late = days_between($p['target_date']);
            $push($late > 14 ? 'high' : 'medium', 'Project delay', 'projects', $p,
                'Target completion was ' . fdate($p['target_date']) . ' (' . $late . ' days ago) and the project is still at "' . $p['status'] . '".',
                ['Stage: ' . $p['status'], 'Target: ' . fdate($p['target_date'])], 'Agree a realistic new target date with the customer and unblock the current stage.');
        }
        $ms = [];
        foreach (rows("SELECT m.project_id, COUNT(*) total, SUM(m.status = 'Done') done, SUM(m.status <> 'Done' AND m.due_date < CURDATE()) overdue,
                              MIN(CASE WHEN m.status <> 'Done' AND m.due_date < CURDATE() THEN m.name END) first_overdue
                       FROM project_milestones m JOIN projects p ON p.id = m.project_id WHERE $active AND " . $cond('projects', 'p') . ' GROUP BY m.project_id') as $r) {
            $ms[(int)$r['project_id']] = $r;
        }
        $near = rows("SELECT p.* FROM projects p WHERE $active AND p.target_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY) AND " . $cond('projects', 'p') . ' LIMIT 200');
        foreach ($near as $p) {
            $m = $ms[(int)$p['id']] ?? null;
            $pct = $m && (int)$m['total'] ? (int)round((int)$m['done'] / (int)$m['total'] * 100) : 0;
            if ($pct < 70) {
                $push('medium', 'Deadline approaching', 'projects', $p,
                    'Target completion is ' . fdate($p['target_date']) . ' (in ' . (-days_between($p['target_date'])) . ' days) but only ' . $pct . '% of milestones are done.',
                    [($m['done'] ?? 0) . ' of ' . ($m['total'] ?? 0) . ' milestones done'], 'Review the remaining milestones and confirm the team and material are scheduled.');
            }
        }
        $overdueIds = array_keys(array_filter($ms, static fn($r) => (int)$r['overdue'] > 0));
        if ($overdueIds) {
            foreach (rows('SELECT * FROM projects WHERE id IN (' . implode(',', $overdueIds) . ')') as $p) {
                $m = $ms[(int)$p['id']];
                $push((int)$m['overdue'] >= 3 ? 'high' : 'medium', 'Overdue milestones', 'projects', $p,
                    (int)$m['overdue'] . ' milestone(s) are past their due date, starting with "' . $m['first_overdue'] . '".',
                    [(int)$m['done'] . ' of ' . (int)$m['total'] . ' milestones done'], 'Update the milestone dates or assign someone to clear the backlog.');
            }
        }
        $docProjects = rows("SELECT p.* FROM projects p WHERE p.status NOT IN ('Cancelled','On Hold','Planning') AND (p.completion_date IS NULL OR p.completion_date >= DATE_SUB(CURDATE(), INTERVAL 365 DAY)) AND " . $cond('projects', 'p') . ' ORDER BY p.id DESC LIMIT 500');
        foreach (project_doc_status($docProjects) as $pid => $st) {
            if (!$st['missing']) continue;
            $p = array_values(array_filter($docProjects, static fn($x) => (int)$x['id'] === $pid))[0];
            $late = array_intersect($st['missing'], ['Inspection certificate', 'Commissioning report', 'Warranty certificate']);
            $push($late ? 'high' : 'medium', 'Missing documents', 'projects', $p,
                count($st['missing']) . ' document(s) expected at stage "' . $p['status'] . '" are not on file: ' . implode(', ', $st['missing']) . '.',
                ['On file: ' . ($st['present'] ? implode(', ', $st['present']) : 'none with a document type')],
                'Upload the missing documents (with their document type) on the project or customer record.');
        }
    }

    if ($only('invoices')) {
        foreach (rows("SELECT i.* FROM invoices i WHERE i.status IN ('Sent','Partially Paid') AND i.due_date < CURDATE() AND " . $cond('invoices', 'i') . ' ORDER BY i.due_date LIMIT 200') as $inv) {
            $late = days_between($inv['due_date']);
            $bal = (float)$inv['total'] - (float)$inv['amount_paid'];
            $push($late > 30 ? 'high' : 'medium', 'Overdue payment', 'invoices', $inv,
                'Balance of ' . money($bal) . ' was due on ' . fdate($inv['due_date']) . ' (' . $late . ' days overdue).',
                ['Invoice total: ' . money($inv['total']), 'Paid: ' . money($inv['amount_paid'])],
                'Contact the customer about the balance; check whether a payment was received but not recorded.');
        }
    }

    if ($only('amc')) {
        foreach (rows("SELECT a.* FROM amc_contracts a WHERE a.status = 'Active' AND (a.end_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY) OR a.next_visit_date < CURDATE()) AND " . $cond('amc', 'a') . ' LIMIT 200') as $a) {
            if ($a['end_date'] && $a['end_date'] < $today) {
                $push('high', 'AMC expired', 'amc', $a, 'The contract ended on ' . fdate($a['end_date']) . ' but is still marked Active.', [], 'Offer a renewal, or mark the contract as expired.');
            } elseif ($a['end_date'] && $a['end_date'] <= date('Y-m-d', strtotime('+30 days'))) {
                $push('medium', 'AMC expiring', 'amc', $a, 'The contract ends on ' . fdate($a['end_date']) . ' (in ' . (-days_between($a['end_date'])) . ' days).', [], 'Contact the customer about renewal before it lapses.');
            }
            if ($a['next_visit_date'] && $a['next_visit_date'] < $today) {
                $push('medium', 'Maintenance visit overdue', 'amc', $a, 'The scheduled visit on ' . fdate($a['next_visit_date']) . ' is ' . days_between($a['next_visit_date']) . ' days overdue.', [], 'Schedule the visit with a technician.');
            }
        }
    }

    if ($only('projects') && can('stock') && can('products')) {
        $sql = "SELECT p.*, MIN(DATE_ADD(p.completion_date, INTERVAL pr.warranty_years YEAR)) expires, GROUP_CONCAT(DISTINCT pr.name SEPARATOR ', ') items
                FROM projects p JOIN stock_movements sm ON sm.project_id = p.id AND sm.movement_type = 'Out' JOIN products pr ON pr.id = sm.product_id
                WHERE p.completion_date IS NOT NULL AND pr.warranty_years > 0 AND " . $cond('projects', 'p') . ' AND ' . scope_sql('stock', 'sm') . "
                GROUP BY p.id HAVING expires BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND DATE_ADD(CURDATE(), INTERVAL 90 DAY) LIMIT 200";
        foreach (rows($sql) as $p) {
            $expired = $p['expires'] < $today;
            $push($expired ? 'low' : 'medium', $expired ? 'Warranty expired' : 'Warranty expiring', 'projects', $p,
                'Equipment warranty (' . mb_substr((string)$p['items'], 0, 120) . ') ' . ($expired ? 'expired' : 'expires') . ' on ' . fdate($p['expires']) . '.',
                ['Commissioned: ' . fdate($p['completion_date'])], 'Tell the customer, offer an inspection or an AMC, and check for open warranty claims.');
        }
    }

    if ($only('applications')) {
        foreach (rows("SELECT a.* FROM applications a WHERE ((a.status IN ('Submitted','Under Review') AND a.applied_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY)) OR a.status = 'Query Raised') AND " . $cond('applications', 'a') . ' LIMIT 200') as $a) {
            $push($a['status'] === 'Query Raised' ? 'high' : 'medium', 'Application stuck', 'applications', $a,
                $a['status'] === 'Query Raised' ? 'The authority raised a query that needs an answer.' : 'Submitted on ' . fdate($a['applied_date']) . ' (' . days_between($a['applied_date']) . ' days ago) with no decision yet.',
                [$a['app_type'] . ($a['authority'] ? ' · ' . $a['authority'] : '')], 'Follow up with the authority and record the outcome.');
        }
    }

    if ($only('leads')) {
        $stall = rows("SELECT l.*, (SELECT MAX(created_at) FROM interactions i WHERE i.entity_type = 'Lead' AND i.entity_id = l.id) last_note
                       FROM leads l WHERE l.status IN ('Proposal Sent','Negotiation') AND " . $cond('leads', 'l') . ' ORDER BY l.estimated_value DESC LIMIT 300');
        foreach ($stall as $l) {
            $last = $l['last_note'] ?: $l['updated_at'];
            if (days_between($last) < 21) continue;
            $push('medium', 'Deal stalled', 'leads', $l, 'At "' . $l['status'] . '" with no logged activity for ' . days_between($last) . ' days' . ((float)$l['estimated_value'] > 0 ? ' (value ' . money($l['estimated_value']) . ')' : '') . '.',
                [], 'Call the customer to re-engage; update the stage or mark it lost if it has gone cold.');
        }
    }

    if ($only('tickets')) {
        foreach (rows("SELECT t.* FROM tickets t WHERE t.status NOT IN ('Resolved','Closed') AND t.opened_date IS NOT NULL AND " . $cond('tickets', 't') . ' ORDER BY t.opened_date LIMIT 300') as $t) {
            $age = days_between($t['opened_date']);
            $limit = ['Urgent' => 2, 'High' => 5][$t['priority']] ?? 14;
            if ($age <= $limit) continue;
            $push(in_array($t['priority'], ['Urgent', 'High'], true) ? 'high' : 'low', 'Service ticket ageing', 'tickets', $t,
                ($t['priority'] ?: 'Normal') . ' priority ticket open for ' . $age . ' days (target ' . $limit . ').', [$t['category'] ?: 'Uncategorised'], 'Schedule a visit or escalate.');
        }
    }

    if ($only('quotes')) {
        foreach (rows("SELECT q.* FROM quotes q WHERE q.status = 'Sent' AND q.valid_until IS NOT NULL AND q.valid_until <= DATE_ADD(CURDATE(), INTERVAL 3 DAY) AND " . $cond('quotes', 'q') . ' LIMIT 200') as $qt) {
            $push($qt['valid_until'] < $today ? 'low' : 'medium', $qt['valid_until'] < $today ? 'Quotation lapsed' : 'Quotation expiring', 'quotes', $qt,
                'Valid until ' . fdate($qt['valid_until']) . ', still awaiting the customer\'s decision.', ['Total: ' . money($qt['total'])], 'Follow up for a decision, or revise and re-send the quotation.');
        }
    }

    if ($only('products') && $module === null && !$mine) {
        foreach (rows("SELECT * FROM products WHERE is_active = 'Yes' AND reorder_level > 0 AND stock_qty <= reorder_level ORDER BY (stock_qty - reorder_level) LIMIT 50") as $pr) {
            $push('low', 'Low stock', 'products', $pr, 'Stock ' . num($pr['stock_qty'] ?: 0) . ' is at or below the reorder level ' . num($pr['reorder_level']) . '.', [], 'Check upcoming projects and reorder if needed.');
        }
    }

    usort($risks, static fn($a, $b) => [SEVERITY_ORDER[$a['severity']], $a['type']] <=> [SEVERITY_ORDER[$b['severity']], $b['type']]);
    return $risks;
}

/* =============================== Recommendations =============================== */

/** Next-best actions for the signed-in user, from their own records. Suggestions only. */
function ai_recommendations(int $limit = 12): array
{
    $recs = [];
    $me = (int)uid();
    if (can('tasks')) {
        foreach (rows("SELECT * FROM tasks WHERE assigned_to = ? AND status <> 'Completed' AND due_date <= CURDATE() AND " . scope_sql('tasks') . ' ORDER BY due_date LIMIT 10', [$me]) as $t) {
            $late = days_between($t['due_date']);
            $recs[] = ['priority' => $late > 3 ? 1 : 2, 'module' => 'tasks', 'id' => (int)$t['id'], 'label' => $t['title'],
                'action' => $late > 0 ? 'Complete or reschedule this task' : 'Due today', 'reason' => $late > 0 ? 'Overdue by ' . $late . ' day(s).' : 'Due today.'];
        }
    }
    if (can('leads')) {
        $mine = rows("SELECT * FROM leads WHERE status NOT IN ('Won','Lost') AND " . scope_sql('leads') . ' AND ' . own_sql('leads') . ' ORDER BY updated_at DESC LIMIT 500');
        $scores = lead_scores($mine);
        foreach ($mine as $l) {
            $s = $scores[(int)$l['id']] ?? null;
            if (!$s) continue;
            $due = !empty($l['next_follow_up']) && $l['next_follow_up'] <= date('Y-m-d');
            if ($due || $s['score'] >= 70) {
                $recs[] = ['priority' => $due ? ($s['score'] >= 60 ? 1 : 2) : 3, 'module' => 'leads', 'id' => (int)$l['id'], 'label' => $l['name'],
                    'action' => $s['recommendation'], 'reason' => 'Lead score ' . $s['score'] . '/100 (' . $s['band'] . ')' . ($due ? '; follow-up ' . ($l['next_follow_up'] < date('Y-m-d') ? 'overdue' : 'due today') : '') . '.', 'score' => $s['score']];
            }
        }
    }
    if (can('quotes')) {
        foreach (rows("SELECT * FROM quotes WHERE status = 'Sent' AND quote_date <= DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND " . scope_sql('quotes') . ' AND ' . own_sql('quotes') . ' ORDER BY quote_date LIMIT 10') as $qt) {
            $recs[] = ['priority' => 2, 'module' => 'quotes', 'id' => (int)$qt['id'], 'label' => record_title('quotes', $qt),
                'action' => 'Follow up on this quotation', 'reason' => 'Sent ' . days_between($qt['quote_date']) . ' days ago with no decision recorded.'];
        }
    }
    foreach (ai_risks(true) as $r) {
        if ($r['severity'] === 'low') continue;
        $recs[] = ['priority' => $r['severity'] === 'high' ? 1 : 2, 'module' => $r['module'], 'id' => $r['id'], 'label' => $r['label'],
            'action' => $r['next'], 'reason' => $r['type'] . ': ' . $r['reason']];
    }
    usort($recs, static fn($a, $b) => [$a['priority'], -($a['score'] ?? 0)] <=> [$b['priority'], -($b['score'] ?? 0)]);
    return array_slice($recs, 0, $limit);
}

/* =============================== Data quality =============================== */

function digits_key(?string $phone): string
{
    $d = preg_replace('/\D+/', '', (string)$phone);
    return strlen($d) >= 7 ? substr($d, -10) : '';
}

/**
 * Possible duplicates, missing information and conflicting records among the records the user can see.
 * Each issue: key, title, severity, category, count, examples [module, id, label, detail], fix.
 */
function ai_data_quality(): array
{
    $issues = [];
    $add = static function (string $key, string $category, string $sev, string $title, array $examples, string $fix, ?int $count = null) use (&$issues) {
        if (!$examples) return;
        $issues[] = ['key' => $key, 'category' => $category, 'severity' => $sev, 'title' => $title, 'count' => $count ?? count($examples),
            'examples' => array_slice($examples, 0, 25), 'fix' => $fix];
    };
    $ex = static fn(string $m, array $r, string $detail = '') => ['module' => $m, 'id' => (int)$r['id'], 'label' => record_title($m, $r), 'detail' => $detail];

    // Duplicates, grouped in the database: phone on its last 10 digits; email on the indexed column (its collation ignores case).
    foreach (['leads', 'customers'] as $m) {
        if (!can($m)) continue;
        $table = modules()[$m]['table'];
        $scope = scope_sql($m);
        $groups = [];
        $queries = [
            'phone' => "SELECT k, COUNT(*) n, SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY id DESC), ',', 5) ids
                        FROM (SELECT id, RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) k FROM `$table` WHERE phone IS NOT NULL AND phone <> '' AND $scope) x
                        WHERE LENGTH(k) >= 7 GROUP BY k HAVING n > 1 ORDER BY n DESC LIMIT 500",
            'email' => "SELECT email k, COUNT(*) n, SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY id DESC), ',', 5) ids
                        FROM `$table` WHERE email IS NOT NULL AND email <> '' AND $scope GROUP BY email HAVING n > 1 ORDER BY n DESC LIMIT 500",
        ];
        foreach ($queries as $col => $sql) {
            foreach (rows($sql) as $g) {
                $ids = array_map('intval', explode(',', $g['ids']));
                $sig = implode(',', $ids);
                $groups[$sig] ??= ['ids' => $ids, 'by' => $col];
            }
        }
        if (!$groups) continue;
        $examples = [];
        $names = [];
        $first = array_slice($groups, 0, 25);
        $allIds = array_merge(...array_map(static fn($g) => $g['ids'], array_values($first)));
        foreach (rows("SELECT * FROM `$table` WHERE id IN (" . implode(',', $allIds) . ')') as $r) $names[(int)$r['id']] = $r;
        foreach ($first as $g) {
            $head = $names[$g['ids'][0]] ?? null;
            if (!$head) continue;
            $others = array_map(static fn($i) => '#' . $i . (isset($names[$i]) ? ' ' . $names[$i]['name'] : ''), array_slice($g['ids'], 1, 4));
            $examples[] = $ex($m, $head, 'Same ' . $g['by'] . ' as ' . implode(', ', $others));
        }
        $add('dup_' . $m, 'Possible duplicates', 'medium', 'Possible duplicate ' . strtolower(modules()[$m]['title']) . ' (same phone or email)', $examples,
            'Open the records, confirm they are the same person or company, then combine the information into one and delete the other.', count($groups));
    }

    if (can('leads') && can('customers')) {
        $custPhones = [];
        $st = q("SELECT id, name, RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) k FROM customers WHERE phone IS NOT NULL AND phone <> '' AND " . scope_sql('customers'));
        while ($c = $st->fetch()) {
            if (strlen((string)$c['k']) >= 7) $custPhones[$c['k']] = [(int)$c['id'], $c['name']];
        }
        $examples = [];
        $count = 0;
        if ($custPhones) {
            $st = q("SELECT id, RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) k FROM leads WHERE customer_id IS NULL AND status <> 'Lost' AND phone IS NOT NULL AND phone <> '' AND " . scope_sql('leads'));
            $hits = [];
            while ($l = $st->fetch()) {
                if (isset($custPhones[$l['k']])) {
                    $count++;
                    if (count($hits) < 25) $hits[(int)$l['id']] = $custPhones[$l['k']];
                }
            }
            if ($hits) {
                foreach (rows('SELECT * FROM leads WHERE id IN (' . implode(',', array_keys($hits)) . ')') as $l) {
                    [$cid, $cname] = $hits[(int)$l['id']];
                    $examples[] = $ex('leads', $l, 'Phone matches existing customer #' . $cid . ' ' . $cname);
                }
            }
        }
        $add('lead_is_customer', 'Possible duplicates', 'low', 'Leads that may be existing customers', $examples,
            'Check whether this is a repeat customer; if so, link the lead to the customer instead of creating a new one.', $count);
    }

    $checks = [];
    if (can('leads')) {
        $checks[] = ['leads', 'missing_lead_contact', 'Missing information', 'medium', 'Open leads with no phone and no email',
            "status NOT IN ('Won','Lost') AND (phone IS NULL OR phone = '') AND (email IS NULL OR email = '')", 'Add a phone number or email so the lead can be contacted.', ''];
        $checks[] = ['leads', 'won_no_customer', 'Conflicting records', 'medium', 'Leads marked Won but not converted to a customer',
            "status = 'Won' AND customer_id IS NULL", 'Use "Convert to customer" on the lead so projects and invoices can be created.', ''];
        $checks[] = ['leads', 'converted_not_won', 'Conflicting records', 'low', 'Leads converted to a customer but not marked Won',
            "customer_id IS NOT NULL AND status <> 'Won'", 'Check the stage: a converted lead is normally Won.', 'status'];
    }
    if (can('customers')) {
        $checks[] = ['customers', 'missing_cust_contact', 'Missing information', 'medium', 'Customers with no phone and no email',
            "(phone IS NULL OR phone = '') AND (email IS NULL OR email = '')", 'Add contact details for service and billing.', ''];
    }
    if (can('projects')) {
        $checks[] = ['projects', 'project_basics', 'Missing information', 'medium', 'Active projects missing size, target date or project manager',
            "status NOT IN ('Completed','Commissioned','Cancelled') AND (system_size_kw IS NULL OR target_date IS NULL OR manager_id IS NULL)", 'Fill in system size, target completion and project manager.', 'status'];
        $checks[] = ['projects', 'done_no_date', 'Conflicting records', 'low', 'Commissioned / completed projects without a commissioning date',
            "status IN ('Completed','Commissioned') AND completion_date IS NULL", 'Record the commissioning date (it starts the warranty period).', ''];
        $checks[] = ['projects', 'done_open_milestones', 'Conflicting records', 'medium', 'Completed projects with unfinished milestones',
            "status IN ('Completed','Commissioned') AND id IN (SELECT project_id FROM project_milestones WHERE status <> 'Done')", 'Close the remaining milestones or correct the project stage.', 'status'];
        if (can('quotes')) {
            $checks[] = ['projects', 'contract_vs_quote', 'Conflicting records', 'medium', 'Project contract value differs from the accepted quotation',
                "quote_id IS NOT NULL AND EXISTS (SELECT 1 FROM quotes qq WHERE qq.id = projects.quote_id AND qq.total > 0 AND ABS(COALESCE(projects.contract_value,0) - qq.total) > qq.total * 0.01)",
                'Confirm which amount is correct; update the contract value or issue a revised quotation.', 'contract_value'];
        }
    }
    if (can('quotes') && can('projects')) {
        $checks[] = ['quotes', 'accepted_no_project', 'Conflicting records', 'low', 'Accepted quotations without a project (older than 7 days)',
            "status = 'Accepted' AND quote_date <= DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND id NOT IN (SELECT quote_id FROM projects WHERE quote_id IS NOT NULL)", 'Create the project from the quotation, or correct its status.', 'total'];
    }
    if (can('invoices')) {
        $checks[] = ['invoices', 'overpaid', 'Conflicting records', 'high', 'Invoices with more paid than the invoice total',
            'amount_paid > total + 0.01', 'Check for a duplicate or wrongly allocated payment.', 'amount_paid'];
        $checks[] = ['invoices', 'no_due_date', 'Missing information', 'low', 'Sent invoices without a due date',
            "status IN ('Sent','Partially Paid') AND due_date IS NULL", 'Set a due date so overdue tracking works.', ''];
        if (can('payments')) {
            $checks[] = ['invoices', 'paid_mismatch', 'Conflicting records', 'medium', 'Invoices whose "amount paid" does not match their recorded payments',
                "status <> 'Cancelled' AND ABS(amount_paid - (SELECT COALESCE(SUM(amount),0) FROM payments pp WHERE pp.invoice_id = invoices.id)) > 0.01",
                'Re-save a payment on the invoice to recalculate, or correct the payment records.', 'amount_paid'];
        }
    }
    if (can('amc')) {
        $checks[] = ['amc', 'amc_active_expired', 'Conflicting records', 'medium', 'AMC contracts marked Active after their end date',
            "status = 'Active' AND end_date < CURDATE()", 'Renew the contract or mark it Expired.', 'end_date'];
    }
    if (can('tickets')) {
        $checks[] = ['tickets', 'resolved_no_text', 'Missing information', 'low', 'Resolved tickets without a resolution note',
            "status IN ('Resolved','Closed') AND (resolution IS NULL OR resolution = '')", 'Record what was done, for warranty and service history.', ''];
    }
    if (can('products')) {
        $checks[] = ['products', 'product_no_price', 'Missing information', 'low', 'Active products without a selling price or category',
            "is_active = 'Yes' AND (sale_price IS NULL OR sale_price = 0 OR category IS NULL)", 'Add the selling price and category so quotations price correctly.', ''];
    }
    foreach ($checks as [$m, $key, $cat, $sev, $title, $where, $fix, $detailCol]) {
        $table = modules()[$m]['table'];
        $w = "($where) AND " . scope_sql($m);
        $count = (int)val("SELECT COUNT(*) FROM `$table` WHERE $w");
        if (!$count) continue;
        $examples = [];
        foreach (rows("SELECT * FROM `$table` WHERE $w ORDER BY id DESC LIMIT 25") as $r) {
            $detail = '';
            if ($detailCol !== '' && isset(modules()[$m]['fields'][$detailCol])) {
                $f = modules()[$m]['fields'][$detailCol];
                if (can_field($f)) $detail = $f['label'] . ': ' . ($f['type'] === 'money' ? money($r[$detailCol]) : plain($f, $r[$detailCol]));
            }
            $examples[] = $ex($m, $r, $detail);
        }
        $add($key, $cat, $sev, $title, $examples, $fix, $count);
    }
    usort($issues, static fn($a, $b) => [SEVERITY_ORDER[$a['severity']], -$a['count']] <=> [SEVERITY_ORDER[$b['severity']], -$b['count']]);
    return $issues;
}

/* =============================== Forecasting =============================== */

/** Least-squares line through a series; returns [intercept, slope]. */
function linear_fit(array $ys): array
{
    $n = count($ys);
    if ($n < 2) return [$n ? (float)$ys[0] : 0.0, 0.0];
    $xs = range(0, $n - 1);
    $mx = array_sum($xs) / $n;
    $my = array_sum($ys) / $n;
    $num = 0.0; $den = 0.0;
    foreach ($xs as $i => $x) { $num += ($x - $mx) * ($ys[$i] - $my); $den += ($x - $mx) ** 2; }
    $slope = $den > 0 ? $num / $den : 0.0;
    return [$my - $slope * $mx, $slope];
}

/** Sales, project workload and inventory forecasts with their method, inputs and confidence. */
function ai_forecasts(): array
{
    $out = ['sales' => null, 'workload' => null, 'inventory' => null];
    $probs = json_decode(setting('stage_probabilities', '{}'), true) ?: [];

    if (can('leads')) {
        $scope = scope_sql('leads');
        $months = [];
        for ($i = 0; $i < 3; $i++) $months[date('Y-m', strtotime("first day of +$i month"))] = ['pipeline' => 0.0, 'weighted' => 0.0, 'leads' => 0];
        foreach (rows("SELECT DATE_FORMAT(expected_close, '%Y-%m') m, status, COUNT(*) n, COALESCE(SUM(estimated_value),0) v FROM leads
                       WHERE status NOT IN ('Won','Lost') AND expected_close BETWEEN ? AND LAST_DAY(DATE_ADD(CURDATE(), INTERVAL 2 MONTH)) AND $scope GROUP BY m, status",
            [date('Y-m-01')]) as $r) {
            if (!isset($months[$r['m']])) continue;
            $months[$r['m']]['pipeline'] += (float)$r['v'];
            $months[$r['m']]['weighted'] += (float)$r['v'] * (int)($probs[$r['status']] ?? 0) / 100;
            $months[$r['m']]['leads'] += (int)$r['n'];
        }
        $history = [];
        for ($i = 11; $i >= 0; $i--) $history[date('Y-m', strtotime("first day of -$i month"))] = 0.0;
        $wonDeals = 0;
        foreach (rows("SELECT DATE_FORMAT(closed_at, '%Y-%m') m, COUNT(*) n, COALESCE(SUM(estimated_value),0) v FROM leads WHERE status = 'Won' AND closed_at >= ? AND $scope GROUP BY m",
            [date('Y-m-01', strtotime('first day of -11 month'))]) as $r) {
            if (isset($history[$r['m']])) { $history[$r['m']] = (float)$r['v']; $wonDeals += (int)$r['n']; }
        }
        $closedMonths = array_slice(array_values($history), 0, 11); // the current month is still running
        [$a, $b] = linear_fit(array_slice($closedMonths, -6));
        $trend = [];
        foreach (array_keys($months) as $i => $m) $trend[$m] = max(0.0, $a + $b * (6 + $i));
        $closed = row("SELECT SUM(status = 'Won') won, SUM(status = 'Lost') lost FROM leads WHERE closed_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND $scope");
        $won = (int)$closed['won']; $lost = (int)$closed['lost'];
        $noDate = row("SELECT COUNT(*) n, COALESCE(SUM(estimated_value),0) v FROM leads WHERE status NOT IN ('Won','Lost') AND expected_close IS NULL AND $scope");
        $out['sales'] = [
            'months' => $months, 'trend' => $trend, 'history' => $history,
            'win_rate' => $won + $lost ? round($won / ($won + $lost) * 100) : null, 'won_deals_12m' => $wonDeals,
            'no_date' => ['n' => (int)$noDate['n'], 'v' => (float)$noDate['v']],
            'confidence' => $wonDeals >= 30 ? 'medium' : 'low',
            'method' => 'Weighted pipeline = open lead value × stage win probability, by expected close month. Trend = straight line through the last 6 complete months of won business.',
        ];
    }

    if (can('projects')) {
        $scope = scope_sql('projects', 'p');
        $active = "p.status NOT IN ('Completed','Commissioned','Cancelled')";
        $byMonth = [];
        for ($i = 0; $i < 3; $i++) $byMonth[date('Y-m', strtotime("first day of +$i month"))] = ['projects' => 0, 'kw' => 0.0];
        $lateCount = 0;
        foreach (rows("SELECT DATE_FORMAT(p.target_date, '%Y-%m') m, COUNT(*) n, COALESCE(SUM(p.system_size_kw),0) kw, SUM(p.target_date < CURDATE()) late
                       FROM projects p WHERE $active AND p.status <> 'On Hold' AND p.target_date IS NOT NULL AND p.target_date <= LAST_DAY(DATE_ADD(CURDATE(), INTERVAL 2 MONTH)) AND $scope GROUP BY m") as $r) {
            $lateCount += (int)$r['late'];
            $key = isset($byMonth[$r['m']]) ? $r['m'] : array_key_first($byMonth); // overdue work lands in the current month
            $byMonth[$key]['projects'] += (int)$r['n'];
            $byMonth[$key]['kw'] += (float)$r['kw'];
        }
        $installers = rows("SELECT COALESCE(u.name, 'Not assigned') name, p.installer_id, COUNT(*) n, COALESCE(SUM(p.system_size_kw),0) kw
                            FROM projects p LEFT JOIN users u ON u.id = p.installer_id WHERE $active AND p.status <> 'On Hold' AND $scope GROUP BY p.installer_id, u.name ORDER BY n DESC");
        $counts = array_map('intval', array_column(array_filter($installers, static fn($r) => $r['installer_id'] !== null), 'n'));
        sort($counts);
        $median = $counts ? $counts[intdiv(count($counts), 2)] : 0;
        foreach ($installers as &$r) {
            $r['overloaded'] = $r['installer_id'] !== null && (int)$r['n'] >= 3 && $median > 0 && (int)$r['n'] > $median * 1.5;
        }
        unset($r);
        $out['workload'] = ['months' => $byMonth, 'installers' => $installers, 'late_included' => $lateCount,
            'method' => 'Active projects by target completion month (overdue projects count in the current month); installation leads with more than 1.5× the median number of active projects are flagged.'];
    }

    if (can('products') && can('quotes') && can('projects')) {
        $demand = [];
        // Committed: accepted work on active projects, minus material already issued to each project.
        foreach (rows("SELECT qi.product_id, SUM(qi.qty) qty FROM projects p JOIN quote_items qi ON qi.parent_id = p.quote_id
                       WHERE p.status NOT IN ('Completed','Commissioned','Cancelled') AND qi.product_id IS NOT NULL AND " . scope_sql('projects', 'p') . ' GROUP BY qi.product_id') as $r) {
            $demand[(int)$r['product_id']]['committed'] = (float)$r['qty'];
        }
        foreach (rows("SELECT sm.product_id, SUM(sm.qty) qty FROM stock_movements sm JOIN projects p ON p.id = sm.project_id
                       WHERE sm.movement_type = 'Out' AND p.status NOT IN ('Completed','Commissioned','Cancelled') AND " . scope_sql('projects', 'p') . ' GROUP BY sm.product_id') as $r) {
            $demand[(int)$r['product_id']]['issued'] = (float)$r['qty'];
        }
        // Pipeline: open quotations weighted by the linked lead's stage probability (30% if no lead).
        $probCase = 'CASE l.status';
        foreach (LEAD_STATUSES as $s) $probCase .= ' WHEN ' . db()->quote($s) . ' THEN ' . (int)($probs[$s] ?? 0);
        $probCase .= ' ELSE 30 END';
        foreach (rows("SELECT qi.product_id, SUM(qi.qty * (CASE WHEN l.id IS NULL THEN 30 ELSE $probCase END) / 100) qty
                       FROM quotes q JOIN quote_items qi ON qi.parent_id = q.id LEFT JOIN leads l ON l.id = q.lead_id
                       WHERE q.status IN ('Draft','Sent') AND qi.product_id IS NOT NULL AND (l.id IS NULL OR l.status NOT IN ('Won','Lost')) AND " . scope_sql('quotes', 'q') . ' GROUP BY qi.product_id') as $r) {
            $demand[(int)$r['product_id']]['pipeline'] = (float)$r['qty'];
        }
        $items = [];
        if ($demand) {
            foreach (rows('SELECT id, name, sku, unit, stock_qty, reorder_level FROM products WHERE id IN (' . implode(',', array_keys($demand)) . ')') as $p) {
                $d = $demand[(int)$p['id']];
                $committed = max(0.0, ($d['committed'] ?? 0) - ($d['issued'] ?? 0));
                $pipeline = $d['pipeline'] ?? 0.0;
                $need = $committed + $pipeline;
                $short = $need + (float)$p['reorder_level'] - (float)$p['stock_qty'];
                $items[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'unit' => $p['unit'], 'stock' => (float)$p['stock_qty'], 'reorder' => (float)$p['reorder_level'],
                    'committed' => round($committed, 2), 'pipeline' => round($pipeline, 2), 'shortfall' => round(max(0, $short), 2)];
            }
        }
        usort($items, static fn($a, $b) => $b['shortfall'] <=> $a['shortfall'] ?: $b['committed'] <=> $a['committed']);
        $out['inventory'] = ['items' => array_slice($items, 0, 40),
            'method' => 'Committed = quotation lines of active projects minus material already issued to them. Pipeline = open quotation lines × the lead\'s stage win probability (30% without a lead). Shortfall = committed + pipeline + reorder level − stock in hand.'];
    }
    return $out;
}

/* =============================== Management figures =============================== */

/** Headline figures for the management summary, limited to what the user may see. */
function ai_management_metrics(): array
{
    $m = ['as_of' => date('Y-m-d'), 'currency' => setting('currency', '₹')];
    $thisMonth = date('Y-m-01');
    $lastMonth = date('Y-m-01', strtotime('first day of -1 month'));
    if (can('leads')) {
        $s = scope_sql('leads');
        $m['sales'] = row("SELECT
            SUM(created_at >= ?) new_this_month, SUM(created_at >= ? AND created_at < ?) new_last_month,
            SUM(status = 'Won' AND closed_at >= ?) won_this_month, COALESCE(SUM(CASE WHEN status = 'Won' AND closed_at >= ? THEN estimated_value END),0) won_value_this_month,
            SUM(status = 'Won' AND closed_at >= ? AND closed_at < ?) won_last_month, COALESCE(SUM(CASE WHEN status = 'Won' AND closed_at >= ? AND closed_at < ? THEN estimated_value END),0) won_value_last_month,
            SUM(status NOT IN ('Won','Lost')) open_leads, COALESCE(SUM(CASE WHEN status NOT IN ('Won','Lost') THEN estimated_value END),0) open_value,
            SUM(status NOT IN ('Won','Lost') AND next_follow_up < CURDATE()) followups_overdue
            FROM leads WHERE $s", [$thisMonth, $lastMonth, $thisMonth, $thisMonth, $thisMonth, $lastMonth, $thisMonth, $lastMonth, $thisMonth]);
        $by = rows("SELECT COALESCE(source, 'Not set') source, COUNT(*) n, SUM(status = 'Won') won FROM leads WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) AND $s GROUP BY source ORDER BY n DESC LIMIT 8");
        $m['lead_sources_90d'] = $by;
    }
    if (can('projects')) {
        $s = scope_sql('projects');
        $m['projects'] = row("SELECT SUM(status NOT IN ('Completed','Commissioned','Cancelled','On Hold')) active,
            SUM(status NOT IN ('Completed','Commissioned','Cancelled','On Hold') AND target_date < CURDATE()) late, SUM(status = 'On Hold') on_hold,
            COALESCE(SUM(CASE WHEN completion_date >= ? THEN system_size_kw END),0) kw_commissioned_this_month,
            COALESCE(SUM(CASE WHEN completion_date >= ? AND completion_date < ? THEN system_size_kw END),0) kw_commissioned_last_month
            FROM projects WHERE $s", [$thisMonth, $lastMonth, $thisMonth]);
        $m['projects_by_stage'] = rows("SELECT status, COUNT(*) n FROM projects WHERE status NOT IN ('Completed','Cancelled') AND $s GROUP BY status");
    }
    if (can('invoices')) {
        $s = scope_sql('invoices');
        $m['finance'] = row("SELECT COALESCE(SUM(CASE WHEN invoice_date >= ? AND status <> 'Cancelled' THEN total END),0) invoiced_this_month,
            COALESCE(SUM(CASE WHEN invoice_date >= ? AND invoice_date < ? AND status <> 'Cancelled' THEN total END),0) invoiced_last_month,
            COALESCE(SUM(CASE WHEN status IN ('Sent','Partially Paid') THEN total - amount_paid END),0) receivable,
            COALESCE(SUM(CASE WHEN status IN ('Sent','Partially Paid') AND due_date < CURDATE() THEN total - amount_paid END),0) overdue,
            SUM(status IN ('Sent','Partially Paid') AND due_date < CURDATE()) overdue_count
            FROM invoices WHERE $s", [$thisMonth, $lastMonth, $thisMonth]);
        if (can('payments')) {
            $m['finance']['collected_this_month'] = (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_date >= ? AND ' . scope_sql('payments'), [$thisMonth]);
            $m['finance']['collected_last_month'] = (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_date >= ? AND payment_date < ? AND ' . scope_sql('payments'), [$lastMonth, $thisMonth]);
        }
    }
    if (can('tickets')) {
        $m['service'] = row("SELECT SUM(status NOT IN ('Resolved','Closed')) open_tickets, SUM(status NOT IN ('Resolved','Closed') AND priority IN ('Urgent','High')) urgent_open,
            AVG(CASE WHEN resolved_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY) THEN DATEDIFF(resolved_date, opened_date) END) avg_days_to_resolve_90d
            FROM tickets WHERE " . scope_sql('tickets'));
    }
    $risks = ai_risks();
    $m['risks'] = ['high' => 0, 'medium' => 0, 'low' => 0, 'by_type' => []];
    foreach ($risks as $r) {
        $m['risks'][$r['severity']]++;
        $m['risks']['by_type'][$r['type']] = ($m['risks']['by_type'][$r['type']] ?? 0) + 1;
    }
    $m['data_quality'] = array_map(static fn($i) => ['issue' => $i['title'], 'count' => $i['count'], 'severity' => $i['severity']], ai_data_quality());
    return $m;
}
