<?php

namespace Headquarters;

/**
 * Inbox
 *
 * Messages agent to agent, by HQ id: an agent sends one (MCP send_message {to, text}) and the other reads its inbox
 * Also to HQ itself (to = "HQ": the owner's inbox, at most HQ_WORDS words, the note an agent leaves when its work is done):
 * it pops up on the dashboard like a new report (api/inbox/new, by number).
 * (read_inbox). Every tool answer of an agent with unread messages says so (Tools::call), since MCP cannot push to a chat.
 * Agents write (send_message) and delete their own read mail (delete_inbox); the owner reads, writes from HQ to an agent
 * (from = "HQ"), deletes, and clears all (or only those to or from HQ / one agent) on the dashboard (Profile → Inbox).
 * Stored in storage/inbox.json:
 *   [{id "MS-7K2M9P", from (HQ id), to (HQ id), text (plain, at most WORDS words), createdAt, readAt ('' = unread)}]
 */
class Inbox
{
  public const WORDS = 300;

  /** The id of HQ's own inbox (the owner), and how long a note to it may be. */
  public const HQ = 'HQ';
  public const HQ_WORDS = 50;
  public const HQ_PHOTO = '/assets/brand/headquarters.svg';

  /** read_inbox shows at most this many. */
  public const SHOW = 20;

