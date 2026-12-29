<?php

namespace Headquarters;

/**
 * Thread
 *
 * Topic, Case and Report stand on their own (1.4.0): no parent, no child. A record names the threads it relates to in
 * relevance [TP-…, CS-…, RP-…]; the link reads both ways (related = its own relevance + every record that names it).
 * A state or a delete touches only that record. (Before: a report had topic + case, a case had topic: read once as its
 * relevance.)
 *
 * Move (the right thread_move): a record becomes another kind (a topic that should have been a report…). It gets a new id
 * of that kind; the old id points to it (storage/thread-moves.json {old: new}, read by every lookup and every relevance).
 * Its author, dates, text, state, labels, mentions, assignees, comments, log and relevance stay; the log says who moved it.
 *
 * Record (the right thread_record, core/Record.php): threads leave their stores into a record RC-XXXXXX; the index still
 * holds them (record = its id), so relevance and related keep them; a lookup of their id answers where they are.
 */
class Thread
{
  /** Id prefix => kind. */
  public const KINDS = ['TP' => 'topic', 'CS' => 'case', 'RP' => 'report'];

  private static ?array $index = null;
  private static ?array $moves = null;
  private static string $seen = '';
  private static float $checked = 0.0;

  /**
   * The stores as they are on disk (another process may have written them): a change = read again. The disk is looked at
   * once a second at most (a glob over every record each call made the Thread page slow): this process's own writes call
   * forget(), which looks again at once.
   */
  private static function fresh(): void
  {
    if (self::$seen !== '' && microtime(true) - self::$checked < 1.0) {
      return;
    }
    self::$checked = microtime(true);
    clearstatcache();
    $sign = '';
    foreach (['topics.json', 'cases.json', 'reports.json', 'thread-moves.json'] as $f) {
      $p = Headquarters::storage() . '/' . $f;
      $sign .= is_file($p) ? filemtime($p) . ':' . filesize($p) . ';' : '-;';
    }
    $sign .= Record::sign();
    if ($sign !== self::$seen) {
      self::$seen = $sign;
      self::$index = null;
      self::$moves = null;
    }
  }

  /** topic | case | report by the id's prefix ('' = not a thread id). */
  public static function kind(string $id): string
  {
    $id = strtoupper(trim($id));
    return self::valid($id) ? self::KINDS[substr($id, 0, 2)] : '';
  }

  public static function valid(string $id): bool
  {
    return (bool) preg_match('~^(TP|CS|RP)-[A-Z0-9]{6}$~', $id);
  }

  /** Forget what was read: a store changed. */
  public static function forget(): void
  {
    self::$index = null;
    self::$moves = null;
    self::$seen = '';
  }

  /* ---------- moves: old id => new id ---------- */

  private static function movesFile(): string
  {
    return Headquarters::storage() . '/thread-moves.json';
  }

  public static function moves(): array
  {
    self::fresh();
    if (self::$moves === null) {
      $data = is_file(self::movesFile()) ? json_decode((string) file_get_contents(self::movesFile()), true) : null;
      self::$moves = is_array($data) ? array_filter($data, 'is_string') : [];
    }
    return self::$moves;
  }

  /** An id as it is now: an old (moved) id gives its new one. */
  public static function resolve(string $id): string
  {
    $id = strtoupper(trim($id));
    $moves = self::moves();
    for ($n = 0; isset($moves[$id]) && $n < 20; $n++) {
      $id = $moves[$id];
    }
    return $id;
  }

  /** A line for an id that was moved or recorded ('' = neither). */
  public static function hint(string $id): string
  {
    $id = strtoupper(trim($id));
    $to = self::resolve($id);
    if ($to !== $id) {
      return "$id was moved: it is now " . self::kind($to) . " $to." . (($rc = self::index()[$to]['record'] ?? '') ? " It is in record $rc (read_record id=$rc)." : '');
    }
    return ($rc = self::index()[$id]['record'] ?? '') ? "$id is in record $rc (read_record id=$rc), no longer in its tab." : '';
  }

  /* ---------- relevance ---------- */

