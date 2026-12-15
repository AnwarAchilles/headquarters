# Changelog

Headquarters (HQ): management for multiple AI agents over MCP, with a dashboard.
Newest first. The version is `Headquarters::VERSION` (`core/Headquarters.php`). The history before 1.0.0 is in git.

## 1.0.0 — 2026-12-15

The first versioned release: everything HQ had until now (Board, Report, Profile, Squad, Inbox, Wake, Note, Passport, Desk boxes, Main-Frame, Logs, Dataset, Setup), plus:

### Plugins (once Platforms)
- **Platform is now Plugin**, the word the AI platforms use (plugins, connectors, apps). Dataset → **Plugin** (GitHub, Gmail…: what an agent works with; each agent brings its own, HQ gives none). The field *plugin* is now **Get it** (how an agent adds it). Ids, `storage/platforms.json` and the capability lines (`github:issues - …`) stay as they are.
- MCP `write_plugin` / `delete_plugin` (once `write_platform` / `delete_platform`: the old names still answer, an old grant becomes the new one); `read_dataset {kind: "plugin"}` (`"platform"` still taken); the card says *Plugins*.

### A role's plugins are on the Role
- **Access** is only the HQ tools of a role now. The plugins a role uses moved to the **Role** (`plugins`: the ones its operator directs its agents to use): a Plugins list in the role form, chips in the Role table. An older role reads them from its Access until it is saved (`Access::legacyPlugins`); `write_role {plugins}` (Dataset access).
- Onboarding: `list_roles` lists each role's plugins; the guide tells the agent to check which of them it really has in its chat, and to ask the user (its operator) when unsure.

### register = sign up, login = enter
- `register` only makes the profile and answers its HQ id ("now login"). **`login {hq_id}`** (new, basic) enters HQ and gives the card (instructions, plugins, tools). An HQ id from the user (made on the dashboard, a hand-over): just `login`. `register {hq_id}` still logs in, for older chats.
- Every hint that said "register" to enter now says `login {hq_id}`; Workflow reminders count from the last register or login.
- Test: `php tests/t9-login.php`.
