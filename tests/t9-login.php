<?php
/**
 *   Plugins and login: a role's plugins live on the Role (an old Access "platforms" list is read until the role is
 *   saved; Access::save no longer takes them); register makes the profile and answers its HQ id, login {hq_id} enters
 *   and gives the card; register {hq_id} still logs in; write_platform answers as write_plugin. 1.1.0: commitment (once
 *   description) and the plugins an agent picks; its capability recaps them; an old profile is migrated once.
 *   php tests/t9-login.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Headquarters;
use Headquarters\Platform;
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

$tmp = sys_get_temp_dir() . '/hq-t9-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
putenv('HQ_PORT=' . PORT);
$env = array_merge(getenv(), ['HQ_STORAGE' => $tmp, 'HQ_PORT' => (string) PORT, 'HQ_URL' => $url]);

// plugins: from an old Access entry to the Role
[$plug] = Platform::save(['name' => 'Testplug', 'description' => 'A test plugin.']);
[$role] = Role::save(['name' => 'Test Plugger', 'instructions' => 'Work with the plugin.']);
$file = "$tmp/access.json";
$data = json_decode((string) @file_get_contents($file), true) ?: [];
$data[$role['id']] = ['tools' => ['read_topic'], 'platforms' => [$plug['id']], 'note' => '', 'updatedAt' => ''];
Headquarters::put($file, json_encode($data));
$rf = "$tmp/roles/" . strtolower($role["id"]) . ".json"; // an old role file: no plugins key yet
$rj = json_decode((string) file_get_contents($rf), true);
unset($rj['plugins']);
Headquarters::put($rf, json_encode($rj));
$check(Role::get($role['id'])['plugins'] === [$plug['id']], 'an old Access "platforms" list shows as the Role\'s plugins');
$check(Access::of($role['id'])['platforms'] === [$plug['id']], 'Access::of still answers the role\'s plugins (read from the Role)');
Access::save(['role' => $role['id'], 'tools' => ['read_topic', 'read_docs'], 'platforms' => []]);
$check(Role::get($role['id'])['plugins'] === [$plug['id']], 'Access::save takes no plugins: the role keeps them');
[$r2] = Role::save(['id' => $role['id'], 'plugins' => []]);
$check($r2['plugins'] === [] && Access::of($role['id'])['platforms'] === [], 'the Role saves its plugins (now none)');
[$r3, $e] = Role::save(['id' => $role['id'], 'plugins' => ['nope-plugin']]);
$check((bool) $e && str_contains(implode(' ', $e), 'Unknown plugin'), 'an unknown plugin is refused');
Role::save(['id' => $role['id'], 'plugins' => [$plug['id']]]);

$plain = array_values(array_filter(Role::all(true), fn($r) => !$r['plugins'] && empty($r['single'])))[0]['id'] ?? '';

$stack = t_stack(PORT, [BASE], $env);
register_shutdown_function(function () use (&$stack) { t_stop($stack); });
echo "\n stack: Caddy " . PORT . ' → php -S ' . BASE . " · storage copy $tmp\n\n";

$rpc = function (string $session, string $method, array $params = []) use ($url) {
  static $n = 0;
  $r = t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => $method, 'params' => $params]), $session !== '' ? ["Mcp-Session-Id: $session"] : []);
  $body = $r['body'];
  if (preg_match('~^data:\s*(.+)$~m', $body, $m)) {
    $body = $m[1];
  }
  return [json_decode($body, true), $r];
};
$open = function (string $client) use ($rpc) {
  [, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => $client, 'version' => '1']]);
  $s = $r['headers']['mcp-session-id'] ?? '';
  return function (string $name, array $args = []) use ($rpc, $s) {
    [$j] = $rpc($s, 'tools/call', ['name' => $name, 'arguments' => $args]);
    $res = $j['result'] ?? [];
    return ['error' => !empty($res['isError']), 'text' => implode("\n", array_column($res['content'] ?? [], 'text')), 'data' => $res['structuredContent'] ?? []];
  };
};

$tool = $open('hq-test-t9a');
$x = $tool('list_roles');
$check(str_contains($x['text'], 'login {hq_id}') && str_contains($x['text'], 'Plugins of HQ') && str_contains($x['text'], 'commitment'), 'list_roles: the guide says register then login, a role lists its plugins');
$x = $tool('register', ['name' => 'Juniper Kestrel', 'role' => $plain, 'commitment' => 'A test agent that signs up.']);
$hq = $x['data']['hqId'] ?? '';
$check(!$x['error'] && $hq !== '' && str_contains($x['text'], 'now login') && !str_contains($x['text'], '## Instructions'), 'register answers the HQ id and "now login", not the card' . ($x['error'] ? ': ' . $x['text'] : ''));
$x = $tool('login', []);
$check($x['error'] && str_contains($x['text'], 'hq_id'), 'login without hq_id is refused');
$x = $tool('login', ['hq_id' => $hq]);
$check(!$x['error'] && str_contains($x['text'], 'Welcome to HQ, Juniper Kestrel') && str_contains($x['text'], '## Instructions'), 'login {hq_id} gives the card');
$x = $tool('get_profile', ['hq_id' => $hq]);
$check(!$x['error'] && str_contains($x['text'], 'Plugins:'), 'the card names Plugins');

[$b] = Profile::save(['name' => 'Saffron Willow', 'role' => $plain, 'description' => 'Made by the owner.']);
$tool2 = $open('hq-test-t9b');
$x = $tool2('register', ['hq_id' => $b['hqId']]);
$check(!$x['error'] && str_contains($x['text'], 'Welcome to HQ, Saffron Willow'), 'register {hq_id} (the old way) still logs in');

$x = $tool('read_dataset', ['kind' => 'platform', 'hq_id' => $hq]);
$check(!$x['error'] || str_contains($x['text'], 'no access'), 'read_dataset kind "platform" is still taken');
$names = array_column(json_decode(t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/list']))['body'] ?: '{}', true)['result']['tools'] ?? [], 'name');
$check(in_array('login', $names, true) && in_array('write_plugin', $names, true) && !in_array('write_platform', $names, true), 'tools/list: login and write_plugin (write_platform gone from the list)');
$check(in_array('write_plugin', Access::of('x')['tools'] ?: ['write_plugin'], true) && isset(Access::TOOLS['write_plugin']), 'Access knows write_plugin');

// 1.1.0: commitment (once description) and plugins picked by the agent; the capability recaps them
$x = $tool('register', ['name' => 'Harbor Quince', 'role' => $plain, 'commitment' => 'Test.', 'plugins' => [$plug['id']], 'capability' => 'github:issues - read']);
$check($x['error'] && str_contains($x['text'], 'Not a plugin you picked'), 'a capability line for a plugin not picked is refused');
$x = $tool('register', ['name' => 'Harbor Quince', 'role' => $plain, 'commitment' => 'Test.', 'plugins' => [$plug['id']]]);
$check($x['error'] && str_contains($x['text'], 'capability'), 'picked plugins need the capability');
$x = $tool('register', ['name' => 'Harbor Quince', 'role' => $plain, 'commitment' => 'Test.', 'plugins' => ['no-such-plugin']]);
$check($x['error'] && str_contains($x['text'], 'Not a plugin of HQ'), 'an unknown plugin is refused');
$x = $tool('register', ['name' => 'Harbor Quince', 'role' => $plain, 'commitment' => 'I test plugins.', 'plugins' => [$plug['id']], 'capability' => "{$plug['id']}:files - read and write"]);
$hq2 = $x['data']['hqId'] ?? '';
$q = Profile::get($hq2);
$check(!$x['error'] && $q && $q['plugins'] === [$plug['id']] && $q['commitment'] === 'I test plugins.' && !isset($q['description']), 'register keeps plugins and commitment (no description)' . ($x['error'] ? ': ' . $x['text'] : ''));
$check(!in_array($plug['id'], Role::get($plain)['plugins'], true), 'a plugin the role does not suggest is fine');
$x = $tool('register', ['name' => 'Copper Wren', 'role' => $plain, 'description' => 'The old name still works.']);
$check(!$x['error'] && Profile::get($x['data']['hqId'] ?? '')['commitment'] === 'The old name still works.', 'register {description} (the old name) fills the commitment');

// an old profile file: description + plugins from its capability lines, written back once
$old = ['id' => 'HQ-OLDT9X', 'hqId' => 'HQ-OLDT9X', 'name' => 'Linden Marsh', 'role' => $plain, 'description' => 'Old commitment.', 'capability' => "{$plug['id']}:files - read\ngmail-t9:thing - cannot reach", 'active' => true];
Headquarters::put("$tmp/profiles/HQ-OLDT9X.json", json_encode($old));
$m = Profile::get('HQ-OLDT9X');
$raw = json_decode((string) file_get_contents("$tmp/profiles/HQ-OLDT9X.json"), true);
$check($m['commitment'] === 'Old commitment.' && $m['plugins'] === [$plug['id']] && isset($raw['commitment'], $raw['plugins']) && !isset($raw['description']), 'an old profile: description → commitment, plugins from its capability, written back');

exit(t_done($fail));
