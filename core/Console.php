<?php

namespace Headquarters;

/**
 * Console
 *
 * What `php cast start` and its windows say, in Setup → Console, and a few safe cast commands run from there.
 *
 *   storage/console.log            every line of start, the server (php -S), the proxy (Caddy) and the tunnel
 *                                  (cloudflared): "<time> <part> | <line>", secrets taken out before it is written,
 *                                  the server's routine request lines left out; past MAX bytes it rolls to console.1.log
 *   storage/console/CR-XXXXXX.json  one run of an allowed command {id, name, args, by, startedAt, endedAt, code, state}
 *   storage/console/CR-XXXXXX.log   its output
 *
 * A run: only a name of ALLOW (never a free command line), an argument array (no shell), one at a time, at most
 * TIMEOUT seconds (then killed), owner only and only from this machine (Auth::isLocal: never through the tunnel), each
 * in Activity. It runs detached (`php cast console-run <id>`), so the request answers at once and the page polls.
 * Nothing here restarts HQ: it runs under `start`, and a restart from inside would cut the request that asked for it.
 */
class Console
{
  public const MAX = 524288;
  public const TIMEOUT = 120;

  /** name => [the cast arguments, what it does]. Nothing that writes settings, starts or stops HQ, or asks a question. */
  public const ALLOW = [
    'doctor' => [['doctor'], 'Check the setup: ports, Caddy, tunnel, DNS, password'],
    'build' => [['build'], 'Build the dashboard (src → dist)'],
    'lint' => [['lint'], 'Check the PHP files'],
    'roles' => [['roles'], 'The roles and the agents'],
    'wake-doctor' => [['wake', '--doctor'], 'Find the chat windows for Wake'],
  ];

  public static function file(): string
  {
    return Headquarters::storage() . '/console.log';
  }

  private static function runs(): string
  {
    return Headquarters::storage('console');
  }

  /* ---------- secrets out ---------- */

  /** The text with secrets replaced: the values in .echoes, tokens and passwords by their look. */
  public static function redact(string $text): string
  {
    static $known = null;
    if ($known === null) {
      $known = [];
      $all = Echoes::all();
      array_walk_recursive($all, function ($v) use (&$known) {
        if (is_string($v) && strlen($v) >= 12 && !preg_match('~^(https?://\S+|[0-9.:]+|[a-z0-9.-]+\.[a-z]{2,}|[A-Za-z]:[\\\\/].*|/.*)$~', $v)) {
          $known[] = $v;
        }
      });
      usort($known, fn($a, $b) => strlen($b) - strlen($a));
    }
    if ($known) {
      $text = str_replace($known, '[secret]', $text);
    }
    return (string) preg_replace([
      '~\b(gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})~',
      '~\b(Bearer|Basic|token|vapid t=)\s*[A-Za-z0-9._+/=-]{12,}~i',
      '~\b(password|passwd|secret|token|api[_-]?key|client_secret)(["\']?\s*[:=]\s*["\']?)[^\s"\',;&]+~i',
      '~(eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]+)~',
      '~-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----~',
    ], ['[secret]', '$1 [secret]', '$1$2[secret]', '[secret]', '[secret]'], $text);
  }

  /* ---------- the log ---------- */

  /** Add what a part said (start, server, proxy, tunnel): line by line, colors and secrets out. */
  public static function add(string $part, string $text): void
  {
    $text = preg_replace('~\e\[[0-9;?]*[A-Za-z]|\{\{[a-z0-9-]+\}\}~i', '', str_replace("\r\n", "\n", $text));
    $out = '';
    foreach (explode("\n", (string) $text) as $line) {
      $line = rtrim($line);
      // php -S says Accepted / Closing and a 2xx/304 for every poll: only the rest is worth reading
      if ($line === '' || ($part === 'server' && preg_match('~(Accepted|Closing|Closed without sending a request.*)$|\[(200|204|206|304)\]: (GET|POST|HEAD|OPTIONS|DELETE|PUT) ~', $line))) {
        continue;
      }
      $out .= date('Y-m-d H:i:s') . " $part | " . self::redact(Headquarters::cut($line, 2000)) . "\n";
    }
    if ($out === '') {
      return;
    }
    $file = self::file();
    clearstatcache(true, $file);
    if (is_file($file) && filesize($file) > self::MAX) {
      @rename($file, Headquarters::storage() . '/console.1.log');
    }
    @file_put_contents($file, $out, FILE_APPEND | LOCK_EX);
  }

