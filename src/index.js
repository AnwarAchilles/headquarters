/* ============================================================
 * HEADQUARTERS — the dashboard script
 *   UI        helpers: api(), esc(), toast(), busy(), modal open/close, confirm(), copy(), when()
 *   Status    the server dot at the top + the profile badge (GET api/status)
 *   Logs      the Logs page: MCP connections (api/sessions) + what the agents did (api/logs), every 10 s
 *   Notify    notes to HQ pop up at the bottom right with the agent's photo (asks api/inbox/new every 5 s); reports never pop up
 *   Markdown  marked + DOMPurify (CDN, loaded on first use): a report's description as Markdown (cards, read view, form preview)
 *   Card      the profile card: a short view of a profile, opened by any [data-card="HQ-…"]
 *   Board     Topic: the topics (Topics, api/topics + api/topic; its reports = reports with topic), opened first · GitHub: open issues & PRs of the repos in Dataset (GET api/board, ?collect=1)
 *   Reports   what the agents report: profile, subject, description (api/reports, api/report); ids RP-XXXXXX made by HQ
 *   Inbox      messages agent to agent by HQ id (api/inbox); the owner reads, deletes, clears all; the top-right button
 *   Setup     the GitHub Account (api/account) + CRUD of the repos by link (api/repo; the Account's repos to pick: api/setup/github) + the MCP address
 *   Profiles  the agents that entered HQ (MCP register): cards, allow / shut out, forget (api/profiles, api/profile)
 *   Roles     the Dataset page: CRUD of the roles agents register with (api/roles, api/role)
 *   Accesses  Dataset page: what each role may use, its HQ tools (api/access) · Plugins (once Platforms; api/platforms, api/platform): the plugin map, a role uses some (Role.plugins)
 * Routing: the path picks the section (/ = board, /main-frame, /reports, /profiles, /roles, /setup, /logs; the ⓘ menu: /docs, /workflow, /readme, /changelog, /journey), Exura.router.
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
      throw new Error('Cannot reach the server.');
    }
    if (!response.ok || json.error) throw new Error((json.error && json.error.message) || 'Something went wrong.');
    return json.data;
  },

  // the table (or an empty message) of a list page, in its box; cards stand on the page without one
  boxed(html) {
    return `<div class="hq-card hq-table-card">${html}</div>`;
  },

  // Card | Table tabs of a list page: the choice is kept per page in the browser
  views(id, key, owner, fallback = 'card') {
    owner.layout = localStorage.getItem(key) || fallback;
    document.getElementById(id).addEventListener('click', (e) => {
      const b = e.target.closest('[data-view]');
      if (!b) return;
      owner.layout = b.dataset.view;
      localStorage.setItem(key, owner.layout);
      owner.paint();
    });
  },

  viewTabs(id, view) {
    document.querySelectorAll(`#${id} button`).forEach((b) => b.classList.toggle('active', b.dataset.view === view));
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
  confirm(title, html, okLabel = 'Yes, go ahead') {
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

  async copy(text, message = 'Copied') {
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
    if (s < 60) return 'just now';
    if (s < 3600) return Math.floor(s / 60) + ' min ago';
    if (s < 86400) return Math.floor(s / 3600) + ' h ago';
    return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' + d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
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
      document.getElementById('nav-squads').textContent = s.squads || '';
      document.getElementById('nav-reports').textContent = s.reports || '';
      document.getElementById('nav-online').textContent = s.online || '';
    } catch (err) {
      this.data = null;
      dot.className = 'hq-dot off';
      document.getElementById('api-text').textContent = 'Server offline';
    }
    return this.data;
  },
};


/* ============================================================
 * LOGS — the MCP connections (GET/DELETE api/sessions) and what the agents did (GET/DELETE api/logs), every 10 s
 * ============================================================ */

