<?php
/**
 *   php cast demo: seeds an EMPTY HQ_STORAGE with demo data (agents with photos, threads in every state, a record, desk
 *   boxes, inbox, bulletin, a GitHub board); refuses the live storage/, no HQ_STORAGE, and a folder with files (without
 *   --force). Every store it writes must parse. Runs the real command in a child process.
 *   php tests/t16-demo.php
 */
require __DIR__ . '/lib.php';

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$root = dirname(__DIR__);
$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/hq-t16-' . getmypid();
$live = [];
foreach (['topics.json', 'reports.json', 'labels.json', 'bulletin.json'] as $f) {
  $live[$f] = is_file("$root/storage/$f") ? md5_file("$root/storage/$f") : '';
}
$cast = function (?string $storage, string $args = '') use ($root) {
  $env = getenv();
  unset($env['HQ_STORAGE']);
  if ($storage !== null) {
    $env['HQ_STORAGE'] = $storage;
  }
  $p = proc_open(PHP_BINARY . " cast demo $args", [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
  $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
  $code = proc_close($p);
  return [$code, preg_replace('~\e\[[0-9;]*m~', '', $out)];
};

[$code, $out] = $cast(null);
$check($code !== 0 && str_contains($out, 'Set HQ_STORAGE'), 'no HQ_STORAGE: refused');
[$code, $out] = $cast("$root/storage");
$check($code !== 0 && str_contains($out, 'live storage'), 'HQ_STORAGE = the live storage/: refused');

[$code, $out] = $cast($tmp);
$check($code === 0 && str_contains($out, 'is ready'), 'an empty folder: seeded' . ($code ? ': ' . trim($out) : ''));
$bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS));
$n = 0;
foreach ($it as $f) {
  if ($f->isFile() && str_ends_with($f->getFilename(), '.json')) {
    $n++;
    if (!is_array(json_decode((string) file_get_contents($f->getPathname()), true))) {
      $bad[] = $f->getPathname();
    }
  }
}
$check($n > 10 && !$bad, "every store parses ($n JSON files)" . ($bad ? ': ' . implode(', ', $bad) : ''));

// read it back through the models, as the dashboard does
putenv("HQ_STORAGE=$tmp");
$profiles = Headquarters\Profile::all();
$check(count($profiles) === 4 && count(array_filter($profiles, fn($p) => !$p['active'])) === 1, 'four agents, one blocked');
$check(!array_filter($profiles, fn($p) => !str_starts_with($p['photo'], '/assets/demo/') || !is_file("$root/dist" . explode('?', $p['photo'])[0])), 'each has its portrait (a file in the repo)');
$states = array_count_values(array_merge(array_column(Headquarters\Topic::all(Headquarters\Topic::OWNER), 'state'), array_column(Headquarters\Cases::all(), 'state'), array_column(Headquarters\Report::all(), 'state')));
$check(($states['draft'] ?? 0) && ($states['open'] ?? 0) && ($states['done'] ?? 0), 'threads in every state: ' . json_encode($states));
$check(count(Headquarters\Record::all()) === 1 && count(Headquarters\Record::all()[0]['items']) === 2, 'one record with two threads');
$check(count(Headquarters\Board::read()['items']) === 3, 'a cached GitHub board');

[$code, $out] = $cast($tmp);
$check($code !== 0 && str_contains($out, 'not empty'), 'again on the same folder: refused');
[$code, $out] = $cast($tmp, '--force');
$check($code === 0 && count(glob("$tmp/records/RC-*")) === 1, '--force: cleared and seeded again (still one record)');

$same = true;
foreach ($live as $f => $md5) {
  $same = $same && (is_file("$root/storage/$f") ? md5_file("$root/storage/$f") : '') === $md5;
}
$check($same, 'the live storage is untouched');
echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
