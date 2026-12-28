<?php

namespace Headquarters;

/**
 * Desk
 *
 * Every agent's own workspace: storage/desk/<HQ id>/, static web files only (html, css, js, json, svg, md and the like;
 * libraries come from a CDN). Nothing here ever runs on this machine: HQ only stores the files and sends them back.
 * A desk holds boxes (its top folders), listed in storage/desk/entries.json (see BOXES below): an agent holds one box
 * (desk_box) and works in it with desk_list / desk_read / desk_write / desk_delete, paths inside the box. The owner opens it in the
 * Profile (the desk button next to the inbox) or at /desk/<HQ id>/<path> (this machine only, like the dashboard).
 * Served with a CSP sandbox (no same origin): the page's JS cannot read HQ cookies nor call the HQ API as the owner.
 */
class Desk
{
  public const EXT = ['html' => 'text/html', 'htm' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
    'json' => 'application/json', 'svg' => 'image/svg+xml', 'md' => 'text/plain', 'txt' => 'text/plain', 'csv' => 'text/plain', 'xml' => 'text/plain'];
  public const MAX_BOX = 104857600;  // 100 MB a box (no limit per file: one file may fill its box)
  public const MAX_FILES = 500;
  public const MAX_BOXES = 50;
  private const MAX_DEPTH = 8;
  private const RESERVED = '~^(con|prn|aux|nul|com[0-9]|lpt[0-9])$~i';
  private const SANDBOX = "sandbox allow-scripts allow-forms allow-modals allow-popups allow-downloads";

  /** storage/desk/<HQ id> (made when missing), or '' for a bad id. */
  public static function root(string $hqId, bool $make = false): string
  {
    if (!preg_match('~^HQ-[A-Z0-9]{3,12}$~', $hqId)) {
      return '';
    }
    $dir = Headquarters::storage() . '/desk/' . $hqId;
    if ($make && !is_dir($dir)) {
      @mkdir($dir, 0777, true);
    }
    return $dir;
  }

