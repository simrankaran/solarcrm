<?php
/* Workflow actions: lead conversion, quote -> project / invoice, notes, encrypted documents, milestones, kanban moves, notifications. */

function convert_lead(int $leadId): ?int
{
    $lead = row('SELECT * FROM leads WHERE id = ?', [$leadId]);
    if (!$lead) return null;
    if ($lead['customer_id'] && val('SELECT COUNT(*) FROM customers WHERE id = ?', [$lead['customer_id']])) {
        return (int)$lead['customer_id'];
    }
    // Conversion was already authorised by the caller; create the customer as part of that approved step.
    $res = as_system(static fn() => record_save('customers', 0, [
        'name' => $lead['name'], 'company' => $lead['company'], 'email' => $lead['email'], 'phone' => $lead['phone'],
        'alt_phone' => $lead['alt_phone'], 'address' => $lead['address'], 'city' => $lead['city'], 'state' => $lead['state'],
        'pincode' => $lead['pincode'], 'customer_type' => $lead['customer_type'] ?: 'Residential',
    ]));
    if ($res['errors']) {
        flash('Could not create the customer: ' . implode(' ', $res['errors']), 'error');
        return null;
    }
    $cid = (int)$res['id'];
    q('UPDATE customers SET lead_id = ? WHERE id = ?', [$leadId, $cid]);
    q('UPDATE leads SET customer_id = ? WHERE id = ?', [$cid, $leadId]);
    q('UPDATE quotes SET customer_id = ? WHERE lead_id = ? AND customer_id IS NULL', [$cid, $leadId]);
    q('UPDATE site_surveys SET customer_id = ? WHERE lead_id = ? AND customer_id IS NULL', [$cid, $leadId]);
    if ($lead['status'] !== 'Won') as_system(static fn() => record_save('leads', $leadId, ['status' => 'Won'], null, true));
    q("INSERT INTO interactions (entity_type, entity_id, itype, body, user_id) VALUES ('Lead', ?, 'Note', 'Lead won and converted to customer', ?)", [$leadId, uid()]);
    audit('Converted lead to customer', 'Lead', $leadId, $lead['name'] . ' → customer #' . $cid);
    return $cid;
}

function quote_customer(array $quote): ?int
{
    if ($quote['customer_id']) return (int)$quote['customer_id'];
    if ($quote['lead_id']) return convert_lead((int)$quote['lead_id']);
    return null;
}

