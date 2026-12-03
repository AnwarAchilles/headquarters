/* ============================================================
 * HEADQUARTERS — the dashboard script
 *   UI        helpers: api(), esc(), toast(), busy(), modal open/close, confirm(), copy(), when()
 *   Status    the dot in the sidebar + the Home counts (GET api/status)
 *   Home      MCP connector address + the chats that connected (GET/DELETE api/sessions), refreshed every 10 s
 *   Profiles  CRUD of the agent profiles (GET api/profiles, POST/DELETE api/profile)
 * Routing: the path picks the section (/ = home, /profiles = profiles), Exura.router.
 * ============================================================ */

const UI = {
  // GET without body, POST (JSON) with body; method overrides (DELETE)
  async api(route, body, method) {
    const options = { method: method || (body === undefined ? 'GET' : 'POST'), headers: { Accept: 'application/json' }, credentials: 'same-origin' };
    if (body !== undefined) {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }
    let response, json = {};
    try {
      response = await fetch('/api/' + route, options);
      json = await response.json();
    } catch (e) {
      throw new Error('Tidak dapat terhubung ke server.');
    }
    if (!response.ok || json.error) throw new Error((json.error && json.error.message) || 'Terjadi kesalahan.');
    return json.data;
  },

  esc(text) {
    return Exura.escape(text == null ? '' : String(text));
  },

  toast(message, type = '') {
    const el = document.getElementById('toast');
    el.textContent = message;
    el.className = 'hq-toast show ' + type;
    clearTimeout(UI.toastTimer);
    UI.toastTimer = setTimeout(() => el.classList.remove('show'), 2600);
  },

  busy(button, on) {
    if (button) button.disabled = on;
  },

  open(id) {
    const el = document.getElementById(id);
    el.classList.add('open');
    const first = el.querySelector('input:not([type=hidden]), textarea');
    if (first) setTimeout(() => first.focus(), 30);
  },

  close(id) {
    document.getElementById(id).classList.remove('open');
  },

  // resolves true when the user agrees
  confirm(title, html, okLabel = 'Ya, lanjutkan') {
    return new Promise((resolve) => {
      document.getElementById('confirm-title').textContent = title;
      document.getElementById('confirm-text').innerHTML = html;
      const ok = document.getElementById('confirm-ok');
      ok.textContent = okLabel;
      const modal = document.getElementById('modal-confirm');
      const done = (value) => {
        modal.classList.remove('open');
        ok.removeEventListener('click', yes);
        modal.removeEventListener('click', no);
        resolve(value);
      };
      const yes = () => done(true);
      const no = (e) => { if (e.target.closest('[data-close]') || e.target === modal) done(false); };
      ok.addEventListener('click', yes);
      modal.addEventListener('click', no);
      modal.classList.add('open');
    });
  },

  async copy(text, message = 'Disalin') {
    try {
      await navigator.clipboard.writeText(text);
    } catch (e) {
      const area = document.createElement('textarea');
      area.value = text;
      area.style.cssText = 'position:fixed;opacity:0';
      document.body.append(area);
      area.select();
      document.execCommand('copy');
      area.remove();
    }
    UI.toast(message);
  },

  when(iso) {
    if (!iso) return '–';
    const d = new Date(iso);
    const s = Math.round((Date.now() - d) / 1000);
    if (s < 60) return 'baru saja';
    if (s < 3600) return Math.floor(s / 60) + ' menit lalu';
    if (s < 86400) return Math.floor(s / 3600) + ' jam lalu';
    return d.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' + d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
  },

  init() {
    // close a modal: its close buttons, the backdrop, Escape (the confirm modal closes itself)
    document.querySelectorAll('.hq-modal:not(#modal-confirm)').forEach((modal) => {
      modal.addEventListener('click', (e) => {
        if (e.target.closest('[data-close]') || e.target === modal) modal.classList.remove('open');
      });
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') document.querySelectorAll('.hq-modal.open').forEach((m) => m.classList.remove('open'));
    });
  },
};


/* ============================================================
 * STATUS
 * ============================================================ */

const Status = {
  data: null,

  async load() {
    const dot = document.getElementById('api-dot');
    try {
      const s = await UI.api('status');
      this.data = s;
      dot.className = 'hq-dot on';
      document.getElementById('api-text').textContent = 'Server online';
      document.getElementById('api-version').textContent = `v${s.version}${s.auth ? ' · OAuth on' : ''}`;
      document.getElementById('nav-profiles').textContent = s.profiles || '';
    } catch (err) {
      this.data = null;
      dot.className = 'hq-dot off';
      document.getElementById('api-text').textContent = 'Server offline';
    }
    return this.data;
  },
};


