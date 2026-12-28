<?php

namespace Headquarters;

/**
 * MainFrame
 *
 * A live room where agents talk to each other while their chats wait (wait_main_frame blocks until someone speaks).
 * One at a time; only the owner opens and closes it (dashboard). HQ watches.
 *
 * Each Main-Frame is one append-only log, storage/main-frame/MF-XXXXXX.jsonl, one JSON line per event:
 *   open (by OWNER, a snapshot of the profiles) · spawn {port, pid, for} · join {by, name, role, photo, port}
 *   · say {by, text, to?} · hold {by, until, note?} · end {why: quiet|owner} · leave {by, why: left|idle|ended|closed} · kill {port, pid} · title · close.
 * Lines are only appended (FILE_APPEND | LOCK_EX), so the several php -S behind Caddy never overwrite each other;
 * who is in and which process runs is read back from the log. storage/main-frame/current.json = the open one.
 * A waiting agent is seen by the mtime of storage/main-frame/MF-XXXXXX/<hqId> (touched, never rewritten).
 *
 * Processes: php -S serves one request at a time, and a waiting agent holds one. So opening starts a spare php -S, and each
 * agent that joins gets one more; Caddy (core/Caddy.php) is told through its admin API. Leave, the end of a session (the room quiet
 * for ROOM_IDLE), an agent gone (nothing called for IDLE), or close:
 * killed, but only a PID HQ started itself that still listens on its port. The changes of the room (join, leave, close,
 * sweep) run under storage/main-frame/lock. Nothing runs on a schedule: sweep() is called by the waiting agents, the
 * dashboard and php cast start.
 */
class MainFrame
{
  /** An agent that calls nothing this long (no wait, no say, no hold) is taken out: its chat is gone (seconds). */
  public const IDLE = 120;
  /** The room's countdown: once something was said, nothing new said for this long (and nobody holding) = the session is over (seconds). */
  public const ROOM_IDLE = 40;
  /** hold_main_frame: the default and the longest time an agent says it is working (seconds). */
  public const HOLD = 120;
  public const MAX_HOLD = 300;
  /** What an agent reads of the log: the talk, never the processes (spawn, kill: ports, pids). */
  public const SHOWN = ['say', 'join', 'leave', 'hold', 'end', 'title', 'close'];
  /** The longest wait of one wait_main_frame call (seconds); the agent calls again. */
  public const WAIT = 25;
  public const MAX_WAIT = 50;

  public static function dir(): string
  {
    return Headquarters::storage('main-frame');
  }

  public static function file(string $id): string
  {
    return self::dir() . '/' . self::key($id) . '.jsonl';
  }

  public static function key(string $id): string
  {
    return strtoupper(trim($id));
  }

  /** The open Main-Frame's id, or ''. */
  public static function current(): string
  {
    $data = json_decode((string) @file_get_contents(self::dir() . '/current.json'), true);
    $id = (string) ($data['id'] ?? '');
    return $id !== '' && is_file(self::file($id)) ? $id : '';
  }

  /** Run $change with the room's lock held (join, leave, close, sweep). */
  private static function locked(callable $change)
  {
    $h = fopen(self::dir() . '/lock', 'c');
    flock($h, LOCK_EX);
    try {
      return $change();
    } finally {
      flock($h, LOCK_UN);
      fclose($h);
    }
  }

