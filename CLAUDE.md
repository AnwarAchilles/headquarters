# CLAUDE.md — Headquarters

Management for multiple AI agents: agent profiles (CRUD on the dashboard) served to every chat that connects through MCP; each chat picks a profile and follows its instructions. Owner works on **Windows** (PHP 8.2 portable, **no mbstring**: use `Headquarters::cut()`, never `mb_*`), tests locally; answer in **Indonesian**, short. Do not put the owner's email in commands.

Same skeleton as Orphic (`../orphic`, the reference) — keep it: Rune `cast`, ExuraPHP/JS/CSS (`php exura setup` → `src/vessel/`), `.echoes/` settings (no .env), Cloudflare Tunnel via Rune Liberation (`@liberation/cloudflared@latest`), OAuth 2.1 for MCP (`core/Auth.php`, copied from Orphic). The dashboard look follows apex_central (dark, Inter, green `#15E289`, sidebar + table + modal CRUD), own `hq-*` classes in `src/index.css`.

## Layout
```
cast                  every command: setup, start, doctor, connect, password, profiles; dev build, lint; hidden serve/tunnel/mcp.
                      Plain Chanter::cast('name --spells', fn, 'summary') (Rune's list); details in HQ_HELP, hq_help() answers `--help`
core/ (Headquarters\) Headquarters (paths, url, slug, cut), Echoes, Liberation, Auth, Profile (storage/profiles/<id>.json),
                      Session (storage/sessions.json: every MCP chat), Mcp/{Server, Tools, RpcException}
src/                  THE WEB — edit here, then `php cast build`:
  index.php           front door: /mcp → /api/mcp, Auth (outside = only /mcp, OAuth, brand), /api/* → api.php
  api.php             ExuraPHP routes: mcp, status, profiles/profile, sessions/session
  index.head.html · index.html · index.css · index.js   dashboard: Home (/) + Profiles (/profiles), Exura.router
dist/                 web root, BUILT (dist/index.php + dist/api.php git-ignored); dist/assets/brand/
storage/examples/     example profiles (`php cast profiles --examples`)
```

## Gotchas
- Cloudflare: cert.pem = one zone (shared with orphic). `setup` reads its zone (API, cached ~/.cloudflared/zones.json), parks other logins as cert-<zone>.pem, and is the only place that creates the tunnel + DNS record; `start` only runs them.
- Crafter strips `<script>`, `</script>`, `<style>`, `<?php`, `<?=`, `?>` from shards: never write them in src (index.html is static, no PHP).
- MCP HTTP: `initialize` makes a session and answers `Mcp-Session-Id`; a request without it gets a guessed `anon-<hash>` session. stdio = `stdio-<id>` per process. Tools take the session from `Server::current()`.
- Exura answers errors with `{error: {message}}`; user-facing errors go through `hq_fail()` (422/404).

## Workflow
Code in `src/` / `core/`, `php cast build`, `php cast lint`. The owner runs and checks the dashboard: no screenshots needed.

## Open ideas
Sending a message from the dashboard to a connected chat (MCP cannot push to a chat: needs an inbox the AI polls, or the Claude API) · more pages on the dashboard.
