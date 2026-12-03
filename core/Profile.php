<?php

namespace Headquarters;

/**
 * Profile
 *
 * An agent profile: who the AI should be in a chat. One JSON file per profile in storage/profiles/<id>.json.
 *   id            slug, from the name when left empty (never changes after create)
 *   name          "Riset Pasar"
 *   role          one line: "Analis riset pasar"
 *   description   when to pick this profile (the AI reads it to choose)
 *   instructions  what the AI follows once it uses the profile (persona, rules, output style)
 *   skills        tags ["riset", "excel"]
 *   active        false = hidden from MCP (kept in the dashboard)
 *   createdAt / updatedAt   ISO 8601
 */
class Profile
{
  public const LIMITS = ['name' => 80, 'role' => 120, 'description' => 1000, 'instructions' => 20000];

  private static function dir(): string
  {
    return Headquarters::storage('profiles');
  }

  private static function file(string $id): string
  {
    return self::dir() . '/' . Headquarters::slug($id) . '.json';
  }

  public static function has(string $id): bool
  {
    return Headquarters::slug($id) !== '' && is_file(self::file($id));
  }

  /** Every profile, newest change first ($active = only the ones MCP may hand out). */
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
      'id' => Headquarters::slug((string) ($p['id'] ?? '')),
      'name' => $text('name'),
      'role' => $text('role'),
      'description' => $text('description'),
      'instructions' => $text('instructions'),
      'skills' => array_slice($skills, 0, 20),
      'active' => filter_var($p['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
      'createdAt' => (string) ($p['createdAt'] ?? ''),
      'updatedAt' => (string) ($p['updatedAt'] ?? ''),
    ];
  }

  /**
   * Create (no id, or an id that does not exist yet) or update (an existing id).
   * Returns [profile, errors]; nothing is written when errors is not empty.
   */
  public static function save(array $in): array
  {
    $id = Headquarters::slug((string) ($in['id'] ?? ''));
    $old = $id !== '' ? self::get($id) : null;
    $p = self::normalize(array_merge($old ?? [], $in));

    $errors = [];
    if ($p['name'] === '') {
      $errors[] = 'Nama profile wajib diisi.';
    }
    if ($p['instructions'] === '') {
      $errors[] = 'Instruksi wajib diisi: itulah yang diikuti AI saat memakai profile ini.';
    }
    if (!$old) {
      $p['id'] = $id !== '' ? $id : Headquarters::slug($p['name']);
      if ($p['id'] === '') {
        $errors[] = 'Nama harus berisi huruf atau angka (dipakai sebagai id).';
      } elseif (self::has($p['id'])) {
        $errors[] = "Id \"{$p['id']}\" sudah dipakai profile lain.";
      }
    }
    if ($errors) {
      return [$p, $errors];
    }

    $now = date('c');
    $p['createdAt'] = $old['createdAt'] ?? $now;
    $p['updatedAt'] = $now;
    file_put_contents(self::file($p['id']), json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
    return [$p, []];
  }

  public static function delete(string $id): bool
  {
    return self::has($id) && @unlink(self::file($id));
  }
}
