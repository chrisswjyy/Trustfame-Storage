<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
define('DATA', getenv('TF_DATA') ?: ROOT . '/data');
define('STORE', getenv('TF_STORAGE') ?: ROOT . '/storage');
const CHUNK = 5242880;
const TRASH_DAYS = 30;

foreach ([DATA, DATA . '/sessions', STORE, STORE . '/.tmp'] as $d) {
    if (!is_dir($d)) @mkdir($d, 0700, true);
}

function users(): array
{
    $f = DATA . '/users.json';
    return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
}

/** Ubah data user dengan lock supaya aman dari request bersamaan. */
function update_users(callable $fn): void
{
    $lock = fopen(DATA . '/users.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $users = $fn(users());
        $tmp = DATA . '/users.json.tmp';
        file_put_contents($tmp, json_encode(array_values($users), JSON_PRETTY_PRINT));
        @chmod($tmp, 0600);
        rename($tmp, DATA . '/users.json');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Mengembalikan pesan error, atau null jika valid. */
function validate_user(string $email, string $username, string $password, ?string $ignoreId = null): ?string
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return 'Format email tidak valid.';
    if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) return 'Username 3-32 karakter: huruf, angka, titik, strip, garis bawah.';
    if (strlen($password) < 6) return 'Password minimal 6 karakter.';
    foreach (users() as $u) {
        if ($u['id'] === $ignoreId) continue;
        if (strcasecmp($u['email'], $email) === 0) return 'Email sudah dipakai.';
        if (strcasecmp($u['username'], $username) === 0) return 'Username sudah dipakai.';
    }
    return null;
}

function create_user(string $email, string $username, string $password, string $role = 'member'): void
{
    update_users(function (array $all) use ($email, $username, $password, $role) {
        $all[] = [
            'id' => bin2hex(random_bytes(8)),
            'email' => $email,
            'username' => $username,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'created' => date('Y-m-d'),
        ];
        return $all;
    });
}

function start_session(): void
{
    // Alamat lama berakhiran .php dialihkan ke alamat bersih
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('#^/(index|main|admin)\.php$#', $path, $m)) {
        header('Location: ' . ($m[1] === 'index' ? '/' : '/' . $m[1]));
        exit;
    }
    $https = ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTPS']);
    ini_set('session.gc_maxlifetime', '86400');
    ini_set('session.gc_probability', '1');
    ini_set('session.use_strict_mode', '1');
    session_save_path(DATA . '/sessions');
    session_name('tfsid');
    session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_start();
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}

function current_user(): ?array
{
    foreach (users() as $u) {
        // Sesi gugur otomatis jika password diganti atau akun dihapus
        if ($u['id'] === ($_SESSION['uid'] ?? null) && hash_equals(md5($u['password']), $_SESSION['pw'] ?? '')) return $u;
    }
    return null;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) { header('Location: /'); exit; }
    return $u;
}

function csrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function check_csrf(): bool
{
    $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '';
    return is_string($t) && hash_equals(csrf(), $t);
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function user_dir(array $u): string
{
    $d = STORE . '/' . $u['id'];
    if (!is_dir($d)) mkdir($d, 0700, true);
    return $d;
}

function valid_name(string $n): bool
{
    return $n !== '' && strlen($n) <= 200 && $n !== '.' && $n !== '..'
        && !preg_match('#[\\\\/:*?"<>|\x00-\x1f]#', $n) && !preg_match('/[. ]$/', $n)
        && !preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i', $n);
}

/** Path relatif dari user menjadi path asli; menolak traversal dan symlink. */
function resolve(array $u, string $rel): ?string
{
    $path = user_dir($u);
    foreach (explode('/', trim($rel, '/')) as $seg) {
        if ($seg === '') continue;
        if (!valid_name($seg)) return null;
        $path .= '/' . $seg;
        if (is_link($path)) return null;
    }
    return $path;
}

function walk(string $dir, string $prefix = ''): Generator
{
    foreach (scandir($dir) ?: [] as $n) {
        if ($n === '.' || $n === '..') continue;
        $p = "$dir/$n";
        if (is_link($p)) continue;
        $isDir = is_dir($p);
        yield [
            'name' => $n,
            'path' => $prefix . $n,
            'dir' => $isDir,
            'size' => $isDir ? 0 : (int) filesize($p),
            'time' => (int) filemtime($p),
        ];
        if ($isDir) yield from walk($p, $prefix . $n . '/');
    }
}

/** Total kapasitas = yang sudah dipakai semua akun + sisa disk (atau kuota TF_QUOTA_GB). */
function storage_stats(array $u): array
{
    $all = 0;
    $mine = 0;
    foreach (walk(STORE) as $f) {
        $all += $f['size'];
        // Isi Sampah masih memakai ruang, jadi ikut dihitung
        if (str_starts_with($f['path'], $u['id'] . '/') || str_starts_with($f['path'], '.trash/' . $u['id'] . '/')) $mine += $f['size'];
    }
    $free = (float) (@disk_free_space(STORE) ?: 0);
    $quota = (float) getenv('TF_QUOTA_GB') * 1073741824;
    if ($quota > 0) $free = max(0, min($free, $quota - $all));
    return ['used' => $all, 'mine' => $mine, 'free' => $free, 'total' => $all + $free];
}

function remove_tree(string $p): void
{
    if (is_dir($p) && !is_link($p)) {
        foreach (array_diff(scandir($p) ?: [], ['.', '..']) as $n) remove_tree("$p/$n");
        rmdir($p);
    } elseif (file_exists($p) || is_link($p)) {
        unlink($p);
    }
}

function tree_size(string $p): int
{
    if (!is_dir($p)) return (int) @filesize($p);
    $s = 0;
    foreach (walk($p) as $f) $s += $f['size'];
    return $s;
}

/** Kirim file dengan dukungan Range. Hanya tipe aman yang boleh tampil di browser; HTML dan SVG selalu diunduh. */
function send_file(string $target, bool $wantInline): never
{
    $inline = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav',
        'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8'];
    $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
    $show = $wantInline && isset($inline[$ext]);
    $size = filesize($target);
    $start = 0;
    $end = $size - 1;
    header('Content-Type: ' . ($show ? $inline[$ext] : 'application/octet-stream'));
    header('Content-Disposition: ' . ($show ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode(basename($target)));
    header('Accept-Ranges: bytes');
    // Range request supaya video bisa digeser dan unduhan bisa dilanjutkan
    if ($size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $m) && ($m[1] . $m[2]) !== '') {
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            if ($m[2] !== '') $end = min($end, (int) $m[2]);
        }
        if ($start > $end) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $left = $end - $start + 1;
    header('Content-Length: ' . $left);
    set_time_limit(0);
    while (ob_get_level()) ob_end_clean();
    $h = fopen($target, 'rb');
    fseek($h, $start);
    while ($left > 0 && !feof($h) && !connection_aborted()) {
        $buf = fread($h, min(262144, $left));
        $left -= strlen($buf);
        echo $buf;
        flush();
    }
    exit;
}

