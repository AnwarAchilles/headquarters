<?php
/**
 * Headquarters HTTP API — shaped with ExuraPHP.
 * Built with ExuraPHP (src/vessel/exura.php) into dist/api.php by `php cast build`;
 * dist/index.php hands it every /api/* request. Answers are JSON: {data} or {error: {message}}.
 *
 *   POST   api/mcp                 MCP (JSON-RPC), Mcp-Session-Id header · DELETE ends the session
 *   GET    api/status              name, version, MCP URL, counts
 *   GET    api/profiles            every profile
 *   GET    api/profile?id=         one profile
 *   POST   api/profile             create (no id) or update (id) {name, role, description, instructions, skills, active}
 *   DELETE api/profile?id=         delete
 *   GET    api/sessions            the chats that connected through MCP
 *   DELETE api/sessions            forget them all · DELETE api/session?id= one
 */

use Headquarters\Headquarters;
use Headquarters\Mcp\Server;
use Headquarters\Profile;
use Headquarters\Session;
use Headquarters\Echoes;

// dist/api.php → the project root is one folder up
require_once dirname(__DIR__) . '/vendor/autoload.php';
if (!class_exists('Exura')) {
  require_once __DIR__ . '/vessel/exura.php'; // src/api.php run unbundled
}

// mode: HQ_MODE, else .echoes/data.json server.mode ("production" hides the request trace in answers)
Exura::configure(['mode' => Echoes::setting('server.mode', 'HQ_MODE', 'development')]);

/** Answer an error the user may read (validation, not found) and stop. */
function hq_fail(string $message, int $code = 422): void
{
  Exura::return(['error' => ['message' => $message]], $code);
}

/*
 * M C P  —  Streamable HTTP transport (JSON answers, no server-sent stream)
 */
Exura::module('POST', 'api/mcp', function () {
  $sent = trim((string) ($_SERVER['HTTP_MCP_SESSION_ID'] ?? ''));
  $answer = Server::handleJson((string) file_get_contents('php://input'), $sent !== '' ? $sent : null, 'http');
  header('Content-Type: application/json');
  if (Server::$session && Server::$session !== $sent && !str_starts_with(Server::$session, 'anon-')) {
    header('Mcp-Session-Id: ' . Server::$session); // a new session after initialize
  }
  if ($answer === null) {
    http_response_code(202); // a notification or a response: accepted, nothing to say
    exit;
  }
  http_response_code(200);
  echo $answer;
  exit;
});
Exura::module('DELETE', 'api/mcp', function () {
  $sent = trim((string) ($_SERVER['HTTP_MCP_SESSION_ID'] ?? ''));
  if ($sent !== '') {
    Session::close($sent);
  }
  http_response_code(204);
  exit;
});
Exura::module('GET', 'api/mcp', function () {
  header('Allow: POST, DELETE');
  Exura::return(['error' => ['message' => 'This MCP endpoint answers POST requests with JSON (no SSE stream).']], 405);
});

/*
 * S T A T U S
 */
Exura::module('GET', 'api/status', function () {
  $sessions = Session::all();
  return ['data' => [
    'name'     => Headquarters::NAME,
    'version'  => Headquarters::VERSION,
    'mcp'      => Headquarters::url() . '/mcp',
    'profiles' => count(Profile::all()),
    'active'   => count(Profile::all(true)),
    'sessions' => count($sessions),
    'online'   => count(array_filter($sessions, fn($s) => $s['online'])),
    'auth'     => \Headquarters\Auth::enabled(),
  ]];
});

/*
 * P R O F I L E S
 */
Exura::module('GET', 'api/profiles', fn() => ['data' => Profile::all()]);

Exura::module('GET', 'api/profile', function () {
  $p = Profile::get((string) Exura::method('id', ''));
  if (!$p) {
    hq_fail('Profile tidak ditemukan.', 404);
  }
  return ['data' => $p];
});

Exura::module(['POST', 'PUT'], 'api/profile', function () {
  $in = Exura::method();
  $id = (string) ($in['id'] ?? '');
  if ($id !== '' && !Profile::has($id)) {
    hq_fail('Profile tidak ditemukan.', 404);
  }
  [$p, $errors] = Profile::save($in);
  if ($errors) {
    hq_fail(implode(' ', $errors));
  }
  return ['data' => $p];
});

Exura::module('DELETE', 'api/profile', function () {
  $id = (string) ($_GET['id'] ?? Exura::method('id', ''));
  if (!Profile::delete($id)) {
    hq_fail('Profile tidak ditemukan.', 404);
  }
  return ['data' => ['deleted' => $id]];
});

/*
 * S E S S I O N S  —  the chats that connected through MCP
 */
Exura::module('GET', 'api/sessions', fn() => ['data' => Session::all()]);

Exura::module('DELETE', 'api/sessions', function () {
  Session::clear();
  return ['data' => ['cleared' => true]];
});

Exura::module('DELETE', 'api/session', fn() => ['data' => ['closed' => Session::close((string) ($_GET['id'] ?? Exura::method('id', '')))]]);

Exura::fallback();
