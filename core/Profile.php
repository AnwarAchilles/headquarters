<?php

namespace Headquarters;

/**
 * Profile
 *
 * An agent of HQ: added by the owner on the dashboard, or made by the agent itself with the MCP tool `register`.
 * One JSON file per agent in storage/profiles/<hqId>.json.
 *   hqId        "HQ-7K2M9P", made by HQ, never changes (= id)
 *   name        any name the agent (or the owner) likes, a dummy is fine; not unique
 *   photo       an image URL: an outside link, or /assets/photos/<hqId>.<ext> after an upload (PNG, JPEG, WebP, GIF, SVG)
 *   plugins     the Plugin ids the agent picked: the ones it will use (its own; a role only suggests some)
 *   capability  the recap of those plugins: what it can do with each, one line each, "plugin:area - what it can / cannot do"
 *               (e.g. "github:issues - read and comment, cannot close"); each line names a picked plugin, each picked plugin has a line
 *   commitment  its commitment: a recap of its role and the work it takes on (once "description", still taken)
 *   role        a Role id (master data); its Access says which tools the agent may use
 *   platforms   the same list as plugins (older code reads it); a profile from before 1.1.0 gets its plugins from its capability lines once (Profile::named)
 *   agentId     the agent's own id on its platform (Claude, OpenAI, …): given by the agent, else its MCP session when it is its own (stdio, an Mcp-Session-Id; never a shared oauth-/anon- one)
 *   sessions    the MCP sessions that entered as this agent, newest first (max 10): the credentials
 *   client      {name, version} of the last registration
 *   active      false = the owner blocked it (no tool answers)
 *   createdAt / updatedAt / seenAt
 */
class Profile
{
  public const SESSIONS = 10;

  public const PHOTO_BYTES = 5 * 1024 * 1024;

  private const PHOTO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/svg+xml' => 'svg'];

  private static function dir(): string
  {
    Role::all(); // moves the old role files out of storage/profiles first
    return Headquarters::storage('profiles');
  }

  private static function file(string $id): string
  {
    return self::dir() . '/' . Headquarters::slug($id) . '.json';
  }

  /** The folder of uploaded photos (web root, served as /assets/photos/...). */
  private static function photos(): string
  {
    $dir = Headquarters::path('dist/assets/photos');
    if (!is_dir($dir)) {
      mkdir($dir, 0775, true);
    }
    return $dir;
  }

