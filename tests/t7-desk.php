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

// a box first: no box held → the tools say so
$check($tool('desk_list')['error'] && str_contains($tool('desk_list')['text'], 'desk_box'), 'no box held: desk_list asks for desk_box');
$check(str_contains($tool('desk_box')['text'], 'None yet'), 'desk_box alone: no boxes yet');
$o = $tool('desk_box', ['box' => 'demo', 'title' => 'Demo page']);
$check(!$o['error'] && str_contains($o['text'], 'Holding box demo') && (Profile::get($id)['deskBox'] ?? '') === 'demo', 'desk_box {box}: made and held (Profile.deskBox)');
$entries = fn() => json_decode((string) @file_get_contents("$tmp/desk/entries.json"), true) ?: [];
$check(isset($entries()["$id/demo"]) && $entries()["$id/demo"]['title'] === 'Demo page' && $entries()["$id/demo"]['public'] === false, 'storage/desk/entries.json: the box, private');
$w = $tool('desk_write', ['path' => 'index.html', 'content' => '<h1>Hi</h1><script src="app.js"></script>']);
$check(!$w['error'] && is_file("$tmp/desk/$id/demo/index.html"), 'desk_write in the held box: storage/desk/<HQ id>/demo/index.html');
$tool('desk_write', ['path' => 'app.js', 'content' => 'document.title = "x";']);
$check(str_contains($tool('desk_read', ['path' => 'app.js'])['text'], 'document.title'), 'desk_read: the file back, path inside the box');
$check(($entries()["$id/demo"]['files'] ?? 0) === 2, 'the entry counts its files');
foreach (['../x.html' => 'climb out', '/etc/x.html' => 'absolute', '.htaccess' => 'hidden file', 'x.php' => 'php', 'x.py' => 'python',
  'CON.html' => 'reserved name', 'a:b.html' => 'stream', '..\\..\\x.js' => 'backslash climb'] as $bad => $why) {
  $check($tool('desk_write', ['path' => $bad, 'content' => 'x'])['error'], "refused: $why ($bad)");
}
$check($tool('desk_box', ['box' => '../up'])['error'] && $tool('desk_box', ['box' => 'a/b'])['error'], 'refused: a bad box name');
$check(!($tool('desk_write', ['path' => 'big.js', 'content' => str_repeat('x', 600000)])['error'] ?? false), 'a file over 512 KB is taken (no limit per file)');
[$okBig] = \Headquarters\Desk::write($id, 'roomy/a.bin.js', str_repeat('y', 60 * 1048576));
[$noBig, $whyBig] = \Headquarters\Desk::write($id, 'roomy/b.js', str_repeat('y', 45 * 1048576));
[$okOther] = \Headquarters\Desk::write($id, 'other/b.js', str_repeat('y', 45 * 1048576));
$check($okBig && !$noBig && str_contains($whyBig, '100 MB') && $okOther, 'a box holds 100 MB; another box has its own 100 MB');
$src = tempnam(sys_get_temp_dir(), 'hqup'); file_put_contents($src, 'console.log(1)');
[$from] = \Headquarters\Desk::writeFrom($id, 'roomy/up.js', $src); @unlink($src);
$check($from && \Headquarters\Desk::read($id, 'roomy/up.js')[0] === 'console.log(1)', 'an upload is copied from its file on disk');
\Headquarters\Desk::delete($id, 'roomy'); \Headquarters\Desk::delete($id, 'other');
$check(str_contains($tool('desk_list')['text'], 'app.js') && !str_contains($tool('desk_list')['text'], 'demo/app.js'), 'desk_list: the box only, names inside it');
$page = t_http('GET', "$url/desk/$id/demo/");
$check($page['code'] === 200 && str_contains($page['headers']['content-security-policy'] ?? '', 'sandbox') && !str_contains($page['headers']['content-security-policy'] ?? '', 'allow-same-origin'),
  '/desk/<HQ id>/demo/: the page, CSP sandbox without same origin');
$check(t_http('GET', "$url/desk/$id/demo")['code'] === 302, 'a folder without the slash: redirected to it');
$raw = function (string $path) use ($url) { $c = curl_init($url . $path); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PATH_AS_IS => true]); $b = curl_exec($c); return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), (string) $b]; };
foreach (["/desk/$id/../../access.json", "/desk/$id/%2e%2e/%2e%2e/access.json", "/desk/$id/..%2f..%2faccess.json"] as $p) {
  [$code, $body] = $raw($p);
  $check($code === 404 && !str_contains($body, '"tools"') && !str_contains($body, '"owner"'), "no climbing out by URL ($p)");
}
[, $body] = $raw('/desk/entries.json');
$check(!str_contains($body, '"createdAt"'), 'the manifest is never served (/desk/entries.json)');
$api = json_decode(t_http('GET', "$url/api/desk?id=$id")['body'], true)['data'] ?? [];
$check(($api['count'] ?? 0) === 2 && ($api['boxes'][0]['box'] ?? '') === 'demo', 'api/desk: the owner sees the boxes and files');

