<?php
/**
 *   Hive (Experimental → Hive): the scene from the two logs. Rooms come from the table (Hive::ROOMS / WORK); mail is done
 *   in place (Hive::HERE); a message in Activity names its receiver; a write with no Activity line, a call with no agent, a failed call and work with no
 *   actor are gaps; the replay window and since hold; events come oldest first, the call before its work.
 *   In process on the demo data in a scratch storage (never storage/).
 *   php tests/t21-hive.php
 */
$tmp = sys_get_temp_dir() . '/hq-t21-' . getmypid();
putenv("HQ_STORAGE=$tmp");
require __DIR__ . '/lib.php';

use Headquarters\Demo;
use Headquarters\Hive;
use Headquarters\Profile;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

Demo::seed(true);
$ids = array_column(array_filter(Profile::all(), fn($p) => $p['active']), 'id');
[$a, $b] = $ids;

// the table
$check(Hive::room('write_topic') === 'office', 'write_topic → Office (before Control\'s write_*)');
$check(Hive::room('desk_delete') === 'workshop' && Hive::room('delete_inbox') === Hive::HERE && Hive::room('send_message') === Hive::HERE, 'desk_delete → Workshop; mail tools are done in place');
$check(Hive::room('write_record') === 'archive' && Hive::room('say_main_frame') === 'hall', 'write_record → Archive, say_main_frame → Hall');
$check(Hive::room('write_label') === 'control' && Hive::room('login') === 'lobby', 'write_label → Control, login → Lobby');
$check(Hive::room('no_such_tool') === '', 'an unknown tool has no room');
$check(Hive::room('set_report_state') === 'office' && Hive::room('set_topic_state') === 'office' && Hive::room('set_case_state') === 'office', 'set_*_state → Office (a log gap on the live HQ)');
preg_match_all("~self::tool\\('([a-z_]+)'~", file_get_contents(dirname(__DIR__) . '/core/Mcp/Tools.php'), $m);
$propless = array_values(array_filter(array_unique($m[1]), fn($t) => Hive::prop($t) === '' && Hive::room($t) !== Hive::HERE && !Hive::fixed($t)));
$check($propless === [], 'every MCP tool but mail has a prop or a fixture' . ($propless ? ': none for ' . implode(', ', $propless) : ''));
$check(Hive::prop('desk_write') === 'pencil' && Hive::prop('desk_read') === 'desk' && Hive::prop('delete_topic') === 'trash' && Hive::prop('set_report_state') === 'stamp' && Hive::prop('send_message') === '', 'props: the specific pattern wins, mail has none');
$check(Hive::fixture('write_topic') === ['threads', 'write', 'topic'] && Hive::fixture('set_report_state') === ['threads', 'done', 'report'] && Hive::fixture('delete_case') === ['threads', 'remove', 'case'], 'the Office wall: write, done, remove, with the kind');
$check(Hive::fixture('desk_snapshot') === ['desk', 'snapshot', ''] && Hive::fixture('hold_main_frame') === ['table', 'wait', ''] && Hive::fixture('read_record') === ['shelf', 'read', ''], 'desk, table, shelf');
$check(Hive::fixture('delete_role') === ['console', 'remove', ''] && Hive::fixture('write_label') === ['console', 'set', ''] && Hive::fixture('read_analytics') === ['console', 'chart', ''] && Hive::fixture('block_profile') === ['console', 'lock', ''], 'the Control console');
$check(Hive::fixture('delete_inbox') === [] && Hive::fixture('desk_delete') === ['desk', 'remove', ''] && Hive::fixture('write_record') === [] && Hive::fixed('write_record'), 'a pattern counts only in its own room: delete_inbox is mail; a record plays from Activity');
$check(Hive::room('write_bulletin') === 'lobby' && Hive::fixture('read_bulletin') === ['bulletin', 'read', ''] && Hive::fixture('write_bulletin') === [] && Hive::prop('read_bulletin') === '', 'the bulletin board is a Lobby fixture: read plays from the call, write from its Activity line');
foreach (array_keys(Hive::FIXTURES) as $f) {
  if (!is_file(dirname(__DIR__) . "/dist/assets/hive/fixtures/$f.svg")) $check(false, "fixture file $f.svg");
}
foreach (array_unique(array_column(Hive::PROPS, 1)) as $prop) {
  if (!is_file(dirname(__DIR__) . "/dist/assets/hive/props/$prop.svg")) $check(false, "prop file $prop.svg");
}
$roomless = array_values(array_filter(array_unique($m[1]), fn($t) => Hive::room($t) === ''));
$check(count($m[1]) > 50 && $roomless === [], 'every MCP tool has a room (' . count(array_unique($m[1])) . ' tools)' . ($roomless ? ': none for ' . implode(', ', $roomless) : ''));

