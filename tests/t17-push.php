<?php
/**
 *   Web Push (core/WebPush.php): the payload is encrypted as RFC 8291 says (a browser decrypts it here, the way it would),
 *   the VAPID JWT (RFC 8292) verifies with HQ's public key, only known push services are taken, 404 / 410 drop a
 *   subscription, a note to HQ pushes at once. The send goes to a fake transport: no network. Storage: a copy.
 *   php tests/t17-push.php
 */
require __DIR__ . '/lib.php';

use Headquarters\Inbox;
use Headquarters\WebPush;

$fail = 0;
$check = function (bool $ok, string $text) use (&$fail) {
  t_line($ok, $text);
  $fail += $ok ? 0 : 1;
};
$tmp = sys_get_temp_dir() . '/hq-t17-' . getmypid();
@mkdir($tmp, 0775, true);
putenv("HQ_STORAGE=$tmp");
echo " storage $tmp\n\n";

// a browser: its own key pair + auth secret
$ua = WebPush::newKey();
$uaPoint = WebPush::point($ua);
$auth = random_bytes(16);
$sub = fn($endpoint) => ['endpoint' => $endpoint, 'keys' => ['p256dh' => WebPush::b64($uaPoint), 'auth' => WebPush::b64($auth)]];
$decrypt = function (string $body) use ($ua, $uaPoint, $auth) {
  $salt = substr($body, 0, 16);
  $rs = unpack('N', substr($body, 16, 4))[1];
  $len = ord($body[20]);
  $as = substr($body, 21, $len);
  $rest = substr($body, 21 + $len);
  $shared = openssl_pkey_derive(WebPush::pointKey($as), $ua, 32);
  $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPoint . $as, $auth);
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
  $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
  $plain = openssl_decrypt(substr($rest, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($rest, -16));
  return [$rs, $plain === false ? null : rtrim($plain, "\x02")];
};

echo " Payload and VAPID\n";
// RFC 8291 Appendix A / section 5: the published example, byte for byte (header + ciphertext)
$ecKey = fn(string $priv, string $pub) => openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode(
  hex2bin('30770201010420') . $priv . hex2bin('a00a06082a8648ce3d030107a144034200') . $pub), 64, "\n") . "-----END EC PRIVATE KEY-----\n");
