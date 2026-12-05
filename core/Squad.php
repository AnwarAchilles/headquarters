<?php

namespace Headquarters;

/**
 * Squad
 *
 * A group of agents (Squad page): {id SQ-XXXXXX (made by HQ), name, description, profiles [HQ ids], focus [label ids]}.
 * Only the owner makes and edits squads (dashboard). An agent sees its squads in its own card (get_profile) and reads one
 * with read_squad (a basic tool: only a squad it is in), with the profiles of its squadmates; get_profile of a squadmate
 * needs no access. Topics and reports stay per profile.
 * Stored in storage/squads.json: [{id, name, description, profiles, focus, createdAt, updatedAt}]
 */
class Squad
{
  private static function file(): string
  {
    return Headquarters::storage() . '/squads.json';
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

  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'SQ-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  private static function normalize(array $s): array
  {
    $ids = fn($v) => array_values(array_unique(array_filter(array_map(fn($x) => trim((string) $x), is_array($v) ? $v : []), 'strlen')));
    return [
      'id' => strtoupper(trim((string) ($s['id'] ?? ''))),
      'name' => Headquarters::cut(trim((string) ($s['name'] ?? '')), 60),
      'description' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($s['description'] ?? ''))), 1000),
      'profiles' => array_map('strtoupper', $ids($s['profiles'] ?? [])),
      'focus' => $ids($s['focus'] ?? []),
      'createdAt' => (string) ($s['createdAt'] ?? ''),
      'updatedAt' => (string) ($s['updatedAt'] ?? ''),
    ];
  }

  /** Every squad, oldest first; gone profiles and labels are left out. */
  public static function all(): array
  {
    $labels = array_column(Label::all(), 'id');
    $list = [];
    foreach (self::read() as $s) {
      $s = self::normalize($s);
      $s['profiles'] = array_values(array_filter($s['profiles'], fn($id) => Profile::get($id) !== null));
      $s['focus'] = array_values(array_intersect($s['focus'], $labels));
      $list[] = $s;
    }
    usort($list, fn($a, $b) => strcmp($a['createdAt'], $b['createdAt']));
    return $list;
  }

  public static function get(string $id): ?array
  {
    $id = strtoupper(trim($id));
    foreach (self::all() as $s) {
      if ($s['id'] === $id) {
        return $s;
      }
    }
    return null;
  }

  /** The squads an agent is in: [{id, name}]. */
  public static function of(string $hqId): array
  {
    $hqId = strtoupper($hqId);
    return array_values(array_map(fn($s) => ['id' => $s['id'], 'name' => $s['name']], array_filter(self::all(), fn($s) => in_array($hqId, $s['profiles'], true))));
  }

  /** Two agents share a squad. */
  public static function mates(string $a, string $b): bool
  {
    foreach (self::all() as $s) {
      if (in_array(strtoupper($a), $s['profiles'], true) && in_array(strtoupper($b), $s['profiles'], true)) {
        return true;
      }
    }
    return false;
  }

  /** Create (no id) or update (id) {name, description, profiles, focus}. Returns [squad, errors]. */
  public static function save(array $in): array
  {
    $list = self::read();
    $id = strtoupper(trim((string) ($in['id'] ?? '')));
    $index = null;
    foreach ($list as $i => $s) {
      if ($id !== '' && strtoupper((string) ($s['id'] ?? '')) === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['Squad not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    $s = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'description', 'profiles', 'focus']))));
    $errors = [];
    if ($s['name'] === '') {
      $errors[] = 'The squad name is required.';
    }
    $profiles = [];
    foreach ($s['profiles'] as $p) {
      $found = Profile::get($p);
      if ($found) {
        $profiles[] = $found['hqId'];
      } else {
        $errors[] = "No profile \"$p\".";
      }
    }
    [$focus, $unknown] = Label::pick($s['focus']);
    if ($unknown) {
      $errors[] = 'Not a label of HQ: ' . implode(', ', $unknown) . '.';
    }
    if ($errors) {
      return [null, $errors];
    }
    $s['profiles'] = array_values(array_unique($profiles));
    $s['focus'] = $focus;
    $now = date('c');
    $s['id'] = $old['id'] ?? self::newId(array_map(fn($x) => (string) ($x['id'] ?? ''), $list));
    $s['createdAt'] = $old['createdAt'] ?? $now;
    $s['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $s;
    } else {
      $list[] = $s;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'squad', $s['id'], $s['name'], $old, $s);
    return [$s, []];
  }

  public static function delete(string $id): bool
  {
    $id = strtoupper(trim($id));
    $list = self::read();
    $kept = array_filter($list, fn($s) => strtoupper((string) ($s['id'] ?? '')) !== $id);
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $s) {
      Activity::add('deleted', 'squad', $id, (string) ($s['name'] ?? $id), self::normalize($s));
    }
    return true;
  }
}
