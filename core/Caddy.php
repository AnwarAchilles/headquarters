<?php

namespace Headquarters;

/**
 * Caddy
 *
 * `php -S` serves one request at a time (Windows has no workers, no PHP-FPM), so HQ runs Caddy (fetched by Rune Liberation
 * into @liberation/caddy@<version>/) in front of its php -S processes. Caddy is a plain reverse proxy: HQ's PHP is unchanged.
 *
 *   127.0.0.1:<port>          Caddy: the dashboard + /mcp (the tunnel points here, as before)
 *   127.0.0.1:<port + 10>     the first php -S (always); more are added and removed while the Main-Frame is open
 *   127.0.0.1:<port + 10000>  Caddy's admin API (this computer only): the php -S list is changed here without a restart
 *
 * least_conn sends a request to the php -S with the fewest open requests, so one that waits (wait_main_frame) is passed by.
 * Caddy adds X-Forwarded-For / -Proto / -Host to what it forwards; Auth::local() reads those as "from outside" and would
 * lock the owner out. So they are set back to what the request itself carried (cloudflared's stay, a local browser's stay
 * empty) and Cf-Connecting-IP passes untouched: the dashboard stays this computer only. Config in storage/caddy.json.
 */
class Caddy
{
  public const VERSION = '2.11.9';

  /** The php -S ports start this far above the public port; the admin API sits this far above it. */
  public const BASE = 10;
  public const ADMIN = 10000;

  public static function bin(): ?string
  {
    return Liberation::find('caddy', 'caddy');
  }

  public static function url(): string
  {
    return 'https://github.com/caddyserver/caddy/releases/download/v' . self::VERSION . '/caddy_' . self::VERSION . '_'
      . match (PHP_OS_FAMILY) { 'Windows' => 'windows', 'Darwin' => 'mac', default => 'linux' } . '_'
      . (in_array(strtolower(php_uname('m')), ['arm64', 'aarch64'], true) ? 'arm64' : 'amd64')
      . (PHP_OS_FAMILY === 'Windows' ? '.zip' : '.tar.gz');
  }

  public static function file(): string
  {
    return Headquarters::storage() . '/caddy.json';
  }

  /** The first php -S port behind Caddy. */
  public static function base(int $port): int
  {
    return $port + self::BASE;
  }

  public static function admin(int $port): string
  {
    return '127.0.0.1:' . ($port + self::ADMIN);
  }

  /** The Caddy config: listen on $port, forward to the php -S on $upstreams (ports). */
  public static function config(int $port, array $upstreams): array
  {
    $keep = fn($h) => ["{http.request.header.$h}"];
    return [
      'admin' => ['listen' => self::admin($port)],
      'logging' => ['logs' => ['default' => ['level' => 'ERROR']]],
      'apps' => ['http' => ['servers' => ['hq' => [
        'listen' => ["127.0.0.1:$port"],
        'automatic_https' => ['disable' => true],
        'routes' => [['handle' => [[
          '@id' => 'hq_proxy',
          'handler' => 'reverse_proxy',
          'upstreams' => array_map(fn($p) => ['dial' => "127.0.0.1:$p"], array_values($upstreams)),
          'load_balancing' => ['selection_policy' => ['policy' => 'least_conn'], 'try_duration' => '5s'],
          'headers' => ['request' => ['set' => [
            'X-Forwarded-For' => $keep('X-Forwarded-For'),
            'X-Forwarded-Proto' => $keep('X-Forwarded-Proto'),
            'X-Forwarded-Host' => $keep('X-Forwarded-Host'),
          ]]],
        ]]]],
      ]]]],
    ];
  }

  /** Write storage/caddy.json for `caddy run`; returns its path. */
  public static function write(int $port, array $upstreams): string
  {
    Headquarters::put(self::file(), json_encode(self::config($port, $upstreams), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    return self::file();
  }

  /** The port Caddy listens on (Echoes server.port, as before). */
  public static function port(): int
  {
    return (int) (getenv('HQ_PORT') ?: (Echoes::get('server.port') ?: 8081)); // HQ_PORT: a test stack on another port
  }

  /** A call to the admin API: [code, decoded body]; code 0 = Caddy does not answer. */
  private static function api(string $method, string $path, $body = null): array
  {
    if (!function_exists('curl_init')) {
      return [0, null];
    }
    $c = curl_init('http://' . self::admin(self::port()) . $path);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
      CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    if ($body !== null) {
      curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $out = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, is_string($out) ? json_decode($out, true) : null];
  }

  /** Is Caddy in front of HQ (its admin API answers)? */
  public static function running(): bool
  {
    return self::api('GET', '/config/apps/http/servers/hq/listen')[0] === 200;
  }

  /** The php -S ports Caddy forwards to now (null = Caddy does not answer). */
  public static function upstreams(): ?array
  {
    [$code, $list] = self::api('GET', '/id/hq_proxy/upstreams');
    if ($code !== 200 || !is_array($list)) {
      return null;
    }
    return array_values(array_map(fn($u) => (int) substr(strrchr((string) ($u['dial'] ?? ''), ':'), 1), $list));
  }

  /** Forward to one more php -S. */
  public static function add(int $port): bool
  {
    $now = self::upstreams();
    if ($now === null) {
      return false;
    }
    return in_array($port, $now, true) || self::api('POST', '/id/hq_proxy/upstreams', ['dial' => "127.0.0.1:$port"])[0] === 200;
  }

  /** Stop forwarding to a php -S (never the last one). */
  public static function remove(int $port): bool
  {
    $now = self::upstreams();
    if ($now === null || count($now) < 2) {
      return false;
    }
    $i = array_search($port, $now, true);
    return $i === false || self::api('DELETE', "/id/hq_proxy/upstreams/$i")[0] === 200;
  }
}