  private static function write(array $p): void
  {
    Headquarters::put(self::file($p['id']), json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

  /** A new HQ id: "HQ-" + 6 letters/digits (no 0/O/1/I). */
  private static function newId(): string
  {
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'HQ-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (is_file(self::file($id)));
    return $id;
  }

  public static function normalize(array $p): array
  {
    $id = strtoupper((string) ($p['hqId'] ?? $p['id'] ?? ''));
    return [
      'id' => $id,
      'hqId' => $id,
      'name' => Headquarters::cut(trim((string) ($p['name'] ?? '')), 80),
      'photo' => self::photoUrl((string) ($p['photo'] ?? '')),
      'capability' => $capability = Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($p['capability'] ?? ''))), 4000),
      'commitment' => Headquarters::cut(trim(str_replace("\r\n", "\n", (string) ($p['commitment'] ?? $p['description'] ?? ''))), 4000),
      'role' => Role::key((string) ($p['role'] ?? '')),
      // picked by the agent; a profile from before 1.1.0: every known plugin its capability lines name (a cannot line too, so its capability stays valid)
      'plugins' => $plugins = array_key_exists('plugins', $p) ? array_values(array_unique(array_filter(array_map(fn($x) => Headquarters::slug((string) $x), (array) $p['plugins']), 'strlen'))) : self::named($capability),
      'platforms' => $plugins,
      // a shared session (oauth-/anon-: every chat of one connector) is no agent id
      'agentId' => preg_match('~^(oauth|anon)-~', $a = Headquarters::cut(trim((string) ($p['agentId'] ?? '')), 200)) ? '' : $a,
      'sessions' => array_values(array_slice(array_filter(array_map('strval', (array) ($p['sessions'] ?? [])), 'strlen'), 0, self::SESSIONS)),
      'client' => ['name' => (string) ($p['client']['name'] ?? ''), 'version' => (string) ($p['client']['version'] ?? '')],
      'active' => filter_var($p['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
      'createdAt' => (string) ($p['createdAt'] ?? ''),
      'updatedAt' => (string) ($p['updatedAt'] ?? ''),
      'seenAt' => (string) ($p['seenAt'] ?? ''),
      'handover' => (string) ($p['handover'] ?? ''), // since when it waits for a new chat (Profile::handover), '' = not
      'chat' => (string) ($p['chat'] ?? ''), // the chat that holds it (Session::chat), '' = none known: one profile, one chat
      'deskBox' => (string) ($p['deskBox'] ?? ''), // the desk box it holds (desk_box): "my-app" or "HQ-XXXXXX/my-app"
    ];
  }

  /** One capability line: "platform:area - what it can / cannot do" (a leading "-", "*" or "•" is fine). */
  public const CAPABILITY_LINE = '~^\s*[-*•]?\s*([A-Za-z0-9][A-Za-z0-9 ._-]*?)\s*:\s*(.+?)\s+[-–—]+\s+(.+)$~u';

  public const CAPABILITY_EXAMPLE = "github:issues - read, comment and label; cannot close or delete\n"
    . "github:pull-requests - review and comment; cannot merge\n"
    . "gmail:inbox - read and search; cannot send";

  /** The capability as a list: [{platform (slug, "" when the line has no format), area, note, line}]. */
  public static function capabilities(string $text): array
  {
    $list = [];
    foreach (preg_split('~\n+~', $text) as $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $list[] = preg_match(self::CAPABILITY_LINE, $line, $m)
        ? ['platform' => Headquarters::slug($m[1]), 'area' => trim($m[2]), 'note' => trim($m[3]), 'line' => $line]
        : ['platform' => '', 'area' => '', 'note' => $line, 'line' => $line];
    }
    return $list;
  }

  /** A line that says it cannot reach the platform: "cannot …", "can't …", "no …", "none", "not …". */
  public static function cannot(string $note): bool
  {
    return (bool) preg_match("~^\s*(cannot|can't|can not|no\b|none\b|not\b|unavailable|tidak|belum)~iu", $note);
  }

  /** Every known plugin a capability line names (cannot or not): the plugins of a profile from before 1.1.0. */
  public static function named(string $capability): array
  {
    return array_values(array_unique(array_filter(array_column(self::capabilities($capability), 'platform'), fn($id) => $id !== '' && Platform::get($id))));
  }

  /** The platforms the agent reaches: named in a capability line that does not say it cannot. */
  public static function reaches(string $capability): array
  {
    $has = [];
    foreach (self::capabilities($capability) as $c) {
      if ($c['platform'] !== '' && Platform::get($c['platform']) && !self::cannot($c['note'])) {
        $has[] = $c['platform'];
      }
    }
    return array_values(array_unique($has));
  }

  /**
   * '' when the capability is right, else what is wrong (with the example). The capability recaps the plugins the agent
   * picked: each line names one of them, and each picked plugin has a line. No plugin picked: it stays empty.
   */
  public static function capabilityError(string $text, array $plugins): string
  {
    $list = self::capabilities($text);
    if (!$list) {
      return $plugins
        ? "The capability is required for the plugins you picked (" . implode(', ', $plugins) . "): one line per plugin area, \"plugin:area - what you can / cannot do\", e.g.\n" . self::CAPABILITY_EXAMPLE
        : '';
    }
    $bad = array_column(array_filter($list, fn($c) => $c['platform'] === ''), 'line');
    if ($bad) {
      return "Each capability line is \"plugin:area - what you can / cannot do\". Not in that format:\n- " . implode("\n- ", array_map(fn($l) => Headquarters::cut($l, 120), $bad))
        . "\nFor example:\n" . self::CAPABILITY_EXAMPLE;
    }
    $named = array_values(array_unique(array_column($list, 'platform')));
    if ($unknown = array_values(array_diff($named, $plugins))) {
      return 'Not a plugin you picked: ' . implode(', ', $unknown) . '. ' . ($plugins
        ? 'A capability line names only your plugins (' . implode(', ', $plugins) . '): pick it in plugins first, or drop the line. HQ itself is not a plugin.'
        : 'You picked no plugin: pick them in plugins (the ids from list_roles), or leave the capability empty.');
    }
    if ($missing = array_values(array_diff($plugins, $named))) {
      return 'No capability line for the plugin(s) you picked: ' . implode(', ', $missing) . '. Write at least one line each ("' . $missing[0] . ':area - what you can / cannot do"), or drop it from plugins.';
    }
    return '';
  }

  /** The plugins an agent picks: known Plugin ids, once each. Returns [ids, unknown]. */
  public static function pickPlugins($list): array
  {
    $list = is_string($list) ? preg_split('~[\s,]+~', $list) : (array) $list;
    return Platform::pick(array_values(array_filter(array_map(fn($x) => Headquarters::slug((string) $x), $list), 'strlen')));
  }


  /** Only http(s) links and our own /assets/photos/ files are kept as a photo. */
  private static function photoUrl(string $url): string
  {
    $url = trim($url);
    return preg_match('~^(https?://[^\s"\'<>]+|/assets/(photos|demo)/[A-Za-z0-9._-]+(\?v=\d+)?)$~', $url) ? Headquarters::cut($url, 600) : '';
  }

  /** Every agent, last seen first. */
  public static function all(): array
  {
    $list = [];
    foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
      $p = json_decode((string) file_get_contents($file), true);
      if (is_array($p) && isset($p['id']) && !array_key_exists('instructions', $p)) {
        $list[] = self::migrate($p);
      }
    }
    usort($list, fn($a, $b) => strcmp($b['seenAt'] ?: $b['updatedAt'], $a['seenAt'] ?: $a['updatedAt']));
    return $list;
  }

  /** A stored profile, normalized; one from before 1.1.0 (description, plugins from the capability) is written back once as commitment + plugins. */
  private static function migrate(array $raw): array
  {
    $p = self::normalize($raw);
    if (!array_key_exists('commitment', $raw) || !array_key_exists('plugins', $raw)) {
      self::write($p);
    }
    return $p;
  }

  /** By HQ id ("HQ-7K2M9P", any case). */
  public static function get(string $id): ?array
  {
    $id = trim($id);
    if ($id === '' || !is_file(self::file($id))) {
      return null;
    }
    $p = json_decode((string) file_get_contents(self::file($id)), true);
    return is_array($p) ? self::migrate($p) : null;
  }

  /** By HQ id or by agent id (the platform's id, or one of its MCP sessions). */
  public static function find(string $id): ?array
  {
    $id = trim($id);
    if ($id === '') {
      return null;
    }
    if ($p = self::get($id)) {
      return $p;
    }
    foreach (self::all() as $p) {
      if ($p['agentId'] === $id || in_array($id, $p['sessions'], true)) {
        return $p;
      }
    }
    return null;
  }

  /** The agents that entered HQ through this session (a chat-… session: only the one profile it holds). */
  public static function of(string $session): array
  {
    return array_values(array_filter(self::all(), fn($p) => in_array($session, $p['sessions'], true) && self::holds($p, $session)));
  }

  /**
   * Free to take with login {hq_id}: a profile the owner made that no chat used yet, or one the owner handed over
   * (Profile::handover puts it back to that state). Any other profile is held: only its own chat uses it.
   */
  public static function available(array $p): bool
  {
    return $p['handover'] !== '' || ($p['chat'] === '' && $p['agentId'] === '' && !$p['sessions']);
  }

  /** A profile in use before HQ knew its chat: the chat that already uses it (its session) holds it from now on. */
  private static function claim(array $p): array
  {
    $chat = Session::chat();
    if ($chat !== '' && $p['chat'] === '') {
      $p['chat'] = $chat;
      self::write($p);
    }
    return $p;
  }

