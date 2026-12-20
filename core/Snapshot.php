<?php

namespace Headquarters;

/**
 * Snapshot
 *
 * desk_snapshot: how a page of a desk box looks, for an agent that has no browser of its own. HQ draws it with the
 * browser of this machine, headless (Edge or Chrome; no Playwright, nothing to install) and answers with two things:
 *   image  a PNG of the page (MCP image content: the agent sees it)
 *   text   what a reader without images needs: the title, the console errors and warnings, failed loads, the text of
 *          the page after its scripts ran, its size (a recorder the snapshot server puts in the page sends them)
 *
 * Safety: the page is served by a php -S of its own (core/bin/snapshot-router.php) that knows only that box, under a CSP
 * that lets it load only the box and https (CDN libraries): never HQ's API on 127.0.0.1, never another agent's box,
 * never a file of this machine. A fresh browser profile each time, deleted after; one snapshot at a time; each run is
 * stopped after TIMEOUT seconds. Who may snapshot a box = who may read it (desk_read).
 */
class Snapshot
{
  public const TIMEOUT = 20;
  public const WAIT = 3000; // ms of the page's own time (its scripts, its CDN loads) before the picture
  public const SIZES = ['w' => [320, 1920, 1280], 'h' => [240, 2400, 800]]; // [min, max, default]

  /** The browser of this machine: Edge, else Chrome / Chromium; '' = none. HQ_BROWSER = another one. */
  public static function browser(): string
  {
    $list = array_filter([getenv('HQ_BROWSER') ?: '']);
    if (PHP_OS_FAMILY === 'Windows') {
      foreach (['ProgramFiles(x86)', 'ProgramFiles', 'LOCALAPPDATA'] as $env) {
        if ($base = getenv($env)) {
          $list[] = "$base\\Microsoft\\Edge\\Application\\msedge.exe";
          $list[] = "$base\\Google\\Chrome\\Application\\chrome.exe";
        }
      }
    } elseif (PHP_OS_FAMILY === 'Darwin') {
      $list[] = '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge';
      $list[] = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    } else {
      foreach (['microsoft-edge', 'google-chrome', 'chromium', 'chromium-browser'] as $name) {
        if ($found = trim((string) shell_exec('command -v ' . $name . ' 2>/dev/null'))) {
          $list[] = $found;
        }
      }
    }
    foreach ($list as $bin) {
      if (is_file($bin)) {
        return $bin;
      }
    }
    return '';
  }

