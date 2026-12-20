<?php
/**
 *   Record (1.4.0): write_record (the right thread_record) takes topics, cases and reports out of their tabs into a record
 *   RC- (a folder: record.json with the agent's Markdown summary + one file per thread, in full); their ids answer where
 *   they are and still count in relevance; restore_record brings them back with the same ids. MCP in process on a copy.
 *   php tests/t15-record.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Cases;
use Headquarters\Inbox;
use Headquarters\Mcp\Server;
use Headquarters\Record;
use Headquarters\Report;
use Headquarters\Role;
use Headquarters\Thread;
use Headquarters\Topic;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t15-' . getmypid();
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
Access::save(['role' => $keeper['id'], 'rights' => array_merge($base, ['thread_record', 'thread_move'])]);
$enter = function (string $s, string $name, string $role) use ($tool) {
  $x = $tool($s, 'register', ['name' => $name, 'role' => $role, 'commitment' => 'A test agent.']);
  preg_match('/HQ-[0-9A-Z]{6}/', $x['text'], $m);
  $tool($s, 'login', ['hq_id' => $m[0] ?? '']);
  return $m[0] ?? '';
};
$a = $enter('stdio-t15-a', 'Juniper Kestrel', $worker['id']);
$k = $enter('stdio-t15-k', 'Cobalt Heron', $keeper['id']);
$check($a !== '' && $k !== '', 'a worker and a keeper (thread_record) registered');

$tp = $id('TP', $tool('stdio-t15-a', 'write_topic', ['title' => 'T15 topic', 'description' => 'An idea.'])['text']);
$cs = $id('CS', $tool('stdio-t15-a', 'write_case', ['title' => 'T15 case', 'description' => 'Work.', 'relevance' => [$tp]])['text']);
$rp = $id('RP', $tool('stdio-t15-a', 'send_report', ['subject' => 'T15 report', 'description' => 'Did it.', 'relevance' => [$cs]])['text']);
$tool('stdio-t15-a', 'comment_topic', ['id' => $tp, 'text' => 'A note on it.']);
$other = $id('TP', $tool('stdio-t15-a', 'write_topic', ['title' => 'T15 other', 'description' => 'Stays.', 'relevance' => [$tp]])['text']);
$before = Topic::get($tp);

echo "\n Record\n";
$x = $tool('stdio-t15-a', 'write_record', ['ids' => [$tp], 'title' => 'x', 'summary' => 'x']);
$check($x['error'] && str_contains($x['text'], 'write_record'), 'without thread_record: refused');
$x = $tool('stdio-t15-k', 'write_record', ['ids' => [$tp], 'title' => 'T15 record']);
$check($x['error'] && str_contains($x['text'], 'summary'), 'a new record needs the summary (the agent compacts the context)');
$x = $tool('stdio-t15-k', 'write_record', ['ids' => [$cs], 'with_related' => true, 'title' => 'T15 record', 'summary' => "## What\nThe T15 work, done."]);
$rc = $id('RC', $x['text']);
$r = $rc !== '' ? Record::get($rc) : null;
$ids = $r ? array_column($r['items'], 'id') : [];
sort($ids);
$want = [$cs, $rp, $tp];
sort($want);
$check(!$x['error'] && $ids === $want, "record $rc holds the case and its related topic + report" . ($x['error'] ? ': ' . $x['text'] : ''));
$check(!Topic::get($tp) && !Cases::get($cs) && !Report::get($rp) && Topic::get($other), 'they left their tabs; the other topic stays');
$check(is_file("$tmp/records/$rc/record.json") && is_file("$tmp/records/$rc/$tp.json") && is_file("$tmp/records/$rc/$rp.json"), 'a folder: record.json + one file per thread');
$p = Record::item($rc, $tp);
$check($p && $p['author'] === $a && $p['createdAt'] === $before['createdAt'] && count($p['discussion']) === 1 && (end($p['log'])['action'] ?? '') === 'recorded', 'kept in full: author, date, comment, log (recorded)');
$check(Thread::index()[$tp]['record'] === $rc && in_array($tp, array_column(Thread::related($other), 'id'), true), 'its id still counts in relevance');
$x = $tool('stdio-t15-a', 'read_topic', ['id' => $tp]);
$check($x['error'] && str_contains($x['text'], "is in record $rc"), 'read_topic of it says which record');
$x = $tool('stdio-t15-k', 'read_record', ['id' => $rc]);
$check(!$x['error'] && str_contains($x['text'], 'The T15 work, done.') && str_contains($x['text'], $rp), 'read_record: the summary and what is in it');
$x = $tool('stdio-t15-k', 'read_record', ['id' => $rc, 'item' => $tp]);
$check(!$x['error'] && str_contains($x['text'], 'An idea.') && str_contains($x['text'], 'A note on it.') && str_contains($x['text'], 'Juniper Kestrel'), 'read_record item: one thread in full');
$check(!$tool('stdio-t15-k', 'read_record', ['id' => $tp])['error'], 'read_record of a thread id opens its record');
$check($tool('stdio-t15-k', 'move_thread', ['id' => $tp, 'to' => 'report'])['error'], 'a recorded thread is not moved');
$check((bool) array_filter(Inbox::all($a), fn($m) => str_contains($m['text'], "put in record $rc")), 'the author hears of it');
$x = $tool('stdio-t15-k', 'write_record', ['id' => $rc, 'ids' => [$other], 'summary' => "## What\nAll of T15."]);
$check(!$x['error'] && count(Record::get($rc)['items']) === 4 && Record::get($rc)['summary'] === "## What\nAll of T15.", 'add to a record and change its summary');

echo "\n Restore\n";
$x = $tool('stdio-t15-k', 'restore_record', ['id' => $rc, 'ids' => [$tp]]);
$t = Topic::get($tp);
$check(!$x['error'] && $t && $t['author'] === $a && count($t['discussion']) === 1 && (end($t['log'])['action'] ?? '') === 'restored' && !is_file("$tmp/records/$rc/$tp.json"), 'one back to its tab: the same id, as it was');
$x = $tool('stdio-t15-k', 'restore_record', ['id' => $rc]);
$check(!$x['error'] && Cases::get($cs) && Report::get($rp) && Topic::get($other) && !is_dir("$tmp/records/$rc") && !Record::get($rc), 'all back: the record is gone');
$check(in_array($tp, Cases::get($cs)['relevance'], true) && !isset(Thread::index()[$cs]['record']), 'relevance as it was');

$check([md5_file('storage/topics.json'), md5_file('storage/reports.json')] === $real, 'the real storage is untouched');
echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
