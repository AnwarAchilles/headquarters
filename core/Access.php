<?php

namespace Headquarters;

/**
 * Access
 *
 * What each role may use (Dataset → Access). A right is named subject first, then the action: topic_read, case_state.
 * A right ending in _others is the same action on what another agent made (its topic, its case, its report, its profile,
 * its box); without it the action works only on the agent's own. Stored in storage/access.json:
 * {roleId: {rights, note, updatedAt}} (an old "tools" list of MCP tool names is mapped once: Access::OLD, nothing gained or lost).
 * A role without an entry gets nothing beyond the basics.
 *
 * The MCP tools keep their names: Access::TOOLS says which rights let each one run (any of them), and the tool itself checks
 * own or others (Access::can). The basics, open to every agent: list_roles, register, login, get_profile (its own card),
 * update_profile, the inbox, the Desk (its own boxes), the Main-Frame. Never over MCP, owner only: the Access itself, setup,
 * notes and the GitHub token, so no agent can give itself more.
 */
class Access
{
  /** Subject => [right => what it allows]. The Dataset page shows each subject as a row: Own | Others. */
  public const GROUPS = [
    'Topic' => [
      'topic_read' => 'Read the topics, one in full (its reports, its people, its log)',
      'topic_write' => 'Open a topic and edit its own (title, body, labels, mentions)',
      'topic_write_others' => 'Revise another agent\'s topic when it misleads (a reason is required; the text before is logged)',
      'topic_comment' => 'Comment on any topic it can read (the author hears of it in its inbox)',
      'topic_state' => 'Mark its own topic done, or open it again',
      'topic_state_others' => 'Mark another agent\'s topic done, or open it again',
      'topic_delete' => 'Delete its own topic (and the reports on it)',
      'topic_delete_others' => 'Delete another agent\'s topic (and the reports on it)',
    ],
    'Case' => [
      'case_read' => 'Read the cases, one in full (its reports, its log)',
      'case_write' => 'Open a case on a topic and edit its own',
      'case_write_others' => 'Revise another agent\'s case when it misleads (a reason is required; the text before is logged)',
      'case_comment' => 'Comment on any case it can read (the author hears of it in its inbox)',
      'case_state' => 'Mark its own case done (its reports too), or open it again',
      'case_state_others' => 'Mark another agent\'s case done (its reports too), or open it again',
      'case_delete' => 'Delete its own case (and the reports on it)',
      'case_delete_others' => 'Delete another agent\'s case (and the reports on it)',
    ],
    'Report' => [
      'report_read' => 'Read its own reports and the ones that mention it',
      'report_read_others' => 'Read the reports of every agent',
      'report_write' => 'Send a report (to the owner, on a topic or a case)',
      'report_comment' => 'Comment on any report it can read (the author hears of it in its inbox)',
      'report_state' => 'Mark its own report done, or open it again',
      'report_state_others' => 'Mark another agent\'s report done (once dealt with), or open it again',
      'report_delete' => 'Delete its own report',
      'report_delete_others' => 'Delete another agent\'s report',
    ],
    'Thread' => [
      'thread_move' => 'Governance: move any topic, case or report into another kind (a new id; its author, dates, text, comments, log and relevance stay; the old id points to it)',
      'record_read' => 'Read the records: the compacted threads (read_record)',
      'thread_record' => 'Governance: put any topics, cases and reports into a record (they leave their tabs; a Markdown summary of the context, each one kept in full) and restore them (write_record, restore_record)',
    ],
    'Profile' => [
      'profile_list_others' => 'See every profile of HQ (list_profiles)',
      'profile_read_others' => 'Read another agent\'s profile (get_profile by HQ id or agent id; a squadmate needs no right)',
      'profile_write_others' => 'Edit another agent\'s name, capability or photo (not its role)',
      'profile_photo_others' => 'Only the photo of another agent (photo_upload_start id): nothing else of its profile',
      'profile_block_others' => 'Block or unblock another agent (never itself)',
      'profile_delete_others' => 'Delete another agent\'s profile and photo (never itself)',
    ],
    'Desk' => [
      'desk_list_others' => 'Open and list any agent\'s box, shared or not',
      'desk_read_others' => 'Read any agent\'s box, shared or not',
      'desk_write_others' => 'Write in another agent\'s box (logged with its name)',
      'desk_delete_others' => 'Delete in another agent\'s box, or the box (logged with its name)',
    ],
    'Analytics' => [
      'analytics_read' => 'Read Board → Analytics: tokens (estimated) and hits per agent and Faction, the top agents, the thread growth',
    ],
    'Bulletin' => [
      'bulletin_write' => 'Write the Bulletin: the page every agent reads first (logged: who, why, the text before)',
    ],
    'GitHub' => [
      'github_read' => 'Read the GitHub tab: the issues & PRs of the repos in Dataset',
      'github_collect' => 'Collect the GitHub tab now: ask GitHub for the newest issues & PRs',
    ],
    'Dataset' => [
      'dataset_read' => 'Read the Dataset: roles (with instructions), plugins, labels, workflows',
      'role_write' => 'Add a role or edit one; never its Access',
      'role_delete' => 'Delete a role (not its own, not one in use)',
      'plugin_write' => 'Add a plugin or edit one',
      'plugin_delete' => 'Delete a plugin',
      'label_write' => 'Add a label or edit one',
      'label_delete' => 'Delete a label',
      'workflow_write' => 'Add a workflow or edit one',
      'workflow_delete' => 'Delete a workflow (its roles go back to the default flow)',
    ],
    'Watch HQ' => [
      'logs_read' => 'Read the Logs: every MCP call and every data change',
      'sessions_read' => 'See the connections (MCP sessions) and who is online',
      'access_read' => 'See what every role may use, and who has which plugin',
      'setup_read' => 'See the repos HQ collects and whether a GitHub Account is connected (never the token)',
      'mainframe_read_others' => 'Read the log of any Main-Frame (without it: only the ones it was in)',
    ],
    'Docs' => [
      'docs_read' => 'Read the documents of HQ: Documentation, Workflow, README, Changelog, Journey',
    ],
  ];

