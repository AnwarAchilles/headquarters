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
 * and the AI binds its session to a profile with hq_use_profile.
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
      return $isNotification ? null : self::error($id, $e->getCode(), $e->getMessage(), $e->data);
    } catch (\Throwable $e) {
      self::log('✕ ' . $e->getMessage());
      return $isNotification ? null : self::error($id, -32603, $e->getMessage());
    }

    if ($isNotification) {
      return null;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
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
    self::log("session {$s['id']} · {$s['client']['name']}");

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
      'instructions' => 'Headquarters keeps agent profiles: each one says who you are in this chat (role, rules, output style). '
        . 'At the start of the chat, before the real work: call hq_list_profiles, pick the profile whose description fits the user\'s request '
        . '(when two fit, or none clearly fits, ask the user which one), then call hq_use_profile with its id and follow the instructions it returns '
        . 'for the rest of the chat. hq_whoami tells you which profile this chat uses now. When the user names a profile, use that one.',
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
