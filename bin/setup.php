<?php
// Dipanggil installer. Kredensial lewat environment variable agar tidak terlihat di daftar proses.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../app/bootstrap.php';

if (($argv[1] ?? '') === 'check') exit(users() ? 0 : 1);

$email = getenv('TF_EMAIL') ?: 'admin@chriss.xyz';
$name = getenv('TF_USER') ?: 'admin';
$pass = getenv('TF_PASS') ?: 'admin123';

if (users()) {
    echo "Akun sudah ada, tidak diubah.\n";
    exit(0);
}
if ($err = validate_user($email, $name, $pass)) {
    fwrite(STDERR, $err . "\n");
    exit(1);
}
create_user($email, $name, $pass, 'admin');
echo "Akun admin dibuat.\n";
