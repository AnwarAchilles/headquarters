<?php
declare(strict_types=1);

namespace Headquarters;

/**
 * The light copy of a profile photo: dist/assets/photos/<name>_min.jpg (or _min.png when it is transparent),
 * at most 320 px, next to the original. The dashboard asks /assets/photos/<name>.<ext>?v=…&min (src/index.php):
 * made then on the first ask when missing, and right away when a photo is stored (Profile::photo).
 * No GD here: System.Drawing (.NET, Windows) does it through core/bin/thumb.ps1. Elsewhere, or when it fails,
 * the original is served. PNG and JPEG only (SVG and WebP are light already, a GIF may move).
 */
final class Thumb
{
  public const SIZE = 320;
  private const TYPES = ['png', 'jpg', 'jpeg'];

  /** The light copy of a photo file (made when missing or older than the photo), or the file itself. */
  public static function of(string $file): string
  {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (!in_array($ext, self::TYPES, true) || str_contains(basename($file), '_min.') || !is_file($file)) {
      return $file;
    }
    $base = dirname($file) . '/' . pathinfo($file, PATHINFO_FILENAME) . '_min';
    if (($min = self::found($base, $file)) !== '') {
      return $min;
    }
    if (PHP_OS_FAMILY !== 'Windows' || !function_exists('shell_exec')) {
      return $file;
    }
    // one maker at a time per photo (several php -S may ask for it at once)
    $lock = fopen(sys_get_temp_dir() . '/hq-thumb-' . md5($base) . '.lock', 'c');
    if ($lock) {
      flock($lock, LOCK_EX);
    }
    try {
      if (($min = self::found($base, $file)) !== '') {
        return $min;
      }
      foreach (glob($base . '.*') ?: [] as $old) {
        @unlink($old);
      }
      $cmd = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . escapeshellarg(__DIR__ . '/bin/thumb.ps1')
        . ' -In ' . escapeshellarg($file) . ' -Out ' . escapeshellarg($base) . ' -Size ' . self::SIZE . ' 2>NUL';
      @shell_exec($cmd);
      return ($min = self::found($base, $file)) !== '' ? $min : $file;
    } finally {
      if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
      }
    }
  }

  /** A light copy that is there and not older than the photo, or ''. */
  private static function found(string $base, string $file): string
  {
    foreach (['.jpg', '.png'] as $ext) {
      if (is_file($base . $ext) && filesize($base . $ext) > 0 && filemtime($base . $ext) >= filemtime($file)) {
        return $base . $ext;
      }
    }
    return '';
  }

  /** Remove the light copies of a photo name ("hq-7k2m9p") in a folder. */
  public static function drop(string $dir, string $name): void
  {
    foreach (glob($dir . '/' . $name . '_min.*') ?: [] as $old) {
      @unlink($old);
    }
  }
}
