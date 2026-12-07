<?php
/**
 * Backup & restore.
 *
 * A backup is one .scbk file: the workspace database (SQL) plus its uploaded files, gzip-compressed and then
 * encrypted in authenticated 1 MB chunks with a random key. That key is stored in the file, wrapped by the
 * master key, so a backup can be restored on any server that has the same master key.
 * A SHA-256 checksum is kept next to each file. Restoring always takes a safety backup first.
 */

function backup_dir(): string
{
    return tenant_dir('backups');
}

/** Write a SQL dump of a database. One statement per line, so it can be restored line by line. */
function sql_dump(PDO $pdo, string $file): array
{
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $fh = fopen($file, 'wb');
    fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
    $stats = ['tables' => 0, 'rows' => 0];
    $tables = [];
    $list = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
    while ($t = $list->fetch(PDO::FETCH_NUM)) $tables[] = $t[0];
    $list->closeCursor();
    foreach ($tables as $t) {
        $stats['tables']++;
        $res = $pdo->query("SHOW CREATE TABLE `$t`");
        $create = $res->fetch(PDO::FETCH_NUM)[1];
        $res->closeCursor();
        fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n" . str_replace(["\r\n", "\n", "\r"], ' ', $create) . ";\n");
        $stmt = $pdo->query("SELECT * FROM `$t`");
        $cols = null;
        $batch = '';
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) $cols = '(`' . implode('`, `', array_keys($r)) . '`)';
            $vals = [];
            foreach ($r as $v) $vals[] = $v === null ? 'NULL' : $pdo->quote((string)$v);
            $tuple = '(' . implode(',', $vals) . ')';
            if ($batch !== '' && strlen($batch) + strlen($tuple) > 400000) {
                fwrite($fh, "INSERT INTO `$t` $cols VALUES $batch;\n");
                $batch = '';
            }
            $batch .= ($batch === '' ? '' : ',') . $tuple;
            $stats['rows']++;
        }
        $stmt->closeCursor();
        if ($batch !== '') fwrite($fh, "INSERT INTO `$t` $cols VALUES $batch;\n");
    }
    fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
    fclose($fh);
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    return $stats;
}

/* Container: a gzip stream of entries [ 'E' | name length (2) | name | size (8) | bytes ], ended by 'Z'. */
function container_add($gz, string $name, string $path): void
{
    gzwrite($gz, 'E' . pack('n', strlen($name)) . $name . pack('J', filesize($path)));
    $in = fopen($path, 'rb');
    while (!feof($in)) {
        $chunk = fread($in, 1048576);
        if ($chunk === false || $chunk === '') break;
        gzwrite($gz, $chunk);
    }
    fclose($in);
}
function container_add_string($gz, string $name, string $data): void
{
    gzwrite($gz, 'E' . pack('n', strlen($name)) . $name . pack('J', strlen($data)) . $data);
}
function gz_read_exact($gz, int $len): string
{
    $buf = '';
    while (strlen($buf) < $len && !gzeof($gz)) {
        $part = gzread($gz, min(1048576, $len - strlen($buf)));
        if ($part === false || $part === '') break;
        $buf .= $part;
    }
    return $buf;
}
/** Extract a container into $dir. Returns the list of entry names. Rejects unsafe paths. */
function container_extract(string $file, string $dir): array
{
    $gz = gzopen($file, 'rb');
    if (!$gz) throw new RuntimeException('Cannot read the backup contents.');
    $names = [];
    while (true) {
        $type = gz_read_exact($gz, 1);
        if ($type === 'Z') break;
        if ($type !== 'E') throw new RuntimeException('The backup contents are damaged.');
        $nlen = unpack('n', gz_read_exact($gz, 2))[1];
        $name = gz_read_exact($gz, $nlen);
        if ($name === '' || str_contains($name, '..') || str_contains($name, '\\') || $name[0] === '/') {
            throw new RuntimeException('The backup contains an unsafe file name.');
        }
        $size = unpack('J', gz_read_exact($gz, 8))[1];
        $target = $dir . '/' . $name;
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0770, true);
        $out = fopen($target, 'wb');
        $left = $size;
        while ($left > 0) {
            $chunk = gz_read_exact($gz, (int)min(1048576, $left));
            if ($chunk === '') throw new RuntimeException('The backup contents are incomplete.');
            fwrite($out, $chunk);
            $left -= strlen($chunk);
        }
        fclose($out);
        $names[] = $name;
    }
    gzclose($gz);
    return $names;
}