  /** A free port on 127.0.0.1. */
  private static function port(): int
  {
    $s = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$s) {
      return 0;
    }
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr((string) strrchr((string) $name, ':'), 1);
  }

  /**
   * Draw $path of the box $owner/$box. $as = both | image | text.
   * Returns [result, error]: result {image (base64 PNG or ''), title, console [], failed [], text, bytes, width, height, url}.
   */
  public static function take(string $owner, string $box, string $path = '', int $width = 0, int $height = 0, string $as = 'both'): array
  {
    $as = in_array($as, ['both', 'image', 'text'], true) ? $as : 'both';
    $bin = self::browser();
    if ($bin === '') {
      return [null, 'No browser on the HQ machine to draw the page (Edge or Chrome; HQ_BROWSER = its path).'];
    }
    $root = Desk::root($owner);
    $dir = $root === '' ? '' : realpath("$root/$box");
    if (!$dir || !is_dir($dir)) {
      return [null, "No box $owner/$box."];
    }
    [$rel, $error] = Desk::clean(trim(str_replace('\\', '/', $path), '/') ?: 'index.html', false);
    if ($error !== '') {
      return [null, $error];
    }
    if (is_dir("$dir/$rel")) {
      $rel = ltrim("$rel/index.html", '/');
    }
    if (!is_file("$dir/$rel") || !in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), ['html', 'htm', 'svg'], true)) {
      return [null, "Nothing to draw at $rel: give a page of the box (.html or .svg)" . (is_file("$dir/index.html") ? '' : '; this box has no index.html') . '.'];
    }
    $clamp = fn(int $v, array $r) => $v <= 0 ? $r[2] : max($r[0], min($r[1], $v));
    $width = $clamp($width, self::SIZES['w']);
    $height = $clamp($height, self::SIZES['h']);

    // one at a time: a browser is heavy
    $lock = fopen(Headquarters::storage() . '/snapshot.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
      return [null, 'Another snapshot is being drawn: try again in a few seconds.'];
    }
    $tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/hq-snapshot-' . bin2hex(random_bytes(6));
    @mkdir($tmp, 0700, true);
    $server = null;
    try {
      $port = self::port();
      $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/bin/snapshot-router.php'],
        [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']],
        $pipes, $tmp, ['HQ_SNAPSHOT_ROOT' => $dir, 'HQ_SNAPSHOT_OUT' => "$tmp/page.json"] + getenv());
      for ($i = 0; $i < 50 && !MainFrame::listening($port); $i++) {
        usleep(100000);
      }
      if (!$port || !MainFrame::listening($port)) {
        return [null, 'Could not serve the box to the browser.'];
      }
      $url = "http://127.0.0.1:$port/" . implode('/', array_map('rawurlencode', explode('/', $rel)));
      $flags = ['--headless=new', '--disable-gpu', '--hide-scrollbars', '--mute-audio', '--no-first-run', '--no-default-browser-check',
        '--disable-extensions', '--disable-sync', '--disable-background-networking', '--disable-component-update', '--disable-default-apps',
        '--disable-features=Translate,MediaRouter,OptimizationHints', '--user-data-dir=' . "$tmp/profile",
        "--window-size=$width,$height", '--virtual-time-budget=' . self::WAIT];
      $out = ['image' => '', 'title' => '', 'console' => [], 'failed' => [], 'text' => '', 'bytes' => 0, 'width' => $width, 'height' => $height, 'path' => $rel];

      // one run: the picture; the recorder in the page (core/bin/snapshot-router.php) sends what it saw beside it.
      // Edge on Windows hands off to another process and ends first: wait for both files.
      $code = Console::exec(array_merge([$bin], $flags, ["--screenshot=$tmp/shot.png", $url]), "$tmp/browser.log", self::TIMEOUT);
      if ($code === null) {
        return [null, 'The page took too long to draw (over ' . self::TIMEOUT . ' s).'];
      }
      $png = '';
      for ($end = microtime(true) + self::TIMEOUT; microtime(true) < $end; usleep(200000)) {
        clearstatcache();
        $png = is_file("$tmp/shot.png") ? (string) @file_get_contents("$tmp/shot.png") : '';
        if (str_starts_with($png, "\x89PNG") && str_ends_with($png, "IEND\xAE\x42\x60\x82") && is_file("$tmp/page.json")) {
          break;
        }
      }
      if (!str_starts_with($png, "\x89PNG")) {
        return [null, 'The browser made no picture of the page.'];
      }
      if ($as !== 'text') {
        $out['image'] = base64_encode($png);
      }
      if ($as !== 'image') {
        $page = json_decode((string) @file_get_contents("$tmp/page.json"), true);
        if (!is_array($page)) {
          $out['failed'][] = 'The page sent nothing back: its scripts may have stopped it (see the picture).';
          $page = [];
        }
        $local = fn(string $t) => (string) preg_replace('~https?://127\.0\.0\.1:' . $port . '/~', '', $t);
        $dom = (string) preg_replace('~<script id="hq-snapshot">.*?</script>~s', '', (string) ($page['dom'] ?? ''), 1);
        $out['bytes'] = strlen($dom);
        $out['title'] = Headquarters::cut(self::squeeze((string) ($page['title'] ?? '')), 200);
        $out['text'] = Headquarters::cut(trim((string) preg_replace("~\n\s*\n+~", "\n", str_replace("\r", '', (string) ($page['text'] ?? '')))), 3000);
        $out['console'] = array_slice(array_values(array_unique(array_map(fn($l) => Headquarters::cut($local((string) $l), 300), (array) ($page['console'] ?? [])))), 0, 30);
        $out['failed'] = array_merge($out['failed'], array_slice(array_values(array_unique(array_map(fn($l) => Headquarters::cut($local((string) $l), 300), (array) ($page['failed'] ?? [])))), 0, 15));
      }
      return [$out, ''];
    } finally {
      if (is_resource($server)) {
        $pid = (int) (proc_get_status($server)['pid'] ?? 0);
        if (PHP_OS_FAMILY === 'Windows' && $pid) {
          shell_exec("taskkill /F /T /PID $pid 2>NUL");
        }
        proc_terminate($server, 9);
        proc_close($server);
      }
      self::wipe($tmp);
      flock($lock, LOCK_UN);
      fclose($lock);
    }
  }

  private static function squeeze(string $s): string
  {
    return trim((string) preg_replace('~\s+~', ' ', $s));
  }

  /** The answer for an agent: one text block (+ the picture beside it in the MCP answer). */
  public static function text(array $s, string $name): string
  {
    $lines = ["Snapshot of $name/{$s['path']} ({$s['width']}×{$s['height']})" . ($s['image'] !== '' ? ': the picture is attached.' : '.')];
    if ($s['bytes'] || $s['title'] !== '' || $s['text'] !== '') {
      $lines[] = 'Title: ' . ($s['title'] !== '' ? $s['title'] : '(none)') . ' · DOM after its scripts: ' . round($s['bytes'] / 1024, 1) . ' KB';
      $errors = count(array_filter($s['console'], fn($l) => str_starts_with($l, '[error]')));
      $lines[] = $s['console'] ? "Console ($errors error(s)):\n- " . implode("\n- ", $s['console']) : 'Console: nothing.';
      if ($s['failed']) {
        $lines[] = "Failed or refused loads:\n- " . implode("\n- ", $s['failed']);
      }
      $lines[] = "Text of the page:\n" . ($s['text'] !== '' ? $s['text'] : '(no text: an empty page, or only a canvas / images)');
    }
    return implode("\n\n", $lines);
  }

  private static function wipe(string $dir): void
  {
    if ($dir === '' || !is_dir($dir) || !str_contains($dir, 'hq-snapshot-')) {
      return;
    }
    // the browser may hold its profile a moment after it ends
    for ($i = 0; $i < 10; $i++) {
      $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
      foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
      }
      if (@rmdir($dir)) {
        return;
      }
      usleep(200000);
    }
  }
}
