<?php

namespace Headquarters;

/**
 * Client
 *
 * Master data (Dataset page): the AI an agent runs on, known by the MCP client name it connects with. {id (slug of the
 * name), name ("Claude"), icon (a link or a kept /assets/icons/… file: Icon::fetch), codes (the MCP client names, e.g.
 * "claude-code", "claude-ai", "openai-mcp")}. The profile card shows the icon of its agent's client (Client::match).
 * Stored in storage/clients.json: [{id, name, icon, codes, createdAt, updatedAt}]
 */
class Client
{
  private static function file(): string
  {
    return Headquarters::storage() . '/clients.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  private static function write(array $list): void
  {
    file_put_contents(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
  }

  private static function normalize(array $c): array
  {
    $codes = is_array($c['codes'] ?? null) ? $c['codes'] : explode(',', (string) ($c['codes'] ?? ''));
    return [
      'id' => Headquarters::slug((string) ($c['id'] ?? $c['name'] ?? '')),
      'name' => Headquarters::cut(trim((string) ($c['name'] ?? '')), 60),
      'icon' => Icon::clean((string) ($c['icon'] ?? '')),
      'codes' => array_values(array_unique(array_filter(array_map(fn($x) => strtolower(Headquarters::cut(trim((string) $x), 80)), $codes), 'strlen'))),
      'createdAt' => (string) ($c['createdAt'] ?? ''),
      'updatedAt' => (string) ($c['updatedAt'] ?? ''),
    ];
  }

  public static function all(): array
  {
    $list = array_values(array_filter(array_map([self::class, 'normalize'], self::read()), fn($c) => $c['id'] !== ''));
    usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $list;
  }

  /** The client whose codes name this MCP client ("claude-code"), or null. */
  public static function match(string $code): ?array
  {
    $code = strtolower(trim($code));
    foreach ($code === '' ? [] : self::all() as $c) {
      if (in_array($code, $c['codes'], true)) {
        return $c;
      }
    }
    return null;
  }

  /** Create (no id) or update (id) {name, icon, codes}. Returns [client, errors]. */
  public static function save(array $in): array
  {
    $list = self::read();
    $id = (string) ($in['id'] ?? '');
    $index = null;
    foreach ($list as $i => $c) {
      if ($id !== '' && self::normalize($c)['id'] === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['AI client not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    $c = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'icon', 'codes']))));
    if ($old) {
      $c['id'] = $old['id'];
    }
    $errors = [];
    if ($c['name'] === '' || $c['id'] === '') {
      $errors[] = 'The name is required, e.g. Claude.';
    } elseif ($index === null && array_filter(self::all(), fn($x) => $x['id'] === $c['id'])) {
      $errors[] = "\"{$c['name']}\" is already there.";
    }
    foreach (self::all() as $x) {
      if ($x['id'] !== $c['id'] && ($both = array_intersect($x['codes'], $c['codes']))) {
        $errors[] = 'Code ' . implode(', ', $both) . " is already {$x['name']}'s.";
      }
    }
    if ($errors) {
      return [null, $errors];
    }
    $now = date('c');
    $c['createdAt'] = $old['createdAt'] ?? $now;
    $c['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $c;
    } else {
      $list[] = $c;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'client', $c['id'], $c['name'], $old, $c);
    return [$c, []];
  }

  public static function delete(string $id): bool
  {
    $list = self::read();
    $kept = array_filter($list, fn($c) => self::normalize($c)['id'] !== $id);
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $c) {
      Activity::add('deleted', 'client', $id, (string) self::normalize($c)['name'], self::normalize($c));
    }
    return true;
  }
}