  /** One chat, one profile: a chat-… session holds the profile whose agentId is that chat; other sessions hold what they entered. */
  public static function holds(array $p, string $session): bool
  {
    if (str_starts_with($session, 'chat-')) {
      return $p['agentId'] === $session;
    }
    // a client that names its chat (Claude, ChatGPT): only the chat that holds the profile, whatever the session
    $chat = Session::chat();
    return $chat === '' || $p['chat'] === '' || $p['chat'] === $chat;
  }

  /** An HTTP session of its own (chat-…, or an Mcp-Session-Id): its connector is known, and a new one may come at any turn (Gemini opens one per turn). */
  public static function own(string $session): bool
  {
    return !self::shared($session) && !str_starts_with($session, 'stdio-');
  }

  /** A session every chat of one connection shares (Claude.ai sends no Mcp-Session-Id): it cannot tell the chats apart. A chat-… session is one chat. */
  public static function shared(string $session): bool
  {
    return (bool) preg_match('~^(oauth|anon)-~', $session);
  }

  /**
   * The agent of this request: $hqId when given (it must have registered through this session). Without it, the
   * session's agent only when that is sure: one agent, on a session of its own (stdio, an Mcp-Session-Id). A shared
   * session (oauth-/anon-: every chat of a Claude.ai connector) or several agents → hq_id is required, so a new chat
   * never takes over another agent's profile. Returns [profile|null, error].
   */
  public static function me(string $session, string $hqId = ''): array
  {
    $hqId = trim($hqId);
    if ($hqId === '' && ($here = self::of($session)) && (self::shared($session) || count($here) > 1)) {
      return [null, 'Pass hq_id (your HQ id, on your card) on every call: ' . (self::shared($session) ? 'this connection is shared by several chats' : 'several agents use this connection')
        . ', so HQ cannot tell who you are without it. Not in HQ yet? login {hq_id} with your HQ id; no profile yet: list_roles, register, then login.'];
    }
    if ($hqId !== '') {
      $p = self::get($hqId);
      if ($p && in_array($session, $p['sessions'], true) && !self::holds($p, $session)) {
        return [null, "{$p['hqId']} ({$p['name']}) is held by another chat: one profile, one chat. Use your own profile; if the user wants this chat to take it over, they press Hand-over on its Profile card first."];
      }
      if (!$p || !in_array($session, $p['sessions'], true) || !self::holds($p, $session)) {
        return [null, "$hqId has not entered HQ through this connection: login {hq_id: \"$hqId\"} first."];
      }
      return [self::claim($p), ''];
    }
    $bound = (string) (Session::get($session)['profile'] ?? '');
    if ($bound !== '' && ($p = self::get($bound)) && in_array($session, $p['sessions'], true) && self::holds($p, $session)) {
      return [self::claim($p), ''];
    }
    $p = self::bySession($session);
    if ($p) {
      return [self::claim($p), ''];
    }
    return [null, 'This chat has not entered HQ yet: login {hq_id} with your HQ id. No profile yet: list_roles (it explains how), register, then login. Taking over a profile? Only with the HQ id the user gave you (a hand-over): login {hq_id}.'];
  }

  /** The picture of an agent without a photo (the dashboard shows it; MCP names it). */
  public const NO_PHOTO = '/assets/brand/avatar.webp';

  /** AI platforms and models: never a persona name. */
  public const AI_NAMES = ['claude', 'anthropic', 'chatgpt', 'gpt', 'openai', 'gemini', 'bard', 'copilot', 'llama', 'mistral', 'grok', 'deepseek', 'qwen', 'perplexity'];

  /** Common Indonesian name words: a persona name is English, never one of these. */
  public const LOCAL_WORDS = ['budi', 'santoso', 'putra', 'putri', 'sari', 'dewi', 'wati', 'agus', 'adi', 'wijaya', 'kusuma', 'pratama', 'saputra',
    'hidayat', 'nugroho', 'rahman', 'setiawan', 'siti', 'sri', 'eko', 'dwi', 'tri', 'indah', 'ayu', 'bayu', 'rizki', 'rizky', 'fajar', 'wahyu',
    'gede', 'made', 'nyoman', 'ketut', 'wayan', 'bambang', 'joko', 'slamet', 'hendra', 'yudi', 'rudi', 'andi', 'dian', 'rina', 'lestari',
    'purnama', 'cahya', 'cahaya', 'permata', 'anggraini', 'kurniawan', 'susanto', 'gunawan', 'halim', 'utomo', 'wibowo', 'firmansyah',
    'ramadhan', 'nur', 'nurul', 'muhammad', 'ahmad', 'abdul', 'intan', 'mawar', 'melati', 'bunga', 'bintang', 'langit', 'surya', 'dimas', 'galih',
    'raka', 'arya', 'satria', 'wira', 'jaya', 'sakti', 'teguh', 'cinta', 'kasih', 'ratna', 'kartika', 'larasati', 'puspita', 'anisa', 'annisa'];

  /** The name is the agent's own persona ("John Doe"), never its role's name nor its AI platform. Returns the error or ''. */
  public static function nameError(string $name, string $role, ?string $self = null): string
  {
    $r = Role::get($role);
    $n = strtolower(trim($name));
    if (preg_match('~\b(' . implode('|', self::AI_NAMES) . ')\b~', $n, $m)) {
      return "\"$name\" names an AI platform ($m[1]). The name is your own persona in HQ (e.g. \"John Doe\"), not the AI you run on.";
    }
    $taken = array_filter([strtolower($role), (string) ($r['slug'] ?? ''), str_replace('-', ' ', (string) ($r['slug'] ?? '')), strtolower((string) ($r['name'] ?? '')), strtolower((string) ($r['role'] ?? ''))], 'strlen');
    if (in_array($n, $taken, true)) {
      return "\"$name\" is the role's name. The name is your own persona in HQ (e.g. \"John Doe\"), used for role-playing; the role is \"$role\".";
    }
    if ($self === null) {
      return ''; // the name did not change: the rules below are for a new name only
    }
    if (!preg_match('~^[A-Za-z][A-Za-z\'-]* [A-Za-z][A-Za-z\'-]*$~', trim($name))) {
      return "\"$name\": the name is two English words, letters only, e.g. \"" . self::example() . "\" (never Indonesian).";
    }
    $local = array_values(array_intersect(array_map('strtolower', explode(' ', trim($name))), self::LOCAL_WORDS));
    if ($local) {
      return "\"$name\": \"" . ucfirst($local[0]) . "\" is an Indonesian name. HQ takes English names only: two random English words, e.g. \"" . self::example() . '".';
    }
    $used = self::usedWords($self);
    $clash = array_values(array_intersect(array_map('strtolower', explode(' ', trim($name))), array_map('strtolower', $used)));
    return $clash
      ? "\"$name\": the word \"" . ucfirst($clash[0]) . "\" is already in another agent's name. Pick two other random English words; taken: " . implode(', ', $used) . '.'
      : '';
  }

