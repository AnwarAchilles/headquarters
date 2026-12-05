<?php

namespace Headquarters;

/**
 * Auth
 *
 * Who may use Headquarters from outside this machine. Headquarters is its own OAuth 2.1 authorization server and the
 * resource server of its MCP endpoint, the way the MCP specification describes it:
 *   GET  /.well-known/oauth-protected-resource      RFC 9728 — where to get a token for /mcp (…/api/mcp names /api/mcp)
 *   GET  /.well-known/oauth-authorization-server    RFC 8414 — the endpoints below
 *   POST /oauth/register                             RFC 7591 — dynamic client registration (Claude.ai, …)
 *   GET  /oauth/authorize  → owner password → code   authorization code + PKCE S256 only
 *   POST /oauth/token                                code → access + refresh token; refresh_token grant (rotated)
 *   GET  /oauth/login, /oauth/logout                 a browser session for the Studio on the public address
 *
 * Off until an owner password exists (php cast auth --password). Requests from this machine itself are always
 * allowed; anything that came through a tunnel or a proxy needs a bearer token or the Studio session.
 * State lives in .echoes/auth.json (only sha256 of codes and tokens), the password hash in .echoes/data.json.
 */
class Auth
{
  public const ACCESS_TTL = 3600;          // 1 hour
  public const REFRESH_TTL = 30 * 86400;   // 30 days
  public const CODE_TTL = 300;             // 5 minutes
  public const SESSION_TTL = 14 * 86400;   // 14 days
  public const COOKIE = 'hq_session';
  public const SCOPE = 'headquarters';

  /* ─────────────────────────── state ─────────────────────────── */

  public static function enabled(): bool
  {
    return (string) Echoes::get('auth.owner', '') !== '';
  }

  public static function setPassword(?string $password): void
  {
    Echoes::set('auth.owner', $password === null || $password === '' ? null : password_hash($password, PASSWORD_DEFAULT));
  }

  public static function checkPassword(string $password): bool
  {
    $hash = (string) Echoes::get('auth.owner', '');
    return $hash !== '' && password_verify($password, $hash);
  }

  /** auth.json with the expired codes / tokens / sessions dropped. */
  private static function state(): array
  {
    $s = Echoes::read('auth') + ['clients' => [], 'codes' => [], 'tokens' => [], 'refresh' => [], 'sessions' => []];
    $now = time();
    foreach (['codes', 'tokens', 'refresh', 'sessions'] as $k) {
      $s[$k] = array_filter((array) $s[$k], fn($x) => ($x['exp'] ?? 0) > $now);
    }
    return $s;
  }

  private static function save(array $s): void
  {
    Echoes::write('auth', $s);
  }

  /** Forget every client, token and session (php cast auth --revoke). */
  public static function revoke(): void
  {
    self::save(['clients' => [], 'codes' => [], 'tokens' => [], 'refresh' => [], 'sessions' => []]);
  }

  public static function summary(): array
  {
    $s = self::state();
    return ['enabled' => self::enabled(), 'clients' => count($s['clients']), 'tokens' => count($s['tokens']),
      'sessions' => count($s['sessions']), 'names' => array_values(array_map(fn($c) => $c['name'] ?? '?', $s['clients']))];
  }

  private static function random(int $bytes = 32): string
  {
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
  }

  private static function hash(string $secret): string
  {
    return hash('sha256', $secret);
  }

  /* ─────────────────────────── who is asking ─────────────────────────── */

