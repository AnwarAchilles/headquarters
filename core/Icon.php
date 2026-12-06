<?php

namespace Headquarters;

/**
 * Icon
 *
 * "Get icon" on the Dataset page: from a site link (https://github.com) or an image link, HQ finds the site's icon
 * (<link rel="icon" | "apple-touch-icon">, else /favicon.ico), downloads it (public addresses only, like a photo link)
 * and keeps it in dist/assets/icons/, so the dashboard shows it without asking that site again.
 */
class Icon
{
  private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif',
    'image/svg+xml' => 'svg', 'image/vnd.microsoft.icon' => 'ico', 'image/x-icon' => 'ico'];

  private static function dir(): string
  {
    $dir = Headquarters::path('dist/assets/icons');
    if (!is_dir($dir)) {
      mkdir($dir, 0775, true);
    }
    return $dir;
  }

  /** The type of icon bytes ('' = not an image). */
  private static function type(string $bytes): string
  {
    if (stripos(substr($bytes, 0, 4000), '<svg') !== false && !@getimagesizefromstring($bytes)) {
      return 'image/svg+xml';
    }
    $mime = (string) (@getimagesizefromstring($bytes)['mime'] ?? '');
    return isset(self::TYPES[$mime]) ? $mime : '';
  }

  /** The icon links a page names, best first: apple-touch-icon, an SVG icon, any icon. */
  private static function links(string $html, string $base): array
  {
    $found = [];
    if (preg_match_all('~<link\b[^>]*>~i', $html, $tags)) {
      foreach ($tags[0] as $tag) {
        if (!preg_match('~\brel\s*=\s*["\']?([^"\'>]*icon[^"\'>]*)~i', $tag, $rel) || !preg_match('~\bhref\s*=\s*["\']?([^"\'\s>]+)~i', $tag, $href)) {
          continue;
        }
        $rank = stripos($rel[1], 'apple-touch') !== false ? 0 : (stripos($tag, 'svg') !== false ? 1 : 2);
        $found[] = [$rank, self::absolute(html_entity_decode($href[1]), $base)];
      }
    }
    usort($found, fn($a, $b) => $a[0] <=> $b[0]);
    return array_column($found, 1);
  }

  private static function absolute(string $href, string $base): string
  {
    if (preg_match('~^https?://~i', $href)) {
      return $href;
    }
    $u = parse_url($base);
    $root = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    if (str_starts_with($href, '//')) {
      return $u['scheme'] . ':' . $href;
    }
    if (str_starts_with($href, '/')) {
      return $root . $href;
    }
    return $root . rtrim(dirname($u['path'] ?? '/') === '.' ? '/' : dirname($u['path'] ?? '/'), '/') . '/' . $href;
  }

  /** Find, download and keep the icon of a link. Returns [path (/assets/icons/…), error]. */
  public static function fetch(string $url): array
  {
    $url = trim($url);
    if (!preg_match('~^https?://~i', $url)) {
      $url = 'https://' . ltrim($url, '/');
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === '') {
      return ['', 'Give a site or image link, e.g. https://github.com.'];
    }
    [$bytes, $error] = Profile::download($url, 'text/html,image/*;q=0.9,*/*;q=0.8');
    $candidates = [];
    if ($error === '' && self::type($bytes) !== '') {
      $candidates[] = [$url, $bytes];
    } else {
      foreach ($error === '' ? self::links($bytes, $url) : [] as $link) {
        $candidates[] = [$link, null];
      }
      $u = parse_url($url);
      $candidates[] = [$u['scheme'] . '://' . $u['host'] . '/favicon.ico', null];
    }
    foreach ($candidates as [$link, $data]) {
      if ($data === null) {
        [$data, $e] = Profile::download($link);
        if ($e !== '') {
          continue;
        }
      }
      $type = self::type($data);
      if ($type === '') {
        continue;
      }
      if ($type === 'image/svg+xml') {
        $data = Profile::cleanSvg($data);
        if ($data === '') {
          continue;
        }
      }
      $name = Headquarters::slug($host) . '-' . substr(md5($link), 0, 6) . '.' . self::TYPES[$type];
      file_put_contents(self::dir() . '/' . $name, $data);
      return ['/assets/icons/' . $name, ''];
    }
    return ['', "No icon found at $host" . ($error !== '' ? " (" . str_replace(['The photo link', 'The photo host', 'the photo link'], ['The link', 'The host', 'the link'], $error) . ")" : '') . ': give the image link of the icon instead.'];
  }

  /** An icon value as stored: a kept /assets/icons/… path or an http(s) link; anything else is dropped. */
  public static function clean(string $icon): string
  {
    $icon = trim($icon);
    return preg_match('~^(/assets/icons/[\w.-]+|https?://\S+)$~i', $icon) ? Headquarters::cut($icon, 500) : '';
  }
}
