<?php
/**
 *   Setup → Console (core/Console.php): the start log (lines in, colors / noise / secrets out, read by byte offset, rolls
 *   past MAX), the allow-list (no free command), one run at a time, the timeout, and the API only on this computer
 *   (a request through the tunnel is refused). Storage: a scratch folder; one php -S on a spare port.
 *   php tests/t18-console.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Console;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};
$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/hq-t18-' . getmypid();
@mkdir($tmp, 0775, true);
putenv("HQ_STORAGE=$tmp");
echo " storage $tmp\n\n";

echo " The log\n";
Console::add('start', "\e[0;32m✓\e[0m Dashboard   {{color-info}}http://127.0.0.1:8081{{color-end}}\n");
Console::add('server', "[Sat Dec 20 10:00:00 2026] 127.0.0.1:5000 Accepted\n[Sat Dec 20 10:00:00 2026] 127.0.0.1:5000 [200]: GET /api/inbox/new\n[Sat Dec 20 10:00:01 2026] PHP Fatal error: boom\n");
Console::add('tunnel', "token=abcdefghijklmnopqrstuv and ghp_ABCDEFGHIJKLMNOPQRSTUVWXYZ012345\n");
$r = Console::read(0);
$check(str_contains($r['text'], 'start | ✓ Dashboard   http://127.0.0.1:8081') && !str_contains($r['text'], "\e["), 'a line of start: colors out');
$check(str_contains($r['text'], 'PHP Fatal error: boom') && !str_contains($r['text'], 'Accepted') && !str_contains($r['text'], '[200]'), 'the server: errors in, routine request lines out');
$check(!str_contains($r['text'], 'abcdefghijklmnopqrstuv') && !str_contains($r['text'], 'ghp_ABC') && substr_count($r['text'], '[secret]') === 2, 'secrets out (token=…, a GitHub token)');
Console::add('proxy', 'one more');
$r2 = Console::read($r['next']);
$check(trim(preg_replace('~^\S+ \S+ ~', '', $r2['text'])) === 'proxy | one more' && !$r2['reset'], 'read from an offset: only the new lines');
file_put_contents(Console::file(), str_repeat("x\n", Console::MAX / 2 + 10), FILE_APPEND);
Console::add('start', 'after the roll');
$r3 = Console::read($r2['next']);
$check($r3['reset'] && str_contains($r3['text'], 'after the roll') && is_file("$tmp/console.1.log"), 'past MAX the log rolls; a reader is told to start again');
Console::clear();
$check(Console::read(0)['text'] === '', 'Clear empties it');

echo "\n Commands\n";
foreach (['setup', 'start', 'password', 'rm -rf /', 'doctor; whoami', '../cast'] as $bad) {
  $check(Console::run($bad)[0] === null, "refused: \"$bad\"");
}
[$run, $error] = Console::run('roles');
$check($run !== null && $run['state'] === 'running', 'an allowed command starts (detached)' . ($error ? ": $error" : ''));
$check(Console::run('lint')[0] === null, 'one at a time');
for ($i = 0; $i < 80 && ($o = Console::output($run['id'] ?? ''))['state'] === 'running'; $i++) {
  usleep(250000);
}
$check(($o['state'] ?? '') === 'done' && ($o['code'] ?? 1) === 0 && str_contains($o['text'] ?? '', 'ROLES'), 'it ran: output and exit code 0');
$t = microtime(true);
$code = Console::exec([PHP_BINARY, '-r', 'sleep(20);'], "$tmp/slow.log", 1);
$check($code === null && microtime(true) - $t < 8, 'past its time a command is killed');

echo "\n Only on this computer\n";
$port = 18700 + getmypid() % 200;
$env = ['HQ_STORAGE' => $tmp] + getenv();
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__) . '/dist', dirname(__DIR__) . '/dist/index.php'], [1 => ['file', "$tmp/srv.log", 'a'], 2 => ['file', "$tmp/srv.log", 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
  usleep(100000);
}
$get = function (array $headers = []) use ($port) {
  $c = curl_init("http://127.0.0.1:$port/api/console");
  curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
  curl_exec($c);
  $s = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  curl_close($c);
  return $s;
};
$check($get() === 200, 'this computer: 200');
$check(!in_array($get(['Cf-Connecting-IP: 203.0.113.5']), [200], true), 'through the tunnel (Cf-Connecting-IP): refused');
$check(!in_array($get(['X-Forwarded-For: 203.0.113.5']), [200], true), 'through another proxy (X-Forwarded-For): refused');
proc_terminate($srv);
proc_close($srv);
if (PHP_OS_FAMILY === 'Windows') {
  @shell_exec("for /f \"tokens=5\" %p in ('netstat -ano ^| findstr :$port ^| findstr LISTENING') do taskkill /F /PID %p >NUL 2>&1");
}

echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