  /** A request made on this machine (not forwarded by cloudflared or another proxy). */
  public static function isLocal(): bool
  {
    if (PHP_SAPI === 'cli') {
      return true; // php cast … (MCP over stdio, renders) runs on this machine
    }
    // cloudflared connects from 127.0.0.1 too, but always adds Cf-Connecting-IP: that request came from outside
    $forwarded = !empty($_SERVER['HTTP_CF_CONNECTING_IP']) || !empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_FORWARDED']);
    return in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true) && !$forwarded;
  }

  /** From outside only the MCP way is online (the endpoint, OAuth and its login page, the brand files); this machine reaches everything. */
  public static function reachable(string $path): bool
  {
    if (self::isLocal()) {
      return true;
    }
    foreach (['/api/mcp', '/.well-known/', '/oauth/', '/assets/brand/', '/favicon'] as $open) {
      if ($path === rtrim($open, '/') || str_starts_with($path, $open)) {
        return true;
      }
    }
    return false;
  }

  /** The MCP path the client used: /mcp (the connector URL) or the older /api/mcp. */
  public static function mcpPath(): string
  {
    return ($_SERVER['HQ_MCP_PATH'] ?? '') === '/mcp' ? '/mcp' : '/api/mcp';
  }

  private static function bearer(): ?string
  {
    $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) {
      foreach (getallheaders() as $k => $v) {
        if (strtolower($k) === 'authorization') {
          $h = (string) $v;
        }
      }
    }
    return preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m) ? $m[1] : null;
  }

  /**
   * The OAuth client of this request's bearer token, or null. It stays the same when the token is refreshed,
   * so it names one connection (e.g. a Claude.ai connector) even when the client sends no Mcp-Session-Id.
   */
  public static function client(): ?string
  {
    $token = self::bearer();
    if ($token === null) {
      return null;
    }
    $t = self::state()['tokens'][self::hash($token)] ?? null;
    return is_array($t) && ($t['exp'] ?? 0) > time() ? (string) $t['client'] : null;
  }

  private static function session(): bool
  {
    $id = (string) ($_COOKIE[self::COOKIE] ?? '');
    return $id !== '' && isset(self::state()['sessions'][self::hash($id)]);
  }

  /** May this request use the API and the Studio? */
  public static function allowed(): bool
  {
    if (!self::enabled() || self::isLocal()) {
      return true;
    }
    $token = self::bearer();
    if ($token !== null) {
      return isset(self::state()['tokens'][self::hash($token)]);
    }
    return self::session();
  }

  /** Answer a request that is not allowed: 401 for the API (with the MCP discovery header), the login page for the rest. */
  public static function deny(string $path): void
  {
    if (str_starts_with($path, '/api/') || str_starts_with(ltrim($_SERVER['QUERY_STRING'] ?? '', '/'), 'api/')) {
      http_response_code(401);
      header('WWW-Authenticate: Bearer resource_metadata="' . self::base() . '/.well-known/oauth-protected-resource' . self::mcpPath() . '", scope="' . self::SCOPE . '"');
      self::json(['error' => ['message' => 'Unauthorized — sign in through OAuth (MCP clients do it for you) or open the Studio and log in']], 401);
      return;
    }
    header('Location: /oauth/login?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? '/'), true, 302);
  }

  /* ─────────────────────────── endpoints ─────────────────────────── */

  /** The public address (issuer): the remembered https URL, else the host of this request. */
  public static function base(): string
  {
    $url = Echoes::setting('server.url', 'HQ_URL');
    if ($url) {
      return rtrim((string) $url, '/');
    }
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || !empty($_SERVER['HTTP_CF_CONNECTING_IP']);
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1');
  }

  /** Handle /.well-known/* and /oauth/*; false when the path is not an auth route. */
  public static function route(string $path): bool
  {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS' && (str_starts_with($path, '/.well-known/') || str_starts_with($path, '/oauth/'))) {
      self::cors();
      http_response_code(204);
      return true;
    }
    switch (true) {
      case str_starts_with($path, '/.well-known/oauth-protected-resource'):
        self::cors();
        // RFC 9728 path-specific metadata: …/oauth-protected-resource/api/mcp names /api/mcp, everything else /mcp
        $resource = str_ends_with(rtrim($path, '/'), '/api/mcp') ? '/api/mcp' : '/mcp';
        self::json(['resource' => self::base() . $resource, 'authorization_servers' => [self::base()],
          'scopes_supported' => [self::SCOPE], 'bearer_methods_supported' => ['header'], 'resource_name' => 'Headquarters']);
        return true;
      case str_starts_with($path, '/.well-known/oauth-authorization-server'):
      case str_starts_with($path, '/.well-known/openid-configuration'):
        self::cors();
        $b = self::base();
        self::json(['issuer' => $b, 'authorization_endpoint' => "$b/oauth/authorize", 'token_endpoint' => "$b/oauth/token",
          'registration_endpoint' => "$b/oauth/register", 'response_types_supported' => ['code'],
          'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'],
          'token_endpoint_auth_methods_supported' => ['none'], 'scopes_supported' => [self::SCOPE]]);
        return true;
      case $path === '/oauth/register' && $method === 'POST':
        self::cors();
        self::register();
        return true;
      case $path === '/oauth/authorize':
        $method === 'POST' ? self::approve() : self::authorizePage();
        return true;
      case $path === '/oauth/token' && $method === 'POST':
        self::cors();
        self::token();
        return true;
      case $path === '/oauth/login':
        self::login($method);
        return true;
      case $path === '/oauth/logout':
        self::logout();
        return true;
    }
    return false;
  }

  private static function register(): void
  {
    $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $uris = array_values(array_filter((array) ($in['redirect_uris'] ?? []), 'is_string'));
    foreach ($uris as $uri) {
      $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));
      $host = strtolower((string) parse_url($uri, PHP_URL_HOST));
      if (!($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)))) {
        self::json(['error' => 'invalid_redirect_uri', 'error_description' => "$uri: use https (or http://localhost)"], 400);
        return;
      }
    }
    if (!$uris) {
      self::json(['error' => 'invalid_redirect_uri', 'error_description' => 'redirect_uris is required'], 400);
      return;
    }
    $s = self::state();
    $id = 'hq-' . self::random(16);
    $name = substr(trim((string) ($in['client_name'] ?? 'MCP client')), 0, 80) ?: 'MCP client';
    $s['clients'][$id] = ['name' => $name, 'redirect_uris' => $uris, 'created' => time()];
    self::save($s);
    self::json(['client_id' => $id, 'client_id_issued_at' => time(), 'client_name' => $name, 'redirect_uris' => $uris,
      'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']], 201);
  }

  /** Check the authorize parameters; returns [client, error]. */
  private static function request(array $q): array
  {
    $client = self::state()['clients'][(string) ($q['client_id'] ?? '')] ?? null;
    if (!$client) {
      return [null, 'Unknown client — add the connector again.'];
    }
    if (!in_array((string) ($q['redirect_uri'] ?? ''), $client['redirect_uris'], true)) {
      return [null, 'This redirect address was not registered by the client.'];
    }
    if (($q['response_type'] ?? '') !== 'code' || ($q['code_challenge_method'] ?? '') !== 'S256' || empty($q['code_challenge'])) {
      return [null, 'Only the authorization code flow with PKCE (S256) is accepted.'];
    }
    return [$client, null];
  }

  private static function authorizePage(string $error = ''): void
  {
    [$client, $problem] = self::request($_GET);
    if ($problem) {
      self::page('Cannot connect', '<p>' . self::esc($problem) . '</p>', 400);
      return;
    }
    $hidden = '';
    foreach (['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'] as $k) {
      if (isset($_GET[$k])) {
        $hidden .= '<input type="hidden" name="' . $k . '" value="' . self::esc((string) $_GET[$k]) . '">';
      }
    }
    $host = parse_url((string) $_GET['redirect_uri'], PHP_URL_HOST);
    $known = self::session();
    self::page('Allow ' . $client['name'] . '?',
      '<p><b>' . self::esc($client['name']) . '</b> (' . self::esc((string) $host) . ') wants to use Headquarters: read the agent profiles and pick one.</p>'
      . ($error ? '<p class="err">' . self::esc($error) . '</p>' : '')
      . '<form method="post" action="/oauth/authorize">' . $hidden
      . ($known ? '' : '<label>Owner password<input type="password" name="password" autofocus required></label>')
      . '<div class="row"><button type="submit" name="allow" value="1">Allow</button><button type="submit" name="deny" value="1" class="ghost">Deny</button></div></form>');
  }

  private static function approve(): void
  {
    $q = $_POST;
    [$client, $problem] = self::request($q);
    if ($problem) {
      self::page('Cannot connect', '<p>' . self::esc($problem) . '</p>', 400);
      return;
    }
    $back = fn(array $params) => header('Location: ' . $q['redirect_uri'] . (str_contains($q['redirect_uri'], '?') ? '&' : '?') . http_build_query($params), true, 302);
    $state = isset($q['state']) ? ['state' => (string) $q['state']] : [];
    if (!empty($q['deny'])) {
      $back(['error' => 'access_denied'] + $state);
      return;
    }
    if (!self::session() && !self::checkPassword((string) ($q['password'] ?? ''))) {
      sleep(1); // slow down guessing
      $_GET = $q;
      self::authorizePage('Wrong password.');
      return;
    }
    $code = self::random();
    $s = self::state();
    $s['codes'][self::hash($code)] = ['client' => $q['client_id'], 'redirect_uri' => $q['redirect_uri'], 'challenge' => $q['code_challenge'],
      'resource' => $q['resource'] ?? null, 'exp' => time() + self::CODE_TTL];
    self::save($s);
    $back(['code' => $code] + $state);
  }

  private static function token(): void
  {
    $in = $_POST ?: (json_decode((string) file_get_contents('php://input'), true) ?: []);
    $s = self::state();
    $grant = (string) ($in['grant_type'] ?? '');
    if ($grant === 'authorization_code') {
      $key = self::hash((string) ($in['code'] ?? ''));
      $code = $s['codes'][$key] ?? null;
      unset($s['codes'][$key]); // a code is used once
      $verifier = (string) ($in['code_verifier'] ?? '');
      $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
      if (!$code || $code['client'] !== ($in['client_id'] ?? '') || $code['redirect_uri'] !== ($in['redirect_uri'] ?? '') || !hash_equals($code['challenge'], $challenge)) {
        self::save($s);
        self::json(['error' => 'invalid_grant', 'error_description' => 'The code is wrong, used or expired, or PKCE failed'], 400);
        return;
      }
      $client = $code['client'];
    } elseif ($grant === 'refresh_token') {
      $key = self::hash((string) ($in['refresh_token'] ?? ''));
      $old = $s['refresh'][$key] ?? null;
      unset($s['refresh'][$key]); // rotated: the old refresh token stops working
      if (!$old || (isset($in['client_id']) && $old['client'] !== $in['client_id'])) {
        self::save($s);
        self::json(['error' => 'invalid_grant', 'error_description' => 'Unknown or expired refresh token'], 400);
        return;
      }
      $client = $old['client'];
    } else {
      self::json(['error' => 'unsupported_grant_type'], 400);
      return;
    }
    $access = self::random();
    $refresh = self::random();
    $s['tokens'][self::hash($access)] = ['client' => $client, 'exp' => time() + self::ACCESS_TTL];
    $s['refresh'][self::hash($refresh)] = ['client' => $client, 'exp' => time() + self::REFRESH_TTL];
    self::save($s);
    header('Cache-Control: no-store');
    self::json(['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => self::SCOPE]);
  }

  private static function login(string $method): void
  {
    $next = (string) ($_POST['next'] ?? $_GET['next'] ?? '/');
    $next = str_starts_with($next, '/') && !str_starts_with($next, '//') ? $next : '/';
    if ($method === 'POST') {
      if (self::checkPassword((string) ($_POST['password'] ?? ''))) {
        $id = self::random();
        $s = self::state();
        $s['sessions'][self::hash($id)] = ['exp' => time() + self::SESSION_TTL];
        self::save($s);
        $secure = str_starts_with(self::base(), 'https://');
        setcookie(self::COOKIE, $id, ['expires' => time() + self::SESSION_TTL, 'path' => '/', 'httponly' => true, 'secure' => $secure, 'samesite' => 'Lax']);
        header('Location: ' . $next, true, 302);
        return;
      }
      sleep(1);
    }
    self::page('Headquarters', ($method === 'POST' ? '<p class="err">Wrong password.</p>' : '<p>This Headquarters is private. Sign in with the owner password.</p>')
      . '<form method="post" action="/oauth/login"><input type="hidden" name="next" value="' . self::esc($next) . '">'
      . '<label>Owner password<input type="password" name="password" autofocus required></label>'
      . '<div class="row"><button type="submit">Sign in</button></div></form>', $method === 'POST' ? 401 : 200);
  }

  private static function logout(): void
  {
    $id = (string) ($_COOKIE[self::COOKIE] ?? '');
    if ($id !== '') {
      $s = self::state();
      unset($s['sessions'][self::hash($id)]);
      self::save($s);
    }
    setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/']);
    header('Location: /oauth/login', true, 302);
  }

  /* ─────────────────────────── output ─────────────────────────── */

  private static function cors(): void
  {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
  }

  private static function json(array $data, int $code = 200): void
  {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
  }

  private static function esc(string $s): string
  {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
  }

  /** A small self-contained page (no scripts) in the Studio's colours. */
  private static function page(string $title, string $body, int $code = 200): void
  {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
      . '<link rel="icon" href="/assets/brand/headquarters.svg" type="image/svg+xml"><title>' . self::esc($title) . '</title><style>'
      . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#000;color:#e8e8ea;font:15px/1.5 system-ui,sans-serif}'
      . 'main{width:min(380px,90vw);padding:28px;border:1px solid #222;border-radius:14px;background:#0b0b0d}'
      . 'h1{margin:0 0 12px;font-size:1.15rem;letter-spacing:.06em}.mark{color:#c6f25e}'
      . 'label{display:flex;flex-direction:column;gap:6px;margin:14px 0;color:#9a9aa3;font-size:.85rem}'
      . 'input{padding:10px 12px;border-radius:8px;border:1px solid #2a2a2f;background:#111;color:#fff;font:inherit}'
      . '.row{display:flex;gap:8px}button{flex:1;padding:10px;border:0;border-radius:8px;background:#c6f25e;color:#141a06;font-weight:700;cursor:pointer}'
      . 'button.ghost{background:#1a1a1e;color:#e8e8ea}.err{color:#f2777a}'
      . '</style></head><body><main><h1><span class="mark">▶</span> ' . self::esc($title) . '</h1>' . $body . '</main></body></html>';
  }
}
