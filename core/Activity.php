<?php

namespace Headquarters;

/**
 * Activity
 *
 * Every change to the data of HQ, newest first (Logs page → Activity; MCP read_logs kind=activity): who did it, through
 * what (dashboard, MCP, CLI), what (topic, report, profile, role, access, platform, repo) and how (created, changed,
 * deleted). A change keeps the fields it changed with their values before; a delete keeps the whole item, so nothing
 * that is deleted is lost without a trace. The last KEEP lines in storage/activity.json:
 *   [{at, by ("OWNER" | an HQ id | ""), via (dashboard|mcp|cli), action, type, id, title, fields[], before{}}]
 * Who: the owner on the dashboard and the CLI; MCP sets the agent (Activity::as, in Tools::guard).
 */
class Activity
{
  public const KEEP = 1000;
  private const SKIP = ['updatedAt', 'seenAt', 'sessions', 'client', 'log', 'number', 'createdAt'];

  private static string $by = 'OWNER';
  private static string $via = '';

  private static function file(): string
  {
    return Headquarters::storage() . '/activity.json';
  }

  /** Who makes the next changes: "OWNER", an HQ id, or "" (an agent not in HQ yet), and through what. */
  public static function as(string $by, string $via): void
  {
    self::$by = $by;
    self::$via = $via;
  }

  private static function via(): string
  {
    return self::$via !== '' ? self::$via : (PHP_SAPI === 'cli' ? 'cli' : 'dashboard');
  }

  /** A value as kept in a line: long text cut, nested arrays kept as they are. */
  private static function keep($value, int $max)
  {
    if (is_string($value)) {
      return Headquarters::cut($value, $max);
    }
    if (is_array($value)) {
      return array_map(fn($v) => self::keep($v, $max), $value);
    }
    return $value;
  }

  /**
   * One change. created: $after only. changed: $before + $after (only the fields that differ are kept; nothing differs
   * = nothing logged). deleted: $before (the whole item).
   */
  public static function add(string $action, string $type, string $id, string $title, array $before = [], array $after = []): void
  {
    $fields = [];
    $old = [];
    if ($action === 'changed') {
      foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
        if (!in_array($k, self::SKIP, true) && ($before[$k] ?? null) !== ($after[$k] ?? null)) {
          $fields[] = $k;
          $old[$k] = self::keep($before[$k] ?? null, 2000);
        }
      }
      if (!$fields) {
        return;
      }
    } elseif ($action === 'deleted') {
      $old = self::keep($before, 10000);
    }
    $by = self::$by;
    if ($by === '' && $type === 'profile') {
      $by = $id; // an agent registering: it made itself
    }
    $line = ['at' => date('c'), 'by' => $by, 'via' => self::via(), 'action' => $action, 'type' => $type, 'id' => $id,
      'title' => Headquarters::cut(trim($title), 160), 'fields' => $fields, 'before' => $old ?: new \stdClass()];

    $h = @fopen(self::file(), 'c+');
    if (!$h) {
      return;
    }
    flock($h, LOCK_EX);
    $list = json_decode((string) stream_get_contents($h), true);
    $list = is_array($list) ? $list : [];
    array_unshift($list, $line);
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode(array_slice($list, 0, self::KEEP), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
  }

  /** The lines, newest first, with byName; $type / $action / $by filter ('' = all). */
  /** The owner clears the Activity (Logs → Activity → Clear). */
  public static function clear(): void
  {
    $h = @fopen(self::file(), 'c+');
    if ($h) {
      flock($h, LOCK_EX);
      ftruncate($h, 0);
      fwrite($h, "[]
");
      flock($h, LOCK_UN);
      fclose($h);
    }
  }

  public static function all(int $limit = 300, string $type = '', string $action = '', string $by = ''): array
  {
    $list = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $names = array_column(Profile::all(), 'name', 'id');
    $out = [];
    foreach (is_array($list) ? $list : [] as $l) {
      if (($type !== '' && $l['type'] !== $type) || ($action !== '' && $l['action'] !== $action) || ($by !== '' && strtoupper($l['by']) !== strtoupper($by))) {
        continue;
      }
      $l['byName'] = $l['by'] === 'OWNER' ? 'Owner' : ($names[$l['by']] ?? ($l['by'] !== '' ? $l['by'] : 'unknown'));
      $out[] = $l;
      if (count($out) >= $limit) {
        break;
      }
    }
    return $out;
  }
}
