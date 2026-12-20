<?php

/**
 * The router of a snapshot's own php -S (core/Snapshot.php; here in bin/: never loaded with core/*.php): it serves one desk box and nothing else.
 *
 * HQ_SNAPSHOT_ROOT = the box folder. No HQ code runs here, no storage, no API: the page is drawn apart from the HQ
 * server (whose one php -S is busy waiting for the browser), and its CSP lets it load only this box and https (CDN
 * libraries): no request to HQ on 127.0.0.1 (its API), no other agent's box, no file:// on this machine.
 */
require dirname(__DIR__) . '/Desk.php';

$root = realpath((string) getenv('HQ_SNAPSHOT_ROOT'));
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

header("Content-Security-Policy: sandbox allow-scripts; default-src 'self' https: data: blob: 'unsafe-inline' 'unsafe-eval'; form-action 'none'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: null'); // the sandboxed page (origin "null") may load its own ES modules

// what the page told (the recorder below): its DOM, text, console, failed loads → the file Snapshot reads
if ($path === '/__hq_snapshot') {
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($out = (string) getenv('HQ_SNAPSHOT_OUT')) !== '') {
    file_put_contents($out, substr((string) file_get_contents('php://input'), 0, 4194304));
  }
  http_response_code(204);
  return true;
}

$full = $root ? realpath($root . '/' . ltrim(str_replace('\\', '/', $path), '/')) : false;
if ($full && is_dir($full)) {
  $full = realpath($full . '/index.html');
}
$type = $full ? (\Headquarters\Desk::EXT[strtolower(pathinfo($full, PATHINFO_EXTENSION))] ?? null) : null;
$inside = $full && $root && (strpos($full . DIRECTORY_SEPARATOR, rtrim($root, '\\/') . DIRECTORY_SEPARATOR) === 0);
if (!$inside || $type === null || !is_file($full) || preg_match('~(^|[\\\\/])\.~', substr($full, strlen($root)))) {
  http_response_code(404);
  header('Content-Type: text/plain; charset=utf-8');
  echo 'Not in this box.';
  return true;
}
header('Content-Type: ' . $type . (str_starts_with($type, 'text/') || $type === 'application/json' ? '; charset=utf-8' : ''));
if ($type !== 'text/html') {
  header('Content-Length: ' . filesize($full));
  readfile($full);
  return true;
}
// a page: a recorder first (headless Edge gives no stdout, Chrome's console log has no level): console, errors,
// failed or refused loads, then the DOM and text after its scripts, sent once to /__hq_snapshot
$recorder = <<<'JS'
<script id="hq-snapshot">(function(){var L=[],F=[],sent=0;function s(v){try{return typeof v==='string'?v:(v&&v.stack)?String(v.stack):JSON.stringify(v)}catch(e){return String(v)}}
['log','info','warn','error'].forEach(function(k){var o=console[k];console[k]=function(){if(L.length<60)L.push('['+(k==='warn'?'warning':k==='error'?'error':'log')+'] '+Array.prototype.map.call(arguments,s).join(' ').slice(0,300));return o.apply(console,arguments)}});
addEventListener('error',function(e){var t=e.target;if(t&&t!==window&&(t.src||t.href)){F.push('Failed to load '+(t.src||t.href))}else{L.push('[error] '+(e.message||'Error')+(e.filename?' ('+e.filename+':'+e.lineno+')':''))}},true);
addEventListener('unhandledrejection',function(e){L.push('[error] Unhandled rejection: '+s(e.reason).slice(0,300))});
document.addEventListener('securitypolicyviolation',function(e){F.push('Refused by the snapshot sandbox ('+e.effectiveDirective+'): '+e.blockedURI)});
function send(){if(sent)return;sent=1;try{navigator.sendBeacon('/__hq_snapshot',JSON.stringify({title:document.title,dom:document.documentElement.outerHTML,text:document.body?document.body.innerText:'',console:L,failed:F}))}catch(e){}}
addEventListener('load',function(){setTimeout(send,1500)});setTimeout(send,2500)})();</script>
JS;
$html = (string) file_get_contents($full);
if (preg_match('~<head\b[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE) || preg_match('~<!doctype[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE)) {
  $at = $m[0][1] + strlen($m[0][0]);
  $html = substr($html, 0, $at) . $recorder . substr($html, $at);
} else {
  $html = $recorder . $html;
}
header('Content-Length: ' . strlen($html));
echo $html;
return true;
