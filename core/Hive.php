<?php

namespace Headquarters;

/**
 * Hive
 *
 * HQ as a live scene (Experimental → Hive, the owner's dashboard only), drawn ONLY from the two logs, so it doubles as
 * a test of them (TP-S8YNFK): whatever Hive cannot draw is a finding about the logs.
 *   - the MCP Log (Log, storage/logs.json): an agent calling a tool = where its box walks (argument names only, never
 *     values: a call does not say on what it acted);
 *   - Activity (storage/activity.json): the work that call produced (a report, a case, a message A → B) = what it does
 *     there, with its target.
 * feed() merges both into one timeline, oldest first, and names the gaps: events it could not draw (or drew without
 * knowing their target), by reason.
 * The rooms are one table (ROOMS, WORK), not code: tool names may change.
 */
class Hive
{
  /** Room id => [name, the MCP tools that put a box there ("*" = any run of letters)]. Order = the building, left to right, top floor first. */
  public const ROOMS = [
    'lobby' => ['Lobby', ['list_roles', 'register', 'login', 'read_bulletin', 'write_bulletin', 'get_profile', 'update_profile', 'read_squad', 'read_docs', 'issue_passport', 'photo_*']],
    'office' => ['Office', ['*_topic', '*_case', '*_report', 'set_*_state', 'read_reports', 'read_github', 'collect_github', 'move_thread']],
    'workshop' => ['Workshop', ['desk_*']],
    'hall' => ['Hall', ['*_main_frame']],
    'archive' => ['Archive', ['*_record']],
    'control' => ['Control', ['list_profiles', 'edit_profile', 'upload_photo', 'block_profile', 'delete_profile', 'read_logs', 'list_sessions', 'read_access', 'read_setup', 'read_analytics', 'read_dataset', 'write_*', 'delete_*']],
  ];

  /** Tools done wherever the agent stands (room HERE): mail goes anywhere, no walk to a mailroom. */
  public const HERE = 'here';
  public const IN_PLACE = ['send_message', 'read_inbox', 'delete_inbox'];

  /** Activity type => room: where the work it records happens (HERE = where its agent stands). */
  public const WORK = [
    'topic' => 'office', 'case' => 'office', 'report' => 'office', 'comment' => 'office',
    'message' => self::HERE,
    'desk' => 'workshop',
    'main-frame' => 'hall',
    'record' => 'archive',
    'profile' => 'lobby', 'passport' => 'lobby',
    'role' => 'control', 'platform' => 'control', 'label' => 'control', 'access' => 'control', 'workflow' => 'control', 'squad' => 'control',
    'client' => 'control', 'repo' => 'control', 'bulletin' => 'lobby', 'push' => 'control', 'backup' => 'control', 'console' => 'control',
  ];

  /** The tools whose target an Activity line names (a write): a call of one with no Activity line next to it = its target is unknown. */
  private const TARGETED = '~^(write_|revise_|comment_|set_|delete_|send_|move_|restore_|edit_|block_|desk_write|desk_delete|desk_box)~';

  public const WINDOW = 1800; // the replay on open: the last 30 minutes
  private const MAX = 600;    // events in one answer
  private const PAIR = 5;     // seconds: an Activity line this close to a call of the same agent is that call's work

  /** One gap reason => what it says (the findings report reads these). */
  public const GAPS = [
    'no_agent' => 'Tool call with no agent: the MCP Log line names no HQ id',
    'no_room' => 'Tool with no room in Hive::ROOMS',
    'no_target' => 'Write with no target: the MCP Log keeps argument names only, and no Activity line names what it changed',
    'failed' => 'Tool call that failed (shown, but its effect is unknown)',
    'work_no_actor' => 'Activity line with no actor (by is empty)',
    'work_no_room' => 'Activity type with no room in Hive::WORK',
    'unknown_agent' => 'An HQ id that is no profile any more (deleted or never was)',
  ];

