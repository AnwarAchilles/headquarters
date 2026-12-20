<?php
/**
 * T10 — cases (Topic, Case, Report stand alone, linked by relevance), on a stack of its own (Caddy 8181 → php -S 8191, a copy of storage/ through HQ_STORAGE):
 * HQ's own server and storage are never touched. Two test agents over MCP.
 *   write_case (topic = an old name of one relevance) → read_case → send_report case (related to the case only, mentions) → mention hints
 *   states and deletes touch only their record: a case done leaves its related reports open; deleting a topic leaves its cases
 *   comments: comment_topic / comment_case (a draft: only its author), read_* shows them, the author's inbox, api/…/comment
 *   php tests/t10-case.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Access;
use Headquarters\Cases;
use Headquarters\Label;
use Headquarters\Profile;
use Headquarters\Report;
use Headquarters\Role;

const PORT = 8181;
const BASE = 8191;
$url = 'http://127.0.0.1:' . PORT;
$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t10-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$realCases = is_file('storage/cases.json') ? md5_file('storage/cases.json') : '';
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
putenv('HQ_PORT=' . PORT);
$env = array_merge(getenv(), ['HQ_STORAGE' => $tmp, 'HQ_PORT' => (string) PORT, 'HQ_URL' => $url]);

// a role without plugins, given the topic + case + report tools (in the copy only)
$role = array_values(array_filter(Role::all(true), fn($r) => !Access::of($r['id'])['platforms'] && empty($r['single'])))[0]['id'] ?? '';
$was = Access::of($role);
Access::save(['role' => $role, 'tools' => array_values(array_unique(array_merge($was['tools'], ['read_topic', 'write_topic', 'set_topic_state', 'delete_topic',
  'read_case', 'write_case', 'revise_case', 'set_case_state', 'delete_case', 'send_report', 'read_reports', 'comment_topic', 'comment_case', 'read_inbox'])))]);
[$a] = Profile::save(['name' => 'Tess Alpha', 'role' => $role, 'commitment' => 'A test agent.']);
[$b] = Profile::save(['name' => 'Beta Pebble', 'role' => $role, 'commitment' => 'A test agent.']);
[$label] = Label::save(['name' => 'T10 case', 'color' => '#c6f25e']);

$stack = t_stack(PORT, [BASE], $env);
register_shutdown_function(function () use (&$stack) { t_stop($stack); });
echo " stack: Caddy " . PORT . ' → php -S ' . BASE . " · storage copy $tmp\n\n";

$rpc = function (string $session, string $method, array $params = [], int $timeout = 70) use ($url) {
  static $n = 0;
  $r = t_http('POST', "$url/mcp", json_encode(['jsonrpc' => '2.0', 'id' => ++$n, 'method' => $method, 'params' => $params]),
    $session !== '' ? ["Mcp-Session-Id: $session"] : [], $timeout);
  $body = $r['body'];
  if (str_starts_with(ltrim($body), 'event:') || str_starts_with(ltrim($body), 'data:')) {
    preg_match('~^data:\s*(.+)$~m', $body, $m);
    $body = $m[1] ?? '';
  }
  return [json_decode($body, true), $r];
};
$agent = function (string $name, array $p) use ($rpc) {
  [, $r] = $rpc('', 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => "hq-test-$name", 'version' => '1']]);
  $session = $r['headers']['mcp-session-id'] ?? '';
  $rpc($session, 'tools/call', ['name' => 'login', 'arguments' => ['hq_id' => $p['hqId']]]);
  return $session;
};
$tool = function (string $session, string $name, array $args = [], int $timeout = 70) use ($rpc) {
  [$j, $r] = $rpc($session, 'tools/call', ['name' => $name, 'arguments' => $args], $timeout);
  $res = $j['result'] ?? [];
  return ['text' => $res ? implode("\n", array_column($res['content'] ?? [], 'text')) : (string) ($j['error']['message'] ?? ''), 'data' => $res['structuredContent'] ?? [], 'error' => !empty($res['isError']) || isset($j['error'])];
};

$sa = $agent('a', $a);
$sb = $agent('b', $b);
$check($sa !== '' && $sb !== '', 'two test agents logged in');

echo "\n A case, related to a topic\n";
$t = $tool($sa, 'write_topic', ['title' => 'T10 topic', 'description' => 'The idea.']);
$tid = $t['data']['topic']['id'] ?? '';
$no = $tool($sa, 'write_case', ['title' => 'No topic']);
$check(!$no['error'] && ($no['data']['case']['relevance'] ?? [1]) === [], 'write_case without a topic: a case on its own');
$w = $tool($sa, 'write_case', ['topic' => $tid, 'title' => 'T10 case', 'description' => 'The work.', 'labels' => [$label['id']], 'mentions' => ['Beta Pebble']]);
$cid = $w['data']['case']['id'] ?? '';
$check(!$w['error'] && str_starts_with($cid, 'CS-') && ($w['data']['case']['topic'] ?? '') === $tid, "write_case opens $cid on $tid, with a label and a mention");
$hint = $tool($sb, 'get_profile');
$check(str_contains($hint['text'], "called in (mention or assignee) on case $cid"), 'Beta hears the case mention on any answer');
$list = $tool($sb, 'read_case', ['mention' => 'me']);
$check(str_contains($list['text'], $cid) && str_contains($list['text'], 'mentions: YOU'), 'read_case mention="me" lists it');
$full = $tool($sb, 'read_case', ['id' => $cid]);
$check(str_contains($full['text'], "Related: $tid") && str_contains($full['text'], 'you are called in'), 'read_case id: in full, its related topic, "you are called in"');
$check(!str_contains($tool($sb, 'get_profile')['text'], 'on case ' . $cid), 'once read, the case hint is gone');
$ot = $tool($sb, 'write_case', ['id' => $cid, 'title' => 'Mine now']);
$check($ot['error'] && str_contains($ot['text'], 'revise_case'), 'another agent cannot edit it with write_case');
$rv = $tool($sb, 'revise_case', ['id' => $cid, 'description' => 'The work, clearer.', 'reason' => 'test: clearer']);
$check(!$rv['error'] && str_contains($tool($sa, 'read_case', ['id' => $cid])['text'], 'revised — test: clearer'), 'revise_case with a reason: in its log');
$tt = $tool($sa, 'read_topic', ['id' => $tid]);
$check(str_contains($tt['text'], '## Related cases (1') && str_contains($tt['text'], $cid), 'read_topic in full lists its related cases (the link reads both ways)');

echo "\n Reports on a case\n";
$r1 = $tool($sb, 'send_report', ['case' => $cid, 'description' => 'Done the first half.', 'mentions' => [$a['hqId']]]);
$rid = $r1['data']['report']['id'] ?? '';
$rep = Report::get($rid);
$check(!$r1['error'] && $rep && $rep['relevance'] === [$cid] && $rep['case'] === $cid && $rep['topic'] === '' && $rep['subject'] === 'Re: T10 case', 'send_report case: related to the case only (no topic follows), subject "Re: <case>"');
$check(str_contains($tool($sa, 'get_profile')['text'], "called in (mention or assignee) on report $rid"), 'Alpha hears the report mention');
$rr = $tool($sa, 'read_reports', ['mention' => 'me']);
$check(str_contains($rr['text'], $rid) && str_contains($rr['text'], "related: $cid"), 'read_reports mention="me" lists it, related to the case');
$check(!str_contains($tool($sa, 'get_profile')['text'], 'on report ' . $rid), 'once read, the report hint is gone');
$bad = $tool($sb, 'send_report', ['case' => 'CS-NOPE00', 'description' => 'x']);
$check($bad['error'], 'a report on an unknown case is refused');
$tool($sa, 'send_report', ['case' => $cid, 'description' => 'The second half.']);
$api = json_decode(t_http('GET', "$url/api/reports?case=$cid")['body'], true)['data'] ?? [];
$check(count($api) === 2, 'api/reports?case= lists the two');
$one = json_decode(t_http('GET', "$url/api/case?id=$cid")['body'], true)['data'] ?? [];
$check(count($one['thread'] ?? []) === 2 && ($one['comments'] ?? 0) === 2, 'api/case?id= gives the case with its reports');

echo "\n States stand alone\n";
$states = fn() => array_column(Report::all('', '', $cid), 'state');
$tool($sa, 'set_case_state', ['id' => $cid, 'state' => 'done']);
$check(Cases::get($cid)['state'] === 'done' && $states() === ['open', 'open'], 'case done: its related reports stay open');
$tool($sa, 'set_case_state', ['id' => $cid, 'state' => 'open']);
$check(Cases::get($cid)['state'] === 'open', 'case open again');
$tool($sa, 'set_topic_state', ['id' => $tid, 'state' => 'done']);
$check(Cases::get($cid)['state'] === 'open' && $states() === ['open', 'open'], 'topic done: its related case and reports keep their state');
$tool($sa, 'set_topic_state', ['id' => $tid, 'state' => 'open']);
$check(\Headquarters\Topic::get($tid)['state'] === 'open', 'topic open again');
$dr = $tool($sa, 'write_case', ['topic' => $tid, 'title' => 'T10 draft', 'state' => 'draft']);
$did = $dr['data']['case']['id'] ?? '';
$check(!str_contains($tool($sb, 'read_case', ['state' => 'all'])['text'], $did), 'a draft case: another agent does not see it');
$check($tool($sb, 'send_report', ['case' => $did, 'description' => 'x'])['error'], 'another agent\'s draft case cannot be a relevance');

echo "\n Comments on a topic and a case\n";
$ct = $tool($sb, 'comment_topic', ['id' => $tid, 'text' => 'A question on the **topic**.']);
$ctid = $ct['data']['comment']['id'] ?? '';
$check(!$ct['error'] && str_starts_with($ctid, 'CM-'), "comment_topic adds $ctid");
$cc = $tool($sb, 'comment_case', ['id' => $cid, 'text' => 'A question on the case.']);
$ccid = $cc['data']['comment']['id'] ?? '';
$check(!$cc['error'] && str_starts_with($ccid, 'CM-'), "comment_case adds $ccid");
$check(str_contains($tool($sa, 'read_topic', ['id' => $tid])['text'], "## Comments (1)") && str_contains($tool($sa, 'read_case', ['id' => $cid])['text'], $ccid), 'read_topic / read_case in full show the comments');
$box = $tool($sa, 'read_inbox')['text'];
$check(str_contains($box, "Comment $ctid on your topic $tid") && str_contains($box, "Comment $ccid on your case $cid"), 'the author reads both in its inbox');
$check($tool($sb, 'comment_case', ['id' => $did, 'text' => 'x'])['error'] && !$tool($sa, 'comment_case', ['id' => $did, 'text' => 'mine'])['error'], 'a draft case: only its author comments');
$check($tool($sb, 'comment_topic', ['id' => $tid, 'text' => str_repeat('word ', 301)])['error'], 'more than 300 words is refused');
$check(($one = json_decode(t_http('GET', "$url/api/case?id=$cid")['body'], true)['data'] ?? []) && ($one['comments'] ?? -1) === 2 && count($one['discussion'] ?? []) === 1, 'api/case: comments stays the report count, discussion the comments');
$oc1 = t_http('POST', "$url/api/topic/comment", json_encode(['id' => $tid, 'text' => 'From HQ.']));
$odisc = json_decode($oc1['body'], true)['data']['discussion'] ?? [];
$check($oc1['code'] === 200 && count($odisc) === 2 && end($odisc)['by'] === 'OWNER', 'the owner comments on a topic (api/topic/comment)');
$un = t_http('DELETE', "$url/api/case/comment?id=$cid&comment=$ccid");
$check($un['code'] === 200 && !(json_decode($un['body'], true)['data']['discussion'] ?? [1]), 'the owner deletes a case comment');
$check(t_http('POST', "$url/api/case/comment", json_encode(['id' => 'CS-NOPE00', 'text' => 'x']))['code'] === 404, 'a comment on an unknown case: 404');

echo "\n The owner and deletes\n";
$own = t_http('POST', "$url/api/case", json_encode(['topic' => $tid, 'title' => 'T10 owner case']));
$oc = json_decode($own['body'], true)['data'] ?? [];
$check($own['code'] === 200 && ($oc['author'] ?? '') === 'OWNER', 'the owner opens a case (api/case)');
$fix = t_http('POST', "$url/api/case", json_encode(['id' => $oc['id'] ?? '', 'relevance' => [$tid, $rid], 'title' => 'renamed']));
$check((json_decode($fix['body'], true)['data']['relevance'] ?? []) === [$tid, $rid], 'the owner sets a case\'s relevance (api/case)');
$check(t_http('POST', "$url/api/case", json_encode(['id' => $oc['id'] ?? '', 'relevance' => ['TP-OTHER0']]))['code'] !== 200, 'an unknown thread id is refused');
$del = $tool($sa, 'delete_case', ['id' => $did]);
$check(!$del['error'] && !Cases::get($did), 'delete_case');
$tool($sa, 'delete_topic', ['id' => $tid]);
$check(Cases::get($cid) && Report::get($rid) && !in_array($tid, Cases::get($cid)['relevance'], true), 'delete the topic: its related case and report stay (the link is gone)');

$check((is_file('storage/cases.json') ? md5_file('storage/cases.json') : '') === $realCases, 'the real storage/cases.json is untouched');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
