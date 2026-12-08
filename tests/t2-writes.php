<?php
/**
 * T2 — parallel writes: several processes write the same stores at once, as several php -S behind Caddy will.
 *   a) Log::add (locked read-change-write): every line must be there.
 *   b) Headquarters::put (temp + rename) while others read: a reader never sees half a file.
 * Works on copies in a temp folder (HQ_STORAGE), never on storage/.
 *   php tests/t2-writes.php
 */
require __DIR__ . '/lib.php';

$dir = sys_get_temp_dir() . '/hq-t2-' . getmypid();
@mkdir($dir);
$fail = 0;

if (($argv[1] ?? '') === 'child') {
  // one writer process: $argv[2] = which test, $argv[3] = its number
  putenv("HQ_STORAGE={$argv[4]}");
  $n = (int) $argv[3];
  if ($argv[2] === 'log') {
    for ($i = 0; $i < 25; $i++) {
      Headquarters\Log::add(['session' => "w$n", 'tool' => "t$i", 'method' => 'tools/call']);
    }
  } else {
    $bad = 0;
    $file = "{$argv[4]}/put.json";
    for ($i = 0; $i < 200; $i++) {
      if ($n % 2) {
        $json = json_encode(['by' => $n, 'i' => $i, 'pad' => str_repeat('x', 20000)]);
        $argv[2] === 'raw' ? file_put_contents($file, $json, LOCK_EX) : Headquarters\Headquarters::put($file, $json);
      } else {
        $data = json_decode((string) @file_get_contents($file), true);
        $bad += is_array($data) ? 0 : 1;
      }
    }
    echo $bad;
  }
  exit;
}

echo " storage for the test: $dir
";
$run = function (string $test, int $count) use ($dir) {
  $procs = [];
  for ($n = 0; $n < $count; $n++) {
    $procs[$n] = proc_open([PHP_BINARY, __FILE__, 'child', $test, (string) $n, $dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$n], null, null, ['bypass_shell' => true]);
  }
  $out = [];
  foreach ($procs as $n => $p) {
    $out[$n] = stream_get_contents($pipes[$n][1]) . stream_get_contents($pipes[$n][2]);
    proc_close($p);
  }
  return $out;
};

// a) 8 processes × 25 lines into one logs.json
$run('log', 8);
$lines = json_decode((string) @file_get_contents("$dir/logs.json"), true);
$count = is_array($lines) ? count($lines) : 0;
t_line($count === 200, "Log::add from 8 processes at once: $count of 200 lines");
$fail += $count === 200 ? 0 : 1;

// b) 4 writers + 4 readers on one file, 200 rounds each
file_put_contents("$dir/put.json", '{}');
$out = $run('put', 8);
$broken = array_sum(array_map('intval', array_filter($out, fn($k) => $k % 2 === 0, ARRAY_FILTER_USE_KEY)));
$final = json_decode((string) file_get_contents("$dir/put.json"), true);
t_line($broken === 0, "Headquarters::put, 4 writers + 4 readers: $broken half-read file(s) in 800 reads");
t_line(is_array($final), 'the file is whole at the end');
$fail += ($broken === 0 ? 0 : 1) + (is_array($final) ? 0 : 1);
$tmp = glob("$dir/*.tmp");
// control: the old write (file_put_contents with LOCK_EX) under the same load: readers do catch half files
file_put_contents("$dir/put.json", '{}');
$raw = array_sum(array_map('intval', array_filter($run('raw', 8), fn($k) => $k % 2 === 0, ARRAY_FILTER_USE_KEY)));
echo " · control, the old write: $raw half-read file(s) in 800 reads
";
t_line(!$tmp, count($tmp) . ' temp file(s) left behind');
$fail += $tmp ? 1 : 0;

array_map('unlink', glob("$dir/*"));
@rmdir($dir);
exit(t_done($fail));
