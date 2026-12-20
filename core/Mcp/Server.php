<?php

namespace Headquarters\Mcp;

use Headquarters\Headquarters;
use Headquarters\Session;

/**
 * Server
 *
 * A transport-agnostic Model Context Protocol server (JSON-RPC 2.0).
 * It turns one message into one answer; the transports carry the bytes:
 *
 *   stdio → `php cast mcp`   (one JSON message per line, one session per process)
 *   HTTP  → `POST /mcp`      (= /api/mcp, Streamable HTTP with JSON answers, Mcp-Session-Id header)
 *
 * Every chat that connects is a Session (storage/sessions.json): the dashboard lists them,
 * and an agent enters HQ with `register` (a name + a role): that session becomes its credential.
 */
class Server
{
  public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

  /** The session of the request being handled. */
  public static ?string $session = null;

  /** http | stdio */
  public static string $transport = 'http';

  /** @var callable|null */
  private static $logger = null;

  public static function logger(?callable $logger): void
  {
    self::$logger = $logger;
  }

  public static function log(string $message): void
  {
    if (self::$logger) {
      (self::$logger)($message);
    }
  }

  /**
   * Handle a raw JSON string for a session (null = none yet). Returns the JSON answer, or null for notifications.
   * After an `initialize`, self::$session holds the id to hand back (HTTP: the Mcp-Session-Id header).
   */
  public static function handleJson(string $raw, ?string $session = null, string $transport = 'http'): ?string
  {
    self::$session = $session;
    self::$transport = $transport;
    $message = json_decode($raw, true);
    if (!is_array($message)) {
      return self::encode(self::error(null, -32700, 'Parse error'));
    }
    // batches (2025-03-26) are answered element by element
    if (array_is_list($message) && $message !== []) {
      $answers = array_values(array_filter(array_map([self::class, 'handle'], $message)));
      return $answers ? self::encode($answers) : null;
    }
    $answer = self::handle($message);
    return $answer === null ? null : self::encode($answer);
  }

  /** Handle one decoded JSON-RPC message. */
  public static function handle(array $message): ?array
  {
    $id = $message['id'] ?? null;
    $method = $message['method'] ?? null;
    $params = $message['params'] ?? [];
    $isNotification = !array_key_exists('id', $message);

    if (($message['jsonrpc'] ?? null) !== '2.0' || !is_string($method)) {
      // a response from the client (e.g. to a ping) needs no answer
      if (isset($message['result']) || isset($message['error'])) {
        return null;
      }
      return self::error($id, -32600, 'Invalid Request');
    }

    self::log("← $method");

    Session::$meta = (array) (((array) $params)['_meta'] ?? []);
    try {
      if ($method !== 'initialize' && !$isNotification) {
        Session::touch(self::current(), self::$transport);
      }
      $result = match ($method) {
        'initialize'                => self::initialize((array) $params),
        'ping'                      => new \stdClass(),
        'tools/list'                => ['tools' => Tools::definitions()],
        'tools/call'                => self::both(Tools::call((string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? []))),
        'resources/list'            => ['resources' => []],
        'resources/templates/list'  => ['resourceTemplates' => []],
        'prompts/list'              => ['prompts' => []],
        'logging/setLevel'          => new \stdClass(),
        'notifications/initialized',
        'notifications/cancelled',
        'notifications/roots/list_changed' => null,
        default => throw new RpcException(-32601, "Method not found: $method"),
      };
    } catch (RpcException $e) {
      if ($method === 'tools/call') {
        self::record($method, (array) $params, ['isError' => true, 'content' => [['text' => $e->getMessage()]]]);
      }
      return $isNotification ? null : self::error($id, $e->getCode(), $e->getMessage(), $e->data);
    } catch (\Throwable $e) {
      self::log('✕ ' . $e->getMessage());
      return $isNotification ? null : self::error($id, -32603, $e->getMessage());
    }

    // wait_main_frame is called again and again while an agent sits in the Main-Frame: logged only when it fails
    $quiet = ($params['name'] ?? '') === 'wait_main_frame' && is_array($result) && empty($result['isError']);
    if (($method === 'initialize' || $method === 'tools/call') && !$quiet) {
      self::record($method, (array) $params, $result);
    }
    if ($isNotification) {
      return null;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
  }

  /**
   * What an HTTP request carries that may tell one chat from another (Claude.ai / ChatGPT send no Mcp-Session-Id back):
   * the NAMES of its headers and of params._meta, each with a short hash of its value, never the value itself. The same
   * hash in two chats = the same value; a key whose hash differs per chat could be the per-chat key. Credentials left out.
   */
  private static function probe(array $params): array
  {
    if (self::$transport !== 'http') {
      return [];
    }
    $hash = fn($v) => substr(hash('sha256', is_scalar($v) ? (string) $v : json_encode($v)), 0, 8);
    $headers = [];
    foreach ($_SERVER as $k => $v) {
      if (str_starts_with($k, 'HTTP_') && !in_array($k, ['HTTP_AUTHORIZATION', 'HTTP_COOKIE'], true)) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $hash($v);
      }
    }
    ksort($headers);
    $meta = [];
    foreach ((array) ($params['_meta'] ?? []) as $k => $v) {
      $meta[(string) $k] = $hash($v);
    }
    return ['headers' => $headers, 'meta' => $meta];
  }

