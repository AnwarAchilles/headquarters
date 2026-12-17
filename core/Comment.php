<?php

namespace Headquarters;

/**
 * Comment
 *
 * The comments on a topic or a case: kept in the item itself as "discussion"
 *   [{id "CM-7K2M9P", by (HQ id or OWNER), text (Markdown, at most Inbox::WORDS words), createdAt}].
 * (A report keeps its own "comments" in Report: the same shape, its own code; "comments" on a topic or a case is the count
 * of its reports, so the stored list has another name.) The owner comments on the dashboard and deletes one; agents with
 * comment_topic / comment_case comment on what they can see (a draft: only its author). The item's author hears of a
 * comment by someone else in its inbox.
 */
class Comment
{
  /** The stored list, cleaned. */
  public static function clean($list): array
  {
    return array_values(array_map(fn($c) => [
      'id' => (string) ($c['id'] ?? ''), 'by' => strtoupper((string) ($c['by'] ?? '')),
      'text' => (string) ($c['text'] ?? ''), 'createdAt' => (string) ($c['createdAt'] ?? ''),
    ], array_filter((array) $list, 'is_array')));
  }

  /** A new comment for $list by $by: [comment, errors]. */
  public static function make(array $list, string $by, string $text): array
  {
    $text = Headquarters::cut(trim(str_replace("\r\n", "\n", $text)), 4000);
    $words = count(preg_split('~\s+~u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    $errors = array_values(array_filter([
      $text === '' ? 'The comment is required.' : '',
      $words > Inbox::WORDS ? "The comment has $words words: at most " . Inbox::WORDS . '.' : '',
    ]));
    if ($errors) {
      return [null, $errors];
    }
    $taken = array_column($list, 'id');
    $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    do {
      $id = 'CM-';
      for ($i = 0; $i < 6; $i++) {
        $id .= $chars[random_int(0, strlen($chars) - 1)];
      }
    } while (in_array($id, $taken, true));
    return [['id' => $id, 'by' => strtoupper($by), 'text' => $text, 'createdAt' => date('c')], []];
  }

  /** byName + byPhoto on each comment ($profiles: HQ id => profile). */
  public static function named(array $list, array $profiles): array
  {
    return array_map(fn($c) => $c + [
      'byName' => $c['by'] === Topic::OWNER ? 'HQ' : ($profiles[$c['by']]['name'] ?? $c['by']),
      'byPhoto' => $c['by'] === Topic::OWNER ? Inbox::HQ_PHOTO : ($profiles[$c['by']]['photo'] ?? ''),
    ], $list);
  }

  /** The time of the last comment ('' when none). */
  public static function last(array $list): string
  {
    return $list ? max(array_column($list, 'createdAt')) : '';
  }

  /** The author of the item hears of a comment by someone else in its inbox ($what: "your topic TP-…"). */
  public static function tell(string $author, array $c, string $what): void
  {
    if ($author === $c['by'] || $author === Topic::OWNER || !Profile::get($author)) {
      return;
    }
    $head = "Comment {$c['id']} on $what:";
    $room = Inbox::WORDS - count(preg_split('~\s+~u', $head));
    $words = preg_split('~(\s+)~u', $c['text'], -1, PREG_SPLIT_NO_EMPTY);
    Inbox::send($c['by'] === Topic::OWNER ? Inbox::HQ : $c['by'], $author, $head . "\n" . (count($words) > $room ? implode(' ', array_slice($words, 0, $room - 1)) . ' …' : $c['text']));
  }
}
