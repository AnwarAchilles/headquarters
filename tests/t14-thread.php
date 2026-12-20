<?php
/**
 *   Thread (1.4.0): Topic, Case and Report stand alone, linked by relevance (both ways); move_thread (the right thread_move)
 *   turns one into another kind: a new id, the old id points to it, the author and everything else stay, the log names the
 *   mover, the author hears of it. No server: MCP in process (stdio sessions) on a storage copy.
 *   php tests/t14-thread.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Cases;
use Headquarters\Inbox;
use Headquarters\Mcp\Server;
use Headquarters\Report;
use Headquarters\Role;
use Headquarters\Thread;
use Headquarters\Topic;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t14-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = [md5_file('storage/topics.json'), md5_file('storage/reports.json')];
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
echo " storage copy $tmp\n\n";

$n = 0;
$tool = function (string $session, string $name, array $args) use (&$n) {
  $out = json_decode((string) Server::handleJson(json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), $session, 'stdio'), true);
  $r = $out['result'] ?? [];
  return ['error' => (bool) ($r['isError'] ?? isset($out['error'])), 'text' => implode("\n", array_map(fn($c) => (string) ($c['text'] ?? ''), (array) ($r['content'] ?? []))) . ($out['error']['message'] ?? ''), 'data' => $r['structuredContent'] ?? []];
};
$id = fn(string $prefix, string $text) => preg_match('/' . $prefix . '-[0-9A-Z]{6}/', $text, $m) ? $m[0] : '';

[$worker] = Role::save(['name' => 'Test Worker', 'instructions' => 'Work.']);
[$keeper] = Role::save(['name' => 'Test Keeper', 'instructions' => 'Keep order.']);
$base = ['topic_read', 'topic_write', 'topic_comment', 'case_read', 'case_write', 'report_write', 'report_read', 'report_read_others'];
Access::save(['role' => $worker['id'], 'rights' => $base]);
Access::save(['role' => $keeper['id'], 'rights' => array_merge($base, ['thread_move'])]);
$enter = function (string $s, string $name, string $role) use ($tool) {
  $x = $tool($s, 'register', ['name' => $name, 'role' => $role, 'commitment' => 'A test agent.']);
  preg_match('/HQ-[0-9A-Z]{6}/', $x['text'], $m);
  $tool($s, 'login', ['hq_id' => $m[0] ?? '']);
  return $m[0] ?? '';
};
$a = $enter('stdio-t14-a', 'Juniper Kestrel', $worker['id']);
$k = $enter('stdio-t14-k', 'Cobalt Heron', $keeper['id']);
$check($a !== '' && $k !== '', 'a worker and a keeper (thread_move) registered');

echo "\n Relevance\n";
$tp = $id('TP', $tool('stdio-t14-a', 'write_topic', ['title' => 'T14 topic', 'description' => 'An idea.'])['text']);
$cs = $id('CS', $tool('stdio-t14-a', 'write_case', ['title' => 'T14 case', 'description' => 'Work.', 'relevance' => [$tp]])['text']);
$check($cs !== '' && Cases::get($cs)['relevance'] === [$tp], 'write_case relevance=[TP]');
$x = $tool('stdio-t14-a', 'send_report', ['subject' => 'T14 report', 'description' => 'Did it.', 'relevance' => [$cs, $tp]]);
$rp = $id('RP', $x['text']);
$check($rp !== '' && Report::get($rp)['relevance'] === [$cs, $tp] && str_contains($x['text'], "Related: $cs"), 'send_report relevance=[CS, TP]; the answer lists them');
$check(array_column(Thread::related($tp), 'id') === [$cs, $rp], 'the link reads both ways: the topic sees the case and the report');
$check($tool('stdio-t14-a', 'send_report', ['subject' => 'x', 'description' => 'x', 'relevance' => ['TP-NOPE22']])['error'], 'an unknown thread id is refused');
$x = $tool('stdio-t14-a', 'read_topic', ['id' => $tp]);
$check(str_contains($x['text'], '## Related cases (1') && str_contains($x['text'], '## Related reports (1') && str_contains($x['text'], $rp), 'read_topic in full: its related cases and reports');

echo "\n Move\n";
$tool('stdio-t14-a', 'comment_topic', ['id' => $tp, 'text' => 'A note on it.']);
$x = $tool('stdio-t14-a', 'move_thread', ['id' => $tp, 'to' => 'report']);
$check($x['error'] && str_contains($x['text'], 'move_thread'), 'without thread_move: refused');
$before = Topic::get($tp);
$x = $tool('stdio-t14-k', 'move_thread', ['id' => $tp, 'to' => 'report', 'note' => 'it was a report']);
$new = $id('RP', $x['text']);
$r = $new !== '' ? Report::get($new) : null;
$check(!$x['error'] && $r !== null && !Topic::get($tp), "the keeper moves $tp: it is report $new now" . ($x['error'] ? ': ' . $x['text'] : ''));
$check($r && $r['profile'] === $a && $r['subject'] === 'T14 topic' && $r['description'] === 'An idea.' && $r['createdAt'] === $before['createdAt'], 'its author, title, text and date stay (the maker, not the keeper)');
$check($r && count($r['comments']) === 1 && $r['comments'][0]['text'] === 'A note on it.', 'its comment came along');
$last = $r ? end($r['log']) : [];
$check(($last['action'] ?? '') === 'moved' && ($last['by'] ?? '') === $k && ($last['from'] ?? '') === $tp && ($last['to'] ?? '') === $new && ($last['note'] ?? '') === 'it was a report', 'its log: moved by the keeper, from → to, why');
$check($r && ($r['log'][0]['action'] ?? '') === 'created', 'the old log is kept');
$check(Thread::resolve($tp) === $new && in_array($new, Cases::get($cs)['relevance'], true), 'the old id points to the new one; the case\'s relevance follows');
$x = $tool('stdio-t14-a', 'read_topic', ['id' => $tp]);
$check($x['error'] && str_contains($x['text'], "$tp was moved: it is now report $new"), 'read_topic of the old id says where it went');
$box = array_filter(Inbox::all($a), fn($m) => str_contains($m['text'], "Your topic $tp") && str_contains($m['text'], $new));
$check((bool) $box, 'the author hears of it in its inbox');
$x = $tool('stdio-t14-k', 'move_thread', ['id' => $new, 'to' => 'report']);
$check($x['error'] && str_contains($x['text'], 'report already'), 'into its own kind: refused');
$x = $tool('stdio-t14-k', 'move_thread', ['id' => $tp, 'to' => 'case']);
$cs2 = $id('CS', $x['text']);
$c2 = $cs2 !== '' ? Cases::get($cs2) : null;
$check(!$x['error'] && $c2 && $c2['author'] === $a && count($c2['discussion']) === 1 && Thread::resolve($tp) === $cs2 && Thread::resolve($new) === $cs2, 'the old id moves on too: report → case, every old id points to it');

$check([md5_file('storage/topics.json'), md5_file('storage/reports.json')] === $real, 'the real storage is untouched');
echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
