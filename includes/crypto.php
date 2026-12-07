<?php
/**
 * Encryption at rest (AES-256-GCM, authenticated).
 *
 * Keys ("envelope encryption"):
 *  - master key: DATA_DIR/keys/master.key or SOLAR_MASTER_KEY. Never stored in a database.
 *  - each workspace has its own random data key, stored in the platform database wrapped (encrypted) by the master key.
 *  - each backup has its own random key, stored in the backup file wrapped by the master key.
 * Losing the master key makes encrypted data and backups unreadable: keep a copy somewhere safe.
 */

const ENC_PREFIX = 'enc:v1:';
const FILE_MAGIC = 'SCE1';
const STREAM_MAGIC = 'SCBK';
const STREAM_CHUNK = 1048576;

function master_key(): string
{
    return memo('master_key', static function (): string {
        if ((string)MASTER_KEY !== '') {
            $k = base64_decode((string)MASTER_KEY, true);
            if ($k === false || strlen($k) !== 32) fatal('Configuration error', 'SOLAR_MASTER_KEY must be 32 random bytes, base64-encoded.');
            return $k;
        }
        $file = data_dir('keys') . '/master.key';
        if (!is_file($file)) {
            // Only generate a key while nothing has been encrypted yet; otherwise a missing key means data loss, not a fresh start.
            if ((int)pval('SELECT COUNT(*) FROM tenants WHERE data_key IS NOT NULL') > 0) {
                fatal('Master key missing', 'The encryption master key was not found at ' . $file . '. Restore it from your safe copy. Encrypted data cannot be read without it.');
            }
            if (file_put_contents($file, base64_encode(random_bytes(32)) . "\n", LOCK_EX) === false) {
                fatal('Storage folder problem', 'Cannot write the master key to ' . $file . '.');
            }
            @chmod($file, 0600);
        }
        $k = base64_decode(trim((string)file_get_contents($file)), true);
        if ($k === false || strlen($k) !== 32) fatal('Master key damaged', 'The key file ' . $file . ' is not valid.');
        return $k;
    });
}

function aead_encrypt(string $plain, string $key, string $aad = ''): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($ct === false) throw new RuntimeException('Encryption failed.');
    return $iv . $tag . $ct;
}
function aead_decrypt(string $blob, string $key, string $aad = ''): ?string
{
    if (strlen($blob) < 28) return null;
    if (strlen($blob) === 28) {
        // Empty plaintext: still check the authentication tag.
        $check = openssl_encrypt('', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), $tag, $aad, 16);
        return $check !== false && hash_equals($tag, substr($blob, 12, 16)) ? '' : null;
    }
    $pt = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $aad);
    return $pt === false ? null : $pt;
}

function wrap_key(string $raw): string
{
    return 'mk1:' . base64_encode(aead_encrypt($raw, master_key(), 'solarcrm-key'));
}
function unwrap_key(string $wrapped): string
{
    $raw = strncmp($wrapped, 'mk1:', 4) === 0 ? base64_decode(substr($wrapped, 4), true) : false;
    $key = $raw === false ? null : aead_decrypt($raw, master_key(), 'solarcrm-key');
    if ($key === null || strlen($key) !== 32) {
        throw new RuntimeException('A data key could not be unlocked. The master key does not match this data.');
    }
    return $key;
}

/** The current workspace's data key. */
function tenant_key(): string
{
    return memo('tenant_key', static function (): string {
        $t = tenant();
        if (!$t) throw new RuntimeException('No workspace selected.');
        if (empty($t['data_key'])) {
            $wrapped = wrap_key(random_bytes(32));
            pq('UPDATE tenants SET data_key = ? WHERE id = ? AND data_key IS NULL', [$wrapped, $t['id']]);
            $t['data_key'] = (string)pval('SELECT data_key FROM tenants WHERE id = ?', [$t['id']]);
            $GLOBALS['TENANT']['data_key'] = $t['data_key'];
        }
        return unwrap_key($t['data_key']);
    });
}

function is_enc($v): bool
{
    return is_string($v) && strncmp($v, ENC_PREFIX, strlen(ENC_PREFIX)) === 0;
}
/** Encrypt a field value for storage. Empty values stay empty. */
function enc(?string $v): ?string
{
    if ($v === null || $v === '' || is_enc($v)) return $v;
    return ENC_PREFIX . base64_encode(aead_encrypt($v, tenant_key(), 'field'));
}
/** Decrypt a stored value. Plain values pass through unchanged. */
function dec($v)
{
    if (!is_enc($v)) return $v;
    $raw = base64_decode(substr($v, strlen(ENC_PREFIX)), true);
    $plain = $raw === false ? null : aead_decrypt($raw, tenant_key(), 'field');
    return $plain ?? '[unreadable]';
}

