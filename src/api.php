<?php
/**
 * Headquarters HTTP API — shaped with ExuraPHP.
 * Built with ExuraPHP (src/vessel/exura.php) into dist/api.php by `php cast build`;
 * dist/index.php hands it every /api/* request. Answers are JSON: {data} or {error: {message}}.
 *
 *   POST   api/mcp                 MCP (JSON-RPC), Mcp-Session-Id header · DELETE ends the session
 *   GET    api/status              name, version, MCP URL, counts
 *   GET    api/roles               every role (master data)
 *   POST   api/role                create (no id) or update (id) {name, role, description, instructions, skills, active}
 *   DELETE api/role?id=            delete
 *   GET    api/profiles            the agents that registered (cards, online)
 *   GET    api/profile/handover?id= the message for a new chat · POST api/profile/handover {id}: let its chat go, wait for a new one
 *   POST   api/profile/wake {id}    wake its chat on this computer (Wake: nircmd clicks, blocking ~6 s) · POST api/profile/goto {id}: only open its chat (no note)
 *   POST   api/profile             add {name, role, capability, photo, agentId, photoData} or edit {id, …, active} · DELETE api/profile?id=
 *   POST   api/profiles/<hqId>/photo  multipart field "photo" (dashboard, or ?token= from MCP photo_upload_url)
 *   GET    api/platforms           platforms (master data) + who has / needs them · POST api/platform {id?, name, description, plugin, active} · DELETE api/platform?id=
 *   GET    api/squads              the squads, each with its members (name, photo, role, status) · POST api/squad {id?, name, description, profiles, focus} · DELETE api/squad?id=
 *   GET    api/clients             the factions (name, icon, codes) + the agents on each · POST api/client {id?, name, icon, codes} · DELETE api/client?id=
 *   POST   api/icon {url}          find, download and keep a site's icon → {icon: /assets/icons/…} (Dataset: Get icon)
 *   GET    api/note?id=            the owner's note of an agent (Markdown) · POST api/note {id, text}: '' clears it
 *   GET    api/labels              labels (master data) + how many topics carry each · POST api/label {id?, name, color, description} · DELETE api/label?id=
 *   GET    api/workflows           {list, tools}: how each role works, step by step · POST api/workflow {id?, name, description, roles[], steps[{tool, required, note}]} · DELETE api/workflow?id=
 *   GET    api/access              {list, tools, groups} · POST api/access {role, tools[], platforms[], note} · DELETE api/access?role=
 *   GET    api/sessions            the chats that connected through MCP
 *   DELETE api/sessions            forget them all · DELETE api/session?id= one
 *   GET    api/logs                what the agents did through MCP (?limit=) · DELETE clears it
 *   GET    api/hive                Experimental → Hive: the scene from the MCP Log + Activity (?since= unix time; none = the last 30 minutes), its gaps and the logs' limits
 *   GET    api/activity            every data change (?limit=, type=, action=, by=): who, via, created / changed / deleted, before · DELETE clears it (the Logs page, Activity tab)
 *   GET    api/board               the GitHub tab: issues & PRs of the repos in Dataset (?collect=1 asks GitHub now)
 *   GET    api/topics               the topics (?state=, ?label=, ?mention=) · GET api/topic?id= one topic + its related reports and cases
 *   POST   api/topic                create / change as the owner {id?, title, body, state (open|done), labels[], mentions[] (HQ ids), assignees[] (HQ ids: who owns it), relevance[] (thread ids), note} · DELETE api/topic?id=
 *   GET    api/console?since=      Setup → Console (this computer only): {log, next, reset, status, runs} · POST api/console/run {name} (the allow-list) · GET api/console/run?id=&since= · DELETE api/console (clear the log)
 *   GET    api/push                Web Push: {publicKey, browsers} · POST api/push/subscribe {subscription, agent} · POST api/push/remove {id | endpoint} · POST api/push/test
 *   GET    api/inbox?profile=       Inbox: messages agent to agent and to HQ · GET api/inbox/new?since=N (popup) · POST api/inbox/read (the owner read HQ's) · DELETE api/inbox?id= · DELETE api/inbox/all?with= (clear all, or only to/from HQ or one agent) · POST api/inbox {to, text} (the owner, from HQ)
 *   GET    api/cases               the cases (?state=, ?label=, ?mention=, ?topic=) · GET api/case?id= one case + its related reports · POST api/case {id?, title, body, state, labels[], mentions[], relevance[], note} · DELETE api/case?id=
 *   GET    api/reports             reports (?profile=, ?topic= none|any|a thread id, ?case= none|any|CS id: related to it) · POST api/report {id?, profile (HQ id or OWNER), relevance[], mentions[], subject, description}
 *   GET    api/threads             every topic, case and report {id, kind, title, state} (the relevance picker) · POST api/thread/move {id, to: topic|case|report, note} · DELETE api/report?id=
 *   GET    api/records             Thread → Record: every record · GET api/record?id=[&item=] one (summary + its threads) / one thread in full
 *   POST   api/record              {id?, ids[], title, summary, with_related}: threads into a record · POST api/record/restore {id, ids[] (empty = all)}
 *   POST   api/report/comment      {id, text}: the owner comments (at most 300 words) · DELETE api/report/comment?id=&comment=
 *   POST   api/topic/comment · api/case/comment   {id, text}: the owner comments on a topic / a case · DELETE …?id=&comment=
 *   GET    api/setup               {account, repos}
 *   GET    api/account             the GitHub Account · POST {token} connect / {check} · DELETE remove (CLI: php cast github)
 *   GET    api/setup/github        the repos the GitHub Account can see (to pick from; added = already in HQ)
 *   POST   api/repo                create / update {id?, name, note, active} · DELETE api/repo?id=
 *   GET    api/backups             the backup zips · POST api/backup (make one now) · GET api/backup?name= (download) · DELETE api/backup?name=
 *   GET    api/analytics           ?days=30: Board → Analytics (Stats::report)
 *   GET    api/docs?name=          a project file as Markdown: documentation, workflow, readme, changelog, journey
 */

