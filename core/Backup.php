<?php

namespace Headquarters;

/**
 * Backup
 *
 * A zip of HQ's data, made by the owner on the Setup page: storage/ (roles, profiles, topics, reports, inbox, notes,
 * logs, settings of the repos) and the agents' photos (dist/assets/photos/). Kept in backups/ next to the project
 * (outside the web root, git-ignored): hq-backup-YYYYmmdd-His.zip. The notes may hold credentials: so does the zip.
 * Zip through PharData (no ZipArchive needed).
 */
class Backup
{
  private const NAME = '/^hq-backup-\d{8}-\d{6}\.zip$/';

  public static function dir(): string
  {
    $dir = Headquarters::root() . '/backups';
    if (!is_dir($dir)) {
      mkdir($dir, 0700, true);
    }
    return $dir;
  }

  /** The backups, newest first: [{name, size, createdAt}]. */
  public static function all(): array
  {
    $list = [];
    foreach (glob(self::dir() . '/hq-backup-*.zip') ?: [] as $file) {
      $list[] = ['name' => basename($file), 'size' => filesize($file), 'createdAt' => date('c', filemtime($file))];
    }
    usort($list, fn($a, $b) => strcmp($b['name'], $a['name']));
    return $list;
  }

  /** The full path of a backup, or null (only names HQ made). */
  public static function path(string $name): ?string
  {
    $file = self::dir() . '/' . basename($name);
    return preg_match(self::NAME, basename($name)) && is_file($file) ? $file : null;
  }

  /** Make one now. Returns its entry. */
  public static function create(): array
  {
    $name = 'hq-backup-' . date('Ymd-His') . '.zip';
    $file = self::dir() . '/' . $name;
    @unlink($file);
    $zip = new \PharData($file, 0, null, \Phar::ZIP);
    $root = Headquarters::root();
    foreach (['storage', 'dist/assets/photos', 'dist/assets/icons'] as $base) {
      $dir = $root . '/' . $base;
      if (!is_dir($dir)) {
        continue;
      }
      $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
      foreach ($it as $f) {
        if ($f->isFile()) {
          $zip->addFile($f->getPathname(), $base . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1)));
        }
      }
    }
    unset($zip);
    clearstatcache();
    Activity::add('created', 'backup', $name, $name, [], ['size' => filesize($file)]);
    return ['name' => $name, 'size' => filesize($file), 'createdAt' => date('c', filemtime($file))];
  }

  public static function delete(string $name): bool
  {
    $file = self::path($name);
    if (!$file) {
      return false;
    }
    Activity::add('deleted', 'backup', basename($file), basename($file), ['size' => filesize($file)]);
    return @unlink($file);
  }
}