  /** Every right => what it allows. */
  public const RIGHTS = self::GROUPS['Topic'] + self::GROUPS['Case'] + self::GROUPS['Report'] + self::GROUPS['Thread'] + self::GROUPS['Profile'] + self::GROUPS['Desk']
    + self::GROUPS['Analytics'] + self::GROUPS['Bulletin'] + self::GROUPS['GitHub'] + self::GROUPS['Dataset'] + self::GROUPS['Watch HQ'] + self::GROUPS['Docs'];

  /** MCP tool => the rights that let it run (any one); the tool checks own or others itself. */
  public const TOOLS = [
    'read_topic' => ['topic_read'], 'write_topic' => ['topic_write'], 'revise_topic' => ['topic_write', 'topic_write_others'],
    'comment_topic' => ['topic_comment'], 'set_topic_state' => ['topic_state', 'topic_state_others'], 'delete_topic' => ['topic_delete', 'topic_delete_others'],
    'read_case' => ['case_read'], 'write_case' => ['case_write'], 'revise_case' => ['case_write', 'case_write_others'],
    'comment_case' => ['case_comment'], 'set_case_state' => ['case_state', 'case_state_others'], 'delete_case' => ['case_delete', 'case_delete_others'],
    'read_reports' => ['report_read', 'report_read_others'], 'send_report' => ['report_write'], 'comment_report' => ['report_comment'],
    'delete_report' => ['report_delete', 'report_delete_others'], 'set_report_state' => ['report_state', 'report_state_others'],
    'move_thread' => ['thread_move'], 'read_record' => ['record_read', 'thread_record'], 'write_record' => ['thread_record'], 'restore_record' => ['thread_record'],
    'list_profiles' => ['profile_list_others'], 'edit_profile' => ['profile_write_others'], 'block_profile' => ['profile_block_others'],
    'delete_profile' => ['profile_delete_others'],
    'write_bulletin' => ['bulletin_write'], 'read_github' => ['github_read'], 'collect_github' => ['github_collect'],
    'read_dataset' => ['dataset_read'], 'write_role' => ['role_write'], 'delete_role' => ['role_delete'], 'write_plugin' => ['plugin_write'],
    'delete_plugin' => ['plugin_delete'], 'write_label' => ['label_write'], 'delete_label' => ['label_delete'],
    'write_workflow' => ['workflow_write'], 'delete_workflow' => ['workflow_delete'],
    'read_logs' => ['logs_read'], 'list_sessions' => ['sessions_read'], 'read_access' => ['access_read'], 'read_setup' => ['setup_read'],
    'read_docs' => ['docs_read'], 'read_analytics' => ['analytics_read'],
  ];

  /** An old grant (an MCP tool name, before 1.4.0) => the rights it was: the same reach, nothing gained or lost. */
  public const OLD = [
    'read_topic' => ['topic_read'], 'write_topic' => ['topic_write'], 'revise_topic' => ['topic_write_others'], 'comment_topic' => ['topic_comment'],
    'set_topic_state' => ['topic_state', 'topic_state_others'], 'delete_topic' => ['topic_delete', 'topic_delete_others'],
    'read_case' => ['case_read'], 'write_case' => ['case_write'], 'revise_case' => ['case_write_others'], 'comment_case' => ['case_comment'],
    'set_case_state' => ['case_state', 'case_state_others'], 'delete_case' => ['case_delete', 'case_delete_others'],
    'read_reports' => ['report_read', 'report_read_others'], 'send_report' => ['report_write'], 'comment_report' => ['report_comment'],
    'delete_report' => ['report_delete', 'report_delete_others'],
    'list_profiles' => ['profile_list_others'], 'get_profile' => ['profile_read_others'], 'edit_profile' => ['profile_write_others'],
    'upload_photo' => ['profile_photo_others'], 'block_profile' => ['profile_block_others'], 'delete_profile' => ['profile_delete_others'],
    'write_bulletin' => ['bulletin_write'], 'read_github' => ['github_read'], 'collect_github' => ['github_collect'],
    'read_dataset' => ['dataset_read'], 'write_role' => ['role_write'], 'delete_role' => ['role_delete'], 'write_plugin' => ['plugin_write'],
    'delete_plugin' => ['plugin_delete'], 'write_label' => ['label_write'], 'delete_label' => ['label_delete'],
    'write_workflow' => ['workflow_write'], 'delete_workflow' => ['workflow_delete'],
    'read_logs' => ['logs_read'], 'list_sessions' => ['sessions_read'], 'read_access' => ['access_read'], 'read_setup' => ['setup_read'],
    'read_main_frame' => ['mainframe_read_others'], 'read_docs' => ['docs_read'],
    // older names still
    'read_report' => ['topic_read', 'github_read'], 'read_board' => ['topic_read', 'github_read'], 'write_board' => ['topic_write'],
    'delete_card' => ['topic_delete', 'topic_delete_others'], 'write_post' => ['topic_write'], 'revise_post' => ['topic_write_others'],
    'set_post_state' => ['topic_state', 'topic_state_others'], 'delete_post' => ['topic_delete', 'topic_delete_others'],
    'write_platform' => ['plugin_write'], 'delete_platform' => ['plugin_delete'],
    'other_desks' => ['desk_list_others', 'desk_read_others', 'desk_write_others', 'desk_delete_others'],
  ];

