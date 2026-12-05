<?php

namespace Headquarters;

/**
 * Report
 *
 * What an agent reports to the owner: who (a profile), the subject and the description (Markdown). CRUD on the dashboard
 * (Report page); an agent sends its own with the MCP tool send_report. A report with "topic" is listed in a Main-Frame
 * topic (Topic): one topic, many reports, the agents who took part. The owner writes too (profile "OWNER"). Stored in storage/reports.json:
 *   [{id "RP-7K2M9P" (made by HQ, like an HQ id: reports get deleted, so no 1, 2, 3), number (internal order, never shown;
 *     the dashboard popup asks for the ones after it), profile (HQ id or OWNER = HQ), topic (TP id, or ''), subject, description,
 *     state (open | done, like a topic: the owner marks one done once dealt with; an old closed reads as done), createdAt, updatedAt}]
 * Old files are moved once: "r-3" ids get a new id, "message" becomes "description".
 */
class Report
{
  public const STATES = ['open', 'done'];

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
  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'RP-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  private static function write(array $list): void
  {
    file_put_contents(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
  }

  private static function normalize(array $r): array
  {
    return [
      'id' => (string) ($r['id'] ?? ''),
      'number' => (int) ($r['number'] ?? 0),
      'profile' => strtoupper(trim((string) ($r['profile'] ?? ''))),
      'topic' => Topic::key((string) ($r['topic'] ?? $r['post'] ?? '')),
      'subject' => Headquarters::cut(trim((string) ($r['subject'] ?? '')), 200),
      'description' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($r['description'] ?? $r['message'] ?? ''))), 10000),
      'state' => in_array($r['state'] ?? 'open', ['done', 'closed'], true) ? 'done' : 'open',
      'createdAt' => (string) ($r['createdAt'] ?? ''),
      'updatedAt' => (string) ($r['updatedAt'] ?? ''),
    ];
  }

  /**
   * Every report, newest first; profileName + photo added. profile = one profile's; topic = '' every report,
   * 'none' only the ones on no topic, 'any' only the ones on a topic, or one topic's (its thread).
   */
  public static function all(string $profile = '', string $topic = ''): array
  {
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $list = [];
    foreach (self::read() as $r) {
      $r = self::normalize($r);
      $onPost = $topic === '' || ($topic === 'none' ? $r['topic'] === '' : ($topic === 'any' ? $r['topic'] !== '' : $r['topic'] === strtoupper($topic)));
      if ($r['id'] !== '' && $onPost && ($profile === '' || $r['profile'] === strtoupper($profile))) {
        $p = $profiles[$r['profile']] ?? null;
        $list[] = $r + ['profileName' => $r['profile'] === Topic::OWNER ? 'HQ' : ($p['name'] ?? ''), 'photo' => $r['profile'] === Topic::OWNER ? Inbox::HQ_PHOTO : ($p['photo'] ?? '')];
      }
    }
    usort($list, fn($a, $b) => strcmp($b['createdAt'], $a['createdAt']) ?: $b['number'] <=> $a['number']);
    return $list;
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

  /**
   * Create (no id) or update (id) {profile, topic, subject, description (or message, the old name)}. On a topic the subject
   * may be left out ("Re: <the topic's title>"). Returns [report, errors].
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
    $r = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['profile', 'topic', 'subject', 'description', 'state']))));
    $errors = [];
    if ($r['profile'] === '' || ($r['profile'] !== Topic::OWNER && !Profile::get($r['profile']))) {
      $errors[] = 'Pick the profile (who reports).';
    }
    if ($r['topic'] !== '') {
      $topic = Topic::get($r['topic']);
      if (!$topic) {
        $errors[] = "Topic {$r['topic']} is not on the Main-Frame.";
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
    if ($index !== null) {
      $list[$index] = $r;
    } else {
      $list[] = $r;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'report', $r['id'], $r['subject'], $old, $r);
    return [self::get($r['id']), []];
  }

  /** Delete the reports on a topic (the topic was deleted). */
  public static function deleteFor(string $topic): void
  {
    $topic = strtoupper(trim($topic));
    $list = self::read();
    $kept = array_filter($list, fn($r) => Topic::key((string) ($r['topic'] ?? $r['post'] ?? '')) !== Topic::key($topic));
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
}
