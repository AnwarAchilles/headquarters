<?php

namespace Headquarters;

/**
 * Stats
 *
 * The counters behind Board → Analytics, kept for good (the Logs keep only the last 500 lines): every MCP tool call adds
 * one hit, its argument text (in) and its answer text (out) to the agent, its Faction and the day. Tokens are an
 * estimate: characters ÷ 4 of what passed through HQ (MCP gives no model usage). storage/stats.json, written under a lock:
 *   {since, agents: {HQ id: {calls, errors, in, out, last, tools: {name: n}}}, factions: {name: {calls, in, out}}, days: {Y-m-d: {calls, in, out}}}
 * The first time it seeds the hits (not the sizes) from the Log lines there are.
 */
class Stats
{
  public const CHARS_PER_TOKEN = 4;
  public const DAYS = 90; // the days kept

  private static function file(): string
  {
    return Headquarters::storage() . '/stats.json';
  }

  private static function blank(): array
  {
    return ['since' => date('c'), 'seeded' => 0, 'agents' => [], 'factions' => [], 'days' => []];
  }

  /** The Faction name of an MCP client name (Dataset → Faction), else the client name, else "unknown". */
  public static function faction(string $client): string
  {
    $code = trim($client);
    $f = Client::match($code);
    return $f ? $f['name'] : ($code !== '' && $code !== 'unknown' ? $code : 'unknown');
  }

  /** One tool call: who (HQ id, '' = no agent yet), its client, the tool, ok, the characters in and out. */
  public static function add(string $profile, string $client, string $tool, bool $ok, int $in, int $out): void
  {
    $file = self::file();
    $new = !is_file($file);
    $h = @fopen($file, 'c+');
    if (!$h) {
      return;
    }
    flock($h, LOCK_EX);
    $data = json_decode((string) stream_get_contents($h), true);
    if (!is_array($data)) {
      $data = self::blank();
    }
    if ($new || empty($data['seededDone'])) {
      $data = self::seed($data);
    }
    self::count($data, $profile, self::faction($client), $tool, $ok, $in, $out, date('Y-m-d'), date('c'));
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
  }

  private static function count(array &$data, string $profile, string $faction, string $tool, bool $ok, int $in, int $out, string $day, string $at): void
  {
    if ($profile !== '') {
      $a = $data['agents'][$profile] ?? ['calls' => 0, 'errors' => 0, 'in' => 0, 'out' => 0, 'last' => '', 'tools' => []];
      $a['calls']++;
      $a['errors'] += $ok ? 0 : 1;
      $a['in'] += $in;
      $a['out'] += $out;
      $a['last'] = max($a['last'], $at);
      if ($tool !== '') {
        $a['tools'][$tool] = ($a['tools'][$tool] ?? 0) + 1;
      }
      $data['agents'][$profile] = $a;
    }
    $f = $data['factions'][$faction] ?? ['calls' => 0, 'in' => 0, 'out' => 0];
    $data['factions'][$faction] = ['calls' => $f['calls'] + 1, 'in' => $f['in'] + $in, 'out' => $f['out'] + $out];
    $d = $data['days'][$day] ?? ['calls' => 0, 'in' => 0, 'out' => 0];
    $data['days'][$day] = ['calls' => $d['calls'] + 1, 'in' => $d['in'] + $in, 'out' => $d['out'] + $out];
    ksort($data['days']);
    $data['days'] = array_slice($data['days'], -self::DAYS, null, true);
  }

  /** Once: the hits of the Log lines (tool calls) there are, without sizes (the Log kept none). */
  private static function seed(array $data): array
  {
    $n = 0;
    foreach (array_reverse(Log::all()) as $l) {
      if (($l['method'] ?? '') !== 'tools/call') {
        continue;
      }
      self::count($data, (string) ($l['profile'] ?? ''), self::faction((string) ($l['client'] ?? '')), (string) ($l['tool'] ?? ''), (bool) ($l['ok'] ?? true), 0, 0, substr((string) $l['at'], 0, 10), (string) $l['at']);
      $data['since'] = min($data['since'], (string) $l['at']);
      $n++;
    }
    $data['seeded'] = $n;
    $data['seededDone'] = true;
    return $data;
  }

