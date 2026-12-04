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
    out(['items' => $items, 'stats' => storage_stats($user)]);
}

if ($action === 'download') {
    if (!is_file($target)) fail('File tidak ditemukan.', 404);
    // Hanya tipe aman yang boleh tampil di browser; HTML dan SVG selalu diunduh
    $inline = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav',
        'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8'];
    $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
    $show = !empty($_GET['inline']) && isset($inline[$ext]);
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
    out(['ok' => true]);
}

if ($action === 'delete') {
    if ($target === $root || !file_exists($target)) fail('File tidak ditemukan.');
    $remove = function (string $p) use (&$remove): void {
        if (is_dir($p) && !is_link($p)) {
            foreach (array_diff(scandir($p), ['.', '..']) as $n) $remove("$p/$n");
            rmdir($p);
        } else {
            unlink($p);
        }
    };
    $remove($target);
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