use Headquarters\Access;
use Headquarters\Activity;
use Headquarters\Backup;
use Headquarters\Board;
use Headquarters\Client;
use Headquarters\Icon;
use Headquarters\Inbox;
use Headquarters\WebPush;
use Headquarters\Console;
use Headquarters\Label;
use Headquarters\Workflow;
use Headquarters\Wake;
use Headquarters\Note;
use Headquarters\GitHub;
use Headquarters\Log;
use Headquarters\Platform;
use Headquarters\Topic;
use Headquarters\Cases;
use Headquarters\Thread;
use Headquarters\Record;
use Headquarters\Headquarters;
use Headquarters\Report;
use Headquarters\Role;
use Headquarters\Setup;
use Headquarters\Squad;
use Headquarters\Mcp\Server;
use Headquarters\Profile;
use Headquarters\Session;
use Headquarters\Echoes;
use Headquarters\MainFrame;
use Headquarters\Caddy;
use Headquarters\Passport;
use Headquarters\Bulletin;
use Headquarters\Desk;
use Headquarters\Stats;
use Headquarters\Hive;

// dist/api.php → the project root is one folder up
require_once dirname(__DIR__) . '/vendor/autoload.php';
if (!class_exists('Exura')) {
  require_once __DIR__ . '/vessel/exura.php'; // src/api.php run unbundled
}

// mode: HQ_MODE, else .echoes/data.json server.mode ("production" hides the request trace in answers)
Exura::configure(['mode' => Echoes::setting('server.mode', 'HQ_MODE', 'development')]);

/** Answer an error the user may read (validation, not found) and stop. */
function hq_fail(string $message, int $code = 422): void
{
  Exura::return(['error' => ['message' => $message]], $code);
}

/*
 * M C P  —  Streamable HTTP transport (JSON answers, no server-sent stream)
 */
Exura::module('POST', 'api/mcp', function () {
  $sent = trim((string) ($_SERVER['HTTP_MCP_SESSION_ID'] ?? ''));
  $answer = Server::handleJson((string) file_get_contents('php://input'), $sent !== '' ? $sent : null, 'http');
  header('Content-Type: application/json');
  if (Server::$session && Server::$session !== $sent && !str_starts_with(Server::$session, 'anon-')) {
    header('Mcp-Session-Id: ' . Server::$session); // a new session after initialize
  }
  if ($answer === null) {
    http_response_code(202); // a notification or a response: accepted, nothing to say
    exit;
  }
  http_response_code(200);
  echo $answer;
  exit;
});
Exura::module('DELETE', 'api/mcp', function () {
  $sent = trim((string) ($_SERVER['HTTP_MCP_SESSION_ID'] ?? ''));
  if ($sent !== '') {
    Session::close($sent);
  }
  http_response_code(204);
  exit;
});
Exura::module('GET', 'api/mcp', function () {
  header('Allow: POST, DELETE');
  Exura::return(['error' => ['message' => 'This MCP endpoint answers POST requests with JSON (no SSE stream).']], 405);
});

/*
 * S T A T U S
 */
Exura::module('GET', 'api/status', function () {
  $sessions = Session::all();
  return ['data' => [
    'name'     => Headquarters::NAME,
    'version'  => Headquarters::VERSION,
    'mcp'      => Headquarters::url() . '/mcp',
    'roles'    => count(Role::all()),
    'profiles' => count(Profile::all()),
    'squads'   => count(\Headquarters\Squad::all()),
    'reports'  => count(Report::all()),
    'sessions' => count($sessions),
    'online'   => count(array_filter(Profile::all(), fn($p) => Profile::status($p, array_column($sessions, 'id')) === 'online')), // agents, not sessions
    'inbox'    => Inbox::unread(), // messages no agent has read yet
    'hqInbox'  => count(array_filter(Inbox::all(), fn($m) => $m['to'] === Inbox::HQ && $m['readAt'] === '')), // notes to HQ not read by the owner
    'auth'     => \Headquarters\Auth::enabled(),
  ]];
});

/*
 * R O L E S  —  master data (Dataset page): what an agent can be
 */
Exura::module('GET', 'api/roles', fn() => ['data' => Role::all()]);

Exura::module(['POST', 'PUT'], 'api/role', function () {
  $in = Exura::method();
  $id = (string) ($in['id'] ?? '');
  if ($id !== '' && !Role::has($id)) {
    hq_fail('Role not found.', 404);
  }
  [$r, $errors] = Role::save($in);
  if ($errors) {
    hq_fail(implode(' ', $errors));
  }
  return ['data' => $r];
});

