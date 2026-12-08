<?php

namespace Headquarters;

/**
 * Wake (WWA, the Window Wake Adapter)
 *
 * Wakes an agent's chat in its app on this computer (ChatGPT desktop, Claude on the web as a PWA): fronts the app's window,
 * finds the chat by its title (Ctrl+K search, first result), types a short note in its message box and sends it; the agent
 * then reads its HQ inbox over MCP. Clicks and keys go through core/bin/nircmd.exe, one shell_exec per step: blocking
 * (each step ends before the next one), with a short pause after each so the app catches up. Windows only, the screen
 * unlocked, the user's desktop (HQ started with `php cast start`, not as a service).
 *
 * The agent comes from its Profile: the app by its MCP client (CLIENTS), the chat by its title (title(): the "Chat should
 * be" of its card). The apps, where things sit on screen, are in storage/wake.json (APPS = the defaults):
 *   {app: {window: the window handle (`php cast wake --doctor` finds it; it changes when the app restarts),
 *          search: [x, y] the box Ctrl+K opens, result: [x, y] its first result, composer: [x, y] the message box}}
 */
class Wake
{
  /** The defaults of storage/wake.json. */
  public const APPS = [
    'chatgpt' => ['window' => 0, 'search' => [400, 178], 'result' => [450, 270], 'composer' => [600, 670]],
    'claude-web' => ['window' => 0, 'search' => [400, 110], 'result' => [400, 210], 'composer' => [400, 655]],
  ];

  /** The app of an MCP client (Profile.client.name); any other client = claude-web. */
  public const CLIENTS = ['openai-mcp' => 'chatgpt'];

  /** The windows doctor looks for: app => [process (regex), title (regex)]. A browser window = a web app (PWA). */
  public const FINDS = [
    'chatgpt' => ['/^chatgpt/i', '/chatgpt/i'],
    'claude' => ['/^claude$/i', '/claude/i'],
    'claude-web' => ['/^(msedge|chrome|brave|opera|vivaldi)$/i', '/claude/i'],
  ];

  /** Pauses (ms): after each step; the Ctrl+K box to open; its results to show; the chat to load. */
  public const STEP = 200;
  public const OPEN = 800;
  public const SEARCH = 1000;
  public const CHAT = 1000;

  public static function nircmd(): string
  {
    return __DIR__ . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'nircmd.exe';
  }

  private static function file(): string
  {
    return Headquarters::storage() . '/wake.json';
  }

  /** The apps: storage/wake.json over the defaults. */
  public static function apps(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $apps = self::APPS;
    foreach (is_array($data) ? $data : [] as $key => $app) {
      if (is_array($app)) {
        $apps[$key] = $app + ($apps[$key] ?? []);
      }
    }
    return $apps;
  }

  /** The title an agent's chat should have: Ctrl+K finds it by this, wherever the sidebar puts it. */
  public static function title(array $p): string
  {
    return 'HQ: ' . (Role::get($p['role'])['name'] ?? 'Agent') . ' - ' . $p['name'];
  }

  /** The app of a profile. */
  public static function app(array $p): string
  {
    return self::CLIENTS[$p['client']['name'] ?? ''] ?? 'claude-web';
  }

  /** What the agent reads when it wakes (later: an instruction the owner sets per wake). */
  public const TEXT = 'From HQ: Wake Up Working!! Working!!! <3';

  public static function text(array $p): string
  {
    return self::TEXT;
  }

  /** Wakes the agent's chat: its chat, the note sent. [ok, message]. */
  public static function wake(string $hqId): array
  {
    return self::drive($hqId, true);
  }

  /** Go to: only opens the agent's chat (the app in front, Ctrl+K, its title, the result), no note sent. [ok, message]. */
  public static function go(string $hqId): array
  {
    return self::drive($hqId, false);
  }

  /** One drive at a time (a lock): two would fight over the mouse. */
  private static function drive(string $hqId, bool $note): array
  {
    $p = Profile::get($hqId);
    if (!$p) {
      return [false, 'Profile not found.'];
    }
    if (!$p['active']) {
      return [false, "{$p['name']} is blocked."];
    }
    if (PHP_OS_FAMILY !== 'Windows') {
      return [false, 'Wake works on Windows only (nircmd).'];
    }
    if (!is_file(self::nircmd())) {
      return [false, 'core/bin/nircmd.exe is missing.'];
    }
    $key = self::app($p);
    self::heal();
    $app = self::apps()[$key] ?? null;
    if (!$app || !(int) ($app['window'] ?? 0)) {
      return [false, "No $key window is open: open the app, then wake again."];
    }
    $lock = fopen(Headquarters::storage() . '/wake.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
      return [false, 'Another wake is running: try again in a few seconds.'];
    }
    try {
      self::run($app, self::title($p), $note ? self::text($p) : '');
    } finally {
      flock($lock, LOCK_UN);
      fclose($lock);
    }
    return [true, ($note ? "Woke {$p['name']}: \"" : 'Opened "') . self::title($p) . "\" in $key."];
  }

