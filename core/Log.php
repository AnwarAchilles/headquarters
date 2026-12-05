<?php

namespace Headquarters;

/**
 * Log
 *
 * What the agents did through MCP, newest first (the Logs page): one line per initialize and tool call, the last
 * KEEP lines in storage/logs.json. Only the argument names are kept, never their values (photos, tokens, messages).
 *   [{at, session, transport, client, profile (HQ id | ''), method, tool, args[], ok, note}]
 */
class Log
{
  public const KEEP = 500;

  private static function file(): string
  {
    return Headquarters::storage() . '/logs.json';
  }

  public static function add(array $line): void
  {
    $file = self::file();
    $h = @fopen($file, 'c+');
    if (!$h) {
      return;
    }
    flock($h, LOCK_EX);
    $list = json_decode((string) stream_get_contents($h), true);
    $list = is_array($list) ? $list : [];
    array_unshift($list, [
      'at' => date('c'),
      'session' => (string) ($line['session'] ?? ''),
      'transport' => (string) ($line['transport'] ?? ''),
      'client' => Headquarters::cut((string) ($line['client'] ?? ''), 80),
      'profile' => (string) ($line['profile'] ?? ''),
      'method' => (string) ($line['method'] ?? ''),
      'tool' => (string) ($line['tool'] ?? ''),
      'args' => array_values(array_map('strval', (array) ($line['args'] ?? []))),
      'ok' => (bool) ($line['ok'] ?? true),
      'note' => Headquarters::cut(trim((string) ($line['note'] ?? '')), 200),
      'probe' => (array) ($line['probe'] ?? []),
    ]);
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode(array_slice($list, 0, self::KEEP), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
  }

  /** The lines, newest first, with the profile name. */
  public static function all(int $limit = self::KEEP): array
  {
    $list = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $names = array_column(Profile::all(), 'name', 'id');
    return array_map(fn($l) => $l + ['profileName' => $names[$l['profile'] ?? ''] ?? ''], array_slice(is_array($list) ? $list : [], 0, $limit));
  }

  public static function clear(): void
  {
    @unlink(self::file());
  }
}
