#!/usr/bin/env bash
# Trustfame Cloud Storage - installer Linux
# curl -fsSL https://raw.githubusercontent.com/chrisswjyy/Trustfame-Storage/main/install.sh | bash
set -euo pipefail

main() {
  REPO="https://github.com/chrisswjyy/Trustfame-Storage"
  DIR="${TF_DIR:-$HOME/trustfame-storage}"
  TMP="$(mktemp -d)"
  trap 'rm -rf "$TMP"' EXIT

  say()  { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
  die()  { printf '\n\033[1;31mGagal: %s\033[0m\n' "$*" >&2; exit 1; }
  has()  { command -v "$1" >/dev/null 2>&1; }

  [ "$(uname -s)" = Linux ] || die "Script ini untuk Linux. macOS pakai install-macos.sh, Windows pakai install.ps1."
  SUDO=""
  if [ "$(id -u)" -ne 0 ]; then has sudo || die "Jalankan sebagai root atau pasang sudo."; SUDO="sudo"; fi

  # ---------- pertanyaan ----------
  # Baca dari /dev/tty karena stdin dipakai oleh "curl | bash"
  ask() {
    local answer=""
    if { : </dev/tty; } 2>/dev/null; then
      printf '%s [%s]: ' "$1" "$2" >/dev/tty
      IFS= read -r answer </dev/tty || true
    fi
    printf '%s' "${answer:-$2}"
  }

  echo "Trustfame Cloud Storage - Installer"
  EMAIL="" USERNAME="" PASSWORD=""
  if [ -f "$DIR/data/users.json" ]; then
    echo "Instalasi lama ditemukan. Akun dan file kamu dipertahankan."
  else
    echo "Tekan Enter untuk memakai nilai default."
    while :; do EMAIL="$(ask 'Masukkan email admin' 'admin@chriss.xyz')"; [[ "$EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] && break; echo "Format email salah."; done
    while :; do USERNAME="$(ask 'Masukkan username' 'admin')"; [[ "$USERNAME" =~ ^[A-Za-z0-9_.-]{3,32}$ ]] && break; echo "Username 3-32 karakter tanpa spasi."; done
    while :; do PASSWORD="$(ask 'Masukkan password' 'admin123')"; [ "${#PASSWORD}" -ge 6 ] && break; echo "Password minimal 6 karakter."; done
  fi

  # ---------- paket ----------
  say "Menyiapkan sistem"
  # VPS RAM kecil: tambah swap supaya instalasi tidak kehabisan memori
  mem=$(awk '/MemTotal/{print int($2/1024)}' /proc/meminfo)
  swp=$(awk '/SwapTotal/{print int($2/1024)}' /proc/meminfo)
  if [ "$mem" -lt 1000 ] && [ "$swp" -lt 100 ] && [ ! -e /swapfile ]; then
    if $SUDO dd if=/dev/zero of=/swapfile bs=1M count=1024 status=none && $SUDO chmod 600 /swapfile \
       && $SUDO mkswap /swapfile >/dev/null && $SUDO swapon /swapfile 2>/dev/null; then
      echo '/swapfile none swap sw 0 0' | $SUDO tee -a /etc/fstab >/dev/null
    else
      $SUDO rm -f /swapfile; echo "Swap tidak bisa dibuat, lanjut tanpa swap."
    fi
  fi

  if has apt-get; then
    $SUDO apt-get update -y
    $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends php-cli curl ca-certificates tar xz-utils cron
  elif has dnf; then $SUDO dnf install -y php-cli php-json curl ca-certificates tar xz cronie
  elif has yum; then $SUDO yum install -y php-cli php-json curl ca-certificates tar xz cronie
  elif has apk; then
    $SUDO apk add --no-cache php83 php83-session php83-ctype curl ca-certificates tar xz nodejs npm \
      || $SUDO apk add --no-cache php php-session php-ctype curl ca-certificates tar xz nodejs npm
    has php || $SUDO ln -sf "$(command -v php83)" /usr/local/bin/php
  elif has pacman; then $SUDO pacman -Sy --noconfirm --needed php curl ca-certificates tar xz nodejs npm cronie
  else die "Distro tidak didukung (butuh apt, dnf, yum, apk, atau pacman)."; fi

  has php || die "PHP gagal dipasang."
  php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || die "Butuh PHP 8.1 ke atas. Pakai Ubuntu 22.04+, Debian 12+, atau distro yang lebih baru."

  case "$(uname -m)" in
    x86_64|amd64) NARCH=x64; CARCH=amd64 ;;
    aarch64|arm64) NARCH=arm64; CARCH=arm64 ;;
    armv7l) NARCH=armv7l; CARCH=arm ;;
    *) die "Arsitektur $(uname -m) tidak didukung." ;;
  esac

  say "Memasang Node.js dan PM2"
  if ! has node || ! has npm || [ "$(node -p 'process.versions.node.split(".")[0]')" -lt 18 ]; then
    BASE="https://nodejs.org/dist/latest-v22.x"
    FILE="$(curl -fsSL "$BASE/SHASUMS256.txt" | awk -v a="linux-$NARCH.tar.xz" 'index($2,a){print $2; exit}')"
    [ -n "$FILE" ] || die "Node.js untuk arsitektur ini tidak ditemukan."
    curl -fSL "$BASE/$FILE" -o "$TMP/$FILE"
    (cd "$TMP" && curl -fsSL "$BASE/SHASUMS256.txt" | grep " $FILE\$" | sha256sum -c -) || die "Checksum Node.js tidak cocok."
    $SUDO tar -xJf "$TMP/$FILE" -C /usr/local --strip-components=1 --no-same-owner
    hash -r
  fi
  has pm2 || $SUDO "$(command -v npm)" install -g pm2
  hash -r
  has pm2 || die "PM2 gagal dipasang."

  say "Memasang cloudflared"
  if ! has cloudflared; then
    curl -fSL "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-$CARCH" -o "$TMP/cloudflared"
    $SUDO install -m 755 "$TMP/cloudflared" /usr/local/bin/cloudflared
  fi
  cloudflared --version

  # ---------- aplikasi ----------
  say "Memasang aplikasi ke $DIR"
  mkdir -p "$DIR/data" "$DIR/storage"
  SRC="${TF_SOURCE:-}"
  if [ -z "$SRC" ]; then
    curl -fSL "$REPO/archive/refs/heads/main.tar.gz" -o "$TMP/app.tar.gz"
    mkdir "$TMP/src"; tar -xzf "$TMP/app.tar.gz" -C "$TMP/src" --strip-components=1
    SRC="$TMP/src"
  fi
  cp -R "$SRC/app" "$SRC/public" "$SRC/bin" "$SRC/ecosystem.config.js" "$DIR/"
  chmod 700 "$DIR/data" "$DIR/storage"
  TF_EMAIL="$EMAIL" TF_USER="$USERNAME" TF_PASS="$PASSWORD" php "$DIR/bin/setup.php"

  # ---------- jalankan ----------
  say "Menjalankan website dan tunnel dengan PM2"
  pm2 delete trustfame-web trustfame-tunnel >/dev/null 2>&1 || true
  PORT="${TF_PORT:-8080}"
  while (exec 3<>"/dev/tcp/127.0.0.1/$PORT") 2>/dev/null; do PORT=$((PORT + 1)); done
  printf '{"php":"%s","cloudflared":"%s","port":%s}\n' "$(command -v php)" "$(command -v cloudflared)" "$PORT" > "$DIR/data/server.json"
  rm -f "$DIR/data/tunnel.log" "$DIR/data/tunnel-url.txt"
  pm2 start "$DIR/ecosystem.config.js"

  ok=0
  for _ in $(seq 1 20); do curl -fs -o /dev/null "http://127.0.0.1:$PORT/index.php" && { ok=1; break; }; sleep 1; done
  [ "$ok" = 1 ] || die "Website tidak merespons. Cek: pm2 logs trustfame-web"

  echo "Menunggu URL Cloudflare..."
  URL=""
  for _ in $(seq 1 60); do URL="$(node "$DIR/bin/tunnel-url.js" 2>/dev/null || true)"; [ -n "$URL" ] && break; sleep 1; done

  pm2 save
  # Hidup lagi setelah reboot lewat crontab, tanpa membuat service systemd
  if has crontab; then
    LINE="@reboot PATH=$PATH PM2_HOME=${PM2_HOME:-$HOME/.pm2} $(command -v pm2) resurrect # trustfame"
    { crontab -l 2>/dev/null | grep -v '# trustfame$' || true; echo "$LINE"; } | crontab - || echo "Crontab gagal, jalankan 'pm2 resurrect' setelah reboot."
    $SUDO sh -c 'service cron start || service crond start || rc-service crond start' >/dev/null 2>&1 || true
  fi

  IP="$(hostname -I 2>/dev/null | awk '{print $1}' || true)"
  [ -n "$IP" ] || IP="$(ip route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([^ ]*\).*/\1/p' || true)"

  printf '\n============================================\n'
  echo "Trustfame Cloud Storage berhasil di install"
  printf '============================================\n\n'
  echo "Akses website kamu"
  echo "local    : http://${IP:-127.0.0.1}:$PORT"
  echo "internet : ${URL:-belum tersedia, jalankan: node $DIR/bin/tunnel-url.js}"
  if [ -n "$EMAIL" ]; then
    echo "email    : $EMAIL"
    echo "username : $USERNAME"
    echo "password : $PASSWORD"
  else
    echo "akun     : sama seperti instalasi sebelumnya"
  fi
  printf '\nCek status: pm2 status\n'
}

# Dibungkus fungsi agar script yang terunduh setengah tidak ikut jalan
main "$@"
