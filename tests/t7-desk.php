<?php
/**
 *   desk_write / desk_list / desk_read / desk_delete on the agent's own desk; bad paths, kinds and sizes refused;
 *   /desk/<HQ id>/… served with a CSP sandbox; api/desk for the owner.
 *   php tests/t7-desk.php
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

$tmp = sys_get_temp_dir() . '/hq-t7-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = is_dir('storage/desk') ? count(scandir('storage/desk')) : 0;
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
  $res = $j['result'] ?? [];
  return ['text' => implode("\n", array_column($res['content'] ?? [], 'text')), 'data' => $res['structuredContent'] ?? [], 'error' => !empty($res['isError']) || isset($j['error'])];
};
$id = $a['hqId'];

$check(!$tool('desk_list')['error'] && str_contains($tool('desk_list')['text'], 'empty'), 'desk_list (basic): an empty desk');
$w = $tool('desk_write', ['path' => 'demo/index.html', 'content' => '<h1>Hi</h1><script src="app.js"></script>']);
$check(!$w['error'] && is_file("$tmp/desk/$id/demo/index.html"), 'desk_write: storage/desk/<HQ id>/demo/index.html');
$tool('desk_write', ['path' => 'demo/app.js', 'content' => 'document.title = "x";']);
$check(str_contains($tool('desk_read', ['path' => 'demo/app.js'])['text'], 'document.title'), 'desk_read: the file back');
foreach (['../x.html' => 'climb out', '/etc/x.html' => 'absolute', 'demo/.htaccess' => 'hidden file', 'demo/x.php' => 'php', 'demo/x.py' => 'python',
  'CON.html' => 'reserved name', 'a:b.html' => 'stream', 'demo\\..\\..\\x.js' => 'backslash climb'] as $bad => $why) {
  $check($tool('desk_write', ['path' => $bad, 'content' => 'x'])['error'], "refused: $why ($bad)");
}
$check($tool('desk_write', ['path' => 'big.js', 'content' => str_repeat('x', 600000)])['error'], 'refused: a file over 512 KB');
$check(str_contains($tool('desk_list')['text'], 'demo/app.js'), 'desk_list: the files');
$page = t_http('GET', "$url/desk/$id/demo/");
$check($page['code'] === 200 && str_contains($page['headers']['content-security-policy'] ?? '', 'sandbox') && !str_contains($page['headers']['content-security-policy'] ?? '', 'allow-same-origin'),
  '/desk/<HQ id>/demo/: the page, CSP sandbox without same origin');
$check(t_http('GET', "$url/desk/$id/demo")['code'] === 302, 'a folder without the slash: redirected to it');
$raw = function (string $path) use ($url) { $c = curl_init($url . $path); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PATH_AS_IS => true]); $b = curl_exec($c); return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), (string) $b]; };
foreach (["/desk/$id/../../access.json", "/desk/$id/%2e%2e/%2e%2e/access.json", "/desk/$id/..%2f..%2faccess.json"] as $p) {
  [$code, $body] = $raw($p);
  $check($code === 404 && !str_contains($body, '"tools"'), "no climbing out by URL ($p)");
}
$api = json_decode(t_http('GET', "$url/api/desk?id=$id")['body'], true)['data'] ?? [];
$check(($api['count'] ?? 0) === 2, 'api/desk: the owner sees the files');
$d = $tool('desk_delete', ['path' => 'demo']);
$check(!$d['error'] && !is_dir("$tmp/desk/$id/demo"), 'desk_delete a folder: gone');
// desk_*_others: another agent's desk, only with the access (the old grant other_desks = all four)
[$b] = Profile::save(['name' => 'Owen Bravo', 'role' => $role, 'description' => 'Another test agent.']);
$give = fn(array $tools) => Access::save(['role' => $role, 'tools' => array_values($tools), 'platforms' => Access::of($role)['platforms']]);
$give(array_filter(Access::of($role)['tools'], fn($t) => !str_ends_with($t, '_others')));
$check($tool('desk_write', ['desk' => $b['hqId'], 'path' => 'x.html', 'content' => 'x'])['error'] && !is_dir("$tmp/desk/{$b['hqId']}"), 'other_desks: without it, another desk is refused');
$give(array_merge(Access::of($role)['tools'], ['other_desks']));
$w = $tool('desk_write', ['desk' => $b['hqId'], 'path' => 'shared/a.js', 'content' => 'let a = 1;']);
$check(!$w['error'] && is_file("$tmp/desk/{$b['hqId']}/shared/a.js"), 'other_desks: desk_write on another desk');
$check(str_contains($tool('desk_read', ['desk' => $b['hqId'], 'path' => 'shared/a.js'])['text'], 'let a') && str_contains($tool('desk_list', ['desk' => $b['hqId']])['text'], 'Owen Bravo'), 'other_desks: desk_read / desk_list of another desk');
$check(!$tool('desk_delete', ['desk' => $b['hqId'], 'path' => 'shared'])['error'] && !is_dir("$tmp/desk/{$b['hqId']}/shared"), 'other_desks: desk_delete on another desk');
$check($tool('desk_list', ['desk' => 'HQ-NOPE99'])['error'], 'other_desks: an unknown HQ id is refused');
$give(array_merge(array_filter(Access::of($role)['tools'], fn($t) => !str_ends_with($t, '_others')), ['desk_read_others']));
$check($tool('desk_write', ['desk' => $b['hqId'], 'path' => 'y.js', 'content' => '1'])['error'] && $tool('desk_list', ['desk' => $b['hqId']])['error'], 'desk_*_others apart: only desk_read_others, so write and list are refused');
clearstatcache();
$check((is_dir('storage/desk') ? count(scandir('storage/desk')) : 0) === $real, 'the real storage is untouched (HQ_STORAGE)');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