// two logs, newest first as HQ keeps them
$now = time();
$t = fn(int $ago) => date('c', $now - $ago);
$call = fn(int $ago, string $by, string $tool, bool $ok = true) => ['at' => $t($ago), 'session' => 's', 'transport' => 'http', 'client' => '', 'profile' => $by, 'method' => 'tools/call', 'tool' => $tool, 'args' => ['id'], 'ok' => $ok, 'note' => '', 'probe' => []];
$log = [
  $call(10, $a, 'send_message'),
  $call(20, $b, 'write_topic'),          // no Activity line: no target
  $call(30, '', 'list_roles'),           // no agent
  $call(40, $a, 'read_inbox', false),    // failed
  $call(50, $b, 'mystery_tool'),         // no room
  ['at' => $t(55), 'session' => 's', 'profile' => '', 'method' => 'initialize', 'tool' => '', 'args' => [], 'ok' => true], // a connection: not work, not a gap
  $call(4000, $a, 'login'),              // older than the window
];
$work = [
  ['at' => $t(9), 'by' => $a, 'via' => 'mcp', 'action' => 'created', 'type' => 'message', 'id' => 'MS-T21AAA', 'title' => "$a → $b", 'fields' => [], 'before' => new stdClass()],
  ['at' => $t(15), 'by' => 'OWNER', 'via' => 'dashboard', 'action' => 'created', 'type' => 'message', 'id' => 'MS-T21BBB', 'title' => "HQ → $a", 'fields' => [], 'before' => new stdClass()],
  ['at' => $t(25), 'by' => '', 'via' => 'cli', 'action' => 'changed', 'type' => 'setup', 'id' => 'x', 'title' => 'x', 'fields' => [], 'before' => new stdClass()],
  ['at' => $t(35), 'by' => $b, 'via' => 'mcp', 'action' => 'created', 'type' => 'comment', 'id' => 'CM-T21CCC', 'title' => 'on TP-T21TOP', 'fields' => [], 'before' => new stdClass()],
];
file_put_contents("$tmp/logs.json", json_encode($log));
file_put_contents("$tmp/activity.json", json_encode($work));

$d = Hive::feed();
$events = $d['events'];
$missed = array_count_values(array_column($d['missed'], 'reason'));
$gapped = array_count_values(array_filter(array_column($events, 'gap')));

$check(!array_filter($events, fn($e) => ($e['tool'] ?? '') === 'login'), 'a call older than the 30-minute window is left out');
$ats = array_column($events, 'at');
$sorted = $ats;
sort($sorted);
$check($ats === $sorted, 'events come oldest first');
$msg = array_values(array_filter($events, fn($e) => ($e['type'] ?? '') === 'message' && $e['by'] === $a))[0] ?? null;
$check($msg && $msg['to'] === $b && $msg['room'] === Hive::HERE && $msg['title'] === '', 'a message names its receiver, is thrown from where its sender stands, without its title');
$own = array_values(array_filter($events, fn($e) => $e['by'] === 'OWNER'))[0] ?? null;
$check($own && $own['to'] === $a, 'the owner\'s message to an agent is drawn (by OWNER)');
$cm = array_values(array_filter($events, fn($e) => ($e['type'] ?? '') === 'comment'))[0] ?? null;
$check($cm && $cm['target'] === 'TP-T21TOP' && $cm['room'] === 'office', 'a comment names the topic it is on');
$sm = array_values(array_filter($events, fn($e) => ($e['tool'] ?? '') === 'send_message'))[0] ?? null;
$check($sm && $sm['gap'] === '', 'send_message with its Activity line next to it: no gap');
$check(($gapped['no_target'] ?? 0) === 1, 'write_topic with no Activity line: no_target');
$check(($gapped['failed'] ?? 0) === 1, 'a failed call: failed');
$check(($missed['no_agent'] ?? 0) === 1 && ($missed['no_room'] ?? 0) === 1 && ($missed['work_no_actor'] ?? 0) === 1, 'no agent, no room, no actor: missed, each once');
$check(!array_filter($d['missed'], fn($m) => $m['sample'] === 'initialize'), 'initialize is not counted as a gap');
$check(isset($d['gaps']['no_target'], $d['limits']['log']['keep']) && $d['limits']['log']['count'] === count($log), 'gap texts and the logs\' limits come along');
$check(count(array_unique(array_column($events, 'key'))) === count($events), 'every event has its own key');

