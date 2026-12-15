<?php

namespace Headquarters;

/**
 * Role
 *
 * The master data of roles (Dataset page): what an agent is in HQ. One JSON file per role in storage/roles/<id>.json (lower case).
 * An agent registers with a role (MCP `register`) and gets its Profile card, which carries these instructions.
 *   id            "RL-7K2M9P", made by HQ (like the HQ id of a profile and RP- of a report; never changes)
 *   slug          the old id (a slug, e.g. "penjaga-hq"): still found by it, so old links, profiles and examples keep working
 *   name          "Riset Pasar"
 *   role          one line: "Analis riset pasar"
 *   description   what this role is for (the agent reads it to choose)
 *   instructions  what an agent with this role follows (persona, rules, output style)
 *   skills        tags ["riset", "excel"]
 *   active        false = agents cannot register with it (kept in the dashboard)
 *   single        true = one active profile at a time holds it (an appointment, e.g. Arbiter); false = any number
 *   plugins       the plugins (Plugin ids, storage/platforms.json) its operator directs its agents to use; once on its Access
 *   createdAt / updatedAt   ISO 8601
 */
class Role
{
  public const LIMITS = ['name' => 80, 'role' => 120, 'description' => 1000, 'instructions' => 20000];

  private static function dir(): string
  {
    self::migrate();
    self::migrateIds();
    return Headquarters::storage('roles');
  }

