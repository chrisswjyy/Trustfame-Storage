// Dipakai PM2 di Linux, macOS, dan Windows. Nilai dibaca dari data/server.json buatan installer.
const path = require('path');
const fs = require('fs');
const root = __dirname;
const cfg = JSON.parse(fs.readFileSync(path.join(root, 'data', 'server.json'), 'utf8').replace(/^﻿/, ''));
const log = n => path.join(root, 'data', n);

module.exports = {
  apps: [
    {
      name: 'trustfame-web',
      script: cfg.php,
      args: ['-d', 'post_max_size=16M', '-d', 'memory_limit=128M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'expose_php=0',
        '-S', `0.0.0.0:${cfg.port}`, '-t', path.join(root, 'public')],
      interpreter: 'none',
      cwd: root,
      env: { PHP_CLI_SERVER_WORKERS: '4' },
      out_file: log('web.log'),
      error_file: log('web.log'),
      autorestart: true,
      windowsHide: true,
    },
    {
      name: 'trustfame-tunnel',
      script: cfg.cloudflared,
      args: ['tunnel', '--no-autoupdate', '--url', `http://127.0.0.1:${cfg.port}`],
      interpreter: 'none',
      cwd: root,
      out_file: log('tunnel.log'),
      error_file: log('tunnel.log'),
      autorestart: true,
      restart_delay: 10000,
      windowsHide: true,
    },
  ],
};
