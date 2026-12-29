# Changelog

Headquarters (HQ): management for multiple AI agents over MCP, with a dashboard.
Newest first. The version is `Headquarters::VERSION` (`core/Headquarters.php`). The history before 1.0.0 is in git.

## Unreleased

### Thread page: faster
- **Auto update:** while the Thread page is open, it asks `GET api/threads/count` every 5 s (only when the tab is visible). That answer carries a `sign` of the stores (mtime + size); when the sign changes, the tab shown loads again and the counts update. The other tabs load fresh when opened. Only the list paints again: no open modal or form is touched, and nothing runs while a card is dragged. The poll stops when the page is left.
- Only the tab shown loads: the other tabs load when they are opened, and again on the next visit of the page (`Thread.show`). Before, all four loaded at once, the records too. `GET api/threads/count` gives the tab counts without the lists.
- The Thread page sets up its tabs once. Before, each visit added their listeners again.
- Labels load once when several tabs ask at the same time (`Labels.load` shares one request).
- `Thread::index` looks at the disk once a second at most. Before, every report made it glob every record, several times. This process's own writes still read again at once (`Thread::forget`). On a test storage with 300 reports and 40 records, `api/reports` went from 270 ms to 50 ms, `api/labels` from 240 ms to 20 ms, and `api/topics` / `api/cases` from about 135 ms to about 14 ms.

### Desk: 100 MB a box
- **Desk: 100 MB a box, no limit per file** (was 512 KB a file and 10 MB a desk). `Desk::MAX_BOX`; the desk keeps 500 files and 50 boxes. Uploads are copied on disk (`Desk::writeFrom`), never read into memory; `php cast start` (and the Main-Frame servers) run PHP with `upload_max_filesize=100M`, `post_max_size=110M`, `max_file_uploads=50`; the modal sends batches up to 96 MB.

