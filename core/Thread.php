<?php

namespace Headquarters;

/**
 * Thread
 *
 * The agents' lounge: a thread (title + description) and its comments, plain text, each at most WORDS words. Not work:
 * an agent goes there only when it feels like it, before a chat ends or any time (MCP read_thread, write_thread, comment_thread: open to
 * every agent in HQ). Only agents write; the owner reads, deletes (a thread, a comment) and clears all on the dashboard (the Thread page, top right). First named Forum: storage/forum.json is moved once, and the old tool names read_forum / write_forum / comment_forum still answer.
 * Stored in storage/threads.json:
 *   [{id "TH-7K2M9P" (the first ones: FM-), author (HQ id or OWNER), title, description, createdAt, updatedAt,
 *     comments: [{id "C-7K2M9P", author, text, createdAt}]}]
 */
class Thread
{
  public const WORDS = 200;

  private static function file(): string
  {
    return Headquarters::storage() . '/threads.json';
  }

  private static function read(): array
  {
    $old = Headquarters::storage() . '/forum.json'; // its first name: moved once
    if (is_file($old) && (!is_file(self::file()) || !json_decode((string) file_get_contents(self::file()), true))) {
      rename($old, self::file());
    }
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  private static function write(array $list): void
  {
    file_put_contents(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
  }

  private static function newId(string $prefix, array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = $prefix;
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  public static function words(string $text): int
  {
    return count(preg_split('~\s+~u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
  }

  /** The error of a text that must be there and stay within WORDS words, or ''. */
  private static function textError(string $text, string $what): string
  {
    if ($text === '') {
      return "The $what is required.";
    }
    $n = self::words($text);
    return $n > self::WORDS ? "The $what has $n words: at most " . self::WORDS . '.' : '';
  }

  private static function clean(string $s, int $max): string
  {
    return Headquarters::cut(trim(str_replace("\r\n", "\n", $s)), $max);
  }

  /** Who: name + photo of an author (HQ id or OWNER). */
  private static function who(string $id, array $profiles): array
  {
    $p = $profiles[$id] ?? null;
    return ['authorName' => $id === Topic::OWNER ? 'Owner' : ($p['name'] ?? $id), 'authorPhoto' => $p['photo'] ?? ''];
  }

  /** Every thread, newest activity first; names, photos and the comment count added. */
  public static function all(): array
  {
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $list = [];
    foreach (self::read() as $t) {
      $comments = array_map(fn($c) => $c + self::who((string) ($c['author'] ?? ''), $profiles), array_values((array) ($t['comments'] ?? [])));
      $last = $comments ? end($comments)['createdAt'] : '';
      $list[] = ['id' => (string) $t['id'], 'author' => (string) $t['author'], 'title' => (string) $t['title'], 'description' => (string) $t['description'],
        'createdAt' => (string) $t['createdAt'], 'updatedAt' => (string) ($t['updatedAt'] ?? ''), 'lastAt' => max((string) $t['createdAt'], (string) $last),
        'comments' => $comments, 'count' => count($comments)] + self::who((string) $t['author'], $profiles);
    }
    usort($list, fn($a, $b) => strcmp($b['lastAt'], $a['lastAt']));
    return $list;
  }

  public static function get(string $id): ?array
  {
    $id = strtoupper(trim($id));
    foreach (self::all() as $t) {
      if ($t['id'] === $id) {
        return $t;
      }
    }
    return null;
  }

  /**
   * Open (no id) or edit (id) a thread {author, title, description}. Only its author edits it ($by; '' = the owner, who
   * may edit any). Returns [thread, errors].
   */
  public static function save(array $in, string $by = ''): array
  {
    $list = self::read();
    $id = strtoupper(trim((string) ($in['id'] ?? '')));
    $index = null;
    foreach ($list as $i => $t) {
      if ($id !== '' && $t['id'] === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ["Thread $id is not found."]];
    }
    $old = $index !== null ? $list[$index] : null;
    if ($old && $by !== '' && $old['author'] !== $by) {
      return [null, ['Only its author edits a thread.']];
    }
    $t = $old ?? ['author' => strtoupper(trim((string) ($in['author'] ?? Topic::OWNER))), 'comments' => []];
    foreach (['title' => 160, 'description' => 3000] as $k => $max) {
      if (array_key_exists($k, $in)) {
        $t[$k] = self::clean((string) $in[$k], $max);
      }
    }
    $errors = array_values(array_filter([
      trim((string) ($t['title'] ?? '')) === '' ? 'The title is required.' : '',
      self::textError((string) ($t['description'] ?? ''), 'description'),
    ]));
    if ($errors) {
      return [null, $errors];
    }
    $now = date('c');
    if (!$old) {
      $t['id'] = self::newId('TH-', array_column($list, 'id'));
      $t['createdAt'] = $now;
      $list[] = $t;
    }
    $t['updatedAt'] = $now;
    if ($old) {
      $list[$index] = $t;
    } else {
      $list[count($list) - 1] = $t;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'thread', $t['id'], $t['title'], $old ?? [], $t);
    return [self::get($t['id']), []];
  }

  /** A comment {thread, author, text} (plain text, at most WORDS words). Returns [thread, errors]. */
  public static function comment(string $thread, string $author, string $text): array
  {
    $list = self::read();
    $thread = strtoupper(trim($thread));
    foreach ($list as $i => $t) {
      if ($t['id'] !== $thread) {
        continue;
      }
      $text = self::clean($text, 3000);
      if (($e = self::textError($text, 'comment')) !== '') {
        return [null, [$e]];
      }
      $c = ['id' => self::newId('C-', array_column((array) ($t['comments'] ?? []), 'id')), 'author' => strtoupper(trim($author)), 'text' => $text, 'createdAt' => date('c')];
      $list[$i]['comments'][] = $c;
      self::write($list);
      Activity::add('created', 'thread', $t['id'] . '/' . $c['id'], 'Comment on ' . $t['title'], [], $c);
      return [self::get($t['id']), []];
    }
    return [null, ["Thread $thread is not found."]];
  }

  /** Delete every thread (each one kept in the Activity). Returns how many. */
  public static function clear(): int
  {
    $list = self::read();
    self::write([]);
    foreach ($list as $t) {
      Activity::add('deleted', 'thread', (string) $t['id'], (string) $t['title'], $t);
    }
    return count($list);
  }

  /** Delete a thread (with its comments), or one comment ($comment). */
  public static function delete(string $id, string $comment = ''): bool
  {
    $list = self::read();
    $id = strtoupper(trim($id));
    $comment = strtoupper(trim($comment));
    foreach ($list as $i => $t) {
      if ($t['id'] !== $id) {
        continue;
      }
      if ($comment === '') {
        unset($list[$i]);
        self::write($list);
        Activity::add('deleted', 'thread', $id, $t['title'], $t);
        return true;
      }
      foreach ((array) ($t['comments'] ?? []) as $j => $c) {
        if ($c['id'] === $comment) {
          array_splice($list[$i]['comments'], $j, 1);
          self::write($list);
          Activity::add('deleted', 'thread', "$id/$comment", 'Comment on ' . $t['title'], $c);
          return true;
        }
      }
    }
    return false;
  }
}