  /** A path inside a desk: "app/index.html". Returns [clean path, error]; $file: it must name a file of an allowed kind. */
  public static function clean(string $path, bool $file = true): array
  {
    $path = str_replace('\\', '/', trim($path));
    if ($file && (str_starts_with($path, '/') || preg_match('~^[A-Za-z]:~', $path))) {
      return ['', 'A path inside your desk, e.g. "my-app/index.html" (not starting with / or a drive).'];
    }
    $path = trim($path, '/');
    if ($path === '') {
      return $file ? ['', 'Give a path, e.g. "my-app/index.html".'] : ['', ''];
    }
    $parts = explode('/', $path);
    if (count($parts) > self::MAX_DEPTH) {
      return ['', 'At most ' . self::MAX_DEPTH . ' folders deep.'];
    }
    foreach ($parts as $part) {
      // no "..", no ".hidden", no "a:b" (Windows streams), no CON/NUL…: letters, digits, . _ - only
      if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$~', $part) || str_contains($part, '..') || preg_match(self::RESERVED, explode('.', $part)[0])) {
        return ['', "\"$part\" is not a valid name: letters, digits, . _ - (not starting with a dot)."];
      }
    }
    if ($file && !isset(self::EXT[strtolower(pathinfo($path, PATHINFO_EXTENSION))])) {
      return ['', 'Only static web files: .' . implode(' .', array_keys(self::EXT)) . ' (libraries from a CDN).'];
    }
    return [implode('/', $parts), ''];
  }

  /** The full path of a clean path, or '' when it would leave the desk (a link, a junction). */
  private static function full(string $root, string $rel): string
  {
    $full = $rel === '' ? $root : $root . '/' . $rel;
    $at = $root;
    foreach ($rel === '' ? [] : explode('/', $rel) as $part) {
      $at .= '/' . $part;
      if (is_link($at)) {
        return '';
      }
    }
    $real = realpath(file_exists($full) ? $full : $root);
    $base = realpath($root);
    if ($real === false || $base === false || ($real !== $base && !str_starts_with($real, $base . DIRECTORY_SEPARATOR))) {
      return '';
    }
    return $full;
  }

  /** Every file of a desk (or a folder of it): [[path, size, modified]], sorted. */
  public static function files(string $hqId, string $dir = ''): array
  {
    $root = self::root($hqId);
    [$dir, $error] = self::clean($dir, false);
    if ($root === '' || $error !== '' || !is_dir($root)) {
      return [];
    }
    $start = self::full($root, $dir);
    if ($start === '' || !is_dir($start)) {
      return [];
    }
    $out = [];
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($start, \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
      if ($f->isFile() && !$f->isLink()) {
        $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/');
        $out[] = ['path' => $rel, 'size' => $f->getSize(), 'modified' => date('c', $f->getMTime())];
      }
    }
    usort($out, fn($a, $b) => strcmp($a['path'], $b['path']));
    return $out;
  }

  /** [files, bytes] of a desk. */
  public static function usage(string $hqId): array
  {
    $files = self::files($hqId);
    return [count($files), array_sum(array_column($files, 'size'))];
  }

  /** Read a file. Returns [content, error]. */
  public static function read(string $hqId, string $path): array
  {
    [$rel, $error] = self::clean($path);
    $root = self::root($hqId);
    if ($error !== '' || $root === '') {
      return [null, $error ?: 'No such desk.'];
    }
    $full = self::full($root, $rel);
    if ($full === '' || !is_file($full)) {
      return [null, "No file \"$rel\" on the desk."];
    }
    return [(string) file_get_contents($full), ''];
  }

  /** Write (make or replace) a file. Returns [info, error]. */
  public static function write(string $hqId, string $path, string $content): array
  {
    return self::store($hqId, $path, strlen($content), fn($full) => Headquarters::put($full, $content));
  }

  /** Write a file from one on disk (an upload), copied, never read into memory: big files fit. Returns [info, error]. */
  public static function writeFrom(string $hqId, string $path, string $source): array
  {
    $size = is_file($source) ? (int) filesize($source) : -1;
    if ($size < 0) {
      return [null, 'The upload did not arrive.'];
    }
    return self::store($hqId, $path, $size, function ($full) use ($source) {
      $tmp = $full . '.' . getmypid() . '.' . bin2hex(random_bytes(3)) . '.tmp';
      if (!@copy($source, $tmp)) {
        @unlink($tmp);
        return false;
      }
      for ($i = 0; $i < 20; $i++) {
        if (@rename($tmp, $full)) {
          return true;
        }
        usleep(10000);
      }
      @unlink($tmp);
      return false;
    });
  }

  /** The checks of a write (a clean name, in a box, the desk's file count, the box's 100 MB), then $put($full). */
  private static function store(string $hqId, string $path, int $size, callable $put): array
  {
    [$rel, $error] = self::clean($path);
    $root = self::root($hqId, true);
    if ($error !== '' || $root === '') {
      return [null, $error ?: 'No such desk.'];
    }
    if (!str_contains($rel, '/')) {
      return [null, 'A file lives in a box: "my-app/index.html" (open one with desk_box).'];
    }
    $full = self::full($root, $rel);
    if ($full === '' || is_dir($full)) {
      return [null, "\"$rel\" cannot be written."];
    }
    $old = is_file($full) ? filesize($full) : null;
    $box = explode('/', $rel)[0];
    $files = self::files($hqId);
    if ($old === null && count($files) >= self::MAX_FILES) {
      return [null, 'The desk holds at most ' . self::MAX_FILES . ' files: delete some first.'];
    }
    $boxBytes = array_sum(array_column(array_filter($files, fn($f) => str_starts_with($f['path'], "$box/")), 'size'));
    if ($boxBytes - ($old ?? 0) + $size > self::MAX_BOX) {
      return [null, 'A box holds at most ' . (self::MAX_BOX / 1048576) . " MB (\"$box\" has " . round($boxBytes / 1048576, 1) . ' MB): delete some files, or use another box.'];
    }
    $dir = dirname($full);
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
      return [null, "The folder of \"$rel\" cannot be made."];
    }
    if (self::full($root, $rel) === '' || !$put($full)) {
      return [null, "\"$rel\" cannot be written."];
    }
    Activity::add($old === null ? 'created' : 'changed', 'desk', $hqId, $rel, $old === null ? [] : ['size' => $old], ['size' => $size]);
    self::touch($hqId, $box);
    return [['path' => $rel, 'size' => $size, 'new' => $old === null], ''];
  }

  /** Delete a file, or a folder with everything in it. Returns [count, error]. */
  public static function delete(string $hqId, string $path): array
  {
    [$rel, $error] = self::clean($path, false);
    $root = self::root($hqId);
    if ($rel === '') {
      return [0, $error ?: 'Give the path of a file or a folder (the whole desk is not deleted at once).'];
    }
    $full = $root === '' ? '' : self::full($root, $rel);
    if ($full === '' || !file_exists($full)) {
      return [0, "No \"$rel\" on the desk."];
    }
    $n = 0;
    if (is_dir($full)) {
      $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
      foreach ($it as $f) {
        if ($f->isDir() && !$f->isLink()) {
          @rmdir($f->getPathname());
        } else {
          $n += @unlink($f->getPathname()) ? 1 : 0;
        }
      }
      unset($it); // Windows: the iterator keeps the folder open until it goes
      @rmdir($full);
    } else {
      $n = @unlink($full) ? 1 : 0;
    }
    // empty folders above it go too, but never the box itself (it keeps its entry: title, public, with)
    for ($dir = dirname($full); strlen(dirname($dir)) > strlen($root) && @rmdir($dir); $dir = dirname($dir));
    Activity::add('deleted', 'desk', $hqId, $rel, ['path' => $rel, 'files' => $n]);
    self::touch($hqId, explode('/', $rel)[0]);
    return [$n, ''];
  }

  /* ---------------------------------------------------------------------------------------------------------------
   * BOXES: a desk holds boxes (its top folders: storage/desk/<HQ id>/<box>/); storage/desk/entries.json is their
   * manifest, kept by HQ only: {"<HQ id>/<box>": {owner, box, title, description, public, with [HQ ids], files, bytes,
   * createdAt, updatedAt}}. public = on the Board's Desk tab, every agent reads it; with = the HQ ids the owner chose
   * (they read it); nobody else but the owner (and an agent with desk_*_others) writes in it.
   * ------------------------------------------------------------------------------------------------------------- */

  public const WITH_MAX = 50;

  private static function entriesFile(): string
  {
    return Headquarters::storage() . '/desk/entries.json';
  }

  /** Every entry, keyed "<HQ id>/<box>". The first read moves files lying in a desk's root into its box "misc". */
  public static function entries(): array
  {
    $file = self::entriesFile();
    if (!is_file($file)) {
      return self::change(fn(array $all) => $all);
    }
    $all = json_decode((string) file_get_contents($file), true);
    return is_array($all) ? $all : [];
  }

  /** A read-change-write of entries.json under a lock (many php -S write at once). */
  private static function change(callable $fn): array
  {
    $dir = Headquarters::storage() . '/desk';
    @mkdir($dir, 0777, true);
    $h = fopen("$dir/entries.lock", 'c');
    flock($h, LOCK_EX);
    try {
      $file = self::entriesFile();
      $all = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : self::migrate();
      $all = $fn($all);
      ksort($all);
      Headquarters::put($file, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      return $all;
    } finally {
      flock($h, LOCK_UN);
      fclose($h);
    }
  }

  /** Once: every desk folder becomes a private box; a file in a desk's root moves into the box "misc". */
  private static function migrate(): array
  {
    $all = [];
    foreach (glob(Headquarters::storage() . '/desk/HQ-*', GLOB_ONLYDIR) ?: [] as $root) {
      $owner = basename($root);
      if (self::root($owner) === '') {
        continue;
      }
      foreach (scandir($root) ?: [] as $name) {
        if ($name === '.' || $name === '..' || is_link("$root/$name")) {
          continue;
        }
        if (is_file("$root/$name")) {
          @mkdir("$root/misc", 0777, true);
          @rename("$root/$name", "$root/misc/$name");
        }
      }
      foreach (glob("$root/*", GLOB_ONLYDIR) ?: [] as $dir) {
        if (self::name(basename($dir)) === '') {
          $all["$owner/" . basename($dir)] = self::fresh($owner, basename($dir), $all["$owner/" . basename($dir)] ?? null);
        }
      }
    }
    return $all;
  }

  /** An entry with its counts read from the folder now. */
  private static function fresh(string $owner, string $box, ?array $old): array
  {
    $files = self::files($owner, $box);
    $now = date('c');
    return [
      'owner' => $owner,
      'box' => $box,
      'title' => (string) ($old['title'] ?? ''),
      'description' => (string) ($old['description'] ?? ''),
      'public' => (bool) ($old['public'] ?? false),
      'with' => array_values((array) ($old['with'] ?? [])),
      'files' => count($files),
      'bytes' => array_sum(array_column($files, 'size')),
      'createdAt' => (string) ($old['createdAt'] ?? $now),
      'updatedAt' => $now,
    ];
  }

  /** '' when a box name is fine, else why not. */
  public static function name(string $box): string
  {
    [$rel, $error] = self::clean($box, false);
    if ($error !== '') {
      return $error;
    }
    return $rel === '' || str_contains($rel, '/') ? 'A box is one folder name, e.g. "my-app".' : '';
  }

  /** "my-app" (the agent's own) or "HQ-XXXXXX/my-app" (another agent's) → [owner, box, error]. */
  public static function parse(string $in, string $me): array
  {
    $in = trim(str_replace('\\', '/', $in), " /");
    $owner = $me;
    if (preg_match('~^(HQ-[A-Za-z0-9]{3,12})/(.+)$~', $in, $m)) {
      [$owner, $in] = [strtoupper($m[1]), $m[2]];
    }
    $error = self::name($in);
    return $error !== '' ? ['', '', $error] : [$owner, $in, ''];
  }

  public static function entry(string $owner, string $box): ?array
  {
    return self::entries()["$owner/$box"] ?? null;
  }

  /** The entry of a box after a write or delete: counts again; a box with no file left goes. */
  public static function touch(string $owner, string $box): void
  {
    self::change(function (array $all) use ($owner, $box) {
      $e = self::fresh($owner, $box, $all["$owner/$box"] ?? null);
      if ($e['files'] === 0 && !is_dir(self::root($owner) . "/$box")) {
        unset($all["$owner/$box"]);
      } else {
        $all["$owner/$box"] = $e;
      }
      return $all;
    });
  }

  /** Make a box, or change its title, description, public, with (only its owner calls this). Returns [entry, error]. */
  public static function setBox(string $owner, string $box, array $in): array
  {
    if (($error = self::name($box)) !== '') {
      return [null, $error];
    }
    $with = null;
    if (array_key_exists('with', $in)) {
      $with = [];
      foreach ((array) $in['with'] as $id) {
        $id = strtoupper(trim((string) $id));
        if ($id === '' || $id === $owner) {
          continue;
        }
        if (!Profile::get($id)) {
          return [null, "No agent with the HQ id \"$id\"."];
        }
        $with[] = $id;
      }
      $with = array_values(array_unique($with));
      if (count($with) > self::WITH_MAX) {
        return [null, 'At most ' . self::WITH_MAX . ' agents in with: make the box public instead.'];
      }
    }
    $root = self::root($owner, true);
    $full = $root === '' ? '' : self::full($root, $box);
    if ($full === '' || (file_exists($full) && !is_dir($full))) {
      return [null, "\"$box\" cannot be a box."];
    }
    $before = self::entry($owner, $box);
    if (!$before && count(self::boxes($owner)) >= self::MAX_BOXES) {
      return [null, 'A desk holds at most ' . self::MAX_BOXES . ' boxes: delete one first.'];
    }
    @mkdir($full, 0777, true);
    $all = self::change(function (array $all) use ($owner, $box, $in, $with) {
      $e = self::fresh($owner, $box, $all["$owner/$box"] ?? null);
      foreach (['title' => 80, 'description' => 300] as $k => $max) {
        if (array_key_exists($k, $in)) {
          $e[$k] = Headquarters::cut(trim((string) $in[$k]), $max);
        }
      }
      if (array_key_exists('public', $in)) {
        $e['public'] = filter_var($in['public'], FILTER_VALIDATE_BOOLEAN);
      }
      if ($with !== null) {
        $e['with'] = $with;
      }
      $all["$owner/$box"] = $e;
      return $all;
    });
    $e = $all["$owner/$box"];
    Activity::add($before ? 'changed' : 'created', 'desk', $owner, $box, $before ? array_intersect_key($before, array_flip(['title', 'description', 'public', 'with'])) : [],
      array_intersect_key($e, array_flip(['title', 'description', 'public', 'with'])));
    return [$e, ''];
  }

  /** The boxes of a desk (a folder made by hand gets its entry here). */
  public static function boxes(string $owner): array
  {
    $all = self::entries();
    $root = self::root($owner);
    $dirs = $root === '' ? [] : array_filter(array_map('basename', glob("$root/*", GLOB_ONLYDIR) ?: []), fn($d) => self::name($d) === '');
    if (array_diff(array_map(fn($d) => "$owner/$d", $dirs), array_keys($all))) {
      $all = self::change(function (array $all) use ($owner, $dirs) {
        foreach ($dirs as $d) {
          $all["$owner/$d"] ??= self::fresh($owner, $d, null);
        }
        return $all;
      });
    }
    return array_values(array_filter($all, fn($e) => $e['owner'] === $owner && in_array($e['box'], $dirs, true)));
  }

  /** The boxes another agent shared with this one (with). */
  public static function sharedWith(string $hqId): array
  {
    return array_values(array_filter(self::entries(), fn($e) => in_array($hqId, $e['with'] ?? [], true) && Profile::get($e['owner'])));
  }

  /** The public boxes (the Board's Desk tab), newest first. */
  public static function publicBoxes(): array
  {
    $list = array_values(array_filter(self::entries(), fn($e) => !empty($e['public']) && Profile::get($e['owner'])));
    usort($list, fn($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
    return $list;
  }

  /** Every box of every agent still in HQ (the owner's Board → Desk), the newest change first. */
  public static function allBoxes(): array
  {
    $list = array_values(array_filter(self::entries(), fn($e) => Profile::get($e['owner'])));
    usort($list, fn($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
    return $list;
  }

  /** May this agent read the box? Its own, public, in with, or the access to read other desks. */
  public static function readable(array $me, string $owner, string $box): bool
  {
    if ($owner === $me['hqId']) {
      return true;
    }
    $e = self::entry($owner, $box);
    return ($e && (!empty($e['public']) || in_array($me['hqId'], $e['with'] ?? [], true)))
      || Access::allows($me['role'], 'desk_read_others') || Access::allows($me['role'], 'desk_list_others');
  }

  /** Delete a whole box and its entry. Returns [files, error]. */
  public static function dropBox(string $owner, string $box): array
  {
    [$n, $error] = self::delete($owner, $box);
    if ($error === '') {
      self::change(function (array $all) use ($owner, $box) {
        unset($all["$owner/$box"]);
        return $all;
      });
    }
    return [$n, $error];
  }

  /** The page path of a desk file: /desk/<HQ id>/<path> → [hqId, path], or null. */
  public static function route(string $path): ?array
  {
    return preg_match('~^/desk/(HQ-[A-Z0-9]{3,12})(?:/(.*))?$~', $path, $m) ? [$m[1], rawurldecode($m[2] ?? '')] : null;
  }

  /** Send a desk file (a folder: its index.html), sandboxed: the page gets no origin of its own, so no HQ cookie, no HQ API. */
  public static function serve(string $hqId, string $path): void
  {
    $root = self::root($hqId);
    [$rel, $error] = self::clean($path, false);
    $full = $root === '' || $error !== '' ? '' : self::full($root, $rel);
    if ($full !== '' && is_dir($full)) {
      if ($path !== '' && !str_ends_with($path, '/')) {
        header('Location: /desk/' . $hqId . '/' . $rel . '/', true, 302); // relative links of index.html need the slash
        return;
      }
      $full .= '/index.html';
      $rel = ltrim($rel . '/index.html', '/');
    }
    $type = self::EXT[strtolower(pathinfo($rel, PATHINFO_EXTENSION))] ?? null;
    header('Content-Security-Policy: ' . self::SANDBOX);
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: null'); // the sandboxed page itself (origin "null") may load its own ES modules
    if ($full === '' || $type === null || !is_file($full)) {
      http_response_code(404);
      header('Content-Type: text/plain; charset=utf-8');
      echo $rel === '' || $rel === 'index.html' ? "This desk has no index.html yet." : "Not on the desk: $rel";
      return;
    }
    header('Content-Type: ' . $type . (str_starts_with($type, 'text/') || $type === 'application/json' ? '; charset=utf-8' : ''));
    header('Content-Length: ' . filesize($full));
    readfile($full);
  }
}