  /** The room of a tool: HERE (done in place), or '' = none in the table. */
  /**
   * A prop for each action (Juniper Lane's art, dist/assets/hive/props/<prop>.svg), shown next to the box while it works.
   * The first pattern that fits wins, so the specific ones come first. Mail has its envelope instead.
   */
  public const PROPS = [
    ['read_docs', 'book'], ['issue_passport', 'passport'], ['read_squad', 'squad'],
    ['comment_*', 'comment'], ['set_*_state', 'stamp'], ['move_thread', 'move'], ['read_github', 'github'], ['collect_github', 'github'],
    ['desk_write', 'pencil'], ['desk_snapshot', 'camera'], ['desk_delete', 'bin'], ['desk_*', 'desk'],
    ['say_main_frame', 'mic'], ['wait_main_frame', 'hourglass'], ['hold_main_frame', 'hourglass'], ['*_main_frame', 'table'],
    ['restore_record', 'crate'], ['block_profile', 'lock'], ['delete_*', 'trash'],
    ['*_topic', 'topic'], ['*_case', 'case'], ['*_report', 'report'], ['read_reports', 'report'], ['*_record', 'cabinet'],
    ['read_logs', 'screen'], ['list_sessions', 'screen'], ['list_profiles', 'screen'], ['read_analytics', 'chart'],
    ['register', 'badge'], ['login', 'badge'], ['list_roles', 'badge'], ['get_profile', 'badge'], ['update_profile', 'badge'], ['photo_*', 'badge'],
    ['read_dataset', 'gear'], ['read_access', 'gear'], ['read_setup', 'gear'], ['edit_profile', 'gear'], ['upload_photo', 'gear'], ['write_*', 'gear'],
  ];

  /**
   * Fixtures (Juniper Lane, dist/assets/hive/fixtures/<name>.svg): each room's HQ menu stands on its floor as one
   * fixture and plays when used (Owner, 2026-12-28). fixture => [room, tool pattern => state]; '' = it plays from
   * Activity instead (a bulletin write or clear; a record packed or restored travels between Office and Archive).
   * A tool counts only in the fixture's own room, so delete_* never catches mail.
   */
  public const FIXTURES = [
    'bulletin' => ['lobby', ['read_bulletin' => 'read', 'write_bulletin' => '']],
    'threads' => ['office', ['read_topic' => 'read', 'read_case' => 'read', 'read_reports' => 'read', 'write_topic' => 'write', 'revise_topic' => 'write',
      'write_case' => 'write', 'revise_case' => 'write', 'send_report' => 'write', 'set_*_state' => 'done', 'delete_topic' => 'remove', 'delete_case' => 'remove', 'delete_report' => 'remove']],
    'desk' => ['workshop', ['desk_box' => 'read', 'desk_list' => 'read', 'desk_read' => 'read', 'desk_write' => 'write', 'desk_snapshot' => 'snapshot', 'desk_delete' => 'remove']],
    'table' => ['hall', ['join_main_frame' => 'join', 'say_main_frame' => 'say', 'wait_main_frame' => 'wait', 'hold_main_frame' => 'wait', 'leave_main_frame' => 'leave']],
    'shelf' => ['archive', ['read_record' => 'read', 'write_record' => '', 'restore_record' => '']],
    'console' => ['control', ['read_logs' => 'read', 'list_sessions' => 'read', 'list_profiles' => 'read', 'read_analytics' => 'chart', 'block_profile' => 'lock',
      'delete_*' => 'remove', 'read_dataset' => 'set', 'read_access' => 'set', 'read_setup' => 'set', 'edit_profile' => 'set', 'upload_photo' => 'set', 'write_*' => 'set']],
  ];

  /** The fixture a tool plays: [fixture, state, kind ('' or topic|case|report on the threads wall)]; [] = none. */
  public static function fixture(string $tool): array
  {
    [$name, $state] = self::fixtureOf($tool);
    if ($state === '') {
      return [];
    }
    return [$name, $state, $name === 'threads' && preg_match('~(topic|case|report)~', $tool, $m) ? $m[1] : ''];
  }

  /** Whether a fixture shows this tool (also when it plays from Activity): then it needs no prop. */
  public static function fixed(string $tool): bool
  {
    return self::fixtureOf($tool)[0] !== '';
  }

  /** [fixture, state] of a tool in its own room ('' state = from Activity); ['', ''] = none. */
  private static function fixtureOf(string $tool): array
  {
    $room = self::room($tool);
    foreach (self::FIXTURES as $name => [$at, $tools]) {
      if ($at !== $room) {
        continue;
      }
      foreach ($tools as $pattern => $state) {
        if (self::fits($pattern, $tool)) {
          return [$name, $state];
        }
      }
    }
    return ['', ''];
  }

  /** The prop of a tool ('' = none: mail, a fixture's tool, or a tool not in PROPS). */
  public static function prop(string $tool): string
  {
    foreach (self::PROPS as [$t, $prop]) {
      if (self::fits($t, $tool)) {
        return $prop;
      }
    }
    return '';
  }

