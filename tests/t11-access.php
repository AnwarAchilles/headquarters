<?php
/**
 *   Access rights (1.4.0): subject first (topic_read, case_state), _others = on what another agent made. An old grant of
 *   MCP tool names maps to the same reach; a tool on another agent's record needs the _others right. No server: MCP in
 *   process (stdio sessions) on a storage copy.
 *   php tests/t11-access.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Mcp\Server;
use Headquarters\Report;
use Headquarters\Role;
use Headquarters\Workflow;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t11-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = md5_file('storage/access.json');
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
echo " storage copy $tmp\n\n";

// an MCP call in process, per session
$n = 0;
$tool = function (string $session, string $name, array $args) use (&$n) {
  $out = json_decode((string) Server::handleJson(json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), $session, 'stdio'), true);
  $r = $out['result'] ?? [];
  return ['error' => (bool) ($r['isError'] ?? isset($out['error'])), 'text' => implode("\n", array_map(fn($c) => (string) ($c['text'] ?? ''), (array) ($r['content'] ?? []))) . ($out['error']['message'] ?? ''), 'data' => $r['structuredContent'] ?? []];
};

// the old grants map to the same reach
[$worker] = Role::save(['name' => 'Test Worker', 'instructions' => 'Work.']);
[$keeper] = Role::save(['name' => 'Test Keeper', 'instructions' => 'Keep.']);
[$a] = Access::save(['role' => $worker['id'], 'tools' => ['set_case_state', 'read_reports', 'other_desks']]);
$check($a['rights'] === ['case_state', 'case_state_others', 'report_read', 'report_read_others', 'desk_list_others', 'desk_read_others', 'desk_write_others', 'desk_delete_others'], 'old tool grants become their rights (set_case_state = own + others)');
$check(!array_intersect(Workflow::tools(), array_keys(Access::RIGHTS)) && in_array('set_case_state', Workflow::tools(), true), 'workflow steps name MCP tools, never rights');

Access::save(['role' => $worker['id'], 'rights' => ['topic_read', 'topic_write', 'case_read', 'case_write', 'case_state', 'case_delete', 'report_write', 'report_read', 'report_state', 'report_delete', 'bogus_right']]);
Access::save(['role' => $keeper['id'], 'rights' => ['topic_read', 'case_read', 'case_state_others', 'case_delete_others', 'topic_write_others', 'report_read', 'report_read_others', 'report_state_others', 'report_delete_others']]);
$check(!in_array('bogus_right', Access::of($worker['id'])['rights'], true), 'an unknown right is dropped');
$check(Access::tool($worker['id'], 'set_case_state') && !Access::tool($worker['id'], 'list_profiles') && Access::tool($worker['id'], 'read_inbox'), 'Access::tool: a right lets its tool run; basics always run');

// three agents: two workers, one keeper
$enter = function (string $s, string $name, string $role) use ($tool) {
  $x = $tool($s, 'register', ['name' => $name, 'role' => $role, 'commitment' => 'A test agent.']);
  preg_match('/HQ-[0-9A-Z]{6}/', $x['text'], $m);
  $tool($s, 'login', ['hq_id' => $m[0] ?? '']);
  return $m[0] ?? '';
};
$w1 = $enter('stdio-t11-a', 'Juniper Kestrel', $worker['id']);
$w2 = $enter('stdio-t11-b', 'Saffron Willow', $worker['id']);
$k = $enter('stdio-t11-c', 'Cobalt Heron', $keeper['id']);
$check($w1 !== '' && $w2 !== '' && $k !== '', 'three agents registered');

$x = $tool('stdio-t11-a', 'write_topic', ['title' => 'Test topic', 'description' => 'For the access test.']);
preg_match('/TP-[0-9A-Z]{6}/', $x['text'], $m);
$tp = $m[0] ?? '';
$x = $tool('stdio-t11-a', 'write_case', ['topic' => $tp, 'title' => 'Test case', 'description' => 'Own case.']);
preg_match('/CS-[0-9A-Z]{6}/', $x['text'], $m);
$cs = $m[0] ?? '';
$check($tp !== '' && $cs !== '', 'a worker opens a topic and a case' . ($cs === '' ? ': ' . $x['text'] : ''));

$x = $tool('stdio-t11-a', 'set_case_state', ['id' => $cs, 'state' => 'done']);
$check(!$x['error'], 'case_state: the author marks its own case done' . ($x['error'] ? ': ' . $x['text'] : ''));
$x = $tool('stdio-t11-b', 'set_case_state', ['id' => $cs, 'state' => 'open']);
$check($x['error'] && str_contains($x['text'], 'case_state_others'), 'another worker without case_state_others is refused');
$x = $tool('stdio-t11-c', 'set_case_state', ['id' => $cs, 'state' => 'open']);
$check(!$x['error'], 'the keeper with case_state_others opens it again' . ($x['error'] ? ': ' . $x['text'] : ''));

$x = $tool('stdio-t11-a', 'revise_topic', ['id' => $tp, 'title' => 'Test topic, clearer', 'reason' => 'Clearer title.']);
$check(!$x['error'], 'revise_topic on its own topic needs only topic_write' . ($x['error'] ? ': ' . $x['text'] : ''));
$x = $tool('stdio-t11-b', 'revise_topic', ['id' => $tp, 'title' => 'Hijacked', 'reason' => 'Test.']);
$check($x['error'], 'revise_topic on another agent\'s topic without topic_write_others is refused');
$x = $tool('stdio-t11-c', 'revise_topic', ['id' => $tp, 'title' => 'Test topic, kept', 'reason' => 'Keeper fix.']);
$check(!$x['error'], 'the keeper with topic_write_others revises it' . ($x['error'] ? ': ' . $x['text'] : ''));

$x = $tool('stdio-t11-a', 'send_report', ['subject' => 'Report of worker one', 'description' => 'Own report.']);
preg_match('/RP-[0-9A-Z]{6}/', $x['text'], $m);
$rp = $m[0] ?? '';
$x = $tool('stdio-t11-b', 'read_reports', ['limit' => 100]);
$check(!str_contains($x['text'], $rp), 'report_read without _others: another agent\'s report is not listed');
$x = $tool('stdio-t11-a', 'read_reports', ['limit' => 100]);
$check(str_contains($x['text'], $rp), 'report_read: its own report is listed');
$x = $tool('stdio-t11-c', 'read_reports', ['limit' => 100]);
$check(str_contains($x['text'], $rp), 'report_read_others: every agent\'s report is listed');

$x = $tool('stdio-t11-b', 'set_report_state', ['id' => $rp, 'state' => 'done']);
$check($x['error'] && str_contains($x['text'], 'report_state_others'), 'report_state without _others: another agent\'s report is refused');
$x = $tool('stdio-t11-a', 'set_report_state', ['id' => $rp, 'state' => 'done']);
$check(!$x['error'] && Report::get($rp)['state'] === 'done', 'report_state: its own report is done');
$x = $tool('stdio-t11-c', 'set_report_state', ['id' => $rp, 'state' => 'open']);
$check(!$x['error'] && Report::get($rp)['state'] === 'open', 'report_state_others: the keeper opens it again');

$x = $tool('stdio-t11-b', 'delete_report', ['id' => $rp]);
$check($x['error'] && str_contains($x['text'], 'report_delete_others'), 'report_delete without _others: another agent\'s report is refused');
$x = $tool('stdio-t11-a', 'delete_report', ['id' => $rp]);
$check(!$x['error'], 'report_delete: its own report goes');

$x = $tool('stdio-t11-b', 'delete_case', ['id' => $cs]);
$check($x['error'], 'case_delete without _others: another agent\'s case is refused');
$x = $tool('stdio-t11-c', 'delete_case', ['id' => $cs]);
$check(!$x['error'], 'the keeper with case_delete_others deletes it');

$x = $tool('stdio-t11-c', 'write_case', ['topic' => $tp, 'title' => 'Not allowed', 'description' => 'x']);
$check($x['error'] && str_contains($x['text'], 'case_write'), 'a tool without its right is refused and names the right');

$x = $tool('stdio-t11-a', 'get_profile', []);
$check(str_contains($x['text'], 'Access: basics + topic_read') && str_contains($x['text'], 'Tools beyond the basics:'), 'the card lists the rights and the tools they open');

$x = $tool('stdio-t11-a', 'read_analytics', []);
$check($x['error'] && str_contains($x['text'], 'analytics_read'), 'read_analytics without analytics_read is refused');
Access::save(['role' => $keeper['id'], 'rights' => array_merge(Access::of($keeper['id'])['rights'], ['analytics_read'])]);
$x = $tool('stdio-t11-c', 'read_analytics', ['days' => 7]);
$check(!$x['error'] && str_contains($x['text'], '# Analytics (7 days)') && str_contains($x['text'], 'Tokens per agent'), 'read_analytics with analytics_read answers the analytics');
$check(in_array('read_analytics', Workflow::tools(), true), 'read_analytics can be a workflow step');

// clean up the copy; the real storage is untouched
$rm = function ($d) use (&$rm) {
  foreach (scandir($d) as $f) {
    if ($f !== '.' && $f !== '..') {
      is_dir("$d/$f") ? $rm("$d/$f") : unlink("$d/$f");
    }
  }
  rmdir($d);
};
$rm($tmp);
$check(md5_file('storage/access.json') === $real, 'the real storage/access.json is untouched');

echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
