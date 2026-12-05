<?php

namespace Drupal\med_eval;

/**
 * Removes common direct identifiers from query text before storage.
 *
 * Pattern-based and conservative: emails, URLs, phone numbers, dates, long
 * digit sequences (record, ID or card numbers) and self-introduced names
 * ("my name is …", "me llamo …"). It cannot find every identifier, which is
 * why storage is opt-in and retention-limited.
 */
final class PiiRedactor {

  /**
   * Placeholder => pattern, applied in order.
   */
  private const PATTERNS = [
    '[EMAIL]' => '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u',
    '[URL]' => '#\b(?:https?://|www\.)\S+#i',
    '[DATE]' => '/\b(?:\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}|\d{1,2}[-\/.]\d{1,2}[-\/.]\d{2,4})\b/',
    '[ID]' => '/\b\d{6,}\b/',
    '[PHONE]' => '/(?<!\w)\+?\(?\d{1,4}\)?(?:[\s.-]?\(?\d{2,4}\)?){2,4}(?!\w)/',
    '[NAME]' => '/\b((?i:my name is|i am called|this is|me llamo|mi nombre es|soy))\s+\p{Lu}[\p{L}\'-]+(?:\s+\p{Lu}[\p{L}\'-]+)*/u',
  ];

  /**
   * Redact a text.
   *
   * @return array{0: string, 1: int}
   *   The redacted text and the number of replacements.
   */
  public function redact(string $text): array {
    $total = 0;
    foreach (self::PATTERNS as $placeholder => $pattern) {
      $text = preg_replace_callback($pattern, function (array $m) use ($placeholder, &$total): string {
        // Short number groups ("120 80", "type 2") are clinical, not phones.
        if ($placeholder === '[PHONE]' && preg_match_all('/\d/', $m[0]) < 7) {
          return $m[0];
        }
        $total++;
        // Keep the introducing phrase of a name, drop the name itself.
        return $placeholder === '[NAME]' ? $m[1] . ' ' . $placeholder : $placeholder;
      }, $text);
    }
    return [$text, $total];
  }

}
