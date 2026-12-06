<?php

namespace Headquarters;

/**
 * Session
 *
 * Every chat that connects through MCP, kept in storage/sessions.json:
 *   id → {id, transport (http | stdio), client {name, version}, protocol, profile (id | null),
 *         created, seen (ISO 8601), calls (requests so far)}
 *
 * HTTP: `initialize` opens a session and its id goes back in the Mcp-Session-Id header; the client sends that
 * header on every later request. A client that sends none (or an id this server forgot) still gets a session,
 * keyed by its OAuth client ("oauth-…": one connection, e.g. a Claude.ai connector, whose IP changes per request),
 * else by its address + user agent ("anon-…"). One session may carry several agents (profile = the last one).
 * stdio: one session per process.
 */
class Session
{
  /** Seen within this many seconds = online on the dashboard. */
  public const ONLINE = 600;

  /** Sessions not seen for this long are dropped. */
  public const KEEP = 7 * 86400;

  private static function file(): string
  {
    return Headquarters::storage() . '/sessions.json';
  }

  /** Read, change and write sessions.json under one lock; returns what $change returns. */
  private static function locked(callable $change)
  {
    $handle = fopen(self::file(), 'c+');
    flock($handle, LOCK_EX);
    $data = json_decode((string) stream_get_contents($handle), true);
    $data = is_array($data) ? $data : [];
    $result = $change($data);
    $limit = time() - self::KEEP;
    $data = array_filter($data, fn($s) => strtotime((string) ($s['seen'] ?? '')) >= $limit);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data ?: new \stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    return $result;
  }

  public static function id(): string
  {
    return bin2hex(random_bytes(16));
  }

  /** The header a client names its conversation with (ChatGPT; also in params._meta "openai/session"). */
  public const CHAT_HEADER = 'HTTP_X_OPENAI_SESSION';

  /** The params._meta keys a client names its conversation with: Claude (claude.ai, Claude Code) and ChatGPT. */
  public const CHAT_META = ['com.anthropic/session', 'openai/session'];

  /** params._meta of the request being handled (Server sets it). */
  public static array $meta = [];

  /**
   * The chat of this request, when the client names it (one per conversation, the same on every call of it, whatever its
   * Mcp-Session-Id or IP): chat-<hash>. '' = the client names none (Gemini, curl): then HQ cannot tell its chats apart.
   */
  public static function chat(): string
  {
    $header = trim((string) ($_SERVER[self::CHAT_HEADER] ?? ''));
    if ($header !== '') {
      return 'chat-' . substr(hash('sha256', self::connector() . '|' . $header), 0, 16); // as guess(): the session of a ChatGPT chat
    }
    foreach (self::CHAT_META as $key) {
      $value = self::$meta[$key] ?? '';
      if (is_string($value) && trim($value) !== '') {
        return 'chat-' . substr(hash('sha256', $key . '|' . trim($value)), 0, 16);
      }
    }
    return '';
  }

  /**
   * The fallback id of an HTTP client that sends no Mcp-Session-Id: one chat when the client names it (ChatGPT sends
   * X-OpenAI-Session, one per conversation: chat-<hash of the connector + it>), else the connector (shared by its chats).
   */
  public static function guess(): string
  {
    $chat = trim((string) ($_SERVER[self::CHAT_HEADER] ?? ''));
    return $chat !== '' ? 'chat-' . substr(hash('sha256', self::connector() . '|' . $chat), 0, 16) : self::connector();
  }

  /** The connector: every chat of one OAuth client (oauth-…), else of one IP + user agent (anon-…). */
  public static function connector(): string
  {
    // the OAuth client first: it stays the same for one connection (Claude.ai sends no Mcp-Session-Id, and its IP changes)
    if ($client = Auth::client()) {
      return 'oauth-' . substr(hash('sha256', $client), 0, 16);
    }
    $who = ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return 'anon-' . substr(hash('sha256', $who), 0, 16);
  }

  /** Open (or refresh) a session at initialize. */
  public static function open(string $id, string $transport, array $client, string $protocol): array
  {
    return self::locked(function (array &$data) use ($id, $transport, $client, $protocol) {
      $now = date('c');
      $old = $data[$id] ?? [];
      $data[$id] = [
        'id' => $id,
        'transport' => $transport,
        'client' => ['name' => Headquarters::cut((string) ($client['name'] ?? 'unknown'), 80), 'version' => Headquarters::cut((string) ($client['version'] ?? ''), 40)],
        'protocol' => $protocol,
        'profile' => $old['profile'] ?? null,
        'created' => $old['created'] ?? $now,
        'seen' => $now,
        'calls' => (int) ($old['calls'] ?? 0) + 1,
      ];
      return $data[$id];
    });
  }

  /** Mark a request of a session (made when unknown) and return it. */
  public static function touch(string $id, string $transport): array
  {
    return self::locked(function (array &$data) use ($id, $transport) {
      $now = date('c');
      // a new chat of a connector: its client comes from the connector's initialize
      $base = str_starts_with($id, 'chat-') ? ($data[self::connector()] ?? []) : [];
      $s = $data[$id] ?? ['id' => $id, 'transport' => $transport, 'client' => $base['client'] ?? ['name' => 'unknown', 'version' => ''],
        'protocol' => $base['protocol'] ?? '', 'profile' => null, 'created' => $now, 'calls' => 0, 'connector' => $base ? self::connector() : ''];
      $s['seen'] = $now;
      $s['calls'] = (int) ($s['calls'] ?? 0) + 1;
      $data[$id] = $s;
      return $s;
    });
  }

  public static function get(string $id): ?array
  {
    $data = json_decode((string) @file_get_contents(self::file()), true);
    return is_array($data) && isset($data[$id]) ? $data[$id] : null;
  }

  /** Bind a session to a profile (null = none). */
  public static function use(string $id, ?string $profile): ?array
  {
    return self::locked(function (array &$data) use ($id, $profile) {
      if (!isset($data[$id])) {
        return null;
      }
      $data[$id]['profile'] = $profile;
      $data[$id]['seen'] = date('c');
      return $data[$id];
    });
  }

  public static function close(string $id): bool
  {
    return self::locked(function (array &$data) use ($id) {
      $had = isset($data[$id]);
      unset($data[$id]);
      return $had;
    });
  }

  /** Forget every session (dashboard: Clear). */
  public static function clear(): void
  {
    self::locked(function (array &$data) {
      $data = [];
    });
  }

  /** Every session, last seen first, with `online` and the profile name. */
  public static function all(): array
  {
    $data = json_decode((string) @file_get_contents(self::file()), true);
    $list = array_values(is_array($data) ? $data : []);
    usort($list, fn($a, $b) => strcmp((string) $b['seen'], (string) $a['seen']));
    $names = [];
    $agents = [];
    foreach (Profile::all() as $p) {
      $names[$p['id']] = $p['name'];
      foreach ($p['sessions'] as $sid) {
        $agents[$sid][] = ['hqId' => $p['hqId'], 'name' => $p['name'], 'photo' => $p['photo'], 'status' => Profile::status($p, array_column($list, 'id'))];
      }
    }
    // shared (oauth-/anon-: every chat of one connector): several agents, told apart by hq_id; profile = only the last to register
    return array_map(fn($s) => $s + [
      'online' => time() - strtotime((string) $s['seen']) <= self::ONLINE,
      'profileName' => $s['profile'] ? ($names[$s['profile']] ?? null) : null,
      'shared' => Profile::shared((string) $s['id']),
      'agents' => $agents[$s['id']] ?? [],
    ], $list);
  }
}