function temp_dir(): string
{
    $d = data_dir('tmp') . '/' . bin2hex(random_bytes(8));
    mkdir($d, 0770, true);
    return $d;
}
function rm_tree(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Create an encrypted backup of the current workspace. Returns the file name. */
function backup_create(string $reason = 'manual', bool $applyRetention = true): string
{
    set_time_limit(600);
    $t = tenant();
    $tmp = temp_dir();
    try {
        $stats = sql_dump(pdo_connect($t['db_host'] ?: null, $t['db_name']), $tmp . '/database.sql');
        $uploads = tenant_dir('uploads');
        $files = [];
        foreach (new DirectoryIterator($uploads) as $f) if ($f->isFile()) $files[] = $f->getFilename();
        $manifest = [
            'format' => 1, 'created_at' => date('c'), 'app_version' => APP_VERSION, 'schema_version' => setting('schema_version'),
            'tenant' => ['id' => (int)$t['id'], 'slug' => $t['slug'], 'name' => $t['name']],
            'data_key' => $t['data_key'], 'tables' => $stats['tables'], 'rows' => $stats['rows'], 'files' => count($files), 'reason' => $reason,
        ];
        $gz = gzopen($tmp . '/payload.gz', 'wb6');
        container_add_string($gz, 'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
        container_add($gz, 'database.sql', $tmp . '/database.sql');
        foreach ($files as $f) container_add($gz, 'files/' . $f, $uploads . '/' . $f);
        gzwrite($gz, 'Z');
        gzclose($gz);

        $key = random_bytes(32);
        $header = json_encode([
            'format' => 'solarcrm-backup', 'version' => 1, 'created_at' => date('c'), 'reason' => $reason,
            'tenant_id' => (int)$t['id'], 'tenant_slug' => $t['slug'], 'tenant_name' => $t['name'],
            'by' => user()['name'] ?? (PHP_SAPI === 'cli' ? 'Scheduler' : 'System'),
            'tables' => $stats['tables'], 'rows' => $stats['rows'], 'files' => count($files),
            'app_version' => APP_VERSION, 'key' => wrap_key($key),
        ]);
        $name = 'backup-' . $t['slug'] . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.scbk';
        $final = backup_dir() . '/' . $name;
        encrypt_stream($tmp . '/payload.gz', $final, $key, $header);
        file_put_contents($final . '.sha256', hash_file('sha256', $final) . '  ' . $name . "\n");
    } finally {
        rm_tree($tmp);
    }
    audit('Backup created', null, null, $name . ' (' . $reason . ', ' . $stats['rows'] . ' rows, ' . count($files) . ' files)', null, 'system');
    if ($applyRetention) backup_retention();
    return $name;
}

function backup_path(string $name): ?string
{
    $name = basename($name);
    if (!preg_match('/^backup-[a-z0-9-]+-\d{8}-\d{6}-[a-f0-9]{6}\.scbk$/', $name)) return null;
    $path = backup_dir() . '/' . $name;
    return is_file($path) ? $path : null;
}

/** Backups of the current workspace, newest first, with their header details. */
function backup_list(): array
{
    $out = [];
    foreach (glob(backup_dir() . '/*.scbk') ?: [] as $path) {
        $item = ['name' => basename($path), 'size' => filesize($path), 'mtime' => filemtime($path), 'header' => null, 'error' => null];
        try {
            $item['header'] = read_stream_header($path);
        } catch (Throwable $ex) {
            $item['error'] = $ex->getMessage();
        }
        $out[] = $item;
    }
    usort($out, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $out;
}

/** Compare a backup with its checksum, then decrypt it fully to prove it can be restored. */
function backup_verify(string $path): array
{
    $sumFile = $path . '.sha256';
    if (is_file($sumFile)) {
        $expected = strtok((string)file_get_contents($sumFile), ' ');
        if (!hash_equals((string)$expected, hash_file('sha256', $path))) return [false, 'Checksum mismatch: the file has been changed or damaged.'];
    }
    $tmp = temp_dir();
    try {
        $h = read_stream_header($path);
        decrypt_stream($path, $tmp . '/payload.gz', unwrap_key((string)$h['key']));
        $names = container_extract($tmp . '/payload.gz', $tmp . '/x');
        if (!in_array('database.sql', $names, true) || !in_array('manifest.json', $names, true)) return [false, 'The backup is missing its database.'];
        return [true, 'Backup is intact: ' . number_format((int)$h['rows']) . ' rows, ' . (int)$h['files'] . ' files, checksum and encryption verified.'];
    } catch (Throwable $ex) {
        return [false, $ex->getMessage()];
    } finally {
        rm_tree($tmp);
    }
}

/**
 * Restore the current workspace from a backup file. Takes a safety backup first.
 * Everything in the workspace (database and files) is replaced by the backup's contents.
 */
function backup_restore(string $path): string
{
    set_time_limit(900);
    $h = read_stream_header($path);
    $sumFile = $path . '.sha256';
    if (is_file($sumFile)) {
        $expected = strtok((string)file_get_contents($sumFile), ' ');
        if (!hash_equals((string)$expected, hash_file('sha256', $path))) throw new RuntimeException('Checksum mismatch: the backup file has been changed or damaged. Nothing was restored.');
    }
    $tmp = temp_dir();
    try {
        // Decrypt and unpack completely before touching anything, so a bad file changes nothing.
        decrypt_stream($path, $tmp . '/payload.gz', unwrap_key((string)$h['key']));
        container_extract($tmp . '/payload.gz', $tmp . '/x');
        $manifest = json_decode((string)file_get_contents($tmp . '/x/manifest.json'), true);
        if (!is_array($manifest) || !is_file($tmp . '/x/database.sql')) throw new RuntimeException('The backup is missing its database.');

        $safety = backup_create('before restore', false);

        $pdo = db();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $t[0] . '`');
        }
        $fh = fopen($tmp . '/x/database.sql', 'rb');
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line !== '') $pdo->exec($line);
        }
        fclose($fh);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        // Files: replace the workspace's uploads with the backup's.
        $uploads = tenant_dir('uploads');
        foreach (new DirectoryIterator($uploads) as $f) if ($f->isFile()) @unlink($f->getPathname());
        if (is_dir($tmp . '/x/files')) {
            foreach (new DirectoryIterator($tmp . '/x/files') as $f) {
                if ($f->isFile()) rename($f->getPathname(), $uploads . '/' . $f->getFilename());
            }
        }
        // Files and encrypted fields were sealed with the backed-up workspace's key: use it from now on.
        if (!empty($manifest['data_key']) && $manifest['data_key'] !== tenant()['data_key']) {
            unwrap_key((string)$manifest['data_key']); // proves the master key can open it
            pq('UPDATE tenants SET data_key = ? WHERE id = ?', [$manifest['data_key'], tid()]);
            set_tenant(tenant_by_id(tid()));
        }
    } finally {
        rm_tree($tmp);
    }
    memo_forget();
    cache_clear();
    ensure_schema();
    audit('Backup restored', null, null, basename($path) . ' from ' . ($h['created_at'] ?? '?') . '; safety backup ' . $safety, null, 'system');
    platform_audit('Workspace restored from backup', 'Workspace', tid(), basename($path));
    return $safety;
}

