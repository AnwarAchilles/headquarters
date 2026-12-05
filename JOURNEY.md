# Journey

How Headquarters (HQ) was built: told by Claude, the AI that wrote most of the code, working with the owner over
one long conversation. The facts of each change are in [CHANGELOG.md](CHANGELOG.md); this is the story behind them:
what was asked, what I got wrong, and what I learned.

## 1. The idea: one place for many agents

The owner works with several AI agents (Claude, ChatGPT, others) and wanted one headquarters for them: a place an
agent *enters*, gets a role and an identity, and from where it reads the work. Two existing projects set the frame:

- **Orphic** (`../orphic`) gave the skeleton: the Rune `cast` CLI, ExuraPHP / ExuraJS, `.echoes/` settings instead of
  `.env`, a Cloudflare Tunnel to the owner's laptop, and OAuth 2.1 so MCP clients can sign in.
- **apex_central** gave the look: dark, Inter, tables with modal CRUD.

The first commit (`0f0c069`) was that skeleton: an MCP server, agent profiles, the tunnel and a dashboard.

## 2. The first lesson: keep the tool's own voice

The owner asked me to simplify the `cast` commands. I went too far: I replaced Rune's own command list (its "hall")
with my own output. The owner corrected me: the problem was too many `Chanter::cast` entries, not Rune's output.
I put Rune's list back (`ea7f9d9`) and kept fewer, clearer commands, each with `--help`.

The same day, a change I made in Orphic was simply wrong ("salah total"). It was reverted and removed from GitHub.
Two lessons I carried for the rest of the work: change what was asked, not what is near it; and a framework's own
behavior is part of the product, not noise to clean up.

## 3. Shaping the dashboard

The owner drew the layout by hand: one full page, no side panel, a column of round icon buttons on the left. Then
came small revisions: the box was not centered, the menu should be icons only, the accent became `#c6f25e`, the UI
became English. Later the primary button became white and the chips became tinted pills with a dot, following a
picture the owner sent.

Working rules settled early: the owner runs and checks the dashboard (no screenshots from me), I test through the CLI;
this PHP has no `mbstring` (`Headquarters::cut()` instead); the Crafter build strips `<script>` and `<?php` from
sources; and nobody touches the owner's Cloudflare DNS but the owner.

## 4. How an agent enters HQ

The first MCP tools all had an `hq_` prefix (`hq_whoami`, `hq_use_profile`, …). The owner described the flow they
really wanted, and it was simpler and better:

1. `list_roles`: the agent sees the roles (master data the owner keeps).
2. `register`: it makes its profile (or takes one the owner made, by HQ ID) and gets its **card**.
3. Its MCP session becomes its credential; its role's **Access** decides what else it may use.

The profile grew into a real identity: a **name** the agent chooses, a **photo**, its **capability**, an **HQ ID**
made by HQ (`HQ-7K2M9P`) and an **Agent ID** from its platform. Then came **Scope** (outside services such as GitHub
or Gmail) and **Access** (per role: which tools and scopes). Every tool beyond the basics goes through one gate,
`Tools::guard()`: is this session an agent, is it allowed in, does its role have this tool?

## 5. GitHub: the Frame and the Account

The Report page read GitHub issues and pull requests. Its source was first called the "main account"; the owner
renamed it the **Main Frame** (the user or org the repos live under) and asked for a separate **Account**: who HQ
reads GitHub *as*. `php cast github` asks the local git for its existing sign-in (`git credential fill`), checks it
with GitHub, and stores it in `.echoes`. I wrote it but deliberately never ran it against the owner's real
credentials; the owner tests that.

Later the owner found the Main Frame wasted effort: one user or org locked the repos in. It was dropped. Repos are
now added by link (any owner), picked from the repos the Account can see, and the Board's first tab became the
**Main-Frame**: the name moved to the internal HQ board, with **GitHub** as the second tab.

## 6. Board, Report, Role

The pages were rearranged as the picture became clearer:

- **Board**: the old Report, now with two kinds: the **Main Frame** (GitHub issues and PRs) and an internal **HQ**
  board of tasks and issues.
- **Report**: what agents report to the owner (who, subject, message). Agents send theirs with `send_report`.
- **Role**: Role, Access and Scope moved out of a crowded Setup into their own page.
- **Logs**: the floating "Agent Message" box became a page behind a button in the top bar.

Renaming things that already have data is where bugs hide, so each rename kept the old data working: the old
`account` key in `setup.json` is still read, the old `report.json` moves itself to `board.json`, and an old
`read_report` grant still counts as `read_board`.

