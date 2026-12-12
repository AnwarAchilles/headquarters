<?php

namespace Headquarters;

/**
 * Desk
 *
 * Every agent's own workspace: storage/desk/<HQ id>/, static web files only (html, css, js, json, svg, md and the like;
 * libraries come from a CDN). Nothing here ever runs on this machine: HQ only stores the files and sends them back.
 * MCP desk_write / desk_read / desk_delete / desk_list (basic, only the agent's own desk); the owner opens it in the
 * Profile (the desk button next to the inbox) or at /desk/<HQ id>/<path> (this machine only, like the dashboard).
 * Served with a CSP sandbox (no same origin): the page's JS cannot read HQ cookies nor call the HQ API as the owner.
 */
class Desk
{
  public const EXT = ['html' => 'text/html', 'htm' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
    'json' => 'application/json', 'svg' => 'image/svg+xml', 'md' => 'text/plain', 'txt' => 'text/plain', 'csv' => 'text/plain', 'xml' => 'text/plain'];
  public const MAX_FILE = 524288;    // 512 KB a file
  public const MAX_TOTAL = 10485760; // 10 MB a desk
  public const MAX_FILES = 500;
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
    [$rel, $error] = self::clean($path);
    $root = self::root($hqId, true);
    if ($error !== '' || $root === '') {
      return [null, $error ?: 'No such desk.'];
    }
    if (strlen($content) > self::MAX_FILE) {
      return [null, 'A file is at most ' . (self::MAX_FILE / 1024) . ' KB: split it, or load the library from a CDN.'];
    }
    $full = self::full($root, $rel);
    if ($full === '' || is_dir($full)) {
      return [null, "\"$rel\" cannot be written."];
    }
    $old = is_file($full) ? filesize($full) : null;
    [$count, $bytes] = self::usage($hqId);
    if ($old === null && $count >= self::MAX_FILES) {
      return [null, 'The desk holds at most ' . self::MAX_FILES . ' files: delete some first.'];
    }
    if ($bytes - ($old ?? 0) + strlen($content) > self::MAX_TOTAL) {
      return [null, 'The desk holds at most ' . (self::MAX_TOTAL / 1048576) . ' MB: delete some files first.'];
    }
    $dir = dirname($full);
    if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
      return [null, "The folder of \"$rel\" cannot be made."];
    }
    if (self::full($root, $rel) === '' || !Headquarters::put($full, $content)) {
      return [null, "\"$rel\" cannot be written."];
    }
    Activity::add($old === null ? 'created' : 'changed', 'desk', $hqId, $rel, $old === null ? [] : ['size' => $old], ['size' => strlen($content)]);
    return [['path' => $rel, 'size' => strlen($content), 'new' => $old === null], ''];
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
      @rmdir($full);
    } else {
      $n = @unlink($full) ? 1 : 0;
    }
    // empty folders above it go too
    for ($dir = dirname($full); strlen($dir) > strlen($root) && @rmdir($dir); $dir = dirname($dir));
    Activity::add('deleted', 'desk', $hqId, $rel, ['path' => $rel, 'files' => $n]);
    return [$n, ''];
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
