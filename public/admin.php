<?php
require __DIR__ . '/../app/bootstrap.php';
require ROOT . '/app/layout.php';
start_session();
$user = require_login();
if ($user['role'] !== 'admin') { http_response_code(403); exit('Khusus admin.'); }
$error = $ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $pw = (string) ($_POST['password'] ?? '');
    $id = (string) ($_POST['id'] ?? '');
    if (!check_csrf()) {
        $error = 'Sesi kedaluwarsa, silakan coba lagi.';
    } elseif ($action === 'create') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $name = trim((string) ($_POST['username'] ?? ''));
        $error = validate_user($email, $name, $pw) ?? '';
        if (!$error) { create_user($email, $name, $pw); $ok = "Akun $name dibuat."; }
    } elseif ($action === 'password') {
        if (strlen($pw) < 6) {
            $error = 'Password minimal 6 karakter.';
        } else {
            $hash = password_hash($pw, PASSWORD_DEFAULT);
            update_users(fn($all) => array_map(fn($u) => $u['id'] === $id ? ['password' => $hash] + $u : $u, $all));
            if ($id === $user['id']) $_SESSION['pw'] = md5($hash);
            $ok = 'Password diganti.';
        }
    } elseif ($action === 'delete' && $id !== $user['id']) {
        // File tidak ikut dihapus, tetap ada di folder storage/<id>
        update_users(fn($all) => array_filter($all, fn($u) => $u['id'] !== $id));
        $ok = 'Akun dihapus. File miliknya masih tersimpan di server.';
    }
    $user = current_user() ?? $user;
}
$tunnel = is_file(DATA . '/tunnel-url.txt') ? trim((string) file_get_contents(DATA . '/tunnel-url.txt')) : '';
page_head('Anggota', 'app');
sidebar($user, 'admin');
?>
<main id="main">
  <header><button class="ghost menu" id="menu" title="Menu"><?= icon('menu') ?></button><h1>Anggota keluarga</h1></header>
  <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif ?>
  <?php if ($ok): ?><div class="alert ok"><?= e($ok) ?></div><?php endif ?>
  <?php if ($tunnel): ?><div class="alert">Alamat internet saat instalasi: <?= e($tunnel) ?></div><?php endif ?>
  <section class="panel">
    <h2>Buat akun baru</h2>
    <form method="post" class="row">
      <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="action" value="create">
      <input type="email" name="email" placeholder="Email" required>
      <input name="username" placeholder="Username" required>
      <input type="password" name="password" placeholder="Password (min. 6)" minlength="6" required autocomplete="new-password">
      <button class="primary">Buat akun</button>
    </form>
  </section>
  <section class="panel">
    <h2>Daftar akun</h2>
    <?php foreach (users() as $u): ?>
      <div class="member">
        <span class="avatar"><?= e(strtoupper($u['username'][0])) ?></span>
        <div class="info"><b><?= e($u['username']) ?></b><span><?= e($u['email']) ?> / <?= e($u['role']) ?></span></div>
        <form method="post" class="row">
          <input type="hidden" name="csrf" value="<?= e(csrf()) ?>"><input type="hidden" name="id" value="<?= e($u['id']) ?>">
          <input type="password" name="password" placeholder="Password baru" autocomplete="new-password">
          <button name="action" value="password">Ganti</button>
          <?php if ($u['id'] !== $user['id']): ?><button name="action" value="delete" class="danger" onclick="return confirm('Hapus akun ini?')">Hapus</button><?php endif ?>
        </form>
      </div>
    <?php endforeach ?>
  </section>
</main>
<script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>"></script>
</body></html>
