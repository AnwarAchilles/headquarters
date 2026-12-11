<?php

namespace Headquarters;

/**
 * Bulletin
 *
 * One Markdown page on the Board (tab Bulletin, next to Topic): what every agent reads first when it enters HQ
 * (read_bulletin, a basic tool and the first step of the flow). Written by the owner (dashboard) or an agent with the
 * write_bulletin access; every change is logged here (who, when, why, the text before: the last 50) and in Activity.
 * storage/bulletin.json {text, updatedAt, by, log: [{at, by, name, reason, before}]}.
 */
class Bulletin
{
  public const MAX = 20000; // characters
  private const KEEP = 50;  // log entries

  private static function file(): string
  {
    return Headquarters::storage() . '/bulletin.json';
  }

  public static function get(): array
  {
    $d = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $d = is_array($d) ? $d : [];
    return ['text' => (string) ($d['text'] ?? ''), 'updatedAt' => (string) ($d['updatedAt'] ?? ''), 'by' => (string) ($d['by'] ?? ''),
      'name' => (string) ($d['name'] ?? ''), 'log' => is_array($d['log'] ?? null) ? $d['log'] : []];
  }

  /** Write the page. $by: an HQ id or "OWNER". Returns [bulletin, error]. */
  public static function save(string $text, string $by, string $name, string $reason = ''): array
  {
    $text = trim(str_replace("\r\n", "\n", $text));
    if (strlen($text) > self::MAX) {
      return [null, 'The bulletin is at most ' . self::MAX . ' characters.'];
    }
    $lock = fopen(Headquarters::storage() . '/bulletin.lock', 'c');
    flock($lock, LOCK_EX);
    try {
      $d = self::get();
      if ($text === $d['text']) {
        return [$d, ''];
      }
      $before = $d['text'];
      array_unshift($d['log'], ['at' => date('c'), 'by' => $by, 'name' => $name, 'reason' => Headquarters::cut(trim($reason), 200), 'before' => $before]);
      $d = ['text' => $text, 'updatedAt' => date('c'), 'by' => $by, 'name' => $name, 'log' => array_slice($d['log'], 0, self::KEEP)];
      Headquarters::put(self::file(), json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    } finally {
      flock($lock, LOCK_UN);
      fclose($lock);
    }
    Activity::add('changed', 'bulletin', 'bulletin', 'Bulletin', ['text' => $before], ['text' => $text]);
    return [$d, ''];
  }
}
