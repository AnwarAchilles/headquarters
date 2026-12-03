<?php

namespace Headquarters\Mcp;

use Headquarters\Profile;
use Headquarters\Session;

/**
 * Tools
 *
 * What an AI can do with Headquarters through MCP. Every tool answers with a short text
 * summary plus `structuredContent`, so both chat clients and programs can read it.
 *
 *   hq_list_profiles   the active profiles, short form (to choose)
 *   hq_get_profile     one profile with its instructions (read only)
 *   hq_use_profile     bind this chat to a profile and get its instructions
 *   hq_whoami          this chat's session and the profile it uses
 */
class Tools
{
  public static function definitions(): array
  {
    $id = ['type' => 'string', 'description' => 'Profile id (from hq_list_profiles)'];
    return [
      self::tool('hq_list_profiles', 'List agent profiles',
        'The active agent profiles: id, name, role, description (when to pick it) and skills. Call it at the start of a chat to choose one.',
        ['type' => 'object', 'properties' => new \stdClass()], true),
      self::tool('hq_get_profile', 'Read a profile',
        'One profile with its full instructions, without using it.',
        ['type' => 'object', 'properties' => ['id' => $id], 'required' => ['id']], true),
      self::tool('hq_use_profile', 'Use a profile in this chat',
        'Bind this chat to a profile (shown on the Headquarters dashboard) and return its instructions: follow them for the rest of the chat. '
          . 'Pass an empty id to stop using a profile.',
        ['type' => 'object', 'properties' => ['id' => $id], 'required' => ['id']], false),
      self::tool('hq_whoami', 'This chat',
        'This chat\'s session (client, since when) and the profile it uses now, with its instructions.',
        ['type' => 'object', 'properties' => new \stdClass()], true),
    ];
  }

  private static function tool(string $name, string $title, string $description, array $input, bool $readOnly): array
  {
    return ['name' => $name, 'title' => $title, 'description' => $description, 'inputSchema' => $input,
      'annotations' => ['title' => $title, 'readOnlyHint' => $readOnly, 'openWorldHint' => false]];
  }

  public static function call(string $name, array $args): array
  {
    return match ($name) {
      'hq_list_profiles' => self::listProfiles(),
      'hq_get_profile'   => self::getProfile((string) ($args['id'] ?? '')),
      'hq_use_profile'   => self::useProfile((string) ($args['id'] ?? '')),
      'hq_whoami'        => self::whoami(),
      default => throw new RpcException(-32602, "Unknown tool: $name"),
    };
  }

  private static function listProfiles(): array
  {
    $list = array_map([Profile::class, 'summary'], Profile::all(true));
    if (!$list) {
      return self::ok('No active profiles yet. Ask the user to add one on the Headquarters dashboard (Profiles).', ['profiles' => []]);
    }
    $lines = array_map(fn($p) => "- {$p['id']}: {$p['name']}" . ($p['role'] ? " — {$p['role']}" : '')
      . ($p['description'] ? "\n  {$p['description']}" : '') . ($p['skills'] ? "\n  skills: " . implode(', ', $p['skills']) : ''), $list);
    return self::ok(count($list) . " profile(s):\n" . implode("\n", $lines) . "\n\nPick one and call hq_use_profile with its id.", ['profiles' => $list]);
  }

  private static function getProfile(string $id): array
  {
    $p = Profile::get($id);
    if (!$p || !$p['active']) {
      return self::fail("Profile \"$id\" not found (or not active). Call hq_list_profiles for the list.");
    }
    return self::ok(self::describe($p), ['profile' => $p]);
  }

  private static function useProfile(string $id): array
  {
    $session = Server::current();
    if (trim($id) === '') {
      Session::use($session, null);
      return self::ok('This chat no longer uses a profile.', ['session' => $session, 'profile' => null]);
    }
    $p = Profile::get($id);
    if (!$p || !$p['active']) {
      return self::fail("Profile \"$id\" not found (or not active). Call hq_list_profiles for the list.");
    }
    Session::use($session, $p['id']);
    return self::ok("This chat now uses the profile \"{$p['name']}\". Follow these instructions for the rest of the chat.\n\n" . self::describe($p),
      ['session' => $session, 'profile' => $p]);
  }

  private static function whoami(): array
  {
    $s = Session::get(Server::current());
    $p = $s && $s['profile'] ? Profile::get($s['profile']) : null;
    $client = $s ? trim($s['client']['name'] . ' ' . $s['client']['version']) : 'unknown';
    $text = "Session " . Server::current() . " · client $client" . ($s ? " · since {$s['created']}" : '') . "\n"
      . ($p ? "Profile in use:\n\n" . self::describe($p) : 'No profile in use: call hq_list_profiles, then hq_use_profile.');
    return self::ok($text, ['session' => $s, 'profile' => $p]);
  }

  private static function describe(array $p): string
  {
    return "# {$p['name']}" . ($p['role'] ? " — {$p['role']}" : '') . "\n"
      . ($p['description'] ? "{$p['description']}\n" : '')
      . ($p['skills'] ? 'Skills: ' . implode(', ', $p['skills']) . "\n" : '')
      . "\n## Instructions\n{$p['instructions']}";
  }

  private static function ok(string $text, array $data = []): array
  {
    return ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $data ?: new \stdClass(), 'isError' => false];
  }

  private static function fail(string $text, array $data = []): array
  {
    return ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $data ?: new \stdClass(), 'isError' => true];
  }
}