$asKey = $ecKey(WebPush::unb64('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), WebPush::unb64('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'));
$body = WebPush::encrypt(WebPush::unb64('V2hlbiBJIGdyb3cgdXAsIEkgd2FudCB0byBiZSBhIHdhdGVybWVsb24'),
  'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'BTBZMqHH6r4Tts7J_aSIgg', WebPush::unb64('DGv6ra1nlYgDCS1FRnbzlw'), $asKey);
$want = WebPush::unb64('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN');
$check($asKey && strlen($want) === 144 && $body === $want, 'aes128gcm: the RFC 8291 example, byte for byte');
[$rs, $plain] = $decrypt(WebPush::encrypt('{"title":"hi"}', WebPush::b64($uaPoint), WebPush::b64($auth)));
$check($rs === 4096 && $plain === '{"title":"hi"}', 'aes128gcm: the browser decrypts what HQ sent');
$check(WebPush::encrypt('x', WebPush::b64($uaPoint), WebPush::b64($auth)) !== WebPush::encrypt('x', WebPush::b64($uaPoint), WebPush::b64($auth)), 'a new salt and key every message');
$jwt = WebPush::jwt('https://fcm.googleapis.com/fcm/send/abc');
[$h, $c, $s] = explode('.', $jwt);
$claims = json_decode(WebPush::unb64($c), true);
$raw = WebPush::unb64($s);
$int = fn($b) => (ord(ltrim($b, "\0")[0] ?? "\0") > 127 ? "\0" : '') . ltrim($b, "\0");
[$r, $ss] = [$int(substr($raw, 0, 32)), $int(substr($raw, 32))];
$der = "\x30" . chr(4 + strlen($r) + strlen($ss)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($ss)) . $ss;
$pub = WebPush::pointKey(WebPush::unb64(WebPush::publicKey()));
$check(openssl_verify("$h.$c", $der, $pub, OPENSSL_ALGO_SHA256) === 1, 'the VAPID JWT verifies with HQ\'s public key (ES256)');
$check($claims['aud'] === 'https://fcm.googleapis.com' && $claims['exp'] > time() && $claims['exp'] <= time() + 86400, 'its audience is the push service, it expires within a day');
$check(!str_contains(json_encode(WebPush::all()), 'PRIVATE') && is_file("$tmp/push.key"), 'the private key stays in storage/push.key');

echo "\n Subscriptions\n";
foreach (['http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://evil.example/x', 'https://fcm.googleapis.com.evil.example/x', 'https://fcm.googleapis.com:8443/x'] as $bad) {
  $check(WebPush::subscribe($sub($bad))[0] === null, "refused: $bad");
}
$check(WebPush::subscribe(['endpoint' => 'https://fcm.googleapis.com/fcm/send/x', 'keys' => ['p256dh' => 'AAAA', 'auth' => 'BBBB']])[0] === null, 'refused: bad keys');
[$a] = WebPush::subscribe($sub('https://fcm.googleapis.com/fcm/send/aaa'), 'Chrome');
[$b] = WebPush::subscribe($sub('https://updates.push.services.mozilla.com/wpush/v2/bbb'), 'Firefox');
[$w] = WebPush::subscribe($sub('https://wns2-par02p.notify.windows.com/w/?token=ccc'), 'Edge');
$check($a && $b && $w && count(WebPush::all()) === 3, 'Chrome, Firefox and Edge subscribed');
WebPush::subscribe($sub('https://fcm.googleapis.com/fcm/send/aaa'), 'Chrome again');
$check(count(WebPush::all()) === 3, 'the same endpoint again replaces it');
$check(!str_contains(json_encode(WebPush::all()), WebPush::b64($auth)), 'the list shows no keys');

echo "\n Sending\n";
$posts = [];
WebPush::$transport = function ($url, $headers, $body) use (&$posts, $decrypt) {
  $posts[] = ['url' => $url, 'headers' => $headers, 'plain' => $decrypt($body)[1]];
  return str_contains($url, 'mozilla') ? 410 : 201;
};
[$sent, $dropped] = WebPush::notify(['title' => 'Test', 'body' => 'Hello', 'tag' => 'MS-1', 'url' => '/profiles']);
$msg = json_decode((string) ($posts[0]['plain'] ?? ''), true);
$check(count($posts) === 3 && $sent === 2 && $dropped === 1, 'pushed to three: two took it, one was gone (410)');
$check(($msg['title'] ?? '') === 'Test' && ($msg['tag'] ?? '') === 'MS-1' && ($msg['url'] ?? '') === '/profiles', 'the payload carries title, tag (one per item) and the link');
$hdr = implode("\n", $posts[0]['headers'] ?? []);
$check(str_contains($hdr, 'Content-Encoding: aes128gcm') && str_contains($hdr, 'Authorization: vapid t=') && str_contains($hdr, 'TTL: '), 'headers: aes128gcm, vapid, TTL');
$check(count(WebPush::all()) === 2 && !in_array($b, array_column(WebPush::all(), 'id'), true), 'the gone subscription (410) is removed');
WebPush::$transport = fn() => 500;
for ($i = 0; $i < WebPush::MAX_FAILS; $i++) {
  WebPush::notify(['title' => 'x']);
}
$check(count(WebPush::all()) === 0, 'failing ' . WebPush::MAX_FAILS . ' times in a row drops it');

echo "\n A note to HQ pushes at once\n";
WebPush::subscribe($sub('https://fcm.googleapis.com/fcm/send/ddd'), 'Chrome');
$posts = [];
WebPush::$transport = function ($url, $headers, $body) use (&$posts, $decrypt) {
  $posts[] = json_decode((string) $decrypt($body)[1], true);
  return 201;
};
[$m] = Inbox::send('HQ-TEST01', Inbox::HQ, 'The build is green.');
$check(count($posts) === 1 && str_contains($posts[0]['body'] ?? '', 'The build is green.') && ($posts[0]['tag'] ?? '') === ($m['id'] ?? '?'), 'send_message to HQ: a push with the note, tagged with its id');
$posts = [];
Inbox::send('HQ-TEST01', 'HQ-TEST02', 'Agent to agent.');
$check(!$posts, 'agent to agent: no push');
$check(WebPush::remove($m['id'] ?? 'x') === false && WebPush::remove(WebPush::all()[0]['id']) && !WebPush::all(), 'remove by id');

echo "\n" . ($fail ? "$fail failed" : 'all passed') . "\n";
exit($fail ? 1 : 0);