  public static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? $data + self::blank() : self::blank();
  }

  public static function tokens(int $chars): int
  {
    return (int) round($chars / self::CHARS_PER_TOKEN);
  }

  /**
   * Board → Analytics: {since, seeded, totals, agents (by tokens), factions (by hits), top (by tokens, by hits, by work),
   * days (the MCP hits of the last 30 days), threads {kinds: {topic, case, report}: {draft, open, done, total, days}, comments days}}.
   */
  public static function report(int $span = 30): array
  {
    $data = self::read();
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['hqId']] = $p;
    }
    $agents = [];
    foreach ($data['agents'] as $id => $a) {
      $p = $profiles[$id] ?? null;
      arsort($a['tools']);
      $agents[] = ['id' => $id, 'name' => $p['name'] ?? $id, 'photo' => $p['photo'] ?? '', 'role' => $p['role'] ?? '', 'faction' => $p ? (Client::match((string) ($p['client']['name'] ?? ''))['name'] ?? self::faction((string) ($p['client']['name'] ?? ''))) : '',
        'calls' => $a['calls'], 'errors' => $a['errors'], 'tokensIn' => self::tokens($a['in']), 'tokensOut' => self::tokens($a['out']), 'tokens' => self::tokens($a['in'] + $a['out']),
        'last' => $a['last'], 'tools' => array_slice($a['tools'], 0, 5, true), 'gone' => !$p];
    }
    usort($agents, fn($x, $y) => $y['tokens'] <=> $x['tokens'] ?: $y['calls'] <=> $x['calls']);
    $factions = [];
    foreach ($data['factions'] as $name => $f) {
      $factions[] = ['name' => $name, 'calls' => $f['calls'], 'tokens' => self::tokens($f['in'] + $f['out']),
        'agents' => count(array_filter($profiles, fn($p) => self::faction((string) ($p['client']['name'] ?? '')) === $name))];
    }
    usort($factions, fn($x, $y) => $y['calls'] <=> $x['calls']);

    // the work each agent wrote: topics, cases, reports (sent), comments
    $work = [];
    $days = [];
    for ($i = $span - 1; $i >= 0; $i--) {
      $days[date('Y-m-d', strtotime("-$i days"))] = 0;
    }
    $kinds = [];
    $comments = $days;
    $tally = function (string $kind, array $list, string $by) use (&$work, &$kinds, &$comments, $days) {
      $k = ['draft' => 0, 'open' => 0, 'done' => 0, 'total' => count($list), 'days' => $days];
      foreach ($list as $x) {
        $k[$x['state']] = ($k[$x['state']] ?? 0) + 1;
        $d = substr((string) $x['createdAt'], 0, 10);
        if (isset($k['days'][$d])) {
          $k['days'][$d]++;
        }
        if ($x['state'] !== 'draft') {
          $work[$x[$by]][$kind] = ($work[$x[$by]][$kind] ?? 0) + 1;
        }
        foreach ((array) ($x['discussion'] ?? $x['comments'] ?? []) as $c) {
          $work[$c['by']]['comments'] = ($work[$c['by']]['comments'] ?? 0) + 1;
          $cd = substr((string) ($c['createdAt'] ?? ''), 0, 10);
          if (isset($comments[$cd])) {
            $comments[$cd]++;
          }
        }
      }
      $kinds[$kind] = $k;
    };
    $tally('topic', Topic::all('all'), 'author');
    $tally('case', Cases::all('all'), 'author');
    $tally('report', Report::all(), 'profile');
    $byWork = [];
    foreach ($work as $id => $w) {
      if (!isset($profiles[$id])) {
        continue; // the owner (HQ) and deleted profiles are not ranked
      }
      $w += ['topic' => 0, 'case' => 0, 'report' => 0, 'comments' => 0];
      $byWork[] = ['id' => $id, 'name' => $profiles[$id]['name'], 'photo' => $profiles[$id]['photo'], 'score' => $w['topic'] * 3 + $w['case'] * 3 + $w['report'] * 2 + $w['comments']] + $w;
    }
    usort($byWork, fn($x, $y) => $y['score'] <=> $x['score']);

    $hits = $days;
    $tok = $days;
    foreach ($data['days'] as $d => $v) {
      if (isset($hits[$d])) {
        $hits[$d] = $v['calls'];
        $tok[$d] = self::tokens($v['in'] + $v['out']);
      }
    }
    $live = array_filter($agents, fn($a) => !$a['gone']);
    $byCalls = $live;
    usort($byCalls, fn($x, $y) => $y['calls'] <=> $x['calls']);
    return [
      'since' => $data['since'], 'seeded' => (int) $data['seeded'], 'charsPerToken' => self::CHARS_PER_TOKEN,
      'totals' => ['calls' => array_sum(array_column($factions, 'calls')), 'tokens' => array_sum(array_column($agents, 'tokens')), 'agents' => count($profiles),
        'active' => count(array_filter($live, fn($a) => $a['last'] >= date('c', strtotime('-7 days')))), 'factions' => count($factions)],
      'agents' => array_values($agents),
      'factions' => $factions,
      'top' => ['tokens' => array_slice(array_values($live), 0, 5), 'calls' => array_slice($byCalls, 0, 5), 'work' => array_slice($byWork, 0, 5)],
      'days' => ['hits' => $hits, 'tokens' => $tok],
      'threads' => ['kinds' => $kinds, 'comments' => $comments],
    ];
  }
}