  /** The words of every other profile's name (one each, sorted): a new name uses none of them. */
  public static function usedWords(string $self = ''): array
  {
    $words = [];
    foreach (self::all() as $p) {
      if ($p['hqId'] !== $self) {
        foreach (preg_split('~\s+~', trim($p['name'])) as $w) {
          $w !== '' && $words[strtolower($w)] = ucfirst($w);
        }
      }
    }
    ksort($words);
    return array_values($words);
  }

  /** A name made of two English words nobody uses yet, for the examples. */
  public static function example(): string
  {
    $used = array_map('strtolower', self::usedWords());
    $first = array_values(array_diff(['Rowan', 'Felix', 'Hazel', 'Silas', 'Wren', 'Jasper', 'Ivy', 'Milo', 'Hugo', 'Elise', 'Owen', 'Nora'], array_map('ucfirst', $used)));
    $last = array_values(array_diff(['Ashford', 'Blake', 'Carver', 'Dalton', 'Ellery', 'Fairbank', 'Holloway', 'Kingsley', 'Lockwood', 'Pemberton'], array_map('ucfirst', $used)));
    return ($first[array_rand($first ?: [0])] ?? 'Rowan') . ' ' . ($last[array_rand($last ?: [0])] ?? 'Ashford');
  }

  /** The agent a session belongs to (its credential), or null: that session has not registered. */
  public static function bySession(string $session): ?array
  {
    foreach (self::all() as $p) {
      if (in_array($session, $p['sessions'], true) && self::holds($p, $session)) {
        return $p;
      }
    }
    return null;
  }

  /**
   * Add or edit a profile ({id?, name, role, plugins?, capability, commitment? (old: description), photo?, agentId?, active?}): the owner on the dashboard,
   * or the agent itself for its own profile. Returns [profile, errors].
   */
  public static function save(array $in): array
  {
    $old = ($in['id'] ?? '') !== '' ? self::get((string) $in['id']) : null;
    if (($in['id'] ?? '') !== '' && !$old) {
      return [null, ['Profile not found.']];
    }
    if (array_key_exists('description', $in) && !array_key_exists('commitment', $in)) {
      $in['commitment'] = $in['description']; // the old name
    }
    $unknown = [];
    if (array_key_exists('plugins', $in)) {
      [$in['plugins'], $unknown] = self::pickPlugins($in['plugins']);
    }
    $p = self::normalize(array_merge($old ?? ['hqId' => self::newId(), 'createdAt' => date('c'), 'plugins' => []], array_intersect_key($in,
      array_flip(['name', 'role', 'plugins', 'capability', 'commitment', 'photo', 'agentId', 'active']))));
    unset($p['description']);
    // the owner changes or clears an Agent ID that was a chat: that chat lets the profile go (another chat may take it by hq_id)
    if ($old && str_starts_with($old['agentId'], 'chat-') && $p['agentId'] !== $old['agentId']) {
      $p['sessions'] = array_values(array_diff($p['sessions'], [$old['agentId']]));
    }
    if ($old && $p['agentId'] !== $old['agentId']) {
      $p['chat'] = ''; // the owner changes or clears the Agent ID: the chat that held it lets go
    }
    $errors = [];
    if ($p['name'] === '') {
      $errors[] = 'The name is required (any name, a dummy is fine).';
    }
    if (!Role::get($p['role'])) {
      $errors[] = 'Pick a role.';
    } elseif (isset($in['name']) && ($e = self::nameError($p['name'], $p['role'], !$old || strtolower($old['name']) !== strtolower($p['name']) ? $p['hqId'] : null)) !== '') {
      $errors[] = $e;
    }
    if ($unknown) {
      $errors[] = 'Not a plugin of HQ: ' . implode(', ', $unknown) . '. Pick from the Plugins (' . (implode(', ', array_column(Platform::all(true), 'id')) ?: 'none yet') . '); HQ itself is not one.';
    }
    // the capability recaps the picked plugins: checked on a new profile, and when either is given
    if (!$unknown && (!$old || array_key_exists('capability', $in) || array_key_exists('plugins', $in)) && ($e = self::capabilityError($p['capability'], $p['plugins'])) !== '') {
      $errors[] = $e;
    }
    // a single role (an appointment): one active profile at a time
    if ($p['active'] && ($role = Role::get($p['role'])) && $role['single'] && ($held = array_values(array_filter(self::holding($role['id']), fn($x) => $x['hqId'] !== $p['hqId'])))) {
      $errors[] = "The role {$role['name']} is single: one active profile at a time, and {$held[0]['name']} ({$held[0]['hqId']}) holds it. Only the owner moves it: block that profile or give it another role first.";
    }
    if (isset($in['photo']) && trim((string) $in['photo']) !== '' && $p['photo'] === '') {
      $errors[] = 'The photo must be an http(s) link to an image.';
    }
    if ($errors) {
      return [null, $errors];
    }
    $p['updatedAt'] = date('c');
    self::write($p);
    Activity::add($old ? 'changed' : 'created', 'profile', $p['hqId'], $p['name'], $old ?? [], $p);
    return [$p, []];
  }