  /** Relevance as stored: thread ids, upper case, unique, never itself; a moved id becomes its new one. */
  public static function clean($list, string $self = ''): array
  {
    $list = is_array($list) ? $list : preg_split('~[\s,]+~', (string) $list, -1, PREG_SPLIT_NO_EMPTY);
    $self = strtoupper(trim($self));
    $out = [];
    foreach ($list as $x) {
      $x = self::resolve((string) $x);
      if (self::valid($x) && $x !== $self) {
        $out[] = $x;
      }
    }
    return array_values(array_unique($out));
  }

  /** For a save: [the ids found, the ones not in HQ]. Another agent's draft is not found (the owner sees every one). */
  public static function check($list, string $by, string $self = ''): array
  {
    $list = is_array($list) ? $list : preg_split('~[\s,]+~', (string) $list, -1, PREG_SPLIT_NO_EMPTY);
    $index = self::index();
    $ids = $missing = [];
    foreach ($list as $x) {
      $x = trim((string) $x);
      if ($x === '') {
        continue;
      }
      $id = self::resolve($x);
      $r = $index[$id] ?? null;
      if (!$r || ($r['state'] === 'draft' && $r['author'] !== $by && $by !== Topic::OWNER)) {
        $missing[] = $x;
      } elseif ($id !== strtoupper(trim($self))) {
        $ids[] = $id;
      }
    }
    return [array_values(array_unique($ids)), $missing];
  }

  /** Every topic, case and report: id => {kind, title, state, author, createdAt, relevance, related, record? (in a record: its id)}. */
  public static function index(): array
  {
    self::fresh();
    if (self::$index !== null) {
      return self::$index;
    }
    $ix = [];
    foreach (Topic::rows() as $p) {
      $ix[$p['id']] = ['kind' => 'topic', 'title' => $p['title'], 'state' => $p['state'], 'author' => $p['author'], 'createdAt' => $p['createdAt'], 'relevance' => $p['relevance']];
    }
    foreach (Cases::rows() as $p) {
      $ix[$p['id']] = ['kind' => 'case', 'title' => $p['title'], 'state' => $p['state'], 'author' => $p['author'], 'createdAt' => $p['createdAt'], 'relevance' => $p['relevance']];
    }
    foreach (Report::rows() as $r) {
      $ix[$r['id']] = ['kind' => 'report', 'title' => $r['subject'], 'state' => $r['state'], 'author' => $r['profile'], 'createdAt' => $r['createdAt'], 'relevance' => $r['relevance']];
    }
    foreach (Record::all() as $rc) {
      foreach ($rc['items'] as $x) {
        if (!isset($ix[$x['id']])) {
          $ix[$x['id']] = ['kind' => self::kind($x['id']), 'title' => (string) ($x['title'] ?? ''), 'state' => (string) ($x['state'] ?? 'done'), 'author' => (string) ($x['author'] ?? Topic::OWNER),
            'createdAt' => (string) ($x['createdAt'] ?? ''), 'relevance' => self::clean($x['relevance'] ?? [], $x['id']), 'record' => $rc['id']];
        }
      }
    }
    $in = [];
    foreach ($ix as $id => $x) {
      foreach ($x['relevance'] as $o) {
        if (isset($ix[$o])) {
          $in[$o][] = $id;
        }
      }
    }
    foreach ($ix as $id => &$x) {
      // its own relevance first (in its order), then the ones that name it
      $x['related'] = array_values(array_unique(array_merge(array_values(array_filter($x['relevance'], fn($o) => isset($ix[$o]))), $in[$id] ?? [])));
    }
    unset($x);
    return self::$index = $ix;
  }

  /** The related threads of one id that $viewer may see (a draft: only its author; OWNER sees all): [{id, kind, title, state, record?}]. */
  public static function related(string $id, string $viewer = Topic::OWNER): array
  {
    $ix = self::index();
    $out = [];
    foreach ($ix[strtoupper($id)]['related'] ?? [] as $o) {
      $x = $ix[$o];
      if ($x['state'] === 'draft' && $viewer !== Topic::OWNER && $x['author'] !== $viewer) {
        continue;
      }
      $out[] = ['id' => $o, 'kind' => $x['kind'], 'title' => $x['title'], 'state' => $x['state']] + (!empty($x['record']) ? ['record' => $x['record']] : []);
    }
    return $out;
  }

