<?php

namespace Headquarters;

/**
 * Upload
 *
 * A photo in pieces, for an agent that has the image file but no internet (a code sandbox): it sends base64 chunks through
 * MCP and HQ puts them together.
 *   start   {size, sha256, chunk_size?}  → {upload_id, chunk_size, chunks, expiresAt}
 *   chunk   {upload_id, index, data, sha256}   each chunk is checked on arrival (its size and its own sha256); sending an
 *           index again replaces it
 *   finish  {upload_id}   joins the chunks, checks the whole file's sha256, stores the photo; idempotent (a repeat answers
 *           the same result, no second file)
 * Limits: the file ≤ 5 MB, a chunk 16–64 KB (default 48 KB, decoded bytes), at most 128 chunks, 3 open uploads per profile,
 * 30 minutes per upload. Kept in storage/uploads/<upload_id>/ (meta.json + <index>.part).
 */
class Upload
{
  public const TTL = 1800;
  public const CHUNK_MIN = 16384;
  public const CHUNK_MAX = 65536;
  public const CHUNK_DEFAULT = 49152;
  public const MAX_CHUNKS = 128; // 5 MB in 48 KB chunks = 107
  public const MAX_OPEN = 3;

  private static function dir(string $id = ''): string
  {
    $dir = Headquarters::storage() . '/uploads';
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    return $id === '' ? $dir : "$dir/$id";
  }

  private static function meta(string $id): ?array
  {
    if (!preg_match('~^up-[a-f0-9]{16}$~', $id) || !is_file(self::dir($id) . '/meta.json')) {
      return null;
    }
    $m = json_decode((string) file_get_contents(self::dir($id) . '/meta.json'), true);
    return is_array($m) && ($m['exp'] ?? 0) > time() ? $m : null;
  }

