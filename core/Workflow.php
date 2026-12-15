<?php

namespace Headquarters;

/**
 * Workflow
 *
 * Master data (Dataset page, under Access): how a role works, step by step. {id WF-XXXXXX (made by HQ), name, description,
 * roles [role ids: one workflow per role], steps [{tool (an HQ tool, or '' = work outside HQ), required, note}]}.
 * A step's tool must be a basic tool or one every role of the workflow has in Access.
 * The agent reads it on its card ("## Workflow", instead of the default Tools::FLOW); HQ cannot force it, it reminds:
 * a tool answer names the required steps before it that the agent has not done yet (Workflow::reminder, from the MCP log).
 * Stored in storage/workflows.json: [{id, name, description, roles, steps, createdAt, updatedAt}]
 */
class Workflow
{
  /** The tools every registered agent has (no Access needed). */
  public const BASIC = ['get_profile', 'update_profile', 'read_inbox', 'delete_inbox', 'send_message', 'read_squad', 'photo_upload_start', 'photo_upload_chunk', 'photo_upload_finish', 'photo_upload_url', 'join_main_frame', 'say_main_frame', 'wait_main_frame', 'hold_main_frame', 'leave_main_frame', 'issue_passport', 'read_bulletin', 'desk_box', 'desk_list', 'desk_read', 'desk_write', 'desk_delete'];

  private static function file(): string
  {
    return Headquarters::storage() . '/workflows.json';
  }