function backup_delete(string $name): bool
{
    $path = backup_path($name);
    if (!$path) return false;
    @unlink($path . '.sha256');
    $ok = @unlink($path);
    if ($ok) audit('Backup deleted', null, null, $name, null, 'system');
    return $ok;
}

/** Keep the newest N backups (Backup & Restore → "Keep"). */
function backup_retention(): void
{
    $keep = max(1, (int)setting('backup_keep', '14'));
    foreach (array_slice(backup_list(), $keep) as $b) {
        @unlink(backup_dir() . '/' . $b['name'] . '.sha256');
        @unlink(backup_dir() . '/' . $b['name']);
    }
}

/** Back up the platform database (workspace registry, wrapped keys, API keys) to DATA_DIR/platform/backups. */
function platform_backup_create(): string
{
    $tmp = temp_dir();
    try {
        $stats = sql_dump(pdo_connect(null, PLATFORM_DB), $tmp . '/database.sql');
        $gz = gzopen($tmp . '/payload.gz', 'wb6');
        container_add_string($gz, 'manifest.json', json_encode(['format' => 1, 'platform' => true, 'created_at' => date('c'), 'app_version' => APP_VERSION]));
        container_add($gz, 'database.sql', $tmp . '/database.sql');
        gzwrite($gz, 'Z');
        gzclose($gz);
        $key = random_bytes(32);
        $name = 'platform-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.scbk';
        $final = data_dir('platform/backups') . '/' . $name;
        encrypt_stream($tmp . '/payload.gz', $final, $key, json_encode([
            'format' => 'solarcrm-backup', 'version' => 1, 'created_at' => date('c'), 'platform' => true,
            'tables' => $stats['tables'], 'rows' => $stats['rows'], 'key' => wrap_key($key),
        ]));
        file_put_contents($final . '.sha256', hash_file('sha256', $final) . '  ' . $name . "\n");
    } finally {
        rm_tree($tmp);
    }
    platform_audit('Platform database backed up', null, null, $name);
    return $name;
}
