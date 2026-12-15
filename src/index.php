<?php
/**
 * Front door of the bundle (dist/index.php), run before the page:
 *   /.well-known/oauth-*, /oauth/*   → Headquarters\Auth (OAuth for MCP clients, the dashboard login)
 *   not allowed (from outside, no token / session, once an owner password is set) → 401 or the login page
 *   /mcp       → the same handler as /api/mcp (the connector URL)
 *   /api/...   → dist/api.php (ExuraPHP, built from src/api.php)
 *   files      → served as they are (dist/assets/...)
 *   anything   → the page; src/index.js shows Board, Report, Profile, Role or Setup by the path
 * From outside (a tunnel) only MCP is online: /mcp, /api/mcp, OAuth (its login page) and the brand files; the rest is 404.
 * This machine keeps the whole dashboard.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (rtrim($path, '/') === '/mcp') {
  $query = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
  $_SERVER['REQUEST_URI'] = '/api/mcp' . ($query ? "?$query" : '');
  $_SERVER['HQ_MCP_PATH'] = '/mcp';
  $path = '/api/mcp';
}

// /favicon.ico, /favicon.png, /apple-touch-icon.png: the HQ logo, public (AI platforms show it for the plugin, by the domain)
$favicon = ['/favicon.ico' => 'favicon.png', '/favicon.png' => 'favicon.png', '/apple-touch-icon.png' => 'headquarters-192.png'][$path] ?? '';
if ($favicon !== '' && is_file(__DIR__ . '/assets/brand/' . $favicon)) {
  header('Content-Type: image/png');
  header('Cache-Control: public, max-age=86400');
  readfile(__DIR__ . '/assets/brand/' . $favicon);
  return;
}

// the logo, favicons and profile photos are public (login page, browsers, agents reading a card)
if (PHP_SAPI === 'cli-server' && (str_starts_with($path, '/assets/brand/') || str_starts_with($path, '/assets/photos/')) && is_file(__DIR__ . $path)) {
  return false;
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
// POST /api/passport/verify: public, a website checks an agent's HQ passport (Setup → Passport)
if (rtrim($path, '/') === '/api/passport/verify') {
  \Headquarters\Passport::serve();
  return;
}
// POST /api/profiles/<hqId>/photo?token=… (a one-time link from the MCP tool photo_upload_url): no owner login needed
$upload = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($photoId = \Headquarters\Profile::uploadPath($path)) !== ''
  && \Headquarters\Profile::uploadToken($photoId);
if (!$upload && !\Headquarters\Auth::reachable($path)) {
  http_response_code(404);
  header('Content-Type: text/plain; charset=utf-8');
  echo 'Not found';
  return;
}
if (\Headquarters\Auth::route($path)) {
  return;
}
if (!$upload && !\Headquarters\Auth::allowed()) {
  \Headquarters\Auth::deny($path);
  return;
}

// /desk/<HQ id>/<path>: an agent's desk (static web files), sandboxed (core/Desk.php); like the dashboard, this machine only
if ($desk = \Headquarters\Desk::route($path)) {
  \Headquarters\Desk::serve($desk[0], $desk[1]);
  return;
}

if (str_starts_with($path, '/api/') || str_starts_with(ltrim($_SERVER['QUERY_STRING'] ?? '', '/'), 'api/')) {
  require __DIR__ . '/api.php';
  return;
}

if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path)) {
  return false; // let the built-in server send the static file
}

header('Content-Type: text/html; charset=utf-8');
