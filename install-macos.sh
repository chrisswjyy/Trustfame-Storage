#!/usr/bin/env bash
# Trustfame Cloud Storage - installer macOS
# curl -fsSL https://raw.githubusercontent.com/chrisswjyy/Trustfame-Storage/main/install-macos.sh | bash
set -euo pipefail

main() {
  REPO="https://github.com/chrisswjyy/Trustfame-Storage"
  DIR="${TF_DIR:-$HOME/trustfame-storage}"
  TMP="$(mktemp -d)"
  trap 'rm -rf "$TMP"' EXIT

  say()  { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
  die()  { printf '\n\033[1;31mGagal: %s\033[0m\n' "$*" >&2; exit 1; }
  has()  { command -v "$1" >/dev/null 2>&1; }

  [ "$(uname -s)" = Darwin ] || die "Script ini untuk macOS. Linux pakai install.sh."
  [ "$(id -u)" -ne 0 ] || die "Jangan pakai sudo/root di macOS."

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
  say "Menyiapkan Homebrew"
  if ! has brew; then
    for b in /opt/homebrew/bin/brew /usr/local/bin/brew; do [ -x "$b" ] && eval "$("$b" shellenv)"; done
  fi
  if ! has brew; then
    { : </dev/tty; } 2>/dev/null || die "Pasang Homebrew dulu dari https://brew.sh"
    curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh -o "$TMP/brew.sh"
    /bin/bash "$TMP/brew.sh" </dev/tty
    for b in /opt/homebrew/bin/brew /usr/local/bin/brew; do [ -x "$b" ] && eval "$("$b" shellenv)"; done
  fi
  has brew || die "Homebrew gagal dipasang."

  say "Memasang PHP, Node.js, cloudflared, dan PM2"
  has php || brew install php
  has node || brew install node
  has cloudflared || brew install cloudflared
  has pm2 || npm install -g pm2
  hash -r
  has pm2 || die "PM2 gagal dipasang."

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
  fi

  IP="$(ipconfig getifaddr en0 2>/dev/null || ipconfig getifaddr en1 2>/dev/null || true)"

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