  /** Hold a desk box (desk_box): its desk tools work in it. Kept on the profile, so the next call needs no box. */
  public static function holdBox(string $id, string $box): void
  {
    if ($p = self::get($id)) {
      $p['deskBox'] = $box;
      self::write($p);
    }
  }

  /** The active profiles that hold a role (by its id or slug). */
  public static function holding(string $role): array
  {
    $key = Role::get($role)['id'] ?? $role;
    return array_values(array_filter(self::all(), fn($x) => $x['active'] && (Role::get($x['role'])['id'] ?? $x['role']) === $key));
  }

  /**
   * Hand-over (the owner, Profile page): the profile lets its chat go (Agent ID cleared, every session dropped: the old chat
   * can no longer act as it) and waits for a new chat: login {hq_id} takes it and ends the hand-over. Returns the profile.
   */
  public static function handover(string $id): ?array
  {
    $p = self::get($id);
    if (!$p) {
      return null;
    }
    $before = $p;
    $p['agentId'] = '';
    $p['sessions'] = [];
    $p['chat'] = '';
    $p['handover'] = date('c');
    $p['updatedAt'] = date('c');
    self::write($p);
    Activity::add('changed', 'profile', $p['hqId'], $p['name'], ['agentId' => $before['agentId'], 'handover' => $before['handover']], ['agentId' => '', 'handover' => $p['handover']]);
    return $p;
  }

  /** The message for the new chat: enter HQ again as this profile, onboard again, then continue its open work. */
  public static function handoverText(array $p): string
  {
    $role = Role::get($p['role']);
    $all = Report::all($p['hqId']); // newest first: the first is its last report (the hand-over summary, when asked for)
    $reports = array_filter($all, fn($r) => $r['state'] !== 'done'); // its open work, drafts too
    $topics = array_filter(Topic::all('open'), fn($t) => $t['author'] === $p['hqId']);
    $unread = count(array_filter(Inbox::all($p['hqId']), fn($m) => $m['to'] === $p['hqId'] && $m['readAt'] === ''));
    $work = array_merge(
      array_map(fn($r) => "- Report {$r['id']}: {$r['subject']}" . ($r['topic'] !== '' ? " (on {$r['topic']})" : ''), array_slice(array_values($reports), 0, 8)),
      array_map(fn($t) => "- Topic {$t['id']}: {$t['title']}", array_slice(array_values($topics), 0, 8))
    );
    return "You take over an agent of Headquarters (HQ), the owner's MCP server (" . Headquarters::url() . "/mcp).\n\n"
      . "1. Onboard again, from the start: call list_roles and read how HQ works.\n"
      . "2. login {hq_id: \"{$p['hqId']}\"}: you become {$p['name']} (" . ($role['name'] ?? $p['role']) . "). Take this profile: never make a new one.\n"
      . "3. Read your card (get_profile): play the persona, follow your role's instructions and your note.\n"
      . "4. read_inbox" . ($unread ? " ($unread unread)" : '') . ": what the other agents asked.\n"
      . "5. Then continue the work" . ($all ? ', starting from the last report of the previous chat (below)' : '') . ":\n"
      . ($work ? implode("\n", $work) : '- Nothing open: ask the owner what is next.') . "\n"
      . ($all ? "\n## The last report of the previous chat ({$all[0]['id']}, {$all[0]['createdAt']})\n**{$all[0]['subject']}**\n\n"
        . Headquarters::cut($all[0]['description'], 4000) . "\n" : '');
  }

