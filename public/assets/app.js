(() => {
  const $ = id => document.getElementById(id);
  const main = $('main');
  $('menu')?.addEventListener('click', e => { e.stopPropagation(); $('side').classList.toggle('show'); });
  main.addEventListener('click', () => $('side').classList.remove('show'));

  const size = b => {
    const u = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = b > 0 ? Math.min(4, Math.floor(Math.log(b) / Math.log(1024))) : 0;
    return (b / 1024 ** i).toFixed(i ? 2 : 0) + ' ' + u[i];
  };
  const showStats = s => {
    $('bar').style.width = (s.total ? Math.max(s.used ? 1 : 0, s.used / s.total * 100) : 0) + '%';
    $('used').textContent = `${size(s.used)} terpakai dari ${size(s.total)}`;
    $('free').textContent = `Sisa ${size(s.free)}`;
  };
  const api = async (action, params = {}, opts) => {
    const res = await fetch('api?' + new URLSearchParams({ action, ...params }), opts);
    if (res.status === 401) location.href = '/';
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || 'Terjadi kesalahan.');
    return data;
  };

  const list = $('list');
  if (!list) { // halaman admin hanya butuh meter penyimpanan
    api('list').then(d => showStats(d.stats)).catch(() => {});
    return;
  }

  const csrf = main.dataset.csrf;
  const chunk = Number(main.dataset.chunk);
  const send = (action, params, body) => api(action, params, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body });
  const types = {
    image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'heic', 'bmp'],
    video: ['mp4', 'webm', 'mov', 'mkv', 'avi'],
    audio: ['mp3', 'wav', 'ogg', 'm4a', 'flac'],
    doc: ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'md'],
  };
  const ext = n => n.includes('.') ? n.split('.').pop().toLowerCase() : '';
  const kind = f => f.dir ? 'folder' : Object.keys(types).find(k => types[k].includes(ext(f.name))) || 'file';
  const svg = p => `<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">${p}</svg>`;
  const icons = {
    folder: svg('<path d="M3 6h6l2 2h10v11H3z"/>'),
    image: svg('<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m4 18 5-5 4 4 3-3 4 4"/>'),
    video: svg('<rect x="3" y="6" width="13" height="12" rx="2"/><path d="m16 10 5-3v10l-5-3z"/>'),
    audio: svg('<path d="M9 18V5l11-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="17" cy="16" r="3"/>'),
    doc: svg('<path d="M6 3h8l5 5v13H6zM14 3v5h5M9 13h6M9 17h6"/>'),
    file: svg('<path d="M6 3h8l5 5v13H6zM14 3v5h5"/>'),
    down: svg('<path d="M12 4v12M7 11l5 5 5-5M4 20h16"/>'),
    edit: svg('<path d="M4 20h4L19 9l-4-4L4 16zM13 7l4 4"/>'),
    trash: svg('<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/>'),
    link: svg('<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>'),
    restore: svg('<path d="M4 12a8 8 0 1 0 3-6.2M4 4v4h4"/>'),
  };

  let dir = '', cat = 'all', items = [], seq = 0;
  const url = (f, inline) => 'api?' + new URLSearchParams({ action: 'download', path: f.path, ...(inline ? { inline: 1 } : {}) });
  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  };

  async function load() {
    const mine = ++seq;
    const all = cat !== 'all' || $('q').value.trim() !== '';
    try {
      if (cat === 'trash') {
        const t = await api('trash');
        if (mine !== seq) return;
        items = t.items;
        showStats(t.stats);
        render();
        return;
      }
      const d = await api('list', { path: all ? '' : dir, ...(all ? { all: 1 } : {}) });
      if (mine !== seq) return;
      items = d.items;
      showStats(d.stats);
      render();
    } catch (e) {
      if (dir) { dir = ''; load(); } else alert(e.message);
    }
  }

  function crumbs() {
    const box = $('crumbs');
    box.textContent = '';
    const names = { all: 'File Saya', image: 'Foto', video: 'Video', audio: 'Musik', doc: 'Dokumen', trash: 'Sampah' };
    const add = (label, to) => {
      const b = el('button', 'crumb', label);
      b.onclick = () => { dir = to; $('q').value = ''; load(); };
      box.append(b);
    };
    add(names[cat], '');
    if (cat === 'all') dir.split('/').filter(Boolean).forEach((p, i, a) => { box.append(el('span', '', '/')); add(p, a.slice(0, i + 1).join('/')); });
  }

  function render() {
    crumbs();
    if (cat === 'trash') { renderTrash(); return; }
    const q = $('q').value.trim().toLowerCase();
    const shown = items
      .filter(f => (cat === 'all' || kind(f) === cat) && (!q || f.name.toLowerCase().includes(q)))
      .sort((a, b) => b.dir - a.dir || a.name.localeCompare(b.name, 'id', { numeric: true }));
    list.textContent = '';
    if (!shown.length) {
      list.append(el('div', 'empty', q ? 'Tidak ada hasil.' : 'Belum ada file. Klik Unggah atau tarik file ke sini.'));
      return;
    }
    shown.forEach(f => {
      const { card, open, act } = build(f, true);
      open.onclick = () => {
        if (f.dir) { dir = f.path; cat = 'all'; $('q').value = ''; mark(); load(); } else preview(f);
      };
      if (!f.dir) act('down', 'Unduh', () => { location.href = url(f); });
      if (!f.dir) act('link', f.shared ? 'Tautan berbagi (aktif)' : 'Bagikan dengan tautan', () => shareFile(f), f.shared);
      act('edit', 'Ganti nama', () => {
        const name = prompt('Nama baru', f.name);
        if (name && name !== f.name) change('rename', f.path, name);
      });
      act('trash', 'Hapus', () => {
        if (confirm(`Pindahkan "${f.name}" ke Sampah? Item di Sampah dihapus permanen setelah 30 hari.`)) change('delete', f.path);
      });
      list.append(card);
    });
  }

  // Kartu file/folder; dipakai daftar biasa dan Sampah
  function build(f, withThumb, small) {
    const k = kind(f);
    const card = el('div', 'item ' + k);
    const open = el('button', 'open');
    const thumb = el('span', 'thumb');
    if (withThumb && k === 'image' && !['svg', 'heic', 'bmp'].includes(ext(f.name))) {
      const img = el('img');
      img.loading = 'lazy';
      img.alt = '';
      img.src = url(f, true);
      thumb.append(img);
    } else thumb.innerHTML = icons[k];
    const meta = el('span', 'meta');
    meta.append(el('b', '', f.name), el('small', '', small || (f.dir ? 'Folder' : size(f.size)) + ' / ' + new Date(f.time * 1000).toLocaleDateString('id-ID')));
    open.append(thumb, meta);
    open.title = f.name;
    const acts = el('span', 'acts');
    const act = (name, title, fn, on) => {
      const b = el('button', 'ghost' + (on ? ' on' : ''));
      b.innerHTML = icons[name];
      b.title = title;
      b.onclick = fn;
      acts.append(b);
    };
    card.append(open, acts);
    return { card, open, act };
  }

  function renderTrash() {
    const q = $('q').value.trim().toLowerCase();
    const shown = items.filter(f => !q || f.name.toLowerCase().includes(q));
    list.textContent = '';
    if (!shown.length) {
      list.append(el('div', 'empty', q ? 'Tidak ada hasil.' : 'Sampah kosong.'));
      return;
    }
    list.append(el('div', 'trashnote', 'Item di sini dihapus permanen otomatis setelah 30 hari.'));
    shown.forEach(f => {
      const { card, open, act } = build(f, false, `${f.dir ? 'Folder' : size(f.size)} / sisa ${f.left} hari`);
      open.disabled = true;
      act('restore', 'Pulihkan', () => trashChange('restore', f));
      act('trash', 'Hapus permanen', () => {
        if (confirm(`Hapus "${f.name}" permanen? Tidak bisa dikembalikan.`)) trashChange('purge', f);
      });
      list.append(card);
    });
  }

  async function trashChange(action, f) {
    try { await send(action, { id: f.id }); } catch (e) { alert(e.message); }
    load();
  }

  async function shareFile(f) {
    try {
      const d = await send('share', { path: f.path });
      const link = location.origin + '/s/' + d.token;
      $('sname').textContent = f.name;
      $('slink').value = link;
      $('scopy').textContent = 'Salin';
      $('scopy').onclick = async () => {
        try { await navigator.clipboard.writeText(link); } catch (e) { $('slink').select(); document.execCommand('copy'); }
        $('scopy').textContent = 'Tersalin';
      };
      $('sstop').onclick = async () => {
        try { await send('unshare', { path: f.path }); } catch (e) { alert(e.message); }
        $('share').close();
        load();
      };
      $('share').showModal();
      load();
    } catch (e) { alert(e.message); }
  }
  $('sclose').onclick = () => $('share').close();

  async function change(action, path, name) {
    const body = new FormData();
    if (name) body.append('name', name);
    try { await send(action, { path }, body); } catch (e) { alert(e.message); }
    load();
  }

  function preview(f) {
    const e = ext(f.name);
    let node;
    if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(e)) node = el('img');
    else if (['mp4', 'webm', 'mov'].includes(e)) node = el('video');
    else if (['mp3', 'wav', 'ogg', 'm4a'].includes(e)) node = el('audio');
    else if (['pdf', 'txt'].includes(e)) node = el('iframe');
    else { location.href = url(f); return; }
    node.controls = true;
    node.src = url(f, true);
    $('pname').textContent = f.name;
    $('pbody').replaceChildren(node);
    $('preview').showModal();
  }
  $('pclose').onclick = () => $('preview').close();
  $('preview').addEventListener('close', () => $('pbody').replaceChildren());

  async function upload(files) {
    const to = dir;
    for (const file of files) {
      const row = el('div', 'up');
      const label = el('span', '', file.name);
      const prog = el('progress');
      prog.max = 1;
      prog.value = 0;
      row.append(label, prog);
      $('uploads').append(row);
      const id = [...crypto.getRandomValues(new Uint8Array(8))].map(b => b.toString(16).padStart(2, '0')).join('');
      try {
        let offset = 0;
        do {
          await send('upload', { path: to, name: file.name, id, offset, total: file.size }, new Blob([file.slice(offset, offset + chunk)], { type: 'application/octet-stream' }));
          offset += chunk;
          prog.value = file.size ? Math.min(1, offset / file.size) : 1;
        } while (offset < file.size);
        row.remove();
      } catch (e) {
        label.textContent = `${file.name}: ${e.message}`;
        row.classList.add('failed');
        row.onclick = () => row.remove();
      }
      load();
    }
  }

  const mark = () => {
    document.querySelectorAll('[data-cat]').forEach(a => a.classList.toggle('active', a.dataset.cat === cat));
    $('newfolder').hidden = $('pick').hidden = cat === 'trash';
    $('emptytrash').hidden = cat !== 'trash';
  };
  const route = () => {
    const h = location.hash.slice(1);
    cat = types[h] || h === 'trash' ? h : 'all';
    dir = '';
    mark();
    $('side').classList.remove('show');
    load();
  };
  window.addEventListener('hashchange', route);
  $('emptytrash').onclick = async () => {
    if (!items.length || !confirm('Kosongkan Sampah? Semua item dihapus permanen.')) return;
    try { await send('emptytrash', {}); } catch (e) { alert(e.message); }
    load();
  };
  $('pick').onclick = () => $('file').click();
  $('file').onchange = e => { upload([...e.target.files]); e.target.value = ''; };
  $('newfolder').onclick = () => {
    const name = prompt('Nama folder');
    if (name) change('mkdir', cat === 'all' ? dir : '', name);
  };
  let timer;
  $('q').oninput = () => { clearTimeout(timer); timer = setTimeout(load, 250); };
  $('view').onclick = () => {
    list.classList.toggle('grid');
    try { localStorage.setItem('tfview', list.classList.contains('grid') ? 'grid' : 'list'); } catch (e) {}
  };
  try { if (localStorage.getItem('tfview') === 'list') list.classList.remove('grid'); } catch (e) {}
  window.addEventListener('dragover', e => { e.preventDefault(); main.classList.add('drag'); });
  window.addEventListener('dragleave', e => { if (!e.relatedTarget) main.classList.remove('drag'); });
  window.addEventListener('drop', e => { e.preventDefault(); main.classList.remove('drag'); if (cat !== 'trash') upload([...e.dataTransfer.files]); });
  route();
})();
