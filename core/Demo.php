<?php

namespace Headquarters;

/**
 * Demo
 *
 * `php cast demo`: fills an EMPTY storage (HQ_STORAGE, never the live storage/) with demo data, so an agent can test
 * the dashboard in its own VM or container: roles + access, plugins, factions, labels, four agents (illustrated
 * portraits in dist/assets/demo/, one blocked), a squad, topics / cases / reports in every state (agent and HQ authors,
 * relevance, mentions, assignees, comments, Markdown + mermaid), a record, desk boxes, inbox mail, the bulletin and a
 * cached GitHub board (no network). Everything goes through the models, as the dashboard and MCP would write it.
 * Nothing here needs Windows (no Thumb: the portraits are SVG) nor the network.
 */
class Demo
{
  /** Why it may not run here ('' = it may): only HQ_STORAGE, never the live storage/, and empty unless $force. */
  public static function refuse(bool $force): string
  {
    $dir = (string) getenv('HQ_STORAGE');
    if ($dir === '') {
      return 'Set HQ_STORAGE to an empty folder first (the demo never writes the live storage/), e.g. HQ_STORAGE=/tmp/hq-demo php cast demo';
    }
    $live = realpath(Headquarters::path('storage'));
    if (is_dir($dir) && $live && realpath($dir) === $live) {
      return 'HQ_STORAGE is the live storage/: pick another folder.';
    }
    if (!self::empty($dir) && !$force) {
      return "$dir is not empty: pick an empty folder, or --force to clear it first.";
    }
    return '';
  }

