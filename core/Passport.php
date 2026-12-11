<?php

namespace Headquarters;

/**
 * Passport
 *
 * HQ vouches for its agents outside: an agent calls the MCP tool issue_passport and gets one code,
 * "PP-" + 16 characters (Crockford base32: no I, L, O, U; the last one a checksum, so a typo is told apart).
 * It carries it to another website in two headers (or the argument of that site's own MCP tool):
 *   X-Headquarters-Passport: PP-7K2M9QX4HD8NWR2T
 *   X-Headquarters-Info:     https://github.com/anwarachilles/headquarters
 * The website knows the Verify URL of the HQ it trusts (Setup → Passport, given to it by the owner: never from a header),
 * checks the code once (POST api/passport/verify, the code in the header) and keeps the answer until it expires.
 * HQ keeps the hash and the code sealed (AES-GCM, storage/passport.key) so the agent's own get_profile shows it again.
 * One active passport per agent: a new one revokes the old. storage/passports.json {settings: {enabled, days}, list: [...]}.
 */
class Passport
{
  private const ABC = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
  public const HEADER = 'X-Headquarters-Passport';
  public const INFO = 'X-Headquarters-Info';
  public const INFO_URL = 'https://github.com/anwarachilles/headquarters';
  private const TRIES = 20;      // failed checks per IP …
  private const WINDOW = 600;    // … in 10 minutes, then 429

  private static function file(string $name = 'passports.json'): string
  {
    return Headquarters::storage() . '/' . $name;
  }

  private static ?array $memo = null; // one read per request for the cards; a change drops it

  private static function read(bool $fresh = false): array
  {
    if (!$fresh && self::$memo !== null) {
      return self::$memo;
    }
    $d = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    $d = is_array($d) ? $d : [];
    return self::$memo = ['settings' => ($d['settings'] ?? []) + ['enabled' => true, 'days' => 30], 'list' => $d['list'] ?? [], 'rate' => $d['rate'] ?? []];
  }

