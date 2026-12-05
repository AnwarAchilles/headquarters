<?php

namespace Headquarters;

/**
 * GitHub
 *
 * The few REST calls Headquarters needs (api.github.com, curl). Without a token public repos still answer
 * (60 requests an hour); the Account's token (.echoes/data.json github.token, or HQ_GITHUB_TOKEN) opens private repos
 * and raises the limit to 5000. `php cast github` takes it from the local git (git credential fill).
 */
class GitHub
{
  public const API = 'https://api.github.com';

  public static function token(): string
  {
    return trim((string) Echoes::setting('github.token', 'HQ_GITHUB_TOKEN', ''));
  }

  /**
   * GET a path ("/repos/a/b/issues") with a query (and a token to try, default the saved one); returns [status, data, error message].
   * status 0 = no answer (network, curl missing).
   */
  public static function get(string $path, array $query = [], ?string $token = null): array
  {
    if (!function_exists('curl_init')) {
      return [0, null, 'PHP curl is off (extension=curl in php.ini).'];
    }
    $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: Headquarters'];
    if (($token ??= self::token()) !== '') {
      $headers[] = "Authorization: Bearer $token";
    }
    $c = curl_init(self::API . $path . ($query ? '?' . http_build_query($query) : ''));
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => $headers]);
    $body = curl_exec($c);
    $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $error = curl_error($c);
    curl_close($c);
    if ($body === false || $status === 0) {
      return [0, null, $error ?: 'GitHub did not answer.'];
    }
    $data = json_decode((string) $body, true);
    if ($status >= 400) {
      $message = is_array($data) ? (string) ($data['message'] ?? '') : '';
      return [$status, $data, match (true) {
        $status === 404 => 'Repo not found (or private: connect the GitHub Account in Setup).',
        $status === 401 => 'GitHub refused the token.',
        $status === 403 && stripos($message, 'rate limit') !== false => 'GitHub request limit reached: connect the GitHub Account in Setup, or wait an hour.',
        default => "GitHub $status" . ($message !== '' ? ": $message" : ''),
      }];
    }
    return [$status, $data, ''];
  }

  /* ---------- the Account: who HQ reads GitHub as ---------- */

  /** The saved Account: {connected, login, name, avatar, url, source (git | manual | env), checkedAt}. Never the token. */
  public static function account(): array
  {
    $u = (array) Echoes::get('github.user', []);
    $token = self::token();
    $source = $token === '' ? '' : (trim((string) Echoes::get('github.token', '')) === '' ? 'env' : (string) ($u['source'] ?? 'manual'));
    return [
      'connected' => $token !== '',
      'login' => $token !== '' ? (string) ($u['login'] ?? '') : '',
      'name' => $token !== '' ? (string) ($u['name'] ?? '') : '',
      'avatar' => $token !== '' ? (string) ($u['avatar'] ?? '') : '',
      'url' => $token !== '' && !empty($u['login']) ? 'https://github.com/' . $u['login'] : '',
      'source' => $source,
      'checkedAt' => $token !== '' ? (string) ($u['checkedAt'] ?? '') : '',
    ];
  }

  /** Ask GitHub who a token (default: the saved one) belongs to: [user, error]. */
  public static function whoami(?string $token = null): array
  {
    $token ??= self::token();
    if ($token === '') {
      return [null, 'No token: run `php cast github` (takes it from git) or paste one.'];
    }
    [, $data, $error] = self::get('/user', [], $token);
    if ($error !== '' || !is_array($data) || empty($data['login'])) {
      return [null, $error ?: 'Could not read the GitHub answer.'];
    }
    return [['login' => (string) $data['login'], 'name' => (string) ($data['name'] ?? ''), 'avatar' => (string) ($data['avatar_url'] ?? '')], ''];
  }

  /** Check a token with GitHub and save it as the Account (source: git | manual). Returns [account, error]. */
  public static function connect(string $token, string $source = 'manual'): array
  {
    $token = trim($token);
    [$user, $error] = self::whoami($token);
    if ($user === null) {
      return [self::account(), $error];
    }
    Echoes::set('github.token', $token);
    Echoes::set('github.user', $user + ['source' => $source, 'checkedAt' => date('c')]);
    return [self::account(), ''];
  }

  /** Check the saved token again (login, name, avatar). Returns [account, error]. */
  public static function check(): array
  {
    [$user, $error] = self::whoami();
    if ($user === null) {
      return [self::account(), $error];
    }
    $old = (array) Echoes::get('github.user', []);
    Echoes::set('github.user', $user + ['source' => (string) ($old['source'] ?? 'manual'), 'checkedAt' => date('c')]);
    return [self::account(), ''];
  }

  public static function forget(): void
  {
    Echoes::forget('github.token');
    Echoes::forget('github.user');
  }

  /**
   * The token the local git already keeps for github.com (`git credential fill`: Git Credential Manager,
   * the OS keychain, …). Returns [token, error]. Nothing is printed; the token stays in this process.
   */
  public static function fromGit(): array
  {
    $p = @proc_open(['git', 'credential', 'fill'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['GIT_TERMINAL_PROMPT' => '0'] + getenv());
    if (!is_resource($p)) {
      return ['', 'git is not found (install Git, then sign in to GitHub once: git push, or gh auth login).'];
    }
    fwrite($pipes[0], "protocol=https\nhost=github.com\n\n");
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    preg_match('/^password=(.+)$/m', $out, $m);
    $token = trim($m[1] ?? '');
    if ($code !== 0 || $token === '') {
      return ['', 'git has no GitHub sign-in yet (sign in once: git push to a GitHub repo, or gh auth login).'];
    }
    return [$token, ''];
  }

  /** The repos the Account can see (its own, where it collaborates, its orgs'), newest push first. Needs the token. */
  public static function accountRepos(): array
  {
    if (self::token() === '') {
      return [[], 'Connect the GitHub Account first (php cast github, or paste a token): its repos are listed here.'];
    }
    $list = [];
    for ($page = 1; $page <= 3; $page++) {
      [, $data, $error] = self::get('/user/repos', ['per_page' => 100, 'page' => $page, 'sort' => 'pushed', 'affiliation' => 'owner,collaborator,organization_member']);
      if ($error !== '' || !is_array($data)) {
        return [$list, $list ? '' : ($error ?: 'Could not read the GitHub answer.')];
      }
      foreach (array_filter($data, 'is_array') as $r) {
        $list[] = [
          'name' => (string) $r['name'],
          'full' => (string) $r['full_name'],
          'owner' => (string) ($r['owner']['login'] ?? ''),
          'private' => (bool) $r['private'],
          'description' => (string) ($r['description'] ?? ''),
          'pushed' => (string) ($r['pushed_at'] ?? ''),
        ];
      }
      if (count($data) < 100) {
        break;
      }
    }
    return [$list, ''];
  }
}
