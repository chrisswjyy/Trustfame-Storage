# Trustfame Cloud Storage - installer Windows 10/11 dan Windows Server
# irm https://raw.githubusercontent.com/chrisswjyy/Trustfame-Storage/main/install.ps1 | iex
& {
  $ErrorActionPreference = 'Stop'
  $ProgressPreference = 'SilentlyContinue'
  [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

  $Repo = 'https://github.com/chrisswjyy/Trustfame-Storage'
  $Dir = if ($env:TF_DIR) { $env:TF_DIR } else { Join-Path $env:USERPROFILE 'trustfame-storage' }
  $Tools = Join-Path $Dir 'tools'
  $Tmp = Join-Path $env:TEMP ('tf-' + [guid]::NewGuid())
  New-Item -ItemType Directory -Force -Path $Tmp, $Tools, "$Dir\data", "$Dir\storage" | Out-Null

  function Say($m) { Write-Host "`n==> $m" -ForegroundColor Blue }
  function Ask($label, $default) {
    $a = Read-Host "$label [$default]"
    if ([string]::IsNullOrWhiteSpace($a)) { $default } else { $a.Trim() }
  }
  function Check($what) { if ($LASTEXITCODE -ne 0) { throw "$what gagal (kode $LASTEXITCODE)." } }
  function Refresh-Path {
    $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' +
      [Environment]::GetEnvironmentVariable('Path', 'User') + ";$env:APPDATA\npm"
  }

  Write-Host 'Trustfame Cloud Storage - Installer'
  $Email = ''; $User = ''; $Pass = ''
  if (Test-Path "$Dir\data\users.json") {
    Write-Host 'Instalasi lama ditemukan. Akun dan file kamu dipertahankan.'
  } else {
    Write-Host 'Tekan Enter untuk memakai nilai default.'
    do { $Email = Ask 'Masukkan email admin' 'admin@chriss.xyz' } until ($Email -match '^[^@\s]+@[^@\s]+\.[^@\s]+$')
    do { $User = Ask 'Masukkan username' 'admin' } until ($User -match '^[A-Za-z0-9_.-]{3,32}$')
    do { $Pass = Ask 'Masukkan password (min. 6)' 'admin123' } until ($Pass.Length -ge 6)
  }

  Say 'Memasang PHP'
  $php = "$Tools\php\php.exe"
  if (-not (Test-Path $php)) {
    $vc = "$Tmp\vc_redist.exe"
    Invoke-WebRequest 'https://aka.ms/vs/17/release/vc_redist.x64.exe' -OutFile $vc -UseBasicParsing
    Start-Process $vc -ArgumentList '/install', '/quiet', '/norestart' -Wait -Verb RunAs
    $base = 'https://windows.php.net/downloads/releases'
    $rel = Invoke-RestMethod "$base/releases.json"
    $ver = $rel.PSObject.Properties.Name | Sort-Object { [version]$_ } -Descending | Select-Object -First 1
    $build = $rel.$ver.PSObject.Properties | Where-Object { $_.Name -match '^nts-.*x64$' } | Select-Object -First 1
    if (-not $build) { throw 'Paket PHP tidak ditemukan.' }
    Invoke-WebRequest "$base/$($build.Value.zip.path)" -OutFile "$Tmp\php.zip" -UseBasicParsing
    Expand-Archive "$Tmp\php.zip" -DestinationPath "$Tools\php" -Force
  }
  & $php -v; Check 'PHP'

  Say 'Memasang Node.js dan PM2'
  Refresh-Path
  if (-not (Get-Command node -ErrorAction SilentlyContinue)) {
    if (Get-Command winget -ErrorAction SilentlyContinue) {
      winget install --id OpenJS.NodeJS.LTS -e --silent --accept-source-agreements --accept-package-agreements
    } else {
      $base = 'https://nodejs.org/dist/latest-v22.x'
      $msi = ((Invoke-RestMethod "$base/SHASUMS256.txt") -split "`n" | Where-Object { $_ -match 'x64\.msi' } | Select-Object -First 1) -split '\s+' | Select-Object -Last 1
      Invoke-WebRequest "$base/$msi" -OutFile "$Tmp\node.msi" -UseBasicParsing
      Start-Process msiexec -ArgumentList '/i', "`"$Tmp\node.msi`"", '/qn' -Wait -Verb RunAs
    }
    Refresh-Path
  }
  if (-not (Get-Command node -ErrorAction SilentlyContinue)) { throw 'Node.js belum terbaca. Buka PowerShell baru lalu jalankan lagi.' }
  if (-not (Get-Command pm2.cmd -ErrorAction SilentlyContinue)) { npm.cmd install -g pm2; Check 'Instalasi PM2'; Refresh-Path }

  Say 'Memasang cloudflared'
  $cf = "$Tools\cloudflared.exe"
  if (-not (Test-Path $cf)) {
    Invoke-WebRequest 'https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-windows-amd64.exe' -OutFile $cf -UseBasicParsing
  }

  Say "Memasang aplikasi ke $Dir"
  if ($env:TF_SOURCE) { $src = $env:TF_SOURCE } else {
    Invoke-WebRequest "$Repo/archive/refs/heads/main.zip" -OutFile "$Tmp\app.zip" -UseBasicParsing
    Expand-Archive "$Tmp\app.zip" -DestinationPath "$Tmp\src" -Force
    $src = (Get-ChildItem "$Tmp\src" -Directory | Select-Object -First 1).FullName
  }
  foreach ($i in 'app', 'public', 'bin', 'ecosystem.config.js') { Copy-Item "$src\$i" $Dir -Recurse -Force }
  $env:TF_EMAIL = $Email; $env:TF_USER = $User; $env:TF_PASS = $Pass
  & $php "$Dir\bin\setup.php"; Check 'Pembuatan akun'
  Remove-Item Env:TF_EMAIL, Env:TF_USER, Env:TF_PASS -ErrorAction SilentlyContinue

  Say 'Menjalankan website dan tunnel dengan PM2'
  $ErrorActionPreference = 'Continue'
  pm2.cmd delete trustfame-web trustfame-tunnel 2>&1 | Out-Null
  $port = if ($env:TF_PORT) { [int]$env:TF_PORT } else { 8080 }
  while (Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue) { $port++ }
  $json = @{ php = $php; cloudflared = $cf; port = $port } | ConvertTo-Json
  [IO.File]::WriteAllText("$Dir\data\server.json", $json)
  Remove-Item "$Dir\data\tunnel.log", "$Dir\data\tunnel-url.txt" -ErrorAction SilentlyContinue
  pm2.cmd start "$Dir\ecosystem.config.js"; Check 'PM2 start'

  $ok = $false
  foreach ($n in 1..20) {
    try { Invoke-WebRequest "http://127.0.0.1:$port/index.php" -UseBasicParsing | Out-Null; $ok = $true; break } catch { Start-Sleep 1 }
  }
  if (-not $ok) { throw 'Website tidak merespons. Cek: pm2 logs trustfame-web' }

  Write-Host 'Menunggu URL Cloudflare...'
  $url = $null
  foreach ($n in 1..60) { $url = node "$Dir\bin\tunnel-url.js"; if ($url) { break }; Start-Sleep 1 }
  pm2.cmd save

  # Hidupkan lagi proses PM2 saat user login ke Windows
  $startup = [Environment]::GetFolderPath('Startup')
  Set-Content "$startup\trustfame-pm2.cmd" "@echo off`r`ncall `"$((Get-Command pm2.cmd).Source)`" resurrect" -Encoding Default

  # Izin firewall untuk akses LAN (hanya jika PowerShell dijalankan sebagai Administrator)
  New-NetFirewallRule -DisplayName "Trustfame Storage $port" -Direction Inbound -Protocol TCP -LocalPort $port -Action Allow -Profile Private -ErrorAction SilentlyContinue | Out-Null

  $ip = (Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway } | Select-Object -First 1).IPv4Address.IPAddress
  if (-not $ip) { $ip = '127.0.0.1' }
  if (-not $url) { $url = "belum tersedia, jalankan: node $Dir\bin\tunnel-url.js" }

  Write-Host "`n============================================"
  Write-Host 'Trustfame Cloud Storage berhasil di install'
  Write-Host "============================================`n"
  Write-Host 'Akses website kamu'
  Write-Host "local    : http://${ip}:$port"
  Write-Host "internet : $url"
  if ($Email) {
    Write-Host "email    : $Email"
    Write-Host "username : $User"
    Write-Host "password : $Pass"
  } else { Write-Host 'akun     : sama seperti instalasi sebelumnya' }
  Write-Host "`nCek status: pm2 status"
  Remove-Item $Tmp -Recurse -Force -ErrorAction SilentlyContinue
}