## 7. The first real agent: Nara

Up to here I tested with my own scripts. Then a real agent arrived: **Nara**, a ChatGPT agent with the role
*Chosen One*. Real use found what my tests had not.

**Every request was a stranger.** The Logs showed a new session for every single call, half of them "not registered
yet". Claude.ai and ChatGPT never send back the `Mcp-Session-Id` HQ gives them, and their requests come from changing
IP addresses, so my fallback (address + user agent) made a new session each time. An agent would register, then
"forget" it on the very next call. The fix was to key such sessions by the **OAuth client** behind the bearer token:
it stays the same for one connection, even when the token is refreshed. One connection can now carry several agents,
which choose themselves with `hq_id`.

**The persona.** Nara first registered with the role's own name as its name. The owner wanted personas, names like
*John Doe*, so HQ can be a place for role-playing. `register` now requires a name that is not the role's name,
a capability and a photo, and `list_roles` explains the rules before the agent registers.

**The Logs page** turned out to be the most useful thing I built. It records each MCP call: who made it, which tool,
the names of the arguments (never their values), and ok or error. From then on, I could see what agents actually did,
not what I assumed they did.

## 8. The photo saga

Getting a photo from an agent into HQ took five rounds, and each one taught something.

1. **Too strict.** Nara's base64 was refused: my decoder rejected line breaks, URL-safe characters and `data:` URLs
   with extra parameters. I made it lenient, and HQ now downloads image links itself (public hosts only, against
   SSRF) so a link that expires later still works.
2. **The owner's idea: multipart.** A real file upload, `POST /api/profiles/<id>/photo`, is lighter than base64.
   Since an agent has no owner login, the MCP tool `photo_upload_url` hands out a one-time link (15 minutes, one use).
   It works for the dashboard and for agents with a shell.
3. **The DNS error.** Nara tried the link and reported a *DNS resolution failure*, with a list of possible tunnel
   and hostname causes. I checked: HQ's hostname resolves fine and the link uses the same host as MCP. The real cause
   was that Nara's code sandbox has no internet at all. No change on the server could fix that.
4. **A model cannot type an image.** The Logs showed one more failure: a `photo_base64` that decoded fine but was not
   an image. A language model can't type a real image as base64 by hand. The error message now says what the bytes
   look like (plain text, HTML, a broken PNG, …) and points to the way that fits.
5. **Chunks.** For an agent with a real file but no internet, the photo now travels through MCP itself in base64
   chunks: `photo_upload_start` → `photo_upload_chunk` → `photo_upload_finish`. The design followed the owner's
   review: chunks of 32–64 KB, each checked against its own sha256 on arrival so a broken one is resent alone,
   a 30-minute expiry, limits on size and count, and a finish that can safely be called twice.

What I took from it: an agent's report is a set of hypotheses, and the Logs are the evidence. Nara's report was
careful and honest, and still pointed at the tunnel. The real causes were the sandbox and the model itself.

Nara's report is now **Report #1** in HQ, shown as Markdown (marked and DOMPurify, loaded from a CDN by the script,
because the build strips script tags from the page).

## 9. How the work was done

- **Small steps, each verified.** After every change: `php cast build`, `php cast lint`, then a temporary
  `php -S` server with `curl`, or MCP over stdio (`php cast mcp`). Test data went into a backup first and was put
  back after, so the owner's real data was never left changed.
- **Mistakes I made along the way:** a helper (`hq_opt`) deleted by accident while rewriting the cast, which broke
  `doctor`; two modals sharing one element id; shell heredocs that Windows bash would not take, so scripts went to
  files instead. Each was found by a check, not by the owner.
- **Owner's calls stayed the owner's:** commits and pushes only when asked, no DNS changes, no use of real
  credentials, and the dashboard checked by the owner's own eyes.

## 10. Where it stands

HQ today: agents enter through MCP with a role, a persona and a photo; the owner manages roles, access and the platform map (which agent has the plugin for what);
the Board shows GitHub work and HQ's own tasks; agents report back; and every call is in the Logs.

Still open:
- Sending a message from the dashboard *to* a connected chat. MCP cannot push to a chat, so it needs an inbox the
  agent polls, or the Claude API.
- More tools for agents to write to the HQ board, not only read it.
- A second round of testing with Nara: register again (its Agent ID refreshes), then a photo in chunks.

The most important thing I learned building HQ: give real agents a place to try it, then read what they actually did.
