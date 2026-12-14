<?php
/**
 * T5 — Passport, on a stack of its own (Caddy 8181 → php -S 8191, a copy of storage/ through HQ_STORAGE).
 *   issue_passport over MCP → POST /api/passport/verify (public, the code in the header) → valid + the agent;
 *   a typo, an unknown code, a revoked one (a new one revokes the old), off, blocked; the card shows it; rate limit.
 *   php tests/t5-passport.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Passport;
use Headquarters\Profile;
use Headquarters\Role;

const PORT = 8181;
const BASE = 8191;
$url = 'http://127.0.0.1:' . PORT;
$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t5-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || str_starts_with($f, 'passport')) {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = @filemtime('storage/passports.json');
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
putenv('HQ_PORT=' . PORT);
$env = array_merge(getenv(), ['HQ_STORAGE' => $tmp, 'HQ_PORT' => (string) PORT, 'HQ_URL' => $url]);

$role = array_values(array_filter(Role::all(true), fn($r) => !Access::of($r['id'])['platforms'] && empty($r['single'])))[0]['id'] ?? '';
[$a] = Profile::save(['name' => 'Tess Alpha', 'role' => $role, 'description' => 'A test agent.']);

$stack = t_stack(PORT, [BASE], $env);
register_shutdown_function(function () use (&$stack) { t_stop($stack); });
echo " stack: Caddy " . PORT . ' → php -S ' . BASE . " · storage copy $tmp\n\n";

$rpc = function (string $session, string $method, array $params = []) use ($url) {
  static $n = 0;
  $r = t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => $method, 'params' => $params]), $session !== '' ? ["Mcp-Session-Id: $session"] : []);
  $body = $r['body'];
  if (preg_match('~^data:\s*(.+)$~m', $body, $m)) {
    $body = $m[1];
  }
  return [json_decode($body, true), $r];
};
[, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'hq-test-a', 'version' => '1']]);
$sa = $r['headers']['mcp-session-id'] ?? '';
$rpc($sa, 'tools/call', ['name' => 'register', 'arguments' => ['hq_id' => $a['hqId']]]);
$tool = function (string $name, array $args = []) use ($rpc, $sa) {
  [$j] = $rpc($sa, 'tools/call', ['name' => $name, 'arguments' => $args]);
  $res = $j['result'] ?? [];
  return ['text' => implode("\n", array_column($res['content'] ?? [], 'text')), 'data' => $res['structuredContent'] ?? [], 'error' => !empty($res['isError']) || isset($j['error'])];
};
$verify = function (string $code, string $ip = '10.0.0.1') use ($url) {
  $r = t_http('POST', "$url/api/passport/verify", '', ['X-Headquarters-Passport: ' . $code, 'X-Forwarded-For: ' . $ip]);
  return [$r['code'], json_decode($r['body'], true) ?: []];
};

$i = $tool('issue_passport');
$code = (string) ($i['data']['passport'] ?? '');
$check(!$i['error'] && preg_match('~^PP-[0-9A-Z]{16}$~', $code) === 1 && str_contains($i['text'], 'X-Headquarters-Info'), "issue_passport → $code and the two headers");
[$s, $v] = $verify($code);
$check($s === 200 && ($v['valid'] ?? false) && ($v['agent']['hqId'] ?? '') === $a['hqId'] && ($v['agent']['name'] ?? '') === 'Tess Alpha', 'verify (public, no login): valid + the agent');
[, $v] = $verify(strtolower(substr($code, 0, 6)) . ' ' . substr($code, 6));
$check(($v['valid'] ?? false), 'lower case and a space are fine');
$typo = substr($code, 0, -1) . ($code[-1] === '0' ? '1' : '0');
[, $v] = $verify($typo);
$check(!($v['valid'] ?? true) && $v['reason'] === 'typo', 'one wrong character: reason typo (the checksum)');
$check(str_contains($tool('get_profile')['text'], "## Your passport\n$code"), 'its own get_profile shows the code again');
$card = Profile::card(Profile::get($a['id']))['passport'];
$check($card['checks'] === 2 && $card['active'] && !isset($card['code'], $card['hash']), 'the card: checked 2×, active, never the code or its hash');

$code2 = (string) ($tool('issue_passport')['data']['passport'] ?? '');
[, $v] = $verify($code);
$check(!$v['valid'] && $v['reason'] === 'revoked', 'a new passport revokes the old one');
[, $v] = $verify($code2);
$check($v['valid'], 'the new one is valid');
Passport::revoke(substr($code2, 0, 9));
[, $v] = $verify($code2);
$check(!$v['valid'] && $v['reason'] === 'revoked', 'the owner revokes it (api/passport DELETE)');

$code3 = (string) ($tool('issue_passport')['data']['passport'] ?? '');
Profile::save(['id' => $a['id'], 'active' => false]);
[, $v] = $verify($code3);
$check(!$v['valid'] && $v['reason'] === 'blocked', 'a blocked agent: not valid');
Profile::save(['id' => $a['id'], 'active' => true]);
Passport::setSettings(['enabled' => false]);
[, $v] = $verify($code3);
$check(!$v['valid'] && $v['reason'] === 'off', 'Setup → Passport off: not valid');
$check($tool('issue_passport')['error'], 'off: issue_passport refused');
Passport::setSettings(['enabled' => true]);

for ($n = 0, $last = 0; $n < 21; $n++) {
  [$last] = $verify('PP-' . str_repeat('0', 16), '10.9.9.9');
}
$check($last === 429, 'rate limit: 20 failed checks from one IP → 429');
[$s] = $verify($code3, '10.0.0.2');
$check($s === 200, 'another IP is not held back');
$r = t_http('GET', "$url/api/passport/verify");
$check($r['code'] === 405, 'GET verify: 405 (POST only)');

clearstatcache();
$check(@filemtime('storage/passports.json') === $real, 'the real storage is untouched (HQ_STORAGE)');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