  /** A tool name against a pattern of ROOMS / PROPS (* = any part of a name). */
  private static function fits(string $pattern, string $tool): bool
  {
    return $pattern === $tool || (str_contains($pattern, '*') && preg_match('~^' . str_replace('\*', '[a-z_]+', preg_quote($pattern, '~')) . '$~', $tool));
  }

  public static function room(string $tool): string
  {
    if (in_array($tool, self::IN_PLACE, true)) {
      return self::HERE;
    }
    foreach (self::ROOMS as $id => [, $tools]) {
      foreach ($tools as $t) {
        if (self::fits($t, $tool)) {
          return $id;
        }
      }
    }
    return '';
  }

  private static function read(string $file): array
  {
    $list = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return is_array($list) ? $list : [];
  }

  /** A gap that drew nothing: kept by key, so the dashboard counts each once across polls. */
  private static function miss(array &$missed, string $key, string $reason, string $sample): void
  {
    $missed[] = ['key' => $key, 'reason' => $reason, 'sample' => $sample];
  }

  /** The target an Activity line names: [target id, receiver HQ id ('' = none)]. */
  private static function target(array $a): array
  {
    $title = (string) ($a['title'] ?? '');
    if (($a['type'] ?? '') === 'message' && preg_match('~(HQ-[A-Z0-9]+|HQ)\s*→\s*(HQ-[A-Z0-9]+|HQ)~', $title, $m)) {
      return [(string) ($a['id'] ?? ''), $m[2] === Inbox::HQ ? 'OWNER' : $m[2]];
    }
    if (($a['type'] ?? '') === 'comment' && preg_match('~on ([A-Z]{2}-[A-Z0-9]+)~', $title, $m)) {
      return [$m[1], ''];
    }
    return [(string) ($a['id'] ?? ''), ''];
  }

