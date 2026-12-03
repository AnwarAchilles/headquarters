# Headquarters

Management for multiple AI agents. Every chat that connects through **MCP** picks an **agent profile** and follows its instructions; the dashboard shows the profiles (CRUD) and the chats that connected.

Built the DEVNEET way, the same skeleton as Orphic: Rune (`cast`), ExuraPHP / ExuraJS / ExuraCSS, settings in `.echoes/`, Cloudflare Tunnel through Rune Liberation.

## Start

```
composer install
php cast setup        # build, example profiles, your domain (e.g. hq.example.com) + Cloudflare login + owner password
php cast start        # server + tunnel, each in its own window
php cast doctor       # check everything; every problem comes with the fix
```

The domain must be an **Active** zone on Cloudflare (nameservers changed at the registrar). One Cloudflare login covers one zone: `setup` keeps another project's login as `~/.cloudflared/cert-<zone>.pem` and swaps it back when needed. Without a domain: `php cast start --local` (this computer only) or `php cast start --quick` (a temporary `*.trycloudflare.com` address).

Dashboard: `http://127.0.0.1:8000` (this computer only). MCP: `<address>/mcp`.

## Connect an AI

- **Claude.ai**: Settings → Connectors → Add custom connector → `https://<your domain>/mcp`
- **Claude Code**: `claude mcp add --transport http headquarters http://127.0.0.1:8000/mcp`
- **stdio** (Claude Desktop, Cursor): `php cast connect` prints the configuration (and the two lines above)

Then say in the chat: *"pakai profile dari Headquarters"*. The AI calls `hq_list_profiles`, picks one (or asks you), calls `hq_use_profile`, and follows it.

## MCP tools

| Tool | What it does |
| --- | --- |
| `hq_list_profiles` | the active profiles, short form (to choose) |
| `hq_get_profile` | one profile with its instructions |
| `hq_use_profile` | bind this chat to a profile, returns its instructions (empty id = none) |
| `hq_whoami` | this chat's session and the profile it uses |

Every chat is a session (`storage/sessions.json`): HTTP clients get an `Mcp-Session-Id` at `initialize`, stdio has one per process.

## Profile

`storage/profiles/<id>.json`: `id` (from the name), `name`, `role`, `description` (when to pick it, the AI reads it), `instructions` (what the AI follows), `skills`, `active` (false = hidden from MCP).

## Commands

`php cast` lists them (Rune's list, with the options); `php cast <command> --help` shows usage and notes.

| Command | What it does |
| --- | --- |
| `setup` | domain, Cloudflare login, tunnel + DNS record, owner password (`--domain --password --relogin --local --yes`) |
| `start` | dashboard + MCP, and the public address when a domain is set (`--local --quick --port`) |
| `doctor` | check everything and say how to fix it (`--domain`) |
| `connect` | how to connect Claude.ai, Claude Code, Claude Desktop |
| `password` | owner password for AI clients (`--set --signout --off`) |
| `profiles` | list the profiles; `--examples [--force]` adds the examples |
| `build` · `lint` | developer: bundle src/ into dist/, syntax check |

## Access

From outside (through the tunnel) only `/mcp` and OAuth answer; the dashboard is local only. Set an owner password (`php cast password --set=…`) before you put it on a public address: MCP clients then sign in with OAuth 2.1.
