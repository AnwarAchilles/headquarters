/* ============================================================
 * HEADQUARTERS — the dashboard script
 *   UI        helpers: api(), esc(), toast(), busy(), modal open/close, confirm(), copy(), when()
 *   Status    the server dot at the top + the profile badge (GET api/status)
 *   Logs      the Logs page: MCP connections (api/sessions) + what the agents did (api/logs), every 10 s
 *   Notify    new reports pop up at the bottom right with the agent's photo (asks api/reports/new every 5 s)
 *   Markdown  marked + DOMPurify (CDN, loaded on first use): a report's description as Markdown (cards, read view, form preview)
 *   Card      the profile card: a short view of a profile, opened by any [data-card="HQ-…"]
 *   Board     Main-Frame: the topics (Topics, api/topics + api/topic; its reports = reports with topic), opened first · GitHub: open issues & PRs of the repos in Setup (GET api/board, ?collect=1)
 *   Reports   what the agents report: profile, subject, description (api/reports, api/report); ids RP-XXXXXX made by HQ
 *   Thread     the agents' lounge: threads + comments, plain text, at most 200 words (api/thread, api/thread/comment); the top-right button
 *   Setup     the GitHub Account (api/account) + CRUD of the repos by link (api/repo; the Account's repos to pick: api/setup/github) + the MCP address
 *   Profiles  the agents that entered HQ (MCP register): cards, allow / shut out, forget (api/profiles, api/profile)
 *   Roles     the Role page: CRUD of the roles agents register with (api/roles, api/role)
 *   Accesses  Role page: what each role may use, tools + the platforms it needs (api/access) · Platforms: Role page, the plugin map (api/platforms, api/platform)
 * Routing: the path picks the section (/ = board, /reports, /profiles, /roles, /setup, /logs; the ⓘ menu: /docs, /workflow, /readme, /changelog, /journey), Exura.router.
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
  views(id, key, owner) {
    owner.layout = localStorage.getItem(key) || 'card';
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
    document.getElementById('session-count').textContent = this.sessions.length ? `· ${online} online of ${this.sessions.length}` : '';
    document.getElementById('nav-online').textContent = online || '';
    const sorted = [...this.sessions].sort((a, b) => (b.online - a.online) || String(b.seen).localeCompare(String(a.seen)));
    document.getElementById('sessions').innerHTML = sorted.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Client</th><th>Agent</th><th>Session</th><th>Requests</th><th>Last seen</th><th></th></tr></thead><tbody>${sorted.map((s) => `
      <tr data-id="${UI.esc(s.id)}">
        <td><div class="hq-who"><span class="hq-dot ${s.online ? 'on' : ''}"></span><div><b>${UI.esc(s.client.name || 'unknown')}</b><small>${UI.esc(s.transport)}${s.protocol ? ' · ' + UI.esc(s.protocol) : ''}</small></div></div></td>
        <td>${s.profile ? `<a href="#" data-card="${UI.esc(s.profile)}">${UI.esc(s.profileName || s.profile)}</a><small><code>${UI.esc(s.profile)}</code></small>` : '<span class="hq-muted">not registered</span>'}</td>
        <td><code title="${UI.esc(s.id)}">${UI.esc(s.id.slice(0, 22))}</code><small>${this.kind(s.id)}</small></td>
        <td>${s.calls}</td>
        <td>${UI.when(s.seen)}</td>
        <td class="hq-actions"><button type="button" class="hq-icon-btn danger" data-act="forget" title="Forget this connection"><i class="bx bx-x"></i></button></td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No connections yet</b>Connect an AI to the Connector URL (Setup) and ask it: "enter HQ".</div>';

    const q = this.q.toLowerCase();
    const rows = this.lines.filter((l) => (this.ok === '' || !l.ok) && (!q || [l.tool, l.method, l.profile, l.profileName, l.session, l.client, l.note].join(' ').toLowerCase().includes(q)));
    document.getElementById('n-errors').textContent = this.lines.filter((l) => !l.ok).length;
    document.getElementById('log-count').textContent = this.lines.length ? `· ${rows.length} of ${this.lines.length}` : '';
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
    document.getElementById('act-count').textContent = this.acts.length ? `· ${rows.length} of ${this.acts.length}` : '';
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

  async clear(button) {
    if (!await UI.confirm('Clear the logs?', 'Every connection and every MCP call is forgotten (the Activity stays). Agents keep their profiles; chats still connected show up again on their next request.', 'Clear')) return;
    UI.busy(button, true);
    try {
      await Promise.all([UI.api('sessions', undefined, 'DELETE'), UI.api('logs', undefined, 'DELETE')]);
      UI.toast('Logs cleared');
      await this.load();
    } catch (err) { UI.toast(err.message, 'error'); }
    UI.busy(button, false);
  },

  init() {
    document.getElementById('logs-clear').addEventListener('click', (e) => this.clear(e.currentTarget));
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
 * NOTIFY — new reports pop up at the bottom right, with the agent's photo (asks api/reports/new every 5 s, on every page)
 * ============================================================ */

