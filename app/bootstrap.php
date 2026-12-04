<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
define('DATA', getenv('TF_DATA') ?: ROOT . '/data');
define('STORE', getenv('TF_STORAGE') ?: ROOT . '/storage');
const CHUNK = 5242880;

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
        if (str_starts_with($f['path'], $u['id'] . '/')) $mine += $f['size'];
    }
    $free = (float) (@disk_free_space(STORE) ?: 0);
    $quota = (float) getenv('TF_QUOTA_GB') * 1073741824;
    if ($quota > 0) $free = max(0, min($free, $quota - $all));
    return ['used' => $all, 'mine' => $mine, 'free' => $free, 'total' => $all + $free];
}
