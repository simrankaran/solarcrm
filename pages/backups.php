<?php
/* Encrypted backups: create, verify, download, restore (from the list or an uploaded file), retention. */
if (($_GET['a'] ?? '') === 'download') {
    $path = backup_path((string)($_GET['f'] ?? ''));
    if (!$path) { http_response_code(404); exit('Backup not found.'); }
    audit('Downloaded backup', null, null, basename($path), null, 'data');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}
if ($isPost) {
    $do = (string)($_POST['do'] ?? '');
    try {
        switch ($do) {
            case 'create':
                $name = backup_create('manual');
                flash('Backup created and encrypted: ' . $name);
                break;
            case 'verify':
                $path = backup_path((string)($_POST['f'] ?? ''));
                if (!$path) throw new RuntimeException('Backup not found.');
                [$ok, $msg] = backup_verify($path);
                audit('Verified backup', null, null, basename($path) . ': ' . $msg, null, 'system');
                flash($msg, $ok ? 'success' : 'error');
                break;
            case 'delete':
                flash(backup_delete((string)($_POST['f'] ?? '')) ? 'Backup deleted.' : 'Backup not found.');
                break;
            case 'restore':
            case 'restore_upload':
                if (($_POST['confirm'] ?? '') !== tenant()['slug']) throw new RuntimeException('Type the workspace address "' . tenant()['slug'] . '" to confirm the restore.');
                if ($do === 'restore_upload') {
                    $file = $_FILES['backup'] ?? null;
                    if (!$file || !is_array($file) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Upload failed. Check the file size limit (' . ini_get('upload_max_filesize') . ').');
                    $path = backup_dir() . '/uploaded-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.tmp';
                    move_uploaded_file($file['tmp_name'], $path);
                    $h = read_stream_header($path);
                    audit('Uploaded backup file for restore', null, null, $file['name'] . ' (workspace ' . ($h['tenant_slug'] ?? '?') . ', ' . ($h['created_at'] ?? '?') . ')', null, 'data');
                } else {
                    $path = backup_path((string)($_POST['f'] ?? ''));
                    if (!$path) throw new RuntimeException('Backup not found.');
                }
                try {
                    $safety = backup_restore($path);
                } finally {
                    if ($do === 'restore_upload') @unlink($path);
                }
                // The restored database may not contain the current session's user.
                memo_forget();
                if (!user()) logout_session('The workspace was restored from a backup. Please sign in again.');
                flash('Restore complete. A safety backup of the previous state was saved as ' . $safety . '.');
                break;
            case 'settings':
                $auto = !empty($_POST['backup_auto']) ? '1' : '0';
                $keep = (string)max(1, min(365, (int)($_POST['backup_keep'] ?? 14)));
                $changes = [];
                if ($auto !== setting('backup_auto', '1')) $changes['Daily automatic backup'] = [setting('backup_auto', '1') === '1' ? 'On' : 'Off', $auto === '1' ? 'On' : 'Off'];
                if ($keep !== setting('backup_keep', '14')) $changes['Backups kept'] = [setting('backup_keep', '14'), $keep];
                setting_set('backup_auto', $auto);
                setting_set('backup_keep', $keep);
                if ($changes) audit('Updated backup settings', null, null, null, $changes, 'system');
                flash('Backup settings saved.');
                break;
        }
    } catch (Throwable $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect(url('backups'));
}

$list = backup_list();
$lastAuto = null;
foreach ($list as $b) if (($b['header']['reason'] ?? '') === 'scheduled') { $lastAuto = $b; break; }
layout_header('Backup & Restore', 'backups');
?>
<div class="page-head">
    <div><h1>Backup &amp; restore</h1><p class="muted">Full backups of this workspace: every record, the audit log and all uploaded files, compressed and encrypted (AES-256-GCM).</p></div>
    <div class="actions">
        <form method="post" action="<?= e(url('backups')) ?>"><?= csrf_field() ?><input type="hidden" name="do" value="create"><button class="btn btn-primary" type="submit"><?= icon('database') ?> Back up now</button></form>
    </div>
</div>
<?php stat_row([
    'Backups stored' => count($list),
    'Newest' => $list ? e(fdatetime(date('Y-m-d H:i:s', $list[0]['mtime']))) : '<span class="text-red">none yet</span>',
    'Last automatic backup' => $lastAuto ? e(fdatetime(date('Y-m-d H:i:s', $lastAuto['mtime']))) : '<span class="muted">not yet</span>',
    'Total size' => e(number_format(array_sum(array_column($list, 'size')) / 1048576, 1)) . ' MB',
]); ?>
<div class="card">
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Backup</th><th>Created</th><th>Type</th><th class="num">Records</th><th class="num">Files</th><th class="num">Size</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($list as $b): $h = $b['header'] ?? []; ?>
            <tr>
                <td><small><code><?= e($b['name']) ?></code></small><?php if ($b['error']): ?><small class="text-red block"><?= e($b['error']) ?></small><?php endif; ?></td>
                <td><?= e(fdatetime($h['created_at'] ?? date('c', $b['mtime']))) ?><small class="muted block"><?= e($h['by'] ?? '') ?></small></td>
                <td><?= e(ucfirst((string)($h['reason'] ?? ''))) ?></td>
                <td class="num"><?= number_format((int)($h['rows'] ?? 0)) ?></td>
                <td class="num"><?= (int)($h['files'] ?? 0) ?></td>
                <td class="num"><?= e(number_format($b['size'] / 1048576, 2)) ?> MB</td>
                <td class="row-actions">
                    <a href="<?= e(url('backups', ['a' => 'download', 'f' => $b['name']])) ?>">Download</a>
                    <?= post_button(url('backups'), 'Verify', 'link', '', ['do' => 'verify', 'f' => $b['name']]) ?>
                    <button type="button" class="link" data-restore="<?= e($b['name']) ?>">Restore</button>
                    <?= post_button(url('backups'), 'Delete', 'link', 'Delete this backup permanently?', ['do' => 'delete', 'f' => $b['name']]) ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$list): ?><tr><td colspan="7" class="muted">No backups yet. Click "Back up now".</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</div>
<div class="grid-2">
    <form class="card form-card" method="post" action="<?= e(url('backups')) ?>" id="restore-form" data-confirm="Restore will REPLACE all current data and files in this workspace with the backup. A safety backup is taken first. Continue?">
        <?= csrf_field() ?><input type="hidden" name="do" value="restore">
        <h3 class="card-title">Restore from the list</h3>
        <div class="field"><label for="r_file">Backup</label>
            <select id="r_file" name="f" required><option value="">— choose —</option><?php foreach ($list as $b): ?><option value="<?= e($b['name']) ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select>
        </div>
        <div class="field"><label for="r_confirm">Type the workspace address <b><?= e(tenant()['slug']) ?></b> to confirm</label><input id="r_confirm" name="confirm" autocomplete="off" required></div>
        <button class="btn btn-danger" type="submit">Restore</button>
        <p class="muted small">The file is decrypted and checked completely before anything is changed. If it is damaged or was altered, nothing is restored.</p>
    </form>
    <form class="card form-card" method="post" enctype="multipart/form-data" action="<?= e(url('backups')) ?>" data-confirm="Restore will REPLACE all current data and files in this workspace with the uploaded backup. A safety backup is taken first. Continue?">
        <?= csrf_field() ?><input type="hidden" name="do" value="restore_upload">
        <h3 class="card-title">Restore from a file</h3>
        <div class="field"><label for="r_upload">Backup file (.scbk)</label><input id="r_upload" type="file" name="backup" accept=".scbk" required></div>
        <div class="field"><label for="r_confirm2">Type <b><?= e(tenant()['slug']) ?></b> to confirm</label><input id="r_confirm2" name="confirm" autocomplete="off" required></div>
        <button class="btn btn-danger" type="submit">Upload and restore</button>
        <p class="muted small">Works with backups from this server or any server that has the same master key.</p>
    </form>
</div>
<form class="card form-card" method="post" action="<?= e(url('backups')) ?>">
    <?= csrf_field() ?><input type="hidden" name="do" value="settings">
    <h3 class="card-title">Schedule and retention</h3>
    <label class="check"><input type="checkbox" name="backup_auto" value="1" <?= setting('backup_auto', '1') === '1' ? 'checked' : '' ?>> Back up automatically every day</label>
    <div class="field narrow-field"><label for="b_keep">Keep the newest</label><input id="b_keep" type="number" min="1" max="365" name="backup_keep" value="<?= e(setting('backup_keep', '14')) ?>"><small>backups (older ones are deleted automatically)</small></div>
    <button class="btn" type="submit">Save</button>
    <p class="muted small">Backups are stored in the server's private data folder. For disaster recovery, regularly copy them, together with the master key, to another place such as a different disk or cloud storage. A backup cannot be opened without the master key.</p>
</form>
<?php layout_footer(); ?>
