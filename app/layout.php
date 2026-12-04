<?php
function icon(string $name): string
{
    static $p = [
        'logo' => '<path d="M7 18a5 5 0 0 1-.6-9.96A6 6 0 0 1 18 9.5 4.25 4.25 0 0 1 17.5 18z"/>',
        'drive' => '<path d="M3 12h18M5 5h14l2 7v7H3v-7zM7 15.5h.01"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="1.5"/><path d="m4 18 5-5 4 4 3-3 4 4"/>',
        'video' => '<rect x="3" y="6" width="13" height="12" rx="2"/><path d="m16 10 5-3v10l-5-3z"/>',
        'audio' => '<path d="M9 18V5l11-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="17" cy="16" r="3"/>',
        'doc' => '<path d="M6 3h8l5 5v13H6zM14 3v5h5M9 13h6M9 17h6"/>',
        'users' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M16 4a4 4 0 0 1 0 8M18 14a7 7 0 0 1 4 7"/>',
        'logout' => '<path d="M10 4H5v16h5M15 8l4 4-4 4M19 12H9"/>',
        'upload' => '<path d="M12 16V4M7 9l5-5 5 5M4 20h16"/>',
        'folder' => '<path d="M3 6h6l2 2h10v11H3z"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'grid' => '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z"/>',
        'trash' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">' . ($p[$name] ?? '') . '</svg>';
}

function page_head(string $title, string $class = ''): void
{
    $v = filemtime(ROOT . '/public/assets/style.css');
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">'
        . '<meta name="theme-color" content="#1a66ff"><title>' . e($title) . ' - Trustfame Cloud Storage</title>'
        . '<link rel="stylesheet" href="/assets/style.css?v=' . $v . '"><script src="/assets/nozoom.js" defer></script>'
        . '</head><body class="' . e($class) . '">';
}

function sidebar(array $user, string $active): void
{
    echo '<aside id="side"><div class="brand">' . icon('logo') . '<span>Trustfame<small>Cloud Storage</small></span></div><nav>';
    $items = ['all' => ['drive', 'File Saya'], 'image' => ['image', 'Foto'], 'video' => ['video', 'Video'], 'audio' => ['audio', 'Musik'], 'doc' => ['doc', 'Dokumen'], 'trash' => ['trash', 'Sampah']];
    foreach ($items as $k => [$i, $label]) {
        echo '<a href="main#' . $k . '" data-cat="' . $k . '"' . ($active === $k ? ' class="active"' : '') . '>' . icon($i) . $label . '</a>';
    }
    if ($user['role'] === 'admin') {
        echo '<a href="admin"' . ($active === 'admin' ? ' class="active"' : '') . '>' . icon('users') . 'Anggota</a>';
    }
    echo '</nav><div class="meter"><b>Penyimpanan</b><div class="bar"><i id="bar"></i></div><p id="used">Menghitung...</p><p id="free"></p></div>'
        . '<div class="me"><span class="avatar">' . e(strtoupper($user['username'][0])) . '</span><span>' . e($user['username']) . '</span>'
        . '<form method="post" action="/"><input type="hidden" name="csrf" value="' . e(csrf()) . '">'
        . '<button name="logout" value="1" class="ghost" title="Keluar">' . icon('logout') . '</button></form></div></aside>';
}
