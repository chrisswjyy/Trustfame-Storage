<?php
require __DIR__ . '/../app/bootstrap.php';
require ROOT . '/app/layout.php';
start_session();
$user = require_login();
page_head('File Saya', 'app');
sidebar($user, 'all');
?>
<main id="main" data-csrf="<?= e(csrf()) ?>" data-chunk="<?= CHUNK ?>">
  <header>
    <button class="ghost menu" id="menu" title="Menu"><?= icon('menu') ?></button>
    <div class="search"><?= icon('search') ?><input id="q" type="search" placeholder="Cari file atau folder"></div>
    <button class="ghost" id="view" title="Ganti tampilan"><?= icon('grid') ?></button>
  </header>
  <?php if (password_verify('admin123', $user['password'])): ?>
    <div class="alert warn">Kamu masih memakai password default. Website ini bisa diakses dari internet, segera ganti.
      <?php if ($user['role'] === 'admin'): ?><a href="admin.php">Ganti password</a><?php endif ?></div>
  <?php endif ?>
  <div class="toolbar">
    <div id="crumbs"></div>
    <button id="newfolder"><?= icon('folder') ?>Folder baru</button>
    <button class="primary" id="pick"><?= icon('upload') ?>Unggah</button>
    <input type="file" id="file" multiple hidden>
  </div>
  <div id="list" class="grid"></div>
  <div id="uploads"></div>
</main>
<dialog id="preview"><div class="phead"><b id="pname"></b><button class="ghost" id="pclose">Tutup</button></div><div id="pbody"></div></dialog>
<script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>"></script>
</body></html>
