<?php

namespace Headquarters;

/**
 * Report
 *
 * What an agent reports to the owner: who (a profile), the subject and the description (Markdown). CRUD on the dashboard
 * (Report page); an agent sends its own with the MCP tool send_report. A report with "topic" is listed in a
 * topic (Topic); one with "case" in a case (Cases: Topic → Case → Report; its topic follows the case). Mentions call agents in,
 * like a topic. The owner writes too (profile "OWNER"). Stored in storage/reports.json:
 *   [{id "RP-7K2M9P" (made by HQ, like an HQ id: reports get deleted, so no 1, 2, 3), number (internal order, never shown;
 *     the dashboard popup asks for the ones after it), profile (HQ id or OWNER = HQ), topic (TP id, or ''), case (CS id, or ''),
 *     mentions (HQ ids), assignees (HQ ids: who owns the work), readBy {HQ id: when}, subject, description,
 *     state (open | done, like a topic: the owner marks one done once dealt with; an old closed reads as done),
 *     comments [{id "CM-…", by (HQ id or OWNER), text (plain, at most Inbox::WORDS words), createdAt}], createdAt, updatedAt}]
 * Comments: the owner on the dashboard (api/report/comment), agents with comment_report; the report's author hears of
 * a comment by someone else in its inbox.
 * Old files are moved once: "r-3" ids get a new id, "message" becomes "description".
 */
class Report
{
  /** draft (being written: only its author and the owner see it) → open → done, like a topic and a case. */
  public const STATES = ['draft', 'open', 'done'];

  private static function file(): string
  {
    return Headquarters::storage() . '/reports.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $list = is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    $moved = false;
    foreach ($list as &$r) {
      if (!preg_match('~^RP-[A-Z0-9]{6}$~', (string) ($r['id'] ?? ''))) {
        $r['id'] = self::newId(array_column($list, 'id'));
        $moved = true;
      }
      if (array_key_exists('message', $r)) {
        $r['description'] = $r['description'] ?? $r['message'];
        unset($r['message']);
        $moved = true;
      }
    }
    unset($r);
    if ($moved) {
      self::write($list);
    }
    return $list;
  }

  /** A new report id: "RP-" + 6 letters/digits (no 0/O/1/I). */
  private static function newId(array $taken, string $prefix = 'RP-'): string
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

