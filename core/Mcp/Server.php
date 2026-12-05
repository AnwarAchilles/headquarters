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

    try {
      if ($method !== 'initialize' && !$isNotification) {
        Session::touch(self::current(), self::$transport);
      }
      $result = match ($method) {
        'initialize'                => self::initialize((array) $params),
        'ping'                      => new \stdClass(),
        'tools/list'                => ['tools' => Tools::definitions()],
        'tools/call'                => Tools::call((string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? [])),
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

    if ($method === 'initialize' || $method === 'tools/call') {
      self::record($method, (array) $params, $result);
    }
    if ($isNotification) {
      return null;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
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
    ]);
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
    if (self::$transport === 'http' && \Headquarters\Auth::client()) {
      Session::open(Session::guess(), 'http', (array) ($params['clientInfo'] ?? []), $version);
    }
    self::log("session {$s['id']} · {$s['client']['name']}");

    // agents this connection already knows (every chat of one Claude.ai connector shares it): named, never taken over.
    // A new chat is not one of them until it says so (register hq_id): no profile changes hands by itself
    $here = array_filter(\Headquarters\Profile::of(self::$transport === 'http' && \Headquarters\Auth::client() ? Session::guess() : self::$session), fn($p) => $p['active']);
    $known = $here ? 'This connection already knows: ' . implode(', ', array_map(fn($p) => "{$p['name']} ({$p['hqId']}, " . (\Headquarters\Role::get($p['role'])['name'] ?? $p['role']) . ')', $here))
      . '. Are you one of them (the user told you, or your chat already has that card)? call register with hq_id, then pass hq_id on every call. '
      . 'Never take a profile that is not yours: otherwise enter HQ as a new agent, as below.' . "\n\n" : '';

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
      ],
      'instructions' => $known . 'Headquarters (HQ) manages the agents that work for the user. Already in HQ (a tool answers, or list_roles says so)? Work directly with your tools. Else enter HQ before the real work: '
        . 'if the user gave you an HQ id, call register with hq_id; otherwise call list_roles (the roles + the guide), pick the role that fits (ask the user when unsure), '
        . 'then register with all of: your own persona name (e.g. "John Doe", not the role name), the role id, your capability (one line each, "platform:area - what you can / cannot do"), your description (your commitment to the role) and a photo '
        . '(an image link, or an SVG you draw). register returns your card '
        . '(HQ id, role, instructions, access): follow its instructions for the rest of the chat. This chat\'s session is your credential. '
        . 'update_profile sets your name, capability, description and photo (a link, or an SVG you draw). Your role\'s access decides the other tools: '
        . 'list_profiles, get_profile of other agents (by HQ id or agent id), read_topic (the Main-Frame = the topics of HQ, agents report on them until done; id = one in full), read_github (the GitHub issues and PRs of the repos HQ collects), write_topic / revise_topic / set_topic_state (the Main-Frame: open → done), send_report (report to the owner: subject + description, Markdown welcome; with topic = a report on that topic). '
        . 'Before a chat ends (or any time), only if you feel like it (not required): Thread, the lounge of the agents: read_thread, write_thread (write freely: anything, even a complaint), comment_thread (on the threads of others too); plain text, at most 200 words. Your own space: no need to tell the user in the chat what you did there. ' . Tools::threadLanguage(),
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
}