  /** The steps: the app in front, the chat by its title (Go to ends here), the note in its box (Ctrl+A first: a text left there is replaced), Enter, the app away. */
  private static function run(array $app, string $title, string $text): void
  {
    [$sx, $sy] = $app['search'];
    [$rx, $ry] = $app['result'];
    [$bx, $by] = $app['composer'];
    $window = (int) $app['window'];

    self::step("win min handle $window");
    self::step("win max handle $window");
    // the chat by its title
    self::step('sendkeypress ctrl+k', self::OPEN);
    self::step('clipboard set ' . self::quote($title));
    self::step("setcursor $sx $sy");
    self::step('sendmouse left click');
    self::step('sendkeypress ctrl+a');
    self::step('sendkeypress ctrl+v', self::SEARCH);
    self::step("setcursor $rx $ry");
    self::step('sendmouse left click', self::CHAT);
    if ($text === '') {
      return; // Go to: the chat stays in front
    }
    // the note
    self::step('clipboard set ' . self::quote($text));
    self::step("setcursor $bx $by");
    self::step('sendmouse left click');
    self::step('sendkeypress ctrl+a');
    self::step('sendkeypress ctrl+v');
    self::step('sendkeypress enter');
    self::step("win min handle $window");
  }

  /** One nircmd step: shell_exec waits for it to end (blocking), then a pause. */
  private static function step(string $args, int $wait = 0): void
  {
    shell_exec('"' . self::nircmd() . '" ' . $args);
    usleep((self::STEP + $wait) * 1000);
  }

  /** A text as one nircmd argument: in "…", no double quotes inside. */
  private static function quote(string $text): string
  {
    return '"' . str_replace('"', "'", $text) . '"';
  }

  /** Every visible window with a title: [handle, process, title] (user32 EnumWindows through PowerShell). */
  public static function windows(): array
  {
    if (PHP_OS_FAMILY !== 'Windows') {
      return [];
    }
    $ps = <<<'PS'
$ProgressPreference = "SilentlyContinue"
[Console]::OutputEncoding = [Text.Encoding]::UTF8
Add-Type @"
using System; using System.Text; using System.Runtime.InteropServices;
public class W {
  public delegate bool P(IntPtr h, IntPtr l);
  [DllImport("user32.dll")] public static extern bool EnumWindows(P f, IntPtr l);
  [DllImport("user32.dll")] public static extern bool IsWindowVisible(IntPtr h);
  [DllImport("user32.dll", CharSet = CharSet.Unicode)] public static extern int GetWindowText(IntPtr h, StringBuilder s, int n);
  [DllImport("user32.dll")] public static extern uint GetWindowThreadProcessId(IntPtr h, out uint p);
}
"@
$out = New-Object Collections.ArrayList
[void][W]::EnumWindows({ param($h, $l)
  if ([W]::IsWindowVisible($h)) {
    $s = New-Object Text.StringBuilder 512; [void][W]::GetWindowText($h, $s, 512)
    if ($s.Length) {
      $p = 0; [void][W]::GetWindowThreadProcessId($h, [ref]$p)
      [void]$out.Add(("{0}`t{1}`t{2}" -f $h.ToInt64(), (Get-Process -Id $p -ErrorAction SilentlyContinue).ProcessName, $s))
    }
  }; $true }, [IntPtr]::Zero)
$out
PS;
    $encoded = base64_encode(iconv('UTF-8', 'UTF-16LE', $ps));
    $lines = explode("\n", trim((string) shell_exec("powershell -NoProfile -ExecutionPolicy Bypass -EncodedCommand $encoded 2>NUL")));
    return array_values(array_filter(array_map(fn($l) => explode("\t", rtrim($l, "\r"), 3), $lines), fn($w) => count($w) === 3));
  }

  /** The AI windows open now, next to storage/wake.json: [{app, handle, process, title, mapped (its handle there before, 0 = none), healed (heal() put it there now)}]; puts the new handles there. */
  public static function doctor(): array
  {
    $found = self::found();
    $changed = self::heal($found);
    foreach ($found as &$w) {
      $w['healed'] = ($changed[$w['app']][1] ?? 0) === $w['handle'];
    }
    return $found;
  }

  /** The AI windows open now (FINDS), each with its handle in storage/wake.json. */
  private static function found(): array
  {
    $apps = self::apps();
    $found = [];
    foreach (self::windows() as [$handle, $process, $title]) {
      foreach (self::FINDS as $key => [$processRule, $titleRule]) {
        if (preg_match($processRule, $process) && preg_match($titleRule, $title)) {
          $found[] = ['app' => $key, 'handle' => (int) $handle, 'process' => $process, 'title' => $title, 'mapped' => (int) ($apps[$key]['window'] ?? 0)];
          break;
        }
      }
    }
    return $found;
  }

  /** A handle changes when the app restarts: an app whose handle in storage/wake.json is not open any more takes the first open window of it (its screen positions kept). [app => [old, new]]. */
  public static function heal(?array $found = null): array
  {
    $found ??= self::found();
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $data = is_array($data) ? $data : [];
    $apps = self::apps();
    $changed = [];
    foreach ($apps as $key => $app) {
      $open = array_column(array_filter($found, fn($w) => $w['app'] === $key), 'handle');
      $old = (int) ($app['window'] ?? 0);
      if ($open && !in_array($old, $open, true)) {
        $data[$key] = ['window' => $open[0]] + (is_array($data[$key] ?? null) ? $data[$key] : []);
        $changed[$key] = [$old, $open[0]];
      }
    }
    if ($changed) {
      Headquarters::put(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    }
    return $changed;
  }
}