  private static function read(): array
  {
    $data = is_file(self::file()) ? json_decode((string) file_get_contents(self::file()), true) : null;
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  private static function write(array $list): void
  {
    Headquarters::put(self::file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  private static function newId(array $taken): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'WF-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return $id;
  }

  /** Every tool a step may name. */
  public static function tools(): array
  {
    return array_values(array_unique(array_merge(self::BASIC, array_filter(array_keys(Access::TOOLS), fn($t) => !str_ends_with($t, '_others'))))); // desk_*_others: a right, not a tool
  }

  private static function normalize(array $w): array
  {
    $steps = [];
    foreach (is_array($w['steps'] ?? null) ? $w['steps'] : [] as $s) {
      if (!is_array($s)) {
        continue;
      }
      $tool = trim((string) ($s['tool'] ?? ''));
      $note = Headquarters::cut(trim((string) ($s['note'] ?? '')), 300);
      if ($tool === '' && $note === '') {
        continue; // an empty row
      }
      $steps[] = ['tool' => $tool, 'required' => filter_var($s['required'] ?? false, FILTER_VALIDATE_BOOLEAN), 'note' => $note];
    }
    return [
      'id' => strtoupper(trim((string) ($w['id'] ?? ''))),
      'name' => Headquarters::cut(trim((string) ($w['name'] ?? '')), 60),
      'description' => Headquarters::cut(trim((string) ($w['description'] ?? '')), 500),
      'roles' => array_values(array_unique(array_filter(array_map(fn($r) => Role::key((string) $r), is_array($w['roles'] ?? null) ? $w['roles'] : []), 'strlen'))),
      'steps' => array_slice($steps, 0, 20),
      'createdAt' => (string) ($w['createdAt'] ?? ''),
      'updatedAt' => (string) ($w['updatedAt'] ?? ''),
    ];
  }

  public static function all(): array
  {
    $list = array_map([self::class, 'normalize'], self::read());
    usort($list, fn($a, $b) => strcmp($a['createdAt'], $b['createdAt']));
    return $list;
  }

  public static function get(string $id): ?array
  {
    foreach (self::all() as $w) {
      if ($w['id'] === strtoupper(trim($id))) {
        return $w;
      }
    }
    return null;
  }

  /** The workflow of a role, or null (then the agent follows the default Tools::FLOW). */
  public static function of(string $role): ?array
  {
    $role = Role::key($role);
    foreach (self::all() as $w) {
      if (in_array($role, $w['roles'], true)) {
        return $w;
      }
    }
    return null;
  }

  /** Create (no id) or update (id) {name, description, roles, steps}. Returns [workflow, errors]. */
  public static function save(array $in): array
  {
    $list = self::read();
    $id = strtoupper(trim((string) ($in['id'] ?? '')));
    $index = null;
    foreach ($list as $i => $w) {
      if ($id !== '' && strtoupper((string) ($w['id'] ?? '')) === $id) {
        $index = $i;
      }
    }
    if ($id !== '' && $index === null) {
      return [null, ['Workflow not found.']];
    }
    $old = $index !== null ? self::normalize($list[$index]) : [];
    $w = self::normalize(array_merge($old, array_intersect_key($in, array_flip(['name', 'description', 'roles', 'steps']))));
    $errors = [];
    if ($w['name'] === '') {
      $errors[] = 'The workflow name is required.';
    }
    if (!$w['steps']) {
      $errors[] = 'Add at least one step.';
    }
    foreach ($w['roles'] as $r) {
      $role = Role::get($r);
      if (!$role) {
        $errors[] = "No role \"$r\".";
        continue;
      }
      $other = self::of($r);
      if ($other && $other['id'] !== ($old['id'] ?? '')) {
        $errors[] = "{$role['name']} already follows {$other['name']} ({$other['id']}): one workflow per role.";
      }
    }
    foreach ($w['steps'] as $n => $s) {
      if ($s['tool'] === '') {
        continue;
      }
      if (!in_array($s['tool'], self::tools(), true)) {
        $errors[] = 'Step ' . ($n + 1) . ": no tool \"{$s['tool']}\".";
        continue;
      }
      foreach (in_array($s['tool'], self::BASIC, true) ? [] : $w['roles'] as $r) {
        if (!Access::allows($r, $s['tool'])) {
          $errors[] = 'Step ' . ($n + 1) . ': ' . (Role::get($r)['name'] ?? $r) . " has no access to {$s['tool']} (Dataset → Access).";
        }
      }
    }
    if ($errors) {
      return [null, $errors];
    }
    $now = date('c');
    $w['id'] = $old['id'] ?? self::newId(array_map(fn($x) => strtoupper((string) ($x['id'] ?? '')), $list));
    $w['createdAt'] = $old['createdAt'] ?? $now;
    $w['updatedAt'] = $now;
    if ($index !== null) {
      $list[$index] = $w;
    } else {
      $list[] = $w;
    }
    self::write($list);
    Activity::add($old ? 'changed' : 'created', 'workflow', $w['id'], $w['name'], $old, $w);
    return [$w, []];
  }

  public static function delete(string $id): bool
  {
    $id = strtoupper(trim($id));
    $list = self::read();
    $kept = array_filter($list, fn($w) => strtoupper((string) ($w['id'] ?? '')) !== $id);
    if (count($kept) === count($list)) {
      return false;
    }
    self::write($kept);
    foreach (array_diff_key($list, $kept) as $w) {
      Activity::add('deleted', 'workflow', $id, (string) ($w['name'] ?? $id), self::normalize($w));
    }
    return true;
  }

  /** The workflow as the agent reads it on its card. */
  public static function text(array $w): string
  {
    $lines = [];
    foreach ($w['steps'] as $n => $s) {
      $lines[] = ($n + 1) . '. ' . ($s['tool'] !== '' ? $s['tool'] : 'Work') . ($s['required'] ? ' (required)' : ' (optional)') . ($s['note'] !== '' ? ": {$s['note']}" : '');
    }
    return "## Workflow: {$w['name']} ({$w['id']})\n" . ($w['description'] !== '' ? $w['description'] . "\n" : '')
      . "Follow these steps in order, every chat:\n" . implode("\n", $lines);
  }

  /** The tools this agent called since it last entered HQ (register), from the MCP log. */
  private static function done(string $hqId): array
  {
    $tools = [];
    foreach (Log::all() as $l) { // newest first
      if (($l['profile'] ?? '') !== $hqId || ($l['method'] ?? '') !== 'tools/call' || !($l['ok'] ?? true)) {
        continue;
      }
      if (in_array($l['tool'] ?? '', ['register', 'login'], true)) {
        break;
      }
      $tools[$l['tool']] = true;
    }
    return array_keys($tools);
  }

  /**
   * The reminder for a tool answer: the required steps (with a tool) before this one that the agent has not done since it
   * entered. A tool outside the steps counts as the first "Work" step. '' = nothing missing.
   */
  public static function reminder(array $me, string $tool): string
  {
    $w = self::of($me['role']);
    if (!$w) {
      return '';
    }
    $at = array_search($tool, array_column($w['steps'], 'tool'), true);
    if ($at === false) {
      $at = array_search('', array_column($w['steps'], 'tool'), true);
    }
    if ($at === false) {
      return '';
    }
    $done = self::done($me['hqId']);
    $missing = [];
    foreach (array_slice($w['steps'], 0, (int) $at) as $s) {
      if ($s['required'] && $s['tool'] !== '' && $s['tool'] !== $tool && !in_array($s['tool'], $done, true)) {
        $missing[] = $s['tool'];
      }
    }
    return $missing ? '📋 Workflow ' . $w['name'] . ': a required step before this one is not done yet: ' . implode(', ', $missing) . '.' : '';
  }
}