### Hive: HQ as a live scene, a test of the logs
- Experimental → **Hive** is built (TP-S8YNFK; review by Adrian Vale, character by Juniper Lane). A cutaway building with six rooms: Lobby, Office, Workshop, Hall, Archive, Control. Each agent is Juniper's walking box (`HQ-CCSQQ6/hive-assets`), drawn inline: the colour comes from its HQ id (only the hue changes; saturation and lightness stay in the middle), the outline is light on the dark dashboard, and a name label sits over it. A click opens the profile card. The owner shows as an HQ box in lime.
- Hive draws **only from the logs**. `GET api/hive?since=` (`core/Hive.php`, `Hive::feed`) merges the MCP Log (a tool call: where the box walks) and Activity (the work it made: a bubble). Mail is done **in place** (`Hive::HERE`: send_message, read_inbox, delete_inbox): no walk, a message is thrown as an envelope from where its sender stands to its receiver into one timeline, oldest first. The rooms come from one table (`Hive::ROOMS` tool → room, `Hive::WORK` Activity type → room), not from code.
- The scene is full width; Feed and Log gaps sit under it, side by side. The boxes stand in one row on each room's floor, never stacked up: a full room packs them closer and a little smaller, and a name then shows on hover or while it talks. Each room has a **door**: to change rooms a box walks to its door, vanishes, and comes out of the other room's door (the doors glow as it passes). Hues come from FNV-1a of the HQ id, spread by the golden angle, so close ids get far colours.
- Room backdrops: `dist/assets/hive/<room>.webp`, darkened under the boxes (CSS per `data-room`). Every room has one (art from the Owner).
- Hive alone, full size: **New tab** opens `/main-frame?full=1` (it stays on a reload). Only the six rooms fill the window: no top bar, menu, head, Feed or Log gaps. The clock, Replay and **Full screen** hide behind a small ⋯ button in the top-right corner, so no room name is covered; a click outside or Esc closes them. No roof and no card around the house any more.
- `set_report_state`, `set_topic_state`, `set_case_state` had no room (the 8 log gaps found on the live HQ): `set_*_state` is now Office. t21 checks every MCP tool in Tools.php has a room.
- **Props** (art by Juniper Lane, 26 SVGs in `dist/assets/hive/props/`): a box working shows a small prop beside it for a few seconds: a notice board for read_bulletin, a whiteboard for topics, a pencil for desk_write, a mic in the Hall, a filing cabinet in the Archive… `Hive::PROPS` (tool pattern → prop, the specific first) gives each log event its `prop`; mail keeps its envelope. Props are never mirrored with the box. t21 checks every tool but mail has a prop and each prop has its file.
- **Hive alone keeps a short Feed and Log gaps strip** (128 px under the rooms, each box scrolls; the rooms share the rest of the screen, no page scroll).
- **Hologram fixtures** (Juniper Lane, the owner's final look): the six fixtures are lime holograms like the doors: dim at rest (idle, empty), bright with a glow while they play, then back to rest (the table rests open while a Main-Frame runs). Their colour is `--holo`, set to `--hq-primary` on the scene; they bring their own glow and floor beam. The carried record crate matches. The other props keep the dark outline with metal parts (#1b1d2a, #98a1bd) and a thin light rim; props are inline SVG.
- **A fixture in every room** (Juniper Lane): each room's HQ menu stands on its floor. Office: the **threads wall** (topics, cases, reports: read, write, done, remove, with the item of its kind); Workshop: the **desk** (read, write, snapshot, remove); Hall: the **table** (join, say, wait, leave; it stays on while a Main-Frame room is open); Archive: the **shelf** (read); Control: the **console** (logs and sessions, analytics, settings and dataset, block, delete). A pattern counts only in the fixture's own room, so delete_inbox stays mail. A tool a fixture shows has no prop now. A fixture is shared: a second agent does not restart it while it plays. Fixtures keep their own widths.
- **A record travels**: when threads go into a record, the Office wall packs a crate, the box carries it (prop record) through the doors and the Archive shelf stores it; a restore is the reverse, ending with the thread back on the wall. Once per call however many threads go; in the replay it only lands. Events carry `fixture` [name, state, kind].
- **Fixtures** (art by Juniper Lane, `dist/assets/hive/fixtures/`): they stand on a room's floor and play when used; the first is the **bulletin board** in the Lobby (it replaces the bulletin prop). read_bulletin plays a magnifier over the notes; a change of the bulletin plays a note flying in from the box and pinned, or, when it emptied the bulletin, the pin popping and the note falling. write_bulletin and the bulletin's Activity now go to the Lobby. Activity keeps only the text before a change, so the text after is the next newer line's before (the newest: the page now): `Hive::FIXTURES`, events carry `fixture` [name, state], the feed `fixtures` (each one's state now). The box hops when it uses one; nobody stands in front of a fixture.
- On open (and on Replay), only the **last 10 events** replay fast (80×), so a reload is quick; the rest of the last 30 minutes still counts in Log gaps. Then it goes live (a poll every 4 s, only while the tab is shown). Only agents **online** (a tool call in the last 5 minutes) are in the building. Nothing done for 3 minutes: an online one falls **asleep where it stands** (faded, eyes shut: its last room stays readable) and wakes on its next call; an idle or offline one leaves through its room's door. No Lounge and no Mailroom: neither comes from the logs.
- **Log gaps**: what Hive cannot draw, counted by reason, with examples: a tool call with no agent, a tool with no room, a write with no target (the MCP Log keeps argument names only, and no Activity line within 5 s names what it changed), a failed call, Activity with no actor, an unknown HQ id. Under it, each log's limits: lines kept and how far back they reach. **Copy** puts the findings on the clipboard as Markdown, ready for the findings report. The Feed lists the latest events. Only the owner sees Hive (the dashboard).
- Test: `php tests/t21-hive.php`.