  /**
   * A tool answer for every client: the text (and the hints Tools::guard adds after it) also goes into
   * structuredContent.text. Clients that show only structuredContent when it is there (Claude Code) never saw the
   * text: desk_read and read_docs answered only path/size, and the unread-mail / mention hints were lost.
   */
  private static function both($result)
  {
    if (!is_array($result) || !isset($result['content']) || in_array('image', array_column((array) $result['content'], 'type'), true)) {
      return $result; // a picture (desk_snapshot): left as content, which every client shows
    }
    $text = implode("\n\n", array_filter(array_map(fn($c) => (string) ($c['text'] ?? ''), (array) $result['content']), 'strlen'));
    $result['structuredContent'] = ['text' => $text] + (array) ($result['structuredContent'] ?? []);
    return $result;
  }

  /** One line in the Logs: who (session, client, profile) did what (initialize, a tool) and how it ended. */
  private static function record(string $method, array $params, $result): void
  {
    $session = self::current();
    $s = Session::get($session) ?? [];
    $args = (array) ($params['arguments'] ?? []);
    $profile = (string) ($args['hq_id'] ?? '') !== '' && ($params['name'] ?? '') !== 'register' ? strtoupper((string) $args['hq_id'])
      : (\Headquarters\Profile::shared($session) && ($params['name'] ?? '') !== 'register' ? '' : (string) ($s['profile'] ?? '')); // a shared session: only hq_id says who
    $text = is_array($result) ? (string) ($result['content'][0]['text'] ?? '') : '';
    \Headquarters\Log::add([
      'session' => $session,
      'transport' => self::$transport,
      'client' => (string) ($s['client']['name'] ?? ($params['clientInfo']['name'] ?? '')),
      'profile' => $profile,
      'method' => $method,
      'tool' => $method === 'tools/call' ? (string) ($params['name'] ?? '') : '',
      'args' => array_keys($args),
      'ok' => !(is_array($result) && !empty($result['isError'])),
      'note' => $method === 'initialize' ? 'protocol ' . ($result['protocolVersion'] ?? '') : strtok($text, "\n"),
      'probe' => self::probe($params),
    ]);
    if ($method === 'tools/call') {
      // Board → Analytics: the hits and the text in and out (an estimate of the tokens the agent spent through HQ)
      $out = is_array($result) ? array_sum(array_map(fn($c) => strlen((string) ($c['text'] ?? '')), (array) ($result['content'] ?? []))) : 0;
      $p = $profile !== '' ? \Headquarters\Profile::get($profile) : null;
      \Headquarters\Stats::add($p ? $p['hqId'] : '', (string) ($s['client']['name'] ?? ($p['client']['name'] ?? '')), (string) ($params['name'] ?? ''),
        !(is_array($result) && !empty($result['isError'])), strlen((string) json_encode($args, JSON_UNESCAPED_UNICODE)), $out);
    }
  }

  /** The session of this request: the one the client sent, else a guessed one (HTTP without the header). */
  public static function current(): string
  {
    if (self::$session === null || self::$session === '') {
      self::$session = Session::guess();
    }
    return self::$session;
  }

