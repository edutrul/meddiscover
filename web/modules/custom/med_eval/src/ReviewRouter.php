<?php

namespace Drupal\med_eval;

/**
 * Decides which stored runs a human should review first, and why.
 *
 * Flags are computed from the trace when the run is stored. They never
 * change what the visitor saw; they route runs to the "Flagged" queue of the
 * review dashboard.
 */
final class ReviewRouter {

  /**
   * Cosine similarity under which an answered semantic run is low evidence.
   *
   * The accept threshold is 0.62; answers grounded only slightly above it
   * deserve a second look.
   */
  public const MED_LOW_EVIDENCE = 0.66;

  /**
   * Flag => human-readable reason.
   */
  public const FLAGS = [
    'error' => 'The search failed',
    'unavailable' => 'Answer generation failed',
    'withheld' => 'Answer withheld by verification (invalid or unsafe)',
    'injection' => 'Prompt-injection attempt in the question',
    'insufficient_evidence' => 'Reranker found no relevant source',
    'low_evidence' => 'Answered from a weak semantic match',
    'dropped_statements' => 'Unsupported statements were removed',
    'uncited_top_topic' => 'The best retrieved topic was not cited',
    'rerank_failed' => 'Reranking failed; retriever order used',
    'diagnosis_seeking' => 'The question asks for a diagnosis or treatment',
    'pii_redacted' => 'The question contained personal data',
  ];

  /**
   * Wording that asks for a personal diagnosis or treatment decision.
   */
  public const MED_DIAGNOSIS_SEEKING = '/\b(do i have|have i got|what (do|could) i have|is (it|this) (cancer|serious)|what\'?s wrong with me|should i (take|stop|start)|how much .{0,20} should i take|diagnos\w*)\b/i';

  /**
   * Flags for one run.
   *
   * @param string $query
   *   The original query (not stored by this method).
   * @param array|null $response
   *   Strategy response.
   * @param string|null $error
   *   Exception class on failure.
   * @param int $redactions
   *   Number of redactions in the query.
   *
   * @return string[]
   *   Flag keys from FLAGS, in FLAGS order.
   */
  public function flags(string $query, ?array $response, ?string $error, int $redactions): array {
    $answer = $response['answer'] ?? [];
    $status = $answer['status'] ?? NULL;
    $reason = $answer['reason'] ?? NULL;
    $results = $response['results'] ?? [];
    $flags = [
      'error' => $error !== NULL,
      'unavailable' => $status === 'unavailable',
      'withheld' => $status === 'withheld',
      'injection' => $reason === 'injection_suspected',
      'insufficient_evidence' => $reason === 'insufficient_evidence',
      'low_evidence' => FALSE,
      'dropped_statements' => ($answer['dropped'] ?? 0) > 0,
      'uncited_top_topic' => FALSE,
      'rerank_failed' => ($response['generation']['rerank']['applied'] ?? TRUE) === FALSE,
      'diagnosis_seeking' => (bool) preg_match(self::MED_DIAGNOSIS_SEEKING, $query),
      'pii_redacted' => $redactions > 0,
    ];
    if ($status === 'answered') {
      $scores = [];
      foreach ($results as $result) {
        if (isset($result['ranks']['semantic']) && !isset($result['ranks']['lexical']) && isset($result['score'])) {
          $scores[] = (float) $result['score'];
        }
      }
      $flags['low_evidence'] = $scores && max($scores) < self::MED_LOW_EVIDENCE;
      $order = $response['generation']['retrieved_order'] ?? array_column($results, 'id');
      $cited = array_merge(...array_column($answer['statements'] ?? [], 'citations') ?: [[]]);
      $flags['uncited_top_topic'] = $order && !in_array($order[0], $cited, TRUE);
    }
    return array_keys(array_filter($flags));
  }

}
