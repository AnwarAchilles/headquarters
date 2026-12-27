<?php
/**
 *   Labels on every thread: topics and cases had them; reports (send_report labels, read_reports label) and records
 *   (write_record labels, read_record label) take them too: by id or name, an unknown one is refused, [] takes them off.
 *   MCP in process on a copy of storage/.
 *   php tests/t20-labels.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Label;
use Headquarters\Mcp\Server;
use Headquarters\Record;
use Headquarters\Report;
use Headquarters\Role;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t20-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = [@md5_file('storage/reports.json'), @md5_file('storage/labels.json')];
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
echo " storage copy $tmp\n\n";

$n = 0;
$tool = function (string $session, string $name, array $args) use (&$n) {
  $out = json_decode((string) Server::handleJson(json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]]), $session, 'stdio'), true);
  $r = $out['result'] ?? [];
  return ['error' => (bool) ($r['isError'] ?? isset($out['error'])), 'text' => implode("\n", array_map(fn($c) => (string) ($c['text'] ?? ''), (array) ($r['content'] ?? []))) . ($out['error']['message'] ?? '')];
};
$id = fn(string $prefix, string $text) => preg_match('/' . $prefix . '-[0-9A-Z]{6}/', $text, $m) ? $m[0] : '';

[$keeper] = Role::save(['name' => 'Test Labeller', 'instructions' => 'Label.']);
Access::save(['role' => $keeper['id'], 'rights' => ['topic_read', 'topic_write', 'report_write', 'report_read', 'report_read_others', 'thread_record']]);
$x = $tool('stdio-t20', 'register', ['name' => 'Quill Marlowe', 'role' => $keeper['id'], 'commitment' => 'A test agent.']);
$me = $id('HQ', $x['text']);
$tool('stdio-t20', 'login', ['hq_id' => $me]);
[$bug] = Label::save(['name' => 'T20 Bug', 'color' => '#ff5555']);
[$idea] = Label::save(['name' => 'T20 Idea', 'color' => '#55ff55']);

echo " Report\n";
$x = $tool('stdio-t20', 'send_report', ['subject' => 'T20 report', 'description' => 'Labelled.', 'labels' => ['T20 Bug', $idea['id']], 'state' => 'draft']);
$rp = $id('RP', $x['text']);
$check(!$x['error'] && Report::get($rp)['labels'] === [$bug['id'], $idea['id']], 'send_report labels: by name and by id');
$x = $tool('stdio-t20', 'send_report', ['subject' => 'T20 bad', 'description' => 'x', 'labels' => ['No Such Label']]);
$check($x['error'] && str_contains($x['text'], 'Not a label'), 'an unknown label is refused');
$x = $tool('stdio-t20', 'send_report', ['id' => $rp, 'labels' => [$bug['id']], 'state' => 'open']);
$check(!$x['error'] && Report::get($rp)['labels'] === [$bug['id']], 'its own draft: labels changed, then sent');
$x = $tool('stdio-t20', 'read_reports', ['label' => 'T20 Bug']);
$check(!$x['error'] && str_contains($x['text'], $rp) && str_contains($x['text'], 'labels: ' . $bug['id']), 'read_reports label: filters and shows them');
$x = $tool('stdio-t20', 'read_reports', ['label' => 'T20 Idea']);
$check(!str_contains($x['text'], $rp), 'read_reports label: another label leaves it out');
[$r] = Report::save(['id' => $rp, 'labels' => []]);
$check($r && $r['labels'] === [], 'an empty list takes them off (the dashboard, api/report)');

echo "\n Record\n";
$x = $tool('stdio-t20', 'write_topic', ['title' => 'T20 topic', 'body' => 'To record.']);
$tp = $id('TP', $x['text']);
$x = $tool('stdio-t20', 'write_record', ['ids' => [$tp], 'title' => 'T20 record', 'summary' => 'Done.', 'labels' => ['T20 Idea']]);
$rc = $id('RC', $x['text']);
$check(!$x['error'] && Record::get($rc)['labels'] === [$idea['id']], 'write_record labels');
$x = $tool('stdio-t20', 'write_record', ['id' => $rc, 'summary' => 'Done again.']);
$check(!$x['error'] && Record::get($rc)['labels'] === [$idea['id']], 'no labels given: they stay');
$x = $tool('stdio-t20', 'write_record', ['id' => $rc, 'labels' => ['Nope']]);
$check($x['error'] && Record::get($rc)['labels'] === [$idea['id']], 'an unknown label is refused, nothing changes');
$x = $tool('stdio-t20', 'read_record', ['label' => 'T20 Idea']);
$check(!$x['error'] && str_contains($x['text'], $rc), 'read_record label: filters the list');
$x = $tool('stdio-t20', 'read_record', ['label' => 'T20 Bug']);
$check(!str_contains($x['text'], $rc), 'read_record label: another label leaves it out');
[$r] = Record::write($rc, [], '', '', 'OWNER', false, []);
$check($r && Record::get($rc)['labels'] === [] && in_array('labels', end($r['log'])['fields'] ?? [], true), 'an empty list takes them off, the log says so');

$check([@md5_file('storage/reports.json'), @md5_file('storage/labels.json')] === $real, 'the real storage is untouched');
echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
