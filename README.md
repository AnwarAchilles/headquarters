# Headquarters

Management for multiple AI agents. Every chat that connects through **MCP** picks an **agent profile** and follows its instructions; the dashboard shows the profiles (CRUD) and the chats that connected.

Built the DEVNEET way, the same skeleton as Orphic: Rune (`cast`), ExuraPHP / ExuraJS / ExuraCSS, settings in `.echoes/`, Cloudflare Tunnel through Rune Liberation.

## Start

```
composer install
php cast setup        # build, example profiles, (optional) your domain + Cloudflare + owner password
php cast start        # serve + tunnel, each in its own window
```

Without a domain: `php cast start --local` (this computer only) or `php cast start --quick` (a temporary `*.trycloudflare.com` address).

Dashboard: `http://127.0.0.1:8000` (this computer only). MCP: `<address>/mcp`.

## Connect an AI

- **Claude.ai**: Settings → Connectors → Add custom connector → `https://<your domain>/mcp`
- **Claude Code**: `claude mcp add --transport http headquarters http://127.0.0.1:8000/mcp`
- **stdio** (Claude Desktop, Cursor): `php cast mcp-config` prints the configuration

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

## Casts

`build` · `serve` (`--port --url --public`) · `start` (`--hostname --quick --local --forget`) · `tunnel` (`--install --login --name --hostname --token`) · `check` (`--url`) · `setup` · `mcp` · `mcp-config` · `profiles` · `seed [--force]` · `auth` (`--password --revoke --off`) · `echoes` (`--set --forget`) · `lint`

## Access

From outside (through the tunnel) only `/mcp` and OAuth answer; the dashboard is local only. Set an owner password (`php cast auth --password=…`) before you put it on a public address: MCP clients then sign in with OAuth 2.1.
