<?php

namespace Headquarters;

/**
 * Topic
 *
 * The Main-Frame: the topics of HQ. A topic is posted (by the owner or an agent), agents with the access revise it when it
 * misleads, agents report on it (Reports with "topic"), and it is marked done.
 * Stored in storage/topics.json (an old storage/posts.json or storage/board-hq.json is moved once):
 *   [{id "TP-7K2M9P" (made by HQ; an old "MF-" id is read as "TP-"), number (hidden order), title, body (the description,
 *     Markdown: links go in it), state: open|done, labels (Label ids), author ("OWNER" = HQ, or an HQ id: its signature),
 *     log [{at, by, action, note, from, to, before{title, body}}], createdAt, updatedAt}]
 * Older states are read as: idea, discussion, ok → open; posted, closed → done (an old GitHub link is dropped).
 * The log is kept by HQ: created, revised (title / description changed: the text before and the reason), state (from → to).
 */
class Topic
{
  public const STATES = ['open', 'done'];
  public const OWNER = 'OWNER';

  private static function file(): string
  {
    return Headquarters::storage() . '/topics.json';
  }

  private static function read(): array
  {
    if (!is_file(self::file()) && is_file($posts = Headquarters::storage() . '/posts.json')) {
      @rename($posts, self::file());
    }
    if (!is_file(self::file()) && is_file($old = Headquarters::storage() . '/board-hq.json')) {
      self::migrate($old);
    }
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  /** The old HQ cards (open|closed tasks and issues) become topics, the owner as the author. */
  private static function migrate(string $old): void
  {
    $cards = json_decode((string) file_get_contents($old), true);
    $list = [];
    foreach (is_array($cards) ? $cards : [] as $c) {
      $at = (string) ($c['createdAt'] ?? date('c'));
      $list[] = [
        'id' => self::newId(array_column($list, 'id')), 'number' => count($list) + 1,
        'title' => (string) ($c['title'] ?? ''), 'body' => (string) ($c['body'] ?? ''),
        'state' => ($c['state'] ?? '') === 'closed' ? 'done' : 'open', 'author' => self::OWNER,
        'log' => [['at' => $at, 'by' => self::OWNER, 'action' => 'created', 'note' => 'moved from the old HQ board']],
        'createdAt' => $at, 'updatedAt' => (string) ($c['updatedAt'] ?? $at),
      ];
    }
    self::write($list);
    @rename($old, $old . '.moved');
  }

  private static function write(array $list): void
  {
    file_put_contents(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
  }

  /** "TP-" + 6 letters/digits (no 0/O/1/I), like a report id. */
  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'TP-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  /** A topic id as stored: upper case, an old "MF-" read as "TP-". */
  public static function key(string $id): string
  {
    return (string) preg_replace('~^MF-~', 'TP-', strtoupper(trim($id)));
  }

  private static function normalize(array $p): array
  {
    $state = (string) ($p['state'] ?? 'open');
    $state = in_array($state, ['posted', 'closed', 'done'], true) ? 'done' : 'open';
    return [
      'id' => self::key((string) ($p['id'] ?? '')),
      'number' => (int) ($p['number'] ?? 0),
      'title' => Headquarters::cut(trim((string) ($p['title'] ?? '')), 200),
      'body' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($p['body'] ?? ''))), 10000),
      'state' => $state,
      'labels' => array_values(array_unique(array_filter(array_map(fn($x) => Headquarters::slug((string) $x), (array) ($p['labels'] ?? []))))),
      'author' => strtoupper(trim((string) ($p['author'] ?? self::OWNER))) ?: self::OWNER,
      'log' => array_values(array_filter((array) ($p['log'] ?? []), 'is_array')),
      'createdAt' => (string) ($p['createdAt'] ?? ''),
      'updatedAt' => (string) ($p['updatedAt'] ?? ''),
    ];
  }

  /** Who: "HQ" (the owner, like the inbox of HQ), or the agent's name (its HQ id when it is gone). */
  public static function who(string $by, array $names = []): string
  {
    return $by === self::OWNER ? 'HQ' : ($names[$by] ?? $by);
  }

  /**
   * Every topic, newest change first (state: '' / all, open or done; label: only the ones with that label).
   * Added: authorName, authorPhoto, comments (how many), lastCommentAt, and "byName" on each log line.
   */
  public static function all(string $state = '', string $label = ''): array
  {
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $names = array_map(fn($p) => $p['name'], $profiles);
    $comments = [];
    foreach (Report::all() as $r) {
      if ($r['topic'] !== '') {
        $comments[$r['topic']][] = $r['createdAt'];
      }
    }
    $list = [];
    foreach (self::read() as $p) {
      $p = self::normalize($p);
      $okState = !in_array($state, self::STATES, true) || $p['state'] === $state;
      if ($p['id'] === '' || !$okState || ($label !== '' && !in_array(Headquarters::slug($label), $p['labels'], true))) {
        continue;
      }
      $p['log'] = array_map(fn($l) => $l + ['byName' => self::who((string) ($l['by'] ?? ''), $names)], $p['log']);
      $list[] = $p + [
        'authorName' => self::who($p['author'], $names),
        'authorPhoto' => $p['author'] === self::OWNER ? Inbox::HQ_PHOTO : ($profiles[$p['author']]['photo'] ?? ''),
        'comments' => count($comments[$p['id']] ?? []),
        'lastCommentAt' => isset($comments[$p['id']]) ? max($comments[$p['id']]) : '',
      ];
    }
    usort($list, fn($a, $b) => strcmp(max($b['updatedAt'], $b['lastCommentAt']), max($a['updatedAt'], $a['lastCommentAt'])));
    return $list;
  }

  /** One topic by "TP-7K2M9P" (or its old "MF-"), "#3" or 3. */
  public static function get(string $id): ?array
  {
    $id = self::key($id);
    foreach (self::all() as $p) {
      if ($p['id'] === $id || '#' . $p['number'] === $id || (string) $p['number'] === $id) {
        return $p;
      }
    }
    return null;
  }

  /**
   * Create (no id) or change (id) a topic as $by ("OWNER" or an HQ id): {title, body (or description), state (open|done)}.
   * $note = why (a revision's reason, a state's note). Every change is logged. Returns [topic, errors].
   */
  public static function save(array $in, string $by, string $note = ''): array
  {
    $by = strtoupper(trim($by)) ?: self::OWNER;
    $note = Headquarters::cut(trim($note), 500);
    $list = self::read();
    $id = self::key((string) ($in['id'] ?? ''));
    $index = null;
    foreach ($list as $i => $p) {
      if ($id !== '' && self::key((string) ($p['id'] ?? '')) === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['Topic not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : null;
    if (!isset($in['body']) && isset($in['description'])) {
      $in['body'] = $in['description'];
    }
    $change = array_intersect_key($in, array_flip(['title', 'body', 'state', 'labels']));
    $unknown = [];
    if (array_key_exists('labels', $change)) {
      [$change['labels'], $unknown] = Label::pick($change['labels']);
    }
    $p = self::normalize(array_merge($old ?? ['author' => $by], $change));

    $errors = [];
    if ($p['title'] === '') {
      $errors[] = 'The title is required.';
    }
    if (isset($change['state']) && !in_array($change['state'], self::STATES, true)) {
      $errors[] = 'The state is open or done.';
    }
    if ($unknown) {
      $errors[] = 'Not a label of HQ: ' . implode(', ', $unknown) . '. Labels: ' . (implode(', ', array_column(Label::all(), 'id')) ?: 'none yet') . '.';
    }
    if ($by !== self::OWNER && !Profile::get($by)) {
      $errors[] = "Profile $by is not in HQ.";
    }
    if ($errors) {
      return [null, $errors];
    }

    $now = date('c');
    $line = fn(string $action, array $more = []) => ['at' => $now, 'by' => $by, 'action' => $action] + $more + ($note !== '' ? ['note' => $note] : []);
    $log = $old['log'] ?? [];
    if (!$old) {
      $p['number'] = max(array_merge([(int) floor(microtime(true) * 1000)], array_map(fn($x) => (int) ($x['number'] ?? 0) + 1, $list)));
      $p['id'] = self::newId(array_column($list, 'id'));
      $p['author'] = $by;
      $p['createdAt'] = $now;
      $log[] = $line('created');
    } else {
      if ($p['title'] !== $old['title'] || $p['body'] !== $old['body']) {
        $log[] = $line('revised', ['before' => ['title' => $old['title'], 'body' => $old['body']]]);
      }

      if ($p['labels'] !== $old['labels']) {
        $log[] = $line('labels', ['from' => $old['labels'], 'to' => $p['labels']]);
      }
      if ($p['state'] !== $old['state']) {
        $log[] = $line('state', ['from' => $old['state'], 'to' => $p['state']]);
      }
      if (count($log) === count($old['log'])) {
        return [self::get($p['id']), []]; // nothing changed
      }
    }
    $p['log'] = array_slice($log, -200);
    $p['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $p;
    } else {
      $list[] = $p;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'topic', $p['id'], $p['title'], $old ?? [], $p);
    return [self::get($p['id']), []];
  }

  /** Delete a topic and the reports on it. */
  public static function delete(string $id): bool
  {
    $id = self::key($id);
    $list = self::read();
    $kept = array_values(array_filter($list, fn($p) => self::key((string) ($p['id'] ?? '')) !== $id));
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $p) {
      Activity::add('deleted', 'topic', $id, (string) ($p['title'] ?? ''), $p);
    }
    Report::deleteFor($id);
    return true;
  }
}