  /** The first related id of a kind ('' = none): the "topic" / "case" a record shows. */
  public static function first(string $id, string $kind): string
  {
    foreach (self::index()[strtoupper($id)]['related'] ?? [] as $o) {
      if (self::kind($o) === $kind) {
        return $o;
      }
    }
    return '';
  }

  /** The related ids of a kind that are not drafts nor recorded (counts on the cards). */
  public static function of(string $id, string $kind): array
  {
    $ix = self::index();
    return array_values(array_filter($ix[strtoupper($id)]['related'] ?? [], fn($o) => $ix[$o]['kind'] === $kind && $ix[$o]['state'] !== 'draft' && empty($ix[$o]['record'])));
  }

  /** Is $id related to $other (both ways)? */
  public static function linked(string $id, string $other): bool
  {
    return in_array(self::resolve($other), self::index()[strtoupper($id)]['related'] ?? [], true);
  }

  /** "Related: TP-X [OPEN] title · …" for an MCP answer ('' = none). */
  public static function line(string $id, string $viewer): string
  {
    $list = self::related($id, $viewer);
    return $list ? 'Related: ' . implode(' · ', array_map(fn($x) => "{$x['id']} [" . (isset($x['record']) ? 'IN ' . $x['record'] : strtoupper($x['state'])) . "] {$x['title']}", $list)) . "\n" : '';
  }

  /* ---------- move ---------- */

  /**
   * Move a record into another kind ($to: topic | case | report) as $by (OWNER or an HQ id), $note = why.
   * Returns [the new id, errors].
   */
  public static function move(string $id, string $to, string $by, string $note = ''): array
  {
    $by = strtoupper(trim($by)) ?: Topic::OWNER;
    $id = self::resolve($id);
    $from = self::kind($id);
    $to = strtolower(trim($to));
    if ($from === '' || !isset(self::index()[$id])) {
      return [null, ["No topic, case or report \"$id\"."]];
    }
    if (!in_array($to, self::KINDS, true)) {
      return [null, ['to: topic, case or report.']];
    }
    if (!empty(self::index()[$id]['record'])) {
      return [null, ["$id is in record " . self::index()[$id]['record'] . ': restore it first.']];
    }
    if ($to === $from) {
      return [null, ["$id is a $from already."]];
    }
    $old = match ($from) { 'topic' => Topic::take($id), 'case' => Cases::take($id), default => Report::take($id) };
    if (!$old) {
      return [null, ["No topic, case or report \"$id\"."]];
    }
    // one shape for all three: a report's profile / subject / description / comments are a topic's author / title / body / discussion
    $c = $from === 'report'
      ? ['author' => $old['profile'], 'title' => $old['subject'], 'body' => $old['description'], 'discussion' => $old['comments']] + $old
      : $old;
    $line = ['at' => date('c'), 'by' => $by, 'action' => 'moved', 'from' => $id] + (trim($note) !== '' ? ['note' => Headquarters::cut(trim($note), 500)] : []);
    $new = match ($to) { 'topic' => Topic::place($c, $line), 'case' => Cases::place($c, $line), default => Report::place($c, $line) };
    $moves = self::moves();
    $moves[$id] = $new;
    foreach ($moves as $k => $v) {
      if ($v === $id) {
        $moves[$k] = $new; // an older move of it points here now
      }
    }
    unset($moves[$new]); // moved back: the id is in use again
    Headquarters::put(self::movesFile(), json_encode($moves, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    self::forget();
    Activity::add('moved', $to, $new, $c['title'], $old, ['from' => $id, 'to' => $new]);
    if ($c['author'] !== $by && $c['author'] !== Topic::OWNER && Profile::get($c['author'])) {
      $who = $by === Topic::OWNER ? 'HQ' : (Profile::get($by)['name'] ?? $by);
      Inbox::send($by === Topic::OWNER ? Inbox::HQ : $by, $c['author'], "Your $from $id ({$c['title']}) was moved by $who: it is now $to $new. "
        . 'You are still its author; its text, comments, log and relevance stay.' . (trim($note) !== '' ? ' Why: ' . Headquarters::cut(trim($note), 200) : ''));
    }
    return [$new, []];
  }
}