  /** A new role id: "RL-" + 6 letters/digits (no 0/O/1/I). */
  private static function newId(): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'RL-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (is_file(Headquarters::path('storage/roles') . '/' . strtolower($id) . '.json'));
    return $id;
  }

  /**
   * Roles used to have a slug id ("penjaga-hq"): give each an RL- id once, keep the old one as "slug", and move what
   * pointed at it (storage/access.json keys, the "role" of every profile).
   */
  private static function migrateIds(): void
  {
    static $done = false;
    if ($done) {
      return;
    }
    $done = true;
    $dir = Headquarters::path('storage/roles');
    $map = [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
      $p = json_decode((string) file_get_contents($file), true);
      if (!is_array($p) || !isset($p['id']) || preg_match('~^RL-[A-Z0-9]{6}$~', (string) $p['id'])) {
        continue;
      }
      $old = Headquarters::slug((string) $p['id']);
      $p = ['id' => self::newId(), 'slug' => $old] + array_diff_key($p, ['id' => 1]);
      Headquarters::put($dir . '/' . strtolower($p['id']) . '.json', json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      @unlink($file);
      $map[$old] = $p['id'];
    }
    if (!$map) {
      return;
    }
    $access = Headquarters::path('storage/access.json');
    if (is_file($access) && is_array($a = json_decode((string) file_get_contents($access), true))) {
      $moved = [];
      foreach ($a as $role => $entry) {
        $moved[$map[$role] ?? $role] = $entry;
      }
      Headquarters::put($access, json_encode($moved ?: new \stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
    foreach (glob(Headquarters::path('storage/profiles') . '/*.json') ?: [] as $file) {
      $p = json_decode((string) file_get_contents($file), true);
      if (is_array($p) && isset($map[$p['role'] ?? ''])) {
        $p['role'] = $map[$p['role']];
        Headquarters::put($file, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      }
    }
  }

  /**
   * The id of a role from what is given: an RL- id (any case), or its old slug id. '' when empty; an unknown value
   * comes back as given (it finds nothing).
   */
  public static function key(string $id): string
  {
    $id = trim($id);
    if (preg_match('~^rl-([a-z0-9]{6})$~i', $id, $m)) {
      return 'RL-' . strtoupper($m[1]);
    }
    $slug = Headquarters::slug($id);
    if ($slug === '') {
      return '';
    }
    foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
      $p = json_decode((string) file_get_contents($file), true);
      if (is_array($p) && ($p['slug'] ?? '') === $slug && isset($p['id'])) {
        return (string) $p['id'];
      }
    }
    return $slug;
  }

  /**
   * Before roles had their own name they were "profiles" in storage/profiles/: move those files once
   * (a role file has `instructions`; the new agent profiles do not).
   */
  private static function migrate(): void
  {
    static $done = false;
    $roles = Headquarters::path('storage/roles');
    if ($done || is_dir($roles)) {
      $done = true;
      return;
    }
    $done = true;
    mkdir($roles, 0775, true);
    foreach (glob(Headquarters::path('storage/profiles') . '/*.json') ?: [] as $file) {
      $data = json_decode((string) file_get_contents($file), true);
      if (is_array($data) && array_key_exists('instructions', $data)) {
        rename($file, $roles . '/' . basename($file));
      }
    }
  }

  private static function file(string $id): string
  {
    return self::dir() . '/' . strtolower(self::key($id)) . '.json';
  }

  public static function has(string $id): bool
  {
    return preg_match('~^RL-[A-Z0-9]{6}$~', self::key($id)) === 1 && is_file(self::file($id));
  }

  /** Every role, newest change first ($active = only the ones agents may register with). */
  public static function all(bool $active = false): array
  {
    $list = [];
    foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
      $p = json_decode((string) file_get_contents($file), true);
      if (is_array($p) && isset($p['id']) && (!$active || !empty($p['active']))) {
        $list[] = self::normalize($p);
      }
    }
    usort($list, fn($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
    return $list;
  }

  public static function get(string $id): ?array
  {
    if (!self::has($id)) {
      return null;
    }
    $p = json_decode((string) file_get_contents(self::file($id)), true);
    return is_array($p) ? self::normalize($p) : null;
  }

  /** The short form an AI reads to choose (no instructions). */
  public static function summary(array $p): array
  {
    return ['id' => $p['id'], 'name' => $p['name'], 'role' => $p['role'], 'description' => $p['description'], 'skills' => $p['skills']];
  }

  public static function normalize(array $p): array
  {
    $text = fn($key) => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($p[$key] ?? ''))), self::LIMITS[$key]);
    $skills = is_array($p['skills'] ?? null) ? $p['skills'] : explode(',', (string) ($p['skills'] ?? ''));
    $skills = array_values(array_unique(array_filter(array_map(fn($s) => Headquarters::cut(trim((string) $s), 40), $skills), 'strlen')));
    return [
      'id' => strtoupper(trim((string) ($p['id'] ?? ''))),
      'slug' => Headquarters::slug((string) ($p['slug'] ?? '')),
      'name' => $text('name'),
      'role' => $text('role'),
      'description' => $text('description'),
      'instructions' => $text('instructions'),
      'skills' => array_slice($skills, 0, 20),
      'active' => filter_var($p['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
      'single' => filter_var($p['single'] ?? false, FILTER_VALIDATE_BOOLEAN),
      // the plugins it uses; an older role still has them on its Access (read from there until the role is saved)
      'plugins' => array_values(array_unique(array_filter(array_map(fn($x) => Headquarters::slug((string) $x), (array) ($p['plugins'] ?? Access::legacyPlugins((string) ($p['id'] ?? ''), (string) ($p['slug'] ?? '')))), 'strlen'))),
      'createdAt' => (string) ($p['createdAt'] ?? ''),
      'updatedAt' => (string) ($p['updatedAt'] ?? ''),
    ];
  }

  /**
   * Create (no id, or one that is not a role yet: then it is kept as the slug) or update (an RL- id or an old slug).
   * Returns [role, errors]; nothing is written when errors is not empty.
   */
  public static function save(array $in): array
  {
    $given = trim((string) ($in['id'] ?? ''));
    $old = $given !== '' ? self::get($given) : null;
    $p = self::normalize(array_merge($old ?? [], $in, ['id' => $old['id'] ?? '', 'slug' => $old['slug'] ?? ($in['slug'] ?? $given)]));

    $errors = [];
    if ($p['name'] === '') {
      $errors[] = 'The role name is required.';
    }
    if ($p['instructions'] === '') {
      $errors[] = 'Instructions are required: they are what an agent with this role follows.';
    }
    if ($p['single'] && $old && count($held = Profile::holding($old['id'])) > 1) {
      $errors[] = 'Single: only one active profile may hold this role, and ' . count($held) . ' do now (' . implode(', ', array_map(fn($x) => "{$x['name']} ({$x['hqId']})", $held)) . '). Block the others or give them another role first.';
    }
    [, $unknown] = Platform::pick($p['plugins']);
    if ($unknown) {
      $errors[] = 'Unknown plugin: ' . implode(', ', $unknown) . '.';
    }
    if ($errors) {
      return [$p, $errors];
    }

    if (!$old) {
      self::dir();
      $p['id'] = self::newId();
    }
    $now = date('c');
    $p['createdAt'] = $old['createdAt'] ?? $now;
    $p['updatedAt'] = $now;
    Headquarters::put(self::dir() . '/' . strtolower($p['id']) . '.json', json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    Activity::add($old ? 'changed' : 'created', 'role', $p['id'], $p['name'], $old ?? [], $p);
    return [$p, []];
  }

  public static function delete(string $id): bool
  {
    $p = self::get($id);
    if (!$p || !@unlink(self::file($id))) {
      return false;
    }
    Activity::add('deleted', 'role', $p['id'], $p['name'], $p);
    return true;
  }
}
