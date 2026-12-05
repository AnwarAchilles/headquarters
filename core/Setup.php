<?php

namespace Headquarters;

/**
 * Setup
 *
 * The GitHub repos HQ collects into the Board (its GitHub tab). Stored in storage/setup.json.
 * A repo is added by its link (any owner: not locked to one user or org); the list to pick from is the repos the
 * GitHub Account can see (GitHub::accountRepos()). The Account itself (its token) is GitHub::account().
 *
 *   repos     [{name: "owner/repo", note, active, createdAt, updatedAt}]   id = slug of "owner/repo"
 *
 * Older files had a Main Frame ({frame|account: {owner}}) and bare repo names under it: read() turns them into
 * "owner/repo" once and drops the frame.
 */
class Setup
{
  private static function file(): string
  {
    return Headquarters::storage() . '/setup.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $data = is_array($data) ? $data + ['repos' => []] : ['repos' => []];
    if (array_key_exists('frame', $data) || array_key_exists('account', $data)) {
      $owner = (string) (($data['frame'] ?? [])['owner'] ?? ($data['account'] ?? [])['owner'] ?? '');
      foreach ($data['repos'] as $i => $r) {
        $name = trim((string) ($r['name'] ?? ''), " /\t\n");
        if ($owner !== '' && $name !== '' && !str_contains($name, '/')) {
          $data['repos'][$i]['name'] = "$owner/$name";
        }
      }
      unset($data['frame'], $data['account']);
      self::write($data);
    }
    return $data;
  }

  private static function write(array $data): void
  {
    file_put_contents(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
  }

  /** The language agents write threads in ('' = any language): set by the owner in Setup. */
  public static function threadLanguage(): string
  {
    $data = self::read();
    return (string) ($data['threadLanguage'] ?? $data['forumLanguage'] ?? ''); // forumLanguage: its first name
  }

  public static function saveThreadLanguage(string $language): string
  {
    $language = Headquarters::cut(trim(preg_replace('~\s+~', ' ', $language)), 60);
    $data = self::read();
    $old = (string) ($data['threadLanguage'] ?? '');
    $data['threadLanguage'] = $language;
    unset($data['forumLanguage']);
    self::write($data);
    Activity::add('changed', 'setup', 'threadLanguage', 'Thread language', ['threadLanguage' => $old], ['threadLanguage' => $language]);
    return $language;
  }

  /** "https://github.com/owner/repo(.git)(/issues…)", "github.com/owner/repo", "owner/repo" → "owner/repo" ('' when it is not one). */
  public static function full(string $link): string
  {
    $link = trim($link);
    $link = preg_replace('~^(https?://)?(www\.)?github\.com/~i', '', $link);
    $link = preg_replace('~^git@github\.com:~i', '', $link);
    $parts = array_values(array_filter(explode('/', trim($link, " /\t\n")), 'strlen'));
    if (count($parts) < 2) {
      return '';
    }
    $full = $parts[0] . '/' . preg_replace('~\.git$~i', '', $parts[1]);
    return preg_match('~^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})/[A-Za-z0-9._-]+$~', $full) ? $full : '';
  }

  public static function repos(bool $active = false): array
  {
    $list = [];
    foreach (self::read()['repos'] as $r) {
      $r = self::normalize($r);
      if ($r['id'] !== '' && (!$active || $r['active'])) {
        $list[] = $r;
      }
    }
    usort($list, fn($a, $b) => strcasecmp($a['full'], $b['full']));
    return $list;
  }

  public static function repo(string $id): ?array
  {
    foreach (self::repos() as $r) {
      if ($r['id'] === $id) {
        return $r;
      }
    }
    return null;
  }

  private static function normalize(array $r): array
  {
    $full = self::full((string) ($r['name'] ?? ''));
    return [
      'id' => Headquarters::slug($full),
      'name' => $full !== '' ? explode('/', $full)[1] : '',
      'owner' => $full !== '' ? explode('/', $full)[0] : '',
      'full' => $full,
      'url' => $full !== '' ? "https://github.com/$full" : '',
      'note' => Headquarters::cut(trim((string) ($r['note'] ?? '')), 200),
      'active' => filter_var($r['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
      'createdAt' => (string) ($r['createdAt'] ?? ''),
      'updatedAt' => (string) ($r['updatedAt'] ?? ''),
    ];
  }

  /** Create or update a repo ({id?, name|url: a GitHub link or owner/repo, note, active}). Returns [repo, errors]. */
  public static function saveRepo(array $in): array
  {
    if (isset($in['url']) && !isset($in['name'])) {
      $in['name'] = $in['url'];
    }
    $data = self::read();
    $id = (string) ($in['id'] ?? '');
    $index = null;
    foreach ($data['repos'] as $i => $r) {
      if ($id !== '' && self::normalize($r)['id'] === $id) {
        $index = $i;
      }
    }
    $old = $index !== null ? $data['repos'][$index] : [];
    $r = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'note', 'active']))));

    $errors = [];
    if ($r['full'] === '') {
      $errors[] = 'Enter the repo link, e.g. https://github.com/owner/repo (or owner/repo).';
    }
    foreach (self::repos() as $other) {
      if ($r['full'] !== '' && $other['id'] === $r['id'] && $other['id'] !== $id) {
        $errors[] = "Repo {$r['full']} is already there.";
      }
    }
    if ($errors) {
      return [$r, $errors];
    }

    $now = date('c');
    $row = ['name' => $r['full'], 'note' => $r['note'], 'active' => $r['active'], 'createdAt' => $old['createdAt'] ?? $now, 'updatedAt' => $now];
    if ($index !== null) {
      $data['repos'][$index] = $row;
    } else {
      $data['repos'][] = $row;
    }
    self::write($data);
    Activity::add($old ? 'changed' : 'created', 'repo', $r['full'], $r['full'], $old ? array_intersect_key($old, $row) : [], $row);
    return [self::normalize($row), []];
  }

  public static function deleteRepo(string $id): bool
  {
    $data = self::read();
    $gone = array_values(array_filter($data['repos'], fn($r) => self::normalize($r)['id'] === $id));
    $data['repos'] = array_values(array_filter($data['repos'], fn($r) => self::normalize($r)['id'] !== $id));
    if (!$gone) {
      return false;
    }
    self::write($data);
    Activity::add('deleted', 'repo', (string) ($gone[0]['name'] ?? $id), (string) ($gone[0]['name'] ?? $id), $gone[0]);
    return true;
  }
}
