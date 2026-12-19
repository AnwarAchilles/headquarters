<?php
/**
 *   Report drafts (1.4.0): like a topic and a case, a draft is seen only by its author (and the owner); send_report
 *   id + state open sends it. No server: MCP in process (stdio sessions) on a storage copy.
 *   php tests/t12-report-draft.php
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

$tmp = sys_get_temp_dir() . '/hq-t12-' . getmypid();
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

[$worker] = Role::save(['name' => 'Test Worker', 'instructions' => 'Work.']);
Access::save(['role' => $worker['id'], 'rights' => ['topic_read', 'topic_write', 'case_read', 'case_write', 'case_state', 'report_write', 'report_read', 'report_read_others', 'report_comment', 'report_delete']]);
$enter = function (string $s, string $name, string $role) use ($tool) {
  $x = $tool($s, 'register', ['name' => $name, 'role' => $role, 'commitment' => 'A test agent.']);
  preg_match('/HQ-[0-9A-Z]{6}/', $x['text'], $m);
  $tool($s, 'login', ['hq_id' => $m[0] ?? '']);
  return $m[0] ?? '';
};
$a = $enter('stdio-t12-a', 'Juniper Kestrel', $worker['id']);
$b = $enter('stdio-t12-b', 'Saffron Willow', $worker['id']);
$check($a !== '' && $b !== '', 'two agents registered');

$x = $tool('stdio-t12-a', 'write_topic', ['title' => 'Draft test topic', 'description' => 'x']);
preg_match('/TP-[0-9A-Z]{6}/', $x['text'], $m);
$tp = $m[0] ?? '';
$x = $tool('stdio-t12-a', 'write_case', ['topic' => $tp, 'title' => 'Draft test case', 'description' => 'x']);
preg_match('/CS-[0-9A-Z]{6}/', $x['text'], $m);
$cs = $m[0] ?? '';

$x = $tool('stdio-t12-a', 'send_report', ['case' => $cs, 'subject' => 'Half done', 'description' => 'Still writing.', 'state' => 'draft', 'mentions' => [$b]]);
preg_match('/RP-[0-9A-Z]{6}/', $x['text'], $m);
$rp = $m[0] ?? '';
$check($rp !== '' && str_contains($x['text'], 'Draft') && ($x['data']['report']['state'] ?? '') === 'draft', 'send_report state draft saves a draft' . ($rp === '' ? ': ' . $x['text'] : ''));
$new = Report::all();
$check(!array_filter(Report::unread($b), fn($r) => $r['id'] === $rp), 'a draft calls no one: the mentioned agent has nothing unread');

$x = $tool('stdio-t12-b', 'read_reports', ['limit' => 100]);
$check(!str_contains($x['text'], $rp), 'another agent does not see the draft in read_reports');
$x = $tool('stdio-t12-b', 'read_case', ['id' => $cs]);
$check(!str_contains($x['text'], $rp), 'nor under its case');
$x = $tool('stdio-t12-b', 'comment_report', ['id' => $rp, 'text' => 'Hi']);
$check($x['error'], 'nor can it comment on it');
$x = $tool('stdio-t12-b', 'send_report', ['id' => $rp, 'state' => 'open']);
$check($x['error'], 'nor send it');
$x = $tool('stdio-t12-a', 'read_reports', ['limit' => 100]);
$check(str_contains($x['text'], $rp), 'its author sees it');

$x = $tool('stdio-t12-a', 'set_case_state', ['id' => $cs, 'state' => 'done']);
$check((Report::get($rp)['state'] ?? '') === 'draft', 'a case marked done leaves a draft report a draft');
$tool('stdio-t12-a', 'set_case_state', ['id' => $cs, 'state' => 'open']);
$check((Report::get($rp)['state'] ?? '') === 'draft', 'and opening it again too');

$x = $tool('stdio-t12-a', 'send_report', ['id' => $rp, 'description' => 'Finished now.']);
$check(!$x['error'] && (Report::get($rp)['description'] ?? '') === 'Finished now.' && Report::get($rp)['state'] === 'draft', 'send_report id edits its own draft' . ($x['error'] ? ': ' . $x['text'] : ''));
$before = Report::get($rp)['number'];
$x = $tool('stdio-t12-a', 'send_report', ['id' => $rp, 'state' => 'open']);
$r = Report::get($rp);
$check(!$x['error'] && $r['state'] === 'open' && $r['number'] > $before, 'send_report id + state open sends it (a new number: the dashboard pops it up)' . ($x['error'] ? ': ' . $x['text'] : ''));
$check((bool) array_filter(Report::unread($b), fn($r) => $r['id'] === $rp), 'sent: the mentioned agent has it unread now');
$x = $tool('stdio-t12-b', 'read_reports', ['limit' => 100]);
$check(str_contains($x['text'], $rp), 'and every agent sees it');
$x = $tool('stdio-t12-a', 'send_report', ['id' => $rp, 'description' => 'Changed after.']);
$check($x['error'] && str_contains($x['text'], 'sent already'), 'a sent report is not edited with send_report id');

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
