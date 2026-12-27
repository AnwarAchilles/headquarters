<?php

namespace Headquarters;

/**
 * Record
 *
 * Topics, cases and reports that are dealt with leave their tabs and go into a record (1.4.0), so the threads do not pile
 * up. A record is a folder: storage/records/RC-XXXXXX/ with record.json {id, title, summary (Markdown: the context
 * compacted, written by the agent that records), by, createdAt, updatedAt, items [{id, kind, title, state, author,
 * createdAt, relevance}], log} and one <ID>.json per thread, as it was (author, dates, text, comments, log, relevance).
 * An id in a record answers where it is (Thread::hint) and still counts in relevance. Restore = the file goes back to
 * its store with the same id; an empty record is gone. Any state may be recorded. The right: thread_record.
 */
class Record
{
  public static function dir(): string
  {
    return Headquarters::storage() . '/records';
  }

  public static function valid(string $id): bool
  {
    return (bool) preg_match('~^RC-[A-Z0-9]{6}$~', $id);
  }

  private static function newId(): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'RC-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (is_dir(self::dir() . "/$id"));
    return $id;
  }

  /** What changed on disk (Thread reads again on a change). */
  public static function sign(): string
  {
    $s = '';
    foreach (glob(self::dir() . '/RC-*/record.json') ?: [] as $f) {
      $s .= basename(dirname($f)) . ':' . filemtime($f) . ':' . filesize($f) . ';';
    }
    return $s;
  }

  /** One record's record.json (null = none). */
  public static function get(string $id): ?array
  {
    $id = strtoupper(trim($id));
    if (!self::valid($id) || !is_file($f = self::dir() . "/$id/record.json")) {
      return null;
    }
    $m = json_decode((string) file_get_contents($f), true);
    if (!is_array($m)) {
      return null;
    }
    return [
      'id' => $id, 'title' => (string) ($m['title'] ?? ''), 'summary' => (string) ($m['summary'] ?? ''),
      'labels' => array_values(array_unique(array_filter(array_map(fn($x) => Label::key((string) $x), (array) ($m['labels'] ?? []))))),
      'by' => (string) ($m['by'] ?? Topic::OWNER), 'createdAt' => (string) ($m['createdAt'] ?? ''), 'updatedAt' => (string) ($m['updatedAt'] ?? ''),
      'items' => array_values(array_filter((array) ($m['items'] ?? []), fn($x) => is_array($x) && Thread::valid((string) ($x['id'] ?? '')))),
      'log' => array_values(array_filter((array) ($m['log'] ?? []), 'is_array')),
    ];
  }

  /** Every record, the newest change first. */
  public static function all(): array
  {
    $out = [];
    foreach (glob(self::dir() . '/RC-*/record.json') ?: [] as $f) {
      if ($r = self::get(basename(dirname($f)))) {
        $out[] = $r;
      }
    }
    usort($out, fn($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
    return $out;
  }

  /** For the dashboard and MCP: the names added. */
  public static function view(array $r): array
  {
    $name = fn($id) => $id === Topic::OWNER ? 'HQ' : (Profile::get($id)['name'] ?? $id);
    $r['byName'] = $name($r['by']);
    foreach ($r['items'] as &$x) {
      $x['authorName'] = $name((string) ($x['author'] ?? ''));
    }
    unset($x);
    return $r;
  }

  /** One thread in a record, in full (null = not there). */
  public static function item(string $rc, string $id): ?array
  {
    $rc = strtoupper(trim($rc));
    $id = strtoupper(trim($id));
    if (!self::valid($rc) || !Thread::valid($id) || !is_file($f = self::dir() . "/$rc/$id.json")) {
      return null;
    }
    $p = json_decode((string) file_get_contents($f), true);
    return is_array($p) ? $p : null;
  }

  /** Thread id => the record that holds it. */
  public static function where(): array
  {
    $map = [];
    foreach (self::all() as $r) {
      foreach ($r['items'] as $x) {
        $map[$x['id']] = $r['id'];
      }
    }
    return $map;
  }

  private static function save(array $r): void
  {
    $dir = self::dir() . "/{$r['id']}";
    if (!is_dir($dir)) {
      @mkdir($dir, 0777, true);
    }
    $r['log'] = array_slice($r['log'], -200);
    Headquarters::put("$dir/record.json", json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    Thread::forget();
  }

  /**
   * Make a record (or add to one: $rc), as $by (OWNER or an HQ id): the threads $ids leave their stores and go in.
   * $related = their related threads go in too (one step). $labels = its labels (null = keep them; [] = none).
   * Returns [the record, errors]; nothing moves on an error.
   */
  public static function write(string $rc, array $ids, string $title, string $summary, string $by, bool $related = false, ?array $labels = null): array
  {
    $by = strtoupper(trim($by)) ?: Topic::OWNER;
    $rc = strtoupper(trim($rc));
    $old = $rc !== '' ? self::get($rc) : null;
    if ($rc !== '' && !$old) {
      return [null, ["No record \"$rc\"."]];
    }
    $index = Thread::index();
    $take = $errors = [];
    foreach ($ids as $x) {
      $x = trim((string) $x);
      if ($x === '') {
        continue;
      }
      $id = Thread::resolve($x);
      $t = $index[$id] ?? null;
      if (!$t || ($t['state'] === 'draft' && $by !== Topic::OWNER && $t['author'] !== $by)) {
        $errors[] = "No topic, case or report \"$x\".";
      } elseif (!empty($t['record'])) {
        $errors[] = "$id is in record {$t['record']} already.";
      } else {
        $take[$id] = true;
        if ($related) {
          foreach ($t['related'] as $o) {
            $u = $index[$o];
            if (empty($u['record']) && ($u['state'] !== 'draft' || $by === Topic::OWNER || $u['author'] === $by)) {
              $take[$o] = true;
            }
          }
        }
      }
    }
    $title = Headquarters::cut(trim($title), 200);
    $summary = Headquarters::cut(trim($summary), 60000);
    if (!$old && !$take) {
      $errors[] = 'ids: the topics, cases and reports to record.';
    }
    if (!$old && $title === '') {
      $errors[] = 'title: what this record is about.';
    }
    if ($labels !== null) {
      [$labels, $unknown] = Label::pick($labels);
      if ($unknown) {
        $errors[] = 'Not a label of HQ: ' . implode(', ', $unknown) . ' (Dataset → Label lists them).';
      }
    }
    if ($errors) {
      return [null, array_values(array_unique($errors))];
    }
    $now = date('c');
    $r = $old ?: ['id' => self::newId(), 'title' => '', 'summary' => '', 'labels' => [], 'by' => $by, 'createdAt' => $now, 'updatedAt' => $now, 'items' => [], 'log' => []];
    $changed = [];
    if ($title !== '' && $title !== $r['title']) {
      $r['title'] = $title;
      $changed[] = 'title';
    }
    if ($summary !== '' && $summary !== $r['summary']) {
      $r['summary'] = $summary;
      $changed[] = 'summary';
    }
    if ($labels !== null && $labels !== ($r['labels'] ?? [])) {
      $r['labels'] = $labels;
      $changed[] = 'labels';
    }
    $dir = self::dir() . "/{$r['id']}";
    if (!is_dir($dir)) {
      @mkdir($dir, 0777, true);
    }
    $in = [];
    foreach (array_keys($take) as $id) {
      $kind = Thread::kind($id);
      $p = match ($kind) { 'topic' => Topic::take($id), 'case' => Cases::take($id), default => Report::take($id) };
      if (!$p) {
        continue;
      }
      $p['log'] = array_slice(array_merge((array) ($p['log'] ?? []), [['at' => $now, 'by' => $by, 'action' => 'recorded', 'record' => $r['id']]]), -200);
      Headquarters::put("$dir/$id.json", json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      $t = $index[$id];
      $r['items'][] = ['id' => $id, 'kind' => $kind, 'title' => $t['title'], 'state' => $t['state'], 'author' => $t['author'], 'createdAt' => $t['createdAt'], 'relevance' => $t['relevance']];
      $in[] = $id;
      Activity::add('recorded', $kind, $id, $t['title'], $p, ['record' => $r['id']]);
    }
    $r['updatedAt'] = $now;
    $r['log'][] = ['at' => $now, 'by' => $by, 'action' => $old ? 'changed' : 'created'] + ($in ? ['ids' => $in] : []) + ($changed ? ['fields' => $changed] : []);
    self::save($r);
    if (!$old) {
      Activity::add('created', 'record', $r['id'], $r['title'], [], ['items' => $in]);
    }
    self::tell($r, $in, $by, 'put in record');
    return [$r, []];
  }

  /** Restore: the threads $ids (none = all) go back to their stores with their own ids; an empty record is gone. */
  public static function restore(string $rc, array $ids, string $by): array
  {
    $by = strtoupper(trim($by)) ?: Topic::OWNER;
    $r = self::get($rc);
    if (!$r) {
      return [null, ["No record \"$rc\"."]];
    }
    $want = array_map(fn($x) => strtoupper(trim((string) $x)), array_filter($ids, fn($x) => trim((string) $x) !== ''));
    $have = array_column($r['items'], 'id');
    if ($lost = array_diff($want, $have)) {
      return [null, ['Not in ' . $r['id'] . ': ' . implode(', ', $lost) . '.']];
    }
    $want = $want ?: $have;
    $now = date('c');
    $back = $errors = [];
    foreach ($want as $id) {
      $p = self::item($r['id'], $id);
      if (!$p) {
        $errors[] = "$id: its file is missing.";
        continue;
      }
      $p['log'] = array_slice(array_merge((array) ($p['log'] ?? []), [['at' => $now, 'by' => $by, 'action' => 'restored', 'record' => $r['id']]]), -200);
      $ok = match (Thread::kind($id)) { 'topic' => Topic::back($p), 'case' => Cases::back($p), default => Report::back($p) };
      if (!$ok) {
        $errors[] = "$id: that id is in use.";
        continue;
      }
      @unlink(self::dir() . "/{$r['id']}/$id.json");
      $back[] = $id;
      Activity::add('restored', Thread::kind($id), $id, (string) ($p['title'] ?? $p['subject'] ?? ''), [], ['record' => $r['id']]);
    }
    $r['items'] = array_values(array_filter($r['items'], fn($x) => !in_array($x['id'], $back, true)));
    if (!$r['items']) {
      foreach (glob(self::dir() . "/{$r['id']}/*") ?: [] as $f) {
        @unlink($f);
      }
      @rmdir(self::dir() . "/{$r['id']}");
      Thread::forget();
      Activity::add('deleted', 'record', $r['id'], $r['title'], $r, []);
    } else {
      $r['updatedAt'] = $now;
      $r['log'][] = ['at' => $now, 'by' => $by, 'action' => 'restored', 'ids' => $back];
      self::save($r);
    }
    self::tell($r, $back, $by, 'restored from record');
    return [['record' => $r['items'] ? $r['id'] : '', 'restored' => $back], $errors];
  }

  /** The authors hear of it in their inbox (not the one who did it, not the owner). */
  private static function tell(array $r, array $ids, string $by, string $what): void
  {
    $per = [];
    foreach ($r['items'] as $x) {
      if (in_array($x['id'], $ids, true)) {
        $per[$x['author']][] = $x['id'];
      }
    }
    foreach (array_diff($ids, array_column($r['items'], 'id')) as $id) {
      $p = Thread::index()[$id] ?? null; // restored: back in its store
      if ($p) {
        $per[$p['author']][] = $id;
      }
    }
    $who = $by === Topic::OWNER ? 'HQ' : (Profile::get($by)['name'] ?? $by);
    foreach ($per as $author => $list) {
      if ($author !== $by && $author !== Topic::OWNER && Profile::get($author)) {
        Inbox::send($by === Topic::OWNER ? Inbox::HQ : $by, $author, 'Your ' . implode(', ', $list) . " was $what {$r['id']} ({$r['title']}) by $who. "
          . 'You are still its author; its text, comments and log stay.' . ($what === 'put in record' ? " read_record id={$r['id']}" : ''));
      }
    }
  }
}
