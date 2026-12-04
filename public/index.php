<?php
// URL tanpa .php: /main, /admin, /api diteruskan ke file aslinya
$route = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($route, ['/main', '/admin', '/api'], true)) { require __DIR__ . $route . '.php'; exit; }
if (preg_match('#^/s/[a-f0-9]{32}(/file)?$#', $route)) { require __DIR__ . '/share.php'; exit; }
if (!in_array($route, ['/', '/index.php'], true)) { http_response_code(404); exit('Halaman tidak ditemukan.'); }
require __DIR__ . '/../app/bootstrap.php';
require ROOT . '/app/layout.php';
start_session();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf()) {
        $error = 'Sesi kedaluwarsa, silakan coba lagi.';
    } elseif (isset($_POST['logout'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: /');
        exit;
    } else {
        $id = trim((string) ($_POST['login'] ?? ''));
        $pw = (string) ($_POST['password'] ?? '');
        // Batasi 8 percobaan gagal per 10 menit per IP
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $file = DATA . '/fail_' . md5($ip) . '.json';
        $fails = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $fails = array_values(array_filter($fails ?: [], fn($t) => $t > time() - 600));
        if (count($fails) >= 8) {
            $error = 'Terlalu banyak percobaan. Tunggu 10 menit.';
        } else {
            foreach (users() as $u) {
                if ((strcasecmp($u['username'], $id) === 0 || strcasecmp($u['email'], $id) === 0) && password_verify($pw, $u['password'])) {
                    session_regenerate_id(true);
                    $_SESSION['uid'] = $u['id'];
                    $_SESSION['pw'] = md5($u['password']);
                    @unlink($file);
                    header('Location: main');
                    exit;
                }
            }
            $fails[] = time();
            file_put_contents($file, json_encode($fails), LOCK_EX);
            $error = 'Username/email atau password salah.';
        }
    }
}
if (current_user()) { header('Location: main'); exit; }
page_head('Masuk', 'login');
?>
<main class="card">
  <div class="brand"><?= icon('logo') ?><span>Trustfame<small>Cloud Storage</small></span></div>
  <h1>Masuk ke akun kamu</h1>
  <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
    <label>Username atau email<input name="login" required autofocus autocomplete="username"></label>
    <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
    <button class="primary">Masuk</button>
  </form>
  <p class="note">Semua data disimpan di VPS/komputer milik kamu sendiri.</p>
</main>
</body></html>