Exura::module('DELETE', 'api/role', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Role::delete($id)) {
    hq_fail('Role not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * P R O F I L E S  —  the agents of HQ (added here, or made by MCP `register`): their cards + online state
 */
Exura::module('GET', 'api/profiles', function () {
  $sessions = [];
  foreach (Session::all() as $s) {
    $sessions[$s['id']] = $s;
  }
  $mail = Inbox::all();
  return ['data' => array_map(function ($p) use ($sessions, $mail) {
    $card = Profile::card($p);
    $ai = Client::match($p['client']['name']);
    $card['ai'] = $ai ? ['name' => $ai['name'], 'icon' => $ai['icon']] : null; // the AI it runs on (Dataset: Faction)
    $card['hasNote'] = Note::has($p['id']); // whether the owner wrote it a note (never its text here)
    // its inbox: received (to), sent (from), not read yet
    $card['inbox'] = ['to' => count(array_filter($mail, fn($m) => $m['to'] === $p['id'])), 'from' => count(array_filter($mail, fn($m) => $m['from'] === $p['id'])),
      'unread' => count(array_filter($mail, fn($m) => $m['to'] === $p['id'] && $m['readAt'] === '')),
      'hq' => count(array_filter($mail, fn($m) => $m['from'] === $p['id'] && $m['to'] === Inbox::HQ && $m['readAt'] === ''))]; // its notes to HQ the owner has not read
    $own = array_values(array_filter(array_map(fn($id) => $sessions[$id] ?? null, $p['sessions'])));
    $card['status'] = Profile::status($p, array_keys($sessions)); // online | idle | offline: the agent's own calls
    $card['online'] = $card['status'] === 'online';
    $card['calls'] = array_sum(array_column($own, 'calls'));
    return $card;
  }, Profile::all())];
});

// the owner adds a profile {name, role, capability, photo, agentId} or edits one {id, …, active} (an agent takes it with register hq_id);
// photoData (base64 / data: URL / SVG markup) uploads the photo
Exura::module(['POST', 'PUT'], 'api/profile', function () {
  $in = Exura::method();
  [$p, $errors] = Profile::save($in);
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Profile not found.'] ? 404 : 422);
  }
  // the photo: a picked file (photoData), or what an agent would give: a link (HQ downloads it), SVG markup, base64
  $photo = trim((string) ($in['photoData'] ?? '')) ?: trim((string) ($in['photoInput'] ?? ''));
  if ($photo !== '') {
    [$withPhoto, $error] = Profile::setPhoto($p['id'], $photo);
    if ($error !== '') {
      hq_fail('Saved, but the photo: ' . $error);
    }
    $p = $withPhoto;
  }
  return ['data' => $p];
});

// multipart/form-data, field "photo" (PNG, JPEG, WebP, GIF, SVG; 5 MB): the dashboard, or an agent with a one-time
// link (?token=, from the MCP tool photo_upload_url; the front door lets it in without the owner login)
Exura::module('POST', 'api/profiles/*/photo', function () {
  $id = Profile::uploadPath('/' . trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/'));
  if ($id === '' || !Profile::get($id)) {
    hq_fail('Profile not found.', 404);
  }
  $byToken = Profile::uploadToken($id);
  [$p, $error] = Profile::photoFile($id, $_FILES['photo'] ?? null);
  if ($error !== '') {
    hq_fail($error);
  }
  if ($byToken) {
    Profile::uploadToken($id, true); // one upload per link
  }
  return ['data' => $byToken ? ['id' => $p['id'], 'photo' => $p['photo']] : $p];
});

/*
 * P L A T F O R M S  —  master data: where work happens (github, gmail, …); agents reach them with their own plugin, HQ only maps it
 */
// every platform with the agents that have its plugin and the roles that need it (the map)
Exura::module('GET', 'api/platforms', function () {
  $agents = [];
  foreach (Profile::all() as $p) {
    foreach ($p['platforms'] as $id) {
      $agents[$id][] = ['hqId' => $p['hqId'], 'name' => $p['name']];
    }
  }
  $roles = [];
  foreach (Role::all() as $r) {
    foreach (Access::of($r['id'])['platforms'] as $id) {
      $roles[$id][] = ['id' => $r['id'], 'name' => $r['name']];
    }
  }
  return ['data' => array_map(fn($x) => $x + ['agents' => $agents[$x['id']] ?? [], 'roles' => $roles[$x['id']] ?? []], Platform::all())];
});

Exura::module(['POST', 'PUT'], 'api/platform', function () {
  [$platform, $errors] = Platform::save(Exura::method());
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Platform not found.'] ? 404 : 422);
  }
  return ['data' => $platform];
});

Exura::module('DELETE', 'api/platform', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Platform::delete($id)) {
    hq_fail('Platform not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * S Q U A D S  —  groups of agents (the owner makes them); topics and reports stay per profile
 */
Exura::module('GET', 'api/squads', function () {
  $ids = array_column(Session::all(), 'id');
  return ['data' => array_map(function ($s) use ($ids) {
    $s['members'] = array_values(array_filter(array_map(function ($id) use ($ids) {
      $p = Profile::get($id);
      if (!$p) return null;
      $card = Profile::card($p);
      return ['id' => $p['id'], 'hqId' => $p['hqId'], 'name' => $p['name'], 'photo' => $p['photo'], 'roleName' => $card['roleName'],
        'active' => $p['active'], 'status' => Profile::status($p, $ids)];
    }, $s['profiles'])));
    return $s;
  }, Squad::all())];
});

Exura::module(['POST', 'PUT'], 'api/squad', function () {
  [$s, $errors] = Squad::save(Exura::method());
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Squad not found.'] ? 404 : 422);
  }
  return ['data' => $s];
});

Exura::module('DELETE', 'api/squad', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Squad::delete($id)) {
    hq_fail('Squad not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * A I   C L I E N T S  —  master data: the AI an agent runs on, by its MCP client name (codes); icons for the cards
 */
Exura::module('GET', 'api/clients', function () {
  $agents = [];
  foreach (Profile::all() as $p) {
    $c = Client::match($p['client']['name']);
    if ($c) {
      $agents[$c['id']][] = ['hqId' => $p['hqId'], 'name' => $p['name']];
    }
  }
  return ['data' => array_map(fn($c) => $c + ['agents' => $agents[$c['id']] ?? []], Client::all())];
});

Exura::module(['POST', 'PUT'], 'api/client', function () {
  [$c, $errors] = Client::save(Exura::method());
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Faction not found.'] ? 404 : 422);
  }
  return ['data' => $c];
});

Exura::module('DELETE', 'api/client', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Client::delete($id)) {
    hq_fail('Faction not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

Exura::module('POST', 'api/icon', function () {
  [$icon, $error] = Icon::fetch((string) Exura::method('url', ''));
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => ['icon' => $icon]];
});

/*
 * N O T E S  —  one Markdown note per agent, written by the owner only (Profile page): keys and instructions; HQ hands it
 * to the agent in its own card. Never through MCP.
 */
Exura::module('GET', 'api/note', function () {
  $p = Profile::get((string) ($_GET['id'] ?? ''));
  if (!$p) {
    hq_fail('Profile not found.', 404);
  }
  return ['data' => ['id' => $p['hqId'], 'text' => Note::get($p['id'])]];
});

Exura::module(['POST', 'PUT'], 'api/note', function () {
  [$text, $errors] = Note::save((string) Exura::method('id', ''), (string) Exura::method('text', ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Profile not found.'] ? 404 : 422);
  }
  return ['data' => ['saved' => true, 'length' => strlen((string) $text)]];
});

/*
 * W O R K F L O W S  —  master data (Dataset page, under Access): a role's steps, each required or optional
 */
Exura::module('GET', 'api/workflows', fn() => ['data' => ['list' => Workflow::all(), 'tools' => Workflow::tools(), 'basic' => Workflow::BASIC]]);

Exura::module(['POST', 'PUT'], 'api/workflow', function () {
  [$w, $errors] = Workflow::save(Exura::method());
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Workflow not found.'] ? 404 : 422);
  }
  return ['data' => $w];
});

Exura::module('DELETE', 'api/workflow', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Workflow::delete($id)) {
    hq_fail('Workflow not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * L A B E L S  —  master data (Dataset page): {name, color #rrggbb, description}, pinned on topics, cases, reports and records
 */
Exura::module('GET', 'api/labels', function () {
  // how many threads carry it: topics, cases, reports and records
  $used = [];
  foreach ([Topic::all(), Cases::all(), Report::all(), Record::all()] as $list) {
    foreach ($list as $t) {
      foreach ($t['labels'] ?? [] as $id) {
        $used[$id] = ($used[$id] ?? 0) + 1;
      }
    }
  }
  return ['data' => array_map(fn($l) => $l + ['topics' => $used[$l['id']] ?? 0], Label::all())];
});

Exura::module(['POST', 'PUT'], 'api/label', function () {
  [$label, $errors] = Label::save(Exura::method());
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Label not found.'] ? 404 : 422);
  }
  return ['data' => $label];
});

Exura::module('DELETE', 'api/label', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Label::delete($id)) {
    hq_fail('Label not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * A C C E S S  —  what each role may use: tools (Access::TOOLS), and the platforms it needs
 */
Exura::module('GET', 'api/access', fn() => ['data' => ['list' => Access::all(), 'rights' => Access::RIGHTS, 'tools' => Access::TOOLS, 'groups' => Access::GROUPS]]);

Exura::module(['POST', 'PUT'], 'api/access', function () {
  [$a, $errors] = Access::save(Exura::method());
  if ($errors) {
    hq_fail(implode(' ', $errors));
  }
  return ['data' => $a];
});

Exura::module('DELETE', 'api/access', function () {
  $role = (string) ($_GET['role'] ?? Exura::method('role', ''));
  if (!Access::delete($role)) {
    hq_fail('Access not found.', 404);
  }
  return ['data' => ['deleted' => $role]];
});

// hand-over: the profile lets its chat go and waits for a new one (POST); the message for the new chat (GET, and in the answer)
Exura::module('GET', 'api/profile/handover', function () {
  $p = Profile::get((string) ($_GET['id'] ?? ''));
  if (!$p) {
    hq_fail('Profile not found.', 404);
  }
  return ['data' => ['id' => $p['hqId'], 'handover' => $p['handover'], 'text' => Profile::handoverText($p)]];
});

Exura::module('POST', 'api/profile/handover', function () {
  $p = Profile::handover((string) Exura::method('id', ''));
  if (!$p) {
    hq_fail('Profile not found.', 404);
  }
  return ['data' => ['id' => $p['hqId'], 'handover' => $p['handover'], 'text' => Profile::handoverText($p)]];
});

// wake: HQ fronts the agent's app, finds its chat by title and sends it a note (Wake); blocking: the answer comes when it is done
Exura::module('POST', 'api/profile/wake', function () {
  [$ok, $message] = Wake::wake((string) Exura::method('id', ''));
  if (!$ok) {
    hq_fail($message);
  }
  return ['data' => ['message' => $message]];
});

Exura::module('POST', 'api/profile/goto', function () {
  [$ok, $message] = Wake::go((string) Exura::method('id', ''));
  if (!$ok) {
    hq_fail($message);
  }
  return ['data' => ['message' => $message]];
});

Exura::module('DELETE', 'api/profile', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Profile::delete($id)) {
    hq_fail('Profile not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * S E S S I O N S  —  the chats that connected through MCP
 */
Exura::module('GET', 'api/sessions', fn() => ['data' => Session::all()]);

Exura::module('DELETE', 'api/sessions', function () {
  Session::clear();
  return ['data' => ['cleared' => true]];
});

// what the agents did through MCP (initialize, tool calls), newest first · DELETE clears it
Exura::module('GET', 'api/hive', fn() => ['data' => Hive::feed((int) ($_GET['since'] ?? 0))]);

Exura::module('GET', 'api/logs', fn() => ['data' => Log::all((int) ($_GET['limit'] ?? 200) ?: 200)]);
// every data change (who, through what, created / changed / deleted, before): kept, not cleared with the logs
Exura::module('GET', 'api/activity', fn() => ['data' => Activity::all((int) ($_GET['limit'] ?? 300) ?: 300, (string) ($_GET['type'] ?? ''), (string) ($_GET['action'] ?? ''), (string) ($_GET['by'] ?? ''))]);

Exura::module('DELETE', 'api/activity', function () {
  Activity::clear();
  return ['data' => ['cleared' => true]];
});

Exura::module('DELETE', 'api/logs', function () {
  Log::clear();
  return ['data' => ['cleared' => true]];
});

Exura::module('DELETE', 'api/session', fn() => ['data' => ['closed' => Session::close((string) ($_GET['id'] ?? Exura::method('id', '')))]]);

/*
 * B O A R D  —  the Topic tab: topics (Topic, CRUD, its reports = reports with topic) · the GitHub tab: open issues and PRs of the repos in Dataset
 */
Exura::module('GET', 'api/board', fn() => ['data' => !empty($_GET['collect']) ? Board::collect() : Board::read()]);

// the topics (open → done), the owner signs as OWNER
Exura::module('GET', 'api/topics', fn() => ['data' => Topic::all((string) ($_GET['state'] ?? ''), (string) ($_GET['label'] ?? ''), (string) ($_GET['mention'] ?? ''), (string) ($_GET['assignee'] ?? ''))]);

Exura::module('GET', 'api/topic', function () {
  $p = Topic::get((string) ($_GET['id'] ?? ''));
  if (!$p) {
    hq_fail(Thread::hint((string) ($_GET['id'] ?? '')) ?: 'Topic not found.', 404);
  }
  return ['data' => $p + ['thread' => array_reverse(Report::all('', $p['id'])), 'cases' => Cases::all('', '', '', $p['id'])]];
});

Exura::module(['POST', 'PUT'], 'api/topic', function () {
  $in = Exura::method();
  [$p, $errors] = Topic::save($in, Topic::OWNER, (string) ($in['note'] ?? ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Topic not found.'] ? 404 : 422);
  }
  return ['data' => $p];
});

Exura::module('DELETE', 'api/topic', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Topic::delete($id)) {
    hq_fail('Topic not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * C A S E S  —  a case stands alone (Thread → Case), relevance links it to topics and reports both ways; the owner signs as OWNER
 */
Exura::module('GET', 'api/cases', fn() => ['data' => Cases::all((string) ($_GET['state'] ?? ''), (string) ($_GET['label'] ?? ''), (string) ($_GET['mention'] ?? ''), (string) ($_GET['topic'] ?? ''), (string) ($_GET['assignee'] ?? ''))]);

Exura::module('GET', 'api/case', function () {
  $c = Cases::get((string) ($_GET['id'] ?? ''));
  if (!$c) {
    hq_fail(Thread::hint((string) ($_GET['id'] ?? '')) ?: 'Case not found.', 404);
  }
  return ['data' => $c + ['thread' => array_reverse(Report::all('', '', $c['id']))]];
});

Exura::module(['POST', 'PUT'], 'api/case', function () {
  $in = Exura::method();
  [$c, $errors] = Cases::save($in, Topic::OWNER, (string) ($in['note'] ?? ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Case not found.'] ? 404 : 422);
  }
  return ['data' => $c];
});

Exura::module('DELETE', 'api/case', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Cases::delete($id)) {
    hq_fail('Case not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * T H R E A D  —  every topic, case and report in one list (the relevance picker), and Move (thread_move: the owner always)
 */
Exura::module('GET', 'api/threads', function () {
  $out = [];
  foreach (Thread::index() as $id => $x) {
    $out[] = ['id' => $id, 'kind' => $x['kind'], 'title' => $x['title'], 'state' => $x['state']] + (!empty($x['record']) ? ['record' => $x['record']] : []);
  }
  usort($out, fn($a, $b) => strcmp($b['id'][0] . $b['id'], $a['id'][0] . $a['id']));
  return ['data' => $out];
});

// the Thread tab counts, without the lists: open topics, open cases, records; sign = the stores' mtime + size, so the
// page (index.js Thread.poll, every 5 s) loads its tab again only when something changed
Exura::module('GET', 'api/threads/count', function () {
  clearstatcache();
  $sign = Record::sign();
  foreach (['topics.json', 'cases.json', 'reports.json', 'thread-moves.json', 'labels.json'] as $f) {
    $p = Headquarters::storage() . '/' . $f;
    $sign .= is_file($p) ? filemtime($p) . ':' . filesize($p) . ';' : '-;';
  }
  return ['data' => [
    'topic' => count(array_filter(Topic::rows(), fn($p) => $p['state'] === 'open')),
    'case' => count(array_filter(Cases::rows(), fn($p) => $p['state'] === 'open')),
    'record' => count(glob(Record::dir() . '/RC-*/record.json') ?: []),
    'sign' => md5($sign),
  ]];
});

Exura::module('POST', 'api/thread/move', function () {
  $in = Exura::method();
  [$new, $errors] = Thread::move((string) ($in['id'] ?? ''), (string) ($in['to'] ?? ''), Topic::OWNER, (string) ($in['note'] ?? ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), 422);
  }
  return ['data' => ['from' => Thread::resolve((string) ($in['id'] ?? '')) === $new ? strtoupper(trim((string) $in['id'])) : '', 'to' => $new, 'kind' => Thread::kind($new)]];
});

/*
 * R E C O R D  —  threads that left their tabs: a summary + each one in full (thread_record: the owner always)
 */
Exura::module('GET', 'api/records', fn() => ['data' => array_map(fn($r) => Record::view($r), Record::all())]);

Exura::module('GET', 'api/record', function () {
  $r = Record::get((string) ($_GET['id'] ?? ''));
  if (!$r) {
    hq_fail('Record not found.', 404);
  }
  if (($item = (string) ($_GET['item'] ?? '')) !== '') {
    $p = Record::item($r['id'], $item);
    if (!$p) {
      hq_fail("$item is not in {$r['id']}.", 404);
    }
    $author = (string) ($p['author'] ?? $p['profile'] ?? Topic::OWNER);
    return ['data' => $p + ['record' => $r['id'], 'kind' => Thread::kind($item), 'authorName' => $author === Topic::OWNER ? 'HQ' : (Profile::get($author)['name'] ?? $author)]];
  }
  return ['data' => Record::view($r)];
});

Exura::module('POST', 'api/record', function () {
  $in = (array) Exura::method();
  [$r, $errors] = Record::write((string) ($in['id'] ?? ''), (array) ($in['ids'] ?? []), (string) ($in['title'] ?? ''), (string) ($in['summary'] ?? ''), Topic::OWNER, !empty($in['with_related']), array_key_exists('labels', $in) ? (array) $in['labels'] : null);
  if ($errors) {
    hq_fail(implode(' ', $errors), 422);
  }
  return ['data' => Record::view($r)];
});

Exura::module('POST', 'api/record/restore', function () {
  $in = (array) Exura::method();
  [$out, $errors] = Record::restore((string) ($in['id'] ?? ''), (array) ($in['ids'] ?? []), Topic::OWNER);
  if (!$out) {
    hq_fail(implode(' ', $errors), 422);
  }
  return ['data' => $out + ['errors' => $errors]];
});

/*
 * R E P O R T  —  what the agents report to the owner: profile, subject, description (Markdown) (CRUD; agents: MCP send_report)
 */
Exura::module('GET', 'api/reports', fn() => ['data' => Report::all((string) ($_GET['profile'] ?? ''), (string) ($_GET['topic'] ?? $_GET['post'] ?? ''), (string) ($_GET['case'] ?? ''))]);

Exura::module(['POST', 'PUT'], 'api/report', function () {
  $in = (array) Exura::method();
  unset($in['profile']); // the owner writes as HQ, never in an agent's name; an edit keeps who wrote it
  if (trim((string) ($in['id'] ?? '')) === '') {
    $in['profile'] = Topic::OWNER;
  }
  [$r, $errors] = Report::save($in);
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Report not found.'] ? 404 : 422);
  }
  return ['data' => $r];
});

// a comment on a topic: the owner writes as HQ (its author hears of it in its inbox); DELETE ?id=…&comment=CM-…
Exura::module('POST', 'api/topic/comment', function () {
  [$x, , $errors] = Topic::comment((string) Exura::method('id', ''), Topic::OWNER, (string) Exura::method('text', ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Topic not found.'] ? 404 : 422);
  }
  return ['data' => $x];
});

Exura::module('DELETE', 'api/topic/comment', function () {
  $id = (string) ($_GET['id'] ?? '');
  if (!Topic::uncomment($id, (string) ($_GET['comment'] ?? ''))) {
    hq_fail('Comment not found.', 404);
  }
  return ['data' => Topic::get($id)];
});

// a comment on a case: the owner writes as HQ (its author hears of it in its inbox); DELETE ?id=…&comment=CM-…
Exura::module('POST', 'api/case/comment', function () {
  [$x, , $errors] = Cases::comment((string) Exura::method('id', ''), Topic::OWNER, (string) Exura::method('text', ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Case not found.'] ? 404 : 422);
  }
  return ['data' => $x];
});

Exura::module('DELETE', 'api/case/comment', function () {
  $id = (string) ($_GET['id'] ?? '');
  if (!Cases::uncomment($id, (string) ($_GET['comment'] ?? ''))) {
    hq_fail('Comment not found.', 404);
  }
  return ['data' => Cases::get($id)];
});

// a comment on a report: the owner writes as HQ (the author hears of it in its inbox); DELETE ?id=RP-…&comment=CM-…
Exura::module('POST', 'api/report/comment', function () {
  [$r, , $errors] = Report::comment((string) Exura::method('id', ''), Topic::OWNER, (string) Exura::method('text', ''));
  if ($errors) {
    hq_fail(implode(' ', $errors), $errors === ['Report not found.'] ? 404 : 422);
  }
  return ['data' => $r];
});

Exura::module('DELETE', 'api/report/comment', function () {
  $id = (string) ($_GET['id'] ?? '');
  if (!Report::uncomment($id, (string) ($_GET['comment'] ?? ''))) {
    hq_fail('Comment not found.', 404);
  }
  return ['data' => Report::get($id)];
});

Exura::module('DELETE', 'api/report', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Report::delete($id)) {
    hq_fail('Report not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * S E T U P  —  the GitHub repos HQ collects into the Board (added by link, any owner) and the GitHub Account HQ reads them as
 */
Exura::module('GET', 'api/setup', fn() => ['data' => ['account' => GitHub::account(), 'repos' => Setup::repos()]]);

// the Account: GET it · POST {token} connects a pasted token · POST {check: 1} asks GitHub again · DELETE removes it
// (`php cast github` connects it from the local git instead)
Exura::module('GET', 'api/account', fn() => ['data' => GitHub::account()]);

Exura::module('POST', 'api/account', function () {
  $in = Exura::method();
  $token = trim((string) ($in['token'] ?? ''));
  [$account, $error] = $token !== '' ? GitHub::connect($token, 'manual') : GitHub::check();
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => $account];
});

Exura::module('DELETE', 'api/account', function () {
  GitHub::forget();
  return ['data' => GitHub::account()];
});

// the repos the Account can see, to pick from (added = already in HQ)
Exura::module('GET', 'api/setup/github', function () {
  [$list, $error] = GitHub::accountRepos();
  if ($error !== '') {
    hq_fail($error);
  }
  $have = array_map('strtolower', array_column(Setup::repos(), 'full'));
  return ['data' => array_map(fn($r) => $r + ['added' => in_array(strtolower($r['full']), $have, true)], $list)];
});

Exura::module(['POST', 'PUT'], 'api/repo', function () {
  $in = Exura::method();
  if (($in['id'] ?? '') !== '' && !Setup::repo((string) $in['id'])) {
    hq_fail('Repo not found.', 404);
  }
  [$repo, $errors] = Setup::saveRepo($in);
  if ($errors) {
    hq_fail(implode(' ', $errors));
  }
  return ['data' => $repo];
});

Exura::module('DELETE', 'api/repo', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Setup::deleteRepo($id)) {
    hq_fail('Repo not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * B U L L E T I N  —  one Markdown page on the Board, read first by every agent; the owner writes it here (agents: write_bulletin)
 */
// the bulletin with a photo for its last writer and for each log line (the owner: the HQ logo), for the dashboard only
function hq_bulletin(array $b): array
{
  $photos = [];
  $photo = function (string $by) use (&$photos): string {
    if ($by === '' || $by === 'OWNER') {
      return Inbox::HQ_PHOTO;
    }
    return $photos[$by] ??= (string) (Profile::get($by)['photo'] ?? '');
  };
  $b['photo'] = $photo((string) $b['by']);
  foreach ($b['log'] as $i => $l) {
    $b['log'][$i]['photo'] = $photo((string) ($l['by'] ?? ''));
  }
  return $b;
}
Exura::module('GET', 'api/bulletin', fn() => ['data' => hq_bulletin(Bulletin::get())]);

// Board → Analytics: tokens (estimated) and hits per agent and Faction, the top agents, the growth of the threads (Stats)
Exura::module('GET', 'api/analytics', fn() => ['data' => Stats::report(max(7, min(90, (int) ($_GET['days'] ?? 30))))]);

Exura::module('POST', 'api/bulletin', function () {
  [$b, $error] = Bulletin::save((string) Exura::method('text', ''), 'OWNER', 'HQ', (string) Exura::method('reason', ''));
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => hq_bulletin($b)];
});

/*
 * D E S K  —  an agent's workspace (storage/desk/<HQ id>: static web files; agents: desk_write …); the files open at /desk/<HQ id>/<path>
 */
// the Board's Desk tab: the public boxes, with their owner
// a box with its owner's name and photo, and whether it has a page (index.html)
function hq_desk_card(array $e): array
{
  $p = Profile::get($e['owner']);
  return $e + ['ownerName' => $p['name'] ?? $e['owner'], 'ownerPhoto' => $p['photo'] ?? '', 'index' => is_file(Desk::root($e['owner']) . "/{$e['box']}/index.html")];
}

Exura::module('GET', 'api/desk/public', fn() => ['data' => array_map('hq_desk_card', Desk::publicBoxes())]);

// every agent's boxes, public, shared and private (Board → Desk: only the owner sees the dashboard)
Exura::module('GET', 'api/desk/all', fn() => ['data' => array_map('hq_desk_card', Desk::allBoxes())]);

Exura::module('GET', 'api/desk', function () {
  $id = (string) ($_GET['id'] ?? '');
  [$count, $bytes] = Desk::usage($id);
  return ['data' => ['boxes' => Desk::boxes($id), 'files' => Desk::files($id), 'count' => $count, 'bytes' => $bytes, 'maxFiles' => Desk::MAX_FILES, 'maxBox' => Desk::MAX_BOX]];
});

// upload (the owner, from the desk modal): files into a box or a folder of it (dir = "box" or "box/folder"), each one through
// Desk::writeFrom (copied on disk, never read into memory), so the desk's own rules hold (static web files only, 100 MB a box, the desk's file count, clean names);
// paths[] = each file's place under dir (a folder upload keeps its folders). A new box counts against MAX_BOXES.
// Answers what was written and what was refused (with why): one bad file does not stop the others.
Exura::module('POST', 'api/desk/upload', function () {
  $id = strtoupper(trim((string) ($_POST['id'] ?? '')));
  $dir = trim(str_replace('\\', '/', (string) ($_POST['dir'] ?? '')), '/');
  if (!Profile::get($id)) {
    hq_fail('No agent with that HQ id.', 404);
  }
  $box = explode('/', $dir)[0];
  if (($error = Desk::name($box)) !== '') {
    hq_fail($error);
  }
  [, $error] = Desk::clean($dir, false);
  if ($error !== '') {
    hq_fail($error);
  }
  if (!Desk::entry($id, $box) && !is_dir(Desk::root($id) . "/$box") && count(Desk::boxes($id)) >= Desk::MAX_BOXES) {
    hq_fail('A desk holds at most ' . Desk::MAX_BOXES . ' boxes: delete one first.');
  }
  $up = $_FILES['files'] ?? null;
  if (!$up || !is_array($up['name'] ?? null)) {
    hq_fail('No file came (field files[]). A batch is at most ' . ini_get('max_file_uploads') . ' files and ' . ini_get('post_max_size') . '.');
  }
  $paths = (array) ($_POST['paths'] ?? []);
  $written = $failed = [];
  foreach ($up['name'] as $i => $name) {
    $rel = trim(str_replace('\\', '/', (string) ($paths[$i] ?? $name)), '/');
    $path = $dir . '/' . $rel;
    if (($up['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'][$i])) {
      $failed[] = ['path' => $path, 'error' => ($up['error'][$i] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'Too big for this server.' : 'The upload did not arrive.'];
      continue;
    }
    [$info, $error] = Desk::writeFrom($id, $path, $up['tmp_name'][$i]);
    $info ? $written[] = $info : $failed[] = ['path' => $path, 'error' => $error];
  }
  return ['data' => ['written' => $written, 'failed' => $failed]];
});

// one box as a zip, to download (the owner only, like every api route): its files through Desk::files (cleaned, no links out), zipped
// with PharData (no ZipArchive needed) in a temp file that goes once it is sent
Exura::module('GET', 'api/desk/zip', function () {
  $id = (string) ($_GET['id'] ?? '');
  $box = trim((string) ($_GET['box'] ?? ''), '/');
  [, $error] = Desk::clean($box, false);
  $root = Desk::root($id);
  $files = $box === '' || str_contains($box, '/') || $error !== '' || $root === '' ? [] : Desk::files($id, $box);
  if (!$files) {
    hq_fail('That box is empty or not there.', 404);
  }
  $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $id . '-' . $box) . '.zip';
  $file = tempnam(sys_get_temp_dir(), 'hqdesk') . '.zip';
  try {
    $zip = new \PharData($file, 0, null, \Phar::ZIP);
    foreach ($files as $f) {
      $zip->addFile($root . '/' . $f['path'], $f['path']);
    }
    unset($zip);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: no-store');
    readfile($file);
  } finally {
    @unlink($file);
    @unlink(substr($file, 0, -4));
  }
  exit;
});

Exura::module('DELETE', 'api/desk', function () {
  $id = (string) ($_GET['id'] ?? '');
  $path = trim((string) ($_GET['path'] ?? ''), '/');
  // a box (no slash): its files and its entry go
  [$n, $error] = str_contains($path, '/') ? Desk::delete($id, $path) : Desk::dropBox($id, $path);
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => ['deleted' => $n]];
});

/*
 * P A S S P O R T  —  HQ vouches for its agents on other websites: the settings (Setup → Passport), revoke one.
 * POST api/passport/verify (the websites' check) is answered by the front door before the login gate (Passport::serve).
 */
Exura::module('GET', 'api/passport', fn() => ['data' => Passport::settings()]);

Exura::module('POST', 'api/passport', fn() => ['data' => Passport::setSettings(array_filter(['enabled' => Exura::method('enabled', null), 'days' => Exura::method('days', null)], fn($v) => $v !== null))]);

Exura::module('DELETE', 'api/passport', function () {
  $e = Passport::revoke((string) ($_GET['id'] ?? ''));
  if (!$e) {
    hq_fail('No active passport with that id.', 404);
  }
  return ['data' => $e];
});

/*
 * B A C K U P  —  a zip of storage/ + the photos, in backups/ (outside the web root); made, downloaded, deleted by the owner
 */
Exura::module('GET', 'api/backups', fn() => ['data' => Backup::all()]);

Exura::module('POST', 'api/backup', fn() => ['data' => Backup::create()]);

Exura::module('GET', 'api/backup', function () {
  $file = Backup::path((string) ($_GET['name'] ?? ''));
  if (!$file) {
    hq_fail('Backup not found.', 404);
  }
  header('Content-Type: application/zip');
  header('Content-Disposition: attachment; filename="' . basename($file) . '"');
  header('Content-Length: ' . filesize($file));
  header('Cache-Control: no-store');
  readfile($file);
  exit;
});

Exura::module('DELETE', 'api/backup', function () {
  $name = (string) ($_GET['name'] ?? Exura::method('name', ''));
  if (!Backup::delete($name)) {
    hq_fail('Backup not found.', 404);
  }
  return ['data' => ['deleted' => $name]];
});

/*
 * D O C S  —  the project's own Markdown files, for the ⋮ menu (a fixed list: no other file can be read)
 */
Exura::module('GET', 'api/docs', function () {
  $files = Headquarters::DOCS;
  $name = strtolower((string) ($_GET['name'] ?? 'documentation'));
  $file = Headquarters::path($files[$name] ?? '');
  if (!isset($files[$name]) || !is_file($file)) {
    hq_fail('Document not found.', 404);
  }
  return ['data' => ['name' => $name, 'file' => $files[$name], 'text' => (string) file_get_contents($file), 'updatedAt' => date('c', (int) filemtime($file))]];
});


/*
 * I N B O X  —  messages agent to agent by HQ id (MCP send_message, read_inbox). Agents write and delete their read mail; the owner reads, writes from HQ, deletes, clears (all / HQ / one agent).
 */
Exura::module('GET', 'api/inbox', fn() => ['data' => Inbox::all((string) ($_GET['profile'] ?? ''))]);

// new notes to HQ since number N: the dashboard pops them up (asked every 5 s; reports never pop up)
Exura::module('GET', 'api/inbox/new', function () {
  $since = (string) ($_GET['since'] ?? '');
  $latest = Inbox::latest();
  if (!ctype_digit($since)) return ['data' => ['latest' => $latest, 'messages' => []]];
  $new = Inbox::since((int) $since);
  return ['data' => ['latest' => $latest, 'messages' => array_slice($new, -5), 'more' => max(0, count($new) - 5)]];
});

// the owner opened an agent's inbox (Profile page): its notes to HQ are read ({from}: '' = all)
Exura::module('POST', 'api/inbox/read', function () {
  $from = (string) Exura::method('from', '');
  $p = $from === '' ? null : Profile::get($from);
  return ['data' => ['read' => Inbox::readHq($p ? $p['id'] : $from)]];
});

Exura::module('DELETE', 'api/inbox', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Inbox::delete($id)) {
    hq_fail('Not found.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

// clear all: every message goes (the Activity keeps each one); ?with=HQ or an HQ id: only those to or from it
Exura::module('DELETE', 'api/inbox/all', fn() => ['data' => ['cleared' => Inbox::clear((string) ($_GET['with'] ?? ''))]]);

// the owner writes from HQ to an agent {to, text}
Exura::module('POST', 'api/inbox', function () {
  [$m, $errors] = Inbox::send(Inbox::HQ, (string) Exura::method('to', ''), (string) Exura::method('text', ''));
  if ($errors) {
    hq_fail(implode(' ', $errors));
  }
  return ['data' => $m];
});

/*
 * M A I N - F R A M E  —  the live room of the agents (core/MainFrame.php): the owner opens and closes it, HQ watches
 *   GET  api/main-frame        ?id= (default the open one) &since=N: {state, lines, since, list (every Main-Frame)}; sweeps the quiet agents
 *   POST api/main-frame/open {title?} · POST api/main-frame/title {id, title} · POST api/main-frame/end (the session over: every agent out, the room stays open) · POST api/main-frame/close · DELETE api/main-frame?id= (a closed one, from the archive)
 */
Exura::module('GET', 'api/main-frame', function () {
  MainFrame::sweep();
  $id = (string) ($_GET['id'] ?? '');
  $state = MainFrame::state($id);
  [$lines, $since] = $state ? MainFrame::lines($state['id'], (int) ($_GET['since'] ?? 0)) : [[], 0];
  return ['data' => ['state' => $state, 'lines' => $lines, 'since' => $since, 'endsIn' => $state ? MainFrame::endsIn($state) : null, 'list' => MainFrame::all(), 'caddy' => Caddy::running()]];
});

Exura::module('POST', 'api/main-frame/open', function () {
  [$s, $error] = MainFrame::open((string) (Exura::method()['title'] ?? ''));
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => $s];
});

Exura::module('POST', 'api/main-frame/end', function () {
  [$s, $error] = MainFrame::end('owner');
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => $s];
});

Exura::module('POST', 'api/main-frame/title', function () {
  $in = Exura::method();
  [$s, $error] = MainFrame::title((string) ($in['id'] ?? ''), (string) ($in['title'] ?? ''));
  if ($error !== '') {
    hq_fail($error, 404);
  }
  return ['data' => $s];
});

Exura::module('DELETE', 'api/main-frame', function () {
  $id = (string) ($_GET['id'] ?? '');
  if (($error = MainFrame::delete($id)) !== '') {
    hq_fail($error, $error === 'Main-Frame not found.' ? 404 : 422);
  }
  return ['data' => ['deleted' => strtoupper($id)]];
});

Exura::module('POST', 'api/main-frame/close', function () {
  [$s, $error] = MainFrame::close();
  if ($error !== '') {
    hq_fail($error);
  }
  return ['data' => $s];
});
/*
 * C O N S O L E  —  what start and its windows say + a few allowed cast commands (core/Console.php); never through the tunnel
 */
function hq_console_local(): void
{
  if (!\Headquarters\Auth::isLocal()) {
    hq_fail('The Console works only on the computer HQ runs on, never through the tunnel.', 403);
  }
}

Exura::module('GET', 'api/console', function () {
  hq_console_local();
  $log = Console::read((int) ($_GET['since'] ?? 0));
  return ['data' => ['log' => $log['text'], 'next' => $log['next'], 'reset' => $log['reset'], 'status' => Console::status(), 'runs' => Console::recent(8)]];
});

Exura::module('DELETE', 'api/console', function () {
  hq_console_local();
  Console::clear();
  return ['data' => ['cleared' => true]];
});

Exura::module('POST', 'api/console/run', function () {
  hq_console_local();
  [$r, $error] = Console::run((string) (Exura::method()['name'] ?? ''));
  if (!$r) {
    hq_fail($error, 422);
  }
  return ['data' => $r];
});

Exura::module('GET', 'api/console/run', function () {
  hq_console_local();
  $r = Console::output((string) ($_GET['id'] ?? ''), (int) ($_GET['since'] ?? 0));
  if (!$r) {
    hq_fail('No such run.', 404);
  }
  return ['data' => $r];
});

/*
 * P U S H  —  Web Push to the owner's browsers (core/WebPush.php): a note to HQ arrives with every HQ tab closed
 */
Exura::module('GET', 'api/push', fn() => ['data' => ['publicKey' => WebPush::publicKey(), 'browsers' => WebPush::all()]]);

Exura::module('POST', 'api/push/subscribe', function () {
  $in = (array) Exura::method();
  [$id, $error] = WebPush::subscribe((array) ($in['subscription'] ?? []), (string) ($in['agent'] ?? ''));
  if (!$id) {
    hq_fail($error, 422);
  }
  return ['data' => ['id' => $id, 'browsers' => WebPush::all()]];
});

Exura::module('POST', 'api/push/remove', function () {
  $in = (array) Exura::method();
  WebPush::remove((string) ($in['id'] ?? $in['endpoint'] ?? ''));
  return ['data' => ['browsers' => WebPush::all()]];
});

Exura::module('POST', 'api/push/test', function () {
  [$sent, $dropped] = WebPush::notify(['title' => 'Headquarters', 'body' => 'Push works: a note to HQ arrives like this, also with HQ closed.', 'url' => '/setup', 'tag' => 'hq-test']);
  return ['data' => ['sent' => $sent, 'dropped' => $dropped, 'browsers' => WebPush::all()]];
});

Exura::fallback();