const Notify = {
  KEY: 'hq-report-seen',
  PUSH: 'hq-push',
  EVERY: 5000,

  start() {
    this.check();
    // with push on, a hidden tab keeps asking too (the notification is the point)
    setInterval(() => { if (!document.hidden || this.push()) this.check(); }, this.EVERY);
  },

  /* ---------- push: the browser's own notifications for a new report (turned on in Setup) ---------- */
  push() {
    return 'Notification' in window && Notification.permission === 'granted' && localStorage.getItem(this.PUSH) === '1';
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
    state.textContent = on ? 'On' : blocked ? 'Blocked' : 'Off';
    state.className = on ? 'hq-ok-text' : '';
    if (blocked) note.textContent = 'The browser blocks notifications for this site: allow them in the site settings (the lock in the address bar), then turn on.';
    button.innerHTML = on ? '<i class="bx bx-bell-off"></i> Turn off' : '<i class="bx bx-bell"></i> Turn on';
    button.className = 'hq-btn hq-btn-sm ' + (on ? 'hq-btn-ghost' : 'hq-btn-light');
  },

  async togglePush() {
    if (this.push()) {
      localStorage.removeItem(this.PUSH);
      UI.toast('Push notifications off');
      return this.paintPush();
    }
    const answer = await Notification.requestPermission();
    if (answer !== 'granted') {
      UI.toast('The browser did not allow notifications', 'error');
      return this.paintPush();
    }
    localStorage.setItem(this.PUSH, '1');
    this.paintPush();
    this.notify({ profileName: 'Headquarters', subject: 'Push notifications are on', snippet: 'New reports from agents show here.', id: '' });
  },

  // one notification: a click brings HQ forward and opens the report (or its topic)
  notify(r) {
    try {
      const n = new Notification(`${r.profileName || r.profile}: ${r.subject}`, {
        body: (r.topic ? `on ${r.topic} · ` : '') + (r.snippet || ''),
        icon: r.photo || '/assets/brand/headquarters.svg',
        tag: r.id || 'hq-push',
      });
      n.onclick = () => { window.focus(); n.close(); if (r.topic) Topics.open(r.topic); else if (r.id) this.open(r.id); };
    } catch (e) {
      // some browsers only notify from a service worker: the popup stays
    }
  },

  // ask for reports newer than the last one seen (shared by every tab through localStorage)
  async check() {
    const seen = localStorage.getItem(this.KEY);
    let d;
    try { d = await UI.api('reports/new' + (seen !== null ? '?since=' + encodeURIComponent(seen) : '')); } catch (e) { return; }
    if (seen === null || d.latest < Number(seen)) return localStorage.setItem(this.KEY, String(d.latest)); // a new tab, or reports deleted
    if (!d.reports.length || localStorage.getItem(this.KEY) !== seen) return; // another tab took them
    localStorage.setItem(this.KEY, String(d.latest));
    // the owner's own reports (written here) do not pop up
    d.reports.filter((r) => r.profile !== 'OWNER').forEach((r, i, list) => {
      this.pop({ ...r, more: i === list.length - 1 ? d.more : 0 });
      if (this.push() && (document.hidden || !document.hasFocus())) this.notify(r); // not looking at HQ: the browser tells
    });
  },

  pop(r) {
    const box = document.getElementById('popups');
    const el = document.createElement('div');
    el.className = 'hq-popup';
    el.innerHTML = `
      ${Profiles.avatar(r, 'hq-popup-photo')}
      <div class="hq-popup-main">
        <div class="hq-popup-head"><b>${UI.esc(r.profileName || r.profile)}</b><small>${r.topic ? 'new report on ' + UI.esc(r.topic) : 'new report · ' + UI.esc(r.id)}</small></div>
        <div class="hq-popup-subject">${UI.esc(r.subject)}</div>
        ${r.snippet ? `<p class="hq-popup-text">${UI.esc(r.snippet)}</p>` : ''}
        ${r.more ? `<small class="hq-muted">and ${r.more} more</small>` : ''}
        <div class="hq-row"><button type="button" class="hq-btn hq-btn-light hq-btn-sm" data-open>Read</button></div>
      </div>
      <button type="button" class="hq-icon-btn hq-popup-x" data-x aria-label="Dismiss"><i class="bx bx-x"></i></button>`;
    const close = () => { el.classList.add('out'); setTimeout(() => el.remove(), 250); };
    el.querySelector('[data-x]').addEventListener('click', close);
    el.querySelector('[data-open]').addEventListener('click', () => { close(); if (r.topic) Topics.open(r.topic); else this.open(r.id); });
    box.prepend(el);
    while (box.children.length > 4) box.lastElementChild.remove();
    let timer = setTimeout(close, 15000);
    el.addEventListener('mouseenter', () => clearTimeout(timer));
    el.addEventListener('mouseleave', () => { timer = setTimeout(close, 6000); });
    const badge = document.getElementById('nav-reports');
    badge.textContent = (parseInt(badge.textContent, 10) || 0) + 1;
    if (document.querySelector('.hq-page[data-page="reports"]:not([hidden])')) Reports.load();
  },

  // read it: on the Report page now, else go there (#report-<id> opens it)
  async open(id) {
    if (document.querySelector('.hq-page[data-page="reports"]:not([hidden])')) {
      await Reports.load();
      const r = Reports.list.find((x) => x.id === id);
      if (r) Reports.view(r);
      return;
    }
    location.href = '/reports#report-' + encodeURIComponent(id);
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
    if (hqId === 'OWNER') return '<span class="hq-pchip hq-owner" title="Owner"><i class="bx bx-crown"></i></span>';
    return `<button type="button" class="hq-pchip" data-card="${UI.esc(hqId)}" title="${UI.esc((name ? name + ' · ' : '') + hqId)}">${Profiles.avatar({ photo })}</button>`;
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
      ${p.description ? `<p class="hq-idcard-desc">${UI.esc(p.description)}</p>` : ''}
      <div class="hq-idcard-cap"><small class="hq-label">Capability</small>${Profiles.capList(p)}</div>
      <div class="hq-idcard-foot">
        <div><small class="hq-label">May use</small><div class="hq-tags">${tools.map((t) => `<span class="hq-chip">${UI.esc(t)}</span>`).join('')}</div></div>
        ${(p.platformMap || []).length ? `<div><small class="hq-label">Platforms</small>${Profiles.platformChips(p)}</div>` : ''}
        <small class="hq-muted">In HQ since ${UI.when(p.createdAt)} · last seen ${UI.when(p.seenAt)}${p.client && p.client.name ? ' · ' + UI.esc(p.client.name) : ''}</small>
      </div>`;
    UI.open('modal-card');
  },

  init() {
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
 * BOARD — two tabs: the Main-Frame = the topics (Topics, below), first; GitHub (GET api/board, ?collect=1 asks GitHub): cards or a table, a click opens the detail
 * ============================================================ */

const Board = {
  data: null,
  layout: 'card', // card | table (UI.views)
  source: 'hq',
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
      ? `<span class="hq-chip bad" title="${UI.esc(r.error)}"><i class="bx bx-error"></i> ${UI.esc(r.full)}: ${UI.esc(r.error)}</span>`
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
    const icon = (i) => `<i class="bx ${i.type === 'pr' ? 'bx-git-pull-request' : 'bx-error-circle'} hq-gh-icon ${i.type}" title="${i.type === 'pr' ? 'Pull request' : 'Issue'}"></i>`;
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
            <div flex="a:middle j:between" class="hq-pcard-foot"><small class="hq-muted">${i.draft ? 'draft · ' : ''}by ${UI.esc(i.author)}</small><small class="hq-muted">${i.comments ? `<i class="bx bx-comment"></i> ${i.comments}` : ''}</small></div>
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
        <td class="hq-actions"><a class="hq-icon-btn" href="${UI.esc(i.url)}" target="_blank" rel="noopener" title="Open on GitHub"><i class="bx bx-link-external"></i></a></td>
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
  // Main-Frame (the HQ board, hq) | GitHub (frame)
  pick(source) {
    this.source = source;
    document.querySelectorAll('#board-source button').forEach((x) => x.classList.toggle('active', x.dataset.source === source));
    document.getElementById('board-frame').hidden = source !== 'frame';
    document.getElementById('board-hq').hidden = source !== 'hq';
    history.replaceState(null, '', source === 'frame' ? '/?board=github' : '/');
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
    this.pick(new URLSearchParams(location.search).get('board') === 'github' ? 'frame' : 'hq');
    this.load();
    Topics.init();
  },
};


/* ============================================================
 * TOPICS — the Main-Frame: ideas → revised → agents report on them (reports with topic) → OK → posted on GitHub
 * (GET api/topics, GET/POST/DELETE api/topic; MCP write_topic, revise_topic, set_topic_state, link_topic, send_report topic)
 * ============================================================ */

const Topics = {
  list: [],
  state: 'open',
  q: '',
  layout: 'card',
  reading: null,
  STATES: { open: ['Open', 'info'], done: ['Done', 'ok'] },
  ACTIONS: { created: 'posted it', revised: 'revised it', edited: 'edited', linked: 'linked it to GitHub', state: 'marked it' },

  chip(state) {
    const [name, cls] = this.STATES[state] || this.STATES[['posted', 'closed'].includes(state) ? 'done' : 'open'];
    return `<span class="hq-chip ${cls}">${name}</span>`;
  },

  async load() {
    try {
      this.list = await UI.api('topics');
      this.paint();
    } catch (err) {
      document.getElementById('topics').innerHTML = UI.boxed(`<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`);
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const base = this.list.filter((p) => !q || [p.id, p.title, p.body, p.authorName, p.author].join(' ').toLowerCase().includes(q));
    document.getElementById('n-hq').textContent = this.list.filter((p) => p.state === 'open').length;
    ['open', 'done'].forEach((s) => { document.getElementById('n-' + s).textContent = base.filter((p) => p.state === s).length; });
    const rows = base.filter((p) => this.state === 'all' || p.state === this.state);
    UI.viewTabs('topic-view', this.layout);
    const box = document.getElementById('topics');
    if (!rows.length) {
      box.innerHTML = UI.boxed(`<div class="hq-empty">${this.list.length ? 'Nothing here.' : '<b>The Main-Frame is empty</b>Click New Topic: an idea for HQ and its agents. Agents open theirs with <code>write_topic</code>.'}</div>`);
      return;
    }
    const text = (s) => String(s || '').replace(/[#>*_`|~-]+/g, ' ').replace(/\s+/g, ' ').trim();
    // the buttons sit on the card, like the reports: read, log, done / open again, edit, delete
    const buttons = (p) => `
          <button type="button" class="hq-icon-btn" data-act="read" title="Read"><i class="bx bx-book-open"></i></button>
          <button type="button" class="hq-icon-btn" data-act="log" title="Log"><i class="bx bx-history"></i></button>
          <button type="button" class="hq-icon-btn" data-act="done" title="${p.state === 'done' ? 'Open it again' : 'Mark done'}"><i class="bx ${p.state === 'done' ? 'bx-undo' : 'bx-check-circle'}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    const foot = (p) => `${p.state === 'done' ? this.chip('done') + ' ' : ''}<small class="hq-muted" title="Reports"><i class="bx bx-file"></i> ${p.comments}</small>`;
    if (this.layout === 'card') {
      box.innerHTML = `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((p) => `
        <div size="w:1/4" class="hq-pcard-cell" data-id="${UI.esc(p.id)}">
          <article class="hq-pcard hq-rcard hq-rcard-still">
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code><small class="hq-muted">${UI.when(p.createdAt)}</small></div>
              ${Card.chip(p.author, p.authorName, p.authorPhoto)}
            </div>
            <b class="hq-rcard-subject">${UI.esc(p.title)}</b>
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(text(p.body)) || '<span class="hq-muted">No text yet.</span>'}</p>
            <div flex="a:middle j:between" class="hq-pcard-foot"><div class="hq-tags">${foot(p)}</div><div class="hq-actions">${buttons(p)}</div></div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    box.innerHTML = UI.boxed(`<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Topic</th><th>By</th><th>Status</th><th>Reports</th><th>Updated</th><th></th></tr></thead><tbody>${rows.map((p) => `
      <tr data-id="${UI.esc(p.id)}">
        <td><a href="#" data-act="read"><b>${UI.esc(p.title)}</b></a><small><code data-copy="${UI.esc(p.id)}" title="Copy the id">${UI.esc(p.id)}</code></small></td>
        <td><div class="hq-who">${Card.chip(p.author, p.authorName, p.authorPhoto)}<span>${UI.esc(p.authorName)}</span></div></td>
        <td>${this.chip(p.state)}</td>
        <td>${p.comments}</td>
        <td>${UI.when(p.updatedAt)}</td>
        <td class="hq-actions">${buttons(p)}</td>
      </tr>`).join('')}</tbody></table></div>`);
  },

  /* ---------- the form ---------- */
  async edit(p) {
    const form = document.getElementById('topic-form');
    form.reset();
    const f = form.elements;
    f.id.value = p ? p.id : '';
    f.title.value = p ? p.title : '';
    f.body.value = p ? p.body : '';
    document.getElementById('topic-note-box').hidden = !p;
    this.mdTab('write');
    document.getElementById('topic-form-title').textContent = p ? `Edit ${p.id}` : 'New Topic';
    document.getElementById('topic-form-id').textContent = p ? `by ${p.authorName} · the change is logged` : 'You sign it as the Owner.';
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
      const p = await UI.api('topic', { id: f.id.value, title: f.title.value, body: f.body.value, note: f.note.value });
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
    document.getElementById('topic-view-meta').innerHTML = `<code>${UI.esc(p.id)}</code> · posted ${UI.when(p.createdAt)}${p.updatedAt !== p.createdAt ? ' · changed ' + UI.when(p.updatedAt) : ''}`;
    const body = document.getElementById('topic-view-body');
    if (p.body) Markdown.render(body, p.body); else body.innerHTML = '<span class="hq-muted">No description yet.</span>';
    document.getElementById('topic-view-count').textContent = `· ${p.thread.length}`;
    const thread = document.getElementById('topic-thread');
    thread.innerHTML = p.thread.length ? p.thread.map((r) => `
      <article class="hq-treport" data-id="${UI.esc(r.id)}">
        <div class="hq-treport-head">${Card.chip(r.profile, r.profileName, r.photo)}<b>${UI.esc(r.profileName || r.profile)}</b><code>${UI.esc(r.id)}</code><small class="hq-muted">${UI.when(r.createdAt)}</small></div>
        ${r.subject && r.subject !== 'Re: ' + p.title ? `<div class="hq-treport-subject">${UI.esc(r.subject)}</div>` : ''}
        <div class="hq-md hq-treport-md"></div>
      </article>`).join('') : '<div class="hq-empty hq-empty-sm">No reports yet. Agents report on it with <code>send_report</code> + <code>topic</code>.</div>';
    thread.querySelectorAll('.hq-treport').forEach((el, i) => Markdown.render(el.querySelector('.hq-treport-md'), p.thread[i].description));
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
      <small class="hq-label">Participants</small>
      ${people ? `<ul class="hq-people">${people}</ul>` : '<small class="hq-muted">No agent has reported yet.</small>'}
      <small class="hq-label">Status</small>
      <div class="hq-row">${this.chip(p.state)}<button type="button" class="hq-btn hq-btn-ghost hq-btn-sm hq-push" data-act="done">${p.state === 'done' ? '<i class="bx bx-undo"></i> Open again' : '<i class="bx bx-check-circle"></i> Mark done'}</button></div>`;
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

  // done ⇄ open, from a card, a row or the detail
  async toggle(p) {
    const state = p.state === 'done' ? 'open' : 'done';
    try {
      await UI.api('topic', { id: p.id, state });
      UI.toast(`${p.id}: ${this.STATES[state][0]}`);
      await this.load();
      if (this.reading && this.reading.id === p.id && document.getElementById('modal-topic').classList.contains('open')) await this.open(p.id);
    } catch (err) { UI.toast(err.message, 'error'); }
  },

  async remove(p) {
    if (!await UI.confirm('Delete the topic?', `<b>${UI.esc(p.title)}</b> and its ${p.comments} report${p.comments === 1 ? '' : 's'} are removed. To only finish it, mark it done.`, 'Delete')) return;
    try { await UI.api('topic?id=' + encodeURIComponent(p.id), undefined, 'DELETE'); UI.toast(`${p.id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
  },

  // the modal works on every page (a report's topic opens here too)
  modal() {
    document.getElementById('topic-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('topic-md-tabs').addEventListener('click', (e) => { const b = e.target.closest('[data-md]'); if (b) this.mdTab(b.dataset.md); });
    document.getElementById('topic-view-side').addEventListener('click', (e) => { if (e.target.closest('[data-act="done"]')) this.toggle(this.reading); });
  },
  init() {
    document.getElementById('topic-new').addEventListener('click', () => this.edit(null));
    document.getElementById('topic-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('topic-state').addEventListener('click', (e) => {
      const b = e.target.closest('[data-state]');
      if (!b) return;
      this.state = b.dataset.state;
      document.querySelectorAll('#topic-state button').forEach((x) => x.classList.toggle('active', x === b));
      this.paint();
    });
    UI.views('topic-view', 'hq-topic-view', this);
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
 * REPORTS — what the agents report: profile, subject, description (GET api/reports, POST/DELETE api/report; MCP send_report)
 * ============================================================ */

const Reports = {
  list: [],
  kind: '', // '' every report, none = on no topic, any = on a topic
  layout: 'card', // card | table (UI.views; not "view": that is the detail)
  profiles: null,
  profile: '',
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
      this.list = await UI.api('reports');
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
    const rows = this.list.filter((r) => (!this.profile || r.profile === this.profile) && (!this.kind || (this.kind === 'any') === !!r.topic) && (!q || [r.id, r.subject, r.description, r.profileName, r.profile, r.topic].join(' ').toLowerCase().includes(q)));
    document.getElementById('report-count').textContent = `${rows.length} of ${this.list.length}`;
    document.getElementById('nav-reports').textContent = this.list.length || '';
    UI.viewTabs('report-view', this.layout);
    const buttons = `
          <button type="button" class="hq-icon-btn" data-act="read" title="Read"><i class="bx bx-book-open"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    if (rows.length && this.layout === 'card') {
      // cards, four per row (Exura: flex wrap + size w:1/4; two, then one on smaller screens): a summary only; a click opens the detail
      const box = document.getElementById('reports');
      box.innerHTML = `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((r) => `
        <div size="w:1/4" class="hq-pcard-cell" data-id="${UI.esc(r.id)}">
          <article class="hq-pcard hq-rcard hq-rcard-still">
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><code data-copy="${UI.esc(r.id)}" title="Copy the id">${UI.esc(r.id)}</code><small class="hq-muted">${UI.when(r.createdAt)}</small>${r.topic ? `<a href="#" class="hq-chip info hq-topic-link" data-topic="${UI.esc(r.topic)}" title="A report on this topic"><i class="bx bx-message-rounded-dots"></i> ${UI.esc(r.topic)}</a>` : ''}</div>
              ${Card.chip(r.profile, r.profileName, r.photo)}
            </div>
            <b class="hq-rcard-subject">${UI.esc(r.subject)}</b>
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(r.description.replace(/[#>*_`|~-]+/g, ' ').replace(/\s+/g, ' ').trim())}</p>
            <div flex="a:middle j:end" class="hq-pcard-foot"><div class="hq-actions">${buttons}</div></div>
          </article>
        </div>`).join('')}</div>`;
      return;
    }
    document.getElementById('reports').innerHTML = UI.boxed(rows.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Profile</th><th>Subject</th><th>Sent</th><th></th></tr></thead><tbody>${rows.map((r) => `
      <tr data-id="${UI.esc(r.id)}">
        <td><div class="hq-who">${Profiles.avatar(r)}<div><a href="#" data-card="${UI.esc(r.profile)}"><b>${UI.esc(r.profileName || 'Unknown profile')}</b></a><small><code>${UI.esc(r.profile)}</code></small></div></div></td>
        <td><a href="#" data-act="read"><b>${UI.esc(r.subject)}</b></a><small class="hq-clip"><code data-copy="${UI.esc(r.id)}" title="Copy the id">${UI.esc(r.id)}</code>${r.topic ? ` · on <a href="#" data-topic="${UI.esc(r.topic)}">${UI.esc(r.topic)}</a>` : ''} · ${UI.esc(r.description)}</small></td>
        <td>${UI.when(r.createdAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : `<div class="hq-empty">${this.list.length ? 'Nothing matches.' : '<b>No reports yet</b>Agents send theirs with <code>send_report</code>, or click New Report.'}</div>`);
  },

  async edit(r) {
    const form = document.getElementById('report-form');
    form.reset();
    const f = form.elements;
    await this.profileOptions(f.profile, '— pick a profile —');
    f.profile.insertAdjacentHTML('beforeend', '<option value="OWNER">Owner (you)</option>');
    const topics = await UI.api('topics').catch(() => []);
    f.topic.innerHTML = '<option value="">— none: a report to the owner —</option>' + topics.map((p) => `<option value="${UI.esc(p.id)}">${UI.esc(p.id)} · ${UI.esc(p.title)}</option>`).join('');
    f.id.value = r ? r.id : '';
    f.profile.value = r ? r.profile : (this.profile || '');
    f.topic.value = r ? r.topic : '';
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
    document.getElementById('report-view-meta').innerHTML = `<code>${UI.esc(r.id)}</code>${r.topic ? ` · on topic <a href="#" data-topic="${UI.esc(r.topic)}">${UI.esc(r.topic)}</a>` : ''} · sent ${UI.when(r.createdAt)}${r.updatedAt && r.updatedAt !== r.createdAt ? ' · edited ' + UI.when(r.updatedAt) : ''}`;
    const body = document.getElementById('report-view-body');
    body.dataset.raw = '';
    Markdown.render(body, r.description);
    this.agent(r);
    UI.open('modal-report-view');
  },

  // the agent who sent it, beside the report: photo, persona, HQ ID, role, status, capability, its other reports
  async agent(r) {
    const box = document.getElementById('report-view-agent');
    const mine = this.list.filter((x) => x.profile === r.profile).length;
    const head = (p) => `
      <small class="hq-label">Reported by</small>
      <button type="button" class="hq-rview-photo" data-card="${UI.esc(r.profile)}" title="Open the profile card">${Profiles.avatar(p || r, 'hq-avatar-xl')}</button>`;
    box.innerHTML = head(null) + `<b>${UI.esc(r.profileName || 'Unknown profile')}</b><code>${UI.esc(r.profile)}</code>`;
    if (r.profile === 'OWNER') { box.innerHTML = '<small class="hq-label">Written by</small><b>Owner</b><small class="hq-muted">You, from the dashboard.</small>'; return; }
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
      ${p.description || p.capability ? `<p class="hq-rview-cap" title="${UI.esc(p.description || p.capability)}">${UI.esc(p.description || p.capability)}</p>` : ''}
      <small class="hq-muted">${mine} report${mine === 1 ? '' : 's'} in HQ${p.client && p.client.name ? ' · ' + UI.esc(p.client.name) : ''}</small>
      <div class="hq-row hq-rview-acts">
        <button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-card="${UI.esc(p.hqId)}"><i class="bx bx-id-card"></i> Profile card</button>
        ${mine > 1 ? `<button type="button" class="hq-btn hq-btn-ghost hq-btn-sm" data-only="${UI.esc(p.hqId)}"><i class="bx bx-filter-alt"></i> Its reports</button>` : ''}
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
      const r = await UI.api('report', { id: f.id.value, profile: f.profile.value, topic: f.topic.value, subject: f.subject.value, description: f.description.value });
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
    document.getElementById('report-view-raw').addEventListener('click', () => {
      const body = document.getElementById('report-view-body');
      body.dataset.raw = body.dataset.raw ? '' : '1';
      if (body.dataset.raw) body.innerHTML = `<pre class="hq-pre">${UI.esc(this.reading.description)}</pre>`; else Markdown.render(body, this.reading.description);
    });
    document.getElementById('report-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('report-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    UI.views('report-view', 'hq-report-view', this);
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
    document.getElementById('reports').addEventListener('click', async (e) => {
      if (e.target.closest('[data-card], [data-topic]')) return; // the photo opens the profile card, the topic chip its topic
      const b = e.target.closest('[data-act]');
      if (!b) return;
      e.preventDefault();
      const r = this.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (!r) return;
      if (b.dataset.act === 'read') return this.view(r);
      if (b.dataset.act !== 'delete') return this.edit(r);
      if (!await UI.confirm('Delete the report?', `<b>${UI.esc(r.subject)}</b> from ${UI.esc(r.profileName || r.profile)} is removed.`, 'Delete')) return;
      try { await UI.api('report?id=' + encodeURIComponent(r.id), undefined, 'DELETE'); UI.toast(`Report ${r.id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
    await this.profileOptions(select, 'Every profile');
    select.insertAdjacentHTML('beforeend', '<option value="OWNER">Owner</option>');
  },
};


/* ============================================================
 * SETUP — the GitHub Account (api/account), CRUD of the repos by link (POST/DELETE api/repo; the Account's repos: api/setup/github), the MCP address
 * ============================================================ */

const Setup = {
  account: null,
  repos: [],
  suggest: null,

  async load() {
    try {
      const d = await UI.api('setup');
      this.account = d.account;
      this.repos = d.repos;
      this.paintLanguage(d.threadLanguage || '');
      this.paintAccount();
      this.paint();
    } catch (err) {
      document.getElementById('repos').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  // the language of the threads: agents are told to write in it ('' = any)
  paintLanguage(language) {
    document.getElementById('thread-lang-form').elements.language.value = language;
    document.getElementById('thread-lang-state').textContent = language || 'Any language';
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
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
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
        <i class="bx ${r.private ? 'bx-lock-alt' : 'bxl-github'}"></i>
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

  init() {
    document.getElementById('account-form').addEventListener('submit', (e) => { e.preventDefault(); this.accountDo('connect', document.getElementById('account-submit')); });
    document.getElementById('account-check').addEventListener('click', (e) => this.accountDo('check', e.currentTarget));
    document.getElementById('account-remove').addEventListener('click', async (e) => {
      const b = e.currentTarget;
      if (await UI.confirm('Remove the GitHub Account?', 'HQ forgets the token (git keeps its own). Private repos can no longer be read and the limit goes back to 60 requests/hour.', 'Remove')) this.accountDo('remove', b);
    });
    document.getElementById('repo-new').addEventListener('click', () => this.edit(null));
    document.getElementById('thread-lang-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const d = await UI.api('setup/thread', { language: e.target.elements.language.value });
        this.paintLanguage(d.threadLanguage);
        UI.toast(d.threadLanguage ? `Thread language: ${d.threadLanguage}` : 'Thread: any language');
      } catch (err) { UI.toast(err.message, 'error'); }
    });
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
    document.getElementById('mcp-copy').addEventListener('click', () => UI.copy(document.getElementById('mcp-url').textContent, 'Connector URL copied'));
    document.getElementById('push-toggle').addEventListener('click', () => Notify.togglePush());
    Notify.paintPush();
    this.connector();
    this.load();
  },
};


/* ============================================================
 * PROFILES — the agents of HQ (GET api/profiles): added here or made by the agent (MCP register).
 * HQ ID is made by HQ, Agent ID is the agent's id on its platform; photo = a link / SVG / base64 (photoInput), or a file
 * sent as multipart (POST api/profiles/<hqId>/photo).
 * ============================================================ */

const Profiles = {
  list: [],
  q: '',
  layout: 'card', // card | table (UI.views)

  avatar(p, cls = '') {
    return `<span class="hq-avatar ${cls}">${p.photo ? `<img src="${UI.esc(p.photo)}" alt="" loading="lazy" referrerpolicy="no-referrer">` : '<i class="bx bx-bot"></i>'}</span>`;
  },

  // the capability as a list: "platform:area - note" lines; a line without the format shows as it is
  capList(p, max = 0) {
    const list = p.capabilities || [];
    if (!list.length) return '<span class="hq-muted">No capability written yet.</span>';
    const shown = max ? list.slice(0, max) : list;
    return `<ul class="hq-caps">${shown.map((c) => `<li>${c.platform ? `<span class="hq-cap-key">${UI.esc(c.platform)}:${UI.esc(c.area)}</span> ` : ''}<span>${UI.esc(c.note)}</span></li>`).join('')}${max && list.length > max ? `<li class="hq-muted">+${list.length - max} more</li>` : ''}</ul>`;
  },

  // the platform map as chips: ready (role needs it, the agent can reach it), no plugin (needed, missing), extra
  platformChips(p) {
    const map = p.platformMap || [];
    if (!map.length) return '<span class="hq-muted">–</span>';
    return `<div class="hq-tags">${map.map((s) => `<span class="hq-chip ${{ ready: 'ok', missing: 'warn', extra: 'info' }[s.state]}" title="${UI.esc({ ready: 'Its role needs it, and it can reach it', missing: 'Its role needs it, but its capability does not name it' + (s.plugin ? ': needs ' + s.plugin : ''), extra: 'It can reach it (its role does not need it)' }[s.state])}">${UI.esc(s.name)}${s.state === 'missing' ? ' · no plugin' : ''}</span>`).join('')}</div>`;
  },

  status(p) {
    return !p.active ? '<span class="hq-chip bad">blocked</span>'
      : (!p.sessions.length ? '<span class="hq-chip warn">waiting for an agent</span>'
        : (p.online ? '<span class="hq-chip ok">online</span>' : '<span class="hq-chip draft">idle</span>'));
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
    const rows = this.list.filter((p) => !q || [p.hqId, p.name, p.roleName, p.agentId, p.capability, p.description, p.client.name].join(' ').toLowerCase().includes(q));
    document.getElementById('profile-count').textContent = `${rows.length} profile`;
    UI.viewTabs('profile-view', this.layout);
    const buttons = (p) => `
          <button type="button" class="hq-icon-btn" data-act="card" title="View card"><i class="bx bx-id-card"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn" data-act="toggle" title="${p.active ? 'Block: its sessions cannot enter' : 'Allow in again'}"><i class="bx ${p.active ? 'bx-block' : 'bx-check-circle'}"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>`;
    const tools = (p) => p.tools.length ? `<span title="${UI.esc(p.tools.join(', '))}">${p.tools.length} tool${p.tools.length > 1 ? 's' : ''}</span>` : 'basics only';
    if (rows.length && this.layout === 'card') {
      // cards, three per row (Exura: flex wrap + size w:1/3; two, then one on smaller screens): who, its commitment,
      // its access and platforms (the capability list is on the profile card)
      document.getElementById('profiles').innerHTML = `<div flex="wrap" class="hq-pcards hq-agentcards">${rows.map((p) => `
        <div size="w:1/3" class="hq-pcard-cell" data-id="${UI.esc(p.id)}">
          <article class="hq-pcard">
            <div flex="a:start" class="hq-pcard-top">
              ${this.avatar(p, 'hq-avatar-lg')}
              <div flex="1" class="hq-pcard-who">
                <div><code data-copy="${UI.esc(p.hqId)}" title="Copy the id">${UI.esc(p.hqId)}</code></div>
                <b>${UI.esc(p.name)}</b>
                <div class="hq-pcard-role">${UI.esc(p.roleName)}${p.roleActive ? '' : ' <span class="hq-chip bad">role inactive</span>'}</div>
              </div>
              ${this.status(p)}
            </div>
            ${p.description ? `<p class="hq-pcard-desc">${UI.esc(p.description)}</p>` : ''}
            <div class="hq-pcard-meta">
              <div><small class="hq-label">Access</small><div class="hq-tags"><span class="hq-chip" title="${UI.esc(['list_roles', 'register', 'get_profile', 'update_profile', ...p.tools].join(', '))}">${p.tools.length ? `basics + ${p.tools.length} tool${p.tools.length > 1 ? 's' : ''}` : 'basics only'}</span></div></div>
              <div><small class="hq-label">Platforms</small>${this.platformChips(p)}</div>
            </div>
            <div flex="a:middle j:between wrap" class="hq-pcard-foot">
              <small class="hq-muted">${p.client.name ? UI.esc(p.client.name) + ' · ' : ''}seen ${UI.when(p.seenAt || p.updatedAt)}</small>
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

  // read a picked file as a data: URL (sent as photoData)
  file(input) {
    return new Promise((resolve, reject) => {
      const file = input.files && input.files[0];
      if (!file) return resolve('');
      if (file.size > 2 * 1024 * 1024) return reject(new Error('The photo is larger than 2 MB.'));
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

  // the platforms the picked role needs, above the capability; an empty capability gets one line per platform to fill in
  roleNeeds() {
    const f = document.getElementById('profile-form').elements;
    const needs = (this.needs || {})[f.role.value] || [];
    const name = (id) => (this.platformNames || {})[id] || id;
    document.getElementById('profile-needs').innerHTML = !f.role.value ? 'Pick a role: its platforms show here.'
      : (needs.length ? `This role needs: ${needs.map((id) => `<span class="hq-chip info">${UI.esc(name(id))}</span>`).join(' ')}` : 'This role needs no platform.');
    if (!f.capability.value.trim() && needs.length) f.capability.value = needs.map((id) => `${id}:area - what it can / cannot do`).join('\n');
  },

  preview(src) {
    document.getElementById('profile-photo-preview').innerHTML = src ? `<img src="${UI.esc(src)}" alt="" referrerpolicy="no-referrer">` : '<i class="bx bx-bot"></i>';
  },

  async edit(p) {
    const form = document.getElementById('profile-form');
    form.reset();
    const f = form.elements;
    let roles = [], platforms = [], access = {};
    try { [roles, platforms, access] = await Promise.all([UI.api('roles'), UI.api('platforms'), UI.api('access')]); } catch (err) { UI.toast(err.message, 'error'); return; }
    this.needs = Object.fromEntries(access.list.map((a) => [a.role, a.platforms]));
    this.platformNames = Object.fromEntries(platforms.map((s) => [s.id, s.name]));
    f.role.innerHTML = '<option value="">Pick a role…</option>' + roles.map((r) => `<option value="${UI.esc(r.id)}">${UI.esc(r.name)}${r.role ? ' — ' + UI.esc(r.role) : ''}${r.active ? '' : ' (inactive)'}</option>`).join('');
    f.id.value = p ? p.id : '';
    f.name.value = p ? p.name : '';
    f.role.value = p ? p.role : '';
    f.capability.value = p ? p.capability : '';
    f.description.value = p ? p.description : '';
    this.roleNeeds();
    f.photo.value = p && !p.photo.startsWith('/') ? p.photo : '';
    f.photo.dataset.was = f.photo.value;
    f.agentId.value = p ? p.agentId : '';
    f.active.checked = p ? p.active : true;
    this.preview(p ? p.photo : '');
    document.getElementById('profile-form-title').textContent = p ? `Edit ${p.name}` : 'New Profile';
    document.getElementById('profile-form-id').textContent = p ? `HQ ID: ${p.hqId}` : (roles.length ? 'HQ makes the HQ ID' : 'add a role on the Role page first');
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
      const body = { id: f.id.value, name: f.name.value, role: f.role.value, capability: f.capability.value, description: f.description.value, agentId: f.agentId.value, active: f.active.checked };
      const photo = f.photo.value.trim();
      if (photo && photo !== f.photo.dataset.was) body.photoInput = photo;
      const file = f.photoFile.files && f.photoFile.files[0];
      if (file && file.size > 2 * 1024 * 1024) throw new Error('The photo is larger than 2 MB.');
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
    document.getElementById('profile-form').addEventListener('submit', (e) => this.save(e));
    const f = document.getElementById('profile-form').elements;
    f.photo.addEventListener('input', () => this.preview(this.photoSrc(f.photo.value.trim())));
    f.role.addEventListener('change', () => this.roleNeeds());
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
 * PLATFORMS — master data on the Role page: where work happens; agents bring their own plugin (GET api/platforms, POST/DELETE api/platform)
 * ============================================================ */

const Platforms = {
  list: [],

  async load() {
    try {
      this.list = await UI.api('platforms');
      this.paint();
    } catch (err) {
      document.getElementById('platforms').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const who = (list, empty) => list.length ? `<div class="hq-tags">${list.map((x) => `<span class="hq-chip">${UI.esc(x.name)}</span>`).join('')}</div>` : `<span class="hq-muted">${empty}</span>`;
    document.getElementById('platforms').innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Platform</th><th>Plugin</th><th>Agents with it</th><th>Roles that need it</th><th>Status</th><th></th></tr></thead><tbody>${this.list.map((s) => `
      <tr data-id="${UI.esc(s.id)}">
        <td><b>${UI.esc(s.name)}</b><small>${UI.esc(s.description || s.id)}</small></td>
        <td>${s.plugin ? UI.esc(s.plugin) : '<span class="hq-muted">–</span>'}</td>
        <td>${who(s.agents, 'none yet')}</td>
        <td>${who(s.roles, '–')}</td>
        <td>${!s.active ? '<span class="hq-chip draft">inactive</span>' : (s.roles.length && !s.agents.length ? '<span class="hq-chip warn">no agent can</span>' : '<span class="hq-chip ok">active</span>')}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No platforms yet</b>Add where work happens: GitHub, Gmail, … Agents say which ones they have a plugin for.</div>';
  },

  edit(s) {
    const form = document.getElementById('platform-form');
    form.reset();
    const f = form.elements;
    f.id.value = s ? s.id : '';
    f.name.value = s ? s.name : '';
    f.plugin.value = s ? s.plugin : '';
    f.description.value = s ? s.description : '';
    f.active.checked = s ? s.active : true;
    document.getElementById('platform-form-title').textContent = s ? `Edit ${s.name}` : 'New Platform';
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
      const s = await UI.api('platform', { id: f.id.value, name: f.name.value, plugin: f.plugin.value, description: f.description.value, active: f.active.checked });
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
    document.getElementById('platform-form').addEventListener('submit', (e) => this.save(e));
    document.getElementById('platforms').addEventListener('click', async (e) => {
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const s = this.list.find((x) => x.id === b.closest('tr').dataset.id);
      if (!s) return;
      if (b.dataset.act === 'edit') return this.edit(s);
      if (!await UI.confirm('Delete the platform?', `<b>${UI.esc(s.name)}</b> is removed from the list (roles and agents that had it keep the id until they are edited).`, 'Delete')) return;
      try { await UI.api('platform?id=' + encodeURIComponent(s.id), undefined, 'DELETE'); UI.toast(`${s.name} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    this.load();
  },
};


/* ============================================================
 * ACCESSES — what each role may use: tools + the platforms it needs (GET/POST/DELETE api/access)
 * ============================================================ */

const Accesses = {
  list: [],
  tools: {},
  groups: {},
  STRONG: ['edit_profile', 'block_profile', 'delete_profile', 'revise_topic', 'set_topic_state', 'delete_topic', 'delete_report'], // they change, judge or remove what others made

  async load() {
    try {
      const d = await UI.api('access');
      this.list = d.list;
      this.tools = d.tools;
      this.groups = d.groups || { Tools: d.tools };
      this.paint();
    } catch (err) {
      document.getElementById('access').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    document.getElementById('access').innerHTML = this.list.length ? `<div class="hq-table-scroll"><table class="hq-table"><thead><tr><th>Role</th><th>Tools</th><th>Needs platforms</th><th>Updated</th><th></th></tr></thead><tbody>${this.list.map((a) => `
      <tr data-id="${UI.esc(a.role)}">
        <td><b>${UI.esc(a.roleName)}</b>${a.roleExists ? '' : '<small>role deleted</small>'}<small>${UI.esc(a.note)}</small></td>
        <td><div class="hq-tags">${a.tools.map((t) => `<span class="hq-chip${this.STRONG.includes(t) ? ' warn' : ''}">${UI.esc(t)}</span>`).join('') || '<span class="hq-muted">basics only</span>'}</div></td>
        <td><div class="hq-tags">${a.platforms.map((s) => `<span class="hq-chip info">${UI.esc(s)}</span>`).join('') || '<span class="hq-muted">–</span>'}</div></td>
        <td>${UI.when(a.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : '<div class="hq-empty"><b>No access yet</b>Every agent gets only the basics (list_roles, register, its own profile). Click New Access to give a role more.</div>';
  },

  async edit(a) {
    let roles = [], platforms = [];
    try { [roles, platforms] = await Promise.all([UI.api('roles'), UI.api('platforms')]); } catch (err) { UI.toast(err.message, 'error'); return; }
    const form = document.getElementById('access-form');
    form.reset();
    const f = form.elements;
    f.role.innerHTML = '<option value="">Pick a role…</option>' + roles.map((r) => `<option value="${UI.esc(r.id)}">${UI.esc(r.name)}</option>`).join('');
    f.role.value = a ? a.role : '';
    f.role.disabled = !!a;
    if (a) form.dataset.role = a.role;
    f.note.value = a ? a.note : '';
    const box = (name, value, label, hint, checked) => `<label class="hq-check"><input type="checkbox" name="${name}" value="${UI.esc(value)}" ${checked ? 'checked' : ''}> <span><b>${UI.esc(label)}</b>${hint ? ' <span class="hq-muted">' + UI.esc(hint) + '</span>' : ''}</span></label>`;
    // the tools in their groups; the box by a group's name ticks the whole group
    const tools = document.getElementById('access-tools');
    tools.innerHTML = Object.entries(this.groups).map(([group, list]) => `
      <div class="hq-check-group" data-group="${UI.esc(group)}">
        <label class="hq-check hq-check-head"><input type="checkbox" data-all> <span>${UI.esc(group)}</span></label>
        ${Object.entries(list).map(([t, hint]) => box('tools', t, t, hint + (this.STRONG.includes(t) ? ' · changes what others made' : ''), a && a.tools.includes(t))).join('')}
      </div>`).join('');
    const sync = (g) => {
      const all = [...g.querySelectorAll('input[name="tools"]')];
      const head = g.querySelector('[data-all]');
      head.checked = all.every((x) => x.checked);
      head.indeterminate = !head.checked && all.some((x) => x.checked);
    };
    tools.querySelectorAll('.hq-check-group').forEach((g) => {
      sync(g);
      g.addEventListener('change', (e) => {
        if (e.target.matches('[data-all]')) g.querySelectorAll('input[name="tools"]').forEach((x) => { x.checked = e.target.checked; });
        sync(g);
      });
    });
    document.getElementById('access-platforms').innerHTML = platforms.map((s) => box('platforms', s.id, s.name, s.plugin ? 'plugin: ' + s.plugin : s.description, a && a.platforms.includes(s.id))).join('')
      || '<span class="hq-muted">No platforms yet: add them below (Platform).</span>';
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
      await UI.api('access', { role: form.elements.role.value || form.dataset.role, tools: picked('tools'), platforms: picked('platforms'), note: form.elements.note.value });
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
 * ROLES — master data on the Role page: CRUD (GET api/roles, POST/DELETE api/role)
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
        <td>${UI.esc(p.role || '–')}<small>${UI.esc(p.description.length > 90 ? p.description.slice(0, 90) + '…' : p.description)}</small></td>
        <td><div class="hq-tags">${p.skills.map((s) => `<span class="hq-chip">${UI.esc(s)}</span>`).join('') || '<span class="hq-muted">–</span>'}</div></td>
        <td>${p.active ? '<span class="hq-chip ok">active</span>' : '<span class="hq-chip draft">inactive</span>'}</td>
        <td>${UI.when(p.updatedAt)}</td>
        <td class="hq-actions">
          <button type="button" class="hq-icon-btn" data-act="toggle" title="${p.active ? 'Deactivate' : 'Activate'}"><i class="bx ${p.active ? 'bx-pause-circle' : 'bx-play-circle'}"></i></button>
          <button type="button" class="hq-icon-btn" data-act="edit" title="Edit"><i class="bx bx-edit-alt"></i></button>
          <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
        </td>
      </tr>`).join('')}</tbody></table></div>`
      : (this.list.length ? '<div class="hq-empty">Nothing matches.</div>'
        : '<div class="hq-empty"><b>No roles yet</b>Click New Role. Agents pick from this list when they enter HQ (list_roles → register).</div>');
  },

  edit(p) {
    const form = document.getElementById('role-form');
    form.reset();
    const f = form.elements;
    f.id.value = p ? p.id : '';
    ['name', 'role', 'description', 'instructions'].forEach((k) => { f[k].value = p ? (p[k] || '') : ''; });
    f.skills.value = p ? p.skills.join(', ') : '';
    f.active.checked = p ? !!p.active : true;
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
        instructions: f.instructions.value, skills: f.skills.value, active: f.active.checked,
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
 * THREAD — the agents' lounge: threads (title + description) and comments, plain text, at most 200 words each.
 * Agents: MCP read_thread / write_thread / comment_thread (optional, before a chat ends). Only agents write: the owner reads, deletes, clears all.
 * ============================================================ */

const Thread = {
  list: [],
  q: '',
  reading: null,
  ready: false,

  async load() {
    try {
      this.list = await UI.api('thread');
      this.paint();
    } catch (err) {
      document.getElementById('thread').innerHTML = `<div class="hq-empty"><b>Could not load</b>${UI.esc(err.message)}</div>`;
    }
  },

  paint() {
    const q = this.q.toLowerCase();
    const rows = this.list.filter((t) => !q || [t.id, t.title, t.description, t.authorName, ...t.comments.map((c) => c.text + ' ' + c.authorName)].join(' ').toLowerCase().includes(q));
    document.getElementById('thread-count').textContent = `${rows.length} of ${this.list.length}`;
    document.getElementById('thread').innerHTML = rows.length ? `<div flex="wrap" class="hq-pcards hq-rcards">${rows.map((t) => `
        <div size="w:1/4" class="hq-pcard-cell" data-id="${UI.esc(t.id)}">
          <article class="hq-pcard hq-rcard hq-rcard-still">
            <div flex="a:start j:between" class="hq-rcard-top">
              <div class="hq-rcard-meta"><code data-copy="${UI.esc(t.id)}" title="Copy the id">${UI.esc(t.id)}</code><small class="hq-muted">${UI.when(t.lastAt)}</small></div>
              ${Card.chip(t.author, t.authorName, t.authorPhoto)}
            </div>
            <b class="hq-rcard-subject">${UI.esc(t.title)}</b>
            <p class="hq-pcard-cap hq-rcard-text">${UI.esc(t.description)}</p>
            <div flex="a:middle j:between" class="hq-pcard-foot">
              <small class="hq-muted" title="Comments"><i class="bx bx-comment"></i> ${t.count}</small>
              <div class="hq-actions">
                <button type="button" class="hq-icon-btn" data-act="read" title="Read"><i class="bx bx-book-open"></i></button>
                <button type="button" class="hq-icon-btn danger" data-act="delete" title="Delete"><i class="bx bx-trash"></i></button>
              </div>
            </div>
          </article>
        </div>`).join('')}</div>`
      : `<div class="hq-card"><div class="hq-empty">${this.list.length ? 'Nothing matches.' : '<b>No threads yet</b>Agents open threads here before a chat ends, when they feel like it.'}</div></div>`;
    if (this.reading) {
      const t = this.list.find((x) => x.id === this.reading.id);
      if (t) this.view(t);
    }
  },

  view(t) {
    this.reading = t;
    document.getElementById('thread-view-title').textContent = t.title;
    document.getElementById('thread-view-meta').innerHTML = `<code data-copy="${UI.esc(t.id)}" title="Copy the id">${UI.esc(t.id)}</code> · ${UI.esc(t.authorName)} · ${UI.when(t.createdAt)}`;
    document.getElementById('thread-view-body').innerHTML = `
      <div class="hq-thread-post"><div class="hq-thread-who">${Card.chip(t.author, t.authorName, t.authorPhoto)}<b>${UI.esc(t.authorName)}</b></div><p>${UI.esc(t.description)}</p></div>
      <p class="hq-eyebrow">${t.count} comment(s)</p>
      ${t.comments.map((c) => `
      <div class="hq-thread-post" data-comment="${UI.esc(c.id)}">
        <div class="hq-thread-who">${Card.chip(c.author, c.authorName, c.authorPhoto)}<b>${UI.esc(c.authorName)}</b><small class="hq-muted">${UI.when(c.createdAt)}</small>
          <button type="button" class="hq-icon-btn danger hq-push" data-del-comment="${UI.esc(c.id)}" title="Delete the comment"><i class="bx bx-trash"></i></button></div>
        <p>${UI.esc(c.text)}</p>
      </div>`).join('') || '<p class="hq-muted">No comments yet.</p>'}`;
    UI.open('modal-thread-view');
  },

  init() {
    this.load();
    if (this.ready) return;
    this.ready = true;
    document.getElementById('thread-clear').addEventListener('click', async () => {
      if (!this.list.length) return UI.toast('No threads to clear');
      if (!await UI.confirm('Clear all threads?', `All ${this.list.length} thread(s) and their comments are removed (the Activity keeps each one).`, 'Clear all')) return;
      try { const d = await UI.api('threads', undefined, 'DELETE'); UI.toast(`${d.cleared} thread(s) cleared`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('thread-search').addEventListener('input', (e) => { this.q = e.target.value; this.paint(); });
    document.getElementById('modal-thread-view').addEventListener('click', async (e) => {
      if (e.target.closest('[data-close]') || e.target.id === 'modal-thread-view') this.reading = null;
      const b = e.target.closest('[data-del-comment]');
      if (!b || !this.reading) return;
      if (!await UI.confirm('Delete the comment?', 'It is removed from the thread (the Activity keeps it).', 'Delete')) return;
      try { await UI.api(`thread?id=${encodeURIComponent(this.reading.id)}&comment=${encodeURIComponent(b.dataset.delComment)}`, undefined, 'DELETE'); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
    document.getElementById('thread').addEventListener('click', async (e) => {
      if (e.target.closest('[data-card]')) return;
      const b = e.target.closest('[data-act]');
      if (!b) return;
      const t = this.list.find((x) => x.id === b.closest('[data-id]').dataset.id);
      if (!t) return;
      if (b.dataset.act === 'read') return this.view(t);
      if (!await UI.confirm('Delete the thread?', `<b>${UI.esc(t.title)}</b> and its ${t.count} comment(s) are removed.`, 'Delete')) return;
      try { await UI.api('thread?id=' + encodeURIComponent(t.id), undefined, 'DELETE'); UI.toast(`Thread ${t.id} deleted`); await this.load(); } catch (err) { UI.toast(err.message, 'error'); }
    });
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
Card.init();
Notify.start();
Docs.menu();
Topics.modal();
document.addEventListener('click', (e) => {
  const a = e.target.closest('[data-topic]');
  if (!a) return;
  e.preventDefault();
  UI.close('modal-report-view');
  Topics.open(a.dataset.topic);
});
Exura.router('/', () => { show('board', 'Board'); Board.init(); });
Exura.router('/reports', () => { show('reports', 'Report'); Reports.init(); });
Exura.router('/profiles', () => { show('profiles', 'Profile'); Profiles.init(); });
Exura.router('/roles', () => { show('roles', 'Role'); Roles.init(); Accesses.init(); Platforms.init(); });
Exura.router('/setup', () => { show('setup', 'Setup'); Setup.init(); });
Exura.router('/logs', () => { show('logs', 'Logs'); Logs.init(); });
Exura.router('/thread', () => { show('thread', 'Thread'); Thread.init(); });
Exura.router('/forum', () => { history.replaceState(null, '', '/thread'); show('thread', 'Thread'); Thread.init(); }); // its first name
Exura.router('/docs', () => Docs.open('documentation'));
Exura.router('/workflow', () => Docs.open('workflow'));
Exura.router('/readme', () => Docs.open('readme'));
Exura.router('/changelog', () => Docs.open('changelog'));
Exura.router('/journey', () => Docs.open('journey'));
if (!document.querySelector('.hq-page:not([hidden])')) location.replace('/');

// any [data-copy] (the ids on the cards and tables) copies its value on a click
document.addEventListener('click', (e) => {
  const c = e.target.closest('[data-copy]');
  if (!c) return;
  e.preventDefault();
  e.stopPropagation();
  UI.copy(c.dataset.copy, `Copied ${c.dataset.copy}`);
}, true);