/* ============================================================
 * HOME
 * ============================================================ */

const Home = {
  timer: null,

  async load() {
    const s = await Status.load();
    if (s) {
      document.getElementById('mcp-url').textContent = s.mcp;
      document.getElementById('mcp-cli').textContent = `claude mcp add --transport http headquarters ${s.mcp}`;
      document.getElementById('st-profiles').textContent = s.profiles;
      document.getElementById('st-active').textContent = s.active;
      document.getElementById('st-online').textContent = s.online;
      document.getElementById('st-sessions').textContent = s.sessions;
    }
    try {
      this.paint(await UI.api('sessions'));
    } catch (err) {
      document.getElementById('sessions').innerHTML = `<div class="hq-empty"><b>Gagal memuat</b>${UI.esc(err.message)}</div>`;
    }
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.load(), 10000);
  },

  paint(list) {
    const el = document.getElementById('sessions');
    if (!list.length) {
      el.innerHTML = '<div class="hq-empty"><b>Belum ada chat yang terhubung</b>Hubungkan AI ke Connector URL di atas. Setiap chat baru muncul di sini.</div>';
      return;
    }
    el.innerHTML = `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Client</th><th>Profile</th><th>Status</th><th>Terakhir</th><th>Request</th><th></th></tr></thead><tbody>${list.map((s) => `
      <tr data-id="${UI.esc(s.id)}">
        <td>${UI.esc(s.client.name)} ${UI.esc(s.client.version)}<small>${UI.esc(s.transport)} · ${UI.esc(s.id.slice(0, 12))}</small></td>
        <td>${s.profile ? `<a href="/profiles#${encodeURIComponent(s.profile)}">${UI.esc(s.profileName || s.profile)}</a>${s.profileName ? '' : '<small>profile sudah dihapus</small>'}` : '<span class="hq-chip warn">belum memilih</span>'}</td>
        <td>${s.online ? '<span class="hq-chip ok">online</span>' : '<span class="hq-chip">idle</span>'}</td>
        <td>${UI.when(s.seen)}<small>mulai ${UI.when(s.created)}</small></td>
        <td>${s.calls}</td>
        <td class="hq-actions"><button type="button" class="hq-icon-btn danger" data-act="close" title="Lupakan sesi ini"><i class="bx bx-x"></i></button></td>
      </tr>`).join('')}</tbody></table></div>`;
  },

  async clear(button) {
    if (!await UI.confirm('Bersihkan daftar chat?', 'Semua sesi dilupakan. Chat yang masih terhubung muncul lagi saat mengirim request berikutnya.', 'Bersihkan')) return;
    UI.busy(button, true);
    try { await UI.api('sessions', undefined, 'DELETE'); UI.toast('Daftar chat dibersihkan'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('mcp-copy').addEventListener('click', () => UI.copy(document.getElementById('mcp-url').textContent, 'Connector URL disalin'));
    document.getElementById('sessions-clear').addEventListener('click', (e) => this.clear(e.currentTarget));
    document.getElementById('sessions').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act="close"]');
      if (!b) return;
      try { await UI.api('session?id=' + encodeURIComponent(b.closest('tr').dataset.id), undefined, 'DELETE'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
  },
};


/* ============================================================
 * PROFILES
 * ============================================================ */

const Profiles = {
  list: [],
  q: '',

  async load() {
    Status.load();
    try {
      this.list = await UI.api('profiles');
      this.paint();
    } catch (err) {
      document.getElementById('profiles').innerHTML = `<div class="hq-empty"><b>Gagal memuat</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const rows = this.list.filter((p) => !q || [p.id, p.name, p.role, p.description, p.skills.join(' ')].join(' ').toLowerCase().includes(q));
    document.getElementById('profile-count').textContent = `${rows.length} profile`;
    document.getElementById('profiles').innerHTML = rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Profile</th><th>Peran</th><th>Skill</th><th>Status</th><th>Diubah</th><th></th></tr></thead><tbody>${rows.map((p) => `
      <tr data-id="${UI.esc(p.id)}">
        <td><b>${UI.esc(p.name)}</b><small>${UI.esc(p.id)}</small></td>
        <td>${UI.esc(p.role || '–')}<small>${UI.esc(p.description.length > 90 ? p.description.slice(0, 90) + '…' : p.description)}</small></td>
        <td><div class="hq-tags">${p.skills.map((s) => `<span class="hq-chip">${UI.esc(s)}</span>`).join('') || '<span class="hq-muted">–</span>'}</div></td>
        <td>${p.active ? '<span class="hq-chip ok">aktif</span>' : '<span class="hq-chip">nonaktif</span>'}</td>
        <td>${UI.when(p.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="prompt" title="Salin kalimat untuk chat: pakai profile ini"><i class="bx bx-message-square-dots"></i></button>
          <button type="button" class="hq-icon-btn" data-act="toggle" title="${p.active ? 'Nonaktifkan' : 'Aktifkan'}"><i class="bx ${p.active ? 'bx-pause-circle' : 'bx-play-circle'}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Ubah"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Hapus"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : (this.list.length ? '<div class="hq-empty">Tidak ada yang cocok.</div>'
        : '<div class="hq-empty"><b>Belum ada profile</b>Klik Profile Baru. AI yang terhubung lewat MCP memilih dari daftar ini.</div>');
  },

  edit(p) {
    const form = document.getElementById('profile-form');
    form.reset();
    const f = form.elements;
    f.id.value = p ? p.id : '';
    ['name', 'role', 'description', 'instructions'].forEach((k) => { f[k].value = p ? (p[k] || '') : ''; });
    f.skills.value = p ? p.skills.join(', ') : '';
    f.active.checked = p ? !!p.active : true;
    document.getElementById('profile-form-title').textContent = p ? `Ubah ${p.name}` : 'Profile Baru';
    document.getElementById('profile-form-id').textContent = p ? `id: ${p.id}` : 'id dibuat dari nama';
    document.getElementById('profile-form-error').hidden = true;
    UI.open('modal-profile');
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('profile-form').elements;
    const error = document.getElementById('profile-form-error');
    const button = document.getElementById('profile-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const p = await UI.api('profile', {
        id: f.id.value, name: f.name.value, role: f.role.value, description: f.description.value,
        instructions: f.instructions.value, skills: f.skills.value, active: f.active.checked,
      });
      UI.close('modal-profile');
      UI.toast(`${p.name} disimpan`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  async action(act, id, button) {
    const p = this.list.find((x) => x.id === id);
    if (!p) return;
    if (act === 'edit') return this.edit(p);
    if (act === 'prompt') return UI.copy(`Pakai profile "${p.id}" dari Headquarters (hq_use_profile), lalu ikuti instruksinya.`, 'Kalimat disalin, tempel di chat AI');
    if (act === 'toggle') {
      UI.busy(button, true);
      try { await UI.api('profile', { id: p.id, active: !p.active }); UI.toast(`${p.name} ${p.active ? 'dinonaktifkan' : 'diaktifkan'}`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
      return;
    }
    if (act === 'delete') {
      if (!await UI.confirm('Hapus profile?', `<b>${UI.esc(p.name)}</b> (${UI.esc(p.id)}) dihapus permanen. Chat yang memakainya kehilangan profile-nya.`, 'Hapus')) return;
      UI.busy(button, true);
      try { await UI.api('profile?id=' + encodeURIComponent(p.id), undefined, 'DELETE'); UI.toast(`${p.name} dihapus`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
    }
  },

  init() {
    document.getElementById('profile-new').addEventListener('click', () => this.edit(null));
    document.getElementById('profile-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('profile-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('profiles').addEventListener('click', (e) => {
      const b = e.target.closest('[data-act]');
      if (b) this.action(b.dataset.act, b.closest('tr').dataset.id, b);
    });
    // /profiles#<id> (link from Home) opens that profile
    this.load().then(() => {
      const id = decodeURIComponent(location.hash.slice(1));
      const p = id && this.list.find((x) => x.id === id);
      if (p) {
        history.replaceState(null, '', location.pathname);
        this.edit(p);
      }
    });
  },
};


/* ============================================================
 * ROUTES
 * ============================================================ */

function show(name) {
  document.querySelectorAll('.hq-page').forEach((s) => { s.hidden = s.dataset.page !== name; });
  document.querySelectorAll('#nav a').forEach((a) => a.classList.toggle('active', a.dataset.page === name));
  document.title = (name === 'home' ? 'Home' : 'Profiles') + ' · Headquarters';
}

UI.init();
Exura.router('/', () => { show('home'); Home.init(); });
Exura.router('/profiles', () => { show('profiles'); Profiles.init(); });
if (!document.querySelector('.hq-page:not([hidden])')) location.replace('/');
