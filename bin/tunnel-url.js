// Tampilkan URL quick tunnel terbaru dan simpan ke data/tunnel-url.txt
const fs = require('fs');
const path = require('path');
const data = path.join(__dirname, '..', 'data');
let log = '';
try { log = fs.readFileSync(path.join(data, 'tunnel.log'), 'utf8'); } catch (e) {}
const found = log.match(/https:\/\/(?!api\.)[a-z0-9-]+\.trycloudflare\.com/g);
if (!found) process.exit(1);
const url = found[found.length - 1];
fs.writeFileSync(path.join(data, 'tunnel-url.txt'), url + '\n');
console.log(url);
