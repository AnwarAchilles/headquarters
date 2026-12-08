<?php
/**
 * T1 — Auth behind Caddy: the dashboard answers a local browser and refuses what came through the tunnel, exactly as
 * php -S alone does. Runs its own php -S (8191) + Caddy (8181) next to HQ; nothing of HQ's own server is touched.
 *   php tests/t1-auth.php
 */
require __DIR__ . '/lib.php';

[$caddy, $php] = t_stack(8181, [8191]);
$cases = [
  'local browser' => [],
  'tunnel (Cf-Connecting-IP)' => ['Cf-Connecting-IP: 203.0.113.7', 'X-Forwarded-For: 203.0.113.7', 'X-Forwarded-Proto: https'],
  'only X-Forwarded-For' => ['X-Forwarded-For: 203.0.113.7'],
  'only Forwarded' => ['Forwarded: for=203.0.113.7'],
];
$fail = 0;
foreach (['GET /api/status' => ['GET', '/api/status', null], 'GET / (dashboard)' => ['GET', '/', null],
  'POST /mcp ping' => ['POST', '/mcp', '{"jsonrpc":"2.0","id":1,"method":"ping"}']] as $label => [$method, $path, $body]) {
  foreach ($cases as $case => $headers) {
    $direct = t_http($method, "http://127.0.0.1:8191$path", $body, $headers)['code'];
    $proxied = t_http($method, "http://127.0.0.1:8181$path", $body, $headers)['code'];
    $ok = $direct === $proxied;
    $fail += $ok ? 0 : 1;
    t_line($ok, sprintf('%-18s %-28s php -S %d · Caddy %d', $label, $case, $direct, $proxied));
  }
}
// the dashboard must be refused from the tunnel, open locally
$local = t_http('GET', 'http://127.0.0.1:8181/api/status')['code'];
$outside = t_http('GET', 'http://127.0.0.1:8181/api/status', null, $cases['tunnel (Cf-Connecting-IP)'])['code'];
t_line($local === 200, "dashboard local = $local (200 expected)");
t_line($outside !== 200, "dashboard from the tunnel = $outside (refused expected)");
$fail += ($local === 200 ? 0 : 1) + ($outside !== 200 ? 0 : 1);
// the public address OAuth hands out (Auth::base: X-Forwarded-Proto + Host) must stay https://<domain>
$tunnel = array_merge($cases['tunnel (Cf-Connecting-IP)'], ['Host: hq.example.test']);
$a = t_http('GET', 'http://127.0.0.1:8191/.well-known/oauth-protected-resource/mcp', null, $tunnel)['body'];
$b = t_http('GET', 'http://127.0.0.1:8181/.well-known/oauth-protected-resource/mcp', null, $tunnel)['body'];
t_line($a === $b, 'OAuth metadata through the tunnel is the same: ' . (json_decode($b, true)['resource'] ?? substr($b, 0, 80)));
$fail += $a === $b ? 0 : 1;
t_stop([$caddy, $php]);
exit(t_done($fail));
