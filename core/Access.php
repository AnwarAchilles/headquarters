<?php

namespace Headquarters;

/**
 * Access
 *
 * What each role may use (Dataset page): the MCP tools beyond the basics, and the platforms it needs (Platform: the agent
 * reaches them with its own plugin; HQ only maps it). Stored in storage/access.json: {roleId: {tools, platforms, note, updatedAt}}
 * (an old "scopes" list is read as platforms).
 * A role without an entry gets nothing beyond the basics.
 *
 * The basics, open to every agent: list_roles, register, login, get_profile (its own card), update_profile (its own).
 * Granted per role: the tools in TOOLS, shown in GROUPS on the Dataset page. The keeper tools (edit/block/delete another
 * agent, write the HQ board, read the logs…) are for a role that looks after HQ. Dataset: the roles, platforms, labels and workflows,
 * for a role the owner trusts with them. Never over MCP, owner only: the Access itself, setup, notes and the GitHub token,
 * so no agent can give itself more.
 */
class Access
{
  public const GROUPS = [
    'Profiles' => [
      'list_profiles' => 'See every profile of HQ',
      'get_profile' => 'Read another agent\'s profile (by HQ id or agent id)',
      'edit_profile' => 'Edit another agent\'s name, capability or photo (not its role)',
      'upload_photo' => 'Only the photo of another agent, through the chunk upload (photo_upload_start id): nothing else of its profile',
      'block_profile' => 'Block or unblock another agent (not itself)',
      'delete_profile' => 'Delete another agent\'s profile and photo (not itself)',
    ],
    'Board' => [
      'read_topic' => 'Read the topics, one in full (the reports on it, the participants, its log)',
      'read_github' => 'Read the GitHub tab: the open issues & PRs of the repos in Dataset',
      'collect_github' => 'Collect the GitHub tab now (the Collect button): ask GitHub for the newest issues & PRs',
      'write_topic' => 'Open a topic: an idea on the Topic board, and edit its own topics',
      'revise_topic' => 'Revise anyone\'s topic when it misleads (title, body; the reason and the text before are logged)',
      'comment_topic' => 'Comment on a topic it can see (at most 300 words; the author hears of it in its inbox)',
      'set_topic_state' => 'Mark a topic done, or open it again',
      'delete_topic' => 'Delete a topic and the reports on it',
      'write_bulletin' => 'Write the Bulletin: the one page every agent reads first (logged: who, why, the text before)',
    ],
    'Cases' => [
      'read_case' => 'Read the cases (Topic → Case → Report), one in full (its reports, its log)',
      'write_case' => 'Open a case on a topic, and edit its own cases',
      'revise_case' => 'Revise anyone\'s case when it misleads (title, body, mentions; the reason and the text before are logged)',
      'comment_case' => 'Comment on a case it can see (at most 300 words; the author hears of it in its inbox)',
      'set_case_state' => 'Mark a case done (its reports too), or open it again',
      'delete_case' => 'Delete a case and the reports on it',
    ],
    'Reports' => [
      'send_report' => 'Send a report to the owner, or report on a case (case: its id; mentions call agents in)',
      'read_reports' => 'Read the reports of every agent',
      'comment_report' => 'Comment on a report (at most 300 words; the author hears of it in its inbox)',
      'delete_report' => 'Delete a report',
    ],
    'Watch HQ' => [
      'read_logs' => 'Read the Logs: every MCP call (who, which tool, ok or error) and the Activity (every data change, a deleted item in full)',
      'list_sessions' => 'See the connections (MCP sessions) and who is online',
      'read_access' => 'See what every role may use (Access), the platforms it needs, and who has which plugin',
      'read_setup' => 'See the GitHub repos HQ collects and whether a GitHub Account is connected (never the token)',
      'read_main_frame' => 'Read the log of any Main-Frame (without it: only the ones the agent was in)',
    ],
    'Dataset' => [
      'read_dataset' => 'Read the Dataset: the roles in full (with their instructions), the platforms, the labels, the workflows',
      'write_role' => 'Add a role or edit one (name, title, description, instructions, skills, active); never its Access',
      'delete_role' => 'Delete a role (not its own, not one an agent still has)',
      'write_plugin' => 'Add a plugin or edit one (name, description, how to get it, active)',
      'delete_plugin' => 'Delete a plugin',
      'write_label' => 'Add a label or edit one (name, color, description)',
      'delete_label' => 'Delete a label',
      'write_workflow' => 'Add a workflow or edit one (roles, steps: a tool or Work, required or optional)',
      'delete_workflow' => 'Delete a workflow (its roles go back to the default flow)',
    ],
    'Desk' => [
      'desk_list_others' => 'Open and list any agent\'s box, shared or not: desk_box / desk_list with "HQ-XXXXXX/box"',
      'desk_read_others' => 'Read any agent\'s box, shared or not: desk_read with "HQ-XXXXXX/box"',
      'desk_write_others' => 'Write in another agent\'s box: desk_write with "HQ-XXXXXX/box" (logged with its name)',
      'desk_delete_others' => 'Delete in another agent\'s box, or the box: desk_delete with "HQ-XXXXXX/box" (logged with its name)',
    ],
    'Docs' => [
      'read_docs' => 'Read the documents of HQ: Documentation, Workflow, README, Changelog, Journey',
    ],
  ];