/* ---------- Sampah (recycle bin, TRASH_DAYS hari) ---------- */

function trash_dir(array $u): string
{
    $d = STORE . '/.trash/' . $u['id'];
    if (!is_dir($d)) mkdir($d, 0700, true);
    return $d;
}

/** Pindahkan file/folder ke Sampah. $rel = path relatif dari user. */
function trash_put(array $u, string $target, string $rel): void
{
    $id = bin2hex(random_bytes(8));
    $box = trash_dir($u) . '/' . $id;
    mkdir($box, 0700);
    $from = dirname(trim($rel, '/'));
    file_put_contents($box . '/meta.json', json_encode([
        'name' => basename($target),
        'from' => $from === '.' ? '' : $from,
        'dir' => is_dir($target),
        'size' => tree_size($target),
        'time' => time(),
    ]));
    if (!rename($target, $box . '/data')) {
        remove_tree($box);
        throw new RuntimeException('Gagal memindahkan ke Sampah.');
    }
}

/** Daftar isi Sampah. Item yang lewat TRASH_DAYS hari dihapus permanen di sini. */
function trash_items(array $u): array
{
    $base = trash_dir($u);
    $now = time();
    $items = [];
    foreach (scandir($base) ?: [] as $id) {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) continue;
        $m = json_decode((string) @file_get_contents("$base/$id/meta.json"), true);
        if (!is_array($m) || !isset($m['name'], $m['time'])) continue;
        $expire = (int) $m['time'] + TRASH_DAYS * 86400;
        if ($expire <= $now) { remove_tree("$base/$id"); continue; }
        $items[] = [
            'id' => $id,
            'name' => (string) $m['name'],
            'from' => (string) ($m['from'] ?? ''),
            'dir' => !empty($m['dir']),
            'size' => (int) ($m['size'] ?? 0),
            'time' => (int) $m['time'],
            'left' => (int) ceil(($expire - $now) / 86400),
        ];
    }
    return $items;
}

/** Pembersihan otomatis, dibatasi paling sering sekali per jam. */
function trash_purge(array $u): void
{
    $mark = trash_dir($u) . '/.purged';
    if (is_file($mark) && filemtime($mark) > time() - 3600) return;
    trash_items($u);
    @touch($mark);
}

/* ---------- Tautan berbagi ---------- */

function shares(): array
{
    $f = DATA . '/shares.json';
    return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
}

function update_shares(callable $fn): void
{
    $lock = fopen(DATA . '/shares.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $tmp = DATA . '/shares.json.tmp';
        file_put_contents($tmp, json_encode($fn(shares()), JSON_PRETTY_PRINT));
        @chmod($tmp, 0600);
        rename($tmp, DATA . '/shares.json');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Ikuti perubahan path (ganti nama), atau cabut tautan jika $new null (dihapus). */
function shares_move(string $uid, string $old, ?string $new): void
{
    $old = trim($old, '/');
    $hit = fn($s) => $s['uid'] === $uid && ($s['path'] === $old || str_starts_with($s['path'], $old . '/'));
    if ($old === '' || !array_filter(shares(), $hit)) return;
    update_shares(function (array $all) use ($hit, $old, $new) {
        foreach ($all as $t => $s) {
            if (!$hit($s)) continue;
            if ($new === null) unset($all[$t]);
            else $all[$t]['path'] = $new . substr($s['path'], strlen($old));
        }
        return $all;
    });
}

/** Cari file dari token berbagi; null jika tautan tidak ada atau file sudah hilang. */
function shared_file(string $token): ?array
{
    $s = shares()[$token] ?? null;
    if (!$s || !preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    foreach (users() as $u) {
        if ($u['id'] !== $s['uid']) continue;
        $t = resolve($u, $s['path']);
        return $t && is_file($t) ? ['user' => $u, 'path' => $s['path'], 'target' => $t] : null;
    }
    return null;
}

function fmt_size(int $b): string
{
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = $b > 0 ? min(4, (int) floor(log($b, 1024))) : 0;
    return number_format($b / 1024 ** $i, $i ? 2 : 0) . ' ' . $u[$i];
}