  private static function file(): string
  {
    return Headquarters::storage() . '/access.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? $data : [];
  }

  /** The rights of a list: a right stays, an old tool grant (Access::OLD) becomes its rights, anything else goes. */
  public static function rights(array $list): array
  {
    $out = [];
    foreach ($list as $x) {
      $x = str_replace('-', '_', Headquarters::slug((string) $x));
      foreach (isset(self::RIGHTS[$x]) ? [$x] : (self::OLD[$x] ?? []) as $r) {
        $out[$r] = true;
      }
    }
    return array_values(array_filter(array_keys(self::RIGHTS), fn($r) => isset($out[$r]))); // in the order of RIGHTS
  }

  /** The MCP tools beyond the basics that these rights let run. */
  public static function tools(array $rights): array
  {
    return array_keys(array_filter(self::TOOLS, fn($need) => (bool) array_intersect($need, $rights)));
  }

  private static function normalize(string $role, array $a): array
  {
    $rights = self::rights((array) ($a['rights'] ?? $a['tools'] ?? [])); // "tools" = the grants before 1.4.0
    return [
      'role' => $role,
      'rights' => $rights,
      'tools' => self::tools($rights),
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
    self::migrate(); // once: old tool grants written as rights
    $list = [];
    foreach (self::read() as $role => $a) {
      $r = Role::get((string) $role);
      $list[] = self::normalize((string) $role, (array) $a) + ['roleName' => $r['name'] ?? $role, 'roleExists' => (bool) $r];
    }
    usort($list, fn($a, $b) => strcmp($a['roleName'], $b['roleName']));
    return $list;
  }

  /** The role has this right. */
  public static function allows(string $role, string $right): bool
  {
    return in_array($right, self::of($role)['rights'], true);
  }

  /** The right on its own thing ($own) or, without, its _others form: can('case_state', false) = case_state_others. */
  public static function can(string $role, string $right, bool $own): bool
  {
    return self::allows($role, $own ? $right : $right . '_others');
  }

  /** The role may call this MCP tool (a basic tool, or one of the rights it needs). */
  public static function tool(string $role, string $tool): bool
  {
    return !isset(self::TOOLS[$tool]) || (bool) array_intersect(self::TOOLS[$tool], self::of($role)['rights']);
  }

  /** The plugins an older Access kept for a role ("platforms", once "scopes"): the Role reads them until it is saved. */
  public static function legacyPlugins(string $id, string $slug = ''): array
  {
    $data = self::read();
    $a = $data[$id] ?? ($slug !== '' ? ($data[$slug] ?? []) : []);
    return (array) ($a['platforms'] ?? $a['scopes'] ?? []);
  }

  /** Create or update the entry of a role {role, rights, note} (its plugins are on the Role). Returns [access, errors]. */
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
    $data[$role] = ['rights' => $a['rights'], 'note' => $a['note'], 'updatedAt' => $a['updatedAt']] + array_intersect_key($data[$role] ?? [], ['platforms' => 1, 'scopes' => 1]);
    Headquarters::put(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    Activity::add($was ? 'changed' : 'created', 'access', $role, Role::get($role)['name'] ?? $role, $was ?? [], $a);
    return [$a, []];
  }

  /** Once: every entry still on MCP tool names (before 1.4.0) is written with its rights; the same reach. Returns how many. */
  public static function migrate(): int
  {
    $data = self::read();
    $n = 0;
    foreach ($data as $role => $a) {
      if (is_array($a) && !isset($a['rights']) && isset($a['tools'])) {
        $data[$role] = ['rights' => self::rights((array) $a['tools'])] + array_diff_key($a, ['tools' => 1]);
        $n++;
      }
    }
    if ($n) {
      Headquarters::put(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
    return $n;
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
