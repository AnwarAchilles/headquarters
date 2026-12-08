<?php
/** Helpers of the Main-Frame tests (tests/t*.php): a throwaway php -S + Caddy stack next to HQ, plain HTTP, ✓ / ✕ lines. */
chdir(dirname(__DIR__));
require 'vendor/autoload.php';
foreach (glob('core/*.php') as $f) {
  require_once $f;
}

use Headquarters\Caddy;

/** Start one php -S per upstream port and Caddy on $port; returns the process handles [caddy, php…]. */
function t_stack(int $port, array $upstreams, ?array $env = null): array
{
  $procs = [];
  foreach ($upstreams as $p) {
    $procs[] = t_spawn([PHP_BINARY, '-S', "127.0.0.1:$p", '-t', 'dist', 'dist/index.php'], $env);
  }
  $bin = Caddy::bin();
  if (!$bin) {
    fwrite(STDERR, "Caddy is missing: php cast start fetches it\n");
    exit(1);
  }
  $file = sys_get_temp_dir() . "/hq-caddy-$port.json";
  file_put_contents($file, json_encode(Caddy::config($port, $upstreams)));
  array_unshift($procs, t_spawn([$bin, 'run', '--config', $file]));
  foreach (array_merge([$port], $upstreams) as $p) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $p, $e, $s, 0.2); $i++) {
      usleep(100000);
    }
  }
  return $procs;
}

function t_spawn(array $cmd, ?array $env = null)
{
  $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
  return proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $env, ['bypass_shell' => true]);
}

function t_stop(array $procs): void
{
  foreach ($procs as $p) {
    if (is_resource($p)) {
      $pid = proc_get_status($p)['pid'];
      PHP_OS_FAMILY === 'Windows' ? exec("taskkill /F /T /PID $pid 2>NUL") : proc_terminate($p);
      proc_close($p);
    }
  }
}

/** One request: ['code', 'body', 'ms']. */
function t_http(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 60): array
{
  $c = curl_init($url);
  $head = [];
  curl_setopt($c, CURLOPT_HEADERFUNCTION, function ($c, $h) use (&$head) { if (str_contains($h, ':')) { [$k, $v] = explode(':', $h, 2); $head[strtolower(trim($k))] = trim($v); } return strlen($h); });
  curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
    CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json, text/event-stream'], $headers)]);
  if ($body !== null) {
    curl_setopt($c, CURLOPT_POSTFIELDS, $body);
  }
  $t = microtime(true);
  $out = curl_exec($c);
  $r = ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => (string) $out, 'ms' => (int) round((microtime(true) - $t) * 1000), 'headers' => $head];
  curl_close($c);
  return $r;
}

function t_line(bool $ok, string $text): void
{
  echo ($ok ? ' ✓ ' : ' ✕ ') . $text . "\n";
}

function t_done(int $fail): int
{
  echo $fail ? "\n $fail failed\n" : "\n all passed\n";
  return $fail ? 1 : 0;
}