// a second agent: reads a box only when it is shared (with / public)
[$b] = Profile::save(['name' => 'Owen Bravo', 'role' => $role, 'description' => 'Another test agent.']);
[, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'hq-test-b', 'version' => '1']]);
$sb = $r['headers']['mcp-session-id'] ?? '';
$rpc($sb, 'tools/call', ['name' => 'register', 'arguments' => ['hq_id' => $b['hqId']]]);
$toolB = function (string $name, array $args = []) use ($rpc, $sb) {
  [$j] = $rpc($sb, 'tools/call', ['name' => $name, 'arguments' => $args]);
  $res = $j['result'] ?? [];
  return ['text' => implode("\n", array_column($res['content'] ?? [], 'text')), 'error' => !empty($res['isError']) || isset($j['error'])];
};
$give = fn(array $tools) => Access::save(['role' => $role, 'tools' => array_values($tools), 'platforms' => Access::of($role)['platforms']]);
$give(array_filter(Access::of($role)['tools'], fn($t) => !str_ends_with($t, '_others')));
$check($toolB('desk_box', ['box' => "$id/demo"])['error'], 'private box: another agent is refused');
$check($tool('desk_box', ['box' => 'demo', 'with' => [$b['hqId']]])['text'] !== '' && $entries()["$id/demo"]['with'] === [$b['hqId']], 'with: the owner shares it with one HQ id');
$check(!$toolB('desk_box', ['box' => "$id/demo"])['error'] && str_contains($toolB('desk_read', ['path' => 'app.js'])['text'], 'document.title'), 'with: that agent holds and reads it');
$check(str_contains($toolB('desk_box')['text'], "$id/demo"), 'with: listed under "Shared with you"');
$check($toolB('desk_write', ['path' => 'hack.js', 'content' => 'x'])['error'] && !is_file("$tmp/desk/$id/demo/hack.js"), 'with: read only, a write is refused');
$check($toolB('desk_box', ['box' => "$id/demo", 'public' => true])['error'], 'only the owner sets public / with');
$tool('desk_box', ['box' => 'demo', 'with' => [], 'public' => true]);
$pub = json_decode(t_http('GET', "$url/api/desk/public")['body'], true)['data'] ?? [];
$check(($pub[0]['box'] ?? '') === 'demo' && ($pub[0]['ownerName'] ?? '') === 'Tess Alpha', 'public: on the Board (api/desk/public)');
$check(!$toolB('desk_read', ['box' => "$id/demo", 'path' => 'index.html'])['error'] && str_contains($toolB('desk_box', ['list' => 'public'])['text'], "$id/demo"), 'public: every agent reads it, desk_box list public');
// desk_*_others: any box, written by another agent only with the access
$give(array_merge(Access::of($role)['tools'], ['other_desks']));
$check(!$toolB('desk_write', ['box' => "$id/demo", 'path' => 'note.md', 'content' => 'hi'])['error'] && is_file("$tmp/desk/$id/demo/note.md"), 'desk_write_others: writes in another agent\'s box');
$give(array_merge(array_filter(Access::of($role)['tools'], fn($t) => !str_ends_with($t, '_others')), ['desk_read_others']));
$check($toolB('desk_delete', ['box' => "$id/demo", 'path' => 'note.md'])['error'], 'desk_*_others apart: only read, so a delete is refused');
$check($toolB('desk_box', ['box' => 'HQ-NOPE99/demo'])['error'], 'an unknown HQ id is refused');
// deleting the last file keeps the box; desk_delete without path drops it
$tool('desk_delete', ['path' => 'note.md']);
$tool('desk_delete', ['path' => 'app.js']);
$tool('desk_delete', ['path' => 'index.html']);
$check(is_dir("$tmp/desk/$id/demo") && isset($entries()["$id/demo"]), 'the last file deleted: the box and its entry stay');
$d = $tool('desk_delete');
clearstatcache();
$check(!$d['error'] && !is_dir("$tmp/desk/$id/demo") && !isset($entries()["$id/demo"]) && (Profile::get($id)['deskBox'] ?? 'x') === '', 'desk_delete without path: the box, its entry and the hold go');
// migration: an old desk (files in the root, folders without entries) becomes boxes once
@unlink("$tmp/desk/entries.json");
@mkdir("$tmp/desk/$id/old-app", 0777, true);
file_put_contents("$tmp/desk/$id/old-app/index.html", '<p>old</p>');
file_put_contents("$tmp/desk/$id/loose.md", 'loose');
$list = $tool('desk_box')['text'];
$check(str_contains($list, 'old-app') && str_contains($list, 'misc') && is_file("$tmp/desk/$id/misc/loose.md"), 'migration: folders become boxes, a root file moves to the box misc');
clearstatcache();
$check((is_dir('storage/desk') ? count(scandir('storage/desk')) : 0) === $real, 'the real storage is untouched (HQ_STORAGE)');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
