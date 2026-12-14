<?php
/**
 *   Role single: one active profile at a time holds it (an appointment, e.g. Arbiter). New, edit, unblock and the
 *   role switch to single are refused while another active profile holds it. No server: the models on a storage copy.
 *   php tests/t8-single.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Profile;
use Headquarters\Role;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};

$tmp = sys_get_temp_dir() . '/hq-t8-' . getmypid();
$copy = function ($from, $to) use (&$copy) {
  @mkdir($to, 0775, true);
  foreach (scandir($from) as $f) {
    if ($f === '.' || $f === '..' || $f === 'main-frame' || $f === 'caddy.json' || $f === 'desk') {
      continue;
    }
    is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
  }
};
$real = md5(implode(',', array_map('md5_file', glob('storage/roles/*.json'))));
$copy('storage', $tmp);
putenv("HQ_STORAGE=$tmp");
echo " storage copy $tmp\n\n";

[$single] = Role::save(['name' => 'Test Arbiter', 'instructions' => 'Judge.', 'single' => true]);
[$many] = Role::save(['name' => 'Test Worker', 'instructions' => 'Work.']);
$check($single['single'] === true && $many['single'] === false, 'single: true / false on the role (default false)');

[$a, $e] = Profile::save(['name' => 'Pebble Harbor', 'role' => $single['id'], 'description' => 'First.']);
$check($a && !$e, 'the first active profile takes the single role' . ($e ? ': ' . implode(' ', $e) : ''));
[$b, $e] = Profile::save(['name' => 'Tundra Copper', 'role' => $single['id'], 'description' => 'Second.']);
$check(!$b && str_contains(implode(' ', $e), 'single'), 'a second profile with the single role is refused');

[$c] = Profile::save(['name' => 'Moss Lantern', 'role' => $many['id'], 'description' => 'Worker.']);
[, $e] = Profile::save(['id' => $c['id'], 'role' => $single['id']]);
$check((bool) $e, 'moving another profile into the single role is refused');

[$blocked, $e] = Profile::save(['id' => $c['id'], 'role' => $single['id'], 'active' => false]);
$check($blocked && !$e, 'a blocked profile may carry the role (not active)');
[, $e] = Profile::save(['id' => $c['id'], 'active' => true]);
$check((bool) $e, 'unblocking it while the holder is active is refused');

[$a2, $e] = Profile::save(['id' => $a['id'], 'description' => 'First, edited.']);
$check($a2 && !$e, 'the holder itself still saves');
Profile::save(['id' => $a['id'], 'active' => false]);
[$c2, $e] = Profile::save(['id' => $c['id'], 'active' => true]);
$check($c2 && !$e, 'the owner moves it: block the holder, the other one takes it');

[$m2] = Profile::save(['name' => 'Fern Ledger', 'role' => $many['id'], 'description' => 'Worker two.']);
[$m3] = Profile::save(['name' => 'Rook Meadow', 'role' => $many['id'], 'description' => 'Worker three.']);
[, $e] = Role::save(['id' => $many['id'], 'single' => true]);
$check((bool) $e && str_contains(implode(' ', $e), '2 do now'), 'a role held by several cannot be made single');
Profile::save(['id' => $m3['id'], 'active' => false]);
[$r, $e] = Role::save(['id' => $many['id'], 'single' => true]);
$check($r && !$e, 'one holder left: the role becomes single');

$check(md5(implode(',', array_map('md5_file', glob('storage/roles/*.json')))) === $real, 'the real storage is untouched (HQ_STORAGE)');
echo "\n" . ($fail ? "$fail check(s) failed" : 'all checks pass') . "\n";
exit($fail ? 1 : 0);
