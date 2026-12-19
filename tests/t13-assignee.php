<?php
/**
 *   Assignees (1.4.0): an optional field on topics, cases and reports, next to mentions. Mentions call agents in;
 *   assignees own the work. Both get the hint until they read it; assignee="me" lists what is theirs. No server: MCP in
 *   process (stdio sessions) on a storage copy.
 *   php tests/t13-assignee.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Cases;
use Headquarters\Mcp\Server;
use Headquarters\Role;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t13-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = md5_file('storage/cases.json');
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
echo " storage copy $tmp\n\n";

$n = 0;
$tool = function (string $session, string $name, array $args) use (&$n) {
  $out = json_decode((string) Server::handleJson(json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), $session, 'stdio'), true);
  $r = $out['result'] ?? [];
  return ['error' => (bool) ($r['isError'] ?? isset($out['error'])), 'text' => implode("\n", array_map(fn($c) => (string) ($c['text'] ?? ''), (array) ($r['content'] ?? []))) . ($out['error']['message'] ?? '')];
};

[$role] = Role::save(['name' => 'Test Crew', 'instructions' => 'Work.']);
Access::save(['role' => $role['id'], 'rights' => ['topic_read', 'topic_write', 'case_read', 'case_write', 'report_write', 'report_read']]);
$enter = function (string $s, string $name) use ($tool, $role) {
  $x = $tool($s, 'register', ['name' => $name, 'role' => $role['id'], 'commitment' => 'A test agent.']);
  preg_match('/HQ-[0-9A-Z]{6}/', $x['text'], $m);
  $tool($s, 'login', ['hq_id' => $m[0] ?? '']);
  return $m[0] ?? '';
};
$a = $enter('stdio-t13-a', 'Juniper Kestrel');
$b = $enter('stdio-t13-b', 'Saffron Willow');
$c = $enter('stdio-t13-c', 'Cobalt Heron');
$check($a !== '' && $b !== '' && $c !== '', 'three agents registered');

$x = $tool('stdio-t13-a', 'write_topic', ['title' => 'Assign test', 'description' => 'A topic.']);
preg_match('/TP-[0-9A-Z]{6}/', $x['text'], $m);
$tp = $m[0] ?? '';
$x = $tool('stdio-t13-a', 'write_case', ['topic' => $tp, 'title' => 'Assigned case', 'description' => 'B owns it, C is told.', 'assignees' => [$b], 'mentions' => [$c]]);
preg_match('/CS-[0-9A-Z]{6}/', $x['text'], $m);
$cs = $m[0] ?? '';
$case = Cases::get($cs);
$check($case && $case['assignees'] === [$b] && $case['mentions'] === [$c], 'write_case keeps assignees and mentions apart' . ($cs === '' ? ': ' . $x['text'] : ''));

$x = $tool('stdio-t13-b', 'read_inbox', []);
$check(str_contains($x['text'], $cs) && str_contains($x['text'], 'assigned to you'), 'the assignee gets the hint, marked assigned');
$x = $tool('stdio-t13-c', 'read_inbox', []);
$check(str_contains($x['text'], $cs) && !str_contains($x['text'], 'assigned to you'), 'the mentioned agent gets the hint, not marked assigned');

$x = $tool('stdio-t13-b', 'read_case', ['assignee' => 'me']);
$check(!$x['error'] && str_contains($x['text'], $cs) && str_contains($x['text'], 'assignees: YOU'), 'read_case assignee="me" lists it');
$x = $tool('stdio-t13-c', 'read_case', ['assignee' => 'me']);
$check(!$x['error'] && !str_contains($x['text'], $cs), 'assignee="me" leaves out what only mentions it');
$x = $tool('stdio-t13-b', 'read_case', ['id' => $cs]);
$check(str_contains($x['text'], 'Assignees: ') && str_contains($x['text'], 'you own this work'), 'the full case names the assignees');
$x = $tool('stdio-t13-b', 'read_inbox', []);
$check(!str_contains($x['text'], $cs), 'read in full: the hint goes');

$x = $tool('stdio-t13-a', 'write_case', ['id' => $cs, 'assignees' => [], 'note' => 'Unassigned']);
$case = Cases::get($cs);
$check($case['assignees'] === [] && in_array('assignees', array_column($case['log'], 'action'), true), 'an empty list takes them off, logged');
$x = $tool('stdio-t13-a', 'write_case', ['id' => $cs, 'assignees' => ['Nobody Here']]);
$check($x['error'] && str_contains($x['text'], 'Nobody Here'), 'an unknown assignee is refused');

$x = $tool('stdio-t13-a', 'send_report', ['case' => $cs, 'description' => 'Done my part.', 'assignees' => [$c]]);
preg_match('/RP-[0-9A-Z]{6}/', $x['text'], $m);
$rp = $m[0] ?? '';
$x = $tool('stdio-t13-c', 'read_reports', ['assignee' => 'me']);
$check($rp !== '' && str_contains($x['text'], $rp) && str_contains($x['text'], "assignees: $c"), 'send_report assignees; read_reports assignee="me" finds it (report_read reaches it)');

$x = $tool('stdio-t13-a', 'write_topic', ['id' => $tp, 'assignees' => [$a]]);
$x = $tool('stdio-t13-a', 'read_topic', ['assignee' => $a]);
$check(str_contains($x['text'], $tp) && str_contains($x['text'], 'assignees: YOU'), 'topics take assignees too');

$rm = function ($d) use (&$rm) {
  foreach (scandir($d) as $f) {
    if ($f !== '.' && $f !== '..') {
      is_dir("$d/$f") ? $rm("$d/$f") : unlink("$d/$f");
    }
  }
  rmdir($d);
};
$rm($tmp);
$check(md5_file('storage/cases.json') === $real, 'the real storage/cases.json is untouched');

echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