  /** The log from byte $since: {text, next, reset (the log rolled or was cleared: start again)}; at most 200 KB a read. */
  public static function read(int $since = 0, int $max = 204800): array
  {
    $file = self::file();
    clearstatcache(true, $file);
    $size = is_file($file) ? filesize($file) : 0;
    $reset = $since > $size;
    $from = $reset ? 0 : max(0, $since);
    $tail = $from === 0 && $size > $max; // a first look at a long log: its tail
    if ($tail) {
      $from = $size - $max;
    }
    $raw = '';
    if ($size > $from && ($h = @fopen($file, 'rb'))) {
      fseek($h, $from);
      $raw = (string) fread($h, min($max, $size - $from));
      fclose($h);
    }
    $text = $tail ? substr($raw, (int) strpos($raw, "\n") + 1) : $raw; // from a whole line
    return ['text' => $text, 'next' => $from + strlen($raw), 'reset' => $reset];
  }
  public static function clear(): void
  {
    @unlink(self::file());
    @unlink(Headquarters::storage() . '/console.1.log');
  }

  /** Run a command, its output going through here: the terminal sees it as before, the log gets it too (start's windows). */
  public static function tee(string $part, string $command): int
  {
    $p = proc_open($command . ' 2>&1', [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
      self::add($part, "could not start: $command");
      return 1;
    }
    while (($line = fgets($pipes[1])) !== false) {
      echo $line;
      self::add($part, $line);
    }
    fclose($pipes[1]);
    return proc_close($p);
  }

  /* ---------- the parts ---------- */

  /** What runs now: the dashboard port, Caddy, its php -S workers, the tunnel; and the addresses. */
  public static function status(): array
  {
    $port = (int) (Echoes::get('server.port') ?: 8081);
    $up = fn(int $p) => MainFrame::listening($p);
    $domain = (string) (Echoes::get('server.hostname') ?: '');
    $log = self::read(0, 65536)['text'];
    preg_match_all('~https://[a-z0-9-]+\.trycloudflare\.com~', $log, $quick);
    $tunnelLines = preg_match_all('~^\S+ \S+ tunnel \| ~m', $log);
    $connected = (bool) preg_match('~tunnel \| .*(Registered tunnel connection|Your quick Tunnel has been created)~', $log);
    $workers = array_map(fn($p) => ['port' => $p, 'up' => $up($p)], Caddy::upstreams() ?? []);
    $public = $domain !== '' ? "https://$domain" : (end($quick[0]) ?: '');
    return [
      'parts' => [
        ['name' => 'Dashboard', 'up' => $up($port), 'detail' => "http://127.0.0.1:$port"],
        ['name' => 'Caddy', 'up' => Caddy::running(), 'detail' => Caddy::running() ? 'in front of ' . count($workers) . ' php -S' : 'not running (one php -S alone)'],
        ['name' => 'php -S', 'up' => $workers ? !in_array(false, array_column($workers, 'up'), true) : $up($port), 'detail' => $workers ? implode(', ', array_map(fn($w) => $w['port'] . ($w['up'] ? '' : ' (down)'), $workers)) : "port $port"],
        ['name' => 'Tunnel', 'up' => $tunnelLines ? $connected : null, 'detail' => $tunnelLines ? ($connected ? 'connected' : 'started, not connected yet') : 'not started (local only)'],
      ],
      'urls' => array_values(array_filter([
        ['label' => 'Dashboard', 'url' => "http://127.0.0.1:$port"],
        ['label' => 'MCP (this computer)', 'url' => "http://127.0.0.1:$port/mcp"],
        $public !== '' ? ['label' => 'MCP (public)', 'url' => "$public/mcp"] : null,
      ])),
      'allow' => array_map(fn($k, $v) => ['name' => $k, 'command' => 'php cast ' . implode(' ', $v[0]), 'about' => $v[1]], array_keys(self::ALLOW), self::ALLOW),
    ];
  }

  /* ---------- runs ---------- */

  public static function get(string $id): ?array
  {
    if (!preg_match('~^CR-[A-Z0-9]{6}$~', $id) || !is_file($f = self::runs() . "/$id.json")) {
      return null;
    }
    $r = json_decode((string) file_get_contents($f), true);
    return is_array($r) ? $r : null;
  }

  private static function save(array $r): void
  {
    Headquarters::put(self::runs() . "/{$r['id']}.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  }

  /** The last runs, newest first. */
  public static function recent(int $n = 10): array
  {
    $list = array_filter(array_map(fn($f) => self::get(basename($f, '.json')), glob(self::runs() . '/CR-*.json') ?: []));
    usort($list, fn($a, $b) => strcmp($b['startedAt'], $a['startedAt']));
    // keep the folder small: the 30 newest
    foreach (array_slice($list, 30) as $old) {
      @unlink(self::runs() . "/{$old['id']}.json");
      @unlink(self::runs() . "/{$old['id']}.log");
    }
    return array_slice($list, 0, $n);
  }

  /** Start an allowed command as $by. Returns [the run, error]. */
  public static function run(string $name, string $by = Topic::OWNER): array
  {
    if (!isset(self::ALLOW[$name])) {
      return [null, "Not an allowed command: \"$name\". Allowed: " . implode(', ', array_keys(self::ALLOW)) . '.'];
    }
    foreach (self::recent(30) as $r) {
      if ($r['state'] === 'running' && strtotime($r['startedAt']) > time() - self::TIMEOUT - 10) {
        return [null, "{$r['id']} ({$r['name']}) still runs: one at a time."];
      }
    }
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $id = 'CR-' . implode('', array_map(fn() => $chars[random_int(0, 31)], range(1, 6)));
    $r = ['id' => $id, 'name' => $name, 'args' => self::ALLOW[$name][0], 'by' => $by, 'startedAt' => date('c'), 'endedAt' => '', 'code' => null, 'state' => 'running'];
    self::save($r);
    file_put_contents(self::runs() . "/$id.log", '');
    $pid = self::detach([Headquarters::path('cast'), 'console-run', "--id=$id"]);
    if (!$pid) {
      $r['state'] = 'failed';
      $r['endedAt'] = date('c');
      self::save($r);
      return [null, 'Could not start the command.'];
    }
    Activity::add('ran', 'console', $id, "php cast " . implode(' ', $r['args']), [], ['name' => $name]);
    return [$r, ''];
  }

  /** Start `php <args>` detached in this folder (it outlives the request; no window); its pid. */
  private static function detach(array $args): int
  {
    $env = getenv('HQ_STORAGE') ? ['HQ_STORAGE' => getenv('HQ_STORAGE')] : [];
    $root = Headquarters::path('');
    if (PHP_OS_FAMILY === 'Windows') {
      $list = implode(',', array_map(fn($a) => "'" . str_replace("'", "''", $a) . "'", $args));
      $set = $env ? "\$env:HQ_STORAGE='" . str_replace("'", "''", $env['HQ_STORAGE']) . "'; " : '';
      $ps = $set . '(Start-Process -FilePath ' . "'" . str_replace("'", "''", PHP_BINARY) . "'" . " -ArgumentList $list -WorkingDirectory '" . str_replace("'", "''", $root) . "' -WindowStyle Hidden -PassThru).Id";
      return (int) trim((string) shell_exec('powershell -NoProfile -NonInteractive -Command ' . escapeshellarg($ps)));
    }
    $set = $env ? 'HQ_STORAGE=' . escapeshellarg($env['HQ_STORAGE']) . ' ' : '';
    return (int) trim((string) shell_exec('cd ' . escapeshellarg($root) . ' && ' . $set . 'nohup ' . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' > /dev/null 2>&1 & echo $!'));
  }

  /**
   * Run a command (an argument array, no shell) with its output in $log (stderr too, or in $errors), killed after $timeout seconds.
   * Returns the exit code, or null when it was killed.
   */
  public static function exec(array $command, string $log, int $timeout = self::TIMEOUT, string $errors = ''): ?int
  {
    // $errors: stderr in a file of its own (core/Snapshot.php: the DOM on stdout, the console on stderr)
    $p = proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $errors !== '' ? $errors : $log, 'a']], $pipes, Headquarters::path(''));
    if (!is_resource($p)) {
      return 1;
    }
    $end = microtime(true) + $timeout;
    do {
      $s = proc_get_status($p);
      if (!$s['running']) {
        proc_close($p);
        return (int) $s['exitcode'];
      }
      usleep(100000);
    } while (microtime(true) < $end);
    // past the time: the whole tree goes (on Windows proc_terminate leaves the children)
    if (PHP_OS_FAMILY === 'Windows') {
      shell_exec('taskkill /F /T /PID ' . (int) $s['pid'] . ' 2>NUL');
    }
    proc_terminate($p, 9);
    proc_close($p);
    return null;
  }

