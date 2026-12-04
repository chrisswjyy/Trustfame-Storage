<?php
// Halaman publik tautan berbagi: /s/<token> dan /s/<token>/file. Tanpa login.
require __DIR__ . '/../app/bootstrap.php';
require ROOT . '/app/layout.php';
$route = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$found = preg_match('#^/s/([a-f0-9]{32})(/file)?$#', $route, $m) ? shared_file($m[1]) : null;
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (!$found) {
    http_response_code(404);
    page_head('Tautan tidak ditemukan', 'login');
    echo '<main class="card"><div class="brand">' . icon('logo') . '<span>Trustfame<small>Cloud Storage</small></span></div>'
        . '<h1>Tautan tidak ditemukan</h1><p class="note">Tautan ini sudah dihentikan atau file-nya sudah dihapus.</p></main></body></html>';
    exit;
}
if (!empty($m[2])) send_file($found['target'], !empty($_GET['inline']));

$name = basename($found['target']);
$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
$raw = '/s/' . $m[1] . '/file';
$prev = '';
if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) $prev = '<img alt="" src="' . $raw . '?inline=1">';
elseif (in_array($ext, ['mp4', 'webm', 'mov'], true)) $prev = '<video controls src="' . $raw . '?inline=1"></video>';
elseif (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true)) $prev = '<audio controls src="' . $raw . '?inline=1"></audio>';
elseif (in_array($ext, ['pdf', 'txt'], true)) $prev = '<iframe src="' . $raw . '?inline=1"></iframe>';

page_head($name, 'login');
?>
<main class="card wide">
  <div class="brand"><?= icon('logo') ?><span>Trustfame<small>Cloud Storage</small></span></div>
  <h1><?= e($name) ?></h1>
  <p class="note" style="text-align:left"><?= e(fmt_size((int) filesize($found['target']))) ?> / dibagikan oleh <?= e($found['user']['username']) ?></p>
  <?php if ($prev): ?><div class="shareprev"><?= $prev ?></div><?php endif ?>
  <a class="primary" href="<?= e($raw) ?>">Unduh</a>
</main>
</body></html>
