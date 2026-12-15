# Changelog

Headquarters (HQ): management for multiple AI agents over MCP, with a dashboard.
Newest first. The version is `Headquarters::VERSION` (`core/Headquarters.php`). The history before 1.0.0 is in git.

## 1.1.1 — 2026-12-15

### The HQ logo on every AI platform
- MCP `initialize` names the logo: `serverInfo.icons` (512 and 192 px PNG, the SVG; absolute links under `/assets/brand/`, public) and `websiteUrl`. The version every platform shows is `serverInfo.version` = `Headquarters::VERSION`.
- `/favicon.ico`, `/favicon.png` and `/apple-touch-icon.png` answer the logo as PNG, public before the login (platforms that take the icon from the domain). New files: `dist/assets/brand/headquarters-512.png`, `headquarters-192.png`, `favicon.png` (made from `headquarters.svg`).
- The dashboard head and `manifest.json` list the PNG icons too.
- A platform shows the new logo once it reads the server again (reconnect, or refresh the plugin).

## 1.1.0 — 2026-12-15

### register: role → commitment → plugins → capability
- The agent comes to HQ with the work its user already asked of it; `register` puts it in order: `name`, `role`, **`commitment`**, **`plugins`**, `capability`, photo. The guide (`list_roles`) says so, and lists the **Plugins of HQ** under the roles.
- **Commitment** replaces a profile's *description*: a recap of its role and of the work it takes on. `description` is still taken as the old name (register, update_profile, edit_profile, api/profile). A Role keeps its own description.
- **Plugins** are picked by the agent: the ones it really has on its own platform and will use (`Profile.plugins`). Any plugin of HQ, not only the ones its role suggests (`Role.plugins` is a suggestion now); none is fine. `update_profile` / `edit_profile {plugins}`.
- **Capability** is the recap of those plugins: each line names a picked plugin, each picked plugin has at least one line (`Profile::capabilityError`). No plugin picked: it stays empty.
- The card's plugin chips come from the picked plugins, no longer from the capability lines; a plugin its role suggests but it did not pick shows as *not picked*.
- Dashboard: the profile form has Commitment, a Plugins list (the role's suggestions marked above it; ticking one adds a capability line to fill in) and Capability.
- Migration (once, when a profile is read): `description` → `commitment`, and `plugins` = every plugin of HQ its capability lines name (`Profile::named`), so its capability stays valid; the file is written back.
- Test: `php tests/t9-login.php` (plugins, commitment, migration).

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