function module_action(string $mkey, string $action, int $id): void
{
    if (!record_visible($mkey, $id)) {
        http_response_code(404);
        exit('Record not found.');
    }
    if ($mkey === 'leads' && $action === 'convert') {
        if (!can('leads', 'edit') || !can('customers', 'create')) {
            flash('Your role cannot convert leads into customers.', 'error');
            redirect(url('leads', ['a' => 'view', 'id' => $id]));
        }
        $cid = convert_lead($id);
        if ($cid) {
            flash('Lead converted. This is the new customer record.');
            redirect(url('customers', ['a' => 'view', 'id' => $cid]));
        }
        redirect(url('leads', ['a' => 'view', 'id' => $id]));
    }
    if ($mkey === 'quotes' && in_array($action, ['to_project', 'to_invoice'], true)) {
        $quote = row('SELECT * FROM quotes WHERE id = ?', [$id]);
        $target = $action === 'to_project' ? 'projects' : 'invoices';
        if (!can('quotes', 'edit') || !can($target, 'create')) {
            flash('Your role cannot create ' . $target . ' from a quotation.', 'error');
            redirect(url('quotes', ['a' => 'view', 'id' => $id]));
        }
        if ($action === 'to_project' && ($existing = val('SELECT id FROM projects WHERE quote_id = ?', [$id]))) {
            flash('A project already exists for this quotation.', 'error');
            redirect(url('projects', ['a' => 'view', 'id' => $existing]));
        }
        $cid = quote_customer($quote);
        if (!$cid) {
            flash('Link this quotation to a customer or a lead first.', 'error');
            redirect(url('quotes', ['a' => 'view', 'id' => $id]));
        }
        $cust = row('SELECT * FROM customers WHERE id = ?', [$cid]);
        as_system(static fn() => record_save('quotes', $id, ['status' => 'Accepted', 'customer_id' => (string)$cid], null, true));
        if ($quote['lead_id']) as_system(static fn() => record_save('leads', (int)$quote['lead_id'], ['status' => 'Won'], null, true));
        if ($action === 'to_project') {
            $res = as_system(static fn() => record_save('projects', 0, [
                'name' => mb_substr($quote['title'] . ' - ' . $cust['name'], 0, 180), 'customer_id' => (string)$cid, 'quote_id' => (string)$id,
                'system_size_kw' => $quote['system_size_kw'], 'system_type' => $quote['system_type'], 'contract_value' => $quote['total'],
                'status' => 'Planning', 'start_date' => date('Y-m-d'), 'address' => $cust['address'], 'city' => $cust['city'],
                'manager_id' => (string)uid(),
            ]), uid());
            if ($res['errors']) {
                flash('Could not create the project: ' . implode(' ', $res['errors']), 'error');
                redirect(url('quotes', ['a' => 'view', 'id' => $id]));
            }
            flash('Project created from the quotation. Review the details and assign a team.');
            redirect(url('projects', ['a' => 'edit', 'id' => $res['id']]));
        }
        $lines = rows('SELECT product_id, description, qty, unit, unit_price, tax_rate FROM quote_items WHERE parent_id = ? ORDER BY id', [$id]);
        $res = as_system(static fn() => record_save('invoices', 0, [
            'title' => $quote['title'], 'customer_id' => (string)$cid,
            'project_id' => (string)(val('SELECT id FROM projects WHERE quote_id = ?', [$id]) ?: ''),
            'invoice_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+7 days')), 'status' => 'Draft',
            'terms' => setting('invoice_terms'),
        ], ['rows' => $lines, 'discount' => $quote['discount']]), uid());
        if ($res['errors']) {
            flash('Could not create the invoice: ' . implode(' ', $res['errors']), 'error');
            redirect(url('quotes', ['a' => 'view', 'id' => $id]));
        }
        flash('Invoice drafted from the quotation. Adjust the lines if this is a part / advance invoice.');
        redirect(url('invoices', ['a' => 'edit', 'id' => $res['id']]));
    }
    http_response_code(404);
    exit('Unknown action.');
}

/** Resolve "Lead" + id to [module key, module] and check access. */
function entity_guard(string $type, int $id): array
{
    $mk = module_by_singular($type);
    if (!$mk || !$id || !can($mk)) {
        http_response_code(403);
        exit('Not allowed.');
    }
    $mod = modules()[$mk];
    if (!record_visible($mk, $id)) {
        http_response_code(404);
        exit('Record not found.');
    }
    return [$mk, $mod];
}

function storage_used_mb(): float
{
    $bytes = 0;
    foreach (new DirectoryIterator(tenant_dir('uploads')) as $f) if ($f->isFile()) $bytes += $f->getSize();
    return $bytes / 1048576;
}

