<?php

namespace Headquarters;

/**
 * Platform
 *
 * The Plugins (Dataset page; once named Platforms, the class and file keep the old name): what an agent works with, e.g.
 * "github", "gmail": what the AI platforms call plugins, connectors or apps. HQ gives none: an agent brings its OWN.
 * They only map who can do what:
 *   - a role USES plugins (Role.plugins: the ones its operator directs its agents to use; once on its Access)
 *   - an agent HAS the plugins it declares (Profile.platforms, set by the agent at register / update_profile)
 *   - its card shows each platform as ready (needed + has), missing (needed, no plugin) or extra (has, not needed)
 * Stored in storage/platforms.json (the old storage/scopes.json is moved once):
 *   [{id, name, description, plugin, icon, active, createdAt, updatedAt}]
 */
class Platform
{
  private static function file(): string
  {
    $file = Headquarters::storage() . '/platforms.json';
    $old = Headquarters::storage() . '/scopes.json';
    if (!is_file($file) && is_file($old)) {
      rename($old, $file); // Scope became Platform
    }
    return $file;
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  private static function write(array $list): void
  {
    Headquarters::put(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  private static function normalize(array $s): array
  {
    return [
      'id' => Headquarters::slug((string) ($s['id'] ?? $s['name'] ?? '')),
      'name' => Headquarters::cut(trim((string) ($s['name'] ?? '')), 60),
      'description' => Headquarters::cut(trim((string) ($s['description'] ?? '')), 500),
      'plugin' => Headquarters::cut(trim((string) ($s['plugin'] ?? '')), 300),
      'icon' => Icon::clean((string) ($s['icon'] ?? '')), // a link or a kept /assets/icons/… (Icon::fetch)
      'active' => filter_var($s['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
      'createdAt' => (string) ($s['createdAt'] ?? ''),
      'updatedAt' => (string) ($s['updatedAt'] ?? ''),
    ];
  }

  public static function all(bool $active = false): array
  {
    $list = array_map([self::class, 'normalize'], self::read());
    $list = array_values(array_filter($list, fn($s) => $s['id'] !== '' && (!$active || $s['active'])));
    usort($list, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $list;
  }

  public static function get(string $id): ?array
  {
    foreach (self::all() as $s) {
      if ($s['id'] === $id) {
        return $s;
      }
    }
    return null;
  }

  /** Platform ids from what an agent or the owner gives (ids or names, a list or "a, b"): [known ids, unknown]. */
  public static function pick($in): array
  {
    $items = is_array($in) ? $in : preg_split('~[,\n]+~', (string) $in);
    $known = [];
    $unknown = [];
    foreach ($items as $x) {
      $id = Headquarters::slug(trim((string) $x));
      if ($id === '') {
        continue;
      }
      if (self::get($id)) {
        $known[] = $id;
      } else {
        $unknown[] = trim((string) $x);
      }
    }
    return [array_values(array_unique($known)), $unknown];
  }

  /**
   * The map of one agent: every platform its role needs or it has a plugin for.
   * [{id, name, description, plugin, needed, has, state: ready | missing | extra}]
   */
  public static function map(array $needed, array $has): array
  {
    $list = [];
    foreach (array_values(array_unique(array_merge($needed, $has))) as $id) {
      $p = self::get($id);
      if (!$p) {
        continue;
      }
      $n = in_array($id, $needed, true);
      $h = in_array($id, $has, true);
      $list[] = $p + ['needed' => $n, 'has' => $h, 'state' => $n ? ($h ? 'ready' : 'missing') : 'extra'];
    }
    return $list;
  }

  /** Create (no id) or update (id) {name, description, plugin, active}. Returns [platform, errors]. */
  public static function save(array $in): array
  {
    $list = self::read();
    $id = (string) ($in['id'] ?? '');
    $index = null;
    foreach ($list as $i => $s) {
      if ($id !== '' && self::normalize($s)['id'] === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['Platform not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    $s = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'description', 'plugin', 'icon', 'active']))));
    $errors = [];
    if ($s['name'] === '' || $s['id'] === '') {
      $errors[] = 'The plugin name is required (letters or digits), e.g. GitHub.';
    } elseif ($index === null && self::get($s['id'])) {
      $errors[] = "The plugin \"{$s['id']}\" is already there.";
    }
    if ($errors) {
      return [null, $errors];
    }
    $now = date('c');
    $s['createdAt'] = $old['createdAt'] ?? $now;
    $s['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $s;
    } else {
      $list[] = $s;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'platform', $s['id'], $s['name'], $old, $s);
    return [$s, []];
  }

  public static function delete(string $id): bool
  {
    $list = self::read();
    $kept = array_filter($list, fn($s) => self::normalize($s)['id'] !== $id);
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $s) {
      Activity::add('deleted', 'platform', $id, (string) (self::normalize($s)['name'] ?? $id), self::normalize($s));
    }
    return true;
  }
}
