# Trustfame Cloud Storage

Cloud storage open source dari **Trustfame Digital**. Pasang di VPS atau komputer sendiri dengan satu perintah.

> **Data semua ditanggung VPS/komputer masing-masing. Tidak ada sharing data.**
> File dan akun disimpan di perangkat kamu, tidak dikirim ke Trustfame Digital. Keamanan dan backup data menjadi tanggung jawab pemilik server. Akses lewat internet melewati jaringan Cloudflare (lihat bagian Quick Tunnel).

## Fitur

- Unggah foto, video, dan semua jenis file, termasuk file berukuran besar
- Folder, ganti nama, hapus, unduh, cari, dan pratinjau
- Kategori Foto, Video, Musik, Dokumen
- Tampilan grid atau daftar, nyaman di HP dan desktop
- Info penyimpanan terpakai, total, dan sisa
- Akun untuk anggota keluarga, file tiap akun terpisah
- Login dengan username atau email
- Tanpa database

## Requirement

| Kebutuhan | Minimal |
|---|---|
| RAM | 300 MB (Linux; swap dibuat otomatis jika RAM di bawah 1 GB) |
| Storage | 10 GB |
| Sistem operasi | Linux, macOS, Windows 10/11 atau Server |
| Internet | Diperlukan saat instalasi dan untuk akses dari luar |

Angka RAM 300 MB ditujukan untuk server Linux dengan pemakaian pribadi atau keluarga. macOS dan Windows butuh RAM sesuai kebutuhan sistem operasinya.

PHP 8.1+, Node.js, PM2, dan cloudflared dipasang otomatis oleh installer.

## Instalasi

### Linux (Ubuntu 22.04+, Debian 12+, Fedora, Alpine, Arch)

```bash
curl -fsSL https://raw.githubusercontent.com/chrisswjyy/Trustfame-Storage/main/install.sh | bash
```

Jika `curl` belum ada: `apt-get update && apt-get install -y curl`

### macOS

```bash
curl -fsSL https://raw.githubusercontent.com/chrisswjyy/Trustfame-Storage/main/install-macos.sh | bash
```

Jika Homebrew belum ada, installer akan memasangnya.

### Windows (PowerShell)

```powershell
irm https://raw.githubusercontent.com/chrisswjyy/Trustfame-Storage/main/install.ps1 | iex
```

## Akun admin

Installer menanyakan tiga hal. Ketik lalu Enter, atau langsung Enter untuk memakai default.

| Pertanyaan | Default |
|---|---|
| Email admin | `admin@chriss.xyz` |
| Username | `admin` |
| Password | `admin123` |

**Penting:** website langsung bisa diakses dari internet. Jangan pakai password default, atau segera ganti di halaman Anggota.

Setelah selesai akan muncul:

```
Trustfame Cloud Storage berhasil di install

Akses website kamu
local    : http://IP:PORT
internet : https://xxxx.trycloudflare.com
email    : ...
username : ...
password : ...
```

## Mengelola server (PM2)

Website dan tunnel berjalan dengan PM2, tanpa service systemd buatan sendiri.

```bash
pm2 status
pm2 logs trustfame-web
pm2 restart trustfame-web
pm2 restart trustfame-tunnel
pm2 stop trustfame-web trustfame-tunnel
```

Setelah reboot: Linux dan macOS memakai crontab `@reboot` untuk menjalankan `pm2 resurrect`. Windows menjalankannya saat user login (folder Startup).

## Quick Tunnel

- URL `trycloudflare.com` **berubah** setiap tunnel direstart. Lihat URL terbaru:

  ```bash
  node ~/trustfame-storage/bin/tunnel-url.js
  ```

  Windows: `node $env:USERPROFILE\trustfame-storage\bin\tunnel-url.js`
- Quick Tunnel dibuat Cloudflare untuk uji coba, tanpa jaminan uptime. Untuk pemakaian serius, gunakan domain sendiri dengan named tunnel.
- Jika URL tidak muncul dan kamu punya `~/.cloudflared/config.yaml`, ganti nama file itu sementara.

## Lokasi data dan backup

Semua ada di folder `trustfame-storage` di home user:

- `storage/` berisi file
- `data/` berisi akun (password di-hash) dan konfigurasi

Backup kedua folder tersebut. Menjalankan installer lagi akan memperbarui aplikasi tanpa menghapus data.

## Uninstall

```bash
pm2 delete trustfame-web trustfame-tunnel && pm2 save
crontab -l | grep -v '# trustfame$' | crontab -
```

Windows: jalankan `pm2 delete trustfame-web trustfame-tunnel`, `pm2 save`, lalu hapus `trustfame-pm2.cmd` di folder `shell:startup`.

Setelah itu hapus folder `trustfame-storage` (**semua file ikut terhapus**).

## Catatan

- Server memakai web server bawaan PHP agar ringan. Cocok untuk pribadi dan keluarga, bukan untuk layanan publik berskala besar. Di Windows server ini melayani satu request dalam satu waktu.
- Akses lokal memakai HTTP biasa, gunakan hanya di jaringan tepercaya. Di VPS, pertimbangkan menutup port dari publik lewat firewall dan akses lewat URL tunnel.
- Zoom dimatikan di halaman web. Sebagian browser tetap mengizinkan zoom dari menu pengaturannya.

## Lisensi

MIT, Trustfame Digital.
