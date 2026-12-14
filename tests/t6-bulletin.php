<?php
/**
 * T6 — Bulletin, on a stack of its own (Caddy 8181 → php -S 8191, a copy of storage/ through HQ_STORAGE).
 *   read_bulletin (basic) → write_bulletin (needs the access and a reason) → the log (who, why) → the owner writes it (api/bulletin),
 *   the log keeps the text before; the flow names read_bulletin first.
 *   php tests/t6-bulletin.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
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

$tmp = sys_get_temp_dir() . '/hq-t6-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || str_starts_with($f, 'bulletin')) {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = @filemtime('storage/bulletin.json');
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

$r0 = $tool('read_bulletin');
$check(!$r0['error'] && str_contains($r0['text'], 'empty'), 'read_bulletin (basic): empty at first');
$w = $tool('write_bulletin', ['text' => '# News', 'reason' => 'first']);
$check($w['error'] && str_contains($w['text'], 'write_bulletin'), 'write_bulletin without the access: refused');
Access::save(['role' => $role, 'tools' => array_values(array_unique(array_merge(Access::of($role)['tools'], ['write_bulletin']))), 'platforms' => Access::of($role)['platforms']]);
$check($tool('write_bulletin', ['text' => '# News'])['error'], 'no reason: refused');
$w = $tool('write_bulletin', ['text' => "# News\nDeploy freeze on Friday.", 'reason' => 'the freeze']);
$check(!$w['error'], 'with the access and a reason: written');
$r = $tool('read_bulletin', ['log' => true]);
$check(str_contains($r['text'], 'Deploy freeze on Friday.') && str_contains($r['text'], 'Tess Alpha: the freeze'), 'read_bulletin log: the text, who and why');
$api = t_http('POST', "$url/api/bulletin", json_encode(['text' => '# Owner news', 'reason' => 'mine']));
$b = json_decode($api['body'], true)['data'] ?? [];
$check($api['code'] === 200 && $b['by'] === 'OWNER' && ($b['log'][0]['before'] ?? '') === "# News\nDeploy freeze on Friday.", 'the owner writes it (api/bulletin); the log keeps the text before');
$p = $tool('get_profile');
$check(str_contains($p['text'], 'read_bulletin') || str_contains($tool('list_roles')['text'], 'read_bulletin'), 'the flow says read_bulletin first');
clearstatcache();
$check(@filemtime('storage/bulletin.json') === $real, 'the real storage is untouched (HQ_STORAGE)');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