function generic_action(string $action): void
{
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($action === 'doc_download') {
        $doc = row('SELECT * FROM documents WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
        if (!$doc) { http_response_code(404); exit('File not found.'); }
        entity_guard($doc['entity_type'], (int)$doc['entity_id']);
        $path = tenant_dir('uploads') . '/' . basename($doc['stored_name']);
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = $raw === false ? null : open_file($raw);
        if ($data === null) { http_response_code(404); exit('The file is missing or could not be decrypted.'); }
        audit('Downloaded document', $doc['entity_type'], (int)$doc['entity_id'], $doc['title'] . ' (' . $doc['original_name'] . ')', null, 'data');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $doc['original_name']) . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: private, no-store');
        echo $data;
        exit;
    }
    if ($action === 'lookup') {
        // Type-to-search for linked records. Only returns records the user is allowed to see.
        $mk = (string)($_GET['m'] ?? '');
        $map = fk_map();
        if (!isset($map[$mk]) || (isset(modules()[$mk]) && !in_array($mk, ['users'], true) && !can($mk))) json_out(['error' => 'forbidden'], 403);
        [$table, $label] = $map[$mk];
        $term = trim((string)($_GET['q'] ?? ''));
        $where = isset(modules()[$mk]) ? scope_sql($mk) : '1=1';
        $params = [];
        if ($term !== '') {
            $where .= " AND ($label LIKE ?" . (ctype_digit($term) ? ' OR id = ?' : '') . ')';
            $params[] = '%' . $term . '%';
            if (ctype_digit($term)) $params[] = (int)$term;
        }
        $found = rows("SELECT id, $label AS label FROM `$table` WHERE $where ORDER BY id DESC LIMIT 20", $params);
        json_out(array_map(static fn($r) => ['id' => (int)$r['id'], 'label' => (string)$r['label']], $found));
    }
    if ($action === 'notif_open') {
        $n = row('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [(int)($_GET['id'] ?? 0), uid()]);
        if ($n) {
            q('UPDATE notifications SET is_read = 1 WHERE id = ?', [$n['id']]);
            if ($n['link'] && strncmp($n['link'], 'index.php?', 10) === 0) redirect($n['link']);
        }
        redirect(url('notifications'));
    }
    if (!$isPost) redirect(url('dashboard'));

    switch ($action) {
        case 'note_add':
            $type = (string)($_POST['entity_type'] ?? '');
            $eid = (int)($_POST['entity_id'] ?? 0);
            [$mk] = entity_guard($type, $eid);
            $body = trim((string)($_POST['body'] ?? ''));
            $itype = (string)($_POST['itype'] ?? 'Note');
            if (!in_array($itype, ['Note', 'Call', 'Email', 'Meeting', 'WhatsApp', 'Site Visit'], true)) $itype = 'Note';
            if ($body !== '') {
                // An AI-assisted note is a draft the employee reviewed and chose to save; it is stored as theirs, marked AI-assisted.
                $aiAssisted = !empty($_POST['ai_assisted']) ? 1 : 0;
                q('INSERT INTO interactions (entity_type, entity_id, itype, body, ai_assisted, user_id) VALUES (?, ?, ?, ?, ?, ?)', [$type, $eid, $itype, mb_substr($body, 0, 5000), $aiAssisted, uid()]);
                audit('Logged ' . strtolower($itype) . ($aiAssisted ? ' (AI-assisted draft, reviewed by the user)' : ''), $type, $eid, mb_substr($body, 0, 200));
                if ($mk === 'leads' && !empty($_POST['next_follow_up']) && can('leads', 'edit')) {
                    $d = DateTime::createFromFormat('Y-m-d', (string)$_POST['next_follow_up']);
                    if ($d) record_save('leads', $eid, ['next_follow_up' => $d->format('Y-m-d')], null, true);
                }
                flash('Added to the timeline.');
            }
            redirect(url($mk, ['a' => 'view', 'id' => $eid]));
            break;
        case 'note_delete':
            $n = row('SELECT * FROM interactions WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($n) {
                [$mk] = entity_guard($n['entity_type'], (int)$n['entity_id']);
                if ((int)$n['user_id'] === uid() || can($mk, 'delete')) {
                    q('DELETE FROM interactions WHERE id = ?', [$n['id']]);
                    audit('Deleted timeline entry', $n['entity_type'], (int)$n['entity_id'], $n['itype'] . ': ' . mb_substr($n['body'], 0, 180));
                }
                redirect(url($mk, ['a' => 'view', 'id' => $n['entity_id']]));
            }
            break;
        case 'doc_upload':
            $type = (string)($_POST['entity_type'] ?? '');
            $eid = (int)($_POST['entity_id'] ?? 0);
            [$mk] = entity_guard($type, $eid);
            $back = url($mk, ['a' => 'view', 'id' => $eid]);
            $file = $_FILES['file'] ?? null;
            if (!$file || !is_array($file) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                flash('Upload failed. Choose a file smaller than ' . UPLOAD_MAX_MB . ' MB.', 'error');
                redirect($back);
            }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, explode(',', UPLOAD_EXTENSIONS), true)) {
                flash('That file type is not allowed.', 'error');
                redirect($back);
            }
            if ($file['size'] > (int)UPLOAD_MAX_MB * 1048576) {
                flash('File is larger than ' . UPLOAD_MAX_MB . ' MB.', 'error');
                redirect($back);
            }
            $quota = (int)(tenant()['max_storage_mb'] ?? 0);
            if ($quota > 0 && storage_used_mb() + $file['size'] / 1048576 > $quota) {
                flash('Your workspace has used its ' . $quota . ' MB of file storage. Remove old files or ask for more space.', 'error');
                redirect($back);
            }
            $stored = bin2hex(random_bytes(16)) . '.bin';
            $data = file_get_contents($file['tmp_name']);
            if ($data === false || file_put_contents(tenant_dir('uploads') . '/' . $stored, seal_file($data), LOCK_EX) === false) {
                flash('Could not store the file. Check that the storage folder is writable.', 'error');
                redirect($back);
            }
            $title = trim((string)($_POST['title'] ?? '')) ?: pathinfo($file['name'], PATHINFO_FILENAME);
            $docType = in_array($_POST['doc_type'] ?? '', DOC_TYPES, true) ? (string)$_POST['doc_type'] : null;
            q('INSERT INTO documents (entity_type, entity_id, title, doc_type, original_name, stored_name, file_size, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$type, $eid, mb_substr($title, 0, 180), $docType, mb_substr(basename($file['name']), 0, 250), $stored, (int)$file['size'], uid()]);
            audit('Uploaded document', $type, $eid, $title . ($docType ? ' [' . $docType . ']' : '') . ' (' . $file['name'] . ', ' . number_format($file['size'] / 1024) . ' KB, encrypted)', null, 'data');
            flash('Document uploaded and encrypted.');
            redirect($back);
            break;
        case 'doc_delete':
            $doc = row('SELECT * FROM documents WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($doc) {
                [$mk] = entity_guard($doc['entity_type'], (int)$doc['entity_id']);
                if (!can($mk, 'edit')) {
                    flash('Your role cannot delete documents here.', 'error');
                    redirect(url($mk, ['a' => 'view', 'id' => $doc['entity_id']]));
                }
                @unlink(tenant_dir('uploads') . '/' . basename($doc['stored_name']));
                q('DELETE FROM documents WHERE id = ?', [$doc['id']]);
                audit('Deleted document', $doc['entity_type'], (int)$doc['entity_id'], $doc['title'] . ' (' . $doc['original_name'] . ')', null, 'data');
                flash('Document removed.');
                redirect(url($mk, ['a' => 'view', 'id' => $doc['entity_id']]));
            }
            break;
        case 'doc_type':
            $doc = row('SELECT * FROM documents WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
            if ($doc) {
                [$mk] = entity_guard($doc['entity_type'], (int)$doc['entity_id']);
                $new = in_array($_POST['doc_type'] ?? '', DOC_TYPES, true) ? (string)$_POST['doc_type'] : null;
                if (!can($mk, 'edit')) {
                    flash('Your role cannot change documents here.', 'error');
                } elseif ($new !== $doc['doc_type']) {
                    q('UPDATE documents SET doc_type = ? WHERE id = ?', [$new, $doc['id']]);
                    audit('Changed document type', $doc['entity_type'], (int)$doc['entity_id'], $doc['title'], ['Document type' => [(string)$doc['doc_type'], (string)$new]], 'data');
                    flash('Document type saved.');
                }
                redirect(url($mk, ['a' => 'view', 'id' => $doc['entity_id']]));
            }
            break;
        case 'task_done':
            $taskId = (int)($_POST['id'] ?? 0);
            if (can('tasks', 'edit') && record_visible('tasks', $taskId)) {
                record_save('tasks', $taskId, ['status' => 'Completed'], null, true);
                flash('Task completed.');
            } else {
                flash('Your role cannot complete that task.', 'error');
            }
            $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
            $qs = parse_url($ref, PHP_URL_QUERY);
            redirect($qs && parse_url($ref, PHP_URL_HOST) === ($_SERVER['SERVER_NAME'] ?? '') ? 'index.php?' . $qs : url('tasks', ['view' => 'mine']));
            break;
        case 'ms_add':
        case 'ms_update':
        case 'ms_delete':
            if (!can('projects', 'edit')) { http_response_code(403); exit('Not allowed.'); }
            if ($action === 'ms_add') {
                $pid = (int)($_POST['project_id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                if ($pid && $name !== '' && record_visible('projects', $pid)) {
                    $sort = (int)val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM project_milestones WHERE project_id = ?', [$pid]);
                    q('INSERT INTO project_milestones (project_id, name, sort_order) VALUES (?, ?, ?)', [$pid, mb_substr($name, 0, 150), $sort]);
                    audit('Added milestone', 'Project', $pid, $name);
                }
            } else {
                $ms = row('SELECT * FROM project_milestones WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
                if (!$ms || !record_visible('projects', (int)$ms['project_id'])) redirect(url('projects'));
                $pid = (int)$ms['project_id'];
                if ($action === 'ms_delete') {
                    q('DELETE FROM project_milestones WHERE id = ?', [$ms['id']]);
                    audit('Removed milestone', 'Project', $pid, $ms['name']);
                } else {
                    $status = (string)($_POST['status'] ?? $ms['status']);
                    if (!in_array($status, ['Pending', 'In Progress', 'Done'], true)) $status = $ms['status'];
                    $due = (string)($_POST['due_date'] ?? '');
                    $d = $due !== '' ? DateTime::createFromFormat('Y-m-d', $due) : null;
                    $newDue = $d ? $d->format('Y-m-d') : null;
                    $done = $status === 'Done' ? ($ms['done_date'] ?: date('Y-m-d')) : null;
                    q('UPDATE project_milestones SET status = ?, due_date = ?, done_date = ? WHERE id = ?', [$status, $newDue, $done, $ms['id']]);
                    $changes = [];
                    if ($status !== $ms['status']) $changes['Status'] = [$ms['status'], $status];
                    if ($newDue !== $ms['due_date']) $changes['Due date'] = [fdate($ms['due_date']), fdate($newDue)];
                    if ($changes) audit('Updated milestone: ' . $ms['name'], 'Project', $pid, $ms['name'], $changes);
                }
            }
            redirect(url('projects', ['a' => 'view', 'id' => $pid]) . '#milestones');
            break;
        case 'lead_move':
            header('Content-Type: application/json');
            $status = (string)($_POST['status'] ?? '');
            $id = (int)($_POST['id'] ?? 0);
            $lead = can('leads', 'edit') ? row('SELECT id, status, name FROM leads WHERE id = ? AND ' . scope_sql('leads'), [$id]) : null;
            if (!$lead || !in_array($status, LEAD_STATUSES, true)) {
                http_response_code(400);
                exit(json_encode(['ok' => false]));
            }
            if ($lead['status'] !== $status) {
                $res = record_save('leads', $id, ['status' => $status], null, true);
                if ($res['errors']) {
                    http_response_code(400);
                    exit(json_encode(['ok' => false, 'errors' => $res['errors']]));
                }
            }
            exit(json_encode(['ok' => true]));
        case 'notif_read_all':
            q('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [uid()]);
            flash('All notifications marked as read.');
            redirect(url('notifications'));
            break;
    }
    redirect(url('dashboard'));
}