$later = Hive::feed($now - 12);
$check(count($later['events']) === 2 && !array_filter($later['events'], fn($e) => $e['at'] < $now - 12), 'since: only what came after it');
$check(count($d['agents']) === count(Profile::all()) && isset($d['agents'][0]['status'], $d['agents'][0]['active']), 'every profile comes with its status');

// the bulletin board: a change keeps only the text before; the text after = the next newer line's before, the newest = the page now
$board = fn(int $ago, string $before) => ['at' => $t($ago), 'by' => $a, 'via' => 'mcp', 'action' => 'changed', 'type' => 'bulletin', 'id' => 'bulletin', 'title' => 'Bulletin', 'fields' => ['text'], 'before' => ['text' => $before]];
file_put_contents("$tmp/activity.json", json_encode([$board(5, 'Hello'), $board(60, '')])); // newest first: '' → Hello, then Hello → ''
file_put_contents("$tmp/bulletin.json", json_encode(['text' => '', 'updatedAt' => '', 'by' => '', 'name' => '', 'log' => []]));
$b2 = Hive::feed();
$plays = array_values(array_filter(array_map(fn($e) => $e['src'] === 'activity' ? ($e['fixture'] ?? null) : null, $b2['events'])));
$check($plays === [['bulletin', 'write', ''], ['bulletin', 'remove', '']] && $b2['fixtures']['bulletin'] === 'empty', 'the board: a note written, then the board emptied; it stands empty now');
$check(($b2['fixtures']['table'] ?? '') === 'idle', 'the Hall table rests off with no Main-Frame open');
$check(!array_filter($b2['events'], fn($e) => $e['src'] === 'activity' && $e['room'] !== 'lobby'), 'bulletin work is in the Lobby');

// a record travels: one trip per call however many threads go, the threads' lines stay where the agent is
$rec = fn(int $ago, string $action, string $type, string $id) => ['at' => $t($ago), 'by' => $a, 'via' => 'mcp', 'action' => $action, 'type' => $type, 'id' => $id, 'title' => 'x', 'fields' => [], 'before' => new stdClass()];
file_put_contents("$tmp/activity.json", json_encode([$rec(5, 'restored', 'case', 'CS-T21R01'), $rec(20, 'recorded', 'topic', 'TP-T21R01'), $rec(20, 'recorded', 'report', 'RP-T21R01')]));
$tr = Hive::feed();
$trips = array_values(array_filter(array_map(fn($e) => $e['src'] === 'activity' ? ($e['fixture'] ?? null) : null, $tr['events'])));
$check(count($trips) === 2 && $trips[0][0] === 'travel' && $trips[0][1] === 'store' && $trips[1] === ['travel', 'restore', 'case'], 'a record trip: packed and stored once per call, restored back');
$check(!array_filter($tr['events'], fn($e) => $e['src'] === 'activity' && $e['room'] !== Hive::HERE), 'the trip walks the box itself (room here)');

// clean up the scratch storage
$rm = function ($dir) use (&$rm) {
  foreach (scandir($dir) as $f) {
    if ($f !== '.' && $f !== '..') {
      is_dir("$dir/$f") ? $rm("$dir/$f") : unlink("$dir/$f");
    }
  }
  rmdir($dir);
};
$rm($tmp);
exit(t_done($fail));
