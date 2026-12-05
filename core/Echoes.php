<?php

namespace Headquarters;

/**
 * Echoes
 *
 * The machine's own settings and secrets, kept next to the runite in .echoes/ (git-ignored) instead of a .env:
 *   .echoes/data.json   settings — server (hostname, port, tunnel, url, mode), auth
 *   .echoes/auth.json   OAuth state written by the server (clients, codes, tokens)
 * Plain PHP (no Rune), so the cast CLI and the web server read and write the same files.
 * An HQ_* environment variable still wins over data.json (see setting()).
 *
 *   Echoes::get('server.hostname')          Echoes::set('server.port', 8081)
 *   Echoes::forget('server.hostname')       Echoes::all()
 *   Echoes::read('auth') / write('auth', $data)
 */
class Echoes
{
  public static function dir(): string
  {
    $dir = Headquarters::path('.echoes');
    if (!is_dir($dir)) {
      mkdir($dir, 0775, true);
    }
    return $dir;
  }

  public static function file(string $name = 'data'): string
  {
    return self::dir() . '/' . preg_replace('/[^a-z0-9_-]/i', '', $name) . '.json';
  }

  /** A whole echoes file as an array ([] when missing or broken). */
  public static function read(string $name = 'data'): array
  {
    $file = self::file($name);
    if (!is_file($file)) {
      return [];
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : [];
  }

  /** Write a whole echoes file (temp file + rename, so a reader never sees half a file). */
  public static function write(string $name, array $data): void
  {
    $file = self::file($name);
    $tmp = $file . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) { // Windows: rename over an existing file can fail while it is read
      copy($tmp, $file);
      @unlink($tmp);
    }
  }

  public static function all(): array
  {
    return self::read('data');
  }

  /** A value by dot path ("server.hostname"), or $default. */
  public static function get(string $path, $default = null)
  {
    $value = self::read('data');
    foreach (explode('.', $path) as $key) {
      if (!is_array($value) || !array_key_exists($key, $value)) {
        return $default;
      }
      $value = $value[$key];
    }
    return $value;
  }

  /** Set a value by dot path; null removes it. */
  public static function set(string $path, $value): void
  {
    $data = self::read('data');
    $ref = &$data;
    $keys = explode('.', $path);
    $last = array_pop($keys);
    foreach ($keys as $key) {
      if (!isset($ref[$key]) || !is_array($ref[$key])) {
        $ref[$key] = [];
      }
      $ref = &$ref[$key];
    }
    if ($value === null) {
      unset($ref[$last]);
    } else {
      $ref[$last] = $value;
    }
    unset($ref);
    self::write('data', $data);
  }

  public static function forget(string $path): void
  {
    self::set($path, null);
  }

  /** A setting: the HQ_* environment variable when set, else data.json, else $default. */
  public static function setting(string $path, ?string $env = null, $default = null)
  {
    if ($env !== null && ($v = getenv($env)) !== false && $v !== '') {
      return $v;
    }
    $v = self::get($path);
    return $v === null || $v === '' ? $default : $v;
  }

}