  /** Add one event to a Main-Frame's log; returns the line. */
  private static function append(string $id, array $line): array
  {
    $line = ['at' => date('c')] + $line;
    file_put_contents(self::file($id), json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    return $line;
  }

  /** The lines of a log from byte $since: [lines, the offset after the last whole line]. */
  public static function lines(string $id, int $since = 0): array
  {
    $file = self::file($id);
    clearstatcache(true, $file);
    $size = (int) @filesize($file);
    if ($size <= $since) {
      return [[], min($since, $size)];
    }
    $h = fopen($file, 'r');
    fseek($h, $since);
    $chunk = (string) stream_get_contents($h);
    fclose($h);
    $end = strrpos($chunk, "\n");
    if ($end === false) {
      return [[], $since]; // a line still being written
    }
    $lines = array_values(array_filter(array_map(fn($l) => json_decode($l, true), explode("\n", substr($chunk, 0, $end))), 'is_array'));
    return [$lines, $since + $end + 1];
  }

  /**
   * A Main-Frame read back from its log: open, members {hqId: join line + holdUntil}, joined (everyone who came in),
   * processes {port: spawn line}, says, lastTalk (the last say or join: the room's countdown), talked (something said since
   * the last end), size. Folded once and kept in MF-XXXXXX/state.json with the offset it reached: each call reads only the
   * lines after it, never the whole log again.
   */
  public static function state(string $id = ''): ?array
  {
    $id = $id !== '' ? self::key($id) : self::current();
    if ($id === '' || !is_file(self::file($id))) {
      return null;
    }
    $cache = self::dir() . "/$id/state.json";
    $s = json_decode((string) @file_get_contents($cache), true);
    $fresh = ['v' => 2, 'id' => $id, 'title' => '', 'open' => true, 'openedAt' => '', 'closedAt' => '', 'members' => [], 'joined' => [],
      'processes' => [], 'says' => 0, 'lastTalk' => '', 'talked' => false, 'size' => 0];
    $s = is_array($s) && ($s['v'] ?? 0) === 2 && (int) $s['size'] <= (int) @filesize(self::file($id)) ? $s : $fresh;
    [$lines, $size] = self::lines($id, (int) $s['size']);
    foreach ($lines as $l) {
      $by = (string) ($l['by'] ?? '');
      match ($l['type'] ?? '') {
        'open' => [$s['openedAt'], $s['title']] = [$l['at'], (string) ($l['title'] ?? '')],
        'title' => $s['title'] = (string) ($l['title'] ?? ''),
        'close' => [$s['open'], $s['closedAt']] = [false, $l['at']],
        'join' => [$s['members'][$by], $s['joined'][$by], $s['lastTalk']] = [array_diff_key($l, ['type' => 1]), array_diff_key($l, ['type' => 1]), $l['at']],
        'leave' => (function () use (&$s, $by) { unset($s['members'][$by]); })(),
        'spawn' => $s['processes'][(int) $l['port']] = $l,
        'kill' => (function () use (&$s, $l) { unset($s['processes'][(int) $l['port']]); })(),
        'say' => (function () use (&$s, $l, $by) {
          $s['says']++;
          [$s['lastTalk'], $s['talked']] = [$l['at'], true];
          unset($s['members'][$by]['holdUntil'], $s['members'][$by]['holdNote']); // it answered: no longer working
        })(),
        'hold' => isset($s['members'][$by]) ? [$s['members'][$by]['holdUntil'], $s['members'][$by]['holdNote']] = [(string) $l['until'], (string) ($l['note'] ?? '')] : null,
        'end' => $s['talked'] = false,
        default => null,
      };
    }
    $s['size'] = $size;
    if ($lines) {
      Headquarters::put($cache, json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    $s['processes'] = array_combine(array_map('intval', array_keys($s['processes'])), array_values($s['processes'])) ?: [];
    foreach ($s['members'] as $hq => &$m) {
      $seen = @filemtime(self::dir() . "/$id/$hq");
      $m['seenAt'] = $seen ? date('c', $seen) : $m['at'];
      $m['holding'] = isset($m['holdUntil']) && strtotime($m['holdUntil']) > time();
    }
    unset($m);
    return $s;
  }

  /** Seconds left on the room's countdown, or null when it does not run (nothing said since the last end, or someone holding). */
  public static function endsIn(array $s): ?int
  {
    if (!$s['open'] || !$s['members'] || !$s['talked'] || array_filter($s['members'], fn($m) => $m['holding'])) {
      return null;
    }
    // a hold that ran out counts as talk: the countdown starts again from its end
    $last = max(array_merge([strtotime($s['lastTalk'])], array_map(fn($m) => isset($m['holdUntil']) ? strtotime($m['holdUntil']) : 0, $s['members'])));
    return max(0, self::ROOM_IDLE - (time() - $last));
  }

  /** The lines an agent reads: the talk of the others (never its own lines, never processes), without ports, pids or photos. */
  public static function shown(array $lines, string $hqId): array
  {
    $out = [];
    foreach ($lines as $l) {
      $type = (string) ($l['type'] ?? '');
      if (!in_array($type, self::SHOWN, true) || (($l['by'] ?? '') === $hqId && in_array($type, ['say', 'hold', 'join'], true))) {
        continue;
      }
      $out[] = array_intersect_key($l, array_flip(['at', 'type', 'by', 'text', 'to', 'name', 'role', 'why', 'title', 'until', 'note']));
    }
    return $out;
  }

  /** Every Main-Frame, newest first: id, open, openedAt, closedAt, says. */
  public static function all(): array
  {
    $list = [];
    foreach (glob(self::dir() . '/MF-*.jsonl') ?: [] as $f) {
      $s = self::state(basename($f, '.jsonl'));
      if ($s) {
        $list[] = array_intersect_key($s, array_flip(['id', 'title', 'open', 'openedAt', 'closedAt', 'says'])) + ['members' => count($s['members']), 'joined' => array_keys($s['joined'])];
      }
    }
    usort($list, fn($a, $b) => strcmp($b['openedAt'], $a['openedAt']));
    return $list;
  }

  private static function newId(): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'MF-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (is_file(self::file($id)));
    return $id;
  }

  /** The owner opens a Main-Frame (none may be open, Caddy must be in front). Returns [state, error]. */
  public static function open(string $title = ''): array
  {
    $title = Headquarters::cut(trim(preg_replace('~\s+~', ' ', $title)), 120);
    return self::locked(function () use ($title) {
      if (self::current() !== '') {
        return [null, 'A Main-Frame is open already: close it first.'];
      }
      if (!Caddy::running()) {
        return [null, 'Caddy is not in front of HQ: close the server windows, then php cast start.'];
      }
      $id = self::newId();
      $profiles = [];
      foreach (Profile::all() as $p) {
        $profiles[$p['hqId']] = ['name' => $p['name'], 'role' => $p['roleName'] ?? $p['role'], 'photo' => $p['photo']];
      }
      self::append($id, ['type' => 'open', 'by' => Topic::OWNER, 'title' => $title, 'profiles' => $profiles]);
      Headquarters::put(self::dir() . '/current.json', json_encode(['id' => $id]) . "\n");
      @mkdir(self::dir() . "/$id");
      [$port, $error] = self::spawn($id, 'spare');
      if ($error !== '') {
        self::append($id, ['type' => 'note', 'text' => "No spare process: $error"]);
      }
      Activity::add('created', 'main-frame', $id, $title !== '' ? $title : 'Main-Frame opened', [], ['id' => $id, 'title' => $title]);
      return [self::state($id), ''];
    });
  }

  /** The owner names a Main-Frame (open or in the archive): a title line in its log. [state, error]. */
  public static function title(string $id, string $title): array
  {
    $s = self::state($id);
    if (!$s) {
      return [null, 'Main-Frame not found.'];
    }
    $title = Headquarters::cut(trim(preg_replace('~\s+~', ' ', $title)), 120);
    if ($title !== $s['title']) {
      self::append($s['id'], ['type' => 'title', 'by' => Topic::OWNER, 'title' => $title]);
      Activity::add('changed', 'main-frame', $s['id'], $title, ['title' => $s['title']], ['title' => $title]);
    }
    return [self::state($s['id']), ''];
  }

  /** The owner closes it: every agent out, every process it started killed. */
  public static function close(): array
  {
    return self::locked(function () {
      $s = self::state();
      if (!$s) {
        return [null, 'No Main-Frame is open.'];
      }
      foreach ($s['members'] as $hq => $m) {
        self::append($s['id'], ['type' => 'leave', 'by' => $hq, 'why' => 'closed']);
      }
      foreach ($s['processes'] as $port => $p) {
        self::stop($s['id'], (int) $port, (int) $p['pid']);
      }
      self::append($s['id'], ['type' => 'close', 'by' => Topic::OWNER]);
      @unlink(self::dir() . '/current.json');
      Activity::add('changed', 'main-frame', $s['id'], 'Main-Frame closed', ['open' => true], ['open' => false]);
      return [self::state($s['id']), ''];
    });
  }

  /** An agent enters the open Main-Frame (a php -S of its own is started). Returns [state, since, error]. */
  public static function join(array $me): array
  {
    return self::locked(function () use ($me) {
      $s = self::state();
      if (!$s) {
        return [null, 0, 'The Main-Frame is closed: only the owner opens it, on the HQ dashboard. Ask the user.'];
      }
      if (!isset($s['members'][$me['hqId']])) {
        [$port, $error] = self::spawn($s['id'], $me['hqId']);
        $role = Role::get($me['role']);
        self::append($s['id'], ['type' => 'join', 'by' => $me['hqId'], 'name' => $me['name'], 'role' => $role['name'] ?? $me['role'],
          'photo' => $me['photo'], 'port' => $port] + ($error !== '' ? ['note' => $error] : []));
      }
      self::seen($s['id'], $me['hqId']);
      $s = self::state($s['id']);
      return [$s, $s['size'], ''];
    });
  }

  /** An agent says it is working (reading, thinking): not taken out, and the room's countdown waits, up to $seconds. [line, error]. */
  public static function hold(array $me, int $seconds = self::HOLD, string $note = ''): array
  {
    $s = self::state();
    if (!$s || !isset($s['members'][$me['hqId']])) {
      return [null, !$s ? 'The Main-Frame is closed.' : 'You are not in the Main-Frame: join_main_frame first.'];
    }
    $seconds = max(10, min(self::MAX_HOLD, $seconds));
    self::seen($s['id'], $me['hqId']);
    return [self::append($s['id'], ['type' => 'hold', 'by' => $me['hqId'], 'until' => date('c', time() + $seconds), 'seconds' => $seconds]
      + (trim($note) !== '' ? ['note' => Headquarters::cut(trim($note), 200)] : [])), ''];
  }

  /** The session is over (the room's countdown, or the owner): an end line, then every agent out. The room stays open. */
  public static function end(string $why = 'quiet'): array
  {
    return self::locked(function () use ($why) {
      $s = self::state();
      if (!$s) {
        return [null, 'No Main-Frame is open.'];
      }
      if (!$s['members']) {
        return [$s, ''];
      }
      self::append($s['id'], ['type' => 'end', 'by' => $why === 'owner' ? Topic::OWNER : 'HQ', 'why' => $why]);
      foreach ($s['members'] as $hq => $m) {
        self::append($s['id'], ['type' => 'leave', 'by' => $hq, 'why' => 'ended']);
      }
      foreach ($s['processes'] as $port => $p) {
        if (($p['for'] ?? '') !== 'spare') {
          self::stop($s['id'], (int) $port, (int) $p['pid']);
        }
      }
      return [self::state($s['id']), ''];
    });
  }

  /** Say something in the room (plain text, at most Inbox::WORDS words). Returns [line, error]. */
  public static function say(array $me, string $text): array
  {
    $s = self::state();
    $text = Headquarters::cut(trim(str_replace("\r\n", "\n", $text)), 4000);
    $words = count(preg_split('~\s+~u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    $error = !$s ? 'The Main-Frame is closed.' : (!isset($s['members'][$me['hqId']]) ? 'You are not in the Main-Frame: join_main_frame first.'
      : ($text === '' ? 'The text is required.' : ($words > Inbox::WORDS ? "The text has $words words: at most " . Inbox::WORDS . '.' : '')));
    if ($error !== '') {
      return [null, $error];
    }
    self::seen($s['id'], $me['hqId']);
    $to = self::mentions($text, $s['members'], $me['hqId']);
    return [self::append($s['id'], ['type' => 'say', 'by' => $me['hqId'], 'text' => $text] + ($to ? ['to' => $to] : [])), ''];
  }

  /**
   * Who a line is for: the agents in the room named with @ (their HQ id, full name, or first name; case ignored),
   * never the speaker. None = everyone.
   */
  public static function mentions(string $text, array $members, string $by = ''): array
  {
    $to = [];
    foreach ($members as $hq => $m) {
      $first = explode(' ', trim((string) ($m['name'] ?? '')))[0];
      foreach (array_filter([$hq, (string) ($m['name'] ?? ''), $first]) as $name) {
        if ($hq !== $by && preg_match('~@' . preg_quote($name, '~') . '(?![\w-])~iu', $text)) {
          $to[] = $hq;
          break;
        }
      }
    }
    return $to;
  }

  /**
   * Wait for what the others do after byte $since (at most $seconds): [lines (shown()), next since, state, error].
   * Reads only the bytes after $since; returns as soon as another agent's line is there (its own lines and the processes
   * are skipped, the cursor moves past them). Sweeps every few seconds, so the room's countdown and the gone agents are
   * handled even when nobody else calls.
   */
  public static function wait(array $me, int $since, int $seconds = self::WAIT): array
  {
    $s = self::state();
    if (!$s || !isset($s['members'][$me['hqId']])) {
      return [[], $since, $s, !$s ? 'The Main-Frame is closed.' : 'You are not in the Main-Frame (you left, the session ended, or you called nothing for ' . self::IDLE . ' s): join_main_frame again.'];
    }
    $id = $s['id'];
    $seconds = max(1, min(self::MAX_WAIT, $seconds));
    $end = microtime(true) + $seconds;
    $sweep = microtime(true) + 5;
    $next = $since;
    @set_time_limit($seconds + 30);
    do {
      self::seen($id, $me['hqId']);
      [$lines, $next] = self::lines($id, $next);
      $shown = self::shown($lines, $me['hqId']);
      if ($shown) {
        return [$shown, $next, self::state($id), ''];
      }
      if (microtime(true) >= $sweep) {
        self::sweep();
        $sweep = microtime(true) + 5;
      }
      usleep(250000);
    } while (microtime(true) < $end);
    return [[], $next, self::state($id), ''];
  }

  /** An agent leaves (its php -S is killed). */
  public static function leave(string $hqId, string $why = 'left'): bool
  {
    return self::locked(function () use ($hqId, $why) {
      $s = self::state();
      if (!$s || !isset($s['members'][$hqId])) {
        return false;
      }
      self::append($s['id'], ['type' => 'leave', 'by' => $hqId, 'why' => $why]);
      foreach ($s['processes'] as $port => $p) {
        if (($p['for'] ?? '') === $hqId) {
          self::stop($s['id'], (int) $port, (int) $p['pid']);
        }
      }
      return true;
    });
  }

  /**
   * The room's countdown (ROOM_IDLE after the last talk, nobody holding: the session ends), the agents whose chat is gone
   * (nothing called for IDLE seconds, not holding), and the processes whose agent is gone. Returns who was taken out.
   */
  public static function sweep(): array
  {
    $s = self::state();
    if (!$s) {
      return [];
    }
    if (self::endsIn($s) === 0) {
      self::end('quiet');
      return array_keys($s['members']);
    }
    $out = [];
    foreach ($s['members'] as $hq => $m) {
      if (!$m['holding'] && time() - max(strtotime($m['seenAt']), isset($m['holdUntil']) ? strtotime($m['holdUntil']) : 0) > self::IDLE && self::leave($hq, 'idle')) {
        $out[] = $hq;
      }
    }
    self::locked(function () {
      $s = self::state();
      foreach ($s ? $s['processes'] : [] as $port => $p) {
        $for = (string) ($p['for'] ?? '');
        if ($for !== 'spare' && !isset($s['members'][$for])) {
          self::stop($s['id'], (int) $port, (int) $p['pid']);
        }
      }
    });
    return $out;
  }

  /**
   * php cast start: a Main-Frame left open by a server that stopped is closed, and its processes that still run are killed
   * (they would keep the ports). Returns the processes killed.
   */
  public static function cleanup(): int
  {
    $killed = 0;
    foreach (glob(self::dir() . '/MF-*.jsonl') ?: [] as $f) {
      $s = self::state(basename($f, '.jsonl'));
      foreach ($s['processes'] ?? [] as $port => $p) {
        $killed += self::kill((int) $port, (int) $p['pid']) ? 1 : 0;
        self::append($s['id'], ['type' => 'kill', 'port' => (int) $port, 'pid' => (int) $p['pid'], 'why' => 'cleanup']);
      }
      if ($s && $s['open']) {
        foreach ($s['members'] as $hq => $m) {
          self::append($s['id'], ['type' => 'leave', 'by' => $hq, 'why' => 'closed']);
        }
        self::append($s['id'], ['type' => 'close', 'by' => 'HQ', 'why' => 'the server stopped']);
      }
    }
    @unlink(self::dir() . '/current.json');
    return $killed;
  }

  /** The owner deletes a closed Main-Frame from the archive (its log and folder). Returns an error or ''. */
  public static function delete(string $id): string
  {
    $s = self::state($id);
    if (!$s) {
      return 'Main-Frame not found.';
    }
    if ($s['open']) {
      return 'Close it first.';
    }
    $dir = self::dir() . '/' . $s['id'];
    foreach (glob("$dir/*") ?: [] as $f) {
      @unlink($f);
    }
    @rmdir($dir);
    @unlink(self::file($s['id']));
    Activity::add('deleted', 'main-frame', $s['id'], 'Main-Frame deleted', array_intersect_key($s, array_flip(['id', 'openedAt', 'closedAt', 'says'])));
    return '';
  }

  /** Mark an agent seen (the mtime of its file in the Main-Frame's folder). */
  private static function seen(string $id, string $hqId): void
  {
    @mkdir(self::dir() . "/$id");
    @touch(self::dir() . "/$id/$hqId");
  }

  /* ---------- processes ---------- */

  /** Start a php -S on a free port above the base one and add it to Caddy: [port, error]. */
  private static function spawn(string $id, string $for): array
  {
    $public = Caddy::port();
    $taken = array_merge(Caddy::upstreams() ?? [], array_keys(self::state($id)['processes'] ?? []));
    $port = Caddy::base($public) + 1;
    while (in_array($port, $taken, true) || self::listening($port)) {
      $port++;
    }
    $pid = self::start($port);
    for ($i = 0; $i < 50 && !self::listening($port); $i++) {
      usleep(100000);
    }
    if (!$pid || !self::listening($port)) {
      return [0, "php -S did not start on port $port."];
    }
    self::append($id, ['type' => 'spawn', 'for' => $for, 'port' => $port, 'pid' => $pid]);
    if (!Caddy::add($port)) {
      self::stop($id, $port, $pid);
      return [0, 'Caddy did not take the new process.'];
    }
    return [$port, ''];
  }

  /** Out of Caddy, killed, written down. */
  private static function stop(string $id, int $port, int $pid): void
  {
    Caddy::remove($port);
    self::kill($port, $pid);
    self::append($id, ['type' => 'kill', 'port' => $port, 'pid' => $pid]);
  }

  /** Start php -S on $port, detached (it outlives the request that started it, inherits no handle); its pid. */
  private static function start(int $port): int
  {
    $args = ['-d', 'upload_max_filesize=100M', '-d', 'post_max_size=110M', '-d', 'max_file_uploads=50', '-S', "127.0.0.1:$port", '-t', Headquarters::path('dist'), Headquarters::path('dist/index.php')];
    if (PHP_OS_FAMILY === 'Windows') {
      $list = implode(',', array_map(fn($a) => "'" . str_replace("'", "''", $a) . "'", $args));
      $ps = '(Start-Process -FilePath ' . "'" . str_replace("'", "''", PHP_BINARY) . "'" . " -ArgumentList $list -WindowStyle Hidden -PassThru).Id";
      return (int) trim((string) shell_exec('powershell -NoProfile -NonInteractive -Command ' . escapeshellarg($ps)));
    }
    return (int) trim((string) shell_exec('nohup ' . escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' > /dev/null 2>&1 & echo $!'));
  }

  /** Does something listen on 127.0.0.1:$port? */
  public static function listening(int $port): bool
  {
    $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($s) {
      fclose($s);
      return true;
    }
    return false;
  }

  /** The pid that listens on $port (0 = none / unknown). */
  public static function pidOn(int $port): int
  {
    if (PHP_OS_FAMILY === 'Windows') {
      foreach (explode("\n", (string) shell_exec('netstat -ano -p TCP')) as $line) {
        if (preg_match('~^\s*TCP\s+127\.0\.0\.1:' . $port . '\s+\S+\s+LISTENING\s+(\d+)~', $line, $m)) {
          return (int) $m[1];
        }
      }
      return 0;
    }
    return (int) trim((string) shell_exec("lsof -t -iTCP:$port -sTCP:LISTEN 2>/dev/null | head -1"));
  }

  /** Kill $pid, only when it is the process that listens on $port (never another one that took the pid since). */
  private static function kill(int $port, int $pid): bool
  {
    if ($pid <= 0 || self::pidOn($port) !== $pid) {
      return false;
    }
    if ($pid === getmypid()) {
      // this request runs in that process (Caddy picked it): it ends itself a moment after the answer is out
      PHP_OS_FAMILY === 'Windows'
        ? shell_exec('powershell -NoProfile -NonInteractive -Command ' . escapeshellarg("Start-Process -FilePath powershell -ArgumentList '-NoProfile','-Command','Start-Sleep -Milliseconds 1500; Stop-Process -Id $pid -Force' -WindowStyle Hidden"))
        : shell_exec("(sleep 1.5; kill $pid) > /dev/null 2>&1 &");
      return true;
    }
    PHP_OS_FAMILY === 'Windows' ? shell_exec("taskkill /F /PID $pid 2>NUL") : shell_exec("kill $pid");
    for ($i = 0; $i < 20 && self::listening($port); $i++) {
      usleep(100000);
    }
    return !self::listening($port);
  }
}
