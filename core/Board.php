<?php

namespace Headquarters;

/**
 * Board
 *
 * The GitHub tab of the Board (the Main-Frame, the internal board, is Post):
 *   frame   the GitHub tab: the open issues and pull requests of every active repo in Setup, collected from
 *           GitHub into storage/board.json (the old storage/report.json is moved once)
 *             collectedAt   ISO 8601 of the last collect
 *             items         [{key, repo, number, type: issue|pr, title, url, author, labels[], assignees[], comments, draft, body,
 *                           createdAt, updatedAt}]   newest change first; body = the first 600 characters
 *             repos         [{full, issues, prs, error}]   one line per repo of the last collect
 * The dashboard (Board page) and the MCP tool read_github read the same files.
 */
class Board
{
  /** A frame board older than this is collected again when MCP reads it. */
  public const FRESH = 600;

  private static function file(): string
  {
    $file = Headquarters::storage() . '/board.json';
    $old = Headquarters::storage() . '/report.json';
    if (!is_file($file) && is_file($old)) {
      $data = json_decode((string) file_get_contents($old), true);
      if (is_array($data) && array_key_exists('collectedAt', $data)) {
        @rename($old, $file);
      }
    }
    return $file;
  }

  private static function json(string $file, $data): void
  {
    Headquarters::put($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  /* ---------- frame: the GitHub tab, issues & PRs of the repos in Dataset (kept by Setup) ---------- */

  public static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? $data + ['collectedAt' => '', 'items' => [], 'repos' => []] : ['collectedAt' => '', 'items' => [], 'repos' => []];
  }

  /** The saved frame board, collected again first when it is older than $maxAge seconds (or never made). */
  public static function get(int $maxAge = self::FRESH): array
  {
    $board = self::read();
    $at = $board['collectedAt'] !== '' ? strtotime($board['collectedAt']) : 0;
    return ($at && time() - $at <= $maxAge) ? $board : self::collect();
  }

  /** Ask GitHub for every active repo now and save the result. */
  public static function collect(): array
  {
    $items = [];
    $repos = [];
    foreach (Setup::repos(true) as $repo) {
      [, $data, $error] = GitHub::get('/repos/' . $repo['full'] . '/issues', ['state' => 'open', 'per_page' => 100, 'sort' => 'updated']);
      $line = ['full' => $repo['full'], 'issues' => 0, 'prs' => 0, 'error' => $error];
      foreach (is_array($data) && $error === '' ? $data : [] as $i) {
        if (!is_array($i) || !isset($i['number'])) {
          continue;
        }
        $type = isset($i['pull_request']) ? 'pr' : 'issue';
        $line[$type === 'pr' ? 'prs' : 'issues']++;
        $items[] = [
          'key' => $repo['full'] . '#' . $i['number'],
          'repo' => $repo['full'],
          'number' => (int) $i['number'],
          'type' => $type,
          'title' => (string) $i['title'],
          'url' => (string) $i['html_url'],
          'author' => (string) ($i['user']['login'] ?? ''),
          'labels' => array_values(array_map(fn($l) => (string) ($l['name'] ?? ''), (array) ($i['labels'] ?? []))),
          'assignees' => array_values(array_map(fn($a) => (string) ($a['login'] ?? ''), (array) ($i['assignees'] ?? []))),
          'comments' => (int) ($i['comments'] ?? 0),
          'draft' => (bool) ($i['draft'] ?? false),
          'body' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($i['body'] ?? ''))), 600),
          'createdAt' => (string) ($i['created_at'] ?? ''),
          'updatedAt' => (string) ($i['updated_at'] ?? ''),
        ];
      }
      $repos[] = $line;
    }
    usort($items, fn($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
    $board = ['collectedAt' => date('c'), 'items' => $items, 'repos' => $repos];
    self::json(self::file(), $board);
    return $board;
  }

  /** Items of one repo ("owner/name" or its id) and/or one type (issue, pr). */
  public static function filter(array $items, string $repo = '', string $type = ''): array
  {
    $repo = strtolower(trim($repo));
    return array_values(array_filter($items, fn($i) => ($repo === '' || strtolower($i['repo']) === $repo || Headquarters::slug($i['repo']) === $repo
        || strtolower(explode('/', $i['repo'])[1] ?? '') === $repo)
      && ($type === '' || $type === 'all' || $i['type'] === $type)));
  }
}
