<?php

namespace Headquarters;

/**
 * Note
 *
 * One Markdown note per agent, written only by the owner on the dashboard (Profile page: the note button): the keys,
 * credentials or standing instructions that agent needs for its work. No MCP tool reads or writes it: HQ hands it to the
 * agent itself, in its own card (register, get_profile of itself), never to another agent. Its text is kept out of the
 * Activity (only that it changed, and its length) and out of the logs.
 * Stored in storage/notes/<hq id>.md (git-ignored).
 */
class Note
{
  public const MAX = 20000;

  private static function dir(): string
  {
    $dir = Headquarters::storage() . '/notes';
    if (!is_dir($dir)) {
      mkdir($dir, 0700, true);
    }
    return $dir;
  }

  private static function file(string $hqId): string
  {
    return self::dir() . '/' . Headquarters::slug($hqId) . '.md';
  }

  /** The note of an agent ('' = none). */
  public static function get(string $hqId): string
  {
    $file = self::file($hqId);
    return is_file($file) ? (string) file_get_contents($file) : '';
  }

  public static function has(string $hqId): bool
  {
    return trim(self::get($hqId)) !== '';
  }

  /** Write (or clear, with '') the note of an agent. Returns [note, errors]. */
  public static function save(string $hqId, string $text): array
  {
    $p = Profile::get($hqId);
    if (!$p) {
      return [null, ['Profile not found.']];
    }
    $text = trim(str_replace("\r\n", "\n", $text));
    if (strlen($text) > self::MAX) {
      return [null, ['The note is too long: at most ' . self::MAX . ' characters.']];
    }
    $before = self::get($p['id']);
    if ($text === '') {
      @unlink(self::file($p['id']));
    } else {
      file_put_contents(self::file($p['id']), $text . "\n", LOCK_EX);
    }
    // never the text itself: it may hold credentials
    Activity::add($before === '' ? 'created' : ($text === '' ? 'deleted' : 'changed'), 'note', $p['hqId'], "Note of {$p['name']}",
      ['length' => strlen(trim($before))], ['length' => strlen($text)]);
    return [$text, []];
  }

  /** The profile is gone: its note goes too. */
  public static function delete(string $hqId): void
  {
    @unlink(self::file($hqId));
  }
}