  private static function write(array $list): void
  {
    Headquarters::put(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  private static function normalize(array $r): array
  {
    return [
      'id' => (string) ($r['id'] ?? ''),
      'number' => (int) ($r['number'] ?? 0),
      'profile' => strtoupper(trim((string) ($r['profile'] ?? ''))),
      'topic' => Topic::key((string) ($r['topic'] ?? $r['post'] ?? '')),
      'case' => Cases::key((string) ($r['case'] ?? '')),
      'mentions' => array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)), (array) ($r['mentions'] ?? []))))),
      'assignees' => array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)), (array) ($r['assignees'] ?? []))))),
      'readBy' => array_filter((array) ($r['readBy'] ?? []), 'is_string'),
      'subject' => Headquarters::cut(trim((string) ($r['subject'] ?? '')), 200),
      'description' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($r['description'] ?? $r['message'] ?? ''))), 10000),
      'state' => in_array($r['state'] ?? 'open', ['done', 'closed'], true) ? 'done' : (($r['state'] ?? '') === 'draft' ? 'draft' : 'open'),
      'comments' => array_values(array_map(fn($c) => [
        'id' => (string) ($c['id'] ?? ''), 'by' => strtoupper((string) ($c['by'] ?? '')),
        'text' => (string) ($c['text'] ?? ''), 'createdAt' => (string) ($c['createdAt'] ?? ''),
      ], array_filter((array) ($r['comments'] ?? []), 'is_array'))),
      'createdAt' => (string) ($r['createdAt'] ?? ''),
      'updatedAt' => (string) ($r['updatedAt'] ?? ''),
    ];
  }

  /** A comment on a report {by (HQ id or OWNER), text (plain, at most Inbox::WORDS words)}. Returns [report, comment, errors]. */
  public static function comment(string $id, string $by, string $text): array
  {
    $id = strtoupper(trim($id));
    $text = Headquarters::cut(trim(str_replace("\r\n", "\n", $text)), 4000);
    $words = count(preg_split('~\s+~u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    $list = self::read();
    $index = null;
    foreach ($list as $i => $r) {
      if (($r['id'] ?? '') === $id) {
        $index = $i;
      }
    }
    $errors = array_values(array_filter([
      $index === null ? 'Report not found.' : '',
      $text === '' ? 'The comment is required.' : '',
      $words > Inbox::WORDS ? "The comment has $words words: at most " . Inbox::WORDS . '.' : '',
    ]));
    if ($errors) {
      return [null, null, $errors];
    }
    $old = self::normalize($list[$index]);
    $c = ['id' => self::newId(array_column($old['comments'], 'id'), 'CM-'), 'by' => strtoupper($by), 'text' => $text, 'createdAt' => date('c')];
    $list[$index] = ['comments' => array_merge($old['comments'], [$c])] + $old;
    self::write($list);
    Activity::add('created', 'comment', $c['id'], "on {$old['id']}", [], $c + ['report' => $old['id']]);
    if ($old['profile'] !== $c['by'] && $old['profile'] !== Topic::OWNER && Profile::get($old['profile'])) {
      // the author hears of it in its inbox (the comment fits: the inbox takes Inbox::WORDS words)
      $head = "Comment {$c['id']} on your report {$old['id']}:";
      $room = Inbox::WORDS - count(preg_split('~\s+~u', $head));
      $words = preg_split('~(\s+)~u', $text, -1, PREG_SPLIT_NO_EMPTY);
      Inbox::send($c['by'] === Topic::OWNER ? Inbox::HQ : $c['by'], $old['profile'], $head . "\n" . (count($words) > $room ? implode(' ', array_slice($words, 0, $room - 1)) . ' …' : $text));
    }
    return [self::get($old['id']), $c, []];
  }

  /** Delete one comment of a report. */
  public static function uncomment(string $id, string $comment): bool
  {
    $id = strtoupper(trim($id));
    $comment = strtoupper(trim($comment));
    $list = self::read();
    foreach ($list as $i => $r) {
      if (($r['id'] ?? '') !== $id) {
        continue;
      }
      $old = self::normalize($r);
      $kept = array_values(array_filter($old['comments'], fn($c) => $c['id'] !== $comment));
      if (count($kept) === count($old['comments'])) {
        return false;
      }
      $list[$i] = ['comments' => $kept] + $old;
      self::write($list);
      foreach ($old['comments'] as $c) {
        if ($c['id'] === $comment) {
          Activity::add('deleted', 'comment', $c['id'], "on $id", $c + ['report' => $id]);
        }
      }
      return true;
    }
    return false;
  }

  /**
   * Every report, newest first; profileName + photo added. profile = one profile's; topic = '' every report,
   * 'none' only the ones on no topic, 'any' only the ones on a topic, or one topic's (its thread).
   */
  public static function all(string $profile = '', string $topic = '', string $case = '', string $mention = '', string $assignee = ''): array
  {
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $list = [];
    foreach (self::read() as $r) {
      $r = self::normalize($r);
      $onPost = $topic === '' || ($topic === 'none' ? $r['topic'] === '' : ($topic === 'any' ? $r['topic'] !== '' : $r['topic'] === strtoupper($topic)));
      $onCase = $case === '' || ($case === 'none' ? $r['case'] === '' : ($case === 'any' ? $r['case'] !== '' : $r['case'] === Cases::key($case)));
      if ($r['id'] !== '' && $onPost && $onCase && ($mention === '' || in_array(strtoupper($mention), $r['mentions'], true)) && ($assignee === '' || in_array(strtoupper($assignee), $r['assignees'], true)) && ($profile === '' || $r['profile'] === strtoupper($profile))) {
        $p = $profiles[$r['profile']] ?? null;
        $r['comments'] = array_map(fn($c) => $c + [
          'byName' => $c['by'] === Topic::OWNER ? 'HQ' : ($profiles[$c['by']]['name'] ?? $c['by']),
          'byPhoto' => $c['by'] === Topic::OWNER ? Inbox::HQ_PHOTO : ($profiles[$c['by']]['photo'] ?? ''),
        ], $r['comments']);
        $r['mentionNames'] = array_map(fn($id) => ['id' => $id, 'name' => $profiles[$id]['name'] ?? $id, 'photo' => $profiles[$id]['photo'] ?? ''], $r['mentions']);
        $r['assigneeNames'] = array_map(fn($id) => ['id' => $id, 'name' => $profiles[$id]['name'] ?? $id, 'photo' => $profiles[$id]['photo'] ?? ''], $r['assignees']);
        $list[] = $r +['profileName' => $r['profile'] === Topic::OWNER ? 'HQ' : ($p['name'] ?? ''), 'photo' => $r['profile'] === Topic::OWNER ? Inbox::HQ_PHOTO : ($p['photo'] ?? '')];
      }
    }
    usort($list, fn($a, $b) => strcmp($b['createdAt'], $a['createdAt']) ?: $b['number'] <=> $a['number']);
    return $list;
  }

  /** Another agent sees a report unless it is a draft: a draft only its author (and the owner on the dashboard). */
  public static function visible(array $r, string $hqId): bool
  {
    return $r['state'] !== 'draft' || $r['profile'] === $hqId;
  }

  public static function get(string $id): ?array
  {
    $id = strtoupper(trim($id));
    foreach (self::all() as $r) {
      if ($r['id'] === $id) {
        return $r;
      }
    }
    return null;
  }

  /** A topic (or a case: $case) opened (again): every report on it is open too. The ids opened. */
  public static function reopen(string $topic, string $case = ''): array
  {
    $list = self::read();
    $opened = [];
    $now = date('c');
    foreach ($list as $i => $r) {
      $old = self::normalize($r);
      if (($case !== '' ? $old['case'] !== Cases::key($case) : $old['topic'] !== $topic) || $old['state'] !== 'done') { // open already, or a draft (never touched)
        continue;
      }
      $list[$i] = ['state' => 'open', 'updatedAt' => $now] + $old;
      $opened[] = $old['id'];
      Activity::add('changed', 'report', $old['id'], $old['subject'], $old, $list[$i]);
    }
    if ($opened) {
      self::write($list);
    }
    return $opened;
  }

  /** A topic (or a case: $case) marked done: its open reports are done too. The ids done. */
  public static function finish(string $topic, string $case = ''): array
  {
    $list = self::read();
    $done = [];
    $now = date('c');
    foreach ($list as $i => $r) {
      $old = self::normalize($r);
      if (($case !== '' ? $old['case'] !== Cases::key($case) : $old['topic'] !== $topic) || $old['state'] !== 'open') { // done already, or a draft (never touched)
        continue;
      }
      $list[$i] = ['state' => 'done', 'updatedAt' => $now] + $old;
      $done[] = $old['id'];
      Activity::add('changed', 'report', $old['id'], $old['subject'], $old, $list[$i]);
    }
    if ($done) {
      self::write($list);
    }
    return $done;
  }

  /**
   * Create (no id) or update (id) {profile, case, topic, mentions, subject, description (or message, the old name)}. On a case (its
   * topic follows it) or a topic the subject may be left out ("Re: <its title>"). Returns [report, errors].
   */
  public static function save(array $in): array
  {
    if (!isset($in['description']) && isset($in['message'])) {
      $in['description'] = $in['message'];
    }
    $list = self::read();
    $id = strtoupper(trim((string) ($in['id'] ?? '')));
    $index = null;
    foreach ($list as $i => $r) {
      if ($id !== '' && ($r['id'] ?? '') === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['Report not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    if (!isset($in['topic']) && isset($in['post'])) {
      $in['topic'] = $in['post']; // the old name
    }
    $nobody = [];
    if (array_key_exists('mentions', $in)) {
      [$in['mentions'], $nobody] = Topic::people($in['mentions']);
    }
    if (array_key_exists('assignees', $in)) {
      [$in['assignees'], $nobody2] = Topic::people($in['assignees']);
      $nobody = array_merge($nobody, $nobody2);
    }
    $r = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['profile', 'case', 'topic', 'mentions', 'assignees', 'subject', 'description', 'state']))));
    $errors = [];
    if ($nobody) {
      $errors[] = 'Not a profile of HQ: ' . implode(', ', $nobody) . ' (mention by HQ id or full name).';
    }
    if ($r['case'] !== '') {
      $case = Cases::get($r['case']);
      if (!$case) {
        $errors[] = "Case {$r['case']} is not in HQ.";
      } else {
        $r['case'] = $case['id'];
        $r['topic'] = $case['topic']; // a case's report is on its topic too
        if ($r['subject'] === '') {
          $r['subject'] = Headquarters::cut('Re: ' . $case['title'], 200);
        }
      }
    }
    if ($r['profile'] === '' || ($r['profile'] !== Topic::OWNER && !Profile::get($r['profile']))) {
      $errors[] = 'Pick the profile (who reports).';
    }
    if ($r['topic'] !== '') {
      $topic = Topic::get($r['topic']);
      if (!$topic) {
        $errors[] = "Topic {$r['topic']} is not on the Topic board.";
      } else {
        $r['topic'] = $topic['id'];
        if ($r['subject'] === '') {
          $r['subject'] = Headquarters::cut('Re: ' . $topic['title'], 200);
        }
      }
    }
    if ($r['subject'] === '') {
      $errors[] = 'The subject is required.';
    }
    if ($r['description'] === '') {
      $errors[] = 'The description is required.';
    }
    if ($errors) {
      return [null, $errors];
    }
    $now = date('c');
    if ($index === null) {
      // grows even after deletes (the dashboard popup asks for the ones after the last it saw)
      $r['number'] = max(array_merge([(int) floor(microtime(true) * 1000)], array_map(fn($x) => (int) ($x['number'] ?? 0) + 1, $list)));
      $r['id'] = self::newId(array_column($list, 'id'));
      $r['createdAt'] = $now;
    }
    $r['updatedAt'] = $now;
    if ($old && $old['state'] === 'draft' && $r['state'] !== 'draft') {
      // published: a new number, so the dashboard pops it up now
      $r['number'] = max(array_merge([(int) floor(microtime(true) * 1000)], array_map(fn($x) => (int) ($x['number'] ?? 0) + 1, $list)));
    }
    if (!$old || ($old['state'] === 'draft' && $r['state'] !== 'draft') || $r['description'] !== $old['description'] || $r['subject'] !== $old['subject'] || $r['mentions'] !== $old['mentions'] || $r['assignees'] !== $old['assignees']) {
      $r['readBy'] = []; // changed: the mentioned agents read it again
    }
    if ($index !== null) {
      $list[$index] = $r;
    } else {
      $list[] = $r;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'report', $r['id'], $r['subject'], $old, $r);
    return [self::get($r['id']), []];
  }

  /** Delete the reports on a topic (or a case: $case) that was deleted. */
  public static function deleteFor(string $topic, string $case = ''): void
  {
    $topic = strtoupper(trim($topic));
    $list = self::read();
    $kept = array_filter($list, fn($r) => $case !== '' ? Cases::key((string) ($r['case'] ?? '')) !== Cases::key($case) : Topic::key((string) ($r['topic'] ?? $r['post'] ?? '')) !== Topic::key($topic));
    if (count($kept) !== count($list)) {
      self::write($kept);
      foreach (array_diff_key($list, $kept) as $r) {
        Activity::add('deleted', 'report', (string) ($r['id'] ?? ''), (string) ($r['subject'] ?? ''), $r);
      }
    }
  }

  public static function delete(string $id): bool
  {
    $list = self::read();
    $id = strtoupper(trim($id));
    $kept = array_filter($list, fn($r) => ($r['id'] ?? '') !== $id);
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $r) {
      Activity::add('deleted', 'report', $id, (string) ($r['subject'] ?? ''), $r);
    }
    return true;
  }
  /** The open reports that mention or assign an agent and that it has not read since their last change. */
  public static function unread(string $hqId): array
  {
    return array_values(array_filter(self::all(), fn($r) => (in_array($hqId, $r['mentions'], true) || in_array($hqId, $r['assignees'], true)) && $r['state'] === 'open' && $r['profile'] !== $hqId && !isset($r['readBy'][$hqId])));
  }

  /** A mentioned agent read the report (no activity: only the mention hint goes). */
  public static function seen(string $id, string $hqId): void
  {
    $list = self::read();
    foreach ($list as $i => $r) {
      if (($r['id'] ?? '') === $id && (in_array($hqId, (array) ($r['mentions'] ?? []), true) || in_array($hqId, (array) ($r['assignees'] ?? []), true)) && !isset($r['readBy'][$hqId])) {
        $list[$i]['readBy'][$hqId] = date('c');
        self::write($list);
        return;
      }
    }
  }
}
