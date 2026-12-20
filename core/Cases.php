<?php

namespace Headquarters;

/**
 * Cases
 *
 * The cases of HQ. A case is opened (by the owner or an agent), revised when it misleads, and marked done. The same frame
 * as a Topic: draft → open → done, labels, mentions, assignees, a log. It stands on its own (Thread): relevance [TP-, CS-,
 * RP- ids] links it to other threads, both ways (an old case's topic is read as its relevance). ("Case" is a PHP keyword.)
 * Stored in storage/cases.json:
 *   [{id "CS-7K2M9P" (made by HQ), number (hidden order), relevance (thread ids), title, body (the description,
 *     Markdown), state: draft|open|done, labels (Label ids), mentions (HQ ids), assignees (HQ ids: who owns the work), readBy {HQ id: when}, author ("OWNER" = HQ,
 *     or an HQ id), log [{at, by, action, note, from, to, before{title, body}}], createdAt, updatedAt}]
 * A state or a delete touches only the case.
 */
class Cases
{
  /** draft (being written: only its author and the owner see it) → open → done. */
  public const STATES = ['draft', 'open', 'done'];

  private static function file(): string
  {
    return Headquarters::storage() . '/cases.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  private static function write(array $list): void
  {
    Thread::forget();
    Headquarters::put(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  /** "CS-" + 6 letters/digits (no 0/O/1/I). */
  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'CS-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  /** A case id as stored: upper case. */
  public static function key(string $id): string
  {
    return strtoupper(trim($id));
  }

  private static function normalize(array $p): array
  {
    $state = (string) ($p['state'] ?? 'open');
    return [
      'id' => self::key((string) ($p['id'] ?? '')),
      'number' => (int) ($p['number'] ?? 0),
      'title' => Headquarters::cut(trim((string) ($p['title'] ?? '')), 200),
      'body' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($p['body'] ?? ''))), 10000),
      'state' => in_array($state, self::STATES, true) ? $state : 'open',
      'labels' => array_values(array_unique(array_filter(array_map(fn($x) => Label::key((string) $x), (array) ($p['labels'] ?? []))))),
      'mentions' => array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)), (array) ($p['mentions'] ?? []))))),
      'assignees' => array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)), (array) ($p['assignees'] ?? []))))),
      'readBy' => array_filter((array) ($p['readBy'] ?? []), 'is_string'),
      'author' => strtoupper(trim((string) ($p['author'] ?? Topic::OWNER))) ?: Topic::OWNER,
      'log' => array_values(array_filter((array) ($p['log'] ?? []), 'is_array')),
      'discussion' => Comment::clean($p['discussion'] ?? []),
      'relevance' => Thread::clean(array_merge((array) ($p['topic'] ?? []), (array) ($p['relevance'] ?? [])), (string) ($p['id'] ?? '')),
      'createdAt' => (string) ($p['createdAt'] ?? ''),
      'updatedAt' => (string) ($p['updatedAt'] ?? ''),
    ];
  }

  /**
   * Every case, newest change first (state: '' / all, draft, open or done; label; mention: an HQ id; topic: the ones related
   * to that thread id). Added: related, topic (the first related topic) + topicTitle, mentionNames, authorName, authorPhoto, comments (its reports), lastCommentAt, "byName" on each log line.
   */
  public static function all(string $state = '', string $label = '', string $mention = '', string $topic = '', string $assignee = ''): array
  {
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $names = array_map(fn($p) => $p['name'], $profiles);
    $index = Thread::index();
    $list = [];
    foreach (self::read() as $p) {
      $p = self::normalize($p);
      $okState = !in_array($state, self::STATES, true) || $p['state'] === $state;
      if ($p['id'] === '' || !$okState || ($label !== '' && !in_array(Label::key($label), $p['labels'], true))
        || ($mention !== '' && !in_array(strtoupper($mention), $p['mentions'], true))
        || ($assignee !== '' && !in_array(strtoupper($assignee), $p['assignees'], true))
        || ($topic !== '' && !Thread::linked($p['id'], $topic))) {
        continue;
      }
      $p['log'] = array_map(fn($l) => $l + ['byName' => Topic::who((string) ($l['by'] ?? ''), $names)], $p['log']);
      $p['discussion'] = Comment::named($p['discussion'], $profiles);
      $reports = Thread::of($p['id'], 'report');
      $p['relevance'] = array_values(array_filter($p['relevance'], fn($o) => isset($index[$o]))); // a deleted one is gone
      $top = Thread::first($p['id'], 'topic');
      $list[] = $p + [
        'related' => Thread::related($p['id']),
        'topic' => $top,
        'topicTitle' => $top !== '' ? $index[$top]['title'] : '',
        'mentionNames' => array_map(fn($id) => ['id' => $id, 'name' => $profiles[$id]['name'] ?? $id, 'photo' => $profiles[$id]['photo'] ?? ''], $p['mentions']),
        'assigneeNames' => array_map(fn($id) => ['id' => $id, 'name' => $profiles[$id]['name'] ?? $id, 'photo' => $profiles[$id]['photo'] ?? ''], $p['assignees']),
        'authorName' => Topic::who($p['author'], $names),
        'authorPhoto' => $p['author'] === Topic::OWNER ? Inbox::HQ_PHOTO : ($profiles[$p['author']]['photo'] ?? ''),
        'comments' => count($reports),
        'lastCommentAt' => max(array_merge([''], array_map(fn($r) => $index[$r]['createdAt'], $reports), [Comment::last($p['discussion'])])),
      ];
    }
    usort($list, fn($a, $b) => strcmp(max($b['updatedAt'], $b['lastCommentAt']), max($a['updatedAt'], $a['lastCommentAt'])));
    return $list;
  }

  /** One case by "CS-7K2M9P", "#3" or 3. */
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
   * Create (no id) or change (id) a case as $by ("OWNER" or an HQ id): {title, body (or description), state, labels, mentions,
   * assignees, relevance (thread ids; topic = the old name of one, added to it)}. $note = why. Every change is logged. Returns [case, errors].
   */
  public static function save(array $in, string $by, string $note = ''): array
  {
    $by = strtoupper(trim($by)) ?: Topic::OWNER;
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
      return [null, ['Case not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : null;
    if (!isset($in['body']) && isset($in['description'])) {
      $in['body'] = $in['description'];
    }
    if (trim((string) ($in['topic'] ?? '')) !== '') {
      $in['relevance'] = array_merge((array) ($in['relevance'] ?? $old['relevance'] ?? []), [$in['topic']]);
    }
    $change = array_intersect_key($in, array_flip(['title', 'body', 'state', 'labels', 'mentions', 'assignees', 'relevance']));
    $unknown = $nobody = $lost = [];
    if (array_key_exists('relevance', $change)) {
      [$change['relevance'], $lost] = Thread::check($change['relevance'], $by, $id);
    }
    if (array_key_exists('labels', $change)) {
      [$change['labels'], $unknown] = Label::pick($change['labels']);
    }
    if (array_key_exists('mentions', $change)) {
      [$change['mentions'], $nobody] = Topic::people($change['mentions']);
    }
    if (array_key_exists('assignees', $change)) {
      [$change['assignees'], $nobody2] = Topic::people($change['assignees']);
      $nobody = array_merge($nobody, $nobody2);
    }
    $p = self::normalize(array_merge($old ?? ['author' => $by], $change));

    $errors = [];
    if ($lost) {
      $errors[] = 'Not a topic, case or report of HQ: ' . implode(', ', $lost) . '.';
    }
    if ($p['title'] === '') {
      $errors[] = 'The title is required.';
    }
    if (isset($change['state']) && !in_array($change['state'], self::STATES, true)) {
      $errors[] = 'The state is draft, open or done.';
    }
    if ($unknown) {
      $errors[] = 'Not a label of HQ: ' . implode(', ', $unknown) . '. Labels: ' . (implode(', ', array_column(Label::all(), 'id')) ?: 'none yet') . '.';
    }
    if ($nobody) {
      $errors[] = 'Not a profile of HQ: ' . implode(', ', $nobody) . ' (mention by HQ id or full name).';
    }
    if ($by !== Topic::OWNER && !Profile::get($by)) {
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
      if ($p['mentions'] !== $old['mentions']) {
        $log[] = $line('mentions', ['from' => $old['mentions'], 'to' => $p['mentions']]);
      }
      if ($p['assignees'] !== $old['assignees']) {
        $log[] = $line('assignees', ['from' => $old['assignees'], 'to' => $p['assignees']]);
      }
      if ($p['relevance'] !== $old['relevance']) {
        $log[] = $line('relevance', ['from' => $old['relevance'], 'to' => $p['relevance']]);
      }
      if ($p['state'] !== $old['state']) {
        $log[] = $line('state', ['from' => $old['state'], 'to' => $p['state']]);
      }
      if (count($log) === count($old['log'])) {
        return [self::get($p['id']), []]; // nothing changed
      }
    }
    $p['log'] = array_slice($log, -200);
    $p['readBy'] = []; // changed: the mentioned agents read it again
    $p['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $p;
    } else {
      $list[] = $p;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'case', $p['id'], $p['title'], $old ?? [], $p);
    return [self::get($p['id']), []];
  }

  /** The open cases that mention or assign an agent and that it has not read in full since their last change. */
  public static function unread(string $hqId): array
  {
    return array_values(array_filter(self::all('open'), fn($p) => (in_array($hqId, $p['mentions'], true) || in_array($hqId, $p['assignees'], true)) && (!isset($p['readBy'][$hqId]) || $p['readBy'][$hqId] < max($p['updatedAt'], $p['lastCommentAt']))));
  }

  /** A mentioned agent read the case in full (no log, no activity: only the mention hint goes). */
  public static function seen(string $id, string $hqId): void
  {
    $list = self::read();
    foreach ($list as $i => $p) {
      if (self::key((string) ($p['id'] ?? '')) === $id && (in_array($hqId, (array) ($p['mentions'] ?? []), true) || in_array($hqId, (array) ($p['assignees'] ?? []), true))) {
        $list[$i]['readBy'][$hqId] = date('c');
        self::write($list);
        return;
      }
    }
  }

  /** A comment on a case {by (HQ id or OWNER), text (Markdown, at most Inbox::WORDS words)}: [case, comment, errors]. */
  public static function comment(string $id, string $by, string $text): array
  {
    $id = self::key($id);
    $list = self::read();
    foreach ($list as $i => $p) {
      if (self::key((string) ($p['id'] ?? '')) !== $id) {
        continue;
      }
      $old = self::normalize($p);
      [$c, $errors] = Comment::make($old['discussion'], $by, $text);
      if ($errors) {
        return [null, null, $errors];
      }
      $list[$i]['discussion'] = array_merge($old['discussion'], [$c]);
      self::write($list);
      Activity::add('created', 'comment', $c['id'], "on {$old['id']}", [], $c + ['case' => $old['id']]);
      Comment::tell($old['author'], $c, "your case {$old['id']} ({$old['title']})");
      return [self::get($old['id']), $c, []];
    }
    return [null, null, ['Case not found.']];
  }

  /** Delete one comment of a case. */
  public static function uncomment(string $id, string $comment): bool
  {
    $id = self::key($id);
    $comment = strtoupper(trim($comment));
    $list = self::read();
    foreach ($list as $i => $p) {
      if (self::key((string) ($p['id'] ?? '')) !== $id) {
        continue;
      }
      $old = Comment::clean($p['discussion'] ?? []);
      $kept = array_values(array_filter($old, fn($c) => $c['id'] !== $comment));
      if (count($kept) === count($old)) {
        return false;
      }
      $list[$i]['discussion'] = $kept;
      self::write($list);
      foreach ($old as $c) {
        if ($c['id'] === $comment) {
          Activity::add('deleted', 'comment', $c['id'], "on $id", $c + ['case' => $id]);
        }
      }
      return true;
    }
    return false;
  }

  /** Delete a case (only it: its related threads stay). */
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
      Activity::add('deleted', 'case', $id, (string) ($p['title'] ?? ''), $p);
    }
    return true;
  }

  /** Every case as stored (normalized, nothing added): Thread reads it. */
  public static function rows(): array
  {
    return array_values(array_filter(array_map(fn($p) => self::normalize($p), self::read()), fn($p) => $p['id'] !== ''));
  }

  /** Record: a recorded one comes back as it was, the same id (false = that id is taken). */
  public static function back(array $p): bool
  {
    $list = self::read();
    $p = self::normalize($p);
    if ($p['id'] === '' || in_array($p['id'], array_column($list, 'id'), true)) {
      return false;
    }
    $list[] = $p;
    self::write($list);
    return true;
  }

  /** Move: take one out (no activity: Thread::move logs the move). */
  public static function take(string $id): ?array
  {
    $list = self::read();
    foreach ($list as $i => $p) {
      if (self::key((string) ($p['id'] ?? '')) === $id) {
        unset($list[$i]);
        self::write($list);
        return self::normalize($p);
      }
    }
    return null;
  }

  /** Move: a record of another kind comes in as a case, a new id; $line goes in its log. The new id. */
  public static function place(array $c, array $line): string
  {
    $list = self::read();
    $id = self::newId(array_column($list, 'id'));
    $p = self::normalize(['id' => $id, 'number' => max(array_merge([(int) floor(microtime(true) * 1000)], array_map(fn($x) => (int) ($x['number'] ?? 0) + 1, $list)))] + $c);
    $p['log'] = array_slice(array_merge($p['log'], [$line + ['to' => $id]]), -200);
    $p['updatedAt'] = $line['at'];
    $list[] = $p;
    self::write($list);
    return $id;
  }
}