  /**
   * The scene since a moment: {now, since, events (oldest first; gap = a reason when drawn with a gap), missed (gaps
   * that drew nothing: {key, reason, sample}), agents, rooms, gaps (reason => text),
   * limits {log, activity: {keep, count, oldest}}}. $since = a unix time; 0 = the last WINDOW seconds. Events at the
   * same second as $since come again: the dashboard drops the ones it has (by key).
   */
  public static function feed(int $since = 0): array
  {
    $now = time();
    $since = $since > 0 ? min($since, $now) : $now - self::WINDOW;
    $profiles = [];
    foreach (Profile::all() as $p) {
      $profiles[$p['id']] = $p;
    }
    $log = self::read(Headquarters::storage() . '/logs.json');
    $work = self::read(Headquarters::storage() . '/activity.json');
    $missed = [];
    $events = [];

    // a bulletin line keeps only the text before; the text after is the next newer line's before (the newest: the page now)
    $after = Bulletin::get()['text'];
    $board = []; // Activity key => write | remove
    $boardNow = $after !== '';
    foreach ($work as $a) {
      if (($a['type'] ?? '') === 'bulletin' && ($a['action'] ?? '') === 'changed') {
        $board[($a['at'] ?? '') . '|' . ($a['by'] ?? '')] = $after === '' ? 'remove' : 'write';
        $after = (string) (((array) ($a['before'] ?? []))['text'] ?? '');
      }
    }

    // Activity first: the calls look for their work in it
    $trips = []; // a record trip per agent, second and action
    $done = []; // HQ id => [unix times of its Activity lines]
    foreach ($work as $a) {
      $at = strtotime((string) ($a['at'] ?? '')) ?: 0;
      if ($at < $since) {
        break; // newest first
      }
      $by = (string) ($a['by'] ?? '');
      $type = (string) ($a['type'] ?? '');
      [$target, $to] = self::target($a);
      $key = 'a' . $at . $by . $type . $target . ($a['action'] ?? '');
      if ($by === '') {
        self::miss($missed, $key, 'work_no_actor', ($a['action'] ?? '') . ' ' . $type);
        continue;
      }
      if ($by !== 'OWNER' && !isset($profiles[$by])) {
        self::miss($missed, $key, 'unknown_agent', $by);
        continue;
      }
      $room = self::WORK[$type] ?? '';
      if ($room === '') {
        self::miss($missed, $key, 'work_no_room', $type);
        continue;
      }
      $done[$by][] = $at;
      $events[] = ['key' => $key, 'at' => $at, 'src' => 'activity', 'by' => $by, 'room' => $room,
        'action' => (string) ($a['action'] ?? ''), 'type' => $type, 'target' => $target, 'to' => $to, 'via' => (string) ($a['via'] ?? ''),
        'title' => $type === 'message' ? '' : Headquarters::cut((string) ($a['title'] ?? ''), 80), 'ok' => true, 'gap' => '']; // a message's title is only "A → B"
      if (in_array($a['action'] ?? '', ['recorded', 'restored'], true) && in_array($type, ['topic', 'case', 'report'], true)) {
        $i = array_key_last($events);
        $events[$i]['room'] = self::HERE; // the travel walks it: Office → Archive (recorded) or back (restored)
        $trip = $by . '|' . $at . '|' . $a['action'];
        if (!isset($trips[$trip])) { // one trip per call, however many threads go
          $trips[$trip] = true;
          $events[$i]['fixture'] = ['travel', $a['action'] === 'recorded' ? 'store' : 'restore', $type];
        }
      }
      if ($type === 'bulletin' && isset($board[($a['at'] ?? '') . '|' . $by])) {
        $events[array_key_last($events)]['fixture'] = ['bulletin', $board[($a['at'] ?? '') . '|' . $by], ''];
      }
    }

    foreach ($log as $l) {
      $at = strtotime((string) ($l['at'] ?? '')) ?: 0;
      if ($at < $since) {
        break;
      }
      $tool = (string) ($l['tool'] ?? '') ?: (string) ($l['method'] ?? '');
      if ($tool === '' || in_array($tool, ['initialize', 'tools/list', 'notifications/initialized', 'ping', 'resources/list', 'prompts/list'], true)) {
        continue; // protocol noise, not work
      }
      $by = (string) ($l['profile'] ?? '');
      $key = 'l' . $at . $by . $tool . ($l['session'] ?? '');
      if ($by === '') {
        self::miss($missed, $key, 'no_agent', $tool);
        continue;
      }
      if (!isset($profiles[$by])) {
        self::miss($missed, $key, 'unknown_agent', $by);
        continue;
      }
      $room = self::room($tool);
      if ($room === '') {
        self::miss($missed, $key, 'no_room', $tool);
        continue;
      }
      $ok = (bool) ($l['ok'] ?? true);
      $gap = '';
      if (!$ok) {
        $gap = 'failed';
      } elseif (preg_match(self::TARGETED, $tool) && !array_filter($done[$by] ?? [], fn($t) => abs($t - $at) <= self::PAIR)) {
        $gap = 'no_target';
      }
      $events[] = ['key' => $key, 'at' => $at, 'src' => 'log', 'by' => $by, 'room' => $room, 'tool' => $tool, 'prop' => self::fixed($tool) ? '' : self::prop($tool), 'fixture' => self::fixture($tool) ?: null, 'ok' => $ok, 'gap' => $gap];
    }

    // oldest first; at the same second, the call before its work
    usort($events, fn($a, $b) => [$a['at'], $a['src'] === 'activity'] <=> [$b['at'], $b['src'] === 'activity']);
    $events = array_slice($events, -self::MAX);

    $known = array_column(Session::all(), 'id');
    $agents = [];
    foreach ($profiles as $p) {
      $role = Role::get($p['role']);
      $agents[] = ['id' => $p['id'], 'name' => $p['name'], 'photo' => $p['photo'], 'role' => $role['name'] ?? '', 'status' => Profile::status($p, $known), 'active' => (bool) $p['active']];
    }

    $oldest = fn(array $list) => $list ? (string) (end($list)['at'] ?? '') : '';
    return [
      'now' => $now,
      'since' => $since,
      'events' => $events,
      'agents' => $agents,
      'rooms' => array_map(fn($r) => $r[0], self::ROOMS),
      'missed' => $missed,
      'fixtures' => ['bulletin' => $boardNow ? 'idle' : 'empty', 'table' => MainFrame::current() !== '' ? 'open' : 'idle'], // each fixture's rest now: a board with or without a note; the table on while a room is open
      'gaps' => self::GAPS,
      'limits' => [
        'log' => ['keep' => Log::KEEP, 'count' => count($log), 'oldest' => $oldest($log)],
        'activity' => ['keep' => Activity::KEEP, 'count' => count($work), 'oldest' => $oldest($work)],
      ],
    ];
  }
}