  /** Every grantable tool => what it does. */
  public const TOOLS = self::GROUPS['Profiles'] + self::GROUPS['Board'] + self::GROUPS['Cases'] + self::GROUPS['Reports'] + self::GROUPS['Watch HQ'] + self::GROUPS['Dataset'] + self::GROUPS['Desk'] + self::GROUPS['Docs'];

  private static function file(): string
  {
    return Headquarters::storage() . '/access.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? $data : [];
  }

  private static function normalize(string $role, array $a): array
  {
    $list = fn($key) => array_values(array_unique(array_filter(array_map(fn($x) => Headquarters::slug((string) $x), (array) ($a[$key] ?? [])), 'strlen')));
    $old = ['read_report' => ['read_topic', 'read_github'], 'read_board' => ['read_topic', 'read_github'], 'write_board' => 'write_topic', 'delete_card' => 'delete_topic', 'write_post' => 'write_topic',
      'revise_post' => 'revise_topic', 'set_post_state' => 'set_topic_state', 'delete_post' => 'delete_topic',
      'write_platform' => 'write_plugin', 'delete_platform' => 'delete_plugin',
      'other_desks' => ['desk_list_others', 'desk_read_others', 'desk_write_others', 'desk_delete_others']]; // renamed tools keep their grant
    $tools = array_values(array_unique(array_intersect(array_merge([], ...array_map(fn($t) => (array) ($old[$t = str_replace('-', '_', $t)] ?? $t), $list('tools'))), array_keys(self::TOOLS))));
    return [
      'role' => $role,
      'tools' => $tools,
      'platforms' => Role::get($role)['plugins'] ?? [], // the plugins live on the Role now (read here for the callers)
      'note' => Headquarters::cut(trim((string) ($a['note'] ?? '')), 300),
      'updatedAt' => (string) ($a['updatedAt'] ?? ''),
    ];
  }

  /** The access of one role (empty when it has none). */
  public static function of(string $role): array
  {
    $role = Role::key($role);
    return self::normalize($role, self::read()[$role] ?? []);
  }

  /** Every entry, with the role name. */
  public static function all(): array
  {
    $list = [];
    foreach (self::read() as $role => $a) {
      $r = Role::get((string) $role);
      $list[] = self::normalize((string) $role, (array) $a) + ['roleName' => $r['name'] ?? $role, 'roleExists' => (bool) $r];
    }
    usort($list, fn($a, $b) => strcmp($a['roleName'], $b['roleName']));
    return $list;
  }

  public static function allows(string $role, string $tool): bool
  {
    return in_array($tool, self::of($role)['tools'], true);
  }

  /** The plugins an older Access kept for a role ("platforms", once "scopes"): the Role reads them until it is saved. */
  public static function legacyPlugins(string $id, string $slug = ''): array
  {
    $data = self::read();
    $a = $data[$id] ?? ($slug !== '' ? ($data[$slug] ?? []) : []);
    return (array) ($a['platforms'] ?? $a['scopes'] ?? []);
  }

  /** Create or update the entry of a role {role, tools, note} (its plugins are on the Role). Returns [access, errors]. */
  public static function save(array $in): array
  {
    $role = Role::key((string) ($in['role'] ?? ''));
    if (!Role::get($role)) {
      return [null, ['Pick a role.']];
    }
    $data = self::read();
    $was = isset($data[$role]) ? self::normalize($role, $data[$role]) : null;
    $a = self::normalize($role, $in);
    $a['updatedAt'] = date('c');
    // an old "platforms" list stays (the Role reads it until the role is saved with its plugins)
    $data[$role] = ['tools' => $a['tools'], 'note' => $a['note'], 'updatedAt' => $a['updatedAt']] + array_intersect_key($data[$role] ?? [], ['platforms' => 1, 'scopes' => 1]);
    Headquarters::put(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    Activity::add($was ? 'changed' : 'created', 'access', $role, Role::get($role)['name'] ?? $role, $was ?? [], $a);
    return [$a, []];
  }

  public static function delete(string $role): bool
  {
    $role = Role::key($role);
    $data = self::read();
    if (!isset($data[$role])) {
      return false;
    }
    Activity::add('deleted', 'access', $role, Role::get($role)['name'] ?? $role, self::normalize($role, $data[$role]));
    unset($data[$role]);
    Headquarters::put(self::file(), json_encode($data ?: new \stdClass(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    return true;
  }
}
