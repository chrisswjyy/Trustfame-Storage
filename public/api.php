<?php
require __DIR__ . '/../app/bootstrap.php';
start_session();

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function fail(string $msg, int $code = 400): never { out(['error' => $msg], $code); }

$user = current_user() ?? fail('Silakan login ulang.', 401);
$action = (string) ($_GET['action'] ?? '');
$path = (string) ($_GET['path'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post && !check_csrf()) fail('Token tidak valid, muat ulang halaman.', 403);
session_write_close(); // jangan kunci sesi selama transfer file

$target = resolve($user, $path) ?? fail('Path tidak valid.');
$root = user_dir($user);

if ($action === 'list') {
    if (!is_dir($target)) fail('Folder tidak ditemukan.', 404);
    $items = [];
    // Pencarian dan kategori menelusuri semua folder
    if (!empty($_GET['all'])) {
        foreach (walk($root) as $f) $items[] = $f;
    } else {
        $prefix = trim($path, '/') === '' ? '' : trim($path, '/') . '/';
        foreach (scandir($target) as $n) {
            $p = "$target/$n";
            if ($n === '.' || $n === '..' || is_link($p)) continue;
            $items[] = ['name' => $n, 'path' => $prefix . $n, 'dir' => is_dir($p), 'size' => is_dir($p) ? 0 : filesize($p), 'time' => filemtime($p)];
        }
    }
    trash_purge($user);
    $links = [];
    foreach (shares() as $t => $sh) if ($sh['uid'] === $user['id']) $links[$sh['path']] = $t;
    foreach ($items as &$it) if (!$it['dir'] && isset($links[$it['path']])) $it['shared'] = $links[$it['path']];
    unset($it);
    out(['items' => $items, 'stats' => storage_stats($user)]);
}

if ($action === 'trash') {
    $items = trash_items($user);
    usort($items, fn($x, $y) => $y['time'] <=> $x['time']);
    out(['items' => $items, 'stats' => storage_stats($user)]);
}

if ($action === 'download') {
    if (!is_file($target)) fail('File tidak ditemukan.', 404);
    send_file($target, !empty($_GET['inline']));
}

if (!$post) fail('Aksi tidak dikenal.', 404);

if ($action === 'mkdir') {
    $name = trim((string) ($_POST['name'] ?? ''));
    if (!valid_name($name) || !is_dir($target)) fail('Nama folder tidak valid.');
    if (file_exists("$target/$name")) fail('Nama sudah dipakai.');
    mkdir("$target/$name", 0700);
    out(['ok' => true]);
}

if ($action === 'rename') {
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($target === $root || !file_exists($target) || !valid_name($name)) fail('Nama tidak valid.');
    $new = dirname($target) . '/' . $name;
    if (file_exists($new) && strcasecmp($name, basename($target)) !== 0) fail('Nama sudah dipakai.');
    rename($target, $new);
    $old = trim($path, '/');
    $parent = dirname($old);
    shares_move($user['id'], $old, ($parent === '.' ? '' : $parent . '/') . $name);
    out(['ok' => true]);
}

if ($action === 'delete') {
    // Masuk Sampah dulu; dihapus permanen otomatis setelah TRASH_DAYS hari
    if ($target === $root || !file_exists($target)) fail('File tidak ditemukan.');
    try { trash_put($user, $target, $path); } catch (Throwable $e) { fail($e->getMessage(), 500); }
    shares_move($user['id'], $path, null);
    out(['ok' => true]);
}

if ($action === 'restore' || $action === 'purge') {
    $id = (string) ($_GET['id'] ?? '');
    $box = trash_dir($user) . '/' . $id;
    $m = preg_match('/^[a-f0-9]{16}$/', $id) ? json_decode((string) @file_get_contents("$box/meta.json"), true) : null;
    if (!is_array($m) || !isset($m['name'])) fail('Item tidak ditemukan di Sampah.', 404);
    if ($action === 'purge') { remove_tree($box); out(['ok' => true]); }
    // Kembali ke folder asal; jika folder asal sudah tidak ada, ke folder utama
    $parent = resolve($user, (string) ($m['from'] ?? ''));
    if (!$parent || !is_dir($parent)) $parent = $root;
    $name = (string) $m['name'];
    $info = pathinfo($name);
    $dest = "$parent/$name";
    for ($i = 1; file_exists($dest); $i++) {
        $dest = !empty($m['dir']) || !isset($info['extension'])
            ? "$parent/$name ($i)"
            : "$parent/{$info['filename']} ($i)." . $info['extension'];
    }
    if (!rename("$box/data", $dest)) fail('Gagal memulihkan.', 500);
    remove_tree($box);
    out(['ok' => true]);
}

if ($action === 'emptytrash') {
    foreach (trash_items($user) as $it) remove_tree(trash_dir($user) . '/' . $it['id']);
    out(['ok' => true]);
}

if ($action === 'share') {
    if (!is_file($target)) fail('File tidak ditemukan.', 404);
    $rel = trim($path, '/');
    $token = '';
    update_shares(function (array $all) use (&$token, $user, $rel) {
        foreach ($all as $t => $s) {
            if ($s['uid'] === $user['id'] && $s['path'] === $rel) { $token = $t; return $all; }
        }
        $token = bin2hex(random_bytes(16));
        $all[$token] = ['uid' => $user['id'], 'path' => $rel, 'created' => time()];
        return $all;
    });
    out(['token' => $token]);
}

if ($action === 'unshare') {
    $rel = trim($path, '/');
    update_shares(fn(array $all) => array_filter($all, fn($s) => !($s['uid'] === $user['id'] && $s['path'] === $rel)));
    out(['ok' => true]);
}

if ($action === 'upload') {
    // Upload per potongan: aman untuk file besar dan batas 100 MB Cloudflare
    $name = (string) ($_GET['name'] ?? '');
    $id = (string) ($_GET['id'] ?? '');
    $offset = (int) ($_GET['offset'] ?? -1);
    $total = (int) ($_GET['total'] ?? -1);
    if (!valid_name($name) || !is_dir($target) || !preg_match('/^[a-f0-9]{16}$/', $id) || $offset < 0 || $total < 0) fail('Upload tidak valid.');
    foreach (glob(STORE . '/.tmp/*') ?: [] as $old) {
        if (filemtime($old) < time() - 86400) @unlink($old);
    }
    $part = STORE . '/.tmp/' . $user['id'] . '_' . $id;
    clearstatcache();
    $have = is_file($part) ? filesize($part) : 0;
    if ($offset !== $have) fail('Urutan upload tidak cocok, coba ulangi.', 409);
    if ($offset === 0 && $total > storage_stats($user)['free']) fail('Penyimpanan tidak cukup.', 507);
    $body = (string) file_get_contents('php://input');
    if (strlen($body) > CHUNK || $have + strlen($body) > $total) fail('Ukuran potongan tidak valid.');
    if (file_put_contents($part, $body, FILE_APPEND) !== strlen($body)) { @unlink($part); fail('Gagal menulis file, cek sisa disk.', 507); }
    if ($have + strlen($body) < $total) out(['ok' => true]);

    $info = pathinfo($name);
    $dest = "$target/$name";
    for ($i = 1; file_exists($dest); $i++) {
        $dest = "$target/{$info['filename']} ($i)" . (isset($info['extension']) ? '.' . $info['extension'] : '');
    }
    rename($part, $dest);
    out(['ok' => true]);
}

fail('Aksi tidak dikenal.', 404);
