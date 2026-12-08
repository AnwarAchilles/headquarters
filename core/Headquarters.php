<?php

namespace Headquarters;

/**
 * Headquarters
 *
 * Shared facts of the project: where it lives, its version and its public address.
 */
class Headquarters
{
  public const VERSION = '0.1.0';

  public const NAME = 'headquarters';

  /** The documents of HQ (the ⓘ menu, api/docs, MCP read_docs): name => file. */
  public const DOCS = ['documentation' => 'DOCUMENTATION.md', 'workflow' => 'WORKFLOW.md', 'readme' => 'README.md', 'changelog' => 'CHANGELOG.md', 'journey' => 'JOURNEY.md'];

  public static function root(): string
  {
    return dirname(__DIR__);
  }

  public static function path(string $relative = ''): string
  {
    return self::root() . ($relative !== '' ? '/' . ltrim($relative, '/') : '');
  }

  /** A folder under storage/, made when missing. */
  public static function storage(string $relative = ''): string
  {
    // HQ_STORAGE: another folder (the tests run on a copy, never on storage/)
    $dir = (getenv('HQ_STORAGE') ?: self::path('storage')) . ($relative !== '' ? '/' . ltrim($relative, '/') : '');
    if (!is_dir($dir)) {
      mkdir($dir, 0775, true);
    }
    return $dir;
  }

  /** Base URL handed to MCP clients: HQ_URL, else .echoes/data.json server.url, else local. */
  public static function url(): string
  {
    return rtrim((string) Echoes::setting('server.url', 'HQ_URL', 'http://127.0.0.1:' . (Echoes::get('server.port') ?: 8081)), '/');
  }

  /**
   * Write a whole file safely while other server processes read it (Caddy runs several php -S): a temp file in the same
   * folder, then rename over the old one, so a reader sees the old file or the new one, never half of it. Windows refuses
   * the rename while another process has the file open for a moment: tried again, then a locked write as before.
   */
  public static function put(string $file, string $bytes): bool
  {
    $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(3)) . '.tmp';
    if (file_put_contents($tmp, $bytes) !== strlen($bytes)) {
      @unlink($tmp);
      return file_put_contents($file, $bytes, LOCK_EX) !== false;
    }
    for ($i = 0; $i < 20; $i++) {
      if (@rename($tmp, $file)) {
        return true;
      }
      usleep(10000);
    }
    @unlink($tmp);
    return file_put_contents($file, $bytes, LOCK_EX) !== false;
  }

  /** The first $length characters of a UTF-8 string (works without the mbstring extension). */
  public static function cut(string $text, int $length): string
  {
    if (function_exists('mb_substr')) {
      return mb_substr($text, 0, $length);
    }
    return preg_match('/^.{0,' . $length . '}/su', $text, $m) ? $m[0] : substr($text, 0, $length);
  }

  /** A URL-safe id: "Riset Pasar!" → "riset-pasar". */
  public static function slug(string $text): string
  {
    $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    return substr($slug, 0, 60);
  }
}