  /** The detached side of run (`php cast console-run <id>`). */
  public static function work(string $id): void
  {
    $r = self::get($id);
    if (!$r || $r['state'] !== 'running' || !isset(self::ALLOW[$r['name']])) {
      return;
    }
    $log = self::runs() . "/$id.log";
    $code = self::exec(array_merge([PHP_BINARY, Headquarters::path('cast')], self::ALLOW[$r['name']][0]), $log);
    $r['code'] = $code;
    $r['state'] = $code === null ? 'timeout' : ($code === 0 ? 'done' : 'failed');
    $r['endedAt'] = date('c');
    if ($code === null) {
      file_put_contents($log, "\n[stopped after " . self::TIMEOUT . " s]\n", FILE_APPEND);
    }
    self::save($r);
  }

  /** A run with its output from byte $since (colors and secrets out). */
  public static function output(string $id, int $since = 0): ?array
  {
    $r = self::get($id);
    if (!$r) {
      return null;
    }
    $log = self::runs() . "/$id.log";
    clearstatcache(true, $log);
    $size = is_file($log) ? filesize($log) : 0;
    $text = $size > $since ? (string) file_get_contents($log, false, null, max(0, $since), 204800) : '';
    $clean = self::redact((string) preg_replace('~\e\[[0-9;?]*[A-Za-z]~', '', $text));
    return $r + ['text' => $clean, 'next' => max(0, $since) + strlen($text)];
  }
}