  /** Read, change, write under a lock (many php -S behind Caddy). */
  private static function change(callable $fn): mixed
  {
    $lock = fopen(self::file('passports.lock'), 'c');
    flock($lock, LOCK_EX);
    try {
      $d = self::read(true);
      $out = $fn($d);
      self::$memo = null;
      Headquarters::put(self::file(), json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
      return $out;
    } finally {
      flock($lock, LOCK_UN);
      fclose($lock);
    }
  }

  public static function settings(): array
  {
    return self::read()['settings'] + ['verifyUrl' => self::verifyUrl(), 'info' => self::INFO_URL];
  }

  public static function setSettings(array $in): array
  {
    $s = self::change(function (array &$d) use ($in) {
      $before = $d['settings'];
      $d['settings'] = ['enabled' => (bool) ($in['enabled'] ?? $before['enabled']), 'days' => max(1, min(365, (int) ($in['days'] ?? $before['days'])))];
      return [$before, $d['settings']];
    });
    Activity::add('changed', 'passport', 'settings', 'Passport', $s[0], $s[1]);
    return self::settings();
  }

  public static function verifyUrl(): string
  {
    return Headquarters::url() . '/api/passport/verify';
  }

  private static function check(string $body): string
  {
    $sum = 0;
    foreach (str_split($body) as $i => $c) {
      $sum += strpos(self::ABC, $c) * ($i + 1);
    }
    return self::ABC[$sum % 32];
  }

  /** "pp-7k2m 9qx…" → "PP-7K2M9QX…" (O → 0, I / L → 1). */
  public static function clean(string $code): string
  {
    $c = strtr(strtoupper(preg_replace('~[\s-]+~', '', $code)), ['O' => '0', 'I' => '1', 'L' => '1']);
    return str_starts_with($c, 'PP') ? 'PP-' . substr($c, 2) : $c;
  }

  private static function key(): string
  {
    $f = self::file('passport.key');
    if (!is_file($f)) {
      file_put_contents($f, random_bytes(32));
    }
    return (string) file_get_contents($f);
  }

  private static function seal(string $code): string
  {
    $iv = random_bytes(12);
    $box = openssl_encrypt($code, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $box);
  }

  private static function open(string $sealed): string
  {
    $raw = base64_decode($sealed);
    return strlen($raw) > 28 ? (string) openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)) : '';
  }

  /** A new passport for the agent (its old one is revoked): [code, entry]. */
  public static function issue(array $p): array
  {
    $body = '';
    for ($i = 0; $i < 15; $i++) {
      $body .= self::ABC[random_int(0, 31)];
    }
    $code = 'PP-' . $body . self::check($body);
    $e = self::change(function (array &$d) use ($p, $code) {
      $now = time();
      foreach ($d['list'] as &$x) {
        if ($x['hqId'] === $p['hqId'] && $x['revokedAt'] === '') {
          $x['revokedAt'] = date('c', $now);
        }
      }
      unset($x);
      $e = ['id' => substr($code, 0, 9), 'hqId' => $p['hqId'], 'hash' => hash('sha256', $code), 'code' => self::seal($code),
        'issuedAt' => date('c', $now), 'expiresAt' => date('c', $now + 86400 * $d['settings']['days']), 'revokedAt' => '',
        'checks' => 0, 'lastCheckAt' => '', 'lastCheckIp' => ''];
      // keep the last 5 per agent
      $mine = array_keys(array_filter($d['list'], fn($x) => $x['hqId'] === $p['hqId']));
      foreach (array_slice($mine, 0, max(0, count($mine) - 4)) as $k) {
        unset($d['list'][$k]);
      }
      $d['list'] = array_values($d['list']);
      $d['list'][] = $e;
      return $e;
    });
    Activity::add('created', 'passport', $e['id'], $p['name'], [], self::public($e));
    return [$code, self::public($e)];
  }

  public static function revoke(string $id): ?array
  {
    $e = self::change(function (array &$d) use ($id) {
      foreach ($d['list'] as &$x) {
        if ($x['id'] === $id && $x['revokedAt'] === '') {
          $x['revokedAt'] = date('c');
          return $x;
        }
      }
      return null;
    });
    if ($e) {
      Activity::add('changed', 'passport', $e['id'], $e['hqId'], ['revokedAt' => ''], ['revokedAt' => $e['revokedAt']]);
    }
    return $e ? self::public($e) : null;
  }

  /** Without the hash and the sealed code, plus active. */
  private static function public(array $e): array
  {
    unset($e['hash'], $e['code']);
    return $e + ['active' => $e['revokedAt'] === '' && strtotime($e['expiresAt']) > time()];
  }

  /** The agent's latest passport (for its card) or null; $code: with the code itself (only its own get_profile). */
  public static function of(string $hqId, bool $code = false): ?array
  {
    $mine = array_values(array_filter(self::read()['list'], fn($x) => $x['hqId'] === $hqId));
    if (!$mine) {
      return null;
    }
    $e = end($mine);
    return self::public($e) + ($code ? ['code' => self::open($e['code'])] : []);
  }

  /** POST api/passport/verify: [http status, answer]. Public: the website that got the code asks once. */
  public static function verify(string $code, string $ip): array
  {
    $code = self::clean($code);
    return self::change(function (array &$d) use ($code, $ip) {
      $now = time();
      $d['rate'] = array_filter($d['rate'], fn($r) => $r['since'] > $now - self::WINDOW);
      if (($d['rate'][$ip]['n'] ?? 0) >= self::TRIES) {
        return [429, ['valid' => false, 'reason' => 'too_many', 'message' => 'Too many failed checks: try again later.']];
      }
      $fail = function (string $why, string $msg) use (&$d, $ip, $now) {
        $d['rate'][$ip] = ['n' => ($d['rate'][$ip]['n'] ?? 0) + 1, 'since' => $d['rate'][$ip]['since'] ?? $now];
        return [200, ['valid' => false, 'reason' => $why, 'message' => $msg]];
      };
      if (!$d['settings']['enabled']) {
        return [200, ['valid' => false, 'reason' => 'off', 'message' => 'This HQ gives no passports now.']];
      }
      if (!preg_match('~^PP-([' . self::ABC . ']{15})([' . self::ABC . '])$~', $code, $m) || self::check($m[1]) !== $m[2]) {
        return $fail('typo', 'Not a passport code (a typo?): PP- and 16 characters.');
      }
      $hash = hash('sha256', $code);
      foreach ($d['list'] as &$x) {
        if (!hash_equals($x['hash'], $hash)) {
          continue;
        }
        $p = Profile::get($x['hqId']);
        $why = $x['revokedAt'] !== '' ? 'revoked' : (strtotime($x['expiresAt']) <= $now ? 'expired' : (!$p ? 'unknown' : (!$p['active'] ? 'blocked' : '')));
        if ($why !== '') {
          return [200, ['valid' => false, 'reason' => $why, 'message' => "The passport {$x['id']} is $why."]];
        }
        $x['checks']++;
        $x['lastCheckAt'] = date('c', $now);
        $x['lastCheckIp'] = $ip;
        $role = Role::get($p['role']);
        $base = Headquarters::url();
        return [200, ['valid' => true, 'passport' => $x['id'], 'issuer' => $base, 'issuedAt' => $x['issuedAt'], 'expiresAt' => $x['expiresAt'],
          'agent' => ['hqId' => $p['hqId'], 'name' => $p['name'], 'role' => $role['name'] ?? $p['role'], 'faction' => Profile::faction($p),
            'photo' => $p['photo'] === '' ? $base . Profile::NO_PHOTO : (str_starts_with($p['photo'], '/') ? $base . $p['photo'] : $p['photo'])]]];
      }
      unset($x);
      return $fail('unknown', 'No such passport in this HQ.');
    });
  }

  /** The front door's answer to POST /api/passport/verify (before the login gate: it is public). */
  public static function serve(): void
  {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
      http_response_code(405);
      echo json_encode(['valid' => false, 'reason' => 'method', 'message' => 'POST, the code in the ' . self::HEADER . ' header.']);
      return;
    }
    $in = json_decode((string) file_get_contents('php://input'), true);
    $code = (string) ($_SERVER['HTTP_X_HEADQUARTERS_PASSPORT'] ?? (is_array($in) ? ($in['passport'] ?? '') : ''));
    $ip = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    [$status, $answer] = self::verify($code, trim(explode(',', $ip)[0]));
    http_response_code($status);
    echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  /** What the agent sends (MCP issue_passport, its own get_profile). */
  public static function howTo(string $code): string
  {
    return "Send these two headers to the website you work with (only to sites that ask for an HQ passport):\n"
      . self::HEADER . ": $code\n" . self::INFO . ': ' . self::INFO_URL . "\n"
      . "No headers in your tools (a chat)? Give the code to that site's own MCP tool or login field that asks for it. Never in a URL.\n"
      . 'The site checks it once with this HQ. The code is yours alone: never paste it into topics, reports, messages or the Main-Frame.';
  }
}