  /**
   * Enter HQ with this session. $in: {hq_id} takes an existing profile, or {name, role, plugins, capability, commitment, photo | photo_svg | photo_base64,
   * agent_id?} makes a new one (name = the agent's persona, not the role). Returns [profile, errors].
   */
  public static function register(array $in, string $session, array $client = []): array
  {
    $take = trim((string) ($in['hq_id'] ?? ''));
    $chat = str_starts_with($session, 'chat-');
    $key = $chat ? $session : Session::chat(); // the chat of this request, '' = unknown
    if ($key !== '' && ($held = array_values(array_filter(self::all(), fn($x) => $x['chat'] === $key))) && strcasecmp($take, $held[0]['hqId']) !== 0) {
      return [null, ["This chat is already {$held[0]['name']} ({$held[0]['hqId']}): one chat holds one profile. Pass hq_id \"{$held[0]['hqId']}\" on your calls; another profile needs a new chat."]];
    }
    // one chat, one profile: this chat already holds one → only that one again
    if ($chat && ($held = self::of($session)) && strcasecmp($take, $held[0]['hqId']) !== 0) {
      return [null, ["This chat is already {$held[0]['name']} ({$held[0]['hqId']}): one chat holds one profile. Pass hq_id \"{$held[0]['hqId']}\" (or nothing) on your calls; another profile needs a new chat."]];
    }
    if ($take !== '') {
      $p = self::get($take);
      if (!$p) {
        return [null, ["No profile with the HQ id \"$take\"."]];
      }
      if ($chat && str_starts_with($p['agentId'], 'chat-') && $p['agentId'] !== $session) {
        return [null, ["{$p['hqId']} ({$p['name']}) is held by another chat: one profile, one chat. Ask the user to release it (Profile page: clear its Agent ID), or register as a new agent."]];
      }
      // held (in use by another chat) unless the owner made it and no chat used it yet, or handed it over
      if ($key !== '' && $p['chat'] !== $key && !self::available($p)) {
        return [null, ["{$p['hqId']} ({$p['name']}) is in use by another chat: one profile, one chat. A chat takes an existing profile only when the user hands it over (Hand-over on its Profile card); else register as a new agent."]];
      }
    } else {
      $photo = trim((string) ($in['photo'] ?? $in['photo_url'] ?? ''));
      $upload = trim((string) ($in['photo_svg'] ?? $in['photo_base64'] ?? ''));
      $missing = [];
      if (trim((string) ($in['role'] ?? '')) === '') {
        $missing[] = 'role: a role id from list_roles';
      }
      if (trim((string) ($in['name'] ?? '')) === '') {
        $missing[] = 'name: your own persona name, e.g. "John Doe" (not the role\'s name)';
      }
      $commitment = trim((string) ($in['commitment'] ?? $in['description'] ?? ''));
      if ($commitment === '') {
        $missing[] = 'commitment: a recap of your role and the work you take on (what the user asked of you, now in this role)';
      }
      if (trim((string) ($in['capability'] ?? '')) === '' && self::pickPlugins($in['plugins'] ?? [])[0]) {
        $missing[] = 'capability: for each plugin you picked, what you can do with it, one line each: "plugin:area - what you can / cannot do"';
      }
      if ($missing) {
        return [null, array_merge(['A new profile needs (or pass hq_id to take a profile the user gave you):'], array_map(fn($m) => "- $m", $missing))];
      }
      [$p, $errors] = self::save(['name' => $in['name'], 'role' => $in['role'], 'plugins' => $in['plugins'] ?? [], 'capability' => (string) ($in['capability'] ?? ''),
        'commitment' => $commitment, 'agentId' => $in['agent_id'] ?? '']);
      if ($errors) {
        return [null, $errors];
      }
      if ($upload !== '' || $photo !== '') {
        [$withPhoto, $error] = self::setPhoto($p['id'], $upload !== '' ? $upload : $photo, isset($in['photo_svg']) ? 'image/svg+xml' : '');
        if ($error !== '') {
          self::delete($p['id']);
          return [null, ["The photo: $error"]];
        }
        $p = $withPhoto;
      }
    }
    if (!$p['active']) {
      return [null, ["The profile {$p['hqId']} ({$p['name']}) is blocked by the owner."]];
    }
    $role = Role::get($p['role']);
    if (!$role || !$role['active']) {
      return [null, ["The role \"{$p['role']}\" of this profile is gone or not active: ask the user."]];
    }

    // a connection may carry several agents (one Claude.ai connector, many chats): the session keeps the last one as its default
    $now = date('c');
    // an HTTP session of its own also keeps its connector: a later session of it (a new chat, Gemini's next turn) takes the profile by hq_id
    $add = self::own($session) ? [$session, Session::connector()] : [$session];
    $p['sessions'] = array_values(array_slice(array_unique(array_merge($add, array_diff($p['sessions'], $add))), 0, self::SESSIONS));
    // agent_id when given; else keep a real platform id, but a fallback session id (anon-…, oauth-…) follows the current session
    $fallback = $p['agentId'] === '' || preg_match('~^(anon|oauth|stdio)-~', $p['agentId']) || in_array($p['agentId'], $p['sessions'], true);
    // a chat-… session: the agent id IS this chat (one chat, one profile)
    $p['agentId'] = $chat ? $session : (trim((string) ($in['agent_id'] ?? '')) ?: ($fallback ? (self::shared($session) ? '' : $session) : $p['agentId']));
    $p['client'] = $client ?: $p['client'];
    $p['chat'] = $key !== '' ? $key : $p['chat'];
    $p['updatedAt'] = $now;
    $p['seenAt'] = $now;
    $took = $p['handover'] !== ''; // a new chat takes a handed-over profile: the hand-over ends
    $p['handover'] = '';
    self::write($p);
    Session::use($session, $p['id']);
    if ($took) {
      Activity::add('changed', 'profile', $p['hqId'], $p['name'], ['handover' => 'waiting'], ['handover' => 'taken by ' . $session]);
    }
    return [$p + ['tookOver' => $took], []];
  }

  /**
   * Store a photo for a profile: base64 data (optionally a data: URL) of a PNG, JPEG, WebP, GIF or SVG (≤ 5 MB), or SVG markup.
   * Returns [profile, error].
   */
  public static function photo(string $id, string $data, string $type = ''): array
  {
    $p = self::get($id);
    if (!$p) {
      return [null, 'Profile not found.'];
    }
    $data = trim($data);
    if (preg_match('~^https?://~i', $data)) {
      [$bytes, $error] = self::download($data);
      if ($error !== '') {
        return [null, $error];
      }
    } else {
      // data:image/png;base64,…  ·  data:image/svg+xml;utf8,<svg…  ·  <svg…  ·  plain base64 (line breaks, URL-safe, no padding: all fine)
      if (preg_match('~^data:([\w/+.-]*)((?:;[^,;]*)*),(.*)$~s', $data, $m)) {
        $type = $m[1] ?: $type;
        $data = stripos($m[2], ';base64') !== false ? $m[3] : rawurldecode($m[3]);
        if (stripos($m[2], ';base64') === false) {
          $type = $type ?: 'image/svg+xml';
        }
      }
      if (str_starts_with(ltrim($data), '<')) {
        $bytes = $data;
      } else {
        $b64 = strtr(preg_replace('~\s+~', '', $data), '-_', '+/');
        $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
        $bytes = base64_decode($b64, true);
      }
    }
    if (!is_string($bytes) || $bytes === '') {
      return [null, 'The photo is empty or not an image (give an image link, SVG markup, or base64 / a data: URL of a PNG, JPEG, WebP, GIF or SVG).'];
    }
    if (strlen($bytes) > self::PHOTO_BYTES) {
      return [null, 'The photo is larger than 5 MB.'];
    }
    $raster = @getimagesizefromstring($bytes); // a PNG/JPEG/WebP/GIF first: its metadata (XMP) may hold "<svg" text
    if (empty($raster['mime']) && ($type === 'image/svg+xml' || stripos(substr($bytes, 0, 4000), '<svg') !== false)) {
      $type = 'image/svg+xml';
      $bytes = self::cleanSvg($bytes);
      if ($bytes === '') {
        return [null, 'The SVG is not valid (it needs <svg …>…</svg>).'];
      }
    } else {
      $type = $raster['mime'] ?? '';
    }
    if (!isset(self::PHOTO_TYPES[$type])) {
      return [null, 'This is not a PNG, JPEG, WebP, GIF or SVG image (' . self::sniff($bytes) . '). '
        . 'Base64 must be the real bytes of an image file (from code); a model cannot type an image as base64. '
        . 'Without a file: draw it as photo_svg, or give an image link (photo_url).'];
    }
    foreach (glob(self::photos() . '/' . Headquarters::slug($p['id']) . '.*') ?: [] as $old) {
      @unlink($old);
    }
    Thumb::drop(self::photos(), Headquarters::slug($p['id']));
    $name = Headquarters::slug($p['id']) . '.' . self::PHOTO_TYPES[$type];
    file_put_contents(self::photos() . '/' . $name, $bytes);
    Thumb::of(self::photos() . '/' . $name); // the light copy the dashboard shows (?min)
    $before = $p;
    $p['photo'] = '/assets/photos/' . $name . '?v=' . time();
    $p['updatedAt'] = date('c');
    self::write($p);
    Activity::add('changed', 'profile', $p['hqId'], $p['name'], ['photo' => $before['photo']], ['photo' => $p['photo']]);
    return [$p, ''];
  }

