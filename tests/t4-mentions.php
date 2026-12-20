<?php
/**
 * T4 — mentions, on a stack of its own (Caddy 8181 → php -S 8191, a copy of storage/ through HQ_STORAGE): HQ's own
 * server and storage are never touched. Two test agents over MCP.
 *   topic mentions: write_topic mentions → the mentioned agent hears it on any answer → read_topic mention="me" → read it in full = quiet
 *   squad focus: read_topic starts with the focus labels of the agent's squad
 *   Main-Frame: @Name in say_main_frame → the line carries "to", the mentioned agent reads @YOU
 *   php tests/t4-mentions.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Label;
use Headquarters\MainFrame;
use Headquarters\Profile;
use Headquarters\Role;
use Headquarters\Squad;

const PORT = 8181;
const BASE = 8191;
$url = 'http://127.0.0.1:' . PORT;
$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t4-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$realBefore = glob('storage/main-frame/MF-*') ?: [];
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
putenv('HQ_PORT=' . PORT);
$env = array_merge(getenv(), ['HQ_STORAGE' => $tmp, 'HQ_PORT' => (string) PORT, 'HQ_URL' => $url]);

// a role without platforms, given the topic tools (in the copy only)
$role = array_values(array_filter(Role::all(true), fn($r) => !Access::of($r['id'])['platforms'] && empty($r['single'])))[0]['id'] ?? '';
$was = Access::of($role);
Access::save(['role' => $role, 'tools' => array_values(array_unique(array_merge($was['tools'], ['read_topic', 'write_topic', 'revise_topic', 'set_topic_state', 'send_report']))), 'platforms' => []]);
[$a] = Profile::save(['name' => 'Tess Alpha', 'role' => $role, 'description' => 'A test agent.']);
[$b] = Profile::save(['name' => 'Beta Pebble', 'role' => $role, 'description' => 'A test agent.']);
[$label] = Label::save(['name' => 'T4 focus', 'color' => '#c6f25e']);
Squad::save(['name' => 'T4 squad', 'profiles' => [$b['hqId']], 'focus' => [$label['id']]]);

$stack = t_stack(PORT, [BASE], $env);
register_shutdown_function(function () use (&$stack) { t_stop($stack); MainFrame::cleanup(); });
echo " stack: Caddy " . PORT . ' → php -S ' . BASE . " · storage copy $tmp\n\n";

$rpc = function (string $session, string $method, array $params = [], int $timeout = 70) use ($url) {
  static $n = 0;
  $r = t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => $method, 'params' => $params]),
    $session !== '' ? ["Mcp-Session-Id: $session"] : [], $timeout);
  $body = $r['body'];
  if (str_starts_with(ltrim($body), 'event:') || str_starts_with(ltrim($body), 'data:')) {
    preg_match('~^data:\s*(.+)$~m', $body, $m);
    $body = $m[1] ?? '';
  }
  return [json_decode($body, true), $r];
};
$agent = function (string $name, array $p) use ($rpc) {
  [, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => "hq-test-$name", 'version' => '1']]);
  $session = $r['headers']['mcp-session-id'] ?? '';
  $rpc($session, 'tools/call', ['name' => 'register', 'arguments' => ['hq_id' => $p['hqId']]]);
  return $session;
};
$tool = function (string $session, string $name, array $args = [], int $timeout = 70) use ($rpc) {
  [$j, $r] = $rpc($session, 'tools/call', ['name' => $name, 'arguments' => $args], $timeout);
  $res = $j['result'] ?? [];
  return ['text' => $res ? implode("\n", array_column($res['content'] ?? [], 'text')) : (string) ($j['error']['message'] ?? ''), 'data' => $res['structuredContent'] ?? [], 'error' => !empty($res['isError']) || isset($j['error'])];
};

$sa = $agent('a', $a);
$sb = $agent('b', $b);
$check($sa !== '' && $sb !== '', 'two test agents registered');

echo "\n Topic mentions\n";
$w = $tool($sa, 'write_topic', ['title' => 'T4 mention test', 'description' => 'Beta, look.', 'labels' => [$label['id']], 'mentions' => ['Beta Pebble']]);
$id = $w['data']['topic']['id'] ?? '';
$check(!$w['error'] && ($w['data']['topic']['mentions'] ?? []) === [$b['hqId']], "write_topic mentions by full name → $id mentions {$b['hqId']}");
$bad = $tool($sa, 'write_topic', ['title' => 'x', 'mentions' => ['Nobody Here']]);
$check($bad['error'] && str_contains($bad['text'], 'Not a profile'), 'an unknown mention is refused');
$hint = $tool($sb, 'get_profile');
$check(str_contains($hint['text'], "called in (mention or assignee) on topic $id"), 'Beta hears it on any answer (get_profile)');
$quiet = $tool($sa, 'get_profile');
$check(!str_contains($quiet['text'], 'You are mentioned'), 'Alpha (not mentioned) hears nothing');
$list = $tool($sb, 'read_topic', ['mention' => 'me']);
$check(str_contains($list['text'], $id) && str_contains($list['text'], 'mentions: YOU'), 'read_topic mention="me" lists it, marked YOU');
$check(str_contains($list['text'], "Your squad focus: T4 focus ({$label['id']})"), 'read_topic starts with the squad focus labels');
$none = $tool($sa, 'read_topic', ['mention' => 'me']);
$check(!str_contains($none['text'], $id), 'Alpha\'s mention="me" does not list it');
$full = $tool($sb, 'read_topic', ['id' => $id]);
$check(str_contains($full['text'], 'you are called in'), 'read in full: the mention says "you are called in"');
$after = $tool($sb, 'get_profile');
$check(!str_contains($after['text'], 'You are mentioned'), 'once read, the hint is gone');
$tool($sa, 'write_topic', ['id' => $id, 'description' => 'Beta, look again.']);
$again = $tool($sb, 'get_profile');
$check(str_contains($again['text'], "called in (mention or assignee) on topic $id"), 'changed after the read: the hint comes back');
$rev = $tool($sa, 'revise_topic', ['id' => $id, 'mentions' => [], 'reason' => 'test: take the mention off']);
$log = $tool($sb, 'read_topic', ['id' => $id]);
$check(!$rev['error'] && str_contains($log['text'], 'mentions ' . $b['hqId'] . ' →'), 'revise_topic takes it off; the log shows the change');
$api = t_http('GET', "$url/api/topics?mention=" . $b['hqId']);
$check($api['code'] === 200 && !str_contains($api['body'], $id), 'api/topics?mention= filters');

echo "\n Topic states: draft → open → done\n";
$dr = $tool($sa, 'write_topic', ['title' => 'T4 draft', 'description' => 'Not ready.', 'state' => 'draft', 'mentions' => [$b['hqId']]]);
$did = $dr['data']['topic']['id'] ?? '';
$check(!$dr['error'] && ($dr['data']['topic']['state'] ?? '') === 'draft', "write_topic state draft → $did is a draft");
$check(!str_contains($tool($sb, 'read_topic', ['state' => 'all'])['text'], $did), 'another agent does not see the draft in the list');
$check($tool($sb, 'read_topic', ['id' => $did])['error'], 'nor by its id');
$check(!str_contains($tool($sb, 'get_profile')['text'], "on topic $did"), 'a mention in a draft gives no hint yet');
$check(str_contains($tool($sa, 'read_topic', ['state' => 'draft'])['text'], $did), 'its author sees it (state draft)');
$own = $tool($sb, 'send_report', ['topic' => $did, 'description' => 'x']);
$check($own['error'] && str_contains($own['text'], 'Not a topic, case or report'), 'another agent cannot relate a report to a draft');
$pub = $tool($sa, 'set_topic_state', ['id' => $did, 'state' => 'open']);
$check(!$pub['error'] && str_contains($tool($sb, 'read_topic', ['state' => 'all'])['text'], $did), 'set_topic_state open publishes it: the others see it');
$r1 = $tool($sb, 'send_report', ['topic' => $did, 'description' => 'First report.']);
$r2 = $tool($sa, 'send_report', ['topic' => $did, 'description' => 'Second report.']);
$tool($sa, 'set_topic_state', ['id' => $did, 'state' => 'done']);
$states = fn() => array_column(array_filter(Headquarters\Report::all(), fn($r) => $r['topic'] === $did), 'state');
$check($states() === ['open', 'open'], 'done: its related reports keep their state');
$tool($sa, 'set_topic_state', ['id' => $did, 'state' => 'open']);
$check(\Headquarters\Topic::get($did)['state'] === 'open', 'opened again');
$api = t_http('POST', "$url/api/topic", json_encode(['title' => 'T4 owner draft', 'state' => 'draft']));
$check($api['code'] === 200 && (json_decode($api['body'], true)['data']['state'] ?? '') === 'draft', 'the owner saves a new topic as a draft (api/topic state draft)');

echo "\n Main-Frame @mentions\n";
t_http('POST', "$url/api/main-frame/open", json_encode(['title' => 'T4 senior to junior']));
$ja = $tool($sa, 'join_main_frame');
$sinceA = (int) ($ja['data']['since'] ?? 0);
$jb = $tool($sb, 'join_main_frame');
$since = (int) ($jb['data']['since'] ?? 0);
$say = $tool($sa, 'say_main_frame', ['text' => '@Beta can you check the topic? @Tess Alpha is me.']);
$check(!$say['error'] && ($say['data']['line']['to'] ?? []) === [$b['hqId']], 'say with @Beta (first name): to = Beta only, never the speaker');
$wait = $tool($sb, 'wait_main_frame', ['since' => $since, 'seconds' => 5]);
$check(str_contains($wait['text'], '→ @YOU') && str_contains($wait['text'], 'mention you'), 'Beta reads @YOU and is asked to answer');
$say2 = $tool($sb, 'say_main_frame', ['text' => 'On it, @' . $a['hqId'] . '. And for everyone: done soon.']);
$check(($say2['data']['line']['to'] ?? []) === [$a['hqId']], '@HQ-id works too');
$say3 = $tool($sb, 'say_main_frame', ['text' => 'No mention here, mail me at x@y.z']);
$check(!isset($say3['data']['line']['to']), 'no @name = everyone (an e-mail is no mention)');

echo "\n Main-Frame upgrade: only the others' lines, no processes, hold, the room's countdown\n";
$wa = $tool($sa, 'wait_main_frame', ['since' => $sinceA, 'seconds' => 5]);
$types = array_column($wa['data']['lines'] ?? [], 'type');
$byA = array_filter($wa['data']['lines'] ?? [], fn($l) => ($l['by'] ?? '') === $a['hqId'] && $l['type'] === 'say');
$check(!$byA && str_contains($wa['text'], 'On it') && !str_contains($wa['text'], 'can you check the topic'), 'Alpha\'s wait: Beta\'s lines, never Alpha\'s own');
$raw = json_encode($wa['data']);
$check(!in_array('spawn', $types, true) && !str_contains($raw, '"port"') && !str_contains($raw, '"pid"'), 'no spawn / kill, no port or pid reaches the agent');
$sinceA = (int) $wa['data']['since'];
$own = $tool($sa, 'say_main_frame', ['text' => 'Thanks Beta.']);
$t = microtime(true);
$quiet = $tool($sa, 'wait_main_frame', ['since' => $sinceA, 'seconds' => 3]);
$check(str_contains($quiet['text'], 'Nothing new') && microtime(true) - $t > 2.5, 'its own say does not wake its wait (it keeps waiting)');
$sinceA = (int) $quiet['data']['since'];
$hold = $tool($sb, 'hold_main_frame', ['seconds' => 60, 'note' => 'reading the repo']);
$seen = $tool($sa, 'wait_main_frame', ['since' => $sinceA, 'seconds' => 5]);
$check(!$hold['error'] && str_contains($seen['text'], 'Beta Pebble is working') && str_contains($seen['text'], 'reading the repo'), 'hold: the others read "… is working: reading the repo"');
$st = MainFrame::state();
$check($st['members'][$b['hqId']]['holding'] && MainFrame::endsIn($st) === null, 'while Beta holds, the room\'s countdown waits');
$sinceA = (int) $seen['data']['since'];
$tool($sb, 'say_main_frame', ['text' => 'Done reading. Goodbye.']);
$check(!MainFrame::state()['members'][$b['hqId']]['holding'] && MainFrame::endsIn(MainFrame::state()) > 30, 'Beta\'s say ends its hold; the countdown runs again');
echo "   (waiting " . (MainFrame::ROOM_IDLE + 3) . " s for the room's countdown)\n";
$bye = $tool($sa, 'wait_main_frame', ['since' => $sinceA, 'seconds' => 5]); // Beta's goodbye
$sinceA = (int) $bye['data']['since'];
sleep(MainFrame::ROOM_IDLE - 10);
$end = $tool($sa, 'wait_main_frame', ['since' => $sinceA, 'seconds' => 25]);
$st = MainFrame::state();
$check(str_contains($end['text'], 'The session is over') && str_contains($end['text'], 'You are out') && !$st['members'] && $st['open'],
  'nothing said for ' . MainFrame::ROOM_IDLE . ' s: the session ends, everyone out, the room stays open');
$back = $tool($sa, 'join_main_frame');
$check(!$back['error'] && str_contains($back['text'], 'Said while you were out') === false && str_contains($back['text'], 'Nothing new said'), 'back in after the end: nothing to catch up on (no replay of the old talk)');
$ownerEnd = t_http('POST', "$url/api/main-frame/end", '{}');
$check($ownerEnd['code'] === 200 && !MainFrame::state()['members'], 'End session (the owner): everyone out');
$mf = MainFrame::state()['id'];
t_http('POST', "$url/api/main-frame/close", '{}');

echo "\n Main-Frame title, read_main_frame\n";
$check(MainFrame::state($mf)['title'] === 'T4 senior to junior', 'the title given at open is kept');
$ren = t_http('POST', "$url/api/main-frame/title", json_encode(['id' => $mf, 'title' => 'T4 renamed']));
$check($ren['code'] === 200 && MainFrame::state($mf)['title'] === 'T4 renamed', 'renamed from the archive (a title line in its log)');
$list = $tool($sb, 'read_main_frame');
$check(str_contains($list['text'], "$mf T4 renamed"), 'read_main_frame without id: the ones Beta was in, with the title');
$log = $tool($sb, 'read_main_frame', ['id' => $mf]);
$check(!$log['error'] && str_contains($log['text'], '## Took part') && str_contains($log['text'], 'Tess Alpha') && str_contains($log['text'], '→ @YOU: @Beta can you check'), 'read_main_frame id: who took part and the whole log, @YOU marked');
$check(str_contains($log['text'], 'The owner named it: T4 renamed'), 'the rename is in the log');
[$c] = Profile::save(['name' => 'Tara Gamma', 'role' => $role, 'description' => 'A test agent.']);
$sc = $agent('c', $c);
$no = $tool($sc, 'read_main_frame', ['id' => $mf]);
$check($no['error'] && str_contains($no['text'], 'read_main_frame access'), 'an agent that was not in it is refused without the access');

$realAfter = glob('storage/main-frame/MF-*') ?: [];
$check($realAfter == $realBefore, 'the real storage/main-frame is untouched');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
