<?php

namespace Headquarters;

/**
 * WebPush
 *
 * Real Web Push (RFC 8030 / 8291 / 8292) with PHP's own openssl, no library: a note to HQ reaches the owner's browser
 * also when every HQ tab is closed. The browser subscribes in Setup (its service worker, dist/sw.js); HQ keeps the
 * subscription and, the moment an event happens (Inbox::send to HQ), encrypts the payload (aes128gcm, ECDH P-256 +
 * HKDF) and posts it to the browser's push service, signed with HQ's VAPID key (ES256 JWT).
 *
 *   storage/push.key   the VAPID private key (PEM, made once, never leaves this machine, never in an API answer)
 *   storage/push.json  {subs: [{id, endpoint, p256dh, auth, agent, createdAt, lastAt, lastStatus, fails}]}
 *
 * Safety: an endpoint must be https on a known push service (no request to any other host: Web Push is otherwise an
 * open door to make HQ call anything); a 404 / 410 drops the subscription; 5 failures in a row drop it too. The poll
 * (Notify in index.js) stays as the fallback; one tag per item, so a browser never shows the same item twice.
 */
class WebPush
{
  /** Push services a subscription may point to (a host or its suffix). */
  public const HOSTS = ['fcm.googleapis.com', 'android.googleapis.com', 'push.services.mozilla.com', 'notify.windows.com', 'push.apple.com'];
  public const MAX_FAILS = 5;
  public const MAX_SUBS = 20;

  /** For the tests: fn(string $url, array $headers, string $body): int (the HTTP status). Null = curl. */
  public static $transport = null;

  private static function keyFile(): string
  {
    return Headquarters::storage() . '/push.key';
  }

  private static function file(): string
  {
    return Headquarters::storage() . '/push.json';
  }

  public static function b64(string $bytes): string
  {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }

  public static function unb64(string $text): string
  {
    return (string) base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
  }

  /* ---------- keys ---------- */