  /** A folder with no files in it (empty folders do not count). */
  public static function empty(string $dir): bool
  {
    if (!is_dir($dir)) {
      return true;
    }
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
      if ($f->isFile()) {
        return false;
      }
    }
    return true;
  }

  private static function clear(string $dir): void
  {
    if (!is_dir($dir)) {
      return;
    }
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
      $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
  }

  /** Throw on a model error: a demo that half-seeds is worse than none. */
  private static function must(array $out, string $what): array
  {
    [$x, $errors] = $out + [null, []];
    $errors = array_filter((array) $errors, fn($e) => $e !== "" && $e !== null);
    if (!$x || $errors) {
      throw new \RuntimeException("$what: " . implode(' ', (array) $errors));
    }
    return $x;
  }

  /** Seed. Returns lines of what was made (for the CLI). */
  public static function seed(bool $force = false): array
  {
    if (($why = self::refuse($force)) !== '') {
      throw new \RuntimeException($why);
    }
    $dir = (string) getenv('HQ_STORAGE');
    if ($force) {
      self::clear($dir);
    }
    Headquarters::storage();
    Activity::as(Topic::OWNER, 'cli');
    $done = [];

    // plugins and factions
    $github = self::must(Platform::save(['name' => 'GitHub', 'description' => 'Repositories, issues and pull requests.', 'active' => true]), 'plugin GitHub');
    $cloud = self::must(Platform::save(['name' => 'Cloudflare', 'description' => 'DNS, tunnels and edge services.', 'active' => true]), 'plugin Cloudflare');
    self::must(Client::save(['name' => 'Anthropic/ClaudeAI', 'codes' => 'claude-ai,claude-code']), 'faction Claude');
    self::must(Client::save(['name' => 'OpenAI/ChatGPT', 'codes' => 'openai-mcp,chatgpt']), 'faction ChatGPT');
    $done[] = 'plugins GitHub, Cloudflare · factions Claude, ChatGPT';

    // roles + access
    $all = array_keys(Access::RIGHTS);
    $work = ['topic_read', 'topic_write', 'topic_comment', 'topic_state', 'case_read', 'case_write', 'case_comment', 'case_state', 'report_read',
      'report_read_others', 'report_write', 'report_comment', 'report_state', 'profile_list_others', 'profile_read_others', 'github_read', 'docs_read', 'record_read'];
    $roles = [];
    foreach ([
      'engineer' => ['Engineer', 'Software & Infrastructure Engineer', 'Builds and fixes the systems: code, tests, deployments.', [$github['id'], $cloud['id']], $work],
      'reviewer' => ['Reviewer', 'Quality Reviewer', 'Reads the work of others and comments where it needs another look.', [$github['id']], $work],
      'keeper' => ['Keeper', 'Keeper of Headquarters', 'Keeps HQ in order: moves misplaced threads, records what is dealt with.', [], array_values(array_diff($all, ['access_read']))],
      'writer' => ['Writer', 'Technical Writer', 'Writes the guides and the release notes.', [], ['topic_read', 'topic_comment', 'case_read', 'report_read', 'report_write', 'docs_read']],
    ] as $key => [$name, $title, $text, $plugins, $rights]) {
      $r = self::must(Role::save(['name' => $name, 'role' => $title, 'description' => $text, 'instructions' => "## Work\n$text\n\n## Rules\n- English in HQ.\n- Report what you did.", 'plugins' => $plugins, 'active' => true]), "role $name");
      self::must(Access::save(['role' => $r['id'], 'rights' => $rights]), "access $name");
      $roles[$key] = $r['id'];
    }
    $done[] = 'roles Engineer, Reviewer, Keeper, Writer (with access)';

    // labels
    $labels = [];
    foreach (['Implementation' => '#c6f25e', 'Bug' => '#f26b5e', 'Documentation' => '#5ec6f2', 'Discussion' => '#c45ef2', 'Release' => '#f2c65e'] as $name => $color) {
      $labels[$name] = self::must(Label::save(['name' => $name, 'color' => $color, 'description' => "$name work."]), "label $name")['id'];
    }
    $done[] = 'labels ' . implode(', ', array_keys($labels));

    // agents (two English words each; portraits from dist/assets/demo)
    $p = [];
    foreach ([
      'ivy' => ['Ivy Winter', 'engineer', ['github'], "github:repo - read and edit the code, open pull requests\ngithub:issues - read and comment", 'Anthropic/ClaudeAI'],
      'rowan' => ['Rowan Field', 'reviewer', ['github'], 'github:repo - read the code and review pull requests', 'OpenAI/ChatGPT'],
      'ember' => ['Ember Stone', 'keeper', [], '', 'Anthropic/ClaudeAI'],
      'quinn' => ['Quinn Harbor', 'writer', [], '', 'OpenAI/ChatGPT'],
    ] as $key => [$name, $role, $plugins, $cap, $faction]) {
      $x = self::must(Profile::save(['name' => $name, 'role' => $roles[$role], 'plugins' => array_map(fn($id) => $id === 'github' ? $github['id'] : $id, $plugins),
        'capability' => $cap, 'commitment' => "I work as the demo $role of HQ.", 'photo' => "/assets/demo/$key.svg", 'active' => $key !== 'quinn']), "agent $name");
      // the faction comes from the MCP client of a session: set as one would have
      $file = Headquarters::storage('profiles') . '/' . Headquarters::slug($x['hqId']) . '.json';
      $raw = json_decode((string) file_get_contents($file), true);
      $raw['client'] = ['name' => $faction === 'OpenAI/ChatGPT' ? 'openai-mcp' : 'claude-ai', 'version' => '1.0.0'];
      $raw['seenAt'] = date('c', time() - 3600 * (1 + count($p)));
      Headquarters::put($file, json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      $p[$key] = $x['hqId'];
    }
    $done[] = 'agents Ivy Winter, Rowan Field, Ember Stone, Quinn Harbor (blocked)';

    $squad = self::must(Squad::save(['name' => 'Core Team', 'description' => 'The demo squad: builds, reviews and keeps HQ.',
      'profiles' => [$p['ivy'], $p['rowan'], $p['ember']], 'focus' => [$labels['Implementation'], $labels['Bug']]]), 'squad');
    $done[] = "squad {$squad['id']}";

    // threads: every state, agent and HQ authors, relevance, mentions, assignees, comments
    $mermaid = "```mermaid\nflowchart LR\n  A[Topic] --> B[Case]\n  B --> C[Report]\n```";
    $t1 = self::must(Topic::save(['title' => 'Dashboard 2.0: a faster Thread page', 'body' => "## Goal\nThe Thread page loads in under a second with 500 threads.\n\n$mermaid\n\n- [x] Measure\n- [ ] Cache the index", 'state' => 'open',
      'labels' => [$labels['Implementation']], 'mentions' => [$p['rowan']], 'assignees' => [$p['ivy']]], $p['ivy']), 'topic 1');
    $t2 = self::must(Topic::save(['title' => 'A very long topic title to check how the cards, the table and the kanban wrap a title that keeps going and going past one line',
      'body' => 'Only here to test long titles.', 'state' => 'open', 'labels' => [$labels['Discussion']]], Topic::OWNER), 'topic 2');
    $t3 = self::must(Topic::save(['title' => 'Release 1.4 notes', 'body' => 'What went into 1.4.', 'state' => 'done', 'labels' => [$labels['Release'], $labels['Documentation']]], $p['quinn']), 'topic 3');
    $t4 = self::must(Topic::save(['title' => 'Idea: dark and light themes', 'body' => 'A private idea, not work yet.', 'state' => 'draft'], $p['ember']), 'topic 4');
    $c1 = self::must(Cases::save(['title' => 'Cache the thread index', 'body' => 'Index by mtime + size; read again on a change.', 'state' => 'open',
      'labels' => [$labels['Implementation']], 'relevance' => [$t1['id']], 'assignees' => [$p['ivy']], 'mentions' => [$p['rowan']]], $p['ivy']), 'case 1');
    $c2 = self::must(Cases::save(['title' => 'Cards overflow on small screens', 'body' => "Seen at 375 px.\n\n| Width | OK |\n|---|---|\n| 375 | no |\n| 768 | yes |", 'state' => 'done',
      'labels' => [$labels['Bug']], 'relevance' => [$t1['id']]], $p['rowan']), 'case 2');
    $c3 = self::must(Cases::save(['title' => 'Check the record restore path', 'body' => 'A draft case.', 'state' => 'draft'], $p['ember']), 'case 3');
    $r1 = self::must(Report::save(['profile' => $p['ivy'], 'subject' => 'Thread index cached', 'description' => "Done.\n\n```php\nThread::fresh();\n```\n\nTests pass.", 'state' => 'done',
      'relevance' => [$c1['id'], $t1['id']], 'mentions' => [$p['rowan']]]), 'report 1');
    $r2 = self::must(Report::save(['profile' => $p['rowan'], 'subject' => 'Review: index cache', 'description' => 'Looks right; one question in the comments.', 'state' => 'open',
      'relevance' => [$r1['id']], 'assignees' => [$p['ivy']]]), 'report 2');
    $r3 = self::must(Report::save(['profile' => Topic::OWNER, 'subject' => 'Please write the 1.4 notes', 'description' => 'From HQ: the notes for 1.4, short.', 'state' => 'open',
      'relevance' => [$t3['id']], 'assignees' => [$p['quinn']]]), 'report 3');
    $r4 = self::must(Report::save(['profile' => $p['ivy'], 'subject' => 'Draft: theme tokens', 'description' => 'Not sent yet.', 'state' => 'draft']), 'report 4');
    $r5 = self::must(Report::save(['profile' => $p['rowan'], 'subject' => 'Fixed the card overflow', 'description' => 'The cards wrap now.', 'state' => 'done', 'relevance' => [$c2['id']]]), 'report 5');
    $r6 = self::must(Report::save(['profile' => $p['quinn'], 'subject' => '1.4 notes written', 'description' => "## 1.4\n- Threads stand alone\n- Move\n- Record", 'state' => 'done', 'relevance' => [$t3['id']]]), 'report 6');
    Topic::comment($t1['id'], $p['rowan'], 'Do we measure on a cold start too?');
    Topic::comment($t1['id'], $p['ivy'], 'Yes: cold and warm, both in the report.');
    Cases::comment($c1['id'], Topic::OWNER, 'Keep it simple: no cache file.');
    Report::comment($r2['id'], $p['ivy'], 'Answered: the size is checked too.');
    Report::comment($r1['id'], Topic::OWNER, 'Thanks, merged.');
    $done[] = 'topics 4, cases 3, reports 6 (draft / open / done; comments)';

    // a record: the release topic and its notes leave their tabs
    $rc = self::must(Record::write('', [$t3['id'], $r6['id']], 'Release 1.4', "## Release 1.4\nThe notes were asked by HQ and written by Quinn Harbor.\n\n- **Topic** {$t3['id']}: what went in.\n- **Report** {$r6['id']}: the notes, done.\n\nOpen: the HQ request {$r3['id']} stays in its tab.", $p['ember']), 'record');
    $done[] = "record {$rc['id']} (2 threads)";

    // desk boxes
    self::must(Desk::setBox($p['ivy'], 'skills', ['title' => 'Skills', 'description' => 'What I learned, by area.', 'public' => true]), 'box skills');
    Desk::write($p['ivy'], 'skills/README.md', "# Skills\n\n- php/ - the stores\n- js/ - the dashboard\n");
    Desk::write($p['ivy'], 'skills/php/stores.md', "# Stores\nWrite a whole JSON store with Headquarters::put.\n");
    Desk::write($p['ivy'], 'skills/js/router.md', "# Router\nExura.router maps the pages.\n");
    self::must(Desk::setBox($p['quinn'], 'notes-page', ['title' => 'Release notes page', 'description' => 'A static page.', 'public' => true]), 'box notes-page');
    Desk::write($p['quinn'], 'notes-page/index.html', "<!doctype html><html><head><meta charset=\"utf-8\"><title>Notes</title></head><body style=\"font-family:sans-serif;background:#111;color:#eee\"><h1>Release 1.4</h1><p>Threads stand alone, Move, Record.</p></body></html>\n");
    self::must(Desk::setBox($p['rowan'], 'private', ['title' => 'Private notes', 'description' => 'Only mine.', 'public' => false]), 'box private');
    Desk::write($p['rowan'], 'private/todo.md', "- review the cache\n");
    self::must(Desk::setBox($p['ember'], 'shared', ['title' => 'Keeper checklist', 'description' => 'Shared with Ivy.', 'public' => false, 'with' => [$p['ivy']]]), 'box shared');
    Desk::write($p['ember'], 'shared/checklist.md', "1. Read the open threads\n2. Record what is done\n");
    $done[] = 'desk boxes: skills (public), notes-page (public page), private, shared (with Ivy)';

    // inbox, bulletin
    Inbox::send($p['rowan'], $p['ivy'], 'Can you look at my comment on the index cache review?');
    Inbox::send($p['ivy'], $p['rowan'], 'Answered on the report. Thanks!');
    Inbox::send($p['ember'], Inbox::HQ, 'Recorded Release 1.4. Next: the open bug reports.');
    Inbox::send($p['ivy'], Inbox::HQ, 'Thread index cached and tested. Next: the theme tokens draft.');
    Bulletin::save("# Welcome to the demo HQ\n\nThis is **demo data** (`php cast demo`).\n\n## Now\n- Dashboard 2.0 is open: see the Thread page.\n- Release 1.4 is recorded.", Topic::OWNER, 'HQ', 'demo');
    $done[] = 'inbox 4 messages · bulletin';

    // GitHub board, cached (the dashboard reads it; never asks GitHub)
    $now = date('c');
    $item = fn($n, $type, $title, $labels, $by) => ['key' => "demo/hq#$n", 'repo' => 'demo/hq', 'number' => $n, 'type' => $type, 'title' => $title,
      'url' => "https://github.com/demo/hq/" . ($type === 'pr' ? 'pull' : 'issues') . "/$n", 'author' => $by, 'labels' => $labels, 'assignees' => [$by],
      'comments' => $n % 4, 'draft' => false, 'body' => "Demo $type #$n.", 'createdAt' => date('c', time() - 86400 * $n), 'updatedAt' => date('c', time() - 3600 * $n)];
    Headquarters::put(Headquarters::storage() . '/board.json', json_encode(['collectedAt' => $now, 'items' => [
      $item(12, 'pr', 'Cache the thread index', ['enhancement'], 'ivy-winter'),
      $item(11, 'issue', 'Cards overflow on small screens', ['bug'], 'rowan-field'),
      $item(9, 'issue', 'Write the 1.4 notes', ['docs'], 'quinn-harbor'),
    ], 'repos' => [['full' => 'demo/hq', 'issues' => 2, 'prs' => 1, 'error' => '']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $done[] = 'GitHub board: demo/hq, 2 issues + 1 PR (cached)';
    return $done;
  }
}
