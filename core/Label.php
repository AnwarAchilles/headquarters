<?php

namespace Headquarters;

/**
 * Label
 *
 * Master data (Dataset page): a label pinned on a topic, e.g. "bug", "idea". {id (slug of the name), name, color (#rrggbb,
 * picked with a color input; shown as a pill: the color as text, the same color faint as its background), description}.
 * The Board filters topics by label; agents set them with write_topic labels and filter read_topic label.
 * Stored in storage/labels.json: [{id, name, color, description, createdAt, updatedAt}]
 */
class Label
{
  public const COLOR = '#c6f25e';

  private static function file(): string
  {
    return Headquarters::storage() . '/labels.json';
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

  private static function normalize(array $l): array
  {
    $color = strtolower(trim((string) ($l['color'] ?? '')));
    return [
      'id' => Headquarters::slug((string) ($l['id'] ?? $l['name'] ?? '')),
      'name' => Headquarters::cut(trim((string) ($l['name'] ?? '')), 40),
      'color' => preg_match('~^#[0-9a-f]{6}$~', $color) ? $color : self::COLOR,
      'description' => Headquarters::cut(trim((string) ($l['description'] ?? '')), 300),
      'createdAt' => (string) ($l['createdAt'] ?? ''),
      'updatedAt' => (string) ($l['updatedAt'] ?? ''),
    ];
  }

  public static function all(): array
  {
    $list = array_values(array_filter(array_map([self::class, 'normalize'], self::read()), fn($l) => $l['id'] !== ''));
    usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $list;
  }

  public static function get(string $id): ?array
  {
    $id = Headquarters::slug($id);
    foreach (self::all() as $l) {
      if ($l['id'] === $id) {
        return $l;
      }
    }
    return null;
  }

  /** Label ids from ids or names (a list or "a, b"): [known ids, unknown]. */
  public static function pick($in): array
  {
    $known = [];
    $unknown = [];
    foreach (is_array($in) ? $in : preg_split('~[,\n]+~', (string) $in) as $x) {
      $x = trim((string) $x);
      if ($x === '') {
        continue;
      }
      if ($l = self::get($x)) {
        $known[] = $l['id'];
      } else {
        $unknown[] = $x;
      }
    }
    return [array_values(array_unique($known)), $unknown];
  }

  /** Create (no id) or update (id) {name, color, description}. Returns [label, errors]. */
  public static function save(array $in): array
  {
    $list = self::read();
    $id = (string) ($in['id'] ?? '');
    $index = null;
    foreach ($list as $i => $l) {
      if ($id !== '' && self::normalize($l)['id'] === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['Label not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    $l = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'color', 'description']))));
    if ($old) {
      $l['id'] = $old['id']; // renaming keeps the id: topics still point to it
    }
    $errors = [];
    if ($l['name'] === '' || $l['id'] === '') {
      $errors[] = 'The label name is required (letters or digits), e.g. bug.';
    } elseif ($index === null && self::get($l['id'])) {
      $errors[] = "The label \"{$l['id']}\" is already there.";
    }
    if ($errors) {
      return [null, $errors];
    }
    $now = date('c');
    $l['createdAt'] = $old['createdAt'] ?? $now;
    $l['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $l;
    } else {
      $list[] = $l;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'label', $l['id'], $l['name'], $old, $l);
    return [$l, []];
  }

  public static function delete(string $id): bool
  {
    $list = self::read();
    $kept = array_filter($list, fn($l) => self::normalize($l)['id'] !== $id);
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $l) {
      Activity::add('deleted', 'label', $id, (string) self::normalize($l)['name'], self::normalize($l));
    }
    return true;
  }
}
