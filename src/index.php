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

// the logo, favicons and profile photos are public (login page, browsers, agents reading a card).
// Sent here, not by php -S (which sends no cache header, so every page load fetched every photo again):
// a photo link carries ?v=<when it was stored>, a new photo = a new link, so the browser keeps it for good;
// the rest for a day; an ETag answers a check with 304, without the bytes.
if (preg_match('~^/assets/(brand|photos)/[A-Za-z0-9][A-Za-z0-9._-]*$~', $path) && !str_contains($path, '..') && is_file(__DIR__ . $path)) {
  $file = __DIR__ . $path;
  $types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
  $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  if (!isset($types[$ext])) {
    return false; // not an image: as before
  }
  // ?min = the light copy of a profile photo (core/Thumb.php: <name>_min.jpg|png, made on the first ask; else the photo)
  if (isset($_GET['min']) && str_starts_with($path, '/assets/photos/')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $file = \Headquarters\Thumb::of($file);
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  }
  $etag = '"' . dechex((int) filemtime($file)) . '-' . dechex((int) filesize($file)) . '"';
  header('Content-Type: ' . $types[$ext]);
  header('Cache-Control: public, ' . (isset($_GET['v']) ? 'max-age=31536000, immutable' : 'max-age=86400'));
  header('ETag: ' . $etag);
  header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) filemtime($file)) . ' GMT');
  if ($ext === 'svg') {
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox"); // an SVG opened alone runs nothing
  }
  if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    return;
  }
  header('Content-Length: ' . filesize($file));
  readfile($file);
  return;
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
