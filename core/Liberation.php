<?php

namespace Headquarters;

/**
 * Liberation
 *
 * Portable tools kept next to the runite in @liberation/<name>@<version>/ by Rune's
 * Liberation mode (`php cast sentinel --runtime-url=...`). Since Rune 1.22.140 the record is split:
 * oath.json (what HQ asks for, in git) and bond.json (what this machine holds, never in git; @liberation/.gitignore).
 * A new machine: `php cast sentinel --runtime-oath`. HQ reads neither file: it only finds the executables in the folders.
 *
 *   cloudflared  Cloudflare Tunnel (php cast tunnel --install) — optional, only for a public URL
 */
class Liberation
{
  public static function root(): string
  {
    return Headquarters::path('@liberation');
  }

  /** Find an executable of a kept tool, searching its folders recursively. */
  public static function find(string $name, string $binary): ?string
  {
    $candidates = PHP_OS_FAMILY === 'Windows' ? [$binary . '.exe'] : [$binary];
    $best = null;
    $bestDepth = PHP_INT_MAX;
    foreach (glob(self::root() . "/$name@*", GLOB_ONLYDIR) ?: [] as $dir) {
      $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
      foreach ($files as $file) {
        $base = $file->getFilename();
        // exact name (ffmpeg, ffmpeg.exe) or a release name without extension (cloudflared-linux-amd64)
        $named = str_starts_with($base, $binary . '-') && (!str_contains($base, '.') || str_ends_with($base, '.exe'));
        if ($file->isFile() && (in_array($base, $candidates, true) || $named) && $files->getDepth() < $bestDepth) {
          $best = $file->getPathname();
          $bestDepth = $files->getDepth(); // the shallowest one: the main binary, not a copy deep inside
        }
      }
    }
    if ($best && PHP_OS_FAMILY !== 'Windows') {
      @chmod($best, 0755);
    }
    return $best;
  }
}