/** Encrypt an uploaded file's contents. */
function seal_file(string $data): string
{
    return FILE_MAGIC . aead_encrypt($data, tenant_key(), 'file');
}
/** Decrypt a stored file. Files saved before encryption existed are returned as they are. */
function open_file(string $data): ?string
{
    if (strncmp($data, FILE_MAGIC, 4) !== 0) return $data;
    return aead_decrypt(substr($data, 4), tenant_key(), 'file');
}

function read_exact($fh, int $len): string
{
    $buf = '';
    while (strlen($buf) < $len && !feof($fh)) {
        $part = fread($fh, $len - strlen($buf));
        if ($part === false || $part === '') break;
        $buf .= $part;
    }
    return $buf;
}

/**
 * Encrypt a file of any size in 1 MB authenticated chunks.
 * Layout: magic | version | header length | header (JSON, authenticated) | chunks of [flag C/F][length][iv|tag|ciphertext].
 * Each chunk's position and the final-chunk flag are authenticated, so reordering or truncation is detected.
 */
function encrypt_stream(string $inPath, string $outPath, string $key, string $header): void
{
    $in = fopen($inPath, 'rb');
    $out = fopen($outPath, 'wb');
    if (!$in || !$out) throw new RuntimeException('Cannot open files for encryption.');
    fwrite($out, STREAM_MAGIC . chr(1) . pack('N', strlen($header)) . $header);
    $hh = hash('sha256', $header, true);
    $i = 0;
    $chunk = read_exact($in, STREAM_CHUNK);
    while (true) {
        $next = read_exact($in, STREAM_CHUNK);
        $flag = $next === '' ? 'F' : 'C';
        $blob = aead_encrypt($chunk, $key, pack('N', $i) . $flag . $hh);
        fwrite($out, $flag . pack('N', strlen($blob)) . $blob);
        if ($flag === 'F') break;
        $chunk = $next;
        $i++;
    }
    fclose($in);
    if (fclose($out) === false) throw new RuntimeException('Writing the encrypted file failed.');
}

/** Returns the decoded header of an encrypted stream file. */
function read_stream_header(string $path): array
{
    $fh = fopen($path, 'rb');
    if (!$fh) throw new RuntimeException('Cannot open the file.');
    $magic = read_exact($fh, 5);
    if (strlen($magic) !== 5 || substr($magic, 0, 4) !== STREAM_MAGIC || ord($magic[4]) !== 1) {
        fclose($fh);
        throw new RuntimeException('This is not a SolarCRM backup file.');
    }
    $len = unpack('N', read_exact($fh, 4))[1] ?? 0;
    $raw = read_exact($fh, (int)$len);
    fclose($fh);
    $h = json_decode($raw, true);
    if (!is_array($h)) throw new RuntimeException('The backup header is damaged.');
    $h['_raw'] = $raw;
    return $h;
}

function decrypt_stream(string $inPath, string $outPath, string $key): void
{
    $in = fopen($inPath, 'rb');
    $out = fopen($outPath, 'wb');
    if (!$in || !$out) throw new RuntimeException('Cannot open files for decryption.');
    $magic = read_exact($in, 5);
    if (substr($magic, 0, 4) !== STREAM_MAGIC) throw new RuntimeException('This is not a SolarCRM backup file.');
    $hlen = unpack('N', read_exact($in, 4))[1];
    $hh = hash('sha256', read_exact($in, (int)$hlen), true);
    for ($i = 0; ; $i++) {
        $flag = read_exact($in, 1);
        if ($flag !== 'C' && $flag !== 'F') throw new RuntimeException('The backup file is incomplete or damaged.');
        $len = unpack('N', read_exact($in, 4))[1] ?? 0;
        $plain = aead_decrypt(read_exact($in, (int)$len), $key, pack('N', $i) . $flag . $hh);
        if ($plain === null) throw new RuntimeException('The backup failed its integrity check (wrong key, or the file was changed).');
        fwrite($out, $plain);
        if ($flag === 'F') break;
    }
    fclose($in);
    fclose($out);
}