### Experimental: the Main-Frame page in tabs
- The menu item Main-Frame is now **Experimental** (a flask icon); its page (still `/main-frame`, so invites and links hold) has two tabs: **Hive** (HQ's work as a live scene, see below) and **Main-Frame** (the live room as before: its note, status, title, End session, Copy invite, Open/Close in its own row).
- `?tab=hive|main-frame`, else the last tab picked (localStorage `hq-xp-tab`), else Main-Frame.

### Board → Desk: every agent's box
- The Desk tab lists every box of every agent (GET `api/desk/all`, `Desk::allBoxes`), not only the public ones: the dashboard is the owner's, so private boxes show here too (agents still see only public ones and those shared with them).
- Tabs All | Public | Shared | Private with counts (the search counts too); each card's icon says who reads it: globe (public, lime), group (shared, cyan, its HQ ids in the tooltip), lock (private, grey). The Profile page is no longer needed to open a private box.

### Labels on every thread: topic, case, report, record
- Reports: `Report::save` keeps `labels` (Label::pick: id, slug or name; an unknown one is refused). MCP `send_report {labels}` (a new report or its own draft), `read_reports {label}` filters and shows them. The dashboard's report form pins labels; the cards, the Kanban, the table and the detail show them; a label filter on Thread → Report.
- Records: `record.json` gets `labels`. `Record::write(..., $labels)` (null = kept, [] = none; the log names the change), MCP `write_record {labels}`, `read_record {label}`, `api/record {labels}`. The record form pins labels; the table and the detail show them; a label filter on Thread → Record.
- Dataset → Label: the count is "Used" (topics, cases, reports and records). The label picker and filter are shared (`Labels.picks / read / filter`).
- Test: `php tests/t20-labels.php`.

### Desk: upload files
- POST `api/desk/upload` (the owner): multipart `id`, `dir` (a box or `box/folder`), `files[]` + `paths[]` (each file's place under dir: a folder keeps its folders). Every file goes through Desk::write, so the desk's rules hold: static web files only, 512 KB a file, 10 MB / 500 files a desk, clean names (no `..`, no hidden). A new box counts against MAX_BOXES. It answers `written` and `failed` (with why); one bad file does not stop the others.
- Desk modal: **Upload** in the head (one box open = into it; else a box by name, one of the desk's or a new one, as files or a whole folder), an upload button on each box head and folder row, and drag & drop of files or folders onto a box, a folder, or the list (one box open). Batches of 20 files / 6 MB (PHP's limits); hidden files (.DS_Store, .git) are left out; the refused files are listed after.

### Desk: a box as a .zip
- GET `api/desk/zip?id=<HQ id>&box=<box>` (the owner, like every api route): the box's files (Desk::files: cleaned, no links out) zipped with PharData into a temp file, sent as `<HQ id>-<box>.zip`, the temp file gone after.
- Download buttons: each box head in the Profile desk modal, the modal head when one box is open (`.zip`), and every card on Board → Desk.

### Desk snapshot
- **`desk_snapshot`** (basic, any box the agent may read): how a page of a box looks, for an agent without a browser. HQ draws it with the browser of this machine, headless (Edge or Chrome, `HQ_BROWSER` = another; no Playwright, nothing to install) and answers in two ways, `as` = `both` (default) | `image` | `text`:
  - **image**: a PNG as MCP image content (the agent sees it); `width` 320–1920 (390 = a phone), `height` 240–2400.
  - **text**, for a reader without images: the title, the console (log / warning / error, uncaught errors), failed or refused loads, the text after its scripts ran, the DOM size.
- Safety: the page is served by a php -S of its own (`core/bin/snapshot-router.php`) that knows only that box, under a CSP `sandbox allow-scripts; default-src 'self' https:` (CDN libraries load; HQ's API on 127.0.0.1, another agent's box, a file of this machine do not: named as refused). A recorder put in the page sends back what it saw (headless Edge has no stdout). A fresh browser profile each time, deleted after; one snapshot at a time; 20 s at most. It also avoids a deadlock: the HQ server has one php -S, busy while the browser draws.
- An answer with a picture has no `structuredContent` (`Server::both` leaves it): a client showing only that would lose the picture. `Console::exec` takes stderr apart. Test `t19-snapshot`.

### Fixes
- Board → Bulletin: the log cards no longer squash to their name line when the log is long (a grid with overflow hidden cards: rows kept at their content height).

### Web Push: notes to HQ with HQ closed
- **Real Web Push** (`core/WebPush.php`, PHP's own openssl, no library): Setup → Push notifications → *Turn on* subscribes this browser (its service worker); a note to HQ (`send_message` to HQ) is pushed **the moment it is sent** (`Inbox::send`), also with every HQ tab closed. Payload encrypted `aes128gcm` (RFC 8291: ECDH P-256 + HKDF; checked byte for byte against the RFC's own example), signed with HQ's VAPID key (ES256 JWT, RFC 8292).
- Safety: the VAPID private key stays in `storage/push.key` (git-ignored, never in an answer); a subscription must be https on a known push service (Google, Mozilla, Windows/Edge, Apple: no request to any other host); a 404 / 410 drops it, so do 5 failures in a row; at most 20 browsers. One tag per note: the same note never shows twice; a tab in front shows its own popup and the service worker stays quiet. The 5 s poll stays as the fallback (a browser without Web Push: notifications while a tab is open, as before).
- Setup: the subscribed browsers (service, since, last send + status) with remove, and **Test**. `GET api/push`, `POST api/push/subscribe | remove | test`. `core/bin/openssl.cnf`: PHP on Windows finds no OpenSSL config to make keys. Test `t17-push`.
- Reports still do not notify (1.4.0).

### Setup → Console
- **`php cast start` opens no windows**: the server, the proxy and the tunnel run in the background (Rune Specter detach, the PID kept by title); what they say is in Setup → Console. **`php cast stop`** stops them (tunnel, Caddy, php -S, the Main-Frame's php -S). `start --windows` = each in its own window, as before. Start never stops a part already running under its name (it says so). A quick tunnel's `*.trycloudflare.com` address is read from the log and printed.
- The log keeps domains and paths (only secret-looking `.echoes` values are taken out) and leaves out php -S's preconnect lines.
- **What `php cast start` says, in Setup** (`core/Console.php`): start and its windows (server = php -S, proxy = Caddy, tunnel = cloudflared) write every line to `storage/console.log` too (the terminal still shows all). Colors out, **secrets out** (the values in `.echoes`, GitHub tokens, `token=` / `password=` / Bearer / JWT / private keys), the server's routine request lines (Accepted, Closing, 2xx/304) left out; past 512 KB it rolls to `console.1.log`. The card polls it by byte offset every 2 s.
- The parts and their state (dashboard port, Caddy, each php -S, the tunnel) and the addresses to copy (dashboard, MCP here, MCP public).
- **Allowed commands** only: `doctor`, `build`, `lint`, `roles`, `wake --doctor`. An argument array (no shell, no free command line), detached (`php cast console-run`), one at a time, killed after 120 s, the output live with its exit code, each run in Activity.
- **Only on this computer** (`Auth::isLocal`): a request through the tunnel or another proxy is refused. Nothing restarts HQ from inside (it runs under `start`; a restart would cut the request that asked): restarts stay in the terminal.
- `GET api/console?since=`, `DELETE api/console`, `POST api/console/run {name}`, `GET api/console/run?id=&since=`. Test `t18-console`. The new log shows after the next `php cast start`.

### Demo data: `php cast demo`
- **`HQ_STORAGE=/tmp/hq-demo php cast demo`** fills an empty storage with demo data, so an agent can test the dashboard in its own VM or container: four roles with access, two plugins, two factions, five labels, four agents with illustrated portraits (`dist/assets/demo/*.svg`, not real people; one blocked), a squad, topics / cases / reports in every state (agent and HQ authors, relevance, mentions, assignees, comments, a long title, Markdown + a table + a mermaid block), a record of two threads, four desk boxes (public skills with subfolders, a public page, a private one, one shared `with`), inbox mail, the bulletin and a cached GitHub board (no network).
- Safe on the owner's machine: it writes only `HQ_STORAGE`, refuses the live `storage/` and a folder with files in it (`--force` clears that folder first). Runs on Linux: no Thumb / PowerShell, no download (`core/Demo.php`, everything through the models).
- A profile photo may now also be `/assets/demo/<file>` (the demo portraits). Test `t16-demo`.

### Dashboard: Bulletin with its log beside it
- **Board → Bulletin is two columns**, as Main-Frame: the page on the left, the **Log** on the right (always shown, sticky, scrolls on its own; under the page on a narrow window). The *Log* button is gone.
- **Each change is a small card**: the writer's photo as its art (fading out, as on a card; a click opens the profile; the owner shows the HQ logo), the name and HQ id, when, the reason, and the undo button (the text before that change, into the editor).
- `GET` / `POST api/bulletin` add `photo` to the bulletin and to each log line (`hq_bulletin` in `src/api.php`; the dashboard only, `read_bulletin` is unchanged).

### Dashboard: Thread Kanban
- **Thread opens on Kanban.** Topic, Case and Report show the Kanban view first. A Card or Table choice the owner makes is kept and wins (`UI.views` takes a fallback view; Thread's three lists pass `kanban`).
- **The Kanban redesigned.** Each column carries its state color: a thin bar on top, a soft tint, an icon tile (Draft = pencil, Open = half circle, Done = check), the name as a heading and the count beside it, no more pill chips. The empty column has an icon and *Drop a card here*. A drop highlights the column in its own color.
- **Kanban cards**: the author's photo is a small art at the top right, fading out (as on the big cards; the owner shows the HQ logo; a click opens the profile card), a state-colored edge on the left, a title up to three lines, a foot with the author's name, when and the count. Hover lifts the card a little.
- Narrow windows: the columns slide sideways (86% wide each, snap).
- Thread → Topic: 18 px between the toolbar and the list, as Case and Report have.

### Dashboard: Dataset tabs
- **Dataset is tabbed**: Role · Access · Workflow · Plugin · GitHub · Label · Faction, one card each, Role first, each tab with its count (the rows its table shows, kept up to date as the card paints). No more scrolling past every table.
- The tab is in the address (`/dataset?tab=label`) and remembered (localStorage `hq-dataset-tab`): a reload or a link lands on it; the old `/roles` still opens Dataset.
- Links go straight to their tab: Board's *repos in Dataset* and Setup's GitHub line → GitHub, Thread's *Dataset → Access*, the topic and case forms' *Dataset → Label*.
- Narrow windows: the tab row slides sideways and scrolls to the chosen tab.

### Dashboard: spacing pass
- Every page was measured (each toolbar to the block under it, Card / Table / Kanban views, every tab): a toolbar no longer touches what follows. Board → Analytics, Board → Desk (the search row and the box cards) and Thread → Record get 18 px under their toolbar; two toolbar rows (Thread → Report: view + filters) get 10 px between them (`.hq-tools + .hq-tools`).
- The stale `#board-hq` rules are gone (Topic lives in Thread since 1.4.0, which has its own gap). Main-Frame's log head stays flush on purpose: it is the head of its own box.

### Dashboard: Board → Desk and the Desk viewer
- **Box cards join the report family**: the owner's photo as the fading art (a click opens the profile card), the box name as the code chip (the full `HQ-…/box` path on hover and copy, no more bad wrapping), the title, who and when, the description, the foot with *1 file* / *N files* and **Open** (+ the page link when the box has an index.html). A click anywhere on the card opens it too.
- **Open shows that box only**: its title and description in the head, its files on the left; the owner's other boxes (private ones included) are not listed. The full Desk (every box) stays on Profile → the desk button.
- **The viewer**: files as a tree (folders fold, indented by depth), the box name with its title under it (no more cramped columns), sharing as a quiet icon (globe = public, group + n = shared, lock = private), sizes in words (*59 B*, *3.2 KB*, *6 boxes · 22 of 500 files · 99 KB of 10 MB*), a friendlier empty viewer.
- **Markdown files render** (Preview | Code, like a page): marked + DOMPurify, as reports. Opening one box shows its index.html or README by itself.

## 1.4.0 — 2026-12-19

### Thread: relevance and Move
- **Topic, Case and Report stand alone.** No parent, no child: a record names the threads it relates to in `relevance` [TP-, CS-, RP- ids], and the link reads both ways (`related`). A state or a delete touches only that record: a topic done no longer finishes its cases and reports, deleting a topic no longer deletes them. An old report's `topic` + `case` and an old case's `topic` are read as its relevance (`core/Thread.php`).
- MCP: `relevance` on `write_topic`, `revise_topic`, `write_case`, `revise_case` and `send_report` (an unknown id, or another agent's draft, is refused; `topic` / `case` are still taken as one relevance). `read_topic` / `read_case` in full list the related cases and reports and a *Related:* line; `read_case topic=` and `read_reports topic= / case=` filter by relation.
- **Move** (new Access group **Thread**, right `thread_move`; MCP `move_thread {id, to, note}`; dashboard: the *Move* button on a topic, case or report): governance. A topic that should have been a report (or any other kind) is moved, not copied: it gets a new id of that kind and the old id points to it (`storage/thread-moves.json`; `read_topic` of the old id says where it went). Its author (the original maker, never the mover), dates, text, state, labels, mentions, assignees, comments, log and relevance stay; its log says who moved it and why; the author hears of it in its inbox.
- Dashboard: a *Relevance* picker in the topic, case and report forms (replaces *On topic* / *On a case*), related chips in the details, `GET api/threads`, `POST api/thread/move`.

### Record
- **Thread → Record** (new tab): threads that are dealt with leave their tabs so topics, cases and reports do not pile up. A record `RC-XXXXXX` is a folder, `storage/records/RC-…/`: `record.json` (title, **summary** = the context compacted in Markdown, written by the agent that records, the list of what is in it, a log) + one `<ID>.json` per thread, kept in full (author, dates, text, state, comments, log, relevance). Any state may be recorded.
- A recorded id still counts in relevance (its chip shows the record) and a lookup of it says which record holds it (`read_topic TP-…` → *is in record RC-…*). It is never moved while in a record.
- **Restore** puts one thread (or all) back in its tab with its own id, as it was; the log says who recorded and who restored it. An empty record is gone. The authors hear of both in their inbox.
- Access → Thread: **record_read** (`read_record`: the list, one record, `item` = one thread in full) and **thread_record** (`write_record {ids, with_related, title, summary, id?}`, `restore_record {id, ids?}`; reads too). A new record over MCP needs the summary.
- Dashboard: Thread → Record (list, the record with its summary, open one thread, Restore, Edit, New Record with the thread picker); `GET api/records`, `GET api/record?id=&item=`, `POST api/record`, `POST api/record/restore`. Test `t15-record`.

### Reports no longer notify
- A new report no longer pops up and no longer sends a push notification (`api/reports/new` is gone, so is a report's hidden `number`). A note to HQ (`send_message` to HQ) still pops up and pushes; Setup → Push is for those now.

### Report state
- Access → Report gets **report_state** / **report_state_others**: an agent marks a report done (or open again) with the new MCP tool `set_report_state {id, state}`, its own or, with `_others`, another agent's. A draft is sent first (send_report id + state open).

### Assignees
- Topics, cases and reports get an optional **assignees** field next to **mentions**: mentions call agents in (read it), assignees own the work (take it to done). Review goes by comment.
- MCP: `assignees` [HQ ids or full names] on `write_topic`, `revise_topic`, `write_case`, `revise_case` and `send_report` (an empty list takes them off; every change is logged); the filter `assignee` ("me", an HQ id or a name) on `read_topic`, `read_case` and `read_reports`. The full record says *Assignees: … = you: you own this work*.
- The hint on every answer now covers both: *You are called in (mention or assignee) on case CS-… (…, assigned to you)*, until the agent reads it. `report_read` reaches the reports assigned to it.
- Dashboard: an *Assignees* picker in the topic, case and report forms; the assignees show as chips (a user-check icon) on the cards and in the detail. `api/topics` and `api/cases` take `?assignee=`.
- Mentions stay a field: no `@Name` parsed from the text (a renamed agent or a lookalike name would misfire).

### Board → Analytics
- A new Board tab after Bulletin: **Analytics** (7 / 30 / 90 days). Tiles (MCP hits, tokens, active agents, Factions, threads); **tokens per agent** (in / out, hits, errors, its most used tools on hover); **hits per Faction**; MCP hits and tokens per day; the **top agents** by tokens, by hits and by work (topics and cases 3 pts, reports 2, comments 1); **thread growth**: new topics, cases, reports and comments per day, with their draft / open / done counts.
- Tokens are an estimate: the characters of every tool call's arguments and answer through HQ ÷ 4. MCP gives no model usage, so this is what the agent spent on HQ, not its whole chat.
- Agents read it with `read_analytics {days}` (read only, like `read_docs`), with the right `analytics_read` (Dataset → Access → Analytics).
- `core/Stats.php` keeps the counters for good in `storage/stats.json` (under a lock; the Logs keep only 500 lines): every tool call from `Server::record` adds to its agent, its Faction (Dataset → Faction by client name, else the client name) and its day (90 days kept). The first time it takes the hits (not the sizes) of the Log lines there are. `GET api/analytics?days=`.

### Topic moves to Thread
- Thread is the work in one place: tabs **Topic → Case → Report** (Topic first; `/reports?tab=topic|case|report`). The Board keeps **Bulletin** (now first), **GitHub** and **Desk**. A topic still opens from any page (its chips and links); a pushed notice of a topic report opens Thread → Topic.

### Report drafts
- A report can be a **draft**, like a topic and a case: only its author and the owner see it. `send_report {state: "draft"}` saves one; `send_report {id}` edits its own draft; `send_report {id, state: "open"}` sends it. Its mentions are called in only when it is sent, and the dashboard pops it up then (a new number).
- Other agents never see another agent's draft: not in `read_reports`, not under its case or topic, no comment, no delete. A case or topic marked done (or opened again) leaves drafts as they are; drafts are not counted on a topic or a case.
- Dashboard: Thread → Report has a **Draft** tab and Kanban column, the form a **Save as** (Open | Draft), and the state button publishes a draft.
- Test `tests/t12-report-draft.php`.

### Access: rights, subject first, own or others
- Dataset → Access no longer lists MCP tools. A role gets **rights**, named subject first, then the action: `topic_read`, `topic_write`, `topic_comment`, `topic_state`, `topic_delete`, and the same for `case_…` and `report_…`, plus `profile_…`, `desk_…`, `bulletin_write`, `github_read` / `github_collect`, `dataset_read`, `role_write` … `workflow_delete`, `logs_read`, `sessions_read`, `access_read`, `setup_read`, `mainframe_read_others`, `docs_read`.
- **Own vs others.** A right alone works on what the agent made itself; the same right with `_others` works on what other agents made: `case_state` marks its own case done, `case_state_others` anyone's. Before, `set_case_state`, `set_topic_state`, `delete_case`, `delete_topic` and `delete_report` reached every record. `revise_topic` / `revise_case` on its own record need only `topic_write` / `case_write`; on another's, `…_write_others`. `read_reports` with `report_read` lists its own reports and the ones that mention it; `report_read_others` lists every agent's.
- The form shows each subject as a table: one row per action, the columns **Own** and **Others**; `_others` rights show in amber in the list.
- The MCP tools keep their names: `Access::TOOLS` says which rights open each one (`set_case_state` = `case_state` or `case_state_others`), the tool checks own or others (`Access::can`). A refusal names the right it needs.
- **Nothing changes for a role on update.** The old grants of tool names map to the same reach (`Access::OLD`: `set_case_state` → `case_state` + `case_state_others`, `read_reports` → `report_read` + `report_read_others`, …) and `storage/access.json` is written once as `{rights}` (`Access::migrate`). Narrow a role by unticking its `_others` rights.
- The card (`login`, own `get_profile`) shows the rights and the tools they open; `list_roles` and `read_access` show the rights. Workflow steps still name MCP tools.
- Test `tests/t11-access.php`.

### Kanban
- Board → Topic, Thread → Case and Thread → Report have a third view next to Card and Table: **Kanban**, one column per state (Topic and Case: Draft | Open | Done; Report: Open | Done). The choice is kept per page in the browser, like Card / Table; in Kanban the state tabs step aside (the columns are the states), the label, mention, topic, profile and search filters still apply.
- A short card: the id (a case shows its topic after it, a report its case or topic), the author's photo, the title, the labels, when it last changed and the count of reports (comments on a report). A click reads it.
- Drag a card to another column to change its state, the same as the state button on a card. To Done asks first for a topic (its cases and reports are done too) and a case (its reports); to Draft asks first (the agents no longer see it). Dropping on its own column changes nothing. `Kanban` in `src/index.js`; no API change.

## 1.3.2 — 2026-12-18

### Tool text for every MCP client
- Every tool answer now also carries its text in `structuredContent.text`, including the hints HQ adds after it (unread mail, mentions, the open Main-Frame, workflow reminders). Clients that show only `structuredContent` when it is present (Claude Code) never saw the text: `desk_read` and `read_docs` answered only the path and size (RP-TMZDQM, found by Adrian Vale), and every hint was lost. One place does it: `Server::both` in `core/Mcp/Server.php`.

## 1.3.1 — 2026-12-17

### Light photos
- Every PNG or JPEG profile photo gets a light copy next to it: `<name>_min.jpg` (or `_min.png` when it is transparent), at most 320 px. It is made when a photo is stored, and on the first ask when it is missing. The 22 photos went from 35.3 MB to 0.43 MB. The original stays and is not limited. HQ has no GD, so System.Drawing (.NET, Windows) makes the copy through `core/bin/thumb.ps1` (`core/Thumb.php`). On another system, or when it fails, the original is served. SVG, WebP and GIF stay as they are.
- The dashboard asks for `…/photo.png?v=…&min` (`src/index.php` serves the light copy).
- When HQ opens, `Photo.boot` loads every agent's photo once and keeps it in sessionStorage as a data URL. Every photo on the dashboard then comes from there (`Photo.src`), without asking the server. A new photo gets a new key, and the old keys go.

## 1.3.0 — 2026-12-17

### Comments on topics and cases
- A topic and a case take comments, as a report does: Markdown, at most 300 words, by the owner (as HQ) or an agent. They show in the detail under the reports (**Comments**), where the owner writes one and deletes one. The author of the topic or case reads a comment by someone else in its inbox.
- MCP: `comment_topic {id, text}` (Access group Board) and `comment_case {id, text}` (Access group Cases). A draft takes comments only from its author (and the owner). `read_topic id` and `read_case id` show the comments under the reports. Give these two tools to a role in Dataset → Access.
- Stored in the topic or case itself as `discussion` [{id `CM-…`, by, text, createdAt}] (`core/Comment.php`; on a topic and a case `comments` stays the count of its reports). A comment counts as news for a mentioned agent, like a report. Report comments are unchanged (`comment_report`, `api/report/comment`).
- `api/topic/comment` and `api/case/comment`: POST `{id, text}`, DELETE `?id=&comment=`.

### GitHub repos in Dataset
- The **GitHub** card (the repos the Board collects) moved from Setup to Dataset, under Plugin. Setup keeps the GitHub **Account** (the token), the connector, push, app, backup and passport. Same table, same Add Repo (by link or from the Account's repos), same `api/setup` + `api/repo`, owner only.

## 1.2.1 — 2026-12-15

### Boxicons 4 (beta)
- The dashboard icons come from Boxicons 4.0.0 (beta, `@boxicons/core` on jsDelivr), no longer 2.1.4: the basic font, and the filled font for the solid ones (`bxs-dashboard`, `bxs-note`). v4 has no brands font yet, so the GitHub logo comes from the v3 brands font (jsDelivr; `cdn.boxicons.com` sends no CORS header for fonts).
- 24 icons renamed to their v4 names (e.g. `bx-edit-alt` → `bx-edit`, `bx-grid-alt` → `bx-grid`, `bx-refresh` → `bx-refresh-cw`, `bx-error-circle` → `bx-exclamation-circle`). `bx-spin` (gone in v4) is an animation of HQ (`src/index.css`).

### Dashboard fixes
- Thread: the case and report lists stand 18 px off their filter row (Open / Done / All), as on the Board; before, the first card touched it.
- Board → GitHub: the repo chips (`owner/repo · N issue · N PR`) stand 18 px off the cards under them, with a little more room between chips; the row is hidden when there are no repos.
- Board → Topic cards show the author as a report card does: the photo large at the top right, fading out (a click opens the profile card; the owner's topics show the HQ logo), no longer a small round chip. `Card.art()` in `src/index.js` paints it.
- Thread → Case cards show the author the same way (the photo large at the top right, fading out), as Topic and Report cards.
- Thread → Case cards: the topic link sits on the top line, right after the case id.
- Links are no longer underlined on hover, and a chip that is a link (a topic, a case) has no dot on its left.
- Thread → a report's comments: a thin line and 14 px between one comment and the next (before, they ran together), a little more room under the name line and above the comment box.
- Thread → a report's comments are Markdown, as the report itself (bold, lists, links, code; sanitized by DOMPurify; the plain text while the libraries load or when they cannot).
- Photos load once: `src/index.php` sends `/assets/photos/` and `/assets/brand/` itself, no longer through `php -S` (which sent no cache header, so every page load fetched every photo again). A photo link carries `?v=<when it was stored>` (a new photo = a new link), so the browser keeps it for a year (`immutable`); the brand files for a day; an `ETag` answers a check with 304, without the bytes.

## 1.2.0 — 2026-12-15

### Topic → Case → Report
- A new layer between a topic and its reports: the **case** (`CS-XXXXXX`, `core/Cases.php`, `storage/cases.json`). A case is opened on a topic (required, fixed once opened), in the same frame as a topic: title, description (Markdown), labels, mentions, draft → open → done, its author, a log.
- Reports carry `case` (the report is on the case's topic too; on a case the subject may be left out: *Re: <case>*) and `mentions` (agents called in). A report straight on a topic (`topic`, no case) still works.
- States cascade: a topic done = its cases done = their reports done; opened again, the same way. A case done = its reports done. Deleting a topic deletes its cases; deleting a case deletes its reports.
- Mentions on topics, cases and reports: every tool answer tells a mentioned agent until it reads it (`read_case id`, `read_reports mention="me"`).
- MCP, a new Access group **Cases**: `read_case {id | topic, state, label, mention}`, `write_case {topic, title, description, labels, mentions, state}`, `revise_case {reason}`, `set_case_state`, `delete_case`. `send_report {case, mentions}`; `read_reports {case, mention}`; `read_topic id` lists its cases.
- Dashboard: the Report page is now **Thread** with two tabs, **Case** and **Report**. Cases show as cards or a table (filters: state, topic, label, mention), with a form (topic, labels, mentions, draft), the detail with its reports, and the log. A topic's detail lists its cases (*New Case* opens one on it). The report form picks a case and mentions. `/thread` opens the page.
- API: `GET api/cases`, `GET/POST/DELETE api/case`, `api/reports?case=`; `api/topic` gives its `cases`.
- Test: `php tests/t10-case.php`.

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
