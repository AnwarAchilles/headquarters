<?php
/**
 *   desk_snapshot: a page of a box drawn by the browser of this machine (core/Snapshot.php), answered as a picture
 *   (MCP image content) and a text (title, console, refused loads, the text after its scripts). The page reaches only
 *   its own box and https: never HQ's API, another agent's box or a file of this machine. A box the agent may not
 *   read is refused. One php -S behind Caddy, as the live HQ: the snapshot has its own server, so no deadlock.
 *   php tests/t19-snapshot.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Profile;
use Headquarters\Role;
use Headquarters\Snapshot;

const PORT = 8381;
const BASE = 8391;
$url = 'http://127.0.0.1:' . PORT;
$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};
if (Snapshot::browser() === '') {
  echo " no Edge / Chrome on this machine: skipped\n";
  exit(0);
}

$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/hq-t19-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk' || $f === 'records' || $f === 'console') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
putenv('HQ_PORT=' . PORT);
$env = array_merge(getenv(), ['HQ_STORAGE' => $tmp, 'HQ_PORT' => (string) PORT, 'HQ_URL' => $url]);

$role = array_values(array_filter(Role::all(true), fn($r) => !Access::of($r['id'])['platforms'] && empty($r['single'])))[0]['id'] ?? '';
[$a] = Profile::save(['name' => 'Tess Alpha', 'role' => $role, 'description' => 'A test agent.']);
[$b] = Profile::save(['name' => 'Milo Bravo', 'role' => $role, 'description' => 'Another test agent.']);
$stack = t_stack(PORT, [BASE], $env);
register_shutdown_function(function () use (&$stack) { t_stop($stack); });
echo " stack: Caddy " . PORT . ' → one php -S ' . BASE . " · storage copy $tmp · " . basename(Snapshot::browser()) . "\n\n";

$rpc = function (string $session, string $method, array $params = []) use ($url) {
  static $n = 0;
  $r = t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => $method, 'params' => $params]), $session !== '' ? ["Mcp-Session-Id: $session"] : [], 90);
  $body = $r['body'];
  if (preg_match('~^data:\s*(.+)$~m', $body, $m)) {
    $body = $m[1];
  }
  return [json_decode($body, true), $r];
};
$enter = function (array $p, string $client) use ($rpc) {
  [, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => $client, 'version' => '1']]);
  $s = $r['headers']['mcp-session-id'] ?? '';
  $rpc($s, 'tools/call', ['name' => 'register', 'arguments' => ['hq_id' => $p['hqId']]]);
  return function (string $name, array $args = []) use ($rpc, $s) {
    [$j, $r] = $rpc($s, 'tools/call', ['name' => $name, 'arguments' => $args]);
    $res = $j['result'] ?? [];
    $img = array_values(array_filter($res['content'] ?? [], fn($c) => ($c['type'] ?? '') === 'image'));
    return ['text' => implode("\n", array_column($res['content'] ?? [], 'text')), 'image' => $img[0] ?? null, 'raw' => $res,
      'error' => !empty($res['isError']) || isset($j['error']), 'ms' => $r['ms']];
  };
};
$ta = $enter($a, 'hq-test-a');
$tb = $enter($b, 'hq-test-b');
$pngSize = fn(string $b64) => ($p = base64_decode($b64)) && str_starts_with($p, "\x89PNG") ? unpack('Nw/Nh', substr($p, 16, 8)) : null;

echo " Its own box\n";
$check($ta('desk_snapshot')['error'], 'no box held: refused');
$ta('desk_box', ['box' => 'site']);
$ta('desk_write', ['path' => 'style.css', 'content' => 'h1{color:#c6f25e;background:#111}']);
$ta('desk_write', ['path' => 'index.html', 'content' => '<!doctype html><html><head><title>Snap Site</title><link rel="stylesheet" href="style.css"><link rel="stylesheet" href="missing.css"></head><body>'
  . '<h1 id="h">Static</h1><p>Second line.</p><div id="out">waiting</div><script>'
  . 'document.getElementById("h").textContent="Drawn by JS"; console.log("ready"); console.warn("careful");'
  . 'fetch("' . $url . '/api/profiles").then(function(){document.getElementById("out").textContent="API REACHED"}).catch(function(){document.getElementById("out").textContent="api blocked"});'
  . 'var f=document.createElement("iframe");f.src="' . $url . '/desk/' . $b['hqId'] . '/secret/";document.body.appendChild(f);'
  . 'var g=document.createElement("iframe");g.src="file:///C:/Windows/win.ini";document.body.appendChild(g);'
  . 'nope();</script></body></html>']);
$s = $ta('desk_snapshot');
$size = $s['image'] ? $pngSize($s['image']['data']) : null;
$check(!$s['error'] && ($s['image']['mimeType'] ?? '') === 'image/png' && $size && $size['w'] === 1280 && $size['h'] === 800, 'both: a PNG picture (1280×800) as MCP image content (' . $s['ms'] . ' ms, one php -S: no deadlock)');
$check(!isset($s['raw']['structuredContent']), 'no structuredContent beside it (a client showing only that would lose the picture)');
$check(str_contains($s['text'], 'Title: Snap Site') && str_contains($s['text'], 'Drawn by JS') && str_contains($s['text'], 'Second line.'), 'the text: the title and the text after its scripts ran');
$check(str_contains($s['text'], '[log] ready') && str_contains($s['text'], '[warning] careful') && preg_match('~\[error\] .*nope~', $s['text']), 'the console: log, warning, and the uncaught error');
$check(str_contains($s['text'], 'missing.css'), 'a failed load is named');
echo "\n Nothing but its box and https\n";
$check(str_contains($s['text'], 'api blocked') && !str_contains($s['text'], 'API REACHED') && str_contains($s['text'], '(connect-src): ' . $url), "HQ's API refused (connect-src)");
$check(str_contains($s['text'], '(frame-src): ' . $url) && !str_contains($s['text'], 'TOP SECRET'), "another agent's box in an iframe: refused");
$check(!str_contains($s['text'], '[fonts]') && !str_contains($s['text'], 'for 16-bit app support'), 'a file of this machine (file://): not shown');

echo "\n The two ways\n";
$t = $ta('desk_snapshot', ['as' => 'text']);
$check(!$t['error'] && $t['image'] === null && str_contains($t['text'], 'Drawn by JS'), 'as text: no picture, the text');
$i = $ta('desk_snapshot', ['as' => 'image', 'width' => 390, 'height' => 844]);
$size = $i['image'] ? $pngSize($i['image']['data']) : null;
$check(!$i['error'] && $size && $size['w'] === 390 && $size['h'] === 844 && !str_contains($i['text'], 'Console'), 'as image, 390×844 (a phone): the picture only');
$w = $ta('desk_snapshot', ['as' => 'image', 'width' => 99999, 'height' => 1]);
$size = $w['image'] ? $pngSize($w['image']['data']) : null;
$check($size && $size['w'] === 1920 && $size['h'] === 240, 'sizes kept in 320–1920 × 240–2400');

echo "\n Who may\n";
$tb('desk_box', ['box' => 'secret']);
$tb('desk_write', ['path' => 'index.html', 'content' => '<h1>TOP SECRET</h1>']);
$check($ta('desk_snapshot', ['box' => $b['hqId'] . '/secret'])['error'], "another agent's private box: refused");
$tb('desk_box', ['box' => 'secret', 'public' => true]);
$p = $ta('desk_snapshot', ['box' => $b['hqId'] . '/secret', 'as' => 'text']);
$check(!$p['error'] && str_contains($p['text'], 'TOP SECRET'), 'once public: drawn');
$check($ta('desk_snapshot', ['path' => 'style.css'])['error'] && $ta('desk_snapshot', ['path' => 'nope.html'])['error'] && $ta('desk_snapshot', ['path' => '../../x.html'])['error'], 'not a page, missing, or climbing out: refused');
$check(!glob(str_replace('\\', '/', sys_get_temp_dir()) . '/hq-snapshot-*'), 'no browser profile left behind');

exit(t_done($fail));