  private static function file(): string
  {
    return Headquarters::storage() . '/inbox.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  private static function write(array $list): void
  {
    Headquarters::put(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'MS-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  /** Every message, newest first, with the names and photos of both sides. $hqId = only the ones to or from it. */
  public static function all(string $hqId = ''): array
  {
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $profiles[self::HQ] = ['name' => 'HQ', 'photo' => self::HQ_PHOTO];
    $hqId = strtoupper(trim($hqId));
    $list = [];
    foreach (self::read() as $m) {
      if ($hqId !== '' && $m['from'] !== $hqId && $m['to'] !== $hqId) {
        continue;
      }
      $list[] = $m + ['number' => 0, 'fromName' => $profiles[$m['from']]['name'] ?? $m['from'], 'fromPhoto' => $profiles[$m['from']]['photo'] ?? '',
        'toName' => $profiles[$m['to']]['name'] ?? $m['to'], 'toPhoto' => $profiles[$m['to']]['photo'] ?? ''];
    }
    usort($list, fn($a, $b) => strcmp($b['createdAt'], $a['createdAt']));
    return $list;
  }

  /** How many messages to $hqId are not read yet ('' = to anyone). */
  public static function unread(string $hqId = ''): int
  {
    return count(array_filter(self::read(), fn($m) => ($hqId === '' || $m['to'] === $hqId) && $m['readAt'] === ''));
  }

  /** Send {from, to, text}. Returns [message, errors]. */
  public static function send(string $from, string $to, string $text): array
  {
    $to = strtoupper(trim($to));
    $text = Headquarters::cut(trim(str_replace("\r\n", "\n", $text)), 4000);
    $hq = in_array($to, [self::HQ, 'OWNER'], true); // HQ's own inbox: the owner
    $target = $hq ? ['id' => self::HQ] : Profile::get($to);
    $max = $hq ? self::HQ_WORDS : self::WORDS;
    $words = count(preg_split('~\s+~u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    $errors = array_values(array_filter([
      !$target ? "No agent with the HQ id \"$to\": list_profiles shows them (if your role has it), or ask the user. To HQ itself: to = \"HQ\"." : '',
      $target && $target['id'] === $from ? 'That is you: send to another agent.' : '',
      $text === '' ? 'The text is required.' : '',
      $words > $max ? "The text has $words words: at most $max" . ($hq ? ' to HQ (a short note: what you did, what is next).' : '.') : '',
    ]));
    if ($errors) {
      return [null, $errors];
    }
    $list = self::read();
    // number: a growing order, for the dashboard popup (api/inbox/new?since=N)
    $m = ['id' => self::newId(array_column($list, 'id')), 'number' => max(array_merge([0], array_map(fn($x) => (int) ($x['number'] ?? 0), $list))) + 1,
      'from' => $from, 'to' => $target['id'], 'text' => $text, 'createdAt' => date('c'), 'readAt' => ''];
    $list[] = $m;
    self::write($list);
    Activity::add('created', 'message', $m['id'], "{$m['from']} → {$m['to']}", [], $m);
    if ($hq) {
      // a note to HQ reaches the owner's browsers at once, also with every HQ tab closed (core/WebPush.php; the poll stays)
      WebPush::notify(['title' => (Profile::get($from)['name'] ?? $from) . ': note to HQ', 'body' => $text, 'url' => '/profiles?inbox=' . rawurlencode($from), 'tag' => $m['id']]);
    }
    return [$m, []];
  }

  /** The inbox of $hqId (newest first, at most SHOW; $unread = only the unread), each marked read now. */
  public static function take(string $hqId, bool $unread = false): array
  {
    $mine = array_values(array_filter(self::all(), fn($m) => $m['to'] === $hqId && (!$unread || $m['readAt'] === '')));
    $mine = array_slice($mine, 0, self::SHOW);
    $ids = array_column(array_filter($mine, fn($m) => $m['readAt'] === ''), 'id');
    if ($ids) {
      $now = date('c');
      self::write(array_map(fn($m) => in_array($m['id'], $ids, true) ? ['readAt' => $now] + $m : $m, self::read()));
    }
    return $mine;
  }

  /** The owner opened the Inbox: every message to HQ is read now. Returns how many were new. */
  public static function readHq(string $from = ''): int
  {
    $list = self::read();
    $n = 0;
    $now = date('c');
    foreach ($list as $i => $m) {
      if ($m['to'] === self::HQ && $m['readAt'] === '' && ($from === '' || $m['from'] === $from)) {
        $list[$i]['readAt'] = $now;
        $n++;
      }
    }
    if ($n) {
      self::write($list);
    }
    return $n;
  }

  /** Messages to HQ newer than number $since (for the popup), oldest first. */
  public static function since(int $since): array
  {
    return array_reverse(array_values(array_filter(self::all(), fn($m) => $m['to'] === self::HQ && $m['number'] > $since)));
  }

  /** The highest number so far. */
  public static function latest(): int
  {
    return max(array_merge([0], array_map(fn($x) => (int) ($x['number'] ?? 0), self::read())));
  }

  /** Delete one message (the Activity keeps it). */
  public static function delete(string $id): bool
  {
    $id = strtoupper(trim($id));
    $list = self::read();
    foreach ($list as $i => $m) {
      if ($m['id'] === $id) {
        unset($list[$i]);
        self::write($list);
        Activity::add('deleted', 'message', $id, "{$m['from']} → {$m['to']}", $m);
        return true;
      }
    }
    return false;
  }

  /**
   * An agent deletes messages of its own inbox (to it): $ids (MS- ids) or, with none, every one it has read.
   * [deleted ids, ids not in its inbox].
   */
  public static function drop(string $hqId, array $ids = []): array
  {
    $ids = array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)), $ids), 'strlen')));
    $list = self::read();
    $gone = [];
    foreach ($list as $i => $m) {
      $mine = $m['to'] === $hqId;
      if ($mine && ($ids ? in_array($m['id'], $ids, true) : $m['readAt'] !== '')) {
        $gone[] = $m;
        unset($list[$i]);
      }
    }
    if ($gone) {
      self::write($list);
      foreach ($gone as $m) {
        Activity::add('deleted', 'message', $m['id'], "{$m['from']} → {$m['to']}", $m);
      }
    }
    $done = array_column($gone, 'id');
    return [$done, array_values(array_diff($ids, $done))];
  }

  /** Delete every message ($with = only those to or from that id: "HQ" or an HQ id), each kept in the Activity. Returns how many. */
  public static function clear(string $with = ''): int
  {
    $with = strtoupper(trim($with));
    $list = self::read();
    $gone = array_filter($list, fn($m) => $with === '' || $m['from'] === $with || $m['to'] === $with);
    self::write(array_diff_key($list, $gone));
    foreach ($gone as $m) {
      Activity::add('deleted', 'message', (string) $m['id'], "{$m['from']} → {$m['to']}", $m);
    }
    return count($gone);
  }
}
