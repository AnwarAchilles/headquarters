<?php
/**
 * Front door of the bundle (dist/index.php), run before the page:
 *   /.well-known/oauth-*, /oauth/*   → Headquarters\Auth (OAuth for MCP clients, the dashboard login)
 *   not allowed (from outside, no token / session, once an owner password is set) → 401 or the login page
 *   /mcp       → the same handler as /api/mcp (the connector URL)
 *   /api/...   → dist/api.php (ExuraPHP, built from src/api.php)
 *   files      → served as they are (dist/assets/...)
 *   anything   → the page; src/index.js shows Home or Profiles by the path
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

// the logo and favicons are public (login page, browsers)
if (PHP_SAPI === 'cli-server' && str_starts_with($path, '/assets/brand/') && is_file(__DIR__ . $path)) {
  return false;
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
if (!\Headquarters\Auth::reachable($path)) {
  http_response_code(404);
  header('Content-Type: text/plain; charset=utf-8');
  echo 'Not found';
  return;
}
if (\Headquarters\Auth::route($path)) {
  return;
}
if (!\Headquarters\Auth::allowed()) {
  \Headquarters\Auth::deny($path);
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