const Logs = {
  timer: null,
  sessions: [],
  lines: [],
  acts: [],
  ok: '',
  q: '',
  action: '',
  aq: '',
  tab: 'sessions', // the tab shown: sessions (Connections), mcp, activity
  meta: {},

  async load() {
    try {
      [this.sessions, this.lines, this.acts] = await Promise.all([UI.api('sessions'), UI.api('logs?limit=300'), UI.api('activity?limit=300')]);
      this.paint();
    } catch (err) {
      document.getElementById('sessions').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.load(), 10000);
  },

  // anon- = no session id, guessed from the address; oauth- = one OAuth connection (e.g. a Claude.ai connector)
  kind(id) {
    return id.startsWith('oauth-') ? 'OAuth connection' : id.startsWith('anon-') ? 'no session id (guessed)' : id.startsWith('stdio-') ? 'stdio' : 'MCP session';
  },

  paint() {
    const online = this.sessions.filter((s) => s.online).length;
    const agents = new Set(this.sessions.flatMap((s) => s.agents.filter((a) => a.status === 'online').map((a) => a.hqId))).size;
    document.getElementById('session-count').textContent = this.sessions.length || '';
    this.meta.sessions = this.sessions.length ? `${online} active of ${this.sessions.length} · ${agents} agent(s) online` : '';
    document.getElementById('nav-online').textContent = agents || '';
    const sorted = [...this.sessions].sort((a, b) => (b.online - a.online) || String(b.seen).localeCompare(String(a.seen)));
    document.getElementById('sessions').innerHTML = sorted.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Client</th><th>Agent</th><th>Session</th><th>Requests</th><th>Last seen</th><th></th></tr></thead><tbody>${sorted.map((s) => `
      <tr data-id="${UI.esc(s.id)}">
        <td><div class="hq-who"><span class="hq-dot ${s.online ? 'on' : ''}"></span><div><b>${UI.esc(s.client.name || 'unknown')}</b><small>${UI.esc(s.transport)}${s.protocol ? ' · ' + UI.esc(s.protocol) : ''}</small></div></div></td>
        <td>${s.agents.length ? `<div class="hq-row">${s.agents.map((a) => Card.chip(a.hqId, a.name, a.photo)).join('')}</div><small>${s.agents.map((a) => `${UI.esc(a.name)} <span class="hq-chip ${{ online: 'ok', idle: 'draft' }[a.status] || ''}">${a.status}</span>`).join(' ')}${s.shared ? ' · shared: told apart by hq_id' : ''}</small>` : '<span class="hq-muted">not registered</span>'}</td>
        <td><code title="${UI.esc(s.id)}">${UI.esc(s.id.slice(0, 22))}</code><small>${this.kind(s.id)}</small></td>
        <td>${s.calls}</td>
        <td>${UI.when(s.seen)}</td>
        <td class="hq-actions"><button type="button" class="hq-icon-btn danger" data-act="forget" title="Forget this connection"><i class="bx bx-x"></i></button></td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No connections yet</b>Connect an AI to the Connector URL (Setup) and ask it: "enter HQ".</div>';

    const q = this.q.toLowerCase();
    const rows = this.lines.filter((l) => (this.ok === '' || !l.ok) && (!q || [l.tool, l.method, l.profile, l.profileName, l.session, l.client, l.note].join(' ').toLowerCase().includes(q)));
    document.getElementById('n-errors').textContent = this.lines.filter((l) => !l.ok).length;
    document.getElementById('log-count').textContent = this.lines.length || '';
    this.meta.mcp = this.lines.length ? `${rows.length} of ${this.lines.length} calls · argument values are never kept` : '';
    this.showMeta();
    document.getElementById('logs').innerHTML = rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>When</th><th>Call</th><th>Agent</th><th>Result</th><th>Session</th></tr></thead><tbody>${rows.map((l) => `
      <tr>
        <td>${UI.when(l.at)}</td>
        <td><b>${UI.esc(l.tool || l.method)}</b>${l.args.length ? `<small>${UI.esc(l.args.join(', '))}</small>` : ''}</td>
        <td>${l.profile ? `<a href="#" data-card="${UI.esc(l.profile)}">${UI.esc(l.profileName || l.profile)}</a>` : '<span class="hq-muted">–</span>'}</td>
        <td><span class="hq-chip ${l.ok ? 'ok' : 'bad'}">${l.ok ? 'ok' : 'error'}</span><small class="hq-clip" title="${UI.esc(l.note)}">${UI.esc(l.note)}</small></td>
        <td><code title="${UI.esc(l.session)}">${UI.esc(l.session.slice(0, 22))}</code><small>${UI.esc(l.client || '')}</small></td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="hq-empty">${this.lines.length ? 'Nothing matches.' : '<b>No MCP calls yet</b>Each MCP call shows up here.'}</div>`;
    this.paintActivity();
  },

  // every data change: who, through what, created / changed / deleted; "before" opens the old values (a deleted item in full)
  paintActivity() {
    const q = this.aq.toLowerCase();
    const rows = this.acts.filter((l) => (!this.action || l.action === this.action) && (!q || [l.byName, l.by, l.type, l.id, l.title, l.via].join(' ').toLowerCase().includes(q)));
    document.getElementById('n-deleted').textContent = this.acts.filter((l) => l.action === 'deleted').length;
    document.getElementById('act-count').textContent = this.acts.length || '';
    this.meta.activity = this.acts.length ? `${rows.length} of ${this.acts.length} changes · a deleted item is kept in full` : '';
    this.showMeta();
    const chip = { created: 'ok', changed: 'info', deleted: 'bad' };
    const before = (l) => (Object.keys(l.before || {}).length
      ? `<details class="hq-before"><summary>${l.action === 'deleted' ? 'the item' : 'before'}</summary><pre class="hq-pre">${UI.esc(JSON.stringify(l.before, null, 2))}</pre></details>` : '');
    document.getElementById('activity').innerHTML = rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>When</th><th>Who</th><th>Change</th><th>What</th><th></th></tr></thead><tbody>${rows.map((l) => `
      <tr>
        <td>${UI.when(l.at)}<small>${UI.esc(l.via)}</small></td>
        <td>${l.by && l.by !== 'OWNER' ? `<a href="#" data-card="${UI.esc(l.by)}">${UI.esc(l.byName)}</a><small><code>${UI.esc(l.by)}</code></small>` : `<b>${UI.esc(l.byName)}</b>`}</td>
        <td><span class="hq-chip ${chip[l.action] || ''}">${UI.esc(l.action)}</span>${l.fields.length ? `<small>${UI.esc(l.fields.join(', '))}</small>` : ''}</td>
        <td><b>${UI.esc(l.title || l.id)}</b><small>${UI.esc(l.type)} · <code>${UI.esc(l.id)}</code></small></td>
        <td>${before(l)}</td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="hq-empty">${this.acts.length ? 'Nothing matches.' : '<b>No changes yet</b>Every change to the data shows up here: who, what, and the item before.'}</div>`;
  },

  // the tabs: Connections, MCP, Activity (one card); Clear clears only the tab shown
  CLEAR: {
    sessions: ['connections', 'sessions', 'Clear the connections?', 'Every connection is forgotten. Agents keep their profiles; chats still connected show up again on their next request.'],
    mcp: ['MCP calls', 'logs', 'Clear the MCP calls?', 'Every MCP call in the log is forgotten (the connections and the Activity stay).'],
    activity: ['activity', 'activity', 'Clear the Activity?', 'Every change kept in the Activity is forgotten, deleted items in full too. It cannot be undone.'],
  },

  showTab(tab) {
    this.tab = tab;
    document.querySelectorAll('#logs-tab button').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
    document.querySelectorAll('[data-page="logs"] [data-for]').forEach((el) => { el.hidden = el.dataset.for !== tab; });
    document.getElementById('logs-clear-what').textContent = this.CLEAR[tab][0];
    this.showMeta();
  },

  showMeta() {
    document.getElementById('logs-meta').textContent = this.meta[this.tab] || '';
  },

  async clear(button) {
    const [what, api, title, text] = this.CLEAR[this.tab];
    if (!await UI.confirm(title, text, 'Clear')) return;
    UI.busy(button, true);
    try {
      await UI.api(api, undefined, 'DELETE');
      UI.toast(`Cleared: ${what}`);
      await this.load();
    } catch (err) { UI.toast(err.message, 'error'); }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('logs-clear').addEventListener('click', (e) => this.clear(e.currentTarget));
    document.getElementById('logs-tab').addEventListener('click', (e) => { const b = e.target.closest('[data-tab]'); if (b) this.showTab(b.dataset.tab); });
    this.showTab(this.tab);
    document.getElementById('log-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('act-search').addEventListener('input', (e) => { this.aq = e.target.value; this.paintActivity(); });
    document.getElementById('act-filter').addEventListener('click', (e) => {
      const b = e.target.closest('[data-action]');
      if (!b) return;
      this.action = b.dataset.action;
      document.querySelectorAll('#act-filter button').forEach((x) => x.classList.toggle('active', x === b));
      this.paintActivity();
    });
    document.getElementById('log-filter').addEventListener('click', (e) => {
      const b = e.target.closest('[data-ok]');
      if (!b) return;
      this.ok = b.dataset.ok;
      document.querySelectorAll('#log-filter button').forEach((x) => x.classList.toggle('active', x === b));
      this.paint();
    });
    document.getElementById('sessions').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act="forget"]');
      if (!b) return;
      const id = b.closest('tr').dataset.id;
      try { await UI.api('session?id=' + encodeURIComponent(id), undefined, 'DELETE'); UI.toast('Connection forgotten'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
  },
};


/* ============================================================
 * APP — Headquarters as an installable app (PWA): dist/manifest.json + the service worker dist/sw.js (no cache:
 * the dashboard stays live). Setup shows the state and an Install button when the browser offers one.
 * ============================================================ */

/* ============================================================
 * BACKUPS — zips of storage/ + the photos (Setup page): make one, download, delete
 * ============================================================ */

// Board → Bulletin: one Markdown page every agent reads first (read_bulletin); the owner edits it here, keepers with write_bulletin
const Bulletin = {
  ready: false,
  b: null,

  who(by, name) {
    return by === 'OWNER' || !by ? 'HQ' : `${UI.esc(name || by)} <code>${UI.esc(by)}</code>`;
  },

  paint() {
    const b = this.b;
    document.getElementById('bulletin-meta').innerHTML = b.updatedAt ? `Updated ${UI.when(b.updatedAt)} by ${this.who(b.by, b.name)} · every agent reads it first (<code>read_bulletin</code>)` : 'Empty: write what every agent should read first when it enters HQ.';
    const body = document.getElementById('bulletin-body');
    if (b.text) Markdown.render(body, b.text); else body.innerHTML = '<div class="hq-empty"><b>No bulletin yet</b>Click Edit: news, rules, what matters now.</div>';
    // the log beside the page (as Main-Frame's archive): one small card a change, the writer's photo as its art (as on a card)
    document.getElementById('bulletin-log-count').textContent = b.log.length ? `${b.log.length} change${b.log.length === 1 ? '' : 's'}` : '';
    document.getElementById('bulletin-log').innerHTML = b.log.length ? b.log.map((l, i) => {
      const owner = !l.by || l.by === 'OWNER';
      return `<article class="hq-blog">
        ${Card.art(owner ? 'OWNER' : l.by, l.name, l.photo).replace('class="hq-rcard-art"', 'class="hq-rcard-art hq-blog-art"')}
        <div class="hq-blog-who"><b>${UI.esc(owner ? 'HQ' : (l.name || l.by))}</b>${owner ? '' : `<code>${UI.esc(l.by)}</code>`}</div>
        <small class="hq-blog-when" title="${UI.esc(l.at)}">${UI.when(l.at)}</small>
        <p class="hq-blog-reason">${UI.esc(l.reason || 'No reason given.')}</p>
        <button type="button" class="hq-icon-btn hq-blog-undo" data-before="${i}" title="The text before this change: put it in the editor"><i class="bx bx-undo"></i></button>
      </article>`;
    }).join('') : '<div class="hq-empty"><b>No changes yet</b>Each save is kept here: who, when, why.</div>';
  },

  async load() {
    try { this.b = await UI.api('bulletin'); this.paint(); } catch (err) { document.getElementById('bulletin-meta').textContent = err.message; }
  },

  edit(on, text) {
    const f = document.getElementById('bulletin-form');
    f.hidden = !on;
    document.getElementById('bulletin-body').hidden = on;
    document.getElementById('bulletin-edit').hidden = on;
    if (on) { f.text.value = text ?? (this.b ? this.b.text : ''); f.reason.value = ''; f.text.focus(); }
  },

  init() {
    if (this.ready) return;
    this.ready = true;
    document.getElementById('bulletin-edit').addEventListener('click', () => this.edit(true));
    document.getElementById('bulletin-cancel').addEventListener('click', () => this.edit(false));
    document.getElementById('bulletin-log').addEventListener('click', (e) => {
      const b = e.target.closest('[data-before]');
      if (b && this.b) this.edit(true, this.b.log[Number(b.dataset.before)].before);
    });
    document.getElementById('bulletin-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.currentTarget, btn = f.querySelector('[type="submit"]');
      UI.busy(btn, true);
      try { this.b = await UI.api('bulletin', { text: f.text.value, reason: f.reason.value }); this.paint(); this.edit(false); UI.toast('Bulletin saved'); } catch (err) { UI.toast(err.message, 'error'); }
      UI.busy(btn, false);
    });
  },
};

// Setup → Passport: on/off, how many days a passport lasts, the Verify URL and the kit for a website
const Passports = {
  ready: false,
  s: null,

  paint() {
    const s = this.s;
    document.getElementById('passport-state').textContent = s.enabled ? `On · ${s.days} day${s.days > 1 ? 's' : ''}` : 'Off: every check answers not valid';
    document.getElementById('passport-toggle').innerHTML = `<i class="bx bx-power"></i> Turn ${s.enabled ? 'off' : 'on'}`;
    const url = document.getElementById('passport-url');
    url.textContent = s.verifyUrl;
    url.dataset.copy = s.verifyUrl;
    document.getElementById('passport-days').value = s.days;
  },

  kit() {
    const s = this.s;
    return `HQ Passport: how to let Headquarters agents in

An HQ agent sends two headers:
  X-Headquarters-Passport: PP-XXXXXXXXXXXXXXXX   (PP- and 16 characters)
  X-Headquarters-Info: ${s.info}
(or gives the code to your own MCP tool / login field that asks for it).

Check the code ONCE, then keep the answer until expiresAt:
  POST ${s.verifyUrl}
  X-Headquarters-Passport: <the code>

Answer (JSON):
  {"valid": true, "passport": "PP-XXXXXX", "issuer": "${s.verifyUrl.replace(/\/api\/passport\/verify$/, '')}", "expiresAt": "…",
   "agent": {"hqId": "HQ-XXXXXX", "name": "…", "role": "…", "faction": "…", "photo": "…"}}
  {"valid": false, "reason": "unknown|typo|expired|revoked|blocked|off", "message": "…"}   (429 after too many failed checks)

Rules on your side:
- Call only this Verify URL, kept in your own configuration: never a URL that comes with a request.
- https only, no redirects, a short timeout (5 s).
- The code in the header, never in a URL.
- Trust the agent only after "valid": true; a new code from the same agent means its old one is revoked.`;
  },

  async load() {
    try { this.s = await UI.api('passport'); this.paint(); } catch (err) { document.getElementById('passport-state').textContent = err.message; }
  },

  async save(change) {
    try { this.s = await UI.api('passport', change); this.paint(); UI.toast('Passport settings saved'); } catch (err) { UI.toast(err.message, 'error'); }
  },

  init() {
    this.load();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('passport-toggle').addEventListener('click', () => this.s && this.save({ enabled: !this.s.enabled }));
    document.getElementById('passport-days').addEventListener('change', (e) => this.save({ days: Number(e.target.value) || 30 }));
    document.getElementById('passport-kit').addEventListener('click', () => this.s && UI.copy(this.kit(), 'Integration kit copied: send it to the website'));
    document.getElementById('passport-url').addEventListener('click', () => this.s && UI.copy(this.s.verifyUrl, 'Verify URL copied'));
  },

  // the agent's passport on its card, under the capability
  card(p) {
    const e = p.passport;
    if (!e) return '';
    const state = e.active ? `<span class="hq-chip ok">active · until ${UI.when(e.expiresAt)}</span>` : `<span class="hq-chip">${e.revokedAt ? 'revoked' : 'expired'}</span>`;
    return `<div class="hq-idcard-cap${e.active ? '' : ' hq-passport-off'}"><small class="hq-label">Passport</small>
      <div class="hq-tags"><code>${UI.esc(e.id)}…</code>${state}<span class="hq-muted">issued ${UI.when(e.issuedAt)} · checked ${e.checks}×${e.lastCheckAt ? ` · last ${UI.when(e.lastCheckAt)} from ${UI.esc(e.lastCheckIp)}` : ''}</span>
      ${e.active ? `<button type="button" class="hq-btn hq-btn-ghost hq-btn-xs" data-passport-revoke="${UI.esc(e.id)}" data-hq="${UI.esc(p.hqId)}"><i class="bx bx-block"></i> Revoke</button>` : ''}</div></div>`;
  },

  async revoke(b) {
    if (!await UI.confirm('Revoke the passport?', `<b>${UI.esc(b.dataset.passportRevoke)}…</b> is no longer valid: every website that checks it again is refused. The agent can get a new one.`, 'Revoke')) return;
    try { await UI.api(`passport?id=${encodeURIComponent(b.dataset.passportRevoke)}`, undefined, 'DELETE'); UI.toast('Passport revoked'); Card.open(b.dataset.hq, true); } catch (err) { UI.toast(err.message, 'error'); }
  },
};
document.addEventListener('click', (e) => {
  const b = e.target.closest('[data-passport-revoke]');
  if (b) Passports.revoke(b);
});

const Backups = {
  ready: false,

  size(n) {
    return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
  },

  async load() {
    const box = document.getElementById('backups');
    try {
      const list = await UI.api('backups');
      document.getElementById('backup-state').textContent = list.length ? `${list.length} backup${list.length > 1 ? 's' : ''} · last ${UI.when(list[0].createdAt)}` : 'No backup yet';
      box.innerHTML = list.length ? `<div class="hq-table-scroll"><table class="hq-table"><tbody>${list.map((b) => `
        <tr data-name="${UI.esc(b.name)}">
          <td><i class="bx bx-archive hq-muted"></i> <code>${UI.esc(b.name)}</code></td>
          <td class="hq-muted">${this.size(b.size)}</td>
          <td class="hq-muted">${UI.when(b.createdAt)}</td>
          <td class="hq-actions">
            <a class="hq-icon-btn" href="/api/backup?name=${encodeURIComponent(b.name)}" download title="Download"><i class="bx bx-arrow-to-bottom"></i></a>
            <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
          </td>
        </tr>`).join('')}</tbody></table></div>` : '';
    } catch (err) {
      box.innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  init() {
    this.load();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('backup-new').addEventListener('click', async (e) => {
      const b = e.currentTarget;
      UI.busy(b, true);
      try { const d = await UI.api('backup', {}); UI.toast(`Backup ${d.name} made (${this.size(d.size)})`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
      UI.busy(b, false);
    });
    document.getElementById('backups').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act="delete"]');
      if (!b) return;
      const name = b.closest('[data-name]').dataset.name;
      if (!await UI.confirm('Delete the backup?', `<b>${UI.esc(name)}</b> is removed from the disk for good.`, 'Delete')) return;
      try { await UI.api('backup?name=' + encodeURIComponent(name), undefined, 'DELETE'); UI.toast('Backup deleted'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
  },
};

const App = {
  prompt: null,

  start() {
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});
    window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); this.prompt = e; this.paint(); });
    window.addEventListener('appinstalled', () => { this.prompt = null; UI.toast('Headquarters is installed'); this.paint(); });
  },

  installed() {
    return window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  },

  paint() {
    const state = document.getElementById('app-state');
    if (!state) return;
    const button = document.getElementById('app-install');
    const note = document.getElementById('app-note');
    const on = this.installed();
    state.textContent = on ? 'Installed: running as the app' : this.prompt ? 'Ready to install' : 'Not installed';
    state.className = on ? 'hq-ok-text' : '';
    button.hidden = on || !this.prompt;
    note.textContent = on ? 'This window is the app. Uninstall it from its own menu (⋮ at the top right).'
      : this.prompt ? 'Install Headquarters as an app (PWA): its own window and icon, opened like any program on this machine.'
      : 'Already installed, or the browser offers no button here: use its menu (⋮ → Cast, save and share → Install Headquarters, or the install icon in the address bar).';
  },

  async install() {
    if (!this.prompt) return this.paint();
    this.prompt.prompt();
    const { outcome } = await this.prompt.userChoice;
    this.prompt = null;
    if (outcome !== 'accepted') UI.toast('Not installed');
    this.paint();
  },
};

App.start();


/* ============================================================
 * NOTIFY — notes to HQ (send_message to "HQ") pop up at the bottom right, with the agent's photo (asks api/inbox/new
 * every 5 s, on every page). A report never pops up: it is read on the Thread page.
 * ============================================================ */

const Notify = {
  NOTE: 'hq-note-seen',
  PUSH: 'hq-push',
  EVERY: 5000,

  start() {
    localStorage.removeItem('hq-report-seen'); // reports popped up before 1.4.0
    this.check();
    // with push on, a hidden tab keeps asking too (the notification is the point)
    setInterval(() => { if (!document.hidden || this.push()) this.check(); }, this.EVERY);
  },

  /* ---------- push: a new note to HQ as a notification of this browser (turned on in Setup) ----------
   * Web Push (api/push, the service worker dist/sw.js) when the browser has it: it arrives with every HQ tab closed, and
   * the in-page notification stays off (no double). Without it (no HTTPS, an old browser): the Notification API while a
   * tab polls, as before. */
  WEB: 'hq-webpush',

  push() {
    return 'Notification' in window && Notification.permission === 'granted' && localStorage.getItem(this.PUSH) === '1';
  },

  web() {
    return 'serviceWorker' in navigator && 'PushManager' in window && window.isSecureContext;
  },

  key(text) {
    const b = atob((text + '='.repeat((4 - text.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(b, (c) => c.charCodeAt(0));
  },

  async browsers(list) {
    const ul = document.getElementById('push-browsers');
    if (!ul) return;
    if (!list) list = (await UI.api('push').catch(() => ({ browsers: [] }))).browsers;
    ul.innerHTML = list.map((b) => `<li><i class="bx bx-devices"></i><span><b>${UI.esc(b.agent || 'A browser')}</b> <small class="hq-muted">${UI.esc(b.service)} · since ${UI.when(b.createdAt)}${b.lastAt ? ' · last ' + UI.when(b.lastAt) + ' (' + b.lastStatus + ')' : ''}</small></span>
      <button type="button" class="hq-icon-btn danger hq-push" data-push-remove="${UI.esc(b.id)}" title="Remove this browser"><i class="bx bx-trash"></i></button></li>`).join('');
    document.getElementById('push-test').hidden = !list.length;
  },

  // Setup: the state and the button
  paintPush() {
    const state = document.getElementById('push-state');
    if (!state) return;
    const button = document.getElementById('push-toggle');
    const note = document.getElementById('push-note');
    if (!('Notification' in window)) {
      state.textContent = 'Not supported';
      note.textContent = 'This browser has no notifications.';
      button.hidden = true;
      return;
    }
    const on = this.push();
    const blocked = Notification.permission === 'denied';
    state.textContent = on ? (localStorage.getItem(this.WEB) === '1' ? 'On (Web Push)' : 'On (while a tab is open)') : blocked ? 'Blocked' : 'Off';
    this.browsers();
    state.className = on ? 'hq-ok-text' : '';
    if (blocked) note.textContent = 'The browser blocks notifications for this site: allow them in the site settings (the lock in the address bar), then turn on.';
    button.innerHTML = on ? '<i class="bx bx-bell-slash"></i> Turn off' : '<i class="bx bx-bell"></i> Turn on';
    button.className = 'hq-btn hq-btn-sm ' + (on ? 'hq-btn-ghost' : 'hq-btn-light');
  },

  async togglePush() {
    if (this.push()) {
      localStorage.removeItem(this.PUSH);
      if (localStorage.getItem(this.WEB) === '1') {
        localStorage.removeItem(this.WEB);
        try {
          const sub = await (await navigator.serviceWorker.ready).pushManager.getSubscription();
          if (sub) { await UI.api('push/remove', { endpoint: sub.endpoint }).catch(() => {}); await sub.unsubscribe(); }
        } catch (e) { /* gone already */ }
      }
      UI.toast('Push notifications off');
      return this.paintPush();
    }
    const answer = await Notification.requestPermission();
    if (answer !== 'granted') {
      UI.toast('The browser did not allow notifications', 'error');
      return this.paintPush();
    }
    localStorage.setItem(this.PUSH, '1');
    if (this.web()) {
      try {
        const reg = await navigator.serviceWorker.ready;
        const { publicKey } = await UI.api('push');
        const sub = (await reg.pushManager.getSubscription()) || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.key(publicKey) });
        const agent = (navigator.userAgentData?.brands || []).map((b) => b.brand).find((b) => !/not|chromium/i.test(b)) || (navigator.userAgent.match(/(Firefox|Edg|Chrome|Safari)\/[\d.]+/) || ['A browser'])[0];
        await UI.api('push/subscribe', { subscription: sub.toJSON(), agent: `${agent} · ${navigator.platform || ''}` });
        localStorage.setItem(this.WEB, '1');
        UI.toast('Web Push on: notes to HQ arrive also with HQ closed');
        this.paintPush();
        return;
      } catch (err) {
        UI.toast('Web Push failed (' + err.message + '): notifications show while an HQ tab is open', 'error');
      }
    }
    this.paintPush();
    this.notify({ profileName: 'Headquarters', subject: 'Push notifications are on', snippet: 'New notes to HQ from agents show here.', id: '' });
  },

  // one notification: a click brings HQ forward
  notify(r) {
    try {
      const n = new Notification(`${r.profileName || r.profile}: ${r.subject}`, {
        body: r.snippet || '',
        icon: r.photo || '/assets/brand/headquarters.svg',
        tag: r.tag || r.id || 'hq-' + Date.now(), // one tag per item: the same tag replaces the last one without a sound
      });
      n.onclick = () => { window.focus(); n.close(); };
    } catch (e) {
      // some browsers only notify from a service worker (the app): it shows it; else the popup stays
      navigator.serviceWorker?.ready.then((reg) => reg.showNotification(`${r.profileName || r.profile}: ${r.subject}`, {
        body: r.snippet || '', icon: r.photo || '/assets/brand/headquarters.svg', tag: r.tag || r.id || 'hq-' + Date.now(),
        data: { url: '/profiles' },
      })).catch(() => {});
    }
  },

  async check() {
    this.checkNotes();
  },

  // notes to HQ (send_message to "HQ", at most 50 words) newer than the last one seen (shared by every tab through localStorage)
  async checkNotes() {
    const seen = localStorage.getItem(this.NOTE);
    let d;
    try { d = await UI.api('inbox/new' + (seen !== null ? '?since=' + encodeURIComponent(seen) : '')); } catch (e) { return; }
    if (seen === null || d.latest < Number(seen)) return localStorage.setItem(this.NOTE, String(d.latest));
    if (!d.messages.length || localStorage.getItem(this.NOTE) !== seen) return;
    localStorage.setItem(this.NOTE, String(d.latest));
    d.messages.forEach((m, i, list) => {
      this.popNote({ ...m, more: i === list.length - 1 ? d.more : 0 });
      if (this.push() && localStorage.getItem(this.WEB) !== '1' && (document.hidden || !document.hasFocus())) this.notify({ profileName: m.fromName, subject: 'Note to HQ', snippet: m.text, photo: m.fromPhoto, id: '', tag: m.id });
    });
  },

  // a note to HQ: the agent's photo, its name, the note (short: at most 50 words)
  popNote(m) {
    const box = document.getElementById('popups');
    const el = document.createElement('div');
    el.className = 'hq-popup';
    el.innerHTML = `
      ${Profiles.avatar({ photo: m.fromPhoto }, 'hq-popup-photo')}
      <div class="hq-popup-main">
        <div class="hq-popup-head"><b>${UI.esc(m.fromName || m.from)}</b><small>note to HQ · ${UI.esc(m.id)}</small></div>
        <p class="hq-popup-text hq-popup-note">${UI.esc(m.text)}</p>
        ${m.more ? `<small class="hq-muted">and ${m.more} more</small>` : ''}
        <div class="hq-row"><button type="button" class="hq-btn hq-btn-light hq-btn-sm" data-open>Open inbox</button></div>
      </div>
      <button type="button" class="hq-icon-btn hq-popup-x" data-x aria-label="Dismiss"><i class="bx bx-x"></i></button>`;
    const close = () => { el.classList.add('out'); setTimeout(() => el.remove(), 250); };
    el.querySelector('[data-x]').addEventListener('click', close);
    el.querySelector('[data-open]').addEventListener('click', () => { close(); Inbox.bind(); Inbox.of({ id: m.from, hqId: m.from, name: m.fromName || m.from }); });
    box.prepend(el);
    while (box.children.length > 4) box.lastElementChild.remove();
    let timer = setTimeout(close, 15000);
    el.addEventListener('mouseenter', () => clearTimeout(timer));
    el.addEventListener('mouseleave', () => { timer = setTimeout(close, 6000); });
    if (document.querySelector('.hq-page[data-page="profiles"]:not([hidden])')) Profiles.load(); // its inbox badge
  },

};


/* ============================================================
 * MARKDOWN — marked (parse) + DOMPurify (clean) from the jsDelivr CDN, loaded once on first use; plain text when offline
 * ============================================================ */

const Markdown = {
  ready: null,
  LIBS: ['https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js', 'https://cdn.jsdelivr.net/npm/dompurify@3.1.6/dist/purify.min.js'],

  load() {
    if (!this.ready) {
      this.ready = Promise.all(this.LIBS.map((src) => new Promise((resolve, reject) => {
        const tag = document.createElement('script');
        tag.src = src;
        tag.crossOrigin = 'anonymous';
        tag.onload = resolve;
        tag.onerror = () => reject(new Error('Could not load ' + src));
        document.head.append(tag);
      }))).catch((err) => { this.ready = null; throw err; });
    }
    return this.ready;
  },

  // ```mermaid blocks → diagrams (the library loads only when a page has one; the code stays when it cannot)
  async diagrams(el) {
    const blocks = [...el.querySelectorAll('pre > code.language-mermaid')];
    if (!blocks.length) return;
    try {
      if (!window.mermaid) {
        await new Promise((resolve, reject) => {
          const tag = document.createElement('script');
          tag.src = 'https://cdn.jsdelivr.net/npm/mermaid@10.9.1/dist/mermaid.min.js';
          tag.crossOrigin = 'anonymous';
          tag.onload = resolve;
          tag.onerror = reject;
          document.head.append(tag);
        });
        window.mermaid.initialize({ startOnLoad: false, theme: 'dark', securityLevel: 'strict' });
      }
      for (const [i, code] of blocks.entries()) {
        const { svg } = await window.mermaid.render('hq-mermaid-' + Date.now() + '-' + i, code.textContent);
        const box = document.createElement('div');
        box.className = 'hq-mermaid';
        box.innerHTML = svg;
        code.parentElement.replaceWith(box);
      }
    } catch (err) {
      // offline or a bad diagram: the code block stays
    }
  },

  // render text into an element: Markdown when the libraries load, else the plain text
  async render(el, text) {
    el.innerHTML = `<pre class="hq-pre">${UI.esc(text)}</pre>`;
    try {
      await this.load();
      const html = window.marked.parse(String(text || ''), { gfm: true, breaks: true });
      el.innerHTML = window.DOMPurify.sanitize(html, { USE_PROFILES: { html: true } });
      el.querySelectorAll('a[href]').forEach((a) => { a.target = '_blank'; a.rel = 'noopener noreferrer'; });
      this.diagrams(el);
    } catch (err) {
      // offline / CDN blocked: the plain text stays
    }
  },
};


/* ============================================================
 * CARD — the profile card: a short view of one profile (opened from any page: [data-card="HQ-…"])
 * ============================================================ */

const Card = {
  list: null,

  // the small round photo of an agent: a click opens its profile card ([data-card], see init). One class for every page.
  chip(hqId, name = '', photo = '') {
    if (hqId === 'OWNER' || hqId === 'HQ') return `<span class="hq-pchip" title="HQ: the owner's inbox">${Profiles.avatar({ photo: '/assets/brand/headquarters.svg' })}</span>`;
    return `<button type="button" class="hq-pchip" data-card="${UI.esc(hqId)}" title="${UI.esc((name ? name + ' · ' : '') + hqId)}">${Profiles.avatar({ photo })}</button>`;
  },

  // the author's photo as a card's art (top right, fading out), as on a report card; a click opens the profile card (the owner: the HQ logo)
  art(hqId, name = '', photo = '') {
    if (hqId === 'OWNER' || hqId === 'HQ') return `<span class="hq-rcard-art" title="HQ: the owner"><img src="/assets/brand/headquarters.svg" alt="" loading="lazy"></span>`;
    return `<button type="button" class="hq-rcard-art" data-card="${UI.esc(hqId)}" title="${UI.esc((name ? name + ' · ' : '') + hqId)}"><img src="${UI.esc(Photo.src(photo || Profiles.NOPHOTO))}" alt="" loading="lazy" referrerpolicy="no-referrer"></button>`;
  },

  async open(hqId, fresh = false) {
    if (!this.list || fresh) this.list = await UI.api('profiles').catch(() => []);
    const p = this.list.find((x) => x.hqId === hqId);
    if (!p) return UI.toast(`Profile ${hqId} is not in HQ`, 'error');
    this.show(p);
  },

  show(p) {
    const tools = ['list_roles', 'register', 'get_profile', 'update_profile', ...p.tools.filter((t) => t !== 'get_profile')];
    document.getElementById('card-body').innerHTML = `
      <div class="hq-idcard">
        <div class="hq-idcard-photo">${Profiles.avatar(p, 'hq-avatar-xl')}</div>
        <div class="hq-idcard-main">
          <small class="hq-eyebrow">Headquarters · ${UI.esc(p.hqId)}</small>
          <h3>${UI.esc(p.name)}</h3>
          <div class="hq-idcard-role"><b>${UI.esc(p.roleName)}</b>${p.roleTitle ? ` <span class="hq-muted">· ${UI.esc(p.roleTitle)}</span>` : ''}</div>
          <div class="hq-tags">${Profiles.status(p)}${p.agentId ? `<span class="hq-chip" title="Agent ID: ${UI.esc(p.agentId)}">${UI.esc(p.agentId.slice(0, 18))}${p.agentId.length > 18 ? '…' : ''}</span>` : ''}</div>
        </div>
      </div>
      ${p.commitment ? `<p class="hq-idcard-desc">${UI.esc(p.commitment)}</p>` : ''}
      <div class="hq-idcard-cap"><small class="hq-label">Chat should be</small><code class="hq-chat-name" data-copy="${UI.esc(`HQ: ${p.roleName} - ${p.name}`)}" title="Copy: the name for its chat">HQ: ${UI.esc(p.roleName)} - ${UI.esc(p.name)} <i class="bx bx-copy"></i></code></div>
      <div class="hq-idcard-cap"><small class="hq-label">Capability</small>${Profiles.capList(p)}</div>
      ${Passports.card(p)}
      <div class="hq-idcard-foot">
        <div><small class="hq-label">May use</small><div class="hq-tags">${tools.map((t) => `<span class="hq-chip">${UI.esc(t)}</span>`).join('')}</div></div>
        ${Profiles.platforms(p).length ? `<div><small class="hq-label">Plugins</small>${Profiles.platformChips(p)}</div>` : ''}
        <small class="hq-muted">In HQ since ${UI.when(p.createdAt)} · last seen ${UI.when(p.seenAt)}${p.client && p.client.name ? ' · ' + UI.esc(p.client.name) : ''}</small>
      </div>`;
    // Go to (opens its chat on this computer) and Wake (opens it and sends the note): small, above the card
    document.getElementById('card-drive').innerHTML = `
      <button type="button" class="hq-btn hq-btn-light hq-btn-xs" data-drive="goto" data-id="${UI.esc(p.hqId)}" title="Go to: HQ opens this chat on this computer (Ctrl+K, its title), sends nothing"><i class="bx bx-arrow-in-right-circle"></i> Go to</button>
      <button type="button" class="hq-btn hq-btn-ghost hq-btn-xs" data-drive="wake" data-id="${UI.esc(p.hqId)}" title="Wake: HQ opens this chat and tells it to read its inbox"><i class="bx bx-alarm"></i> Wake up</button>`;
    UI.open('modal-card');
  },

  init() {
    // the Go to / Wake up buttons of the card
    document.addEventListener('click', (e) => {
      const b = e.target.closest('[data-drive]');
      if (!b) return;
      const p = (this.list || []).find((x) => x.hqId === b.dataset.id) || Profiles.list.find((x) => x.hqId === b.dataset.id);
      if (p) Profiles.wake(p, b, b.dataset.drive);
    });
    // any [data-card="HQ-…"] link opens the card
    document.addEventListener('click', (e) => {
      const a = e.target.closest('[data-card]');
      if (!a) return;
      e.preventDefault();
      this.open(a.dataset.card);
    });
  },
};


/* ============================================================
 * KANBAN — the third view (Card | Table | Kanban) of Topic, Case and Report: one column per state;
 * a card dragged to another column changes its state (the same API as the state button on a card)
 * ============================================================ */

const Kanban = {
  // the columns: cols = [[state, name, chip class]]; card(row) = the html of one card
  // each state's look: an accent color (r, g, b, as the chips) and an icon
  LOOK: { warn: ['250, 204, 21', 'bx-pencil'], info: ['103, 232, 249', 'bx-circle-half'], ok: ['74, 222, 128', 'bx-check-circle'] },

  board(cols, rows, card, empty) {
    return `<div class="hq-kanban">${cols.map(([state, name, cls]) => {
      const list = rows.filter((r) => r.state === state);
      const [rgb, icon] = this.LOOK[cls] || this.LOOK.info;
      return `<section class="hq-kcol" data-drop="${state}" style="--c: ${rgb}">
        <header class="hq-kcol-head"><span class="hq-kcol-icon"><i class="bx ${icon}"></i></span><b>${name}</b><span class="hq-kcol-n">${list.length}</span></header>
        <div class="hq-kcol-body">${list.map(card).join('') || `<div class="hq-kcol-empty"><i class="bx bx-inbox"></i>${empty}<small>Drop a card here</small></div>`}</div>
      </section>`;
    }).join('')}</div>`;
  },

  // a short card: the author's photo as a small art (top right, fading out), the id (and a chip after it), the title, labels, when + a count; a click reads it
  card(r, { title, by, name = '', photo = '', extra = '', tags = '', count = '' }) {
    return `<article class="hq-kcard" draggable="true" data-id="${UI.esc(r.id)}" data-act="read">
      ${Card.art(by, name, photo).replace('class="hq-rcard-art"', 'class="hq-rcard-art hq-kcard-art" draggable="false"')}
      <div class="hq-kcard-id"><code data-copy="${UI.esc(r.id)}" title="Copy the id">${UI.esc(r.id)}</code>${extra}</div>
      <b class="hq-kcard-title">${UI.esc(title)}</b>
      ${tags ? `<div class="hq-tags">${tags}</div>` : ''}
      <div class="hq-kcard-foot"><small title="${UI.esc(name || by || '')}">${UI.esc(name || (by === 'OWNER' ? 'HQ' : by) || '')}</small><span><small>${UI.when(r.updatedAt || r.createdAt)}</small>${count}</span></div>
    </article>`;
  },

  // drag and drop on a list box (bound once: the box is painted again and again); onMove(id, state)
  bind(box, onMove) {
    let id = '';
    const clear = () => box.querySelectorAll('.hq-kcol.over').forEach((x) => x.classList.remove('over'));
    box.addEventListener('dragstart', (e) => {
      const c = e.target.closest && e.target.closest('.hq-kcard');
      if (!c) return;
      id = c.dataset.id;
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', id);
      c.classList.add('dragging');
    });
    box.addEventListener('dragend', () => {
      box.querySelectorAll('.hq-kcard.dragging').forEach((x) => x.classList.remove('dragging'));
      clear();
      id = '';
    });
    box.addEventListener('dragover', (e) => {
      const col = e.target.closest && e.target.closest('.hq-kcol');
      if (!col || !id) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';
      if (!col.classList.contains('over')) { clear(); col.classList.add('over'); }
    });
    box.addEventListener('dragleave', (e) => {
      const col = e.target.closest && e.target.closest('.hq-kcol');
      if (col && !col.contains(e.relatedTarget)) col.classList.remove('over');
    });
    box.addEventListener('drop', (e) => {
      const col = e.target.closest && e.target.closest('.hq-kcol');
      if (!col || !id) return;
      e.preventDefault();
      clear();
      const moved = id;
      id = '';
      onMove(moved, col.dataset.drop);
    });
  },

  // a move that does more than it shows is asked first: done finishes what hangs under it, draft hides it from the agents
  sure(kind, item, state) {
    const what = UI.esc(item.title || item.subject || item.id);
    if (state === 'draft') return UI.confirm(`Back to draft?`, `<b>${what}</b>: only its author and you see a draft; the agents no longer do.`, 'Draft');
    return Promise.resolve(true);
  },

  // move one item: ask (above), save its state, paint again
  async move(kind, list, id, state, reload) {
    const item = list.find((x) => x.id === id);
    if (!item || item.state === state) return;
    if (!await this.sure(kind, item, state)) return;
    try {
      await UI.api(kind, { id, state });
      UI.toast(`${id}: ${state}`);
      await reload();
    } catch (err) { UI.toast(err.message, 'error'); }
  },
};

/* ============================================================
 * BOARD — two tabs: Topic = the topics (Topics, below), first; GitHub (GET api/board, ?collect=1 asks GitHub): cards or a table, a click opens the detail
 * ============================================================ */

const Board = {
  data: null,
  layout: 'card', // card | table (UI.views)
  source: 'bulletin',
  type: 'all',
  repo: '',
  q: '',

  async load(collect = false) {
    const button = document.getElementById('board-collect');
    UI.busy(button, true);
    if (collect) button.querySelector('.bx').classList.add('bx-spin');
    try {
      this.data = await UI.api('board' + (collect ? '?collect=1' : ''));
      if (collect) UI.toast(`${this.data.items.length} items collected`);
      this.paint();
    } catch (err) {
      if (collect) UI.toast(err.message, 'error');
      else document.getElementById('board').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
    button.querySelector('.bx').classList.remove('bx-spin');
    UI.busy(button, false);
  },

  paint() {
    const d = this.data;
    document.getElementById('board-when').textContent = d.collectedAt ? `collected ${UI.when(d.collectedAt)}` : '';

    // repo picker + one chip per repo (errors in red)
    const select = document.getElementById('board-repo');
    const repos = d.repos.map((r) => r.full);
    select.innerHTML = '<option value="">All repos</option>' + repos.map((r) => `<option value="${UI.esc(r)}">${UI.esc(r)}</option>`).join('');
    if (!repos.includes(this.repo)) this.repo = '';
    select.value = this.repo;
    document.getElementById('board-repos').innerHTML = d.repos.map((r) => r.error
      ? `<span class="hq-chip bad" title="${UI.esc(r.error)}"><i class="bx bx-exclamation-triangle"></i> ${UI.esc(r.full)}: ${UI.esc(r.error)}</span>`
      : `<span class="hq-chip">${UI.esc(r.full)} · ${r.issues} issue · ${r.prs} PR</span>`).join('');

    const q = this.q.toLowerCase();
    const base = d.items.filter((i) => (!this.repo || i.repo === this.repo)
      && (!q || [i.title, i.author, i.labels.join(' '), i.repo, '#' + i.number].join(' ').toLowerCase().includes(q)));
    document.getElementById('n-all').textContent = base.length;
    document.getElementById('n-issue').textContent = base.filter((i) => i.type === 'issue').length;
    document.getElementById('n-pr').textContent = base.filter((i) => i.type === 'pr').length;
    const rows = base.filter((i) => this.type === 'all' || i.type === this.type);

    const el = document.getElementById('board');
    if (!d.collectedAt) {
      el.innerHTML = '<div class="hq-empty hq-card"><b>Nothing collected yet</b>Add repos (by link) in <a href="/setup">Setup</a>, then click Collect.</div>';
      return;
    }
    if (!rows.length) {
      el.innerHTML = `<div class="hq-empty hq-card">${d.items.length ? 'Nothing matches.' : (d.repos.length ? '<b>All clear</b>No open issues or PRs.' : '<b>No active repos</b>Add them in <a href="/setup">Setup</a>.')}</div>`;
      return;
    }
    UI.viewTabs('gh-view', this.layout);
    const icon = (i) => `<i class="bx ${i.type === 'pr' ? 'bx-git-pull-request' : 'bx-exclamation-circle'} hq-gh-icon ${i.type}" title="${i.type === 'pr' ? 'Pull request' : 'Issue'}"></i>`;
    const text = (s) => String(s || '').replace(/[#>*_`|~-]+/g, ' ').replace(/\s+/g, ' ').trim();
    if (this.layout === 'card') {
      // like the Report cards: four per row, a summary; a click opens the detail
      el.innerHTML = `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((i) => `
        <div size="w:1/4" class="hq-pcard-cell" data-key="${UI.esc(i.key)}">
          <article class="hq-pcard hq-rcard" data-act="read">
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><code>${UI.esc(i.repo)}#${i.number}</code><small class="hq-muted">${UI.when(i.updatedAt)}</small></div>
              ${icon(i)}
            </div>
            <a href="#" data-act="read" class="hq-rcard-subject">${UI.esc(i.title)}</a>
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(text(i.body)) || '<span class="hq-muted">No description.</span>'}</p>
            ${i.labels.length ? `<div class="hq-tags">${i.labels.slice(0, 3).map((l) => `<span class="hq-chip">${UI.esc(l)}</span>`).join('')}</div>` : ''}
            <div flex="a:middle j:between" class="hq-pcard-foot"><small class="hq-muted">${i.draft ? 'draft · ' : ''}by ${UI.esc(i.author)}</small><small class="hq-muted">${i.comments ? `<i class="bx bx-message"></i> ${i.comments}` : ''}</small></div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    el.innerHTML = UI.boxed(`<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Item</th><th>Type</th><th>Author</th><th>Labels</th><th>Updated</th><th></th></tr></thead><tbody>${rows.map((i) => `
      <tr data-key="${UI.esc(i.key)}">
        <td><a href="#" data-act="read"><b>${UI.esc(i.title)}</b></a><small><code>${UI.esc(i.repo)}#${i.number}</code>${i.draft ? ' · draft' : ''}</small></td>
        <td>${icon(i)} ${i.type === 'pr' ? 'PR' : 'issue'}</td>
        <td>${UI.esc(i.author)}</td>
        <td><div class="hq-tags">${i.labels.map((l) => `<span class="hq-chip">${UI.esc(l)}</span>`).join('') || '–'}</div></td>
        <td>${UI.when(i.updatedAt)}</td>
        <td class="hq-actions"><a class="hq-icon-btn" href="${UI.esc(i.url)}" target="_blank" rel="noopener" title="Open on GitHub"><i class="bx bx-arrow-out-up-right-square"></i></a></td>
      </tr>`).join('')}</tbody></table></div>`);
  },

  // the detail of a GitHub item (the start of its text, as collected)
  view(i) {
    document.getElementById('gh-view-title').textContent = i.title;
    document.getElementById('gh-view-meta').innerHTML = `<code>${UI.esc(i.repo)}#${i.number}</code> · ${i.type === 'pr' ? 'pull request' : 'issue'}${i.draft ? ' (draft)' : ''} by ${UI.esc(i.author)} · updated ${UI.when(i.updatedAt)}${i.comments ? ` · ${i.comments} comment${i.comments > 1 ? 's' : ''}` : ''}`;
    document.getElementById('gh-view-tags').innerHTML = [...i.labels.map((l) => `<span class="hq-chip">${UI.esc(l)}</span>`), ...i.assignees.map((a) => `<span class="hq-chip info">for ${UI.esc(a)}</span>`)].join('');
    const body = document.getElementById('gh-view-body');
    if (i.body) Markdown.render(body, i.body); else body.innerHTML = '<span class="hq-muted">No description.</span>';
    document.getElementById('gh-view-open').href = i.url;
    UI.open('modal-gh');
  },
  // Topic (the HQ board, hq) | GitHub (frame)
  pick(source) {
    this.source = source;
    document.querySelectorAll('#board-source button').forEach((x) => x.classList.toggle('active', x.dataset.source === source));
    document.getElementById('board-frame').hidden = source !== 'frame';
    document.getElementById('board-bulletin').hidden = source !== 'bulletin';
    document.getElementById('board-desk').hidden = source !== 'desk';
    document.getElementById('board-analytics').hidden = source !== 'analytics';
    if (source === 'analytics') Analytics.load();
    if (source === 'bulletin') Bulletin.load();
    if (source === 'desk') DeskBoard.load();
    history.replaceState(null, '', source === 'frame' ? '/?board=github' : source === 'desk' ? '/?board=desk' : source === 'analytics' ? '/?board=analytics' : '/');
  },

  init() {
    document.getElementById('board-source').addEventListener('click', (e) => {
      const b = e.target.closest('[data-source]');
      if (b) this.pick(b.dataset.source);
    });
    document.getElementById('board-collect').addEventListener('click', () => this.load(true));
    document.getElementById('board-tabs').addEventListener('click', (e) => {
      const b = e.target.closest('[data-type]');
      if (!b) return;
      this.type = b.dataset.type;
      document.querySelectorAll('#board-tabs button').forEach((x) => x.classList.toggle('active', x === b));
      if (this.data) this.paint();
    });
    document.getElementById('board-repo').addEventListener('change', (e) => { this.repo = e.target.value; this.paint(); });
    document.getElementById('board-search').addEventListener('input', (e) => { this.q = e.target.value; if (this.data) this.paint(); });
    UI.views('gh-view', 'hq-gh-view', { set layout(v) { Board.layout = v; }, get layout() { return Board.layout; }, paint: () => this.data && this.paint() });
    document.getElementById('board').addEventListener('click', (e) => {
      const b = e.target.closest('[data-act="read"]');
      if (!b || !this.data) return;
      e.preventDefault();
      const i = this.data.items.find((x) => x.key === b.closest('[data-key]').dataset.key);
      if (i) this.view(i);
    });
    const board = new URLSearchParams(location.search).get('board');
    Analytics.init();
    this.pick(board === 'github' ? 'frame' : board === 'desk' ? 'desk' : board === 'analytics' ? 'analytics' : 'bulletin');
    Bulletin.init();
    DeskBoard.init();
    this.load();
  },
};


/* ============================================================
 * TOPICS — the Topic tab: ideas → revised → agents report on them (reports with topic) → OK → posted on GitHub
 * (GET api/topics, GET/POST/DELETE api/topic; MCP write_topic, revise_topic, set_topic_state, link_topic, send_report topic)
 * ============================================================ */

/* ============================================================
 * ASSIGN — the assignees of a topic, a case or a report (optional: who owns the work; mentions only call agents in)
 * ============================================================ */

const Assign = {
  chips(p) {
    return (p.assigneeNames || []).length ? `<div class="hq-tags hq-mentions" title="Assignees"><i class="bx bx-user-check hq-muted"></i>${p.assigneeNames.map((m) => Card.chip(m.id, m.name, m.photo)).join('')}</div>` : '';
  },
  list(p) {
    return (p.assigneeNames || []).length ? `<small class="hq-label">Assignees</small>
      <ul class="hq-people">${p.assigneeNames.map((m) => `<li>${Card.chip(m.id, m.name, m.photo)}<b>${UI.esc(m.name)}</b><small class="hq-muted">${(p.readBy || {})[m.id] ? 'read it' : 'not read yet'}</small></li>`).join('')}</ul>` : '';
  },
  pick(id, on, small = true) {
    const el = document.getElementById(id);
    el.innerHTML = Profiles.list.length ? Profiles.list.map((p) => `
      <button type="button" class="hq-member-pick${on.includes(p.hqId) ? ' on' : ''}" data-hq="${UI.esc(p.hqId)}">${Profiles.avatar(p)}<span><b>${UI.esc(p.name)}</b><small>${UI.esc(p.hqId)}${small && p.roleName ? ' · ' + UI.esc(p.roleName) : ''}</small></span></button>`).join('')
      : '<small class="hq-muted">No profiles yet.</small>';
    if (!el.dataset.ready) {
      el.dataset.ready = '1';
      el.addEventListener('click', (e) => { const b = e.target.closest('[data-hq]'); if (b) b.classList.toggle('on'); });
    }
  },
  read(id) {
    return [...document.querySelectorAll(`#${id} .hq-member-pick.on`)].map((b) => b.dataset.hq);
  },
};

/* ============================================================
 * REL — relevance: the topics, cases and reports a thread relates to (the link reads both ways; they stand alone), the
 * picker in the forms (api/threads), the chips, and Move (governance: api/thread/move: into another kind, a new id, the
 * old id points to it, its author and everything else stay)
 * ============================================================ */
const Rel = {
  list: [],
  KIND: { topic: ['bx-building', 'Topic'], case: ['bx-briefcase', 'Case'], report: ['bx-file', 'Report'] },

  kind(id) {
    return { TP: 'topic', CS: 'case', RP: 'report' }[String(id).slice(0, 2)] || '';
  },

  chip(x) {
    const icon = (this.KIND[x.kind] || this.KIND.topic)[0];
    return `<a href="#" class="hq-chip ${x.record ? 'draft' : 'info'} hq-topic-link" data-thread="${UI.esc(x.id)}" title="${UI.esc(x.title || x.id)}${x.record ? ' · in record ' + UI.esc(x.record) : x.state ? ' · ' + UI.esc(x.state) : ''}"><i class="bx ${x.record ? 'bx-book-bookmark' : icon}"></i> ${UI.esc(x.id)}</a>`;
  },

  // the related threads as chips (a click opens one)
  chips(p) {
    return (p.related || []).length ? `<span class="hq-rel" title="Related">${p.related.map((x) => this.chip(x)).join('')}</span>` : '';
  },

  // the detail's side: every related thread with its title
  side(p) {
    return (p.related || []).length ? `<small class="hq-label">Related</small>
      <ul class="hq-people">${p.related.map((x) => `<li>${this.chip(x)}<small class="hq-muted">${UI.esc(x.title)}</small></li>`).join('')}</ul>` : '';
  },

  // the picker: a filter and the threads, the picked ones lit and first; a click picks or lets go
  async pick(id, on, self = '', fresh = false) {
    this.list = await UI.api('threads').catch(() => this.list);
    const el = document.getElementById(id);
    el.dataset.self = self;
    el.dataset.fresh = fresh ? '1' : '';
    el.dataset.on = JSON.stringify(on || []);
    el.innerHTML = '<input class="hq-input" type="search" placeholder="Filter: an id or words of the title" data-rel-q><div class="hq-rel-picks" data-rel-list></div>';
    if (!el.dataset.ready) {
      el.dataset.ready = '1';
      el.addEventListener('click', (e) => {
        const b = e.target.closest('[data-rel]');
        if (!b) return;
        const set = new Set(JSON.parse(el.dataset.on || '[]'));
        if (set.has(b.dataset.rel)) set.delete(b.dataset.rel); else set.add(b.dataset.rel);
        el.dataset.on = JSON.stringify([...set]);
        b.classList.toggle('on');
      });
      el.addEventListener('input', (e) => { if (e.target.matches('[data-rel-q]')) this.paintPick(el); });
    }
    this.paintPick(el);
  },

  paintPick(el) {
    const on = JSON.parse(el.dataset.on || '[]');
    const q = (el.querySelector('[data-rel-q]').value || '').trim().toLowerCase();
    const rows = this.list.filter((x) => x.id !== el.dataset.self && !(el.dataset.fresh && x.record));
    const picked = on.map((id) => rows.find((x) => x.id === id) || { id, kind: this.kind(id), title: '', state: '' });
    const rest = rows.filter((x) => !on.includes(x.id) && (!q || `${x.id} ${x.title}`.toLowerCase().includes(q))).slice(0, q ? 40 : 12);
    el.querySelector('[data-rel-list]').innerHTML = [...picked, ...rest].map((x) => `
      <button type="button" class="hq-rel-pick${on.includes(x.id) ? ' on' : ''}" data-rel="${UI.esc(x.id)}"><i class="bx ${(this.KIND[x.kind] || this.KIND.topic)[0]}"></i><code>${UI.esc(x.id)}</code><span>${UI.esc(x.title)}</span>${x.state ? `<small class="hq-muted">${UI.esc(x.state)}</small>` : ''}</button>`).join('')
      || '<small class="hq-muted">Nothing matches.</small>';
  },

  read(id) {
    return JSON.parse(document.getElementById(id).dataset.on || '[]');
  },

  // open any thread by its id
  async open(id) {
    ['modal-report-view', 'modal-topic', 'modal-case', 'modal-record'].forEach((m) => UI.close(m));
    this.list = await UI.api('threads').catch(() => this.list);
    const at = (this.list.find((x) => x.id === id) || {}).record;
    if (at) { Thread.need('record'); return Records.item(at, id); }
    const kind = this.kind(id);
    if (kind === 'topic') return Topics.open(id);
    if (kind === 'case') return Cases.open(id);
    Thread.need('report'); // the report modal's buttons are set up with its tab
    const r = Reports.list.find((x) => x.id === id) || (await UI.api('reports').catch(() => [])).find((x) => x.id === id);
    if (r) Reports.view(r); else UI.toast(`${id} is not in HQ`, 'error');
  },

  move(p) {
    if (!p) return;
    const kind = this.kind(p.id);
    const f = document.getElementById('move-form');
    f.reset();
    f.elements.id.value = p.id;
    document.getElementById('move-what').innerHTML = `<code>${UI.esc(p.id)}</code> · ${UI.esc(p.title || p.subject || '')}`;
    f.elements.to.innerHTML = ['topic', 'case', 'report'].filter((k) => k !== kind).map((k) => `<option value="${k}">${this.KIND[k][1]}</option>`).join('');
    document.getElementById('move-error').hidden = true;
    UI.open('modal-move');
  },

  async moveSave(e) {
    e.preventDefault();
    const f = e.target.elements;
    const error = document.getElementById('move-error');
    const button = document.getElementById('move-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const d = await UI.api('thread/move', { id: f.id.value, to: f.to.value, note: f.note.value });
      UI.close('modal-move');
      UI.toast(`${f.id.value} is now ${d.kind} ${d.to}`);
      await Promise.all([Topics.load(), Cases.load(), Reports.load()].map((x) => Promise.resolve(x).catch(() => {})));
      await this.open(d.to);
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('move-form').addEventListener('submit', (e) => this.moveSave(e));
    const of = { topic: () => Topics.reading, case: () => Cases.reading, report: () => Reports.reading };
    Object.keys(of).forEach((k) => document.getElementById(`${k}-view-move`).addEventListener('click', () => this.move(of[k]())));
  },
};

/* ============================================================
 * RECORDS — Thread → Record: threads that left their tabs (api/records). A record = a summary (Markdown, usually an
 * agent's: write_record) + the threads in it, each kept in full (api/record?id=&item=); restore puts one (or all) back
 * with its own id (api/record/restore); an empty record is gone.
 * ============================================================ */
const Records = {
  list: [],
  q: '',
  label: '',
  reading: null,
  item_: null,

  async load() {
    try { [this.list] = await Promise.all([UI.api('records'), Labels.list.length ? null : Labels.load()]); } catch (err) { this.list = []; UI.toast(err.message, 'error'); }
    Labels.filter('record-label', this);
    this.paint();
  },

  paint() {
    document.getElementById('n-record').textContent = this.list.length;
    const q = this.q.toLowerCase();
    const rows = this.list.filter((r) => (!this.label || (r.labels || []).includes(this.label)) && (!q || `${r.id} ${r.title} ${r.summary} ${r.items.map((x) => x.id + ' ' + x.title).join(' ')}`.toLowerCase().includes(q)));
    document.getElementById('record-count').textContent = `${rows.length} record(s)`;
    document.getElementById('records').innerHTML = rows.length ? `<div class="hq-card hq-table-card"><table class="hq-table"><thead><tr><th>Record</th><th>Threads</th><th>By</th><th>Updated</th></tr></thead><tbody>${rows.map((r) => `
      <tr data-record="${UI.esc(r.id)}" class="hq-click">
        <td><b>${UI.esc(r.title)}</b><br><code>${UI.esc(r.id)}</code> ${Labels.pills(r.labels || [])} <small class="hq-muted">${UI.esc(r.summary.replace(/[#*`>\-]/g, '').slice(0, 140))}</small></td>
        <td>${r.items.map((x) => Rel.chip({ ...x, record: '' })).join(' ')}</td>
        <td>${UI.esc(r.byName || r.by)}</td>
        <td><small class="hq-muted">${UI.when(r.updatedAt)}</small></td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="hq-empty"><b>${this.list.length ? 'Nothing matches' : 'No records yet'}</b>Threads that are dealt with go into a record: a summary of their context, each one kept in full.</div>`;
  },

  async open(id) {
    let r;
    try { r = await UI.api('record?id=' + encodeURIComponent(id)); } catch (err) { return UI.toast(err.message, 'error'); }
    this.reading = r;
    document.getElementById('record-view-title').textContent = r.title;
    if (!Labels.list.length) await Labels.load();
    document.getElementById('record-view-meta').innerHTML = `${Labels.pills(r.labels || [])} <code>${UI.esc(r.id)}</code> · by ${UI.esc(r.byName || r.by)} · ${UI.when(r.createdAt)}${r.updatedAt !== r.createdAt ? ' · updated ' + UI.when(r.updatedAt) : ''}`;
    const body = document.getElementById('record-view-body');
    if (r.summary) Markdown.render(body, r.summary); else body.innerHTML = '<span class="hq-muted">No summary yet: an agent writes it (write_record), or Edit.</span>';
    document.getElementById('record-items-head').textContent = `In it (${r.items.length})`;
    document.getElementById('record-items').innerHTML = `<ul class="hq-people">${r.items.map((x) => `
      <li>${Rel.chip({ ...x, record: '' })}<span><b>${UI.esc(x.title)}</b> <small class="hq-muted">${UI.esc(x.state)} · ${UI.esc(x.authorName || x.author)} · ${UI.when(x.createdAt)}</small></span>
        <span class="hq-row hq-push"><button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-item="${UI.esc(x.id)}"><i class="bx bx-show"></i> Open</button>
        <button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-restore="${UI.esc(x.id)}"><i class="bx bx-undo"></i> Restore</button></span></li>`).join('')}</ul>`;
    UI.open('modal-record');
  },

  // one thread of a record in full: its text, comments, log
  async item(rc, id) {
    let p;
    try { p = await UI.api(`record?id=${encodeURIComponent(rc)}&item=${encodeURIComponent(id)}`); } catch (err) { return UI.toast(err.message, 'error'); }
    this.item_ = p;
    document.getElementById('record-item-title').textContent = p.title || p.subject || id;
    document.getElementById('record-item-meta').innerHTML = `<code>${UI.esc(id)}</code> ${UI.esc(p.kind)} · in <a href="#" data-open-record="${UI.esc(rc)}"><code>${UI.esc(rc)}</code></a> · ${UI.esc(p.state)} · by ${UI.esc(p.authorName)} · ${UI.when(p.createdAt)}${(p.relevance || []).length ? ' · relevance ' + p.relevance.map((x) => Rel.chip({ id: x, kind: Rel.kind(x) })).join('') : ''}`;
    const body = document.getElementById('record-item-body');
    const text = p.body ?? p.description ?? '';
    if (text) Markdown.render(body, text); else body.innerHTML = '<span class="hq-muted">No description.</span>';
    const notes = p.discussion || p.comments || [];
    document.getElementById('record-item-comments-head').textContent = notes.length ? `Comments (${notes.length})` : 'Comments';
    document.getElementById('record-item-comments').innerHTML = notes.map((c) => `
      <div class="hq-rcomment"><div><div class="hq-rcomment-head"><b>${UI.esc(c.by === 'OWNER' ? 'HQ' : c.by)}</b><small class="hq-muted">${UI.when(c.createdAt)}</small></div><div class="hq-md hq-rcomment-md"></div></div></div>`).join('') || '<small class="hq-muted">No comments.</small>';
    document.querySelectorAll('#record-item-comments .hq-rcomment-md').forEach((el, i) => Markdown.render(el, notes[i].text || ''));
    document.getElementById('record-item-log').innerHTML = (p.log || []).map((l) => `<li><small class="hq-muted">${UI.when(l.at)}</small> <b>${UI.esc(l.action || '')}</b> <small>${UI.esc(l.by === 'OWNER' ? 'HQ' : l.by || '')}${l.note ? ' · ' + UI.esc(l.note) : ''}</small></li>`).join('') || '<li class="hq-muted">No log.</li>';
    UI.open('modal-record-item');
  },

  async restore(rc, ids) {
    const what = ids.length ? ids.join(', ') : 'every thread of ' + rc;
    if (!await UI.confirm('Restore?', `${UI.esc(what)} goes back to its tab with its own id${ids.length ? '' : '; the record is then gone'}.`, 'Restore')) return;
    try {
      const d = await UI.api('record/restore', { id: rc, ids });
      UI.toast(`Restored: ${d.restored.join(', ') || 'nothing'}`);
      (d.errors || []).forEach((e) => UI.toast(e, 'error'));
      ['modal-record-item', 'modal-record'].forEach((m) => UI.close(m));
      await Promise.all([this.load(), Topics.load(), Cases.load(), Reports.load()].map((x) => Promise.resolve(x).catch(() => {})));
      if (d.record) await this.open(d.record);
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  async edit(r) {
    const f = document.getElementById('record-form');
    f.reset();
    f.elements.id.value = r ? r.id : '';
    f.elements.title.value = r ? r.title : '';
    f.elements.summary.value = r ? r.summary : '';
    if (!Labels.list.length) await Labels.load();
    Labels.picks('record-labels', r ? r.labels || [] : []);
    document.getElementById('record-form-title').textContent = r ? `Edit ${r.id}` : 'New Record';
    document.getElementById('record-error').hidden = true;
    await Rel.pick('record-pick', [], '', true);
    UI.close('modal-record');
    UI.open('modal-record-form');
  },

  async save(e) {
    e.preventDefault();
    const f = e.target.elements;
    const error = document.getElementById('record-error');
    const button = document.getElementById('record-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const r = await UI.api('record', { id: f.id.value, title: f.title.value, summary: f.summary.value, labels: Labels.read('record-labels'), ids: Rel.read('record-pick'), with_related: f.with_related.checked });
      UI.close('modal-record-form');
      UI.toast(`Record ${r.id} saved`);
      await Promise.all([this.load(), Topics.load(), Cases.load(), Reports.load()].map((x) => Promise.resolve(x).catch(() => {})));
      await this.open(r.id);
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('record-search').addEventListener('input', (e) => { this.q = e.target.value.trim(); this.paint(); });
    document.getElementById('record-new').addEventListener('click', () => this.edit(null));
    document.getElementById('record-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('record-labels').addEventListener('click', (e) => { const b = e.target.closest('[data-label]'); if (b) b.classList.toggle('on'); });
    document.getElementById('record-label').addEventListener('change', (e) => { this.label = e.target.value; this.paint(); });
    document.getElementById('record-edit').addEventListener('click', () => this.edit(this.reading));
    document.getElementById('record-restore-all').addEventListener('click', () => this.restore(this.reading.id, []));
    document.getElementById('record-item-restore').addEventListener('click', () => this.restore(this.item_.record, [this.item_.id]));
    document.getElementById('records').addEventListener('click', (e) => {
      if (e.target.closest('[data-thread]')) return;
      const tr = e.target.closest('[data-record]');
      if (tr) this.open(tr.dataset.record);
    });
    document.getElementById('record-items').addEventListener('click', (e) => {
      const o = e.target.closest('[data-item]');
      if (o) return this.item(this.reading.id, o.dataset.item);
      const b = e.target.closest('[data-restore]');
      if (b) this.restore(this.reading.id, [b.dataset.restore]);
    });
    document.getElementById('record-item-meta').addEventListener('click', (e) => {
      const a = e.target.closest('[data-open-record]');
      if (!a) return;
      e.preventDefault();
      UI.close('modal-record-item');
      this.open(a.dataset.openRecord);
    });
    this.load();
  },
};

const Topics = {
  list: [],
  state: 'open',
  label: '', // '' every label, else a Label id
  mention: '', // '' every topic, else only the ones that mention this HQ id
  q: '',
  layout: 'card',
  reading: null,
  STATES: { draft: ['Draft', 'warn'], open: ['Open', 'info'], done: ['Done', 'ok'] },
  ACTIONS: { created: 'posted it', revised: 'revised it', edited: 'edited', linked: 'linked it to GitHub', state: 'marked it', labels: 'changed the labels', assignees: 'changed the assignees', mentions: 'changed the mentions' },

  chip(state) {
    const [name, cls] = this.STATES[state] || this.STATES[['posted', 'closed'].includes(state) ? 'done' : 'open'];
    return `<span class="hq-chip ${cls}">${name}</span>`;
  },

  async load() {
    try {
      [this.list] = await Promise.all([UI.api('topics'), Labels.load(), Profiles.list.length ? null : UI.api('profiles').then((l) => { Profiles.list = l; }).catch(() => {})]);
      this.paintLabels();
      this.paint();
    } catch (err) {
      document.getElementById('topics').innerHTML = UI.boxed(`<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`);
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const base = this.list.filter((p) => (!this.label || (p.labels || []).includes(this.label)) && (!this.mention || (p.mentions || []).includes(this.mention)) && (!q || [p.id, p.title, p.body, p.authorName, p.author].join(' ').toLowerCase().includes(q)));
    document.getElementById('n-hq').textContent = this.list.filter((p) => p.state === 'open').length;
    ['draft', 'open', 'done'].forEach((s) => { document.getElementById('n-' + s).textContent = base.filter((p) => p.state === s).length; });
    const rows = base.filter((p) => this.state === 'all' || p.state === this.state);
    UI.viewTabs('topic-view', this.layout);
    const box = document.getElementById('topics');
    // Kanban: every state at once (the columns), so the state tabs step aside
    document.getElementById('topic-state').hidden = this.layout === 'kanban';
    if (this.layout === 'kanban') {
      box.innerHTML = Kanban.board(Object.entries(this.STATES).map(([s, [n, c]]) => [s, n, c]), base, (p) => Kanban.card(p, {
        title: p.title, by: p.author, name: p.authorName, photo: p.authorPhoto, tags: Labels.pills(p.labels || []),
        count: `<small title="Reports"><i class="bx bx-file"></i> ${p.comments}</small>`,
      }), 'No topics');
      return;
    }
    if (!rows.length) {
      box.innerHTML = UI.boxed(`<div class="hq-empty">${this.list.length ? 'Nothing here.' : '<b>No topics yet</b>Click New Topic: an idea for HQ and its agents. Agents open theirs with <code>write_topic</code>.'}</div>`);
      return;
    }
    const text = (s) => String(s || '').replace(/[#>*_`|~-]+/g, ' ').replace(/\s+/g, ' ').trim();
    // the buttons sit on the card, like the reports: read, log, done / open again, edit, delete
    const buttons = (p) => `
          <button type="button" class="hq-icon-btn" data-act="read" title="Read"><i class="bx bx-book-open"></i></button>
          <button type="button" class="hq-icon-btn" data-act="log" title="Log"><i class="bx bx-history"></i></button>
          <button type="button" class="hq-icon-btn" data-act="done" title="${this.next(p)[1]}"><i class="bx ${this.next(p)[2]}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    const foot = (p) => `${p.state !== 'open' ? this.chip(p.state) + ' ' : ''}<small class="hq-muted" title="Reports"><i class="bx bx-file"></i> ${p.comments}</small>`;
    if (this.layout === 'card') {
      box.innerHTML = `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((p) => `
        <div size="w:1/4" class="hq-pcard-cell" data-id="${UI.esc(p.id)}">
          <article class="hq-pcard hq-rcard hq-rcard-still">
            ${Card.art(p.author, p.authorName, p.authorPhoto)}
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code><small class="hq-muted">${UI.when(p.createdAt)}</small></div>
            </div>
            <b class="hq-rcard-subject">${UI.esc(p.title)}</b>
            ${(p.labels || []).length ? `<div class="hq-tags">${Labels.pills(p.labels)}</div>` : ''}
            ${this.mentions(p)}${Assign.chips(p)}
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(text(p.body)) || '<span class="hq-muted">No text yet.</span>'}</p>
            <div flex="a:middle j:between" class="hq-pcard-foot"><div class="hq-tags">${foot(p)}</div><div class="hq-actions">${buttons(p)}</div></div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    box.innerHTML = UI.boxed(`<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Topic</th><th>By</th><th>Status</th><th>Reports</th><th>Updated</th><th></th></tr></thead><tbody>${rows.map((p) => `
      <tr data-id="${UI.esc(p.id)}">
        <td><a href="#" data-act="read"><b>${UI.esc(p.title)}</b></a><small><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code> ${Labels.pills(p.labels)}</small>${this.mentions(p)}</td>
        <td><div class="hq-who">${Card.chip(p.author, p.authorName, p.authorPhoto)}<span>${UI.esc(p.authorName)}</span></div></td>
        <td>${this.chip(p.state)}</td>
        <td>${p.comments}</td>
        <td>${UI.when(p.updatedAt)}</td>
        <td class="hq-actions">${buttons(p)}</td>
      </tr>`).join('')}</tbody></table></div>`);
  },

  // the label filter (the labels of Dataset) and the mention filter (the agents)
  paintLabels() {
    const sel = document.getElementById('topic-label');
    sel.innerHTML = '<option value="">Every label</option>' + Labels.list.map((l) => `<option value="${UI.esc(l.id)}">${UI.esc(l.name)}</option>`).join('');
    sel.value = Labels.list.some((l) => l.id === this.label) ? this.label : '';
    this.label = sel.value;
    const who = document.getElementById('topic-mention');
    who.innerHTML = '<option value="">Every mention</option>' + Profiles.list.map((p) => `<option value="${UI.esc(p.hqId)}">@${UI.esc(p.name)}</option>`).join('');
    who.value = Profiles.list.some((p) => p.hqId === this.mention) ? this.mention : '';
    this.mention = who.value;
  },

  // the agents a topic calls in: small round photos
  mentions(p) {
    return (p.mentionNames || []).length ? `<div class="hq-tags hq-mentions" title="Mentions"><i class="bx bx-at hq-muted"></i>${p.mentionNames.map((m) => Card.chip(m.id, m.name, m.photo)).join('')}</div>` : '';
  },

  // the form's mentions: every agent, the called-in ones lit; a click calls in or lets go
  formMentions(on) {
    document.getElementById('topic-mentions').innerHTML = Profiles.list.length ? Profiles.list.map((p) => `
      <button type="button" class="hq-member-pick${on.includes(p.hqId) ? ' on' : ''}" data-hq="${UI.esc(p.hqId)}">${Profiles.avatar(p)}<span><b>${UI.esc(p.name)}</b><small>${UI.esc(p.hqId)} · ${UI.esc(p.roleName)}</small></span></button>`).join('')
      : '<small class="hq-muted">No profiles yet.</small>';
  },

  // the form's labels: every label as a pill, the pinned ones lit; a click pins or unpins
  formLabels(on) {
    const box = document.getElementById('topic-labels');
    box.innerHTML = Labels.list.length ? Labels.list.map((l) => `<button type="button" class="hq-label-pick${on.includes(l.id) ? ' on' : ''}" data-label="${UI.esc(l.id)}">${Labels.pill(l.id)}</button>`).join('')
      : '<small class="hq-muted">No labels yet: add them in Dataset → Label.</small>';
  },

  /* ---------- the form ---------- */
  async edit(p) {
    const form = document.getElementById('topic-form');
    form.reset();
    const f = form.elements;
    f.id.value = p ? p.id : '';
    f.title.value = p ? p.title : '';
    f.body.value = p ? p.body : '';
    if (!Labels.list.length) await Labels.load();
    this.formLabels(p ? p.labels || [] : []);
    if (!Profiles.list.length) Profiles.list = await UI.api('profiles').catch(() => []);
    this.formMentions(p ? p.mentions || [] : []);
    Assign.pick('topic-assignees', p ? p.assignees || [] : []);
    await Rel.pick('topic-relevance', p ? p.relevance || [] : [], p ? p.id : '');
    document.getElementById('topic-note-box').hidden = !p;
    document.getElementById('topic-state-box').hidden = !!p;
    f.state.value = 'open';
    this.mdTab('write');
    document.getElementById('topic-form-title').textContent = p ? `Edit ${p.id}` : 'New Topic';
    document.getElementById('topic-form-id').textContent = p ? `by ${p.authorName} · the change is logged` : 'You sign it as HQ.';
    document.getElementById('topic-form-error').hidden = true;
    UI.open('modal-topic-form');
  },

  mdTab(tab) {
    const f = document.getElementById('topic-form').elements;
    const preview = document.getElementById('topic-md-preview');
    document.querySelectorAll('#topic-md-tabs button').forEach((b) => b.classList.toggle('active', b.dataset.md === tab));
    f.body.hidden = tab === 'preview';
    preview.hidden = tab !== 'preview';
    if (tab === 'preview') {
      if (f.body.value.trim()) Markdown.render(preview, f.body.value);
      else preview.innerHTML = '<span class="hq-muted">Nothing to preview yet.</span>';
    }
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('topic-form').elements;
    const error = document.getElementById('topic-form-error');
    const button = document.getElementById('topic-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const labels = [...document.querySelectorAll('#topic-labels .hq-label-pick.on')].map((b) => b.dataset.label);
      const mentions = [...document.querySelectorAll('#topic-mentions .hq-member-pick.on')].map((b) => b.dataset.hq);
      const p = await UI.api('topic', { id: f.id.value, title: f.title.value, body: f.body.value, labels, mentions, assignees: Assign.read('topic-assignees'), relevance: Rel.read('topic-relevance'), note: f.note.value, ...(f.id.value ? {} : { state: f.state.value }) });
      UI.close('modal-topic-form');
      UI.toast(`${p.id} saved`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  /* ---------- the detail: the topic, the agents' reports on it, who took part; the log has its own modal ---------- */
  async open(id) {
    let p;
    try { p = await UI.api('topic?id=' + encodeURIComponent(id)); } catch (err) { return UI.toast(err.message, 'error'); }
    this.reading = p;
    document.getElementById('topic-view-title').textContent = p.title;
    if (!Labels.list.length) await Labels.load();
    document.getElementById('topic-view-meta').innerHTML = `${Labels.pills(p.labels)} <code>${UI.esc(p.id)}</code> · posted ${UI.when(p.createdAt)}${p.updatedAt !== p.createdAt ? ' · changed ' + UI.when(p.updatedAt) : ''}`;
    const body = document.getElementById('topic-view-body');
    if (p.body) Markdown.render(body, p.body); else body.innerHTML = '<span class="hq-muted">No description yet.</span>';
    const cases = p.cases || [];
    document.getElementById('topic-view-cases-count').textContent = `· ${cases.length}`;
    document.getElementById('topic-cases').innerHTML = cases.length ? cases.map((c) => `
      <a href="#" class="hq-treport hq-tcase" data-case="${UI.esc(c.id)}"><div class="hq-treport-head">${Card.chip(c.author, c.authorName, c.authorPhoto)}<b>${UI.esc(c.title)}</b><code>${UI.esc(c.id)}</code>${Topics.chip(c.state)}<small class="hq-muted">${c.comments} report${c.comments === 1 ? '' : 's'} · ${UI.when(c.updatedAt)}</small></div></a>`).join('')
      : '<div class="hq-empty hq-empty-sm">No related cases yet. Open one with New Case; agents with <code>write_case</code> + <code>relevance</code>.</div>';
    document.getElementById('topic-view-count').textContent = `· ${p.thread.length}`;
    const thread = document.getElementById('topic-thread');
    thread.innerHTML = p.thread.length ? p.thread.map((r) => `
      <article class="hq-treport" data-id="${UI.esc(r.id)}">
        <div class="hq-treport-head">${Card.chip(r.profile, r.profileName, r.photo)}<b>${UI.esc(r.profileName || r.profile)}</b><code>${UI.esc(r.id)}</code><small class="hq-muted">${UI.when(r.createdAt)}</small></div>
        ${r.subject && r.subject !== 'Re: ' + p.title ? `<div class="hq-treport-subject">${UI.esc(r.subject)}</div>` : ''}
        <div class="hq-md hq-treport-md"></div>
      </article>`).join('') : '<div class="hq-empty hq-empty-sm">No related reports yet. Agents relate theirs with <code>send_report</code> + <code>relevance</code>.</div>';
    thread.querySelectorAll('.hq-treport').forEach((el, i) => Markdown.render(el.querySelector('.hq-treport-md'), p.thread[i].description));
    Discussion.paint('topic', p);
    this.side(p);
    UI.open('modal-topic');
  },

  side(p) {
    const took = {};
    p.thread.forEach((r) => { (took[r.profile] ||= { r, n: 0 }).n++; });
    const people = Object.values(took).map(({ r, n }) => `
      <li>${Card.chip(r.profile, r.profileName, r.photo)}<b>${UI.esc(r.profileName || r.profile)}</b><small class="hq-muted">${n} report${n === 1 ? '' : 's'}</small></li>`).join('');
    document.getElementById('topic-view-side').innerHTML = `
      <small class="hq-label">Posted by</small>
      <div class="hq-who">${Card.chip(p.author, p.authorName, p.authorPhoto)}<div><b>${UI.esc(p.authorName)}</b>${p.author !== 'OWNER' ? `<small><code>${UI.esc(p.author)}</code></small>` : ''}</div></div>
      ${Assign.list(p)}
      ${(p.mentionNames || []).length ? `<small class="hq-label">Mentions</small>
      <ul class="hq-people">${p.mentionNames.map((m) => `<li>${Card.chip(m.id, m.name, m.photo)}<b>${UI.esc(m.name)}</b><small class="hq-muted">${(p.readBy || {})[m.id] ? 'read it' : 'not read yet'}</small></li>`).join('')}</ul>` : ''}
      ${Rel.side(p)}
      <small class="hq-label">Participants</small>
      ${people ? `<ul class="hq-people">${people}</ul>` : '<small class="hq-muted">No agent has reported yet.</small>'}
      <small class="hq-label">Status</small>
      <div class="hq-row">${this.chip(p.state)}</div>`;
    document.getElementById('topic-view-state').innerHTML = `<i class="bx ${this.next(p)[2]}"></i> ${this.next(p)[1]}`;
  },
  // the log of a topic: its own modal (the Log button of the detail)
  log(p) {
    document.getElementById('topic-log-meta').innerHTML = `<code>${UI.esc(p.id)}</code> · ${UI.esc(p.title)}`;
    document.getElementById('topic-log').innerHTML = [...p.log].reverse().map((l) => `
      <li>
        <small class="hq-muted">${UI.when(l.at)}</small>
        <div><b>${UI.esc(l.byName)}</b> ${this.ACTIONS[l.action] || UI.esc(l.action)}${l.action === 'state' ? ` ${this.chip(l.from)} → ${this.chip(l.to)}` : ''}${l.fields ? ` (${UI.esc(l.fields.join(', '))})` : ''}</div>
        ${l.note ? `<q>${UI.esc(l.note)}</q>` : ''}
        ${l.before ? `<details><summary>The text before</summary><b>${UI.esc(l.before.title)}</b><pre class="hq-pre">${UI.esc(l.before.body || '(no text)')}</pre></details>` : ''}
      </li>`).join('') || '<li>No changes yet.</li>';
    UI.open('modal-topic-log');
  },

  // the next state of a topic: draft → open (publish), open → done, done → open again (its reports open again too)
  next(p) {
    return { draft: ['open', 'Publish', 'bx-send'], open: ['done', 'Mark done', 'bx-check-circle'], done: ['open', 'Open again', 'bx-undo'] }[p.state] || ['done', 'Mark done', 'bx-check-circle'];
  },

  // from a card, a row or the detail
  async toggle(p) {
    const state = this.next(p)[0];
    try {
      await UI.api('topic', { id: p.id, state });
      UI.toast(`${p.id}: ${this.STATES[state][0]}`);
      await this.load();
      if (this.reading && this.reading.id === p.id && document.getElementById('modal-topic').classList.contains('open')) await this.open(p.id);
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  async remove(p) {
    if (!await UI.confirm('Delete the topic?', `<b>${UI.esc(p.title)}</b> is removed; its related cases and reports stay. To only finish it, mark it done.`, 'Delete')) return;
    try { await UI.api('topic?id=' + encodeURIComponent(p.id), undefined, 'DELETE'); UI.toast(`${p.id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
  },

  // the modal works on every page (a report's topic opens here too)
  modal() {
    document.getElementById('topic-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('topic-md-tabs').addEventListener('click', (e) => { const b = e.target.closest('[data-md]'); if (b) this.mdTab(b.dataset.md); });
    document.getElementById('topic-labels').addEventListener('click', (e) => { const b = e.target.closest('[data-label]'); if (b) b.classList.toggle('on'); });
    document.getElementById('topic-mentions').addEventListener('click', (e) => { const b = e.target.closest('[data-hq]'); if (b) b.classList.toggle('on'); });
    document.getElementById('topic-view-state').addEventListener('click', () => this.toggle(this.reading));
    Discussion.bind('topic', this);
  },
  init() {
    document.getElementById('topic-new').addEventListener('click', () => this.edit(null));
    document.getElementById('topic-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('topic-label').addEventListener('change', (e) => { this.label = e.target.value; this.paint(); });
    document.getElementById('topic-mention').addEventListener('change', (e) => { this.mention = e.target.value; this.paint(); });
    document.getElementById('topic-state').addEventListener('click', (e) => {
      const b = e.target.closest('[data-state]');
      if (!b) return;
      this.state = b.dataset.state;
      document.querySelectorAll('#topic-state button').forEach((x) => x.classList.toggle('active', x === b));
      this.paint();
    });
    UI.views('topic-view', 'hq-topic-view', this, 'kanban');
    Kanban.bind(document.getElementById('topics'), (id, state) => Kanban.move('topic', this.list, id, state, () => this.load()));
    document.getElementById('topics').addEventListener('click', (e) => {
      if (e.target.closest('[data-card]')) return; // the photo opens the profile card
      const b = e.target.closest('[data-act]');
      if (!b) return;
      e.preventDefault();
      const p = this.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (!p) return;
      const act = b.dataset.act;
      if (act === 'read') return this.open(p.id);
      if (act === 'log') return this.log(p);
      if (act === 'done') return this.toggle(p);
      if (act === 'edit') return this.edit(p);
      if (act === 'delete') return this.remove(p);
    });
    this.load();
  },
};

/* ============================================================
 * CASES — Topic → Case → Report: a case is opened on a topic (Thread → Case; GET api/cases, GET/POST/DELETE api/case; MCP write_case);
 * the same frame as a topic (draft → open → done, labels, mentions, log); its reports = reports with case
 * ============================================================ */

const Cases = {
  list: [],
  topics: [], // the topics, for the topic filter and the form
  topic: '', // '' every topic, else only the cases related to this TP id
  state: 'open',
  label: '', // '' every label, else a Label id
  mention: '', // '' every case, else only the ones that mention this HQ id
  q: '',
  layout: 'card',
  reading: null,
  STATES: { draft: ['Draft', 'warn'], open: ['Open', 'info'], done: ['Done', 'ok'] },
  ACTIONS: { created: 'posted it', revised: 'revised it', edited: 'edited', linked: 'linked it to GitHub', state: 'marked it', labels: 'changed the labels', assignees: 'changed the assignees', mentions: 'changed the mentions' },

  chip(state) {
    const [name, cls] = this.STATES[state] || this.STATES[['posted', 'closed'].includes(state) ? 'done' : 'open'];
    return `<span class="hq-chip ${cls}">${name}</span>`;
  },

  async load() {
    try {
      [this.list, this.topics] = await Promise.all([UI.api('cases'), UI.api('topics'), Labels.load(), Profiles.list.length ? null : UI.api('profiles').then((l) => { Profiles.list = l; }).catch(() => {})]);
      this.paintLabels();
      this.paint();
    } catch (err) {
      document.getElementById('cases').innerHTML = UI.boxed(`<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`);
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const base = this.list.filter((p) => (!this.topic || (p.related || []).some((x) => x.id === this.topic)) && (!this.label || (p.labels || []).includes(this.label)) && (!this.mention || (p.mentions || []).includes(this.mention)) && (!q || [p.id, p.title, p.body, p.authorName, p.author, p.topic, p.topicTitle].join(' ').toLowerCase().includes(q)));
    document.getElementById('n-case').textContent = this.list.filter((p) => p.state === 'open').length;
    ['draft', 'open', 'done'].forEach((s) => { document.getElementById('n-case-' + s).textContent = base.filter((p) => p.state === s).length; });
    const rows = base.filter((p) => this.state === 'all' || p.state === this.state);
    UI.viewTabs('case-view', this.layout);
    const box = document.getElementById('cases');
    document.getElementById('case-state').hidden = this.layout === 'kanban';
    if (this.layout === 'kanban') {
      box.innerHTML = Kanban.board(Object.entries(this.STATES).map(([s, [n, c]]) => [s, n, c]), base, (p) => Kanban.card(p, {
        title: p.title, by: p.author, name: p.authorName, photo: p.authorPhoto, extra: this.topicChip(p), tags: Labels.pills(p.labels || []),
        count: `<small title="Reports"><i class="bx bx-file"></i> ${p.comments}</small>`,
      }), 'No cases');
      return;
    }
    if (!rows.length) {
      box.innerHTML = UI.boxed(`<div class="hq-empty">${this.list.length ? 'Nothing here.' : '<b>No cases yet</b>Click New Case: a piece of work on a topic. Agents open theirs with <code>write_case</code>.'}</div>`);
      return;
    }
    const text = (s) => String(s || '').replace(/[#>*_`|~-]+/g, ' ').replace(/\s+/g, ' ').trim();
    // the buttons sit on the card, like the reports: read, log, done / open again, edit, delete
    const buttons = (p) => `
          <button type="button" class="hq-icon-btn" data-act="read" title="Read"><i class="bx bx-book-open"></i></button>
          <button type="button" class="hq-icon-btn" data-act="log" title="Log"><i class="bx bx-history"></i></button>
          <button type="button" class="hq-icon-btn" data-act="done" title="${this.next(p)[1]}"><i class="bx ${this.next(p)[2]}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    const foot = (p) => `${p.state !== 'open' ? this.chip(p.state) + ' ' : ''}<small class="hq-muted" title="Reports"><i class="bx bx-file"></i> ${p.comments}</small>`;
    if (this.layout === 'card') {
      box.innerHTML = `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((p) => `
        <div size="w:1/4" class="hq-pcard-cell" data-id="${UI.esc(p.id)}">
          <article class="hq-pcard hq-rcard hq-rcard-still">
            ${Card.art(p.author, p.authorName, p.authorPhoto)}
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><div class="hq-rcard-id"><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code>${this.topicChip(p)}</div><small class="hq-muted">${UI.when(p.createdAt)}</small></div>
            </div>
            <b class="hq-rcard-subject">${UI.esc(p.title)}</b>
            ${(p.labels || []).length ? `<div class="hq-tags">${Labels.pills(p.labels)}</div>` : ''}
            ${this.mentions(p)}${Assign.chips(p)}
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(text(p.body)) || '<span class="hq-muted">No text yet.</span>'}</p>
            <div flex="a:middle j:between" class="hq-pcard-foot"><div class="hq-tags">${foot(p)}</div><div class="hq-actions">${buttons(p)}</div></div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    box.innerHTML = UI.boxed(`<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Case</th><th>Topic</th><th>By</th><th>Status</th><th>Reports</th><th>Updated</th><th></th></tr></thead><tbody>${rows.map((p) => `
      <tr data-id="${UI.esc(p.id)}">
        <td><a href="#" data-act="read"><b>${UI.esc(p.title)}</b></a><small><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code> ${Labels.pills(p.labels)}</small>${this.mentions(p)}</td>
        <td>${this.topicChip(p)}</td>
        <td><div class="hq-who">${Card.chip(p.author, p.authorName, p.authorPhoto)}<span>${UI.esc(p.authorName)}</span></div></td>
        <td>${this.chip(p.state)}</td>
        <td>${p.comments}</td>
        <td>${UI.when(p.updatedAt)}</td>
        <td class="hq-actions">${buttons(p)}</td>
      </tr>`).join('')}</tbody></table></div>`);
  },

  // the first topic a case relates to: a chip that opens the topic (every related one: Rel.chips)
  topicChip(p) {
    return p.topic ? `<a href="#" class="hq-chip info hq-topic-link" data-topic="${UI.esc(p.topic)}" title="${UI.esc(p.topicTitle || p.topic)}"><i class="bx bx-building"></i> ${UI.esc(p.topic)}</a>` : '';
  },

  // the topic filter (the topics), the label filter (the labels of Dataset) and the mention filter (the agents)
  paintLabels() {
    const top = document.getElementById('case-topic');
    top.innerHTML = '<option value="">Every topic</option>' + this.topics.map((t) => `<option value="${UI.esc(t.id)}">${UI.esc(t.id)} · ${UI.esc(t.title)}</option>`).join('');
    top.value = this.topics.some((t) => t.id === this.topic) ? this.topic : '';
    this.topic = top.value;
    const sel = document.getElementById('case-label');
    sel.innerHTML = '<option value="">Every label</option>' + Labels.list.map((l) => `<option value="${UI.esc(l.id)}">${UI.esc(l.name)}</option>`).join('');
    sel.value = Labels.list.some((l) => l.id === this.label) ? this.label : '';
    this.label = sel.value;
    const who = document.getElementById('case-mention');
    who.innerHTML = '<option value="">Every mention</option>' + Profiles.list.map((p) => `<option value="${UI.esc(p.hqId)}">@${UI.esc(p.name)}</option>`).join('');
    who.value = Profiles.list.some((p) => p.hqId === this.mention) ? this.mention : '';
    this.mention = who.value;
  },

  // the agents a case calls in: small round photos
  mentions(p) {
    return (p.mentionNames || []).length ? `<div class="hq-tags hq-mentions" title="Mentions"><i class="bx bx-at hq-muted"></i>${p.mentionNames.map((m) => Card.chip(m.id, m.name, m.photo)).join('')}</div>` : '';
  },

  // the form's mentions: every agent, the called-in ones lit; a click calls in or lets go
  formMentions(on) {
    document.getElementById('case-mentions').innerHTML = Profiles.list.length ? Profiles.list.map((p) => `
      <button type="button" class="hq-member-pick${on.includes(p.hqId) ? ' on' : ''}" data-hq="${UI.esc(p.hqId)}">${Profiles.avatar(p)}<span><b>${UI.esc(p.name)}</b><small>${UI.esc(p.hqId)} · ${UI.esc(p.roleName)}</small></span></button>`).join('')
      : '<small class="hq-muted">No profiles yet.</small>';
  },

  // the form's labels: every label as a pill, the pinned ones lit; a click pins or unpins
  formLabels(on) {
    const box = document.getElementById('case-labels');
    box.innerHTML = Labels.list.length ? Labels.list.map((l) => `<button type="button" class="hq-label-pick${on.includes(l.id) ? ' on' : ''}" data-label="${UI.esc(l.id)}">${Labels.pill(l.id)}</button>`).join('')
      : '<small class="hq-muted">No labels yet: add them in Dataset → Label.</small>';
  },

  /* ---------- the form ---------- */
  async edit(p, topic = '') {
    const form = document.getElementById('case-form');
    form.reset();
    const f = form.elements;
    f.id.value = p ? p.id : '';
    f.title.value = p ? p.title : '';
    f.body.value = p ? p.body : '';
    if (!Labels.list.length) await Labels.load();
    this.formLabels(p ? p.labels || [] : []);
    if (!Profiles.list.length) Profiles.list = await UI.api('profiles').catch(() => []);
    this.formMentions(p ? p.mentions || [] : []);
    Assign.pick('case-assignees', p ? p.assignees || [] : []);
    await Rel.pick('case-relevance', p ? p.relevance || [] : [topic || this.topic].filter(Boolean), p ? p.id : '');
    document.getElementById('case-note-box').hidden = !p;
    document.getElementById('case-state-box').hidden = !!p;
    f.state.value = 'open';
    this.mdTab('write');
    document.getElementById('case-form-title').textContent = p ? `Edit ${p.id}` : 'New Case';
    document.getElementById('case-form-id').textContent = p ? `by ${p.authorName} · the change is logged` : 'You sign it as HQ.';
    document.getElementById('case-form-error').hidden = true;
    UI.open('modal-case-form');
  },

  mdTab(tab) {
    const f = document.getElementById('case-form').elements;
    const preview = document.getElementById('case-md-preview');
    document.querySelectorAll('#case-md-tabs button').forEach((b) => b.classList.toggle('active', b.dataset.md === tab));
    f.body.hidden = tab === 'preview';
    preview.hidden = tab !== 'preview';
    if (tab === 'preview') {
      if (f.body.value.trim()) Markdown.render(preview, f.body.value);
      else preview.innerHTML = '<span class="hq-muted">Nothing to preview yet.</span>';
    }
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('case-form').elements;
    const error = document.getElementById('case-form-error');
    const button = document.getElementById('case-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const labels = [...document.querySelectorAll('#case-labels .hq-label-pick.on')].map((b) => b.dataset.label);
      const mentions = [...document.querySelectorAll('#case-mentions .hq-member-pick.on')].map((b) => b.dataset.hq);
      const p = await UI.api('case', { id: f.id.value, title: f.title.value, body: f.body.value, labels, mentions, assignees: Assign.read('case-assignees'), relevance: Rel.read('case-relevance'), note: f.note.value, ...(f.id.value ? {} : { state: f.state.value }) });
      UI.close('modal-case-form');
      UI.toast(`${p.id} saved`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  /* ---------- the detail: the case (on its topic), the agents' reports on it, who took part; the log has its own modal ---------- */
  async open(id) {
    let p;
    try { p = await UI.api('case?id=' + encodeURIComponent(id)); } catch (err) { return UI.toast(err.message, 'error'); }
    this.reading = p;
    document.getElementById('case-view-title').textContent = p.title;
    if (!Labels.list.length) await Labels.load();
    document.getElementById('case-view-meta').innerHTML = `${Labels.pills(p.labels)} <code>${UI.esc(p.id)}</code> ${Rel.chips(p)} · opened ${UI.when(p.createdAt)}${p.updatedAt !== p.createdAt ? ' · changed ' + UI.when(p.updatedAt) : ''}`;
    const body = document.getElementById('case-view-body');
    if (p.body) Markdown.render(body, p.body); else body.innerHTML = '<span class="hq-muted">No description yet.</span>';
    document.getElementById('case-view-count').textContent = `· ${p.thread.length}`;
    const thread = document.getElementById('case-thread');
    thread.innerHTML = p.thread.length ? p.thread.map((r) => `
      <article class="hq-treport" data-id="${UI.esc(r.id)}">
        <div class="hq-treport-head">${Card.chip(r.profile, r.profileName, r.photo)}<b>${UI.esc(r.profileName || r.profile)}</b><code>${UI.esc(r.id)}</code><small class="hq-muted">${UI.when(r.createdAt)}</small>${this.mentions(r)}</div>
        ${r.subject && r.subject !== 'Re: ' + p.title ? `<div class="hq-treport-subject">${UI.esc(r.subject)}</div>` : ''}
        <div class="hq-md hq-treport-md"></div>
      </article>`).join('') : '<div class="hq-empty hq-empty-sm">No related reports yet. Agents relate theirs with <code>send_report</code> + <code>relevance</code>.</div>';
    thread.querySelectorAll('.hq-treport').forEach((el, i) => Markdown.render(el.querySelector('.hq-treport-md'), p.thread[i].description));
    Discussion.paint('case', p);
    this.side(p);
    UI.open('modal-case');
  },

  side(p) {
    const took = {};
    p.thread.forEach((r) => { (took[r.profile] ||= { r, n: 0 }).n++; });
    const people = Object.values(took).map(({ r, n }) => `
      <li>${Card.chip(r.profile, r.profileName, r.photo)}<b>${UI.esc(r.profileName || r.profile)}</b><small class="hq-muted">${n} report${n === 1 ? '' : 's'}</small></li>`).join('');
    document.getElementById('case-view-side').innerHTML = `
      <small class="hq-label">Posted by</small>
      <div class="hq-who">${Card.chip(p.author, p.authorName, p.authorPhoto)}<div><b>${UI.esc(p.authorName)}</b>${p.author !== 'OWNER' ? `<small><code>${UI.esc(p.author)}</code></small>` : ''}</div></div>
      ${Assign.list(p)}
      ${(p.mentionNames || []).length ? `<small class="hq-label">Mentions</small>
      <ul class="hq-people">${p.mentionNames.map((m) => `<li>${Card.chip(m.id, m.name, m.photo)}<b>${UI.esc(m.name)}</b><small class="hq-muted">${(p.readBy || {})[m.id] ? 'read it' : 'not read yet'}</small></li>`).join('')}</ul>` : ''}
      ${Rel.side(p)}
      <small class="hq-label">Participants</small>
      ${people ? `<ul class="hq-people">${people}</ul>` : '<small class="hq-muted">No agent has reported yet.</small>'}
      <small class="hq-label">Status</small>
      <div class="hq-row">${this.chip(p.state)}</div>`;
    document.getElementById('case-view-state').innerHTML = `<i class="bx ${this.next(p)[2]}"></i> ${this.next(p)[1]}`;
  },
  // the log of a case: its own modal (the Log button of the detail)
  log(p) {
    document.getElementById('case-log-meta').innerHTML = `<code>${UI.esc(p.id)}</code> · ${UI.esc(p.title)}`;
    document.getElementById('case-log').innerHTML = [...p.log].reverse().map((l) => `
      <li>
        <small class="hq-muted">${UI.when(l.at)}</small>
        <div><b>${UI.esc(l.byName)}</b> ${this.ACTIONS[l.action] || UI.esc(l.action)}${l.action === 'state' ? ` ${this.chip(l.from)} → ${this.chip(l.to)}` : ''}${l.fields ? ` (${UI.esc(l.fields.join(', '))})` : ''}</div>
        ${l.note ? `<q>${UI.esc(l.note)}</q>` : ''}
        ${l.before ? `<details><summary>The text before</summary><b>${UI.esc(l.before.title)}</b><pre class="hq-pre">${UI.esc(l.before.body || '(no text)')}</pre></details>` : ''}
      </li>`).join('') || '<li>No changes yet.</li>';
    UI.open('modal-case-log');
  },

  // the next state of a case: draft → open (publish), open → done, done → open again (its reports open again too)
  next(p) {
    return { draft: ['open', 'Publish', 'bx-send'], open: ['done', 'Mark done', 'bx-check-circle'], done: ['open', 'Open again', 'bx-undo'] }[p.state] || ['done', 'Mark done', 'bx-check-circle'];
  },

  // from a card, a row or the detail
  async toggle(p) {
    const state = this.next(p)[0];
    try {
      await UI.api('case', { id: p.id, state });
      UI.toast(`${p.id}: ${this.STATES[state][0]}`);
      await this.load();
      if (this.reading && this.reading.id === p.id && document.getElementById('modal-case').classList.contains('open')) await this.open(p.id);
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  async remove(p) {
    if (!await UI.confirm('Delete the case?', `<b>${UI.esc(p.title)}</b> is removed; its related cases and reports stay. To only finish it, mark it done.`, 'Delete')) return;
    try { await UI.api('case?id=' + encodeURIComponent(p.id), undefined, 'DELETE'); UI.toast(`${p.id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
  },

  // the modal works on every page (a report's case opens here too)
  modal() {
    document.getElementById('case-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('case-md-tabs').addEventListener('click', (e) => { const b = e.target.closest('[data-md]'); if (b) this.mdTab(b.dataset.md); });
    document.getElementById('case-labels').addEventListener('click', (e) => { const b = e.target.closest('[data-label]'); if (b) b.classList.toggle('on'); });
    document.getElementById('case-mentions').addEventListener('click', (e) => { const b = e.target.closest('[data-hq]'); if (b) b.classList.toggle('on'); });
    document.getElementById('case-view-state').addEventListener('click', () => this.toggle(this.reading));
    Discussion.bind('case', this);
  },
  init() {
    document.getElementById('case-new').addEventListener('click', () => this.edit(null));
    document.getElementById('case-topic').addEventListener('change', (e) => { this.topic = e.target.value; this.paint(); });
    document.getElementById('case-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('case-label').addEventListener('change', (e) => { this.label = e.target.value; this.paint(); });
    document.getElementById('case-mention').addEventListener('change', (e) => { this.mention = e.target.value; this.paint(); });
    document.getElementById('case-state').addEventListener('click', (e) => {
      const b = e.target.closest('[data-state]');
      if (!b) return;
      this.state = b.dataset.state;
      document.querySelectorAll('#case-state button').forEach((x) => x.classList.toggle('active', x === b));
      this.paint();
    });
    UI.views('case-view', 'hq-case-view', this, 'kanban');
    Kanban.bind(document.getElementById('cases'), (id, state) => Kanban.move('case', this.list, id, state, () => this.load()));
    document.getElementById('cases').addEventListener('click', (e) => {
      if (e.target.closest('[data-card], [data-topic]')) return; // the photo opens the profile card, the topic chip its topic
      const b = e.target.closest('[data-act]');
      if (!b) return;
      e.preventDefault();
      const p = this.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (!p) return;
      const act = b.dataset.act;
      if (act === 'read') return this.open(p.id);
      if (act === 'log') return this.log(p);
      if (act === 'done') return this.toggle(p);
      if (act === 'edit') return this.edit(p);
      if (act === 'delete') return this.remove(p);
    });
    this.load();
  },
};

/* ============================================================
 * REPORTS — what the agents report: profile, subject, description (GET api/reports, POST/DELETE api/report; MCP send_report)
 * ============================================================ */

const Reports = {
  list: [],
  state: 'open', // draft | open | done | all (like the topics)
  kind: '', // '' every report, none = on no topic, any = on a topic
  layout: 'card', // card | table (UI.views; not "view": that is the detail)
  profiles: null,
  profile: '',
  label: '',
  q: '',

  // the profiles, for the selects (loaded once per page)
  async profileList() {
    if (!this.profiles) this.profiles = await UI.api('profiles').catch(() => []);
    return this.profiles;
  },

  async profileOptions(select, empty) {
    const list = await this.profileList();
    select.innerHTML = `<option value="">${UI.esc(empty)}</option>` + list.map((p) => `<option value="${UI.esc(p.hqId)}">${UI.esc(p.name)} · ${UI.esc(p.hqId)}</option>`).join('');
  },

  async load() {
    try {
      [this.list] = await Promise.all([UI.api('reports'), Labels.list.length ? null : Labels.load()]);
      Labels.filter('report-label', this);
      this.paint();
      const want = decodeURIComponent((location.hash.match(/^#report-(.+)$/) || [])[1] || '');
      const r = want && this.list.find((x) => x.id === want);
      if (r) { history.replaceState(null, '', location.pathname); this.view(r); }
    } catch (err) {
      document.getElementById('reports').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const base = this.list.filter((r) => (!this.profile || r.profile === this.profile) && (!this.label || (r.labels || []).includes(this.label)) && (!this.kind || (this.kind === 'case') === !!r.case) && (!q || [r.id, r.subject, r.description, r.profileName, r.profile, r.topic, r.case].join(' ').toLowerCase().includes(q)));
    ['draft', 'open', 'done'].forEach((s) => { document.getElementById('n-report-' + s).textContent = base.filter((r) => r.state === s).length; });
    const rows = base.filter((r) => this.state === 'all' || r.state === this.state);
    document.getElementById('report-count').textContent = `${rows.length} of ${this.list.length}`;
    document.getElementById('nav-reports').textContent = this.list.length || '';
    UI.viewTabs('report-view', this.layout);
    document.getElementById('report-state').hidden = this.layout === 'kanban';
    if (this.layout === 'kanban') {
      document.getElementById('report-count').textContent = `${base.length} of ${this.list.length}`;
      const on = (r) => r.case
        ? `<a href="#" class="hq-chip info hq-topic-link" data-case="${UI.esc(r.case)}" title="A report on this case"><i class="bx bx-briefcase"></i> ${UI.esc(r.case)}</a>`
        : r.topic ? `<a href="#" class="hq-chip info hq-topic-link" data-topic="${UI.esc(r.topic)}" title="A report on this topic"><i class="bx bx-message-bubble-dots"></i> ${UI.esc(r.topic)}</a>` : '';
      document.getElementById('reports').innerHTML = Kanban.board([['draft', 'Draft', 'warn'], ['open', 'Open', 'info'], ['done', 'Done', 'ok']], base, (r) => Kanban.card(r, {
        title: r.subject, by: r.profile, name: r.profileName, photo: r.photo, extra: on(r), tags: Labels.pills(r.labels || []),
        count: (r.comments || []).length ? `<small title="Comments"><i class="bx bx-message"></i> ${r.comments.length}</small>` : '',
      }), 'No reports');
      return;
    }
    // the next state: draft → open (publish), open → done, done → open again
    const next = (r) => ({ draft: ['Publish', 'bx-send'], done: ['Open it again', 'bx-undo'] }[r.state] || ['Mark done', 'bx-check-circle']);
    const close = (r) => `<button type="button" class="hq-icon-btn" data-act="state" title="${next(r)[0]}"><i class="bx ${next(r)[1]}"></i></button>`;
    const buttons = (r) => `
          <button type="button" class="hq-icon-btn" data-act="read" title="Read"><i class="bx bx-book-open"></i></button>
          ${close(r)}
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    if (rows.length && this.layout === 'card') {
      // cards, four per row (Exura: flex wrap + size w:1/4; two, then one on smaller screens): a summary only; a click opens the detail
      const box = document.getElementById('reports');
      box.innerHTML = `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((r) => `
        <div size="w:1/4" class="hq-pcard-cell" data-id="${UI.esc(r.id)}">
          <article class="hq-pcard hq-rcard hq-rcard-still">
            <button type="button" class="hq-rcard-art" data-card="${UI.esc(r.profile)}" title="${UI.esc(r.profileName || r.profile)}"><img src="${UI.esc(Photo.src(r.photo || Profiles.NOPHOTO))}" alt="" loading="lazy" referrerpolicy="no-referrer"></button>
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><div class="hq-rcard-id"><code data-copy="${UI.esc(r.id)}" title="Copy the id">${UI.esc(r.id)}</code>${r.state !== 'open' ? Topics.chip(r.state) : ''}</div></div>
            </div>
            <b class="hq-rcard-subject">${UI.esc(r.subject)}</b>
            ${(r.labels || []).length ? `<div class="hq-tags">${Labels.pills(r.labels)}</div>` : ''}
            <small class="hq-muted hq-rcard-when">${UI.when(r.createdAt)}</small>
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(r.description.replace(/[#>*_`|~-]+/g, ' ').replace(/\s+/g, ' ').trim())}</p>
            <div flex="a:middle j:between" class="hq-pcard-foot"><div>${r.case ? `<a href="#" class="hq-chip info hq-topic-link hq-rcard-topic" data-case="${UI.esc(r.case)}" title="A report on this case (topic ${UI.esc(r.topic)})"><i class="bx bx-briefcase"></i> ${UI.esc(r.case)}</a>` : r.topic ? `<a href="#" class="hq-chip info hq-topic-link hq-rcard-topic" data-topic="${UI.esc(r.topic)}" title="A report on this topic"><i class="bx bx-message-bubble-dots"></i> ${UI.esc(r.topic)}</a>` : ''}${(r.mentionNames || []).length ? ' ' + Cases.mentions(r) : ''}${(r.comments || []).length ? ` <span class="hq-rcard-comments" title="Comments"><i class="bx bx-message"></i> ${r.comments.length}</span>` : ''}</div><div class="hq-actions">${buttons(r)}</div></div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    document.getElementById('reports').innerHTML = UI.boxed(rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Profile</th><th>Subject</th><th>Sent</th><th></th></tr></thead><tbody>${rows.map((r) => `
      <tr data-id="${UI.esc(r.id)}">
        <td><div class="hq-who">${Profiles.avatar(r)}<div><a href="#" data-card="${UI.esc(r.profile)}"><b>${UI.esc(r.profileName || 'Unknown profile')}</b></a><small><code>${UI.esc(r.profile)}</code></small></div></div></td>
        <td><a href="#" data-act="read"><b>${UI.esc(r.subject)}</b></a><small class="hq-clip"><code data-copy="${UI.esc(r.id)}" title="Copy the id">${UI.esc(r.id)}</code> ${Labels.pills(r.labels || [])}${r.case ? ` · on <a href="#" data-case="${UI.esc(r.case)}">${UI.esc(r.case)}</a>` : ''}${r.topic ? ` · topic <a href="#" data-topic="${UI.esc(r.topic)}">${UI.esc(r.topic)}</a>` : ''} · ${UI.esc(r.description)}</small></td>
        <td>${UI.when(r.createdAt)}${r.state !== 'open' ? ' ' + Topics.chip(r.state) : ''}</td>
        <td class="hq-actions">
          ${close(r)}
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="hq-empty">${this.list.length ? 'Nothing matches.' : '<b>No reports yet</b>Agents send theirs with <code>send_report</code>, or click New Report.'}</div>`);
  },

  async edit(r) {
    const form = document.getElementById('report-form');
    form.reset();
    const f = form.elements;
    if (!Profiles.list.length) Profiles.list = await UI.api('profiles').catch(() => []);
    Assign.pick('report-assignees', r ? r.assignees || [] : [], false);
    if (!Labels.list.length) await Labels.load();
    Labels.picks('report-labels', r ? r.labels || [] : []);
    document.getElementById('report-mentions').innerHTML = Profiles.list.map((p) => `<button type="button" class="hq-member-pick${r && (r.mentions || []).includes(p.hqId) ? ' on' : ''}" data-hq="${UI.esc(p.hqId)}">${Profiles.avatar(p)}<span><b>${UI.esc(p.name)}</b><small>${UI.esc(p.hqId)}</small></span></button>`).join('') || '<small class="hq-muted">No profiles yet.</small>';
    f.id.value = r ? r.id : '';
    document.getElementById('report-form-from').innerHTML = r && r.profile !== 'OWNER' ? `${UI.esc(r.profileName || r.profile)} <code>${UI.esc(r.profile)}</code> (you edit an agent's report; it stays theirs)` : 'HQ (you). Agents send their own with <code>send_report</code>.';
    await Rel.pick('report-relevance', r ? r.relevance || [] : [], r ? r.id : '');
    document.getElementById('report-state-box').hidden = !!r; // a new one: open or draft; an existing one moves with its state button
    f.subject.value = r ? r.subject : '';
    f.description.value = r ? r.description : '';
    this.mdTab('write');
    document.getElementById('report-form-title').textContent = r ? `Report ${r.id}` : 'New Report';
    document.getElementById('report-form-id').textContent = r ? `sent ${UI.when(r.createdAt)}${r.updatedAt !== r.createdAt ? ' · edited ' + UI.when(r.updatedAt) : ''}` : '';
    document.getElementById('report-form-error').hidden = true;
    UI.open('modal-report');
  },

  // the form's Write | Preview tabs: Preview shows the description as Markdown
  mdTab(tab) {
    const f = document.getElementById('report-form').elements;
    const preview = document.getElementById('report-md-preview');
    document.querySelectorAll('#report-md-tabs button').forEach((b) => b.classList.toggle('active', b.dataset.md === tab));
    f.description.hidden = tab === 'preview';
    preview.hidden = tab !== 'preview';
    if (tab === 'preview') {
      if (f.description.value.trim()) Markdown.render(preview, f.description.value);
      else preview.innerHTML = '<span class="hq-muted">Nothing to preview yet.</span>';
    }
  },

  // read a report: the description as Markdown (a Raw button shows the text)
  view(r) {
    this.reading = r;
    document.getElementById('report-view-title').textContent = r.subject;
    document.getElementById('report-view-meta').innerHTML = `${Labels.pills(r.labels || [])} <code>${UI.esc(r.id)}</code> ${Rel.chips(r)}${(r.mentionNames || []).length ? ' · ' + Cases.mentions(r) : ''}${(r.assigneeNames || []).length ? ' · ' + Assign.chips(r) : ''} · sent ${UI.when(r.createdAt)}${r.updatedAt && r.updatedAt !== r.createdAt ? ' · edited ' + UI.when(r.updatedAt) : ''}`;
    const body = document.getElementById('report-view-body');
    body.dataset.raw = '';
    Markdown.render(body, r.description);
    this.agent(r);
    this.comments(r);
    const form = document.getElementById('report-comment-form');
    form.reset();
    document.getElementById('report-comment-error').hidden = true;
    document.getElementById('report-comment-words').textContent = '';
    UI.open('modal-report-view');
  },

  // the comments under a report: who (a chip), when, the text; the owner deletes one
  comments(r) {
    const list = r.comments || [];
    document.getElementById('report-comments-head').textContent = list.length ? `Comments (${list.length})` : 'Comments';
    document.getElementById('report-comments').innerHTML = list.map((c) => `
      <div class="hq-rcomment" data-comment="${UI.esc(c.id)}">
        ${Card.chip(c.by, c.byName, c.byPhoto)}
        <div><div class="hq-rcomment-head"><b>${UI.esc(c.byName || c.by)}</b><code>${UI.esc(c.id)}</code><small class="hq-muted">${UI.when(c.createdAt)}</small></div><div class="hq-md hq-rcomment-md"></div></div>
        <button type="button" class="hq-icon-btn danger" data-uncomment="${UI.esc(c.id)}" title="Delete the comment"><i class="bx bx-trash"></i></button>
      </div>`).join('') || '<small class="hq-muted">No comments yet.</small>';
    // the text of each comment as Markdown, as the report itself (plain text while the libraries load or when they cannot)
    document.querySelectorAll('#report-comments .hq-rcomment-md').forEach((el, i) => Markdown.render(el, list[i].text));
  },

  // a report changed (a comment): keep the list and the open view in step
  swap(r) {
    const i = this.list.findIndex((x) => x.id === r.id);
    if (i >= 0) this.list[i] = r;
    this.reading = r;
    this.comments(r);
    if (document.querySelector('.hq-page[data-page="reports"]:not([hidden])')) this.paint();
  },

  // the agent who sent it, beside the report: photo, persona, HQ ID, role, status, capability, its other reports
  async agent(r) {
    const box = document.getElementById('report-view-agent');
    const mine = this.list.filter((x) => x.profile === r.profile).length;
    const head = (p) => `
      <small class="hq-label">Reported by</small>
      <button type="button" class="hq-rview-photo" data-card="${UI.esc(r.profile)}" title="Open the profile card">${Profiles.avatar(p || r, 'hq-avatar-xl')}</button>`;
    box.innerHTML = head(null) + `<b>${UI.esc(r.profileName || 'Unknown profile')}</b><code>${UI.esc(r.profile)}</code>`;
    if (r.profile === 'OWNER') { box.innerHTML = `<small class="hq-label">Written by</small>${Profiles.avatar({ photo: '/assets/brand/headquarters.svg' }, 'hq-avatar-xl')}<b>HQ</b><small class="hq-muted">You, from the dashboard.</small>`; return; }
    const p = (await this.profileList()).find((x) => x.hqId === r.profile);
    if (this.reading !== r) return; // another report was opened meanwhile
    if (!p) {
      box.innerHTML = head(null) + `<b>${UI.esc(r.profileName || 'Unknown profile')}</b><code>${UI.esc(r.profile)}</code><small class="hq-muted">This profile is no longer in HQ.</small>`;
      return;
    }
    box.innerHTML = head(p) + `
      <b>${UI.esc(p.name)}</b>
      <code data-copy="${UI.esc(p.hqId)}" title="Copy the id">${UI.esc(p.hqId)}</code>
      <div class="hq-rview-role">${UI.esc(p.roleName)}${p.roleTitle ? `<small class="hq-muted">${UI.esc(p.roleTitle)}</small>` : ''}</div>
      <div class="hq-tags">${Profiles.status(p)}</div>
      ${p.commitment || p.capability ? `<p class="hq-rview-cap" title="${UI.esc(p.commitment || p.capability)}">${UI.esc(p.commitment || p.capability)}</p>` : ''}
      <small class="hq-muted">${mine} report${mine === 1 ? '' : 's'} in HQ${p.client && p.client.name ? ' · ' + UI.esc(p.client.name) : ''}</small>
      <div class="hq-row hq-rview-acts">
        <button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-card="${UI.esc(p.hqId)}"><i class="bx bx-user-id-card"></i> Profile card</button>
        ${mine > 1 ? `<button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-only="${UI.esc(p.hqId)}"><i class="bx bx-filter"></i> Its reports</button>` : ''}
      </div>`;
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('report-form').elements;
    const error = document.getElementById('report-form-error');
    const button = document.getElementById('report-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const mentions = [...document.querySelectorAll('#report-mentions .hq-member-pick.on')].map((b) => b.dataset.hq);
      const r = await UI.api('report', { id: f.id.value, relevance: Rel.read('report-relevance'), labels: Labels.read('report-labels'), mentions, assignees: Assign.read('report-assignees'), subject: f.subject.value, description: f.description.value, ...(f.id.value ? {} : { state: f.state.value }) });
      UI.close('modal-report');
      UI.toast(`Report ${r.id} saved`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  async init() {
    document.getElementById('report-new').addEventListener('click', () => this.edit(null));
    document.getElementById('report-view-edit').addEventListener('click', () => { UI.close('modal-report-view'); this.edit(this.reading); });
    const cform = document.getElementById('report-comment-form');
    const words = (t) => (t.trim().match(/\S+/g) || []).length;
    cform.elements.text.addEventListener('input', () => {
      const n = words(cform.elements.text.value);
      const el = document.getElementById('report-comment-words');
      el.textContent = n ? `${n} / 300 words` : '';
      el.style.color = n > 300 ? 'var(--hq-danger)' : '';
    });
    cform.addEventListener('submit', async (e) => {
      e.preventDefault();
      const button = cform.querySelector('[type="submit"]');
      const error = document.getElementById('report-comment-error');
      error.hidden = true;
      UI.busy(button, true);
      try {
        this.swap(await UI.api('report/comment', { id: this.reading.id, text: cform.elements.text.value }));
        cform.reset();
        document.getElementById('report-comment-words').textContent = '';
      } catch (err) { error.textContent = err.message; error.hidden = false; }
      UI.busy(button, false);
    });
    document.getElementById('report-comments').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-uncomment]');
      if (!b) return;
      if (!await UI.confirm('Delete the comment?', `<b>${UI.esc(b.dataset.uncomment)}</b> is removed from ${UI.esc(this.reading.id)}.`, 'Delete')) return;
      try {
        this.swap(await UI.api(`report/comment?id=${encodeURIComponent(this.reading.id)}&comment=${encodeURIComponent(b.dataset.uncomment)}`, undefined, 'DELETE'));
      } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('report-view-raw').addEventListener('click', () => {
      const body = document.getElementById('report-view-body');
      body.dataset.raw = body.dataset.raw ? '' : '1';
      if (body.dataset.raw) body.innerHTML = `<pre class="hq-pre">${UI.esc(this.reading.description)}</pre>`; else Markdown.render(body, this.reading.description);
    });
    document.getElementById('report-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('report-mentions').addEventListener('click', (e) => { const b = e.target.closest('[data-hq]'); if (b) b.classList.toggle('on'); });
    document.getElementById('report-labels').addEventListener('click', (e) => { const b = e.target.closest('[data-label]'); if (b) b.classList.toggle('on'); });
    document.getElementById('report-label').addEventListener('change', (e) => { this.label = e.target.value; this.paint(); });
    document.getElementById('report-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    UI.views('report-view', 'hq-report-view', this, 'kanban');
    Kanban.bind(document.getElementById('reports'), (id, state) => Kanban.move('report', this.list, id, state, () => this.load()));
    document.getElementById('report-view-agent').addEventListener('click', (e) => {
      const b = e.target.closest('[data-only]');
      if (!b) return;
      UI.close('modal-report-view');
      this.profile = b.dataset.only;
      document.getElementById('report-profile').value = this.profile;
      this.paint();
    });
    document.getElementById('report-md-tabs').addEventListener('click', (e) => { const b = e.target.closest('[data-md]'); if (b) this.mdTab(b.dataset.md); });
    const select = document.getElementById('report-profile');
    select.addEventListener('change', () => { this.profile = select.value; this.paint(); });
    document.getElementById('report-kind').addEventListener('change', (e) => { this.kind = e.target.value; this.paint(); });
    document.getElementById('report-state').addEventListener('click', (e) => {
      const b = e.target.closest('[data-state]');
      if (!b) return;
      this.state = b.dataset.state;
      document.querySelectorAll('#report-state button').forEach((x) => x.classList.toggle('active', x === b));
      this.paint();
    });
    document.getElementById('reports').addEventListener('click', async (e) => {
      if (e.target.closest('[data-card], [data-topic], [data-case]')) return; // the photo opens the profile card, the chips their topic / case
      const b = e.target.closest('[data-act]');
      if (!b) return;
      e.preventDefault();
      const r = this.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (!r) return;
      if (b.dataset.act === 'read') return this.view(r);
      if (b.dataset.act === 'state') {
        const state = r.state === 'open' ? 'done' : 'open'; // draft → open (publish), open → done, done → open
        try { await UI.api('report', { id: r.id, state }); UI.toast(`${r.id}: ${state}`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
        return;
      }
      if (b.dataset.act !== 'delete') return this.edit(r);
      if (!await UI.confirm('Delete the report?', `<b>${UI.esc(r.subject)}</b> from ${UI.esc(r.profileName || r.profile)} is removed.`, 'Delete')) return;
      try { await UI.api('report?id=' + encodeURIComponent(r.id), undefined, 'DELETE'); UI.toast(`Report ${r.id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
    await this.profileOptions(select, 'Every profile');
    select.insertAdjacentHTML('beforeend', '<option value="OWNER">HQ</option>');
  },
};


/* ============================================================
 * THREAD — the /reports page: sub-tabs Topic | Case | Report | Record (?tab=); #report-… opens the Report tab
 * ============================================================ */

const Thread = {
  ready: false,
  bound: {}, // the tabs whose panel is set up (its listeners, once)
  fresh: {}, // the tabs loaded on this visit of the page
  PANES: { topic: () => Topics, case: () => Cases, report: () => Reports, record: () => Records },

  tab(name) {
    document.querySelectorAll('#thread-tab button').forEach((b) => b.classList.toggle('active', b.dataset.tab === name));
    document.getElementById('thread-topic').hidden = name !== 'topic';
    document.getElementById('thread-case').hidden = name !== 'case';
    document.getElementById('thread-report').hidden = name !== 'report';
    document.getElementById('thread-record').hidden = name !== 'record';
    localStorage.setItem('hq-thread-tab', name);
    this.show(name);
  },

  // only the tab shown loads (all four at once, the records too, made the page slow): set up the first time, loaded
  // again on each visit of the page
  show(name) {
    const pane = this.PANES[name]();
    if (!this.bound[name]) {
      this.bound[name] = this.fresh[name] = true;
      pane.init();
    } else if (!this.fresh[name]) {
      this.fresh[name] = true;
      pane.load();
    }
  },

  // a tab's panel set up (and loaded) before one of its modals opens from elsewhere (a thread chip)
  need(name) {
    if (!this.bound[name]) {
      this.bound[name] = this.fresh[name] = true;
      this.PANES[name]().init();
    }
  },

  // the tab counts without loading the tabs (GET api/threads/count); its sign = what the stores look like now
  async counts() {
    try {
      const d = await UI.api('threads/count');
      document.getElementById('n-hq').textContent = d.topic;
      document.getElementById('n-case').textContent = d.case;
      document.getElementById('n-record').textContent = d.record;
      return d.sign;
    } catch (err) { return ''; } // the counts wait for their tab
  },

  // auto update: every 5 s while the page is shown, the sign is asked; a change loads the tab shown again (the others
  // when they are opened). Only the list paints again, never an open modal or form; not while a card is dragged.
  INTERVAL: 5000,
  shown() {
    return !!document.querySelector('.hq-page[data-page="reports"]:not([hidden])');
  },

  watch() {
    if (!this.timer) this.timer = setInterval(() => this.poll(), this.INTERVAL);
  },

  async poll() {
    if (!this.shown()) { clearInterval(this.timer); this.timer = null; return; }
    if (document.hidden || this.polling || document.querySelector('.dragging')) return;
    this.polling = true;
    const sign = await this.counts();
    if (sign && this.sign && sign !== this.sign) {
      const tab = localStorage.getItem('hq-thread-tab') || 'topic';
      this.fresh = { [tab]: true };
      await Promise.resolve(this.PANES[tab]().load()).catch(() => {});
    }
    if (sign) this.sign = sign;
    this.polling = false;
  },

  init() {
    if (!this.ready) {
      this.ready = true;
      document.getElementById('thread-tab').addEventListener('click', (e) => { const b = e.target.closest('[data-tab]'); if (b) this.tab(b.dataset.tab); });
    }
    this.fresh = {};
    const want = new URLSearchParams(location.search).get('tab');
    this.tab(/^#report-/.test(location.hash) ? 'report' : ['topic', 'case', 'report', 'record'].includes(want) ? want : (localStorage.getItem('hq-thread-tab') || 'topic'));
    this.counts().then((sign) => { this.sign = sign; });
    this.watch();
  },
};


/* ============================================================
 * DATASET — the /dataset page: one tab per card (Role | Access | Workflow | Plugin | GitHub | Label | Faction), ?tab= or the last one;
 * each tab counts the rows its card's table shows
 * ============================================================ */

const Dataset = {
  TABS: ['role', 'access', 'workflow', 'plugin', 'github', 'label', 'faction'],

  tab(name) {
    if (!this.TABS.includes(name)) name = 'role';
    document.querySelectorAll('#dataset-tab [data-ds]').forEach((b) => b.classList.toggle('active', b.dataset.ds === name));
    const on = document.querySelector('#dataset-tab .active'), row = on.parentElement; // a narrow screen: slide the row to the chosen tab
    if (on.offsetLeft < row.scrollLeft || on.offsetLeft + on.offsetWidth > row.scrollLeft + row.clientWidth) row.scrollLeft = on.offsetLeft - 8;
    document.querySelectorAll('[data-ds-card]').forEach((c) => { c.hidden = c.dataset.dsCard !== name; });
    localStorage.setItem('hq-dataset-tab', name);
    const url = new URL(location.href);
    if (url.searchParams.get('tab') !== name) { url.searchParams.set('tab', name); history.replaceState(null, '', url.pathname + url.search + url.hash); }
  },

  // a tab's count: the rows of the first table in its card, kept up to date when the card paints again
  count(card) {
    const table = card.querySelector('.hq-table');
    document.getElementById('n-ds-' + card.dataset.dsCard).textContent = table && table.tBodies[0] ? table.tBodies[0].rows.length : 0;
  },

  init() {
    if (!this.ready) {
      this.ready = true;
      document.getElementById('dataset-tab').addEventListener('click', (e) => { const b = e.target.closest('[data-ds]'); if (b) this.tab(b.dataset.ds); });
      document.querySelectorAll('[data-ds-card]').forEach((card) => {
        new MutationObserver(() => this.count(card)).observe(card, { childList: true, subtree: true });
        this.count(card);
      });
    }
    this.tab(new URLSearchParams(location.search).get('tab') || localStorage.getItem('hq-dataset-tab') || 'role');
  },
};


/* ============================================================
 * SETUP — the GitHub Account (api/account), CRUD of the repos by link (POST/DELETE api/repo; the Account's repos: api/setup/github), the MCP address
 * ============================================================ */

/* ============================================================
 * CONSOLES — Setup → Console (api/console, this computer only): the parts (dashboard, Caddy, php -S, tunnel) and their
 * addresses, the start log polled by its byte offset (as Main-Frame), and the allowed commands (api/console/run)
 * ============================================================ */
const Consoles = {
  ready: false,
  next: 0,
  run: null,
  timer: null,

  visible() {
    return !!document.querySelector('.hq-page[data-page="setup"]:not([hidden])') && !document.hidden;
  },

  async load() {
    let d;
    try { d = await UI.api('console?since=' + this.next); } catch (err) {
      document.getElementById('console-state').textContent = err.message;
      document.getElementById('console-card').classList.add('hq-muted');
      return false;
    }
    const log = document.getElementById('console-log');
    const end = log.scrollTop + log.clientHeight >= log.scrollHeight - 8;
    if (d.reset || this.next === 0) log.textContent = '';
    log.textContent += d.log;
    if (log.textContent.length > 300000) log.textContent = log.textContent.slice(-200000);
    if (!log.textContent) log.textContent = 'Nothing yet: php cast start writes here.';
    if (end) log.scrollTop = log.scrollHeight;
    this.next = d.next;
    const parts = d.status.parts;
    const down = parts.filter((p) => p.up === false).length;
    document.getElementById('console-state').textContent = down ? `${down} part(s) down` : 'Running';
    document.getElementById('console-parts').innerHTML = parts.map((p) => `<span class="hq-chip ${p.up === true ? 'ok' : p.up === false ? 'bad' : 'draft'}" title="${UI.esc(p.detail)}"><i class="bx ${p.up === true ? 'bx-check' : p.up === false ? 'bx-x' : 'bx-minus'}"></i> ${UI.esc(p.name)} · ${UI.esc(p.detail)}</span>`).join('');
    document.getElementById('console-urls').innerHTML = d.status.urls.map((u) => `<small class="hq-muted">${UI.esc(u.label)}</small> <code data-copy="${UI.esc(u.url)}" title="Copy">${UI.esc(u.url)}</code>`).join(' ');
    const allow = document.getElementById('console-allow');
    if (!allow.children.length) {
      allow.innerHTML = d.status.allow.map((a) => `<button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-console-run="${UI.esc(a.name)}" title="${UI.esc(a.about)}"><i class="bx bx-play"></i> ${UI.esc(a.command)}</button>`).join('');
    }
    return true;
  },

  async start(name) {
    try {
      this.run = await UI.api('console/run', { name });
      const out = document.getElementById('console-out');
      out.hidden = false;
      out.textContent = `$ php cast ${this.run.args.join(' ')}\n`;
      out.dataset.next = '0';
      this.follow();
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  async follow() {
    if (!this.run) return;
    const out = document.getElementById('console-out');
    try {
      const r = await UI.api(`console/run?id=${encodeURIComponent(this.run.id)}&since=${out.dataset.next || 0}`);
      out.textContent += r.text;
      out.dataset.next = r.next;
      out.scrollTop = out.scrollHeight;
      if (r.state === 'running') return setTimeout(() => this.follow(), 700);
      out.textContent += `\n[${r.state}${r.code === null ? '' : ', exit code ' + r.code}]\n`;
      this.run = null;
    } catch (err) { out.textContent += `\n[${err.message}]\n`; this.run = null; }
  },

  init() {
    this.next = 0;
    this.load().then((ok) => {
      if (!ok || this.ready) return;
      this.ready = true;
      document.getElementById('console-allow').addEventListener('click', (e) => { const b = e.target.closest('[data-console-run]'); if (b) this.start(b.dataset.consoleRun); });
      document.getElementById('console-clear').addEventListener('click', async () => {
        try { await UI.api('console', undefined, 'DELETE'); this.next = 0; await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
      });
      this.timer = setInterval(() => { if (this.visible()) this.load(); }, 2000);
    });
  },
};

const Setup = {
  account: null,
  repos: [],
  suggest: null,

  async load() {
    try {
      const d = await UI.api('setup');
      this.account = d.account;
      this.repos = d.repos;
      this.paintAccount();
      this.paint();
    } catch (err) {
      document.getElementById('repos').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paintAccount() {
    const a = this.account;
    const f = document.getElementById('account-form').elements;
    f.token.value = '';
    f.token.placeholder = a.connected ? 'saved — paste to replace' : 'ghp_… or github_pat_…';
    document.getElementById('account-avatar').innerHTML = a.avatar ? `<img src="${UI.esc(a.avatar)}" alt="">` : '<i class="bx bxl-github"></i>';
    document.getElementById('account-login').textContent = a.connected ? (a.login || 'Token saved (not checked)') + (a.name ? ` · ${a.name}` : '') : 'Not connected';
    document.getElementById('account-note').textContent = a.connected
      ? `From ${a.source === 'git' ? 'git (php cast github)' : a.source === 'env' ? 'HQ_GITHUB_TOKEN' : 'a pasted token'}${a.checkedAt ? ' · checked ' + UI.when(a.checkedAt) : ''} · private repos, 5000 requests/hour.`
      : 'Public repos only, 60 requests/hour.';
    const link = document.getElementById('account-link');
    link.textContent = a.url ? a.url.replace('https://', '') : '';
    link.href = a.url || '#';
    document.getElementById('account-remove').hidden = !a.connected || a.source === 'env';
    document.getElementById('account-check').hidden = !a.connected;
  },
  paint() {
    document.getElementById('repo-count').textContent = this.repos.length ? `· ${this.repos.length}` : '';
    document.getElementById('repos').innerHTML = this.repos.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Repo</th><th>Owner</th><th>Note</th><th>Status</th><th>Updated</th><th></th></tr></thead><tbody>${this.repos.map((r) => `
      <tr data-id="${UI.esc(r.id)}">
        <td><a href="${UI.esc(r.url)}" target="_blank" rel="noopener"><b>${UI.esc(r.name)}</b></a><small>${UI.esc(r.url.replace('https://', ''))}</small></td>
        <td>${UI.esc(r.owner)}</td>
        <td>${UI.esc(r.note || '–')}</td>
        <td>${r.active ? '<span class="hq-chip ok">active</span>' : '<span class="hq-chip draft">inactive</span>'}</td>
        <td>${UI.when(r.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="toggle" title="${r.active ? 'Deactivate' : 'Activate'}"><i class="bx ${r.active ? 'bx-pause-circle' : 'bx-play-circle'}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="hq-empty"><b>No repos yet</b>Click Add Repo: paste a GitHub link, or pick one of the Account's repos.</div>`;
  },

  // the Account: connect a pasted token, check the saved one, or remove it
  async accountDo(what, button) {
    const error = document.getElementById('account-error');
    error.hidden = true;
    UI.busy(button, true);
    try {
      this.account = what === 'remove' ? await UI.api('account', undefined, 'DELETE')
        : await UI.api('account', what === 'check' ? { check: 1 } : { token: document.getElementById('account-form').elements.token.value });
      this.paintAccount();
      this.suggest = null;
      UI.toast(what === 'remove' ? 'Account removed' : what === 'check' ? 'Account checked' : 'Account connected');
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },
  // the repos the Account can see, to pick from (loaded once per page, again after the Account changes)
  async suggestions() {
    const note = document.getElementById('repo-suggest-note');
    if (!this.suggest) {
      document.getElementById('repo-pick').innerHTML = '';
      note.textContent = 'Fetching the Account\'s repos from GitHub…';
      try { this.suggest = await UI.api('setup/github'); } catch (err) { note.textContent = err.message; return; }
    }
    this.paintPick();
  },

  paintPick() {
    if (!this.suggest) return;
    const q = document.getElementById('repo-pick-q').value.trim().toLowerCase();
    const have = this.repos.map((r) => r.full.toLowerCase());
    const rows = this.suggest.filter((r) => !q || (r.full + ' ' + r.description).toLowerCase().includes(q));
    document.getElementById('repo-pick').innerHTML = rows.slice(0, 80).map((r) => {
      const added = have.includes(r.full.toLowerCase());
      return `<button type="button" class="hq-repo-pick-row" data-full="${UI.esc(r.full)}" ${added ? 'disabled' : ''}>
        <i class="bx ${r.private ? 'bx-lock' : 'bxl-github'}"></i>
        <span><b>${UI.esc(r.full)}</b>${r.description ? `<small>${UI.esc(r.description)}</small>` : ''}</span>
        ${added ? '<span class="hq-chip ok">added</span>' : ''}</button>`;
    }).join('') || '<div class="hq-muted hq-small">No repo matches.</div>';
    const free = this.suggest.filter((r) => !have.includes(r.full.toLowerCase())).length;
    document.getElementById('repo-suggest-note').textContent = `${this.suggest.length} repos on ${this.account && this.account.login ? this.account.login : 'the Account'} · ${free} not added yet${rows.length > 80 ? ' · search to see more' : ''}.`;
  },
  edit(r) {
    const form = document.getElementById('repo-form');
    form.reset();
    const f = form.elements;
    f.id.value = r ? r.id : '';
    f.name.value = r ? r.name : '';
    f.note.value = r ? r.note : '';
    f.active.checked = r ? r.active : true;
    document.getElementById('repo-form-title').textContent = r ? `Edit ${r.name}` : 'Add Repo';
    f.name.value = r ? r.url : '';
    document.getElementById('repo-form-id').textContent = r ? r.full : '';
    document.getElementById('repo-pick-box').hidden = !!r;
    document.getElementById('repo-pick-q').value = '';
    document.getElementById('repo-form-error').hidden = true;
    UI.open('modal-repo');
    if (!r) this.suggestions();
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('repo-form').elements;
    const error = document.getElementById('repo-form-error');
    const button = document.getElementById('repo-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const r = await UI.api('repo', { id: f.id.value, name: f.name.value, note: f.note.value, active: f.active.checked });
      UI.close('modal-repo');
      UI.toast(`${r.full} saved`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  async action(act, id, button) {
    const r = this.repos.find((x) => x.id === id);
    if (!r) return;
    if (act === 'edit') return this.edit(r);
    if (act === 'toggle') {
      UI.busy(button, true);
      try { await UI.api('repo', { id: r.id, active: !r.active }); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
      return;
    }
    if (act === 'delete') {
      if (!await UI.confirm('Delete the repo?', `<b>${UI.esc(r.full)}</b> is no longer collected into the Board's GitHub tab. The repo on GitHub is not touched.`, 'Delete')) return;
      UI.busy(button, true);
      try { await UI.api('repo?id=' + encodeURIComponent(r.id), undefined, 'DELETE'); UI.toast(`${r.full} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
    }
  },

  async connector() {
    const s = Status.data || await Status.load();
    if (!s) return;
    document.getElementById('mcp-url').textContent = s.mcp;
    document.getElementById('mcp-cli').textContent = `claude mcp add --transport http headquarters ${s.mcp}`;
  },

  // the GitHub repos: a card of Dataset (the Account stays in Setup)
  initRepos() {
    this.load();
    if (this.reposReady) return;
    this.reposReady = true;
    document.getElementById('repo-new').addEventListener('click', () => this.edit(null));
    document.getElementById('repo-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('repo-pick-q').addEventListener('input', () => this.paintPick());
    document.getElementById('repo-pick').addEventListener('click', (e) => {
      const b = e.target.closest('[data-full]');
      if (!b || b.disabled) return;
      document.getElementById('repo-form').elements.name.value = 'https://github.com/' + b.dataset.full;
      document.querySelectorAll('#repo-pick [data-full]').forEach((x) => x.classList.toggle('active', x === b));
    });
    document.getElementById('repos').addEventListener('click', (e) => {
      const b = e.target.closest('[data-act]');
      if (b) this.action(b.dataset.act, b.closest('tr').dataset.id, b);
    });
  },

  init() {
    document.getElementById('account-form').addEventListener('submit', (e) => { e.preventDefault(); this.accountDo('connect', document.getElementById('account-submit')); });
    document.getElementById('account-check').addEventListener('click', (e) => this.accountDo('check', e.currentTarget));
    document.getElementById('account-remove').addEventListener('click', async (e) => {
      const b = e.currentTarget;
      if (await UI.confirm('Remove the GitHub Account?', 'HQ forgets the token (git keeps its own). Private repos can no longer be read and the limit goes back to 60 requests/hour.', 'Remove')) this.accountDo('remove', b);
    });
    document.getElementById('mcp-copy').addEventListener('click', () => UI.copy(document.getElementById('mcp-url').textContent, 'Connector URL copied'));
    document.getElementById('push-toggle').addEventListener('click', () => Notify.togglePush());
    document.getElementById('push-test').addEventListener('click', async () => {
      try { const d = await UI.api('push/test', {}); UI.toast(`Sent to ${d.sent} browser(s)${d.dropped ? `, ${d.dropped} gone` : ''}`); Notify.browsers(d.browsers); } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('push-browsers').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-push-remove]');
      if (!b) return;
      try { const d = await UI.api('push/remove', { id: b.dataset.pushRemove }); Notify.browsers(d.browsers); } catch (err) { UI.toast(err.message, 'error'); }
    });
    Notify.paintPush();
    document.getElementById('app-install').addEventListener('click', () => App.install());
    App.paint();
    Backups.init();
    Passports.init();
    Consoles.init();
    this.connector();
    this.load();
  },
};


/* ============================================================
 * PROFILES — the agents of HQ (GET api/profiles): added here or made by the agent (MCP register).
 * HQ ID is made by HQ, Agent ID is the agent's id on its platform; photo = a link / SVG / base64 (photoInput), or a file
 * sent as multipart (POST api/profiles/<hqId>/photo).
 * ============================================================ */

/* ============================================================
 * SQUADS — groups of agents (GET api/squads): one wide card each, the members' photos as slanted slices (clip-path)
 * ============================================================ */

/*
 * MAIN-FRAME — the live room (core/MainFrame.php): GET api/main-frame?id=&since=N every 2 s while the page shows the open one;
 * tiles = the agents in it (like a meeting), the chat log = its lines (a small photo, name and role badges), the archive = every room.
 * The owner opens / closes it (POST api/main-frame/open|close) and deletes a closed one (DELETE api/main-frame?id=).
 */
const MainFrames = {
  ready: false,
  view: '', // '' = the open one; an MF- id = an archived one
  id: '',
  since: 0,
  lines: [],
  data: null,
  timer: null,

  async load() {
    try {
      const fresh = await UI.api(`main-frame?since=${this.since}` + (this.view ? `&id=${encodeURIComponent(this.view)}` : ''));
      const id = fresh.state ? fresh.state.id : '';
      if (id !== this.id) { // another room (opened, closed and opened again, or picked in the archive): read it from the start
        this.id = id;
        this.since = 0;
        this.lines = [];
        if (id) return this.load();
      }
      this.lines = this.lines.concat(fresh.lines);
      this.since = fresh.since;
      this.data = fresh;
      // paint only on a change (or every 10 s for "seen" and "speaking"): a selection in the log stays
      const s = fresh.state;
      const sig = [this.lines.length, s && s.id, s && s.open, s && Object.values(s.members).map((m) => m.by + (m.holding ? '*' : '')).join(), fresh.list.length, fresh.endsIn].join('|');
      if (sig === this.sig && Date.now() - (this.paintedAt || 0) < 10000) return;
      this.sig = sig;
      this.paintedAt = Date.now();
      this.paint();
    } catch (err) {
      document.getElementById('mf-log').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  // who is who: the open line's snapshot, then each join line
  people() {
    const who = {};
    this.lines.forEach((l) => {
      if (l.type === 'open') Object.entries(l.profiles || {}).forEach(([hq, p]) => { who[hq] = p; });
      if (l.type === 'join') who[l.by] = { name: l.name, role: l.role, photo: l.photo };
    });
    who.OWNER = { name: 'HQ', role: 'Owner', photo: '/assets/brand/headquarters.svg' };
    return who;
  },

  paint() {
    const s = this.data.state;
    const open = !!(s && s.open);
    const live = open && !this.view;
    document.getElementById('nav-main-frame').textContent = this.data.list.some((m) => m.open) ? '●' : '';
    // the head: Open / Close (only the open one, never an archived one)
    const toggle = document.getElementById('mf-toggle');
    toggle.innerHTML = this.view ? '<i class="bx bx-arrow-left"></i> Back to live' : (open ? '<i class="bx bx-stop-circle"></i> Close' : '<i class="bx bx-power"></i> Open');
    toggle.className = 'hq-btn ' + (open && !this.view ? 'hq-btn-ghost danger' : 'hq-btn-light');
    toggle.dataset.act = this.view ? 'live' : (open ? 'close' : 'open');
    // the title: typed before Open; an open one shows its own (changed: Enter)
    const title = document.getElementById('mf-title');
    title.hidden = !!this.view;
    if (document.activeElement !== title && open) title.value = s.title || '';
    if (!open && this.wasOpen) title.value = '';
    this.wasOpen = open;
    const invite = document.getElementById('mf-invite');
    invite.hidden = !open || !!this.view;
    invite.dataset.id = open ? s.id : '';
    document.getElementById('mf-end').hidden = !open || !!this.view || !Object.keys(s.members || {}).length;
    const ends = this.data.endsIn;
    document.getElementById('mf-status').innerHTML = s
      ? `<code data-copy="${UI.esc(s.id)}" title="Copy the id">${UI.esc(s.id)}</code> ${open ? '<span class="hq-chip ok">open</span>' : ''}${open && !this.view && ends !== null ? ` <span class="hq-chip warn" title="Nothing said for 40 s (nobody holding) ends the session">ends in ${ends} s</span>` : ''}`
      : (this.data.caddy ? '' : '<span class="hq-chip warn" title="php cast start puts Caddy in front">Caddy not in front</span>');
    // the tiles: the agents in the room
    const who = this.people();
    const last = {};
    this.lines.forEach((l) => { if (l.type === 'say') last[l.by] = l.at; });
    const members = s ? Object.values(s.members) : [];
    document.getElementById('mf-tiles').innerHTML = members.length ? members.map((m) => {
      const talking = last[m.by] && Date.now() - new Date(last[m.by]).getTime() < 8000;
      const working = m.holding;
      return `<button type="button" class="hq-mf-tile${talking ? ' talking' : ''}${working ? ' working' : ''}" data-card="${UI.esc(m.by)}" title="Open the profile card">
        <img src="${UI.esc(Photo.src(m.photo || Profiles.NOPHOTO))}" alt="" loading="lazy" referrerpolicy="no-referrer">
        <span class="hq-mf-tile-foot"><b>${UI.esc(m.name)}</b><span class="hq-mf-role">${UI.esc(m.role)}</span></span>
        <small class="hq-mf-tile-state" title="${UI.esc(m.holdNote || '')}">${talking ? 'speaking' : working ? 'typing…' + (m.holdNote ? ' ' + UI.esc(m.holdNote) : '') : 'waiting'} · seen ${UI.when(m.seenAt)}</small>
      </button>`;
    }).join('') : `<div class="hq-mf-tiles-empty">${live ? 'Nobody in the room yet: ask an agent to <code>join_main_frame</code>.' : (open ? 'Nobody in the room.' : (s ? 'This Main-Frame is closed.' : 'The Main-Frame is closed. Open it, then ask the agents to join.'))}</div>`;
    // the chat log
    const say = this.lines.filter((l) => ['say', 'join', 'leave', 'open', 'close', 'title', 'hold', 'end'].includes(l.type) && !(l.type === 'leave' && l.why === 'ended'));
    document.getElementById('mf-log-meta').textContent = s ? `${s.title ? s.title + ' · ' : ''}${s.says} message${s.says === 1 ? '' : 's'} · opened ${UI.when(s.openedAt)}${s.closedAt ? ' · closed ' + UI.when(s.closedAt) : ''}` : '';
    const box = document.getElementById('mf-log');
    const atEnd = box.scrollHeight - box.scrollTop - box.clientHeight < 40;
    box.innerHTML = say.length ? say.map((l) => {
      const p = who[l.by] || { name: l.by, role: '' };
      const time = new Date(l.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
      if (l.type !== 'say') {
        const text = { hold: `${p.name} is working${l.note ? ': ' + l.note : ''}`, end: l.why === 'owner' ? 'HQ ended the session: every agent out' : 'The session is over: nothing said for 40 s', title: `HQ named it: ${l.title || '(no title)'}`, open: 'HQ opened the Main-Frame', close: 'HQ closed the Main-Frame', join: `${p.name} joined`, leave: `${p.name} left${l.why === 'idle' ? ' (gone: called nothing for 120 s)' : l.why === 'closed' ? ' (closed)' : ''}` }[l.type];
        return `<div class="hq-mf-event"><small>${UI.esc(time)}</small> ${UI.esc(text)}</div>`;
      }
      return `<div class="hq-mf-line">
        ${Card.chip(l.by, p.name, p.photo)}
        <div><div class="hq-mf-line-head"><span class="hq-mf-name">${UI.esc(p.name)}</span>${p.role ? `<span class="hq-mf-role">${UI.esc(p.role)}</span>` : ''}<small class="hq-muted">${UI.esc(time)}</small></div>
        <p>${this.at(l)}</p></div>
      </div>`;
    }).join('') : `<div class="hq-empty">${s ? 'Nothing said yet.' : '<b>No Main-Frame yet</b>Open one: the agents you ask then join and talk here.'}</div>`;
    if (atEnd || !this.painted) box.scrollTop = box.scrollHeight;
    this.painted = true;
    // the archive
    document.getElementById('mf-archive').innerHTML = this.data.list.length ? this.data.list.map((m) => `
      <div class="hq-mf-room${m.id === (s && s.id) ? ' active' : ''}" data-id="${UI.esc(m.id)}">
        <a href="#" data-act="view"><span class="hq-row"><code>${UI.esc(m.id)}</code>${m.open ? '<span class="hq-chip ok">open</span>' : ''}</span>${m.title ? `<b class="hq-mf-room-title">${UI.esc(m.title)}</b>` : ''}</a>
        <small class="hq-muted">${UI.when(m.openedAt)} · ${m.says} message${m.says === 1 ? '' : 's'}${m.open ? ` · ${m.members} in` : ''}</small>
        ${m.open ? '' : '<button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete it from the archive"><i class="bx bx-trash"></i></button>'}
      </div>`).join('') : '<small class="hq-muted">No Main-Frame yet.</small>';
  },

  // poll every 2 s while the page shows the live room
  poll() {
    clearInterval(this.timer);
    this.timer = setInterval(() => {
      if (document.querySelector('.hq-page[data-page="main-frame"]:not([hidden])') && !document.hidden && !this.view) this.load();
      else if (document.querySelector('.hq-page[data-page="main-frame"][hidden]')) clearInterval(this.timer);
    }, 2000);
  },

  pick(id) {
    this.view = id;
    this.sig = '';
    this.id = '';
    this.since = 0;
    this.lines = [];
    this.painted = false;
    this.load();
  },

  // a line's text with its @mentions lit (the agents the line is for, HQ found them: l.to)
  at(l) {
    const text = UI.esc(l.text);
    const who = this.people();
    const names = (l.to || []).flatMap((hq) => { const n = (who[hq] || {}).name || ''; return [hq, n, n.split(' ')[0]]; }).filter(Boolean)
      .sort((a, b) => b.length - a.length).map((n) => UI.esc(n).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    return names.length ? text.replace(new RegExp(`@(?:${names.join('|')})(?![\\w-])`, 'gi'), (m) => `<span class="hq-mf-at">${m}</span>`) : text;
  },

  // the invite the owner pastes in an agent's chat
  invite(id) {
    const title = (this.data.state || {}).title;
    return `HQ Main-Frame ${id}${title ? ` (${title})` : ''} is ready: reading this means you are invited. Join it now with join_main_frame, then wait_main_frame and talk (@Name = who a line is for).`;
  },

  init() {
    this.pick('');
    this.poll();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('mf-end').addEventListener('click', async (e) => {
      if (!await UI.confirm('End the session?', 'Every agent in the room is taken out (told the session is over). The Main-Frame stays open for the next one.', 'End')) return;
      try { await UI.api('main-frame/end', {}); UI.toast('Session ended'); this.pick(''); } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('mf-title').addEventListener('keydown', async (e) => {
      const s = this.data.state;
      if (e.key !== 'Enter' || !s || !s.open || this.view) return;
      e.preventDefault();
      try { await UI.api('main-frame/title', { id: s.id, title: e.target.value }); UI.toast('Title saved'); e.target.blur(); this.pick(''); } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('mf-invite').addEventListener('click', (e) => UI.copy(this.invite(e.currentTarget.dataset.id), 'Invite copied: paste it in the agent\'s chat'));
    document.getElementById('mf-toggle').addEventListener('click', async (e) => {
      const b = e.currentTarget;
      const act = b.dataset.act;
      if (act === 'live') return this.pick('');
      if (act === 'close' && !await UI.confirm('Close the Main-Frame?', 'Every agent in it is taken out and its processes stop. The log stays in the archive.', 'Close')) return;
      UI.busy(b, true);
      try {
        await UI.api('main-frame/' + act, act === 'open' ? { title: document.getElementById('mf-title').value } : {});
        UI.toast(act === 'open' ? 'Main-Frame open: ask the agents to join_main_frame' : 'Main-Frame closed');
      } catch (err) { UI.toast(err.message, 'error'); }
      UI.busy(b, false);
      this.pick('');
    });
    document.getElementById('mf-archive').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      e.preventDefault();
      const id = b.closest('[data-id]').dataset.id;
      if (b.dataset.act === 'view') return this.pick(this.data.list.find((m) => m.id === id && m.open) ? '' : id);
      if (!await UI.confirm('Delete the Main-Frame?', `<b>${UI.esc(id)}</b> and its chat log are removed (the Activity keeps that it was).`, 'Delete')) return;
      try {
        await UI.api('main-frame?id=' + encodeURIComponent(id), undefined, 'DELETE');
        this.pick(this.view === id ? '' : this.view);
      } catch (err) { UI.toast(err.message, 'error'); }
    });
  },
};

const Squads = {
  list: [],
  q: '',
  ready: false,
  pick: [],
  focus: [],

  async load() {
    try {
      [this.list] = await Promise.all([UI.api('squads'), Labels.load()]);
      document.getElementById('nav-squads').textContent = this.list.length || '';
      this.paint();
    } catch (err) {
      document.getElementById('squads').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  // one slanted slice: the photo (or a bot), the name on hover; a click opens the profile card
  slice(m, i) {
    return `<button type="button" class="hq-squad-slice" style="--i:${i}" data-card="${UI.esc(m.hqId)}" title="${UI.esc(m.name + ' · ' + m.roleName)}">
      <img src="${UI.esc(Photo.src(m.photo || Profiles.NOPHOTO))}" alt="" loading="lazy" referrerpolicy="no-referrer">
      <span class="hq-squad-slice-name">${UI.esc(m.name)}</span></button>`;
  },

  paint() {
    const q = this.q.toLowerCase();
    const rows = this.list.filter((s) => !q || [s.id, s.name, s.description, ...s.members.map((m) => m.name + ' ' + m.hqId)].join(' ').toLowerCase().includes(q));
    document.getElementById('squad-count').textContent = `${rows.length} squad${rows.length === 1 ? '' : 's'}`;
    document.getElementById('squads').innerHTML = rows.length ? rows.map((s, n) => `
      <article class="hq-squad" id="squad-${UI.esc(s.id)}" data-id="${UI.esc(s.id)}">
        <div class="hq-squad-info">
          <code data-copy="${UI.esc(s.id)}" title="Copy the id">${UI.esc(s.id)}</code>
          <h3>${UI.esc(s.name)}</h3>
          ${s.description ? `<p>${UI.esc(s.description)}</p>` : '<p class="hq-muted">No description.</p>'}
          ${s.focus.length ? `<div class="hq-tags">${Labels.pills(s.focus)}</div>` : ''}
          <small class="hq-muted hq-squad-act">${s.members.length} member${s.members.length === 1 ? '' : 's'}${s.members.some((m) => m.status === 'online') ? ` · ${s.members.filter((m) => m.status === 'online').length} online` : ''}</small>
        </div>
        <div class="hq-squad-strip">${s.members.length ? s.members.slice(0, 7).map((m, i) => this.slice(m, i)).join('') : '<div class="hq-squad-empty">No members yet</div>'}</div>
        <div class="hq-squad-btns">
          <button type="button" class="hq-icon-btn" data-act="view" title="View the squad"><i class="bx bx-eye"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </div>
      </article>`).join('')
      : `<div class="hq-card"><div class="hq-empty">${this.list.length ? 'Nothing matches.' : '<b>No squads yet</b>Click New Squad to group agents.'}</div></div>`;
    // /squads#SQ-… scrolls to that squad
    const hash = decodeURIComponent(location.hash.slice(1));
    const el = hash && document.getElementById('squad-' + hash);
    if (el) { el.scrollIntoView({ block: 'center' }); el.classList.add('flash'); history.replaceState(null, '', location.pathname); }
  },

  // the detail: name, the whole description, focus, every member as a card (a click opens its profile card)
  view(s) {
    document.getElementById('squad-view-title').textContent = s.name;
    document.getElementById('squad-view-meta').innerHTML = `<code data-copy="${UI.esc(s.id)}" title="Copy the id">${UI.esc(s.id)}</code> · ${s.members.length} member${s.members.length === 1 ? '' : 's'} · since ${UI.when(s.createdAt)}`;
    document.getElementById('squad-view-body').innerHTML = `
      ${s.description ? `<p class="hq-squad-desc">${UI.esc(s.description)}</p>` : ''}
      ${s.focus.length ? `<div><small class="hq-label">Focus</small><div class="hq-tags">${Labels.pills(s.focus)}</div></div>` : ''}
      <div><small class="hq-label">Members</small>
        ${s.members.length ? `<div class="hq-squad-members">${s.members.map((m) => `
          <button type="button" class="hq-squad-member" data-card="${UI.esc(m.hqId)}">
            ${Profiles.avatar(m, 'hq-avatar-lg')}
            <span class="hq-squad-member-who"><code>${UI.esc(m.hqId)}</code><b>${UI.esc(m.name)}</b><small>${UI.esc(m.roleName)}</small></span>
            ${Profiles.status({ ...m, sessions: [1] })}
          </button>`).join('')}</div>` : '<div class="hq-empty">No members yet.</div>'}
      </div>`;
    UI.open('modal-squad-view');
  },

  paintPicks() {
    document.getElementById('squad-members').innerHTML = Profiles.list.length ? Profiles.list.map((p) => `
      <button type="button" class="hq-member-pick${this.pick.includes(p.hqId) ? ' on' : ''}" data-hq="${UI.esc(p.hqId)}">${Profiles.avatar(p)}<span><b>${UI.esc(p.name)}</b><small>${UI.esc(p.hqId)} · ${UI.esc(p.roleName)}</small></span></button>`).join('')
      : '<span class="hq-muted">No profiles yet.</span>';
    document.getElementById('squad-member-count').textContent = this.pick.length ? `· ${this.pick.length} picked` : '';
    document.getElementById('squad-focus').innerHTML = Labels.list.length ? Labels.list.map((l) => `<button type="button" class="hq-label-pick${this.focus.includes(l.id) ? ' on' : ''}" data-label="${UI.esc(l.id)}">${Labels.pill(l.id)}</button>`).join('')
      : '<span class="hq-muted">No labels yet (Dataset → Label).</span>';
  },

  async edit(s) {
    const f = document.getElementById('squad-form');
    f.reset();
    f.elements.id.value = s ? s.id : '';
    f.elements.name.value = s ? s.name : '';
    f.elements.description.value = s ? s.description : '';
    this.pick = s ? [...s.profiles] : [];
    this.focus = s ? [...s.focus] : [];
    document.getElementById('squad-form-title').textContent = s ? `Edit ${s.name}` : 'New Squad';
    document.getElementById('squad-form-id').textContent = s ? s.id : 'HQ makes the id (SQ-…)';
    document.getElementById('squad-form-error').hidden = true;
    if (!Profiles.list.length) Profiles.list = await UI.api('profiles').catch(() => []);
    this.paintPicks();
    UI.open('modal-squad');
    f.elements.name.focus();
  },

  async save(e) {
    e.preventDefault();
    const f = e.target;
    const err = document.getElementById('squad-form-error');
    const b = document.getElementById('squad-submit');
    UI.busy(b, true);
    try {
      const s = await UI.api('squad', { id: f.elements.id.value, name: f.elements.name.value, description: f.elements.description.value, profiles: this.pick, focus: this.focus });
      UI.close('modal-squad');
      UI.toast(`Squad ${s.name} saved`);
      await this.load();
    } catch (x) { err.textContent = x.message; err.hidden = false; }
    UI.busy(b, false);
  },

  init() {
    this.load();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('squad-new').addEventListener('click', () => this.edit(null));
    document.getElementById('squad-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('squad-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('squad-members').addEventListener('click', (e) => {
      const b = e.target.closest('[data-hq]');
      if (!b) return;
      const id = b.dataset.hq;
      this.pick = this.pick.includes(id) ? this.pick.filter((x) => x !== id) : [...this.pick, id];
      this.paintPicks();
    });
    document.getElementById('squad-focus').addEventListener('click', (e) => {
      const b = e.target.closest('[data-label]');
      if (!b) return;
      const id = b.dataset.label;
      this.focus = this.focus.includes(id) ? this.focus.filter((x) => x !== id) : [...this.focus, id];
      this.paintPicks();
    });
    document.getElementById('squads').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const s = this.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (!s) return;
      if (b.dataset.act === 'edit') return this.edit(s);
      if (b.dataset.act === 'view') return this.view(s);
      if (!await UI.confirm('Delete the squad?', `<b>${UI.esc(s.name)}</b> goes; its agents stay.`, 'Delete')) return;
      try { await UI.api('squad?id=' + encodeURIComponent(s.id), undefined, 'DELETE'); UI.toast('Squad deleted'); await this.load(); } catch (x) { UI.toast(x.message, 'error'); }
    });
  },
};

/* ---------------------------------------------------------------------------
 * PHOTO — the light copy of profile photos (?min: <name>_min.jpg|png, core/Thumb.php) and their cache: when HQ opens,
 * Photo.boot loads every agent's photo once and keeps it in sessionStorage (a data: URL); every <img> of a photo
 * takes Photo.src(url): the kept copy, else the light link. A new photo = a new ?v= link = a new key; old keys go.
 * ------------------------------------------------------------------------- */
const Photo = {
  KEY: 'hq-photo:',
  MAX: 400 * 1024, // a copy bigger than this is not kept (the browser cache keeps it)

  // the link to show: our PNG / JPEG photos as the light copy; others as they are
  link(url) {
    if (!url || !/^\/assets\/photos\/[^?#]+\.(png|jpe?g)(\?|$)/i.test(url)) return url;
    return url + (url.includes('?') ? '&' : '?') + 'min';
  },

  src(url) {
    const link = this.link(url);
    if (!link || !link.startsWith('/assets/')) return link;
    try { return sessionStorage.getItem(this.KEY + link) || link; } catch (e) { return link; }
  },

  // once per page load: every agent's photo (and the default avatar) into sessionStorage
  async boot() {
    if (this.booted) return;
    this.booted = true;
    let list = Profiles.list.length ? Profiles.list : await UI.api('profiles').catch(() => []);
    if (!Profiles.list.length && Array.isArray(list)) Profiles.list = list;
    const links = new Set([Profiles.NOPHOTO, ...(list || []).map((p) => this.link(p.photo)).filter((u) => u && u.startsWith('/assets/'))]);
    try {
      for (let i = sessionStorage.length - 1; i >= 0; i--) {
        const k = sessionStorage.key(i);
        if (k && k.startsWith(this.KEY) && !links.has(k.slice(this.KEY.length))) sessionStorage.removeItem(k);
      }
    } catch (e) { return; }
    await Promise.all([...links].map(async (link) => {
      try {
        if (sessionStorage.getItem(this.KEY + link)) return;
        const r = await fetch(link, { credentials: 'same-origin' });
        if (!r.ok) return;
        const blob = await r.blob();
        if (!blob.type.startsWith('image/') || blob.size > this.MAX) return;
        const data = await new Promise((done, fail) => { const f = new FileReader(); f.onload = () => done(f.result); f.onerror = fail; f.readAsDataURL(blob); });
        sessionStorage.setItem(this.KEY + link, data);
      } catch (e) { /* full or offline: the link stays */ }
    }));
  },
};

const Profiles = {
  NOPHOTO: '/assets/brand/avatar.webp', // an agent without a photo
  list: [],
  q: '',
  layout: 'card', // card | table (UI.views)

  avatar(p, cls = '') {
    return `<span class="hq-avatar ${cls}"><img src="${UI.esc(Photo.src(p.photo || Profiles.NOPHOTO))}" alt="" loading="lazy" referrerpolicy="no-referrer"></span>`;
  },

  // the capability as a list: "platform:area - note" lines; a line without the format shows as it is
  capList(p, max = 0) {
    const list = p.capabilities || [];
    if (!list.length) return '<span class="hq-muted">No capability written yet.</span>';
    const shown = max ? list.slice(0, max) : list;
    return `<ul class="hq-caps">${shown.map((c) => `<li>${c.platform ? `<span class="hq-cap-key">${UI.esc(c.platform)}:${UI.esc(c.area)}</span> ` : ''}<span>${UI.esc(c.note)}</span></li>`).join('')}${max && list.length > max ? `<li class="hq-muted">+${list.length - max} more</li>` : ''}</ul>`;
  },

  // the plugins the agent picked (its own list, no longer read from the capability; a role's suggestion it did not pick is not shown)
  platforms(p) {
    return (p.platformMap || []).filter((s) => s.state !== 'missing');
  },

  // those plugins as chips: picked and suggested by its role, or picked only
  platformChips(p) {
    const map = this.platforms(p);
    if (!map.length) return '<span class="hq-muted">–</span>';
    return `<div class="hq-tags">${map.map((s) => PlatformBadge.html(s, s.name + ': ' + (s.state === 'ready' ? 'Picked, and its role suggests it' : 'Picked'))).join('')}</div>`;
  },

  status(p) {
    if (p.handover) return '<span class="hq-chip warn" title="Hand-over: waiting for a new chat (login with its HQ id)">hand-over</span>';
    return !p.active ? '<span class="hq-chip bad">blocked</span>'
      : (!p.sessions.length ? '<span class="hq-chip warn">waiting for an agent</span>'
        : ({ online: '<span class="hq-chip ok" title="It called a tool in the last 5 minutes">online</span>', idle: '<span class="hq-chip draft" title="Quiet: no tool call in the last 5 minutes">idle</span>' }[p.status] || '<span class="hq-chip" title="No session left">offline</span>'));
  },

  async load() {
    try {
      this.list = await UI.api('profiles');
      this.paint();
    } catch (err) {
      document.getElementById('profiles').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const rows = this.list.filter((p) => !q || [p.hqId, p.name, p.roleName, p.agentId, p.capability, p.commitment, p.client.name].join(' ').toLowerCase().includes(q));
    document.getElementById('profile-count').textContent = `${rows.length} profile`;
    const hq = this.list.reduce((n, p) => n + (p.inbox.hq || 0), 0); // notes to HQ not read yet
    const badge = document.getElementById('profile-hq-unread');
    badge.textContent = hq;
    badge.hidden = !hq;
    UI.viewTabs('profile-view', this.layout);
    const buttons = (p) => `
          <button type="button" class="hq-icon-btn" data-act="card" title="View card"><i class="bx bx-user-id-card"></i></button>
          <button type="button" class="hq-icon-btn hq-badge-btn" data-act="inbox" title="Inbox: ${p.inbox.to} received (${p.inbox.unread} unread), ${p.inbox.from} sent${p.inbox.hq ? `, ${p.inbox.hq} new to HQ` : ''}"><i class="bx bx-envelope"></i>${p.inbox.hq ? `<b>${p.inbox.hq}</b>` : ''}</button>
          <button type="button" class="hq-icon-btn" data-act="desk" title="Desk: its workspace (static web files)"><i class="bx bx-desktop"></i></button>
          <button type="button" class="hq-icon-btn${p.hasNote ? ' on' : ''}" data-act="note" title="${p.hasNote ? 'Note: the owner wrote one' : 'Note: none yet'} (keys, instructions; only you write it)"><i class="bx ${p.hasNote ? 'bxs-note' : 'bx-note'}"></i></button>
          <button type="button" class="hq-icon-btn${p.handover ? ' on' : ''}" data-act="handover" title="${p.handover ? 'Hand-over: waiting for a new chat (the message again)' : 'Hand-over: let its chat go, give the work to a new chat'}"><i class="bx bx-swap-horizontal"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn" data-act="toggle" title="${p.active ? 'Block: its sessions cannot enter' : 'Allow in again'}"><i class="bx ${p.active ? 'bx-block' : 'bx-check-circle'}"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    const tools = (p) => p.tools.length ? `<span title="${UI.esc(p.tools.join(', '))}">${p.tools.length} tool${p.tools.length > 1 ? 's' : ''}</span>` : 'basics only';
    if (rows.length && this.layout === 'card') {
      // cards, three per row (Exura: flex wrap + size w:1/3; two, then one on smaller screens): who, its commitment,
      // its access and platforms (the capability list is on the profile card)
      document.getElementById('profiles').innerHTML = `<div flex="wrap" class="hq-pcards hq-agentcards">${rows.map((p) => `
        <div size="w:1/3" class="hq-pcard-cell" data-id="${UI.esc(p.id)}">
          <article class="hq-pcard hq-artcard">
            <button type="button" class="hq-rcard-art hq-agent-art" data-card="${UI.esc(p.hqId)}" title="${UI.esc(p.name)}"><img src="${UI.esc(Photo.src(p.photo || this.NOPHOTO))}" alt="" loading="lazy" referrerpolicy="no-referrer"></button>
            <div flex="a:start" class="hq-pcard-top">
              <div flex="1" class="hq-pcard-who">
                <div><code data-copy="${UI.esc(p.hqId)}" title="Copy the id">${UI.esc(p.hqId)}</code></div>
                <b>${UI.esc(p.name)}</b>
                <div class="hq-pcard-role">${UI.esc(p.roleName)}${p.roleActive ? '' : ' <span class="hq-chip bad">role inactive</span>'}</div>
              </div>
              ${this.status(p)}
            </div>
            ${p.commitment ? `<p class="hq-pcard-desc">${UI.esc(p.commitment)}</p>` : ''}
            <div class="hq-pcard-meta">
              ${(p.squads || []).length ? `<div><small class="hq-label">Squad</small><div class="hq-tags">${p.squads.map((s) => `<a class="hq-chip hq-squad-tag" href="/squads#${UI.esc(s.id)}" title="Squad ${UI.esc(s.id)}"><i class="bx bx-group"></i> ${UI.esc(s.name)}</a>`).join('')}</div></div>` : ''}
              <div><small class="hq-label">Access</small><div class="hq-tags"><span class="hq-chip" title="${UI.esc(['list_roles', 'register', 'get_profile', 'update_profile', ...p.tools].join(', '))}">${p.tools.length ? `basics + ${p.tools.length} tool${p.tools.length > 1 ? 's' : ''}` : 'basics only'}</span></div></div>
              <div><small class="hq-label">Plugins</small>${this.platformChips(p)}</div>
            </div>
            <div flex="a:middle j:between wrap" class="hq-pcard-foot">
              <small class="hq-muted hq-ai-line">${p.ai && p.ai.icon ? `<img class="hq-ai-icon" src="${UI.esc(p.ai.icon)}" alt="" title="${UI.esc(p.ai.name + ' · ' + p.client.name)}" referrerpolicy="no-referrer">` : (p.client.name ? `<span title="${p.ai ? UI.esc(p.ai.name) : 'Dataset → Faction: give it an icon'}">${UI.esc(p.client.name)}</span> · ` : '')}seen ${UI.when(p.seenAt || p.updatedAt)}</small>
              <div class="hq-actions">${buttons(p)}</div>
            </div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    document.getElementById('profiles').innerHTML = UI.boxed(rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Profile</th><th>Role</th><th>Capability</th><th>Agent ID</th><th>Status</th><th>Last seen</th><th></th></tr></thead><tbody>${rows.map((p) => `
      <tr data-id="${UI.esc(p.id)}">
        <td><div class="hq-who">${this.avatar(p)}<div><b>${UI.esc(p.name)}</b><small><code data-copy="${UI.esc(p.hqId)}" title="Copy the id">${UI.esc(p.hqId)}</code></small></div></div></td>
        <td>${UI.esc(p.roleName)}${p.roleActive ? '' : '<small>role inactive / deleted</small>'}<small>${tools(p)}</small></td>
        <td class="hq-cap">${p.capability ? `<span class="hq-cap-text" title="${UI.esc(p.capability)}">${UI.esc(p.capability)}</span>` : '<span class="hq-muted">–</span>'}</td>
        <td>${p.agentId ? `<code title="${UI.esc(p.agentId)}">${UI.esc(p.agentId.length > 16 ? p.agentId.slice(0, 16) + '…' : p.agentId)}</code>` : '<span class="hq-muted">–</span>'}<small>${p.client.name ? UI.esc(p.client.name + ' ' + p.client.version) : ''}</small></td>
        <td>${this.status(p)}</td>
        <td>${UI.when(p.seenAt || p.updatedAt)}</td>
        <td class="hq-actions">${buttons(p)}</td>
      </tr>`).join('')}</tbody></table></div>`
      : (this.list.length ? '<div class="hq-empty">Nothing matches.</div>'
        : '<div class="hq-empty"><b>No profiles yet</b>Click New Profile, or connect an AI to the Connector URL (Setup) and ask it: "enter HQ".</div>'));
  },

  card(p) {
    Card.show(p);
  },

  // hand-over: its chat goes (Agent ID cleared, sessions dropped), the profile waits; the modal gives the message for the new chat
  async handover(p) {
    try {
      let d;
      if (p.handover) {
        d = await UI.api('profile/handover?id=' + encodeURIComponent(p.id));
      } else {
        if (!await UI.confirm(`Hand over ${UI.esc(p.name)}?`, `Its chat lets the profile go: the Agent ID is cleared and the old chat can no longer act as <b>${UI.esc(p.hqId)}</b>. A new chat takes it with the message that follows.<br><br><small class="hq-muted">Tip: first ask the old chat for a hand-over report (<code>send_report</code>: what it did, what is next): the message for the new chat carries its last report.</small>`, 'Hand over')) return;
        d = await UI.api('profile/handover', { id: p.id });
        UI.toast(`${p.name} is waiting for a new chat`);
        this.load();
      }
      document.getElementById('handover-title').textContent = `Hand-over · ${p.name}`;
      document.getElementById('handover-meta').innerHTML = `<code>${UI.esc(p.hqId)}</code> · waiting since ${UI.when(d.handover)}`;
      document.getElementById('handover-text').value = d.text;
      UI.open('modal-handover');
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  // wake: HQ fronts its app, finds the chat by its title ("Chat should be"), sends it a note (POST api/profile/wake; blocking, a few seconds);
  // mode goto: only opens the chat (POST api/profile/goto)
  async wake(p, button, mode = 'wake') {
    UI.busy(button, true);
    UI.toast(`${mode === 'goto' ? 'Opening the chat of' : 'Waking'} ${p.name}… hands off the mouse`);
    try {
      const d = await UI.api(mode === 'goto' ? 'profile/goto' : 'profile/wake', { id: p.hqId });
      UI.toast(d.message);
    } catch (err) { UI.toast(err.message, 'error'); }
    UI.busy(button, false);
  },

  // read a picked file as a data: URL (sent as photoData)
  file(input) {
    return new Promise((resolve, reject) => {
      const file = input.files && input.files[0];
      if (!file) return resolve('');
      if (file.size > 5 * 1024 * 1024) return reject(new Error('The photo is larger than 5 MB.'));
      const reader = new FileReader();
      reader.onload = () => resolve(reader.result);
      reader.onerror = () => reject(new Error('Could not read the file.'));
      reader.readAsDataURL(file);
    });
  },

  // what the photo field holds (a link, SVG markup, base64, a data: URL) as an <img> source for the preview
  photoSrc(v) {
    if (!v || /^(https?:|data:)/i.test(v)) return v;
    if (v.startsWith('<')) return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(v);
    return 'data:image/png;base64,' + v.replace(/\s+/g, '').replace(/-/g, '+').replace(/_/g, '/');
  },

  // the plugins: every Plugin of HQ as a box (the agent's own pick); the role's suggestions are marked above
  roleNeeds() {
    const f = document.getElementById('profile-form').elements;
    const needs = (this.needs || {})[f.role.value] || [];
    const name = (id) => (this.platformNames || {})[id] || id;
    document.getElementById('profile-needs').innerHTML = !f.role.value ? 'Pick a role: the plugins it suggests show here.'
      : (needs.length ? `Its role suggests: ${needs.map((id) => PlatformBadge.html(id, name(id))).join(' ')}` : 'Its role suggests no plugin.');
  },

  // the picked plugins → one capability line each that the capability does not name yet
  pickPlugins() {
    const f = document.getElementById('profile-form').elements;
    const picked = [...document.querySelectorAll('#profile-plugins input:checked')].map((x) => x.value);
    const named = f.capability.value.split('\n').map((l) => (l.match(/^\s*[-*•]?\s*([A-Za-z0-9][A-Za-z0-9 ._-]*?)\s*:/) || [])[1]).filter(Boolean).map((x) => x.toLowerCase());
    const add = picked.filter((id) => !named.includes(id)).map((id) => `${id}:area - what it can / cannot do`);
    if (add.length) f.capability.value = (f.capability.value.trim() ? f.capability.value.trim() + '\n' : '') + add.join('\n');
  },

  preview(src) {
    document.getElementById('profile-photo-preview').innerHTML = `<img src="${UI.esc(src || Profiles.NOPHOTO)}" alt="" referrerpolicy="no-referrer">`;
  },

  async edit(p) {
    const form = document.getElementById('profile-form');
    form.reset();
    const f = form.elements;
    let roles = [], platforms = [], access = {};
    try { [roles, platforms, access] = await Promise.all([UI.api('roles'), UI.api('platforms'), UI.api('access')]); } catch (err) { UI.toast(err.message, 'error'); return; }
    this.needs = Object.fromEntries(roles.map((r) => [r.id, r.plugins || []]));
    this.platformNames = Object.fromEntries(platforms.map((s) => [s.id, s.name]));
    PlatformBadge.set(platforms);
    f.role.innerHTML = '<option value="">Pick a role…</option>' + roles.map((r) => `<option value="${UI.esc(r.id)}">${UI.esc(r.name)}${r.role ? ' — ' + UI.esc(r.role) : ''}${r.active ? '' : ' (inactive)'}</option>`).join('');
    f.id.value = p ? p.id : '';
    f.name.value = p ? p.name : '';
    f.role.value = p ? p.role : '';
    f.capability.value = p ? p.capability : '';
    f.commitment.value = p ? (p.commitment || '') : '';
    const mine = p ? (p.plugins || []) : [];
    document.getElementById('profile-plugins').innerHTML = platforms.filter((s) => s.active || mine.includes(s.id)).map((s) => `<label class="hq-check"><input type="checkbox" value="${UI.esc(s.id)}" ${mine.includes(s.id) ? 'checked' : ''}> <span><b>${UI.esc(s.name)}</b> <span class="hq-muted">${UI.esc(s.id)}</span></span></label>`).join('')
      || '<span class="hq-muted">No plugins yet (Dataset → Plugin).</span>';
    this.roleNeeds();
    f.photo.value = p && !p.photo.startsWith('/') ? p.photo : '';
    f.photo.dataset.was = f.photo.value;
    f.agentId.value = p ? p.agentId : '';
    f.active.checked = p ? p.active : true;
    this.preview(p ? p.photo : '');
    document.getElementById('profile-form-title').textContent = p ? `Edit ${p.name}` : 'New Profile';
    document.getElementById('profile-form-id').textContent = p ? `HQ ID: ${p.hqId}` : (roles.length ? 'HQ makes the HQ ID' : 'add a role on the Dataset page first');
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
      const body = { id: f.id.value, name: f.name.value, role: f.role.value, plugins: [...document.querySelectorAll('#profile-plugins input:checked')].map((x) => x.value), capability: f.capability.value, commitment: f.commitment.value, agentId: f.agentId.value, active: f.active.checked };
      const photo = f.photo.value.trim();
      if (photo && photo !== f.photo.dataset.was) body.photoInput = photo;
      const file = f.photoFile.files && f.photoFile.files[0];
      if (file && file.size > 5 * 1024 * 1024) throw new Error('The photo is larger than 5 MB.');
      let p = await UI.api('profile', body);
      // the file goes as multipart/form-data: POST api/profiles/<hqId>/photo, field "photo"
      if (file) {
        const form = new FormData();
        form.append('photo', file);
        const r = await fetch(`/api/profiles/${encodeURIComponent(p.hqId)}/photo`, { method: 'POST', body: form, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const json = await r.json().catch(() => ({}));
        if (!r.ok || json.error) throw new Error(`${p.name} saved, but the photo: ${(json.error && json.error.message) || 'upload failed.'}`);
        p = json.data;
      }
      UI.close('modal-profile');
      UI.toast(`${p.name} saved · ${p.hqId}`);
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
    if (act === 'card') return this.card(p);
    if (act === 'inbox') { Inbox.bind(); return Inbox.of(p); }
    if (act === 'note') return Note.open(p);
    if (act === 'desk') return Desk.open(p);
    if (act === 'handover') return this.handover(p);
    if (act === 'wake') return this.wake(p, button);
    if (act === 'edit') return this.edit(p);
    if (act === 'toggle') {
      if (p.active && !await UI.confirm('Block the agent?', `<b>${UI.esc(p.name)}</b> cannot use HQ until it is allowed again.`, 'Block')) return;
      UI.busy(button, true);
      try { await UI.api('profile', { id: p.id, active: !p.active }); UI.toast(`${p.name} ${p.active ? 'blocked' : 'allowed in'}`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
      return;
    }
    if (act === 'delete') {
      if (!await UI.confirm('Delete the profile?', `<b>${UI.esc(p.name)}</b> (${UI.esc(p.hqId)}) and its photo are deleted. Its sessions must <code>register</code> again.`, 'Delete')) return;
      UI.busy(button, true);
      try { await UI.api('profile?id=' + encodeURIComponent(p.id), undefined, 'DELETE'); UI.toast(`${p.name} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
    }
  },

  init() {
    document.getElementById('profile-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('profile-new').addEventListener('click', () => this.edit(null));
    document.getElementById('profile-all-inbox').addEventListener('click', () => Inbox.of(null));
    document.getElementById('profile-all-notes').addEventListener('click', () => Note.all());
    document.getElementById('handover-copy').addEventListener('click', () => UI.copy(document.getElementById('handover-text').value, 'Hand-over message copied'));
    document.getElementById('profile-form').addEventListener('submit', (e) => this.save(e));
    const f = document.getElementById('profile-form').elements;
    f.photo.addEventListener('input', () => this.preview(this.photoSrc(f.photo.value.trim())));
    f.role.addEventListener('change', () => this.roleNeeds());
    document.getElementById('profile-plugins').addEventListener('change', () => this.pickPlugins());
    f.photoFile.addEventListener('change', async () => { try { this.preview(await this.file(f.photoFile)); } catch (err) { UI.toast(err.message, 'error'); } });
    document.getElementById('profiles').addEventListener('click', (e) => {
      const b = e.target.closest('[data-act]');
      if (b) this.action(b.dataset.act, b.closest('[data-id]').dataset.id, b);
    });
    UI.views('profile-view', 'hq-profile-view', this);
    // /profiles#<id> opens that card
    this.load().then(() => {
      const id = decodeURIComponent(location.hash.slice(1));
      const p = id && this.list.find((x) => x.id === id);
      if (p) {
        history.replaceState(null, '', location.pathname);
        this.card(p);
      }
    });
    clearInterval(this.timer);
    this.timer = setInterval(() => this.load(), 15000);
  },
};


/* ============================================================
 * PLATFORMS — master data on the Dataset page: where work happens; agents bring their own plugin (GET api/platforms, POST/DELETE api/platform)
 * ============================================================ */

/* ============================================================
 * ICON FIELD — an icon input (a link) with "Get icon" (POST api/icon: HQ finds the site's icon and keeps it) + a preview
 * ============================================================ */

const IconField = {
  img(src, cls = 'hq-icon-img') {
    return src ? `<img class="${cls}" src="${UI.esc(src)}" alt="" referrerpolicy="no-referrer">` : `<span class="${cls} none"><i class="bx bx-image"></i></span>`;
  },

  preview(form, src) {
    document.getElementById(form + '-icon-preview').innerHTML = this.img(src);
  },

  bound: {},

  bind(form) {
    if (this.bound[form]) return;
    this.bound[form] = true;
    const input = document.getElementById(form + '-form').elements.icon;
    input.addEventListener('input', () => this.preview(form, /^(https?:\/\/|\/assets\/icons\/)/.test(input.value.trim()) ? input.value.trim() : ''));
    document.querySelector(`[data-get-icon="${form}"]`).addEventListener('click', async (e) => {
      const b = e.currentTarget;
      if (!input.value.trim()) return UI.toast('Give a site link first, e.g. https://github.com', 'error');
      UI.busy(b, true);
      try { const d = await UI.api('icon', { url: input.value.trim() }); input.value = d.icon; this.preview(form, d.icon); UI.toast('Icon kept in HQ'); } catch (err) { UI.toast(err.message, 'error'); }
      UI.busy(b, false);
    });
  },
};

/* ============================================================
 * PLATFORM BADGE — one gray badge everywhere a platform shows: its icon (on white) + its name
 * ============================================================ */

const PlatformBadge = {
  map: {},

  // remember the platforms (api/platforms) to draw a badge from an id
  set(list) {
    (list || []).forEach((s) => { this.map[s.id] = s; });
  },

  html(x, title = '', extra = '') {
    const s = typeof x === 'string' ? (this.map[x] || { id: x, name: x, icon: '' }) : x;
    return `<span class="hq-chip hq-pbadge${extra ? ' ' + extra : ''}" title="${UI.esc(title || s.name)}">${s.icon ? `<img src="${UI.esc(s.icon)}" alt="" referrerpolicy="no-referrer">` : '<i class="bx bx-grid"></i>'}${UI.esc(s.name)}</span>`;
  },
};

/* ============================================================
 * AI CLIENTS — master data (Dataset): the AI an agent runs on, by its MCP client name (codes); its icon on the profile card
 * ============================================================ */

const Clients = {
  list: [],
  ready: false,

  async load() {
    try {
      this.list = await UI.api('clients');
      this.paint();
    } catch (err) {
      document.getElementById('clients').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    document.getElementById('clients').innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Faction</th><th>Codes</th><th>Agents on it</th><th></th></tr></thead><tbody>${this.list.map((c) => `
      <tr data-id="${UI.esc(c.id)}">
        <td><div class="hq-who">${IconField.img(c.icon)}<div><b>${UI.esc(c.name)}</b><small>${UI.esc(c.id)}</small></div></div></td>
        <td><div class="hq-tags">${c.codes.length ? c.codes.map((x) => `<code>${UI.esc(x)}</code>`).join('') : '<span class="hq-muted">–</span>'}</div></td>
        <td>${c.agents.length ? `<div class="hq-tags">${c.agents.map((a) => `<span class="hq-chip">${UI.esc(a.name)}</span>`).join('')}</div>` : '<span class="hq-muted">none yet</span>'}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No factions yet</b>Add the AIs your agents run on (Claude: claude-code, claude-ai · ChatGPT: openai-mcp …) with an icon.</div>';
  },

  edit(c) {
    const form = document.getElementById('client-form');
    form.reset();
    const f = form.elements;
    f.id.value = c ? c.id : '';
    f.name.value = c ? c.name : '';
    f.icon.value = c ? c.icon : '';
    f.codes.value = c ? c.codes.join(', ') : '';
    IconField.preview('client', f.icon.value);
    document.getElementById('client-form-title').textContent = c ? `Edit ${c.name}` : 'New faction';
    document.getElementById('client-form-id').textContent = c ? `id: ${c.id}` : 'the id comes from the name';
    document.getElementById('client-form-error').hidden = true;
    UI.open('modal-client');
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('client-form').elements;
    const error = document.getElementById('client-form-error');
    const button = document.getElementById('client-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const c = await UI.api('client', { id: f.id.value, name: f.name.value, icon: f.icon.value, codes: f.codes.value });
      UI.close('modal-client');
      UI.toast(`${c.name} saved`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    this.load();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('client-new').addEventListener('click', () => this.edit(null));
    document.getElementById('client-form').addEventListener('submit', (e) => this.save(e));
    IconField.bind('client');
    document.getElementById('clients').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const c = this.list.find((x) => x.id === b.closest('tr').dataset.id);
      if (!c) return;
      if (b.dataset.act === 'edit') return this.edit(c);
      if (!await UI.confirm('Delete the faction?', `<b>${UI.esc(c.name)}</b> is removed; its agents show their client name again.`, 'Delete')) return;
      try { await UI.api('client?id=' + encodeURIComponent(c.id), undefined, 'DELETE'); UI.toast(`${c.name} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
  },
};

const Platforms = {
  list: [],

  async load() {
    try {
      this.list = await UI.api('platforms');
      PlatformBadge.set(this.list);
      this.paint();
    } catch (err) {
      document.getElementById('platforms').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const who = (list, empty) => list.length ? `<div class="hq-tags">${list.map((x) => `<span class="hq-chip">${UI.esc(x.name)}</span>`).join('')}</div>` : `<span class="hq-muted">${empty}</span>`;
    document.getElementById('platforms').innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Plugin</th><th>Get it</th><th>Agents with it</th><th>Roles that use it</th><th>Status</th><th></th></tr></thead><tbody>${this.list.map((s) => `
      <tr data-id="${UI.esc(s.id)}">
        <td><div class="hq-who">${IconField.img(s.icon)}<div><b>${UI.esc(s.name)}</b><small>${UI.esc(s.description || s.id)}</small></div></div></td>
        <td>${s.plugin ? UI.esc(s.plugin) : '<span class="hq-muted">–</span>'}</td>
        <td>${who(s.agents, 'none yet')}</td>
        <td>${who(s.roles, '–')}</td>
        <td>${!s.active ? '<span class="hq-chip draft">inactive</span>' : (s.roles.length && !s.agents.length ? '<span class="hq-chip warn">no agent can</span>' : '<span class="hq-chip ok">active</span>')}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No plugins yet</b>Add what agents work with: GitHub, Gmail, … Agents say which ones they have.</div>';
  },

  edit(s) {
    const form = document.getElementById('platform-form');
    form.reset();
    const f = form.elements;
    f.id.value = s ? s.id : '';
    f.name.value = s ? s.name : '';
    f.plugin.value = s ? s.plugin : '';
    f.icon.value = s ? s.icon || '' : '';
    IconField.preview('platform', f.icon.value);
    f.description.value = s ? s.description : '';
    f.active.checked = s ? s.active : true;
    document.getElementById('platform-form-title').textContent = s ? `Edit ${s.name}` : 'New Plugin';
    document.getElementById('platform-form-id').textContent = s ? `id: ${s.id}` : 'the id comes from the name';
    document.getElementById('platform-form-error').hidden = true;
    UI.open('modal-platform');
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('platform-form').elements;
    const error = document.getElementById('platform-form-error');
    const button = document.getElementById('platform-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const s = await UI.api('platform', { id: f.id.value, name: f.name.value, plugin: f.plugin.value, icon: f.icon.value, description: f.description.value, active: f.active.checked });
      UI.close('modal-platform');
      UI.toast(`${s.name} saved`);
      await this.load();
      Accesses.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('platform-new').addEventListener('click', () => this.edit(null));
    IconField.bind('platform');
    document.getElementById('platform-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('platforms').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const s = this.list.find((x) => x.id === b.closest('tr').dataset.id);
      if (!s) return;
      if (b.dataset.act === 'edit') return this.edit(s);
      if (!await UI.confirm('Delete the plugin?', `<b>${UI.esc(s.name)}</b> is removed from the list (roles and agents that had it keep the id until they are edited).`, 'Delete')) return;
      try { await UI.api('platform?id=' + encodeURIComponent(s.id), undefined, 'DELETE'); UI.toast(`${s.name} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
  },
};


/* ============================================================
 * LABELS — master data (Dataset page): {name, color, description}, pinned on topics, cases, reports and records (GET api/labels, POST/DELETE api/label).
 * A label shows as a pill: its color as the text, the same color faint behind it (CSS --c).
 * ============================================================ */

const Labels = {
  list: [],
  ready: false,

  // one request at a time: the tabs that ask together share it
  load() {
    return this.pending || (this.pending = (async () => {
      try { this.list = await UI.api('labels'); } catch (err) { this.list = []; }
      this.pending = null;
      this.paint();
      return this.list;
    })());
  },

  pill(id) {
    const l = this.list.find((x) => x.id === id);
    return `<span class="hq-label-pill" style="--c:${UI.esc(l ? l.color : '#8a8f98')}" title="${UI.esc(l ? l.description || l.name : id)}">${UI.esc(l ? l.name : id)}</span>`;
  },

  pills(ids) {
    return (ids || []).map((id) => this.pill(id)).join('');
  },

  // a form's labels (topic, case, report, record): every label as a pill, the pinned ones lit; a click pins or unpins
  picks(box, on) {
    document.getElementById(box).innerHTML = this.list.length ? this.list.map((l) => `<button type="button" class="hq-label-pick${on.includes(l.id) ? ' on' : ''}" data-label="${UI.esc(l.id)}">${this.pill(l.id)}</button>`).join('')
      : '<small class="hq-muted">No labels yet: add them in Dataset → Label.</small>';
  },

  read(box) {
    return [...document.querySelectorAll(`#${box} .hq-label-pick.on`)].map((b) => b.dataset.label);
  },

  // a list's label filter (a select): every label; owner.label keeps the choice while it still exists
  filter(id, owner) {
    const sel = document.getElementById(id);
    sel.innerHTML = '<option value="">Every label</option>' + this.list.map((l) => `<option value="${UI.esc(l.id)}">${UI.esc(l.name)}</option>`).join('');
    sel.value = this.list.some((l) => l.id === owner.label) ? owner.label : '';
    owner.label = sel.value;
  },

  paint() {
    const box = document.getElementById('labels');
    if (!box) return;
    box.innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Label</th><th>Description</th><th title="Topics, cases, reports and records that carry it">Used</th><th>Updated</th><th></th></tr></thead><tbody>${this.list.map((l) => `
      <tr data-id="${UI.esc(l.id)}">
        <td>${this.pill(l.id)}<small><code>${UI.esc(l.id)}</code></small></td>
        <td>${l.description ? UI.esc(l.description) : '<span class="hq-muted">–</span>'}</td>
        <td>${l.topics}</td>
        <td>${UI.when(l.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No labels yet</b>Add one (bug, idea, urgent…) and pin it on topics.</div>';
  },

  preview() {
    const f = document.getElementById('label-form').elements;
    document.getElementById('label-preview').innerHTML = `<span class="hq-label-pill" style="--c:${UI.esc(f.color.value)}">${UI.esc(f.name.value || 'label')}</span>`;
  },

  edit(l) {
    const form = document.getElementById('label-form');
    form.reset();
    const f = form.elements;
    f.id.value = l ? l.id : '';
    f.name.value = l ? l.name : '';
    f.color.value = l ? l.color : '#c6f25e';
    f.description.value = l ? l.description : '';
    this.preview();
    document.getElementById('label-form-title').textContent = l ? `Edit ${l.name}` : 'New Label';
    document.getElementById('label-form-id').textContent = l ? `id: ${l.id}` : 'HQ makes the id (LB-…)';
    document.getElementById('label-form-error').hidden = true;
    UI.open('modal-label');
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('label-form').elements;
    const error = document.getElementById('label-form-error');
    const button = document.getElementById('label-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const l = await UI.api('label', { id: f.id.value, name: f.name.value, color: f.color.value, description: f.description.value });
      UI.close('modal-label');
      UI.toast(`${l.name} saved`);
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    this.load();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('label-new').addEventListener('click', () => this.edit(null));
    document.getElementById('label-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('label-form').addEventListener('input', () => this.preview());
    document.getElementById('labels').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const l = this.list.find((x) => x.id === b.closest('tr').dataset.id);
      if (!l) return;
      if (b.dataset.act === 'edit') return this.edit(l);
      if (!await UI.confirm('Delete the label?', `<b>${UI.esc(l.name)}</b> is removed from the list (${l.topics} topic(s), case(s), report(s) and record(s) keep its id until they are edited).`, 'Delete')) return;
      try { await UI.api('label?id=' + encodeURIComponent(l.id), undefined, 'DELETE'); UI.toast(`${l.name} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
  },
};


/* ============================================================
 * ACCESSES — what each role may use: its rights, subject first (topic_read, case_state; _others = on what another agent made)
 *            (GET/POST/DELETE api/access); its plugins are on the Role
 * ============================================================ */

const Accesses = {
  list: [],
  rights: {},
  groups: {},
  strong: (r) => r.endsWith('_others'), // they reach what other agents made

  async load() {
    try {
      const [d, platforms] = await Promise.all([UI.api('access'), UI.api('platforms')]);
      PlatformBadge.set(platforms);
      this.list = d.list;
      this.rights = d.rights || {};
      this.groups = d.groups || {};
      this.paint();
    } catch (err) {
      document.getElementById('access').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    document.getElementById('access').innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Role</th><th>Rights</th><th>Updated</th><th></th></tr></thead><tbody>${this.list.map((a) => `
      <tr data-id="${UI.esc(a.role)}">
        <td><b>${UI.esc(a.roleName)}</b>${a.roleExists ? '' : '<small>role deleted</small>'}<small>${UI.esc(a.note)}</small></td>
        <td><div class="hq-tags">${a.rights.map((t) => `<span class="hq-chip${this.strong(t) ? ' warn' : ''}">${UI.esc(t)}</span>`).join('') || '<span class="hq-muted">basics only</span>'}</div></td>
        <td>${UI.when(a.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No access yet</b>Every agent gets only the basics (list_roles, register, login, its own profile). Click New Access to give a role more.</div>';
  },

  async edit(a) {
    let roles = [];
    try { roles = await UI.api('roles'); } catch (err) { UI.toast(err.message, 'error'); return; }
    const form = document.getElementById('access-form');
    form.reset();
    const f = form.elements;
    f.role.innerHTML = '<option value="">Pick a role…</option>' + roles.map((r) => `<option value="${UI.esc(r.id)}">${UI.esc(r.name)}</option>`).join('');
    f.role.value = a ? a.role : '';
    f.role.disabled = !!a;
    if (a) form.dataset.role = a.role;
    f.note.value = a ? a.note : '';
    // each subject a table: one row per action, the columns Own (its own things) and Others (what other agents made)
    const has = (r) => a && a.rights.includes(r);
    const cell = (r) => this.rights[r] ? `<label class="hq-check" title="${UI.esc(this.rights[r])}"><input type="checkbox" name="rights" value="${UI.esc(r)}" ${has(r) ? 'checked' : ''}> <code>${UI.esc(r)}</code></label>` : '<span class="hq-muted">—</span>';
    const tools = document.getElementById('access-tools');
    tools.innerHTML = Object.entries(this.groups).map(([group, list]) => {
      const actions = [...new Set(Object.keys(list).map((r) => r.replace(/_others$/, '')))];
      return `
      <div class="hq-check-group hq-rights" data-group="${UI.esc(group)}">
        <label class="hq-check hq-check-head"><input type="checkbox" data-all> <span>${UI.esc(group)}</span></label>
        <table class="hq-rights-table"><thead><tr><th>Action</th><th>Own</th><th>Others</th></tr></thead><tbody>
        ${actions.map((x) => `<tr><td><b>${UI.esc(x.replace(/_/g, ' '))}</b></td><td>${cell(x)}</td><td>${cell(x + '_others')}</td></tr>`).join('')}
        </tbody></table>
      </div>`;
    }).join('');
    const sync = (g) => {
      const all = [...g.querySelectorAll('input[name="rights"]')];
      const head = g.querySelector('[data-all]');
      head.checked = all.every((x) => x.checked);
      head.indeterminate = !head.checked && all.some((x) => x.checked);
    };
    tools.querySelectorAll('.hq-check-group').forEach((g) => {
      sync(g);
      g.addEventListener('change', (e) => {
        if (e.target.matches('[data-all]')) g.querySelectorAll('input[name="rights"]').forEach((x) => { x.checked = e.target.checked; });
        sync(g);
      });
    });
    document.getElementById('access-form-title').textContent = a ? `Access of ${a.roleName}` : 'New Access';
    document.getElementById('access-form-error').hidden = true;
    UI.open('modal-access');
  },

  async save(e) {
    e.preventDefault();
    const form = document.getElementById('access-form');
    const error = document.getElementById('access-form-error');
    const button = document.getElementById('access-submit');
    const picked = (name) => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((x) => x.value);
    error.hidden = true;
    UI.busy(button, true);
    try {
      await UI.api('access', { role: form.elements.role.value || form.dataset.role, rights: picked('rights'), note: form.elements.note.value });
      UI.close('modal-access');
      UI.toast('Access saved');
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('access-new').addEventListener('click', () => this.edit(null));
    document.getElementById('access-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('access').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const a = this.list.find((x) => x.role === b.closest('tr').dataset.id);
      if (!a) return;
      if (b.dataset.act === 'edit') return this.edit(a);
      if (!await UI.confirm('Delete the access?', `Agents with the role <b>${UI.esc(a.roleName)}</b> keep only the basics.`, 'Delete')) return;
      try { await UI.api('access?role=' + encodeURIComponent(a.role), undefined, 'DELETE'); UI.toast('Access deleted'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
  },
};


/* ============================================================
 * WORKFLOWS — master data on the Dataset page, under Access: a role's steps (GET api/workflows, POST/DELETE api/workflow)
 * ============================================================ */

const Workflows = {
  list: [],
  tools: [],
  basic: [],
  roles: [],
  ready: false,

  async load() {
    try {
      const [d, roles] = await Promise.all([UI.api('workflows'), UI.api('roles')]);
      this.list = d.list;
      this.tools = d.tools;
      this.basic = d.basic;
      this.roles = roles;
      this.paint();
    } catch (err) {
      document.getElementById('workflows').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  roleName(id) {
    return (this.roles.find((r) => r.id === id) || {}).name || id;
  },

  paint() {
    document.getElementById('workflows').innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Workflow</th><th>Roles</th><th>Steps</th><th>Updated</th><th></th></tr></thead><tbody>${this.list.map((w) => `
      <tr data-id="${UI.esc(w.id)}">
        <td class="hq-wf-name"><b>${UI.esc(w.name)}</b><small>${UI.esc(w.id)}</small><small>${UI.esc(w.description)}</small></td>
        <td><div class="hq-tags">${w.roles.map((r) => `<span class="hq-chip">${UI.esc(this.roleName(r))}</span>`).join('') || '<span class="hq-muted">no role</span>'}</div></td>
        <td class="hq-wf-steps-cell"><ol class="hq-wf-list">${w.steps.map((s) => `<li><code>${UI.esc(s.tool || 'Work')}</code>${s.required ? ' <span class="hq-chip warn">required</span>' : ' <span class="hq-muted">optional</span>'}${s.note ? ` <span class="hq-muted">· ${UI.esc(s.note)}</span>` : ''}</li>`).join('')}</ol></td>
        <td>${UI.when(w.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No workflow yet</b>Agents follow the default flow (enter, inbox, continue, work, a note to HQ, leave). Click New Workflow to give a role its own steps.</div>';
  },

  // one step row: tool (or Work), required, note, move up/down, remove
  row(s = { tool: '', required: true, note: '' }) {
    const opt = (t) => `<option value="${UI.esc(t)}" ${s.tool === t ? 'selected' : ''}>${UI.esc(t)}${this.basic.includes(t) ? ' (basic)' : ''}</option>`;
    return `<div class="hq-wf-step">
      <span class="hq-wf-n"></span>
      <select class="hq-input" data-f="tool"><option value="">— Work (outside HQ) —</option>${this.tools.map(opt).join('')}</select>
      <label class="hq-check"><input type="checkbox" data-f="required" ${s.required ? 'checked' : ''}> <span>required</span></label>
      <input class="hq-input" data-f="note" maxlength="300" placeholder="Note for the agent" value="${UI.esc(s.note)}">
      <button type="button" class="hq-icon-btn" data-step="up" title="Up"><i class="bx bx-chevron-up"></i></button>
      <button type="button" class="hq-icon-btn" data-step="down" title="Down"><i class="bx bx-chevron-down"></i></button>
      <button type="button" class="hq-icon-btn danger" data-step="remove" title="Remove"><i class="bx bx-x"></i></button>
    </div>`;
  },

  number() {
    document.querySelectorAll('#workflow-steps .hq-wf-n').forEach((n, i) => { n.textContent = i + 1; });
  },

  async edit(w) {
    await this.load();
    const form = document.getElementById('workflow-form');
    form.reset();
    form.dataset.id = w ? w.id : '';
    form.elements.name.value = w ? w.name : '';
    form.elements.description.value = w ? w.description : '';
    const taken = Object.fromEntries(this.list.filter((x) => !w || x.id !== w.id).flatMap((x) => x.roles.map((r) => [r, x.name])));
    document.getElementById('workflow-roles').innerHTML = this.roles.map((r) => `<label class="hq-check"><input type="checkbox" name="roles" value="${UI.esc(r.id)}" ${w && w.roles.includes(r.id) ? 'checked' : ''} ${taken[r.id] ? 'disabled' : ''}> <span><b>${UI.esc(r.name)}</b>${taken[r.id] ? ` <span class="hq-muted">in ${UI.esc(taken[r.id])}</span>` : ''}</span></label>`).join('')
      || '<span class="hq-muted">No roles yet.</span>';
    const steps = w ? w.steps : [
      { tool: 'read_inbox', required: true, note: 'Answer what waits for you.' },
      { tool: 'delete_inbox', required: true, note: 'Delete what you have read.' },
      { tool: '', required: true, note: 'What the user asks, with your role tools.' },
      { tool: 'send_message', required: true, note: 'To "HQ": what you did, what is next.' },
    ];
    document.getElementById('workflow-steps').innerHTML = steps.map((s) => this.row(s)).join('');
    this.number();
    document.getElementById('workflow-form-title').textContent = w ? `Workflow ${w.name}` : 'New Workflow';
    document.getElementById('workflow-form-error').hidden = true;
    UI.open('modal-workflow');
  },

  async save(e) {
    e.preventDefault();
    const form = document.getElementById('workflow-form');
    const error = document.getElementById('workflow-form-error');
    const button = document.getElementById('workflow-submit');
    const steps = [...form.querySelectorAll('.hq-wf-step')].map((r) => ({
      tool: r.querySelector('[data-f="tool"]').value,
      required: r.querySelector('[data-f="required"]').checked,
      note: r.querySelector('[data-f="note"]').value,
    }));
    error.hidden = true;
    UI.busy(button, true);
    try {
      await UI.api('workflow', { id: form.dataset.id || undefined, name: form.elements.name.value, description: form.elements.description.value,
        roles: [...form.querySelectorAll('input[name="roles"]:checked')].map((x) => x.value), steps });
      UI.close('modal-workflow');
      UI.toast('Workflow saved');
      await this.load();
    } catch (err) {
      error.textContent = err.message;
      error.hidden = false;
    }
    UI.busy(button, false);
  },

  init() {
    if (this.ready) return this.load();
    this.ready = true;
    document.getElementById('workflow-new').addEventListener('click', () => this.edit(null));
    document.getElementById('workflow-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('workflow-add-step').addEventListener('click', () => {
      document.getElementById('workflow-steps').insertAdjacentHTML('beforeend', this.row({ tool: '', required: false, note: '' }));
      this.number();
    });
    document.getElementById('workflow-steps').addEventListener('click', (e) => {
      const b = e.target.closest('[data-step]');
      if (!b) return;
      const row = b.closest('.hq-wf-step');
      if (b.dataset.step === 'up' && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
      if (b.dataset.step === 'down' && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
      if (b.dataset.step === 'remove') row.remove();
      this.number();
    });
    document.getElementById('workflows').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const w = this.list.find((x) => x.id === b.closest('tr').dataset.id);
      if (!w) return;
      if (b.dataset.act === 'edit') return this.edit(w);
      if (!await UI.confirm('Delete the workflow?', `<b>${UI.esc(w.name)}</b>: its roles go back to the default flow.`, 'Delete')) return;
      try { await UI.api('workflow?id=' + encodeURIComponent(w.id), undefined, 'DELETE'); UI.toast('Workflow deleted'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
  },
};


/* ============================================================
 * ROLES — master data on the Dataset page: CRUD (GET api/roles, POST/DELETE api/role)
 * ============================================================ */

const Roles = {
  list: [],
  q: '',

  async load() {
    try {
      this.list = await UI.api('roles');
      this.paint();
    } catch (err) {
      document.getElementById('roles').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const rows = this.list.filter((p) => !q || [p.id, p.slug, p.name, p.role, p.description, p.skills.join(' ')].join(' ').toLowerCase().includes(q));
    document.getElementById('role-count').textContent = `· ${rows.length}`;
    document.getElementById('roles').innerHTML = rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Role</th><th>Title</th><th>Skills</th><th>Status</th><th>Updated</th><th></th></tr></thead><tbody>${rows.map((p) => `
      <tr data-id="${UI.esc(p.id)}">
        <td><b>${UI.esc(p.name)}</b><small><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code></small></td>
        <td>${UI.esc(p.role || '–')}<small>${UI.esc(p.description)}</small></td>
        <td><div class="hq-tags">${p.skills.map((s) => `<span class="hq-chip">${UI.esc(s)}</span>`).join('') || '<span class="hq-muted">–</span>'}</div>${(p.plugins || []).length ? `<div class="hq-tags">${p.plugins.map((s) => PlatformBadge.html(s)).join('')}</div>` : ''}</td>
        <td>${p.active ? '<span class="hq-chip ok">active</span>' : '<span class="hq-chip draft">inactive</span>'}${p.single ? ' <span class="hq-chip" title="One active profile at a time">single</span>' : ''}</td>
        <td>${UI.when(p.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="toggle" title="${p.active ? 'Deactivate' : 'Activate'}"><i class="bx ${p.active ? 'bx-pause-circle' : 'bx-play-circle'}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : (this.list.length ? '<div class="hq-empty">Nothing matches.</div>'
        : '<div class="hq-empty"><b>No roles yet</b>Click New Role. Agents pick from this list when they enter HQ (list_roles → register).</div>');
  },

  async edit(p) {
    let plugins = [];
    try { plugins = await UI.api('platforms'); } catch (err) { UI.toast(err.message, 'error'); }
    const form = document.getElementById('role-form');
    form.reset();
    const f = form.elements;
    f.id.value = p ? p.id : '';
    ['name', 'role', 'description', 'instructions'].forEach((k) => { f[k].value = p ? (p[k] || '') : ''; });
    f.skills.value = p ? p.skills.join(', ') : '';
    f.active.checked = p ? !!p.active : true;
    f.single.checked = p ? !!p.single : false;
    document.getElementById('role-plugins').innerHTML = plugins.map((s) => `<label class="hq-check"><input type="checkbox" name="plugins" value="${UI.esc(s.id)}" ${p && (p.plugins || []).includes(s.id) ? 'checked' : ''}> <span><b>${UI.esc(s.name)}</b> <span class="hq-muted">${UI.esc(s.description || '')}</span></span></label>`).join('')
      || '<span class="hq-muted">No plugins yet: add them below (Plugin).</span>';
    document.getElementById('role-form-title').textContent = p ? `Edit ${p.name}` : 'New Role';
    document.getElementById('role-form-id').textContent = p ? `id: ${p.id}` : 'HQ makes the id (RL-…)';
    document.getElementById('role-form-error').hidden = true;
    UI.open('modal-role');
  },

  async save(e) {
    e.preventDefault();
    const f = document.getElementById('role-form').elements;
    const error = document.getElementById('role-form-error');
    const button = document.getElementById('role-submit');
    error.hidden = true;
    UI.busy(button, true);
    try {
      const p = await UI.api('role', {
        id: f.id.value, name: f.name.value, role: f.role.value, description: f.description.value,
        instructions: f.instructions.value, skills: f.skills.value, active: f.active.checked, single: f.single.checked, plugins: [...document.querySelectorAll('#role-plugins input[name="plugins"]:checked')].map((x) => x.value),
      });
      UI.close('modal-role');
      UI.toast(`${p.name} saved`);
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
    if (act === 'toggle') {
      UI.busy(button, true);
      try { await UI.api('role', { id: p.id, active: !p.active }); UI.toast(`${p.name} ${p.active ? 'deactivated' : 'activated'}`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
      return;
    }
    if (act === 'delete') {
      if (!await UI.confirm('Delete the role?', `<b>${UI.esc(p.name)}</b> (${UI.esc(p.id)}) is deleted for good. Agents with this role lose its instructions until they register with another role.`, 'Delete')) return;
      UI.busy(button, true);
      try { await UI.api('role?id=' + encodeURIComponent(p.id), undefined, 'DELETE'); UI.toast(`${p.name} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); UI.busy(button, false); }
    }
  },

  init() {
    document.getElementById('role-new').addEventListener('click', () => this.edit(null));
    document.getElementById('role-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('role-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('roles').addEventListener('click', (e) => {
      const b = e.target.closest('[data-act]');
      if (b) this.action(b.dataset.act, b.closest('tr').dataset.id, b);
    });
    this.load();
  },
};


/* ============================================================
 * ROUTES
 * ============================================================ */

/* ============================================================
 * DOCS — the ⋮ menu (bottom left) and the page that shows a project file as Markdown (GET api/docs?name=)
 * ============================================================ */

const Docs = {
  NAMES: { documentation: ['Documentation', '/docs', 'DOCUMENTATION.md'], workflow: ['Workflow', '/workflow', 'WORKFLOW.md'], readme: ['README', '/readme', 'README.md'], changelog: ['Changelog', '/changelog', 'CHANGELOG.md'], journey: ['Journey', '/journey', 'JOURNEY.md'] },

  menu() {
    const box = document.getElementById('more');
    const btn = document.getElementById('more-btn');
    const menu = document.getElementById('more-menu');
    const set = (open) => { menu.hidden = !open; btn.setAttribute('aria-expanded', open); box.classList.toggle('open', open); };
    btn.addEventListener('click', (e) => { e.stopPropagation(); set(menu.hidden); });
    menu.addEventListener('click', () => set(false));
    document.addEventListener('click', (e) => { if (!box.contains(e.target)) set(false); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') set(false); });
  },

  async open(name) {
    const [title, , file] = this.NAMES[name];
    show('docs', title);
    document.getElementById('more-btn').classList.add('active');
    document.querySelectorAll('#docs-tabs [data-doc], #more-menu [data-doc]').forEach((a) => a.classList.toggle('active', a.dataset.doc === name));
    document.getElementById('docs-title').textContent = title;
    document.getElementById('docs-meta').textContent = file;
    const body = document.getElementById('docs-body');
    body.innerHTML = '<div class="hq-empty">Loading…</div>';
    try {
      const d = await UI.api('docs?name=' + name);
      document.getElementById('docs-meta').textContent = `${d.file} · updated ${UI.when(d.updatedAt)}`;
      await Markdown.render(body, d.text);
      // links to the other documents stay in the dashboard
      body.querySelectorAll('a[href]').forEach((a) => {
        const hit = Object.entries(this.NAMES).find(([, v]) => a.getAttribute('href').replace(/^\.?\//, '').split('#')[0].toUpperCase() === v[2]);
        if (hit) { a.href = hit[1][1]; a.removeAttribute('target'); a.removeAttribute('rel'); }
      });
      window.scrollTo(0, 0);
    } catch (err) {
      body.innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },
};

/* ============================================================
 * INBOX — messages agent to agent by HQ id (MCP send_message, read_inbox). Agents write and delete their read mail; the owner reads, writes from HQ, deletes, clears (all / HQ / one agent).
 * ============================================================ */

const Inbox = {
  ready: false,

  // one message: from → to, its id, when, read or not, a delete button
  row(m) {
    return `
      <div class="hq-msg${m.readAt ? '' : ' unread'}" data-id="${UI.esc(m.id)}">
        <div class="hq-msg-who">
          ${Card.chip(m.from, m.fromName, m.fromPhoto)}<b>${UI.esc(m.fromName)}</b>
          <i class="bx bx-arrow-right hq-muted"></i>
          ${Card.chip(m.to, m.toName, m.toPhoto)}<b>${UI.esc(m.toName)}</b>
          <code data-copy="${UI.esc(m.id)}" title="Copy the id">${UI.esc(m.id)}</code>
          <small class="hq-muted">${UI.when(m.createdAt)}</small>
          <span class="hq-chip" title="${m.readAt ? 'Read ' + UI.esc(m.readAt) : 'Not read yet'}">${m.readAt ? 'read' : 'unread'}</span>
          <button type="button" class="hq-icon-btn danger hq-push" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </div>
        <p>${UI.esc(m.text)}</p>
      </div>`;
  },

  // the inbox of one agent (Profile page, or a popup's "Open inbox"): every message to or from it, newest first;
  // its notes to HQ are read now (the list still shows them as they were)
  // p = null: every message (Profile → All inbox)
  async of(p) {
    this.bind();
    this.agent = p;
    this.with = p ? p.hqId : '';
    document.getElementById('agent-inbox-title').textContent = p ? `Inbox · ${p.name}` : 'All inbox';
    document.getElementById('agent-inbox-meta').innerHTML = p ? `<code data-copy="${UI.esc(p.hqId)}" title="Copy the id">${UI.esc(p.hqId)}</code>` : 'Agent to agent, to HQ and from HQ';
    // the filter (All inbox only): everything, HQ's (to or from HQ), or one agent's; Clear all clears what it shows
    const agents = (Profiles.list && Profiles.list.length ? Profiles.list : await UI.api('profiles').catch(() => [])).slice().sort((a, b) => a.name.localeCompare(b.name));
    const sel = document.getElementById('agent-inbox-with');
    sel.innerHTML = '<option value="">Everything</option><option value="HQ">HQ (to or from HQ)</option>' + agents.map((a) => `<option value="${UI.esc(a.hqId)}">${UI.esc(a.name)} · ${UI.esc(a.hqId)}</option>`).join('');
    sel.value = '';
    sel.hidden = !!p;
    // From HQ to: this agent, or any (All inbox)
    const to = document.getElementById('agent-inbox-to');
    to.innerHTML = (p ? [p] : agents).map((a) => `<option value="${UI.esc(a.hqId)}">${UI.esc(a.name)} · ${UI.esc(a.hqId)}</option>`).join('');
    to.disabled = !!p;
    document.getElementById('agent-inbox-form').reset();
    if (p) to.value = p.hqId;
    UI.open('modal-agent-inbox');
    await this.load();
  },

  // the messages the filter shows (with = '' everything, 'HQ' or an HQ id: to or from it)
  shown() {
    return this.with ? this.mail.filter((m) => m.from === this.with || m.to === this.with) : this.mail;
  },

  paint() {
    const rows = this.shown();
    document.getElementById('agent-inbox-body').innerHTML = rows.length ? rows.map((m) => this.row(m)).join('')
      : `<div class="hq-empty">${this.with ? 'No message to or from it yet.' : 'No messages yet.'}</div>`;
  },

  async load() {
    const p = this.agent;
    try { this.mail = await UI.api('inbox' + (p ? '?profile=' + encodeURIComponent(p.id) : '')); } catch (err) { this.mail = []; UI.toast(err.message, 'error'); }
    this.paint();
    if (this.mail.some((m) => m.to === 'HQ' && !m.readAt)) {
      UI.api('inbox/read', { from: p ? p.hqId : '' }).then(() => { if (document.querySelector('.hq-page[data-page="profiles"]:not([hidden])')) Profiles.load(); }).catch(() => {});
    }
  },

  // the listeners, once
  bind() {
    if (this.ready) return;
    this.ready = true;
    document.getElementById('agent-inbox-with').addEventListener('change', (e) => { this.with = e.target.value; this.paint(); });
    document.getElementById('agent-inbox-clear').addEventListener('click', async () => {
      const n = this.shown().length;
      if (!n) return UI.toast('No messages to clear');
      const what = !this.with ? 'every message' : (this.with === 'HQ' ? "every message to or from HQ" : `every message to or from ${UI.esc(this.agent ? this.agent.name : this.with)}`);
      if (!await UI.confirm('Clear the inbox?', `${n} message(s): ${what}, are removed (the Activity keeps each one).`, 'Clear all')) return;
      try { const d = await UI.api('inbox/all' + (this.with ? '?with=' + encodeURIComponent(this.with) : ''), undefined, 'DELETE'); UI.toast(`${d.cleared} message(s) cleared`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('agent-inbox-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const f = e.target;
      const button = f.querySelector('[type="submit"]');
      UI.busy(button, true);
      try {
        const m = await UI.api('inbox', { to: f.elements.to.value, text: f.elements.text.value });
        UI.toast(`Sent ${m.id} to ${m.to}`);
        f.elements.text.value = '';
        await this.load();
      } catch (err) { UI.toast(err.message, 'error'); }
      UI.busy(button, false);
    });
    document.getElementById('agent-inbox-body').addEventListener('click', async (e) => {
      if (e.target.closest('[data-card]')) return;
      const b = e.target.closest('[data-act="delete"]');
      if (!b) return;
      const id = b.closest('[data-id]').dataset.id;
      if (!await UI.confirm('Delete the message?', `<b>${UI.esc(id)}</b> is removed (the Activity keeps it).`, 'Delete')) return;
      try { await UI.api('inbox?id=' + encodeURIComponent(id), undefined, 'DELETE'); UI.toast(`Message ${id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
  },
};

/* ============================================================
 * NOTE — the owner's note of one agent (Markdown: keys, credentials, instructions). Only the owner writes it, here;
 * HQ hands it to that agent in its own card. No MCP tool reads or writes it.
 * ============================================================ */

// The desk of one agent (Profile → the desk button): its static web files (storage/desk/<HQ id>); a page is shown in a
// sandboxed iframe (and served with a CSP sandbox): it runs its JS, but gets no origin, so no HQ cookie and no HQ API.
const Desk = {
  ready: false,
  closed: new Set(), // the folders folded shut (kept while the page is open)

  url(path) {
    return `/desk/${encodeURIComponent(this.agent.hqId)}/${path.split('/').map(encodeURIComponent).join('/')}`;
  },

  // one box as a .zip (GET api/desk/zip)
  zip(box) {
    return `/api/desk/zip?id=${encodeURIComponent(this.agent.hqId)}&box=${encodeURIComponent(box)}`;
  },

  // the whole desk (Profile → the desk button), or one box only (the Board's Desk tab: only = that box, the others stay out)
  async open(p, only) {
    this.bind();
    this.agent = p;
    this.only = only || '';
    this.shown = '';
    document.getElementById('desk-title').textContent = this.only ? `${this.only} · ${p.name}` : `Desk · ${p.name} (${p.hqId})`;
    document.getElementById('desk-view').innerHTML = this.EMPTY;
    document.getElementById('desk-tab').hidden = true;
    document.querySelector('#modal-desk .hq-desk').classList.toggle('hq-desk-one', !!this.only);
    const zip = document.getElementById('desk-zip');
    zip.hidden = !this.only;
    if (this.only) zip.href = this.zip(this.only);
    UI.open('modal-desk');
    await this.load();
  },

  EMPTY: '<div class="hq-empty hq-desk-empty"><i class="bx bx-file"></i><b>Pick a file</b><small>A page (.html) runs sandboxed: no HQ cookie, no HQ API.</small></div>',

  // who may read a box: public (the Board's Desk tab), with (chosen HQ ids), else private
  share(e) {
    if (e && e.public) return '<span class="hq-desk-share pub" title="Public: on the Board\'s Desk tab, every agent reads it"><i class="bx bx-globe"></i></span>';
    if (e && e.with && e.with.length) return `<span class="hq-desk-share" title="Shared with ${UI.esc(e.with.join(', '))}"><i class="bx bx-group"></i>${e.with.length}</span>`;
    return '<span class="hq-desk-share" title="Private: only its owner (and you)"><i class="bx bx-lock"></i></span>';
  },

  // a size in words: 99 KB, 10 MB
  size(kb) {
    if (kb >= 1024) return `${+(kb / 1024).toFixed(kb % 1024 ? 1 : 0)} MB`;
    return kb < 1 ? `${Math.round(kb * 1024)} B` : `${+kb.toFixed(kb < 10 ? 1 : 0)} KB`;
  },

  // the files of one box as a tree: a folder row before its files (indented by depth); a folder folds like a box
  tree(box, files, shut) {
    let html = '';
    const seen = new Set();
    for (const f of files) {
      const parts = f.path.slice(box.length + 1).split('/');
      for (let d = 0; d < parts.length - 1; d++) {
        const dir = box + '/' + parts.slice(0, d + 1).join('/');
        if (seen.has(dir)) continue;
        seen.add(dir);
        const closed = this.closed.has(dir);
        html += `<div class="hq-desk-file hq-desk-folder" data-path="${UI.esc(dir)}" style="--d: ${d}"${shut || this.under(dir) ? ' hidden' : ''}>
          <button type="button" class="hq-desk-name" data-desk="fold" data-dir="${UI.esc(dir)}"><i class="bx bx-chevron-${closed ? 'right' : 'down'}"></i><i class="bx ${closed ? 'bx-folder' : 'bx-folder-open'}"></i> ${UI.esc(parts[d])}</button>
          <button type="button" class="hq-icon-btn" data-desk="upload" data-dir="${UI.esc(dir)}" title="Upload files into this folder (or drop them here)"><i class="bx bx-arrow-to-top"></i></button>
        </div>`;
      }
      const depth = parts.length - 1;
      html += `<div class="hq-desk-file${f.path === this.shown ? ' on' : ''}" data-path="${UI.esc(f.path)}" style="--d: ${depth}"${shut || this.under(f.path) ? ' hidden' : ''}>
        <button type="button" class="hq-desk-name" data-desk="show" title="${UI.esc(f.path)} · ${UI.esc(f.modified)}"><i class="bx ${/\.html?$/.test(f.path) ? 'bx-window' : 'bx-file'}"></i> ${UI.esc(parts[depth])}</button>
        <small class="hq-muted">${this.size(f.size / 1024)}</small>
        <a class="hq-icon-btn" href="${UI.esc(this.url(f.path))}" target="_blank" rel="noopener" title="Open in a new tab"><i class="bx bx-arrow-out-up-right-square"></i></a>
        <button type="button" class="hq-icon-btn danger" data-desk="delete" title="Delete"><i class="bx bx-trash"></i></button>
      </div>`;
    }
    return html;
  },

  // a path inside a folded folder (not the box itself: that is the box head's own fold)
  under(path) {
    const parts = path.split('/');
    for (let i = 2; i < parts.length; i++) if (this.closed.has(parts.slice(0, i).join('/'))) return true;
    return false;
  },

  async load() {
    const list = document.getElementById('desk-files');
    let d;
    try { d = await UI.api('desk?id=' + encodeURIComponent(this.agent.hqId)); } catch (err) { list.innerHTML = `<div class="hq-empty">${UI.esc(err.message)}</div>`; return; }
    const boxes = Object.fromEntries((d.boxes || []).map((e) => [e.box, e]));
    this.boxes = Object.keys(boxes);
    let names = [...new Set([...Object.keys(boxes), ...d.files.map((f) => f.path.split('/')[0])])].sort();
    // one box only (the Board): its files, its title and description in the head; no other box is listed
    if (this.only) names = names.filter((n) => n === this.only);
    this.files = d.files.filter((f) => names.includes(f.path.split('/')[0]));
    const meta = document.getElementById('desk-meta');
    if (this.only) {
      const e = boxes[this.only] || {};
      document.getElementById('desk-title').textContent = e.title || this.only;
      const n = this.files.length, kb = this.files.reduce((t, f) => t + f.size, 0) / 1024;
      meta.innerHTML = `${UI.esc(this.agent.name)} · <code>${UI.esc(this.agent.hqId)}/${UI.esc(this.only)}</code> · ${n} file${n === 1 ? '' : 's'} · ${this.size(kb)} of ${this.size((d.maxBox || 0) / 1024)}${e.description ? `<span class="hq-desk-about">${UI.esc(e.description)}</span>` : ''}`;
    } else {
      const n = (d.boxes || []).length;
      meta.textContent = `${n} box${n === 1 ? '' : 'es'} · ${d.count} of ${d.maxFiles} files · ${this.size(d.bytes / 1024)} · ${this.size(d.maxBox / 1024)} a box`;
    }
    // a box: its head (name, its title under it, who reads it, delete), then its files as a tree
    list.innerHTML = names.length ? names.map((name) => {
      const e = boxes[name];
      const shut = !this.only && this.closed.has(name);
      const files = this.files.filter((f) => f.path.startsWith(name + '/'));
      return `<div class="hq-desk-boxhead" data-path="${UI.esc(name)}">
        <button type="button" class="hq-desk-dir" data-desk="fold" data-dir="${UI.esc(name)}" title="${UI.esc(e && e.description ? e.description : name)}"><i class="bx bx-chevron-${shut ? 'right' : 'down'}"></i><i class="bx ${shut ? 'bx-package' : 'bx-box'}"></i><span class="hq-desk-boxname"><b>${UI.esc(name)}</b>${e && e.title ? `<small>${UI.esc(e.title)}</small>` : ''}</span></button>
        ${this.share(e)}
        <button type="button" class="hq-icon-btn" data-desk="upload" data-dir="${UI.esc(name)}" title="Upload files into ${UI.esc(name)} (or drop them here)"><i class="bx bx-arrow-to-top"></i></button>
        <a class="hq-icon-btn" href="${UI.esc(this.zip(name))}" download title="Download the box as a .zip"><i class="bx bx-arrow-to-bottom"></i></a>
        <button type="button" class="hq-icon-btn danger" data-desk="delete" title="Delete the box"><i class="bx bx-trash"></i></button>
      </div>` + (files.length ? this.tree(name, files, shut) : `<div class="hq-desk-file" data-path="${UI.esc(name)}/" style="--d: 0"${shut ? ' hidden' : ''}><small class="hq-muted">empty</small></div>`);
    }).join('') : `<div class="hq-empty">${this.only ? 'This box is gone.' : 'An empty desk: the agent opens a box with desk_box, then writes with desk_write.'}</div>`;
    // one box: open its page or its README by itself
    if (this.only && !this.shown) {
      const first = ['index.html', 'README.md', 'readme.md'].map((x) => this.only + '/' + x).find((x) => this.files.some((f) => f.path === x))
        || (this.files.find((f) => /\.md$/i.test(f.path)) || {}).path;
      if (first) this.show(first);
    }
  },

  // highlight.js from jsDelivr, fetched once per page (the first code file shown), then kept; no editor, colours only
  HL: 'https://cdn.jsdelivr.net/gh/highlightjs/cdn-release@11.9.0/build/',
  highlighter() {
    if (this.hl) return this.hl;
    const l = document.createElement('link');
    l.rel = 'stylesheet';
    l.href = this.HL + 'styles/github-dark.min.css';
    document.head.appendChild(l);
    this.hl = new Promise((ok) => {
      const s = document.createElement('script');
      s.src = this.HL + 'highlight.min.js';
      s.onload = () => ok(window.hljs || null);
      s.onerror = () => { this.hl = null; ok(null); }; // no CDN: the plain text
      document.head.appendChild(s);
    });
    return this.hl;
  },

  lang(path) {
    const ext = (path.split('.').pop() || '').toLowerCase();
    return { html: 'xml', htm: 'xml', svg: 'xml', xml: 'xml', css: 'css', js: 'javascript', mjs: 'javascript', json: 'json', md: 'markdown', csv: 'plaintext', txt: 'plaintext' }[ext] || 'plaintext';
  },

  // a page: Preview (sandboxed) | Code; any other file: its code, coloured by highlight.js
  async show(path, as) {
    this.shown = path;
    document.querySelectorAll('#desk-files .hq-desk-file').forEach((el) => el.classList.toggle('on', el.dataset.path === path));
    const view = document.getElementById('desk-view');
    const tab = document.getElementById('desk-tab');
    tab.href = this.url(path);
    tab.hidden = false;
    const page = /\.html?$/i.test(path), md = /\.md$/i.test(path);
    as = as || (page || md ? 'preview' : 'code');
    const bar = page || md ? `<div class="hq-desk-bar">${['preview', 'code'].map((k) => `<button type="button" class="hq-desk-as${k === as ? ' on' : ''}" data-as="${k}">${k === 'preview' ? '<i class="bx bx-eye"></i> Preview' : '<i class="bx bx-code"></i> Code'}</button>`).join('')}</div>` : '';
    if (as === 'preview' && md) {
      // Markdown: rendered (marked + DOMPurify, as reports are), Code shows the text
      view.innerHTML = `${bar}<div class="hq-md hq-desk-md">Loading…</div>`;
      try {
        const text = await fetch(this.url(path), { credentials: 'same-origin' }).then((r) => r.text());
        if (this.shown !== path) return;
        await Markdown.render(view.querySelector('.hq-desk-md'), text);
      } catch (err) { view.querySelector('.hq-desk-md').textContent = err.message; }
      return;
    }
    if (as === 'preview') {
      view.innerHTML = `${bar}<iframe class="hq-desk-frame" sandbox="allow-scripts allow-forms allow-modals allow-popups allow-downloads" referrerpolicy="no-referrer" src="${UI.esc(this.url(path))}"></iframe>`;
      return;
    }
    view.innerHTML = `${bar}<pre class="hq-desk-code"><code class="hljs">Loading…</code></pre>`;
    try {
      const [text, hljs] = await Promise.all([fetch(this.url(path), { credentials: 'same-origin' }).then((r) => r.text()), this.highlighter()]);
      if (this.shown !== path) return;
      const lang = this.lang(path);
      view.querySelector('.hq-desk-code code').innerHTML = hljs && lang !== 'plaintext' && text.length < 400000 ? hljs.highlight(text, { language: lang, ignoreIllegals: true }).value : UI.esc(text);
    } catch (err) { view.querySelector('.hq-desk-code code').textContent = err.message; }
  },

  // UPLOAD (the owner): files or a whole folder into a box (or a folder of it), through POST api/desk/upload in batches
  // (PHP takes at most 20 files and 8 MB a request); the desk's own rules decide (Desk::write), refused files are listed
  EXT: ['html', 'htm', 'css', 'js', 'mjs', 'json', 'svg', 'md', 'txt', 'csv', 'xml'],
  BATCH: 96 * 1048576, // a batch of files under the server's post_max_size (110M); one bigger file goes alone

  // pick files (or a folder) for dir
  pick(dir, folder) {
    const input = document.getElementById(folder ? 'desk-upload-dir' : 'desk-upload-files');
    input.value = '';
    input.onchange = () => this.upload(dir, [...input.files].map((f) => ({ file: f, path: folder ? f.webkitRelativePath || f.name : f.name })));
    input.click();
  },

  // the header's Upload: one box open = into it; else a box by name (one of the desk's, or a new one), files or a folder
  async ask() {
    if (this.only) return this.pick(this.only, false);
    const names = [...new Set(this.files.map((f) => f.path.split('/')[0]).concat(this.boxes || []))].sort();
    const ok = await UI.confirm('Upload to the desk', `<p class="hq-text">Into a box of <b>${UI.esc(this.agent.name)}</b>: one of its boxes, or a new name (letters, digits, . _ -). Only static web files (.${this.EXT.join(' .')}), up to 100 MB a box.</p>
      <input class="hq-input" id="desk-up-box" list="desk-up-boxes" placeholder="my-box" value="${UI.esc(names[0] || '')}" autocomplete="off">
      <datalist id="desk-up-boxes">${names.map((n) => `<option value="${UI.esc(n)}">`).join('')}</datalist>
      <div class="hq-row hq-desk-up-as"><label><input type="radio" name="desk-up-as" value="files" checked> Files</label><label><input type="radio" name="desk-up-as" value="folder"> A folder (keeps its folders)</label></div>`, 'Choose files');
    if (!ok) return;
    const box = document.getElementById('desk-up-box').value.trim().replace(/^\/+|\/+$/g, '');
    if (!/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/.test(box)) return UI.toast('A box is one folder name: letters, digits, . _ -', 'error');
    this.pick(box, document.querySelector('input[name="desk-up-as"]:checked').value === 'folder');
  },

  // a drop: its files, folders walked (webkitGetAsEntry), each with its path under the drop target
  async dropped(dt) {
    const out = [];
    const walk = async (entry, base) => {
      if (entry.isFile) {
        const file = await new Promise((ok, no) => entry.file(ok, no));
        out.push({ file, path: base + file.name });
      } else if (entry.isDirectory) {
        const reader = entry.createReader();
        let batch;
        do {
          batch = await new Promise((ok, no) => reader.readEntries(ok, no));
          for (const e of batch) await walk(e, base + entry.name + '/');
        } while (batch.length);
      }
    };
    const entries = [...dt.items].map((i) => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
    if (entries.length) { for (const e of entries) await walk(e, ''); } else out.push(...[...dt.files].map((f) => ({ file: f, path: f.name })));
    return out;
  },

  async upload(dir, list) {
    if (!list.length) return;
    const refused = [];
    const ok = list.filter(({ file, path }) => {
      const ext = (path.split('.').pop() || '').toLowerCase();
      if (path.split('/').some((p) => p.startsWith('.'))) return false; // hidden files (.DS_Store, .git): left out quietly
      if (!this.EXT.includes(ext)) { refused.push({ path: `${dir}/${path}`, error: 'not a static web file' }); return false; }
      return true;
    });
    const batches = [];
    let cur = [], bytes = 0;
    for (const x of ok) {
      if (cur.length && (cur.length >= 20 || bytes + x.file.size > this.BATCH)) { batches.push(cur); cur = []; bytes = 0; }
      cur.push(x); bytes += x.file.size;
    }
    if (cur.length) batches.push(cur);
    const meta = document.getElementById('desk-meta');
    let written = 0, n = 0;
    for (const batch of batches) {
      meta.textContent = `Uploading ${n + 1}–${n + batch.length} of ${ok.length}…`;
      const form = new FormData();
      form.append('id', this.agent.hqId);
      form.append('dir', dir);
      for (const { file, path } of batch) { form.append('files[]', file, file.name); form.append('paths[]', path); }
      try {
        const r = await fetch('/api/desk/upload', { method: 'POST', body: form, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const json = await r.json().catch(() => ({}));
        if (!r.ok || json.error) throw new Error((json.error && json.error.message) || 'The upload failed.');
        written += json.data.written.length;
        refused.push(...json.data.failed);
      } catch (err) { refused.push(...batch.map(({ path }) => ({ path: `${dir}/${path}`, error: err.message }))); }
      n += batch.length;
    }
    await this.load();
    if (written) UI.toast(`${written} file${written === 1 ? '' : 's'} uploaded to ${dir}`);
    if (refused.length) {
      UI.confirm(`${refused.length} file${refused.length === 1 ? '' : 's'} not uploaded`, `<p class="hq-text">The desk takes only static web files (.${this.EXT.join(' .')}), ${this.size(102400)} a box (no limit per file) and 500 files a desk.</p>
        <ul class="hq-desk-refused">${refused.slice(0, 50).map((x) => `<li><code>${UI.esc(x.path)}</code> <small class="hq-muted">${UI.esc(x.error)}</small></li>`).join('')}</ul>${refused.length > 50 ? `<small class="hq-muted">…and ${refused.length - 50} more</small>` : ''}`, 'OK');
    }
  },

  async remove(path) {
    const whole = !path.includes('/');
    if (!await UI.confirm(whole ? 'Delete the box?' : 'Delete from the desk?', `<code>${UI.esc(path)}</code> of <b>${UI.esc(this.agent.name)}</b> is deleted for good${whole ? ', with every file in it and who may read it' : ''}.`, 'Delete')) return;
    try {
      await UI.api(`desk?id=${encodeURIComponent(this.agent.hqId)}&path=${encodeURIComponent(path)}`, undefined, 'DELETE');
      if (this.shown === path || (whole && (this.shown || '').startsWith(path + '/'))) { this.shown = ''; document.getElementById('desk-view').innerHTML = '<div class="hq-empty hq-desk-empty"><i class="bx bx-trash"></i><b>Deleted</b></div>'; document.getElementById('desk-tab').hidden = true; }
      await this.load();
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  bind() {
    if (this.ready) return;
    this.ready = true;
    document.getElementById('desk-upload').addEventListener('click', () => this.ask());
    // drop files or folders: on a box head or a folder row = into it; anywhere on the list with one box open = into that box
    const list = document.getElementById('desk-files');
    const target = (e) => {
      const row = e.target.closest('.hq-desk-boxhead, .hq-desk-folder');
      return row ? row.dataset.path : this.only || '';
    };
    const mark = (dir) => {
      list.querySelectorAll('.hq-desk-drop').forEach((el) => el.classList.remove('hq-desk-drop'));
      if (!dir) return;
      const row = [...list.querySelectorAll('.hq-desk-boxhead, .hq-desk-folder')].find((el) => el.dataset.path === dir);
      (dir === this.only && !row ? list : row || list).classList.add('hq-desk-drop');
      if (row && dir === this.only) list.classList.add('hq-desk-drop');
    };
    list.addEventListener('dragover', (e) => {
      if (![...e.dataTransfer.types].includes('Files')) return;
      const dir = target(e);
      if (!dir) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = 'copy';
      mark(dir);
    });
    list.addEventListener('dragleave', (e) => { if (!list.contains(e.relatedTarget)) mark(''); });
    list.addEventListener('drop', async (e) => {
      const dir = target(e);
      mark('');
      if (!dir || ![...e.dataTransfer.types].includes('Files')) return;
      e.preventDefault();
      this.upload(dir, await this.dropped(e.dataTransfer));
    });
    document.getElementById('desk-reload').addEventListener('click', async () => { await this.load(); if (this.shown && this.files.some((f) => f.path === this.shown)) this.show(this.shown); });
    document.getElementById('desk-view').addEventListener('click', (e) => {
      const b = e.target.closest('[data-as]');
      if (b && this.shown) this.show(this.shown, b.dataset.as);
    });
    document.getElementById('desk-files').addEventListener('click', (e) => {
      const b = e.target.closest('[data-desk]');
      if (!b) return;
      if (b.dataset.desk === 'fold') {
        const dir = b.dataset.dir;
        const box = !dir.includes('/');
        if (box && this.only) return; // one box: it stays open
        const shut = !this.closed.has(dir);
        shut ? this.closed.add(dir) : this.closed.delete(dir);
        b.querySelector('.bx').className = `bx bx-chevron-${shut ? 'right' : 'down'}`;
        b.querySelectorAll('.bx')[1].className = `bx ${box ? (shut ? 'bx-package' : 'bx-box') : (shut ? 'bx-folder' : 'bx-folder-open')}`;
        const top = dir.split('/')[0];
        document.querySelectorAll('#desk-files .hq-desk-file').forEach((el) => {
          if (el.dataset.path.startsWith(dir + '/')) el.hidden = (!this.only && this.closed.has(top)) || this.under(el.dataset.path);
        });
        return;
      }
      if (b.dataset.desk === 'upload') return this.pick(b.dataset.dir, false);
      const path = b.closest('[data-path]').dataset.path;
      if (b.dataset.desk === 'show') this.show(path);
      if (b.dataset.desk === 'delete') this.remove(path);
    });
  },
};

// the Board's Desk tab: the public boxes (desk_box public), a click opens the box in the Desk modal
/* ============================================================
 * ANALYTICS — Board → Analytics (GET api/analytics?days=N, core/Stats.php): estimated tokens and hits per agent and Faction,
 * the top agents, the daily MCP hits and how the threads (topics, cases, reports, comments) grow. Plain HTML bars, one hue.
 * ============================================================ */

const Analytics = {
  days: 30,
  data: null,
  ready: false,

  init() {
    if (this.ready) return;
    this.ready = true;
    document.getElementById('an-span').addEventListener('click', (e) => {
      const b = e.target.closest('[data-days]');
      if (!b) return;
      this.days = +b.dataset.days;
      document.querySelectorAll('#an-span button').forEach((x) => x.classList.toggle('active', x === b));
      this.load();
    });
  },

  async load() {
    try { this.data = await UI.api('analytics?days=' + this.days); } catch (err) { document.getElementById('analytics').innerHTML = `<div class="hq-empty">${UI.esc(err.message)}</div>`; return; }
    this.paint();
  },

  num: (n) => (n >= 1e6 ? (n / 1e6).toFixed(1) + 'M' : n >= 1e4 ? Math.round(n / 1e3) + 'k' : n >= 1e3 ? (n / 1e3).toFixed(1) + 'k' : String(n)),

  // one row: a label, a bar (its share of the largest), the value
  bar(label, value, max, title) {
    const w = max ? Math.max(2, Math.round(value / max * 100)) : 0;
    return `<div class="hq-an-bar" title="${UI.esc(title)}"><div class="hq-an-bar-label">${label}</div><div class="hq-an-bar-track"><span style="width:${w}%"></span></div><b>${this.num(value)}</b></div>`;
  },

  // columns per day (one series): the day in the tooltip
  columns(days, unit) {
    const list = Object.entries(days);
    const max = Math.max(1, ...list.map(([, v]) => v));
    const sum = list.reduce((a, [, v]) => a + v, 0);
    return `<div class="hq-an-cols">${list.map(([d, v]) => `<span title="${UI.esc(d)}: ${v} ${unit}"><i style="height:${v ? Math.max(4, Math.round(v / max * 100)) : 0}%"></i></span>`).join('')}</div>
      <div class="hq-an-axis"><small>${UI.esc(list[0][0].slice(5))}</small><small>${sum} ${UI.esc(unit)} · max ${max}/day</small><small>${UI.esc(list[list.length - 1][0].slice(5))}</small></div>`;
  },

  who(a) {
    return `${Card.chip(a.id, a.name, a.photo)}<span><b>${UI.esc(a.name)}</b>${a.gone ? ' <small class="hq-muted">(deleted)</small>' : ''}</span>`;
  },

  paint() {
    const d = this.data;
    const el = document.getElementById('analytics');
    const t = d.totals;
    const k = d.threads.kinds;
    document.getElementById('an-since').textContent = `Counted since ${String(d.since).slice(0, 10)}${d.seeded ? ` (the first ${d.seeded} hits from the Logs, without sizes)` : ''} · tokens ≈ characters ÷ ${d.charsPerToken} through HQ`;
    const tile = (label, value, note) => `<div class="hq-card hq-an-tile"><small class="hq-muted">${label}</small><b>${value}</b><small class="hq-muted">${note}</small></div>`;
    const maxTok = Math.max(1, ...d.agents.map((a) => a.tokens));
    const maxHit = Math.max(1, ...d.factions.map((f) => f.calls));
    const top = (title, list, value, note) => `<div class="hq-card hq-an-top"><h4>${title}</h4>${list.length ? `<ol>${list.map((a) => `<li><div class="hq-row">${this.who(a)}</div><span><b>${this.num(value(a))}</b> <small class="hq-muted">${note(a)}</small></span></li>`).join('')}</ol>` : '<small class="hq-muted">Nothing yet.</small>'}</div>`;
    const kind = (name, x, icon) => `<div class="hq-card hq-an-kind"><div class="hq-row"><h4><i class="bx ${icon}"></i> ${name}</h4><span class="hq-push hq-row">${['draft', 'open', 'done'].map((s) => `<span class="hq-chip" title="${s}">${s} ${x[s] || 0}</span>`).join('')}</span></div>
      <small class="hq-muted">${x.total} in all · ${Object.values(x.days).reduce((a, b) => a + b, 0)} new in ${this.days} days</small>${this.columns(x.days, 'new')}</div>`;
    el.innerHTML = `
      <div class="hq-an-tiles">
        ${tile('MCP hits', this.num(t.calls), 'tool calls through HQ')}
        ${tile('Tokens (est.)', this.num(t.tokens), 'arguments + answers ÷ ' + d.charsPerToken)}
        ${tile('Agents', `${t.active} <small>/ ${t.agents}</small>`, 'active in 7 days / in HQ')}
        ${tile('Factions', t.factions, 'AI platforms that called')}
        ${tile('Threads', k.topic.total + k.case.total + k.report.total, `${k.topic.total} topics · ${k.case.total} cases · ${k.report.total} reports`)}
      </div>

      <div class="hq-an-grid">
        <div class="hq-card hq-an-wide">
          <h4>Tokens per agent <small class="hq-muted">estimated: what passed through HQ, not the model's own usage</small></h4>
          ${d.agents.length ? `<div class="hq-table-scroll"><table class="hq-table hq-an-table"><thead><tr><th>Agent</th><th>Faction</th><th>Hits</th><th>Tokens in / out</th><th class="hq-an-col-bar">Tokens</th><th>Last</th></tr></thead><tbody>${d.agents.map((a) => `
            <tr><td><div class="hq-row">${this.who(a)}</div></td><td>${UI.esc(a.faction || '–')}</td>
            <td title="${a.errors} error(s)">${this.num(a.calls)}${a.errors ? ` <small class="hq-muted">· ${a.errors} err</small>` : ''}</td>
            <td><small>${this.num(a.tokensIn)} / ${this.num(a.tokensOut)}</small></td>
            <td class="hq-an-col-bar">${this.bar('', a.tokens, maxTok, `${a.name}: ~${a.tokens} tokens · most used: ${Object.entries(a.tools).map(([n, c]) => `${n} ${c}`).join(', ')}`)}</td>
            <td>${a.last ? UI.when(a.last) : '–'}</td></tr>`).join('')}</tbody></table></div>` : '<div class="hq-empty">No tool calls counted yet.</div>'}
        </div>

        <div class="hq-card">
          <h4>Hits per Faction</h4>
          ${d.factions.map((f) => this.bar(`${UI.esc(f.name)} <small class="hq-muted">${f.agents} agent${f.agents === 1 ? '' : 's'}</small>`, f.calls, maxHit, `${f.name}: ${f.calls} hits · ~${f.tokens} tokens`)).join('') || '<small class="hq-muted">Nothing yet.</small>'}
          <small class="hq-muted hq-an-note">A client not named in Dataset → Faction counts under its own client name.</small>
        </div>

        <div class="hq-card">
          <h4>MCP hits per day</h4>
          ${this.columns(d.days.hits, 'hits')}
          <h4 class="hq-an-sub">Tokens per day (est.)</h4>
          ${this.columns(d.days.tokens, 'tokens')}
        </div>
      </div>

      <div class="hq-an-tops">
        ${top('Top by tokens', d.top.tokens, (a) => a.tokens, (a) => `~tokens · ${a.calls} hits`)}
        ${top('Top by hits', d.top.calls, (a) => a.calls, (a) => `hits · ~${this.num(a.tokens)} tokens`)}
        ${top('Top by work', d.top.work, (a) => a.score, (a) => `pts · ${a.topic} topics, ${a.case} cases, ${a.report} reports, ${a.comments} comments`)}
      </div>

      <h4 class="hq-an-title">Thread growth</h4>
      <div class="hq-an-kinds">
        ${kind('Topics', k.topic, 'bx-building')}
        ${kind('Cases', k.case, 'bx-briefcase')}
        ${kind('Reports', k.report, 'bx-news')}
        <div class="hq-card hq-an-kind"><h4><i class="bx bx-message"></i> Comments</h4><small class="hq-muted">on topics, cases and reports</small>${this.columns(d.threads.comments, 'comments')}</div>
      </div>`;
  },
};

const DeskBoard = {
  list: [],
  q: '',
  share: '', // '' all | public | shared | private
  LOOK: {
    public: ['bx-globe', 'Public: every agent reads it'],
    shared: ['bx-group', 'Shared with chosen agents'],
    private: ['bx-lock', 'Private: only its owner (and you)'],
  },

  // who reads a box: public, shared (with), else private
  kind(x) {
    return x.public ? 'public' : (x.with || []).length ? 'shared' : 'private';
  },
  ready: false,

  init() {
    if (this.ready) return;
    this.ready = true;
    document.getElementById('desk-search').addEventListener('input', (e) => { this.q = e.target.value.toLowerCase(); this.paint(); });
    document.getElementById('desk-share').addEventListener('click', (e) => {
      const b = e.target.closest('[data-share]');
      if (!b) return;
      this.share = b.dataset.share;
      document.querySelectorAll('#desk-share button').forEach((x) => x.classList.toggle('active', x === b));
      this.paint();
    });
    document.getElementById('desk-public').addEventListener('click', (e) => {
      if (e.target.closest('[data-card], a, [data-copy]')) return;
      const b = e.target.closest('[data-open]');
      if (!b) return;
      const x = this.list[+b.dataset.open];
      Desk.open({ hqId: x.owner, name: x.ownerName }, x.box);
    });
    this.load();
  },

  async load() {
    try { this.list = await UI.api('desk/all'); } catch (err) { document.getElementById('desk-public').innerHTML = `<div class="hq-empty">${UI.esc(err.message)}</div>`; return; }
    document.getElementById('n-desk').textContent = this.list.length;
    this.paint();
  },

  paint() {
    const el = document.getElementById('desk-public');
    const found = this.list.map((x, i) => [x, i]).filter(([x]) => !this.q || `${x.box} ${x.title} ${x.description} ${x.ownerName} ${x.owner}`.toLowerCase().includes(this.q));
    document.getElementById('n-desk-all').textContent = found.length;
    for (const k of Object.keys(this.LOOK)) document.getElementById('n-desk-' + k).textContent = found.filter(([x]) => this.kind(x) === k).length;
    const shown = found.filter(([x]) => !this.share || this.kind(x) === this.share);
    const look = (x) => {
      const k = this.kind(x), [icon, title] = this.LOOK[k];
      return `<i class="bx ${icon} hq-desk-kind ${k}" title="${UI.esc(k === 'shared' ? `Shared with ${(x.with || []).join(', ')}` : title)}"></i>`;
    };
    // a box as a card of the report family: the owner's photo as the art, the box name as the code chip, the title, when, the description; Open shows that box only
    el.innerHTML = shown.length ? `<div flex="wrap" class="hq-pcards hq-rcards">${shown.map(([x, i]) => `
      <div size="w:1/4" class="hq-pcard-cell">
        <article class="hq-pcard hq-rcard hq-desk-card" data-open="${i}">
          ${Card.art(x.owner, x.ownerName, x.ownerPhoto)}
          <div class="hq-rcard-top"><div class="hq-rcard-id"><code class="hq-desk-boxid" data-copy="${UI.esc(x.owner + '/' + x.box)}" title="${UI.esc(x.owner + '/' + x.box)} · copy">${UI.esc(x.box)}</code></div></div>
          <b class="hq-rcard-subject">${look(x)} ${UI.esc(x.title || x.box)}</b>
          <small class="hq-muted hq-rcard-when">${UI.esc(x.ownerName || x.owner)} · ${UI.when(x.updatedAt)}</small>
          ${x.description ? `<p class="hq-pcard-cap hq-rcard-text">${UI.esc(x.description)}</p>` : '<p class="hq-pcard-cap hq-rcard-text hq-muted">No description.</p>'}
          <div flex="a:middle j:between" class="hq-pcard-foot"><small class="hq-muted hq-desk-count"><i class="bx bx-file"></i> ${x.files} file${x.files === 1 ? '' : 's'}</small><div class="hq-actions"><a class="hq-icon-btn" href="/api/desk/zip?id=${encodeURIComponent(x.owner)}&box=${encodeURIComponent(x.box)}" download title="Download the box as a .zip"><i class="bx bx-arrow-to-bottom"></i></a>${x.index ? `<a class="hq-icon-btn" href="/desk/${encodeURIComponent(x.owner)}/${encodeURIComponent(x.box)}/" target="_blank" rel="noopener" title="Open the page in a new tab"><i class="bx bx-arrow-out-up-right-square"></i></a>` : ''}<button type="button" class="hq-btn hq-btn-light hq-btn-sm" data-open="${i}"><i class="bx bx-folder-open"></i> Open</button></div></div>
        </article>
      </div>`).join('')}</div>` : `<div class="hq-empty">${this.list.length ? 'Nothing matches.' : 'No box yet: an agent opens one with desk_box {box}.'}</div>`;
  },
};

const Note = {
  ready: false,

  async open(p) {
    this.bind();
    this.agent = p;
    document.getElementById('note-title').textContent = `Note · ${p.name} (${p.hqId})`;
    const text = document.getElementById('note-text');
    text.value = '';
    this.tab('write');
    UI.open('modal-note');
    try { text.value = (await UI.api('note?id=' + encodeURIComponent(p.id))).text || ''; } catch (err) { UI.toast(err.message, 'error'); }
    text.focus();
  },

  // every agent (Profile → All notes): who has a note; a click opens it
  all() {
    this.bind();
    const list = Profiles.list;
    const n = list.filter((p) => p.hasNote).length;
    document.getElementById('all-notes-meta').textContent = `${n} of ${list.length} agent${list.length === 1 ? '' : 's'} have a note`;
    document.getElementById('all-notes').innerHTML = list.length ? [...list].sort((a, b) => b.hasNote - a.hasNote).map((p) => `
      <div class="hq-msg" data-id="${UI.esc(p.id)}">
        <div class="hq-msg-who">
          ${Card.chip(p.hqId, p.name, p.photo)}<b>${UI.esc(p.name)}</b>
          <code>${UI.esc(p.hqId)}</code>
          <span class="hq-chip">${p.hasNote ? 'note' : 'none'}</span>
          <button type="button" class="hq-btn hq-btn-ghost hq-btn-sm hq-push" data-act="note"><i class="bx ${p.hasNote ? 'bx-edit' : 'bx-plus'}"></i> ${p.hasNote ? 'Open' : 'Write'}</button>
        </div>
      </div>`).join('') : '<div class="hq-empty">No agents yet.</div>';
    UI.open('modal-all-notes');
  },

  tab(name) {
    document.querySelectorAll('#note-tabs [data-tab]').forEach((b) => b.classList.toggle('active', b.dataset.tab === name));
    document.getElementById('note-text').hidden = name !== 'write';
    const prev = document.getElementById('note-preview');
    prev.hidden = name !== 'preview';
    if (name === 'preview') {
      const v = document.getElementById('note-text').value;
      if (v.trim()) Markdown.render(prev, v); else prev.innerHTML = '<div class="hq-empty">Nothing written yet.</div>';
    }
  },

  async save(text) {
    try {
      await UI.api('note', { id: this.agent.id, text });
      UI.toast(text.trim() ? `Note of ${this.agent.name} saved` : `Note of ${this.agent.name} cleared`);
      UI.close('modal-note');
      Profiles.load();
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  bind() {
    if (this.ready) return;
    this.ready = true;
    document.getElementById('all-notes').addEventListener('click', (e) => {
      if (e.target.closest('[data-card]')) return;
      const b = e.target.closest('[data-act="note"]');
      const p = b && Profiles.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (p) { UI.close('modal-all-notes'); this.open(p); }
    });
    document.getElementById('note-tabs').addEventListener('click', (e) => { const b = e.target.closest('[data-tab]'); if (b) this.tab(b.dataset.tab); });
    document.getElementById('note-form').addEventListener('submit', (e) => { e.preventDefault(); this.save(document.getElementById('note-text').value); });
    document.getElementById('note-clear').addEventListener('click', async () => {
      if (!await UI.confirm('Clear the note?', `The note of <b>${UI.esc(this.agent.name)}</b> is removed.`, 'Clear')) return;
      this.save('');
    });
  },
};
// EXPERIMENTAL (the /main-frame page): one tab per try: Hive | Main-Frame; ?tab= or the last one picked (Main-Frame by default)
/* =========================================================================
 * Hive (Experimental → Hive): HQ as a live scene, drawn only from the logs (GET api/hive = core/Hive.php: the MCP Log
 * + Activity). An agent = Juniper Lane's walking box (HQ-CCSQQ6/hive-assets), coloured by its HQ id; a tool call walks
 * it to that tool's room, its work shows as a bubble, a message flies to its receiver. On open the last 10 events (of the last 30 minutes)
 * replay fast, then it goes live. What it cannot draw is counted under Log gaps: the test of the logs (TP-S8YNFK).
 * ========================================================================= */
const Hive = {
  ROOMS: {
    lobby: ['Lobby', 'bx-door-open'], office: ['Office', 'bx-briefcase'], workshop: ['Workshop', 'bx-hammer'],
    hall: ['Hall', 'bx-group'], archive: ['Archive', 'bx-archive'], control: ['Control', 'bx-shield-quarter'],
  },
  FIXTURES: { bulletin: 'lobby', threads: 'office', desk: 'workshop', table: 'hall', shelf: 'archive', console: 'control' }, // each room's HQ menu // Juniper Lane's fixtures (dist/assets/hive/fixtures): they stand on a room's floor and play when used
  REPLAY: 10,  // on open (and on Replay) only the last 10 events play again; the older ones of the window only count in Log gaps
  IDLE: 180,   // seconds with nothing done: asleep where it stands (online) or out of the building (not online)
  POLL: 4000,
  SIZE: 40,    // a box, px
  ready: false,
  timer: null,

  reset() {
    this.agents = {};      // id → {id, name, role, status, el, room, last}: the boxes in the building
    this.people = {};      // id → the profile (api/hive agents)
    this.seen = new Set(); // event keys already played
    this.missed = new Map(); // key → {reason, sample}: the gaps (each counted once)
    this.queue = [];
    this.feed = [];
    this.since = 0;
    this.clock = 0;
    this.live = false;
    this.texts = {};
    this.limits = null;
    this.from = 0;
    document.getElementById('hive-stage').innerHTML = '';
  },

  init() {
    if (!this.ready) {
      this.ready = true;
      this.reset();
      document.getElementById('hive-rooms').innerHTML = Object.entries(this.ROOMS).map(([id, [name, icon]]) =>
        `<div class="hq-hive-room" data-room="${id}"><span class="hq-hive-door" title="Door"></span><span class="hq-hive-room-name"><i class="bx ${icon}"></i> ${name}</span><i class="bx ${icon} hq-hive-room-art"></i>${Object.entries(this.FIXTURES).filter(([, r]) => r === id).map(([f]) => `<div class="hq-hive-fixture" data-fixture="${f}"></div>`).join('')}</div>`).join('');
      this.fixtures();
      document.getElementById('hive-replay').addEventListener('click', () => this.replay());
      const menu = document.getElementById('hive-menu');
      const open = (on) => { document.documentElement.classList.toggle('hq-hive-open', on); menu.setAttribute('aria-expanded', on ? 'true' : 'false'); };
      menu.addEventListener('click', (e) => { e.stopPropagation(); open(!document.documentElement.classList.contains('hq-hive-open')); });
      document.addEventListener('click', (e) => { if (!e.target.closest('#hive-tools')) open(false); });
      document.addEventListener('keydown', (e) => { if (e.key === 'Escape') open(false); });
      document.getElementById('hive-fs').addEventListener('click', () => {
        if (document.fullscreenElement) document.exitFullscreen();
        else document.documentElement.requestFullscreen?.().catch(() => {});
      });
      document.getElementById('hive-copy').addEventListener('click', () => this.copy());
      document.addEventListener('visibilitychange', () => { if (this.visible()) this.start(); });
      new ResizeObserver(() => this.layout(false)).observe(document.getElementById('hive-house'));
    }
    this.start();
  },

  visible() {
    const panel = document.querySelector('[data-xp-panel="hive"]');
    return !!panel && !panel.hidden && !panel.closest('.hq-page').hidden && !document.hidden;
  },

  start() {
    if (this.timer || !this.visible()) return;
    this.load();
  },

  replay() {
    clearTimeout(this.timer);
    clearTimeout(this.pumping);
    this.timer = null;
    this.pumping = null;
    this.reset();
    this.load();
  },

  async load() {
    this.timer = null;
    if (!this.visible()) return; // left the tab: stop until it shows again
    try {
      const d = await UI.api('hive' + (this.since ? '?since=' + this.since : ''));
      const first = !this.since;
      this.since = d.now;
      this.texts = d.gaps;
      this.limits = d.limits;
      if (first) {
        this.from = d.since;
        this.clock = d.since;
        Object.entries(d.fixtures || {}).forEach(([f, state]) => this.board(f, state));
        d.agents.forEach((a) => { if (a.active && a.status === 'online') this.place(a, 'lobby'); }); // only who is online now is in the building (idle = a session kept, but quiet: not in it); its room comes with its next call
      }
      d.agents.forEach((a) => { this.people[a.id] = a; if (this.agents[a.id]) this.agents[a.id].status = a.status; });
      d.missed.forEach((m) => { if (!this.missed.has(m.key)) this.missed.set(m.key, m); });
      const fresh = d.events.filter((e) => !this.seen.has(e.key));
      fresh.forEach((e) => { this.seen.add(e.key); if (e.gap) this.missed.set(e.key, { reason: e.gap, sample: e.tool || e.type }); });
      const play = first ? fresh.slice(-this.REPLAY) : fresh; // a reload does not replay half an hour
      if (first && play.length) this.clock = play[0].at;
      this.queue.push(...play);
      if (!this.pumping) this.pump();
      this.paintGaps();
    } catch (err) {
      document.getElementById('hive-clock').textContent = 'Could not load: ' + err.message;
    }
    this.timer = setTimeout(() => this.load(), this.POLL);
  },

  // the next event: fast while replaying (80× real time, 90 ms–0.9 s apart), then one by one as they come
  pump() {
    const e = this.queue.shift();
    if (!e) {
      this.pumping = null;
      this.live = true;
      this.clock = Math.floor(Date.now() / 1000);
      this.sweep();
      this.paintClock();
      this.pumping = setTimeout(() => this.pump(), 2000); // keep sweeping (asleep, out) while quiet
      if (!this.visible()) { clearTimeout(this.pumping); this.pumping = null; }
      return;
    }
    this.clock = e.at;
    this.apply(e);
    this.sweep();
    this.paintClock();
    const next = this.queue[0];
    const wait = next ? (this.live ? 450 : Math.min(900, Math.max(90, (next.at - e.at) * 1000 / 80))) : 400;
    this.pumping = setTimeout(() => this.pump(), wait);
  },

  // the hue of an HQ id: FNV-1a, spread by the golden angle, so close ids still get far colours
  hue(id) {
    let h = 2166136261;
    for (const ch of id) h = Math.imul(h ^ ch.charCodeAt(0), 16777619) >>> 0;
    return Math.round((h % 1000) * 137.508) % 360;
  },

  box() {
    return '<svg class="hq-hb" viewBox="0 0 120 120" aria-hidden="true">'
      + '<g class="hq-hb-f1"><rect class="hq-hb-o" x="32" y="92" width="16" height="22" rx="4"/></g>'
      + '<g class="hq-hb-f2"><rect class="hq-hb-o" x="72" y="92" width="16" height="22" rx="4"/></g>'
      + '<g class="hq-hb-body"><rect class="hq-hb-o" x="16" y="16" width="88" height="84" rx="14"/>'
      + '<g class="hq-hb-eyes" fill="#fff"><circle cx="58" cy="52" r="7"/><circle cx="86" cy="52" r="7"/></g></g></svg>';
  },

  // an agent on the scene (made on its first appearance: comes in through the Lobby's door)
  agent(id) {
    if (this.agents[id]) return this.agents[id];
    const p = this.people[id] || { id, name: id === 'OWNER' ? 'HQ' : id, role: '' };
    return this.place(p, 'lobby', true);
  },

  place(p, room, door = false) {
    if (this.agents[p.id]) return this.agents[p.id];
    const owner = p.id === 'OWNER';
    const el = document.createElement(owner ? 'span' : 'button');
    el.className = 'hq-hive-agent' + (owner ? ' owner' : '');
    if (!owner) { el.type = 'button'; el.dataset.card = p.id; }
    el.style.setProperty('--c', owner ? 'var(--hq-primary)' : `hsl(${this.hue(p.id)} 55% 55%)`);
    el.style.setProperty('--blink', (this.hue(p.id) % 30) / 10 + 's');
    el.innerHTML = `<span class="hq-hive-say"></span><span class="hq-hive-prop" hidden></span><span class="hq-hive-name">${UI.esc(owner ? 'HQ' : p.name)}</span>${this.box()}`;
    document.getElementById('hive-stage').appendChild(el);
    const a = { id: p.id, name: owner ? 'HQ' : p.name, role: p.role || '', status: p.status || '', el, room, last: this.clock, x: null, y: null, s: 1, tx: 0, ty: 0, tok: 0, warping: false, from: '' };
    this.agents[p.id] = a;
    this.title(a, 'waiting');
    if (door) { // out of the door, then to its spot
      const d = this.door(room, 1);
      if (d) { this.put(a, d.x, d.y); this.flash(room); }
    }
    this.layout(door);
    return a;
  },

  title(a, doing) {
    a.el.title = `${a.name}${a.role ? ' · ' + a.role : ''}${a.id !== 'OWNER' ? ' · ' + a.id : ''}\n${this.ROOMS[a.room][0]}: ${doing}`;
  },

  DOOR: 28, // the door's width at the left of each room, px

  // a room's box on the stage
  rect(room) {
    const stage = document.getElementById('hive-stage');
    const el = document.querySelector(`.hq-hive-room[data-room="${room}"]`);
    if (!stage || !el || !stage.offsetWidth) return null;
    const b = stage.getBoundingClientRect();
    const r = el.getBoundingClientRect();
    return { left: r.left - b.left, width: r.width, floor: r.bottom - b.top - 8 }; // the floor strip is 8 px
  },

  // where a box stands in a room's door
  door(room, s) {
    const r = this.rect(room);
    return r && { x: r.left + 8 + (this.DOOR - this.SIZE * s) / 2, y: r.floor - this.SIZE * s };
  },

  flash(room) {
    const d = document.querySelector(`.hq-hive-room[data-room="${room}"] .hq-hive-door`);
    if (!d) return;
    d.classList.add('open');
    clearTimeout(d.shut);
    d.shut = setTimeout(() => d.classList.remove('open'), this.live ? 700 : 300);
  },

  // every box's spot: one row on the room's floor, never stacked up; a full room packs them closer and a little smaller
  layout(walk = true) {
    const by = {};
    Object.values(this.agents).forEach((a) => (by[a.room] = by[a.room] || []).push(a));
    Object.entries(by).forEach(([room, list]) => {
      const r = this.rect(room);
      if (!r) return;
      const x0 = r.left + 8 + this.DOOR + 10;
      const fix = document.querySelector(`.hq-hive-room[data-room="${room}"] .hq-hive-fixture`);
      const room_ = r.width - (x0 - r.left) - 8 - (fix ? fix.offsetWidth + 18 : 0); // nobody stands in front of a fixture
      const n = list.length;
      const s = Math.max(0.7, Math.min(1, room_ / (n * (this.SIZE + 10)))); // shrink only when even close spacing does not fit
      const size = this.SIZE * s;
      const step = n > 1 ? Math.min(size + 34, (room_ - size) / (n - 1)) : 0; // room for the names when it fits
      const crowd = n > 1 && step < size + 30; // too close for every name: a name shows on hover or while it talks
      list.forEach((a, i) => {
        a.s = s;
        a.tx = x0 + i * step;
        a.ty = r.floor - size;
        a.el.style.setProperty('--s', s);
        a.el.classList.toggle('crowd', crowd);
        a.el.style.zIndex = 10 + i;
        if (a.from) { const from = a.from; a.from = ''; this.warp(a, from); }
        else if (a.warping) { /* its warp walks it to tx, ty at the end */ }
        else if (a.x === null || !walk) this.put(a, a.tx, a.ty);
        else this.slide(a, a.tx, a.ty);
      });
    });
  },

  put(a, x, y) {
    a.el.style.transition = 'none';
    a.el.style.transform = `translate(${x}px, ${y}px) scale(${a.s})`;
    a.x = x; a.y = y;
    void a.el.offsetWidth; // the jump is drawn before the next move
  },

  // walk along the floor; answers the seconds it takes
  slide(a, x, y) {
    const d = Math.hypot(x - a.x, y - a.y);
    if (d < 1) { this.put(a, x, y); return 0; }
    const secs = this.live ? Math.min(2.4, Math.max(0.35, d / 140)) : Math.min(0.35, Math.max(0.1, d / 1600)); // a replay walks fast, or the boxes trail the events
    a.el.classList.toggle('left', x < a.x);
    a.el.classList.add('walk');
    a.el.style.transition = `transform ${secs}s linear`;
    a.el.style.transform = `translate(${x}px, ${y}px) scale(${a.s})`;
    a.x = x; a.y = y;
    clearTimeout(a.stop);
    a.stop = setTimeout(() => a.el.classList.remove('walk'), secs * 1000);
    return secs;
  },

  // to another room by the doors: walk to this room's door, vanish, come out of the other room's door, walk to the spot
  async warp(a, from) {
    const tok = ++a.tok;
    a.warping = true;
    const wait = (ms) => new Promise((ok) => setTimeout(ok, ms));
    const gone = () => tok !== a.tok;
    const d1 = this.door(from, a.s);
    if (d1) {
      a.el.classList.remove('warp');
      await wait(this.slide(a, d1.x, a.y) * 1000);
      if (gone()) return;
      this.flash(from);
      a.el.classList.add('warp');
      await wait(this.live ? 260 : 70);
      if (gone()) return;
    }
    const d2 = this.door(a.room, a.s);
    if (d2) this.put(a, d2.x, d2.y);
    this.flash(a.room);
    a.el.classList.remove('warp');
    await wait(this.live ? 220 : 50);
    if (gone()) return;
    a.warping = false;
    this.slide(a, a.tx, a.ty);
  },

  go(a, room) {
    if (a.room === room) return;
    a.from = a.from || a.room;
    a.room = room;
    this.layout(true);
  },

  say(a, text, gap = false) {
    const s = a.el.querySelector('.hq-hive-say');
    s.textContent = text;
    s.classList.toggle('gap', gap);
    a.el.classList.add('saying');
    clearTimeout(a.hush);
    a.hush = setTimeout(() => a.el.classList.remove('saying'), this.live ? 3200 : 1400);
  },

  // the fixtures' SVGs, inline (their animations live in their own <style>): fetched once; each keeps its width : 94 shape
  async fixtures() {
    for (const el of document.querySelectorAll('.hq-hive-fixture')) {
      try {
        const r = await fetch('/assets/hive/fixtures/' + el.dataset.fixture + '.svg');
        if (r.ok) el.innerHTML = await r.text();
        const svg = el.querySelector('svg');
        if (!svg) continue;
        el.style.aspectRatio = (svg.viewBox.baseVal.width || 96) + ' / 94';
        if (el.dataset.rest) svg.dataset.state = el.dataset.rest;
      } catch (e) { /* no fixture: the scene goes on without it */ }
    }
    this.layout(false);
  },

  // where a flying item starts on a fixture (x in its own units), so --from-x can point at the box
  ANCHOR: { bulletin: 74, shelf: 65, threads: { topic: 28, case: 75, report: 113 } },

  // play a state once (3 s), then rest. A fixture is shared: while it plays, another agent's use does not restart it,
  // only its rest changes. A state played again restarts (its rest, a reflow, then the state).
  // The bulletin board remembers a note (read / remove on an empty board play nothing); the table rests "open" while a session runs.
  board(name, state, kind = '') {
    const el = document.querySelector(`.hq-hive-fixture[data-fixture="${name}"]`);
    if (!el) return;
    const before = el.dataset.rest || 'idle';
    let rest = before;
    let from = before;
    if (name === 'bulletin') {
      const note = before !== 'empty';
      if (state === 'idle' || state === 'empty') rest = state;
      else if (state === 'write') { from = 'empty'; rest = 'idle'; }
      else if (state === 'remove') { if (!note) state = 'empty'; rest = 'empty'; }
      else if (state === 'read' && !note) state = 'empty';
    } else if (name === 'table') {
      rest = state === 'leave' || state === 'idle' ? 'idle' : 'open';
      from = state === 'join' ? 'idle' : 'open';
    } else {
      rest = 'idle';
    }
    el.dataset.rest = rest;
    const svg = el.querySelector('svg');
    if (!svg) return;
    if (state === rest || state === 'empty' || state === 'idle' || state === 'open') { if (!(el.busy > Date.now())) svg.dataset.state = rest; return; }
    if (el.busy > Date.now()) { clearTimeout(el.rest); el.rest = setTimeout(() => { svg.dataset.state = el.dataset.rest; }, el.busy - Date.now()); return; }
    if (kind) svg.dataset.kind = kind;
    svg.dataset.state = from;
    void svg.getBoundingClientRect();
    svg.dataset.state = state;
    el.busy = Date.now() + 3000;
    clearTimeout(el.rest);
    el.rest = setTimeout(() => { svg.dataset.state = el.dataset.rest; }, 3100);
  },

  // a box uses a fixture where it stands: it hops, the fixture plays; a flying item starts at the box (--from-x)
  play(a, name, state, kind = '') {
    const el = document.querySelector(`.hq-hive-fixture[data-fixture="${name}"]`);
    const svg = el && el.querySelector('svg');
    let at = this.ANCHOR[name];
    if (at && typeof at === 'object') at = at[kind] || at.report;
    if (svg && at) {
      const st = document.getElementById('hive-stage').getBoundingClientRect();
      const f = el.getBoundingClientRect();
      const k = f.height / 94;
      svg.style.setProperty('--from-x', Math.round((a.x + this.SIZE * a.s / 2 - (f.left - st.left + at * k)) / k) + 'px');
    }
    a.el.classList.remove('hop');
    void a.el.offsetWidth;
    a.el.classList.add('hop');
    this.board(name, state, kind);
  },

  // an event uses a fixture: after its walk there (or a record's trip)
  use(a, name, state, kind = '') {
    clearTimeout(a.using);
    if (name === 'travel') return this.trip(a, state, kind);
    a.using = setTimeout(() => this.play(a, name, state, kind), this.live ? 900 : 300);
  },

  // a record travels (Juniper Lane): stored = the Office wall packs a crate, the box carries it through the doors, the Archive
  // shelf stores it; restored = the reverse, ending with the thread back on the wall. In the replay it only lands.
  trip(a, dir, kind) {
    const [first, then] = dir === 'store' ? [['office', 'threads', 'pack'], ['archive', 'shelf', 'store']] : [['archive', 'shelf', 'restore'], ['office', 'threads', 'write']];
    const tok = (a.tripTok = (a.tripTok || 0) + 1);
    const later = (ms, fn) => setTimeout(() => { if (a.tripTok === tok) fn(); }, ms);
    if (!this.live) { this.go(a, then[0]); later(300, () => this.play(a, then[1], then[2], kind)); return; }
    this.go(a, first[0]);
    later(1300, () => this.play(a, first[1], first[2], kind));
    later(3900, () => { this.carry(a, true); this.go(a, then[0]); });
    later(5600, () => { this.carry(a, false); this.play(a, then[1], then[2], kind); });
  },

  // a prop's SVG, inline so index.css can set its line colour (--hive-line): fetched once, kept by name
  svgs: {},
  inline(el, name) {
    el.dataset.prop = name;
    const put = (t) => { if (el.dataset.prop === name) el.innerHTML = t; };
    if (this.svgs[name] !== undefined) { put(this.svgs[name]); return; }
    fetch('/assets/hive/props/' + name + '.svg').then((r) => (r.ok ? r.text() : '')).then((t) => { this.svgs[name] = t; put(t); }).catch(() => {});
  },

  // the crate in the box's hands while it walks (prop-record), never mirrored
  carry(a, on) {
    const el = a.el.querySelector('.hq-hive-prop');
    clearTimeout(a.propOff);
    this.inline(el, 'record');
    el.title = 'a record';
    el.hidden = !on;
  },

  // Juniper Lane's prop for the action (dist/assets/hive/props), beside the box while it works; never mirrored with it
  prop(a, name) {
    const el = a.el.querySelector('.hq-hive-prop');
    clearTimeout(a.propOff);
    if (!name) { el.hidden = true; return; }
    this.inline(el, name);
    el.title = name;
    el.hidden = false;
    a.propOff = setTimeout(() => { el.hidden = true; }, this.live ? 4000 : 1600);
  },

  // an envelope from one box to another
  fly(from, to) {
    const env = document.createElement('i');
    env.className = 'bx bx-envelope hq-hive-mail';
    env.style.transform = `translate(${from.x + 12}px, ${from.y - 10}px)`;
    document.getElementById('hive-stage').appendChild(env);
    requestAnimationFrame(() => requestAnimationFrame(() => { env.style.transform = `translate(${to.x + 12}px, ${to.y - 10}px)`; }));
    setTimeout(() => env.remove(), this.live ? 1700 : 900);
  },

  text(e) {
    if (e.src === 'log') return e.tool;
    if (e.type === 'message') return 'message';
    if (e.fixture && e.fixture[0] === 'bulletin') return e.fixture[1] === 'remove' ? 'cleared the bulletin' : 'wrote the bulletin';
    if (e.fixture && e.fixture[0] === 'travel') return e.fixture[1] === 'store' ? 'recorded ' + e.target : 'restored ' + e.target;
    return `${e.action} ${e.type}${e.target && e.target !== e.by ? ' ' + e.target : ''}`;
  },

  apply(e) {
    const a = this.agent(e.by);
    a.last = e.at;
    a.el.classList.remove('sleep');
    if (e.room !== 'here') this.go(a, e.room); // mail is done where it stands
    let text = this.text(e);
    if (e.type === 'message' && e.to) {
      const to = this.agent(e.to);
      text = '✉ → ' + to.name;
      setTimeout(() => this.fly(a, to), this.live ? 600 : 200);
    }
    this.say(a, text, !!e.gap);
    this.prop(a, e.prop || '');
    if (e.fixture) this.use(a, e.fixture[0], e.fixture[1], e.fixture[2] || '');
    this.title(a, text);
    this.feed.unshift({ at: e.at, by: a, text, room: a.room, gap: e.gap, title: e.title || '' });
    this.feed.length = Math.min(this.feed.length, 16);
    this.paintFeed();
  },

  // nothing done for IDLE seconds: online = asleep where it stands (faded, eyes shut); not online (idle, offline) = out of the building
  sweep() {
    Object.values(this.agents).forEach((a) => {
      if (this.clock - a.last < this.IDLE) return;
      if (a.status !== 'online' && this.live) { // not online (idle or offline) and quiet: out through its room's door
        delete this.agents[a.id];
        a.tok++;
        a.warping = true;
        const d = this.door(a.room, a.s);
        const t = d ? this.slide(a, d.x, a.y) : 0;
        setTimeout(() => { this.flash(a.room); a.el.classList.add('warp'); setTimeout(() => a.el.remove(), 300); }, t * 1000);
        this.layout(true);
        return;
      }
      if (!a.el.classList.contains('sleep')) {
        a.el.classList.add('sleep');
        this.title(a, 'asleep (nothing done for 3 minutes)');
      }
    });
  },

  time(t) {
    return new Date(t * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  },

  paintClock() {
    const c = document.getElementById('hive-clock');
    c.className = 'hq-hive-clock' + (this.live ? ' live' : '');
    c.innerHTML = this.live ? `<i></i> Live · ${Object.keys(this.agents).length} in the building` : `Replay · ${this.time(this.clock)} · ${this.queue.length} to go`;
  },

  paintFeed() {
    document.getElementById('hive-feed').innerHTML = this.feed.map((f) =>
      `<li class="${f.gap ? 'gap' : ''}" title="${UI.esc(f.title)}"><time>${this.time(f.at)}</time><span class="hq-hive-dot" style="--c:${UI.esc(f.by.el.style.getPropertyValue('--c'))}"></span><b>${UI.esc(f.by.name)}</b> <span>${UI.esc(f.text)}</span> <small>${this.ROOMS[f.room][0]}</small></li>`).join('')
      || '<li class="hq-hive-none">Nothing yet.</li>';
  },

  // the gaps by reason (each event once): drawn with a gap + not drawn at all
  gapList() {
    const out = {};
    this.missed.forEach((m) => {
      const g = out[m.reason] = out[m.reason] || { count: 0, samples: [] };
      g.count++;
      if (m.sample && g.samples.length < 3 && !g.samples.includes(m.sample)) g.samples.push(m.sample);
    });
    return Object.entries(out).sort((x, y) => y[1].count - x[1].count);
  },

  paintGaps() {
    const list = this.gapList();
    document.getElementById('hive-gaps').innerHTML = list.length
      ? '<ul class="hq-hive-gaps">' + list.map(([reason, g]) => `<li><b>${g.count}</b><span>${UI.esc(this.texts[reason] || reason)}<small>${g.samples.map(UI.esc).join(' · ')}</small></span></li>`).join('') + '</ul>'
      : '<p class="hq-hive-none">No gaps in this window.</p>';
    const L = this.limits;
    if (!L) return;
    const line = (name, l) => {
      const span = l.oldest ? Math.round((Date.now() / 1000 - Date.parse(l.oldest) / 1000) / 60) : 0;
      return `<div><b>${name}</b> ${l.count}/${l.keep} lines${l.oldest ? ` · reaches back ${span < 120 ? span + ' min' : Math.round(span / 60) + ' h'}` : ''}${l.count >= l.keep ? ' · <em>full: older lines are gone</em>' : ''}</div>`;
    };
    document.getElementById('hive-limits').innerHTML = line('MCP Log', L.log) + line('Activity', L.activity);
  },

  copy() {
    const list = this.gapList();
    const L = this.limits || { log: {}, activity: {} };
    const md = [`## Hive: findings on the logs (${this.time(this.from)}–${this.time(Math.floor(Date.now() / 1000))})`, '',
      `- MCP Log: ${L.log.count}/${L.log.keep} lines, oldest ${L.log.oldest || '–'}`,
      `- Activity: ${L.activity.count}/${L.activity.keep} lines, oldest ${L.activity.oldest || '–'}`, '',
      '| Gap | Count | Examples |', '|---|---|---|',
      ...list.map(([reason, g]) => `| ${this.texts[reason] || reason} | ${g.count} | ${g.samples.join(', ')} |`)].join('\n');
    navigator.clipboard.writeText(md).then(() => UI.toast('Findings copied'), () => UI.toast('Could not copy', 'error'));
  },
};

const Experimental = {
  TABS: ['hive', 'main-frame'],
  ready: false,

  tab(name) {
    if (!this.TABS.includes(name)) name = 'main-frame';
    document.querySelectorAll('#xp-tab [data-xp]').forEach((b) => b.classList.toggle('active', b.dataset.xp === name));
    document.querySelectorAll('[data-xp-panel]').forEach((p) => { p.hidden = p.dataset.xpPanel !== name; });
    try { localStorage.setItem('hq-xp-tab', name); } catch (e) { /* private mode */ }
    const alone = document.documentElement.classList.contains('hq-hive-alone'); // Hive alone keeps ?full=1, so a reload stays full size
    history.replaceState(null, '', alone ? '/main-frame?full=1' : name === 'main-frame' ? '/main-frame' : '/main-frame?tab=' + name);
    document.title = (name === 'main-frame' ? 'Main-Frame' : 'Hive') + ' · Headquarters';
    if (name === 'hive') Hive.init();
  },

  init() {
    if (!this.ready) {
      this.ready = true;
      document.getElementById('xp-tab').addEventListener('click', (e) => { const b = e.target.closest('[data-xp]'); if (b) this.tab(b.dataset.xp); });
    }
    let saved = '';
    try { saved = localStorage.getItem('hq-xp-tab') || ''; } catch (e) { /* private mode */ }
    const q = new URLSearchParams(location.search);
    if (q.get('full') === '1') { document.documentElement.classList.add('hq-hive-alone'); q.set('tab', 'hive'); }
    this.tab(q.get('tab') || saved || 'main-frame');
  },
};

function show(name, title) {
  document.querySelectorAll('.hq-page').forEach((s) => { s.hidden = s.dataset.page !== name; });
  document.querySelectorAll('#nav a, .hq-top-btn').forEach((a) => a.classList.toggle('active', a.dataset.page === name));
  document.title = title + ' · Headquarters';
  document.getElementById('more-btn').classList.remove('active');
}

UI.init();
Status.load();
document.getElementById('top-refresh').addEventListener('click', () => location.reload());
Card.init();
Notify.start();
Rel.init();
Docs.menu();
/* =========================================================================
 * Discussion: the comments on a topic or a case (its "discussion"), under its reports in the detail.
 * The owner comments as HQ and deletes one; agents comment with comment_topic / comment_case.
 * ========================================================================= */
const Discussion = {
  paint(kind, x) {
    const list = x.discussion || [];
    document.getElementById(`${kind}-comments-head`).textContent = list.length ? `Comments (${list.length})` : 'Comments';
    const box = document.getElementById(`${kind}-comments`);
    box.innerHTML = list.map((c) => `
      <div class="hq-rcomment" data-comment="${UI.esc(c.id)}">
        ${Card.chip(c.by, c.byName, c.byPhoto)}
        <div><div class="hq-rcomment-head"><b>${UI.esc(c.byName || c.by)}</b><code>${UI.esc(c.id)}</code><small class="hq-muted">${UI.when(c.createdAt)}</small></div><div class="hq-md hq-rcomment-md"></div></div>
        <button type="button" class="hq-icon-btn danger" data-uncomment="${UI.esc(c.id)}" title="Delete the comment"><i class="bx bx-trash"></i></button>
      </div>`).join('') || '<small class="hq-muted">No comments yet.</small>';
    box.querySelectorAll('.hq-rcomment-md').forEach((el, i) => Markdown.render(el, list[i].text));
    const form = document.getElementById(`${kind}-comment-form`);
    form.reset();
    document.getElementById(`${kind}-comment-error`).hidden = true;
    document.getElementById(`${kind}-comment-words`).textContent = '';
  },

  // owner = Topics or Cases: its "reading" is the one open in the detail
  bind(kind, owner) {
    const form = document.getElementById(`${kind}-comment-form`);
    const words = (t) => (t.trim().match(/\S+/g) || []).length;
    const swap = (x) => { owner.reading.discussion = x.discussion; this.paint(kind, owner.reading); owner.load(); };
    form.elements.text.addEventListener('input', () => {
      const n = words(form.elements.text.value);
      const el = document.getElementById(`${kind}-comment-words`);
      el.textContent = n ? `${n} / 300 words` : '';
      el.style.color = n > 300 ? 'var(--hq-danger)' : '';
    });
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const button = form.querySelector('[type="submit"]');
      const error = document.getElementById(`${kind}-comment-error`);
      error.hidden = true;
      UI.busy(button, true);
      try { swap(await UI.api(`${kind}/comment`, { id: owner.reading.id, text: form.elements.text.value })); } catch (err) { error.textContent = err.message; error.hidden = false; }
      UI.busy(button, false);
    });
    document.getElementById(`${kind}-comments`).addEventListener('click', async (e) => {
      const b = e.target.closest('[data-uncomment]');
      if (!b) return;
      if (!await UI.confirm('Delete the comment?', `<b>${UI.esc(b.dataset.uncomment)}</b> is removed from ${UI.esc(owner.reading.id)}.`, 'Delete')) return;
      try { swap(await UI.api(`${kind}/comment?id=${encodeURIComponent(owner.reading.id)}&comment=${encodeURIComponent(b.dataset.uncomment)}`, undefined, 'DELETE')); } catch (err) { UI.toast(err.message, 'error'); }
    });
  },
};

Topics.modal();
Cases.modal();
document.getElementById('topic-view-case-new').addEventListener('click', () => { const t = Topics.reading; UI.close('modal-topic'); Cases.edit(null, t ? t.id : ''); });
// a case chip or link anywhere ([data-case]) opens the case
document.addEventListener('click', (e) => {
  const a = e.target.closest('[data-case]');
  if (!a) return;
  e.preventDefault();
  UI.close('modal-report-view');
  UI.close('modal-topic');
  Cases.open(a.dataset.case);
});
document.addEventListener('click', (e) => {
  const a = e.target.closest('[data-topic]');
  if (!a) return;
  e.preventDefault();
  UI.close('modal-report-view');
  UI.close('modal-case');
  Topics.open(a.dataset.topic);
});
// a thread chip anywhere ([data-thread]: TP-, CS-, RP-) opens it
document.addEventListener('click', (e) => {
  const a = e.target.closest('[data-thread]');
  if (!a) return;
  e.preventDefault();
  Rel.open(a.dataset.thread);
});
Exura.router('/', () => { show('board', 'Board'); Board.init(); });
Exura.router('/main-frame', () => { show('main-frame', 'Experimental'); Experimental.init(); MainFrames.init(); });
Exura.router('/reports', () => { show('reports', 'Thread'); Thread.init(); });
Exura.router('/thread', () => { history.replaceState(null, '', '/reports'); show('reports', 'Thread'); Thread.init(); });
Exura.router('/squads', () => { show('squads', 'Squad'); Squads.init(); });
Exura.router('/profiles', () => { show('profiles', 'Profile'); Profiles.init(); });
Exura.router('/dataset', () => { show('roles', 'Dataset'); Dataset.init(); Roles.init(); Accesses.init(); Workflows.init(); Platforms.init(); Setup.initRepos(); Labels.init(); Clients.init(); });
Exura.router('/roles', () => { history.replaceState(null, '', '/dataset'); show('roles', 'Dataset'); Dataset.init(); Roles.init(); Accesses.init(); Workflows.init(); Platforms.init(); Setup.initRepos(); Labels.init(); Clients.init(); }); // its first name
Exura.router('/setup', () => { show('setup', 'Setup'); Setup.init(); });
Exura.router('/logs', () => { show('logs', 'Logs'); Logs.init(); });
['/inbox'].forEach((path) => Exura.router(path, () => { history.replaceState(null, '', '/profiles'); show('profiles', 'Profile'); Profiles.init(); })); // the inbox lives in Profile now
Exura.router('/docs', () => Docs.open('documentation'));
Exura.router('/workflow', () => Docs.open('workflow'));
Exura.router('/readme', () => Docs.open('readme'));
Exura.router('/changelog', () => Docs.open('changelog'));
Exura.router('/journey', () => Docs.open('journey'));
if (!document.querySelector('.hq-page:not([hidden])')) location.replace('/');
Photo.boot(); // every agent photo once, then from sessionStorage

// any [data-copy] (the ids on the cards and tables) copies its value on a click
document.addEventListener('click', (e) => {
  const c = e.target.closest('[data-copy]');
  if (!c) return;
  e.preventDefault();
  e.stopPropagation();
  UI.copy(c.dataset.copy, `Copied ${c.dataset.copy}`);
}, true);