  private static function save(array $m): void
  {
    file_put_contents(self::dir($m['id']) . '/meta.json', json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
  }

  private static function remove(string $id): void
  {
    foreach (glob(self::dir($id) . '/*') ?: [] as $f) {
      @unlink($f);
    }
    @rmdir(self::dir($id));
  }

  /** Forget expired uploads. */
  private static function sweep(): void
  {
    foreach (glob(self::dir() . '/up-*', GLOB_ONLYDIR) ?: [] as $dir) {
      $m = json_decode((string) @file_get_contents("$dir/meta.json"), true);
      if (!is_array($m) || ($m['exp'] ?? 0) <= time()) {
        self::remove(basename($dir));
      }
    }
  }

  /** base64 (line breaks, URL-safe, no padding, a data: prefix: all fine) → bytes, or null. */
  private static function decode(string $data): ?string
  {
    $data = preg_replace('~^data:[^,]*,~', '', trim($data));
    $b64 = strtr(preg_replace('~\s+~', '', $data), '-_', '+/');
    $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
    $bytes = base64_decode($b64, true);
    return is_string($bytes) ? $bytes : null;
  }

  private static function chunkSize(array $m, int $index): int
  {
    return $index < $m['chunks'] - 1 ? $m['chunkSize'] : $m['size'] - $m['chunkSize'] * ($m['chunks'] - 1);
  }

  private static function received(array $m): array
  {
    $have = [];
    for ($i = 0; $i < $m['chunks']; $i++) {
      if (is_file(self::dir($m['id']) . "/$i.part")) {
        $have[] = $i;
      }
    }
    return $have;
  }

  private static function state(array $m): array
  {
    $have = $m['photo'] !== '' ? range(0, $m['chunks'] - 1) : self::received($m);
    return [
      'upload_id' => $m['id'], 'target' => (string) ($m['target'] ?? $m['profile']), 'size' => $m['size'], 'chunk_size' => $m['chunkSize'], 'chunks' => $m['chunks'],
      'received' => count($have), 'missing' => array_values(array_diff(range(0, $m['chunks'] - 1), $have)),
      'finished' => $m['photo'] !== '', 'photo' => $m['photo'], 'expiresAt' => date('c', $m['exp']),
    ];
  }

  /** Open an upload of a photo by $profile (it owns the upload) for $target (default: itself). Returns [state, error]. */
  public static function start(string $profile, array $in, string $target = ''): array
  {
    self::sweep();
    $size = (int) ($in['size'] ?? 0);
    $sha = strtolower(trim((string) ($in['sha256'] ?? '')));
    $chunk = (int) ($in['chunk_size'] ?? self::CHUNK_DEFAULT) ?: self::CHUNK_DEFAULT;
    if ($size < 1 || $size > Profile::PHOTO_BYTES) {
      return [null, 'size must be the file size in bytes, 1 to ' . Profile::PHOTO_BYTES . ' (5 MB).'];
    }
    if (!preg_match('~^[a-f0-9]{64}$~', $sha)) {
      return [null, 'sha256 must be the hex SHA-256 of the whole file (64 characters).'];
    }
    if ($chunk < self::CHUNK_MIN || $chunk > self::CHUNK_MAX) {
      return [null, 'chunk_size must be ' . self::CHUNK_MIN . ' to ' . self::CHUNK_MAX . ' bytes (default ' . self::CHUNK_DEFAULT . ').'];
    }
    $chunks = (int) ceil($size / $chunk);
    if ($chunks > self::MAX_CHUNKS) {
      return [null, "That makes $chunks chunks; at most " . self::MAX_CHUNKS . ': use a bigger chunk_size.'];
    }
    $open = 0;
    foreach (glob(self::dir() . '/up-*/meta.json') ?: [] as $f) {
      $m = json_decode((string) file_get_contents($f), true);
      $open += is_array($m) && ($m['profile'] ?? '') === $profile && ($m['photo'] ?? '') === '' ? 1 : 0;
    }
    if ($open >= self::MAX_OPEN) {
      return [null, 'You already have ' . self::MAX_OPEN . ' open uploads: finish one, or wait 30 minutes.'];
    }
    $id = 'up-' . bin2hex(random_bytes(8));
    @mkdir(self::dir($id), 0775, true);
    $m = ['id' => $id, 'profile' => $profile, 'target' => $target !== '' ? $target : $profile, 'size' => $size, 'sha256' => $sha, 'chunkSize' => $chunk, 'chunks' => $chunks,
      'photo' => '', 'exp' => time() + self::TTL, 'createdAt' => date('c')];
    self::save($m);
    return [self::state($m), ''];
  }

  /** One chunk: {upload_id, index, data (base64), sha256 (of this chunk's bytes)}. Returns [state, error]. */
  public static function chunk(string $profile, array $in): array
  {
    $m = self::meta((string) ($in['upload_id'] ?? ''));
    if (!$m || $m['profile'] !== $profile) {
      return [null, 'Unknown or expired upload_id: call photo_upload_start again.'];
    }
    if ($m['photo'] !== '') {
      return [self::state($m), ''];
    }
    $index = filter_var($in['index'] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || $index < 0 || $index >= $m['chunks']) {
      return [null, 'index must be 0 to ' . ($m['chunks'] - 1) . '.'];
    }
    $bytes = self::decode((string) ($in['data'] ?? ''));
    if ($bytes === null || $bytes === '') {
      return [null, "Chunk $index: data is not valid base64."];
    }
    $want = self::chunkSize($m, $index);
    if (strlen($bytes) !== $want) {
      return [null, "Chunk $index: " . strlen($bytes) . " bytes arrived, $want expected (bytes " . ($index * $m['chunkSize']) . '–' . ($index * $m['chunkSize'] + $want - 1) . ' of the file). Send it again.'];
    }
    $sha = strtolower(trim((string) ($in['sha256'] ?? '')));
    if ($sha !== '' && !hash_equals($sha, hash('sha256', $bytes))) {
      return [null, "Chunk $index: its sha256 does not match (it changed on the way). Send it again."];
    }
    file_put_contents(self::dir($m['id']) . "/$index.part", $bytes, LOCK_EX);
    return [self::state($m), ''];
  }

  /** Join, check, store the photo. Idempotent. Returns [state, error]. */
  public static function finish(string $profile, array $in): array
  {
    $m = self::meta((string) ($in['upload_id'] ?? ''));
    if (!$m || $m['profile'] !== $profile) {
      return [null, 'Unknown or expired upload_id: call photo_upload_start again.'];
    }
    if ($m['photo'] !== '') {
      return [self::state($m), '']; // finished before: the same answer, no second file
    }
    $state = self::state($m);
    if ($state['missing']) {
      return [null, 'Missing chunks: ' . implode(', ', $state['missing']) . '. Send them, then finish again.'];
    }
    $bytes = '';
    for ($i = 0; $i < $m['chunks']; $i++) {
      $bytes .= (string) file_get_contents(self::dir($m['id']) . "/$i.part");
    }
    if (!hash_equals($m['sha256'], hash('sha256', $bytes))) {
      return [null, 'The joined file does not match the sha256 given at start (every chunk matched its own: the start sha256 or size may be wrong). Start again.'];
    }
    [$p, $error] = Profile::photo((string) ($m['target'] ?? '') !== '' ? $m['target'] : $profile, base64_encode($bytes));
    if ($error !== '') {
      return [null, $error];
    }
    foreach (glob(self::dir($m['id']) . '/*.part') ?: [] as $f) {
      @unlink($f);
    }
    $m['photo'] = $p['photo'];
    self::save($m);
    return [self::state($m), ''];
  }
}
