<?php
/**
 * T3–T6 — the Main-Frame proof of concept on a stack of its own (Caddy 8181 → php -S 8191, a copy of storage/ in a temp
 * folder through HQ_STORAGE, HQ_PORT=8181): HQ's own server and storage are never touched. Two test agents talk over MCP.
 *   T3 spawn / kill: open → a spare php -S; join → one more each, in Caddy; leave / close → killed and out of Caddy
 *   T4 wait: returns as soon as the other says something; empty after its seconds; the dashboard answers while agents wait
 *   T5 idle: an agent quiet longer than MainFrame::IDLE (40 s) is taken out by the sweep, its process killed
 *   T6 orphans: the server dies with agents in the room; cleanup (php cast start) kills what is left and closes the room
 *   php tests/t3-main-frame.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Caddy;
use Headquarters\MainFrame;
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

// a copy of storage/ for the test
$tmp = sys_get_temp_dir() . '/hq-t3-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$realBefore = glob('storage/main-frame/MF-*') ?: []; // the real Main-Frames: the test adds none
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
putenv('HQ_PORT=' . PORT);
$env = array_merge(getenv(), ['HQ_STORAGE' => $tmp, 'HQ_PORT' => (string) PORT, 'HQ_URL' => $url]);

// two test agents, made by the owner (available: register {hq_id} takes them)
// a role that needs no platform (no capability lines to write)
$role = array_values(array_filter(Role::all(true), fn($r) => !Headquarters\Access::of($r['id'])['platforms'] && empty($r['single'])))[0]['id'] ?? '';
[$a, $ea] = Profile::save(['name' => 'Tess Alpha', 'role' => $role, 'description' => 'A test agent.']);
[$b, $eb] = Profile::save(['name' => 'Beta Pebble', 'role' => $role, 'description' => 'A test agent.']);
if (!$a || !$b) {
  fwrite(STDERR, 'test profiles refused: ' . implode(' ', array_merge($ea, $eb)) . "
");
  exit(1);
}

$stack = t_stack(PORT, [BASE], $env);
register_shutdown_function(function () use (&$stack) { t_stop($stack); MainFrame::cleanup(); }); // a failure never leaves the stack running
echo " stack: Caddy " . PORT . ' → php -S ' . BASE . " · storage copy $tmp\n\n";

// MCP as an agent: [text, structured]
$rpc = function (string $session, string $method, array $params = [], int $timeout = 70) use ($url) {
  static $n = 0;
  $r = t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => $method, 'params' => $params]),
    $session !== '' ? ["Mcp-Session-Id: $session"] : [], $timeout);
  $body = $r['body'];
  if (str_starts_with(ltrim($body), 'event:') || str_starts_with(ltrim($body), 'data:')) {
    preg_match('~^data:\s*(.+)$~m', $body, $m);
    $body = $m[1] ?? '';
  }
  return [json_decode($body, true), $r];
};
$agent = function (string $name, array $p) use ($rpc) {
  [, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => "hq-test-$name", 'version' => '1']]);
  $session = $r['headers']['mcp-session-id'] ?? '';
  $rpc($session, 'tools/call', ['name' => 'register', 'arguments' => ['hq_id' => $p['hqId']]]);
  return $session;
};
$tool = function (string $session, string $name, array $args = [], int $timeout = 70) use ($rpc) {
  [$j, $r] = $rpc($session, 'tools/call', ['name' => $name, 'arguments' => $args], $timeout);
  $res = $j['result'] ?? [];
  return ['text' => $res ? implode("
", array_column($res['content'] ?? [], 'text')) : (string) ($j['error']['message'] ?? ''), 'data' => $res['structuredContent'] ?? [], 'error' => !empty($res['isError']) || isset($j['error']), 'ms' => $r['ms']];
};
$ups = fn() => Caddy::upstreams() ?? [];

$sa = $agent('a', $a);
$sb = $agent('b', $b);
$check($sa !== '' && $sb !== '', 'two test agents registered over MCP through Caddy');

// T3 — spawn
echo "\n T3 spawn / kill\n";
$closed = $tool($sa, 'join_main_frame');
$check($closed['error'] && str_contains($closed['text'], 'closed'), 'join while closed is refused');
$open = t_http('POST', "$url/api/main-frame/open", '{}');
$check($open['code'] === 200, "the owner opens it ({$open['ms']} ms)");
$check(count($ups()) === 2, 'open: Caddy forwards to the base + a spare: ' . implode(', ', $ups()));
$hint = $tool($sb, 'get_profile');
$check(str_contains($hint['text'], 'Main-Frame MF-') && str_contains($hint['text'], 'is open'), 'an agent not in it hears it is open (any tool answer)');
$ja = $tool($sa, 'join_main_frame');
$jb = $tool($sb, 'join_main_frame');
$check(!$ja['error'] && !$jb['error'], "both join ({$ja['ms']} ms, {$jb['ms']} ms)");
$check(count($ups()) === 4, 'joined: one php -S each: ' . implode(', ', $ups()));
$s = MainFrame::state();
$own = array_filter($s['processes'], fn($p) => ($p['for'] ?? '') === $a['hqId']);
$port = (int) array_key_first($own);
$check($port && MainFrame::pidOn($port) === (int) $own[$port]['pid'], "Alpha's php -S on $port has the pid HQ wrote down");

// T4 — wait
echo "\n T4 wait\n";
$since = (int) MainFrame::state()['size']; // after both joins
$t = microtime(true);
$empty = $tool($sa, 'wait_main_frame', ['since' => $since, 'seconds' => 2]);
$check(str_contains($empty['text'], 'Nothing new') && $empty['ms'] >= 1900 && $empty['ms'] < 4000, "nothing said: wait returns empty after 2 s ({$empty['ms']} ms)");

// Alpha waits (25 s) in the background; Beta speaks after ~1.5 s
$mh = curl_multi_init();
$c = curl_init("$url/mcp");
curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
  CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json, text/event-stream', "Mcp-Session-Id: $sa"],
  CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 900, 'method' => 'tools/call', 'params' => ['name' => 'wait_main_frame', 'arguments' => ['since' => $since]]])]);
curl_multi_add_handle($mh, $c);
$start = microtime(true);
do {
  curl_multi_exec($mh, $running);
  curl_multi_select($mh, 0.1);
} while (microtime(true) - $start < 1.5);
$status = t_http('GET', "$url/api/status");
$check($status['code'] === 200 && $status['ms'] < 1500, "the dashboard answers while Alpha waits ({$status['ms']} ms)");
$said = $tool($sb, 'say_main_frame', ['text' => 'Hello Alpha, this is Beta.']);
$saidAt = microtime(true);
do {
  curl_multi_exec($mh, $running);
  curl_multi_select($mh, 0.05);
} while ($running);
$got = (string) curl_multi_getcontent($c);
$lag = (int) round((microtime(true) - $saidAt) * 1000);
curl_multi_remove_handle($mh, $c);
curl_multi_close($mh);
$check(!$said['error'], 'Beta says something');
$check(str_contains($got, 'Hello Alpha') && $lag < 1500, "Alpha's wait returns with it {$lag} ms after Beta spoke");

// both wait at once: still a free process for the dashboard
$mh = curl_multi_init();
foreach ([$sa, $sb] as $i => $sess) {
  $h[$i] = curl_init("$url/mcp");
  curl_setopt_array($h[$i], [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json, text/event-stream', "Mcp-Session-Id: $sess"],
    CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 910 + $i, 'method' => 'tools/call', 'params' => ['name' => 'wait_main_frame', 'arguments' => ['since' => MainFrame::state()['size'], 'seconds' => 4]]])]);
  curl_multi_add_handle($mh, $h[$i]);
}
$start = microtime(true);
do {
  curl_multi_exec($mh, $running);
  curl_multi_select($mh, 0.1);
} while (microtime(true) - $start < 1);
$status = t_http('GET', "$url/api/status");
$check($status['code'] === 200 && $status['ms'] < 1500, "both agents wait, the dashboard still answers ({$status['ms']} ms)");
do {
  curl_multi_exec($mh, $running);
  curl_multi_select($mh, 0.1);
} while ($running);
curl_multi_close($mh);

// T5 — idle
echo "\n T5 idle\n";
touch("$tmp/main-frame/{$s['id']}/{$a['hqId']}", time() - MainFrame::IDLE - 60);
$view = t_http('GET', "$url/api/main-frame");
usleep(2000000); // Caddy may have handed the sweep to Alpha's own process: it ends a moment after its answer
$s = MainFrame::state();
$check(!isset($s['members'][$a['hqId']]), 'Alpha, quiet past the limit, is taken out by the sweep (the dashboard asked)');
$check(!MainFrame::listening($port) && !in_array($port, $ups(), true), "its php -S on $port is killed and out of Caddy");
$back = $tool($sa, 'wait_main_frame', ['since' => 0, 'seconds' => 1]);
$check($back['error'] && str_contains($back['text'], 'join_main_frame again'), 'its next wait tells it to join again');
$left = $tool($sb, 'leave_main_frame');
usleep(2000000);
$check(!$left['error'] && count($ups()) === 2, 'Beta leaves: its process goes too (left: base + spare)');

// T3 — close
$close = t_http('POST', "$url/api/main-frame/close", '{}');
usleep(2000000); // a process that served the close itself ends a moment later
$check($close['code'] === 200 && $ups() === [BASE], 'the owner closes it: Caddy is back to the base php -S only');
$check(!array_filter(range(BASE + 1, BASE + 6), fn($p) => MainFrame::listening($p)), 'no Main-Frame process listens any more');

$closedId = MainFrame::state(json_decode($close['body'], true)['data']['id'] ?? '')['id'] ?? '';
$del = t_http('DELETE', "$url/api/main-frame?id=$closedId");
$check($del['code'] === 200 && !is_file(MainFrame::file($closedId)), "the owner deletes the closed one from the archive ($closedId)");

// T6 — orphans
echo "\n T6 orphans\n";
t_http('POST', "$url/api/main-frame/open", '{}');
$busy = t_http('DELETE', "$url/api/main-frame?id=" . MainFrame::current());
$check($busy['code'] === 422, 'an open one cannot be deleted');
$tool($sa, 'join_main_frame');
$s = MainFrame::state();
$ports = array_keys($s['processes']);
t_stop($stack); // the server windows closed with agents in the room
usleep(500000);
$check((bool) array_filter($ports, fn($p) => MainFrame::listening($p)), 'the server died: the Main-Frame processes keep running (' . implode(', ', $ports) . ')');
$killed = MainFrame::cleanup();
$check(!array_filter($ports, fn($p) => MainFrame::listening($p)), "cleanup (php cast start) kills them ($killed)");
$check(MainFrame::current() === '' && !MainFrame::state($s['id'])['open'], 'and closes the room it left open');

// done: the real storage was never touched
$check((glob('storage/main-frame/MF-*') ?: []) === $realBefore, 'storage/ of HQ untouched (its Main-Frame logs are the same)');
$rm = function ($d) use (&$rm) {
  foreach (array_diff(scandir($d), ['.', '..']) as $f) {
    is_dir("$d/$f") ? $rm("$d/$f") : @unlink("$d/$f");
  }
  @rmdir($d);
};
$rm($tmp);
exit(t_done($fail));