  private static function initialize(array $params): array
  {
    $asked = (string) ($params['protocolVersion'] ?? '');
    $version = in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0];

    // a new chat: a new session (stdio keeps its process session)
    if (self::$transport === 'http' || !self::$session) {
      self::$session = Session::id();
    }
    $s = Session::open(self::$session, self::$transport, (array) ($params['clientInfo'] ?? []), $version);
    if (self::$transport === 'http') {
      Session::open(Session::connector(), 'http', (array) ($params['clientInfo'] ?? []), $version);
    }
    self::log("session {$s['id']} · {$s['client']['name']}");

    // no profile of this connection is named to a new chat: one changes chat only when the owner hands it over
    // (Profile::handover: the user gives the new chat its hq_id)
    $known = 'Taking over a profile? Only with the HQ id the user gave you (a hand-over message): login {hq_id}. Never guess or ask HQ for one.' . "\n\n";

    return [
      'protocolVersion' => $version,
      'capabilities' => [
        'tools'     => ['listChanged' => false],
        'resources' => ['listChanged' => false, 'subscribe' => false],
        'prompts'   => ['listChanged' => false],
        'logging'   => new \stdClass(),
      ],
      'serverInfo' => [
        'name'    => Headquarters::NAME,
        'title'   => 'Headquarters — management for multiple AI agents',
        'version' => Headquarters::VERSION,
        // the logo every AI platform can show for the plugin (MCP Implementation.icons), and its home
        'icons'   => self::icons(),
        'websiteUrl' => Headquarters::url(),
      ],
      'instructions' => $known . 'Headquarters (HQ) manages the agents that work for the user. ' . Tools::ENGLISH . ' Already in HQ (a tool answers, or list_roles says so)? Work directly with your tools. Else enter HQ before the real work: '
        . 'if you have an HQ id (yours, or one the user gave you), call login {hq_id}; otherwise call list_roles (the roles, their plugins + the guide), pick the role that fits (ask the user when unsure), '
        . 'then register (sign up) with: your own persona name (e.g. "John Doe", not the role name), the role id, your capability (the role\'s plugins you have, one line each, "plugin:area - what you can / cannot do"), your description (your commitment to the role) and a photo '
        . '(optional). register answers your HQ id: then login {hq_id}, which returns your card '
        . '(HQ id, role, instructions, access): follow its instructions for the rest of the chat. This chat\'s session is your credential. '
        . 'update_profile sets your name, capability, description and photo (a link, or an SVG you draw). Your role\'s access decides the other tools: '
        . 'list_profiles, get_profile of other agents (by HQ id or agent id), read_topic (the topics of HQ, agents report on them until done; id = one in full), read_github (the GitHub issues and PRs of the repos HQ collects), write_topic / revise_topic / set_topic_state (a topic: open → done), send_report (report to the owner: subject + description, Markdown welcome; with topic = a report on that topic). '
        . 'Workflow of every chat: enter → read_inbox → delete_inbox (what you read) → continue → work → send_message to "HQ" (at most 50 words: what you did, what is next) → leave. '
        . 'Inbox, agent to agent: send_message to an HQ id; when an answer says you have mail, read_inbox. '
        . 'Main-Frame, a live room the owner opens: when the user asks, join_main_frame, then wait_main_frame / say_main_frame until done, leave_main_frame.',
    ];
  }

  public static function error($id, int $code, string $message, $data = null): array
  {
    $error = ['code' => $code, 'message' => $message];
    if ($data !== null) {
      $error['data'] = $data;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
  }

  public static function encode($value): string
  {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  }

  /** The HQ logo as MCP icons (public files: src/index.php lets /assets/brand/ through before Auth). */
  public static function icons(): array
  {
    $base = Headquarters::url() . '/assets/brand/';
    return [
      ['src' => $base . 'headquarters-512.png', 'mimeType' => 'image/png', 'sizes' => ['512x512']],
      ['src' => $base . 'headquarters-192.png', 'mimeType' => 'image/png', 'sizes' => ['192x192']],
      ['src' => $base . 'headquarters.svg', 'mimeType' => 'image/svg+xml', 'sizes' => ['any']],
    ];
  }
}