  /** What some bytes look like, for an error: "1.2 KB, looks like HTML". */
  private static function sniff(string $bytes): string
  {
    $size = strlen($bytes) >= 1024 ? round(strlen($bytes) / 1024, 1) . ' KB' : strlen($bytes) . ' bytes';
    $head = ltrim(substr($bytes, 0, 200));
    $kind = match (true) {
      stripos($head, '<html') !== false || stripos($head, '<!doctype') !== false => 'looks like an HTML page',
      str_starts_with($head, '{') || str_starts_with($head, '[') => 'looks like JSON',
      str_starts_with($bytes, "\x89PNG") => 'a PNG that is cut off or broken',
      str_starts_with($bytes, "\xFF\xD8") => 'a JPEG that is cut off or broken',
      substr($bytes, 4, 4) === 'ftyp' => 'HEIC / AVIF / MP4, not supported',
      !preg_match('~[^\x09\x0A\x0D\x20-\x7E]~', substr($bytes, 0, 200)) => 'looks like plain text',
      default => 'unknown bytes, starts with ' . bin2hex(substr($bytes, 0, 6)),
    };
    return "$size, $kind";
  }

  /**
   * Fetch an image link for a photo (the agent's or the owner's): http(s) only, public hosts only (never this computer
   * or its network), at most 5 MB, 3 redirects. Returns [bytes, error].
   */
  public static function download(string $url, string $accept = 'image/*'): array
  {
    if (!function_exists('curl_init')) {
      return ['', 'PHP curl is off: give the photo as SVG or base64 instead.'];
    }
    for ($hop = 0; $hop <= 3; $hop++) {
      $u = parse_url($url);
      $host = (string) ($u['host'] ?? '');
      if (!in_array(strtolower((string) ($u['scheme'] ?? '')), ['http', 'https'], true) || $host === '') {
        return ['', 'The photo link must be http(s).'];
      }
      $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
      if (!$ips) {
        return ['', "The photo host \"$host\" is not found."];
      }
      foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
          return ['', 'The photo link must be a public address.'];
        }
      }
      $body = '';
      $c = curl_init($url);
      curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_RESOLVE => [$host . ':' . ($u['port'] ?? (strtolower($u['scheme']) === 'https' ? 443 : 80)) . ':' . $ips[0]],
        CURLOPT_USERAGENT => 'Headquarters', CURLOPT_HTTPHEADER => ['Accept: ' . $accept],
        CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body) {
          $body .= $chunk;
          return strlen($body) > self::PHOTO_BYTES ? 0 : strlen($chunk);
        },
      ]);
      curl_exec($c);
      $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
      $next = (string) curl_getinfo($c, CURLINFO_REDIRECT_URL);
      $error = curl_error($c);
      curl_close($c);
      if (strlen($body) > self::PHOTO_BYTES) {
        return ['', 'The photo is larger than 5 MB.'];
      }
      if ($status >= 300 && $status < 400 && $next !== '') {
        $url = $next;
        continue;
      }
      if ($status !== 200 || $body === '') {
        return ['', 'Could not download the photo link' . ($status ? " (HTTP $status)" : ($error ? ": $error" : '')) . '. Give it as SVG or base64 instead.'];
      }
      return [$body, ''];
    }
    return ['', 'The photo link redirects too often.'];
  }

  /**
   * Set a profile's photo the way an agent gives it: an http(s) link (HQ downloads and keeps it; when that fails the
   * link itself is kept), SVG markup, or base64 / a data: URL. Returns [profile, error, note].
   */
  public static function setPhoto(string $id, string $value, string $type = ''): array
  {
    $value = trim($value);
    [$p, $error] = self::photo($id, $value, $type);
    if ($error === '' || !preg_match('~^https?://~i', $value)) {
      return [$p, $error, ''];
    }
    // a link HQ cannot download (private, blocked, too big): keep the link, the browser may still show it
    [$p, $errors] = self::save(['id' => $id, 'photo' => $value]);
    return $errors ? [null, implode(' ', $errors), ''] : [$p, '', "Kept as a link ($error)"];
  }

  /* ---------- multipart upload: POST /api/profiles/<hqId>/photo (field "photo") ---------- */

  public const UPLOAD_TTL = 900;

  private static function uploadsFile(): string
  {
    return Headquarters::storage() . '/uploads.json';
  }

  private static function uploads(): array
  {
    $data = is_file(self::uploadsFile()) ? json_decode((string) file_get_contents(self::uploadsFile()), true) : null;
    return array_filter(is_array($data) ? $data : [], fn($u) => is_array($u) && ($u['exp'] ?? 0) > time());
  }

  /** A one-time upload link for a profile's photo (an agent with a shell or code can POST multipart to it). */
  public static function uploadLink(string $id): array
  {
    $p = self::get($id);
    $token = bin2hex(random_bytes(24));
    $list = self::uploads();
    $list[hash('sha256', $token)] = ['profile' => $p['id'], 'exp' => time() + self::UPLOAD_TTL];
    Headquarters::put(self::uploadsFile(), json_encode($list, JSON_PRETTY_PRINT) . "\n");
    $url = rtrim(Headquarters::url(), '/') . '/api/profiles/' . rawurlencode($p['id']) . '/photo?token=' . $token;
    return ['url' => $url, 'method' => 'POST', 'field' => 'photo', 'expiresAt' => date('c', time() + self::UPLOAD_TTL),
      'curl' => "curl -F \"photo=@avatar.png\" \"$url\""];
  }

  /** The HQ id in a photo upload path ("/api/profiles/HQ-7K2M9P/photo"), or ''. */
  public static function uploadPath(string $path): string
  {
    return preg_match('~^/api/profiles/(HQ-[A-Za-z0-9]{6})/photo/?$~i', $path, $m) ? strtoupper($m[1]) : '';
  }

  /** Does this request carry a live upload token for that profile? $use = true spends it (one upload per link). */
  public static function uploadToken(string $id, bool $use = false): bool
  {
    $token = (string) ($_GET['token'] ?? $_SERVER['HTTP_X_UPLOAD_TOKEN'] ?? '');
    $key = hash('sha256', $token);
    $list = self::uploads();
    if ($token === '' || ($list[$key]['profile'] ?? '') !== strtoupper($id)) {
      return false;
    }
    if ($use) {
      unset($list[$key]);
      Headquarters::put(self::uploadsFile(), json_encode($list ?: new \stdClass(), JSON_PRETTY_PRINT) . "\n");
    }
    return true;
  }

  /** The photo from a multipart upload ($_FILES[field]). Returns [profile, error]. */
  public static function photoFile(string $id, ?array $file): array
  {
    if (!$file || !isset($file['error'])) {
      return [null, 'Send the image as multipart/form-data in the field "photo".'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
      return [null, match ($file['error']) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The photo is larger than the server allows (5 MB).',
        UPLOAD_ERR_NO_FILE => 'No file in the field "photo".',
        default => 'The upload failed (code ' . $file['error'] . ').',
      }];
    }
    if ((int) $file['size'] > self::PHOTO_BYTES) {
      return [null, 'The photo is larger than 5 MB.'];
    }
    $bytes = (string) file_get_contents($file['tmp_name']);
    return self::photo($id, str_starts_with(ltrim($bytes), '<') ? $bytes : base64_encode($bytes));
  }

  /** An SVG without scripts, event handlers, outside references or embedded HTML (it is served from this origin). */
  public static function cleanSvg(string $svg): string
  {
    // from the first <svg to the last </svg> (no regex over the whole file: a big SVG with an embedded image would hit the PCRE limits)
    $start = stripos($svg, '<svg');
    $end = strripos($svg, '</svg>');
    if ($start === false || $end === false || $end < $start) {
      return '';
    }
    $svg = substr($svg, $start, $end - $start + 6);
    $svg = preg_replace('~<(script|foreignObject|iframe|object|embed)\b.*?</\1\s*>~is', '', $svg);
    $svg = preg_replace('~<(script|foreignObject|iframe|object|embed)\b[^>]*/?>~is', '', $svg);
    $svg = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $svg);
    $svg = preg_replace('~\s(xlink:)?href\s*=\s*("\s*(javascript|data:text|https?:)[^"]*"|\'\s*(javascript|data:text|https?:)[^\']*\')~i', '', $svg);
    return $svg;
  }

  /** An agent called a tool with its hq_id within this many seconds = online. */
  public const ONLINE = 300;

  /**
   * The agent's own state, not its session's (one session may carry several chats): online = it called a tool within
   * ONLINE; idle = quiet, but a session of it is still kept; offline = no session left. MCP cannot tell that a chat is
   * open, only that it acts. $known = the ids of the sessions still kept (Session::all), null = look them up.
   */
  public static function status(array $p, ?array $known = null): string
  {
    if ($p['seenAt'] !== '' && time() - strtotime($p['seenAt']) <= self::ONLINE) {
      return 'online';
    }
    $known ??= array_column(Session::all(), 'id');
    return array_intersect($p['sessions'], $known) ? 'idle' : 'offline';
  }

  /** A request of a registered agent: remember when it was seen. */
  public static function seen(array $p): void
  {
    if (!$p['seenAt'] || time() - strtotime($p['seenAt']) > 20) {
      $p['seenAt'] = date('c');
      self::write($p);
    }
  }

  public static function delete(string $id): bool
  {
    $p = self::get($id);
    if (!$p) {
      return false;
    }
    foreach (glob(self::photos() . '/' . Headquarters::slug($p['id']) . '.*') ?: [] as $photo) {
      @unlink($photo);
    }
    Thumb::drop(self::photos(), Headquarters::slug($p['id']));
    Activity::add('deleted', 'profile', $p['hqId'], $p['name'], $p);
    Note::delete($p['id']);
    return @unlink(self::file($p['id']));
  }

  /** The card: the profile + its role (instructions) + what it may use (Access: tools) + its plugin map (the role suggests / it picked). */
  public static function card(array $p): array
  {
    $role = Role::get($p['role']);
    $access = Access::of($p['role']);
    return $p + [
      'roleName' => $role['name'] ?? $p['role'], 'roleTitle' => $role['role'] ?? '', 'roleActive' => (bool) ($role['active'] ?? false),
      'instructions' => $role['instructions'] ?? '', 'skills' => $role['skills'] ?? [], 'roleDescription' => $role['description'] ?? '',
      'capabilities' => self::capabilities($p['capability']), 'needs' => $access['platforms'],
      'rights' => $access['rights'], 'tools' => $access['tools'], 'platformMap' => Platform::map($access['platforms'], $p['platforms']),
      'squads' => Squad::of($p['hqId']), // [{id, name}]
      'faction' => self::faction($p),
      'passport' => Passport::of($p['hqId']), // the latest, without its code
    ];
  }

  /** The Faction (Dataset) an agent runs on, by its MCP client name: "Claude (claude-code)", the bare client name, or ''. */
  public static function faction(array $p): string
  {
    $code = (string) ($p['client']['name'] ?? '');
    $code = $code === 'unknown' ? '' : $code;
    $f = Client::match($code);
    return $f ? $f['name'] . ($code !== '' ? " ($code)" : '') : $code;
  }
}