  /** A new P-256 key (a small openssl.cnf of our own: PHP on Windows finds none). */
  public static function newKey()
  {
    $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'config' => Headquarters::path('core/bin/openssl.cnf')]);
    if (!$key) {
      throw new \RuntimeException('openssl could not make a P-256 key.');
    }
    return $key;
  }

  /** HQ's VAPID key, made on the first ask. */
  private static function key()
  {
    if (!is_file(self::keyFile())) {
      $key = self::newKey();
      openssl_pkey_export($key, $pem, null, ['config' => Headquarters::path('core/bin/openssl.cnf')]);
      Headquarters::put(self::keyFile(), $pem);
      @chmod(self::keyFile(), 0600);
    }
    return openssl_pkey_get_private((string) file_get_contents(self::keyFile()));
  }

  /** A key's public point, uncompressed (65 bytes: 0x04 || X || Y). */
  public static function point($key): string
  {
    $ec = openssl_pkey_get_details($key)['ec'];
    return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
  }

  /** The application server key the browser subscribes with (base64url). */
  public static function publicKey(): string
  {
    return self::b64(self::point(self::key()));
  }

  /** A raw P-256 point as an openssl public key. */
  public static function pointKey(string $point)
  {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
  }

  /* ---------- the VAPID JWT (RFC 8292) ---------- */

  public static function jwt(string $endpoint, int $ttl = 43200): string
  {
    $u = parse_url($endpoint);
    $url = Headquarters::url();
    $claims = ['aud' => "{$u['scheme']}://{$u['host']}", 'exp' => time() + $ttl, 'sub' => str_starts_with($url, 'https://') ? $url : 'mailto:headquarters@localhost'];
    $input = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES));
    openssl_sign($input, $der, self::key(), OPENSSL_ALGO_SHA256);
    return $input . '.' . self::b64(self::raw($der));
  }

  /** An ECDSA signature from DER (SEQUENCE {INTEGER r, INTEGER s}) to r || s, 32 bytes each. */
  private static function raw(string $der): string
  {
    $at = 2;
    $out = '';
    for ($n = 0; $n < 2; $n++) {
      $len = ord($der[$at + 1]);
      $int = ltrim(substr($der, $at + 2, $len), "\0");
      $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
      $at += 2 + $len;
    }
    return $out;
  }

  /* ---------- the payload (RFC 8291, aes128gcm) ---------- */

  /** Encrypt $text for a subscription (its p256dh + auth, base64url): the request body. */
  public static function encrypt(string $text, string $p256dh, string $auth, ?string $salt = null, $mine = null): string
  {
    $ua = self::unb64($p256dh);
    $secret = self::unb64($auth);
    if (strlen($ua) !== 65 || $ua[0] !== "\x04" || strlen($secret) !== 16) {
      throw new \InvalidArgumentException('Not a push subscription key.');
    }
    $mine = $mine ?: self::newKey(); // fixed only in the tests (the RFC 8291 example)
    $as = self::point($mine);
    $shared = openssl_pkey_derive(self::pointKey($ua), $mine, 32);
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $ua . $as, $secret);
    $salt = $salt ?? random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $cipher = openssl_encrypt($text . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $as . $cipher . $tag;
  }

  /* ---------- subscriptions ---------- */

  private static function read(): array
  {
    $d = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return array_values(array_filter((array) ($d['subs'] ?? []), 'is_array'));
  }

  private static function write(array $subs): void
  {
    Headquarters::put(self::file(), json_encode(['subs' => array_values($subs)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  }

  /** '' = an endpoint HQ may post to; else why not. */
  public static function endpointError(string $url): string
  {
    $u = parse_url($url);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['port']) && (int) $u['port'] !== 443) {
      return 'The endpoint must be an https address of a push service.';
    }
    $host = strtolower($u['host']);
    foreach (self::HOSTS as $h) {
      if ($host === $h || str_ends_with($host, ".$h")) {
        return '';
      }
    }
    return "Not a known push service: $host.";
  }

  /** The browsers, without their keys (for the dashboard). */
  public static function all(): array
  {
    return array_map(fn($s) => ['id' => $s['id'], 'service' => parse_url($s['endpoint'], PHP_URL_HOST), 'agent' => $s['agent'], 'createdAt' => $s['createdAt'],
      'lastAt' => $s['lastAt'] ?? '', 'lastStatus' => $s['lastStatus'] ?? 0], self::read());
  }

  /** Keep a browser's subscription {endpoint, keys: {p256dh, auth}}. Returns [the id, error]. */
  public static function subscribe(array $sub, string $agent = ''): array
  {
    $endpoint = trim((string) ($sub['endpoint'] ?? ''));
    $p256dh = (string) ($sub['keys']['p256dh'] ?? '');
    $auth = (string) ($sub['keys']['auth'] ?? '');
    if (($e = self::endpointError($endpoint)) !== '') {
      return [null, $e];
    }
    $ua = self::unb64($p256dh);
    if (strlen($ua) !== 65 || $ua[0] !== "\x04" || strlen(self::unb64($auth)) !== 16 || !self::pointKey($ua)) {
      return [null, 'The subscription keys are not valid.'];
    }
    $subs = array_values(array_filter(self::read(), fn($s) => $s['endpoint'] !== $endpoint));
    if (count($subs) >= self::MAX_SUBS) {
      return [null, 'Too many browsers: remove one first.'];
    }
    $id = 'PS-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    $subs[] = ['id' => $id, 'endpoint' => Headquarters::cut($endpoint, 1000), 'p256dh' => $p256dh, 'auth' => $auth,
      'agent' => Headquarters::cut(trim($agent), 160), 'createdAt' => date('c'), 'lastAt' => '', 'lastStatus' => 0, 'fails' => 0];
    self::write($subs);
    Activity::add('created', 'push', $id, 'a browser for push', [], ['service' => parse_url($endpoint, PHP_URL_HOST)]);
    return [$id, ''];
  }

  /** Forget a browser (by its id or its endpoint). */
  public static function remove(string $idOrEndpoint): bool
  {
    $subs = self::read();
    $keep = array_values(array_filter($subs, fn($s) => $s['id'] !== $idOrEndpoint && $s['endpoint'] !== $idOrEndpoint));
    if (count($keep) === count($subs)) {
      return false;
    }
    self::write($keep);
    return true;
  }

  /* ---------- sending ---------- */

  /** Post one encrypted message; the HTTP status (0 = no answer). */
  private static function post(array $s, string $body, string $urgency = 'high', int $ttl = 86400): int
  {
    $headers = ['TTL: ' . $ttl, 'Urgency: ' . $urgency, 'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm',
      'Authorization: vapid t=' . self::jwt($s['endpoint']) . ', k=' . self::publicKey()];
    if (self::$transport) {
      return (int) (self::$transport)($s['endpoint'], $headers, $body);
    }
    if (!function_exists('curl_init')) {
      return 0;
    }
    $c = curl_init($s['endpoint']);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
    curl_exec($c);
    $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    return $status;
  }

  /**
   * Push to every subscribed browser: {title, body, url, tag, icon}. A gone subscription (404 / 410) or one failing
   * MAX_FAILS times in a row is dropped. Returns [sent, dropped].
   */
  public static function notify(array $message): array
  {
    $subs = self::read();
    if (!$subs) {
      return [0, 0];
    }
    $json = json_encode([
      'title' => Headquarters::cut((string) ($message['title'] ?? 'Headquarters'), 120), 'body' => Headquarters::cut((string) ($message['body'] ?? ''), 400),
      'url' => (string) ($message['url'] ?? '/'), 'tag' => (string) ($message['tag'] ?? ''), 'icon' => (string) ($message['icon'] ?? '/assets/brand/headquarters-192.png'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $sent = $dropped = 0;
    $keep = [];
    foreach ($subs as $s) {
      if (self::endpointError($s['endpoint']) !== '') {
        $dropped++;
        continue;
      }
      try {
        $status = self::post($s, self::encrypt($json, $s['p256dh'], $s['auth']));
      } catch (\Throwable $e) {
        $status = 0;
      }
      $s['lastAt'] = date('c');
      $s['lastStatus'] = $status;
      if ($status === 404 || $status === 410) {
        $dropped++;
        continue;
      }
      $s['fails'] = $status >= 200 && $status < 300 ? 0 : (int) ($s['fails'] ?? 0) + 1;
      if ($s['fails'] >= self::MAX_FAILS) {
        $dropped++;
        continue;
      }
      $sent += $s['fails'] === 0 ? 1 : 0;
      $keep[] = $s;
    }
    // another process may have added one meanwhile: keep those too
    $now = array_column(self::read(), null, 'id');
    foreach ($keep as $s) {
      $now[$s['id']] = isset($now[$s['id']]) ? $s : null;
    }
    foreach (array_diff(array_column($subs, 'id'), array_column($keep, 'id')) as $gone) {
      unset($now[$gone]);
    }
    self::write(array_values(array_filter($now)));
    return [$sent, $dropped];
  }
}
