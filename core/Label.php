<?php

namespace Headquarters;

/**
 * Label
 *
 * Master data (Dataset page): a label pinned on a topic, e.g. "bug", "idea". {id LB-XXXXXX (made by HQ, never changes),
 * slug (of the name: the label is found by it too, and old topics/squads pointed at it), name, color (#rrggbb, picked
 * with a color input; shown as a pill: the color as text, the same color faint as its background), description}.
 * The Board filters topics by label; agents set them with write_topic labels and filter read_topic label (an id, slug or name).
 * Stored in storage/labels.json: [{id, slug, name, color, description, createdAt, updatedAt}]
 */
class Label
{
  public const COLOR = '#c6f25e';

  private static ?array $cache = null;

  private static function file(): string
  {
    return Headquarters::storage() . '/labels.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $list = is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    return self::migrate($list);
  }

  private static function write(array $list): void
  {
    self::$cache = null;
    Headquarters::put(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  /** A new label id: "LB-" + 6 letters/digits (no 0/O/1/I). */
  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'LB-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  private static function isId(string $id): bool
  {
    return preg_match('~^LB-[A-Z0-9]{6}$~', $id) === 1;
  }

  /**
   * Labels used to have a slug id ("idea"): give each an LB- id once, keep the old one as "slug", and move what pointed
   * at it (the labels of every topic, the focus of every squad).
   */
  private static function migrate(array $list): array
  {
    $map = [];
    $taken = array_column($list, 'id');
    foreach ($list as $i => $l) {
      if (self::isId(strtoupper((string) ($l['id'] ?? '')))) {
        continue;
      }
      $old = Headquarters::slug((string) ($l['id'] ?? $l['name'] ?? ''));
      $taken[] = $id = self::newId($taken);
      $list[$i] = ['id' => $id, 'slug' => $old] + array_diff_key($l, ['id' => 1, 'slug' => 1]);
      $map[$old] = $id;
    }
    if (!$map) {
      return $list;
    }
    self::write($list);
    $move = function (string $file, string $key) use ($map) {
      $path = Headquarters::storage() . '/' . $file;
      $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
      if (!is_array($data)) {
        return;
      }
      foreach ($data as &$item) {
        if (is_array($item) && is_array($item[$key] ?? null)) {
          $item[$key] = array_values(array_unique(array_map(fn($x) => $map[Headquarters::slug((string) $x)] ?? $x, $item[$key])));
        }
      }
      unset($item);
      Headquarters::put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    };
    $move('topics.json', 'labels');
    $move('squads.json', 'focus');
    return $list;
  }

  private static function normalize(array $l): array
  {
    $color = strtolower(trim((string) ($l['color'] ?? '')));
    $name = Headquarters::cut(trim((string) ($l['name'] ?? '')), 40);
    return [
      'id' => strtoupper(trim((string) ($l['id'] ?? ''))),
      'slug' => Headquarters::slug($name),
      'name' => $name,
      'color' => preg_match('~^#[0-9a-f]{6}$~', $color) ? $color : self::COLOR,
      'description' => Headquarters::cut(trim((string) ($l['description'] ?? '')), 300),
      'createdAt' => (string) ($l['createdAt'] ?? ''),
      'updatedAt' => (string) ($l['updatedAt'] ?? ''),
    ];
  }

  public static function all(): array
  {
    if (self::$cache === null) {
      $list = array_values(array_filter(array_map([self::class, 'normalize'], self::read()), fn($l) => self::isId($l['id'])));
      usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
      self::$cache = $list;
    }
    return self::$cache;
  }

  /** The LB- id of a label from its id (any case), its slug or its name; '' when none. */
  public static function key(string $x): string
  {
    $id = strtoupper(trim($x));
    $slug = Headquarters::slug($x);
    foreach (self::all() as $l) {
      if ($l['id'] === $id || ($slug !== '' && $l['slug'] === $slug)) {
        return $l['id'];
      }
    }
    return '';
  }

  public static function get(string $x): ?array
  {
    $id = self::key($x);
    foreach (self::all() as $l) {
      if ($id !== '' && $l['id'] === $id) {
        return $l;
      }
    }
    return null;
  }

  /** Label ids from ids, slugs or names (a list or "a, b"): [known ids, unknown]. */
  public static function pick($in): array
  {
    $known = [];
    $unknown = [];
    foreach (is_array($in) ? $in : preg_split('~[,\n]+~', (string) $in) as $x) {
      $x = trim((string) $x);
      if ($x === '') {
        continue;
      }
      if ($id = self::key($x)) {
        $known[] = $id;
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
    $id = trim((string) ($in['id'] ?? ''));
    $index = null;
    if ($id !== '') {
      $key = self::key($id);
      foreach ($list as $i => $l) {
        if ($key !== '' && strtoupper((string) ($l['id'] ?? '')) === $key) {
          $index = $i;
        }
      }
      if ($index === null) {
        return [null, ['Label not found.']];
      }
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    $l = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'color', 'description']))));
    $l['id'] = $old['id'] ?? self::newId(array_column(self::all(), 'id'));
    $errors = [];
    if ($l['name'] === '' || $l['slug'] === '') {
      $errors[] = 'The label name is required (letters or digits), e.g. bug.';
    } elseif (($same = self::key($l['slug'])) !== '' && $same !== $l['id']) {
      $errors[] = "The label \"{$l['name']}\" is already there ($same).";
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
    $id = self::key($id);
    if ($id === '') {
      return false;
    }
    $list = self::read();
    $kept = array_filter($list, fn($l) => strtoupper((string) ($l['id'] ?? '')) !== $id);
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $l) {
      Activity::add('deleted', 'label', $id, (string) self::normalize($l)['name'], self::normalize($l));
    }
    return true;
  }
}
