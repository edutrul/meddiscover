<?php

namespace Drupal\med_eval;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Reads stored runs and records human judgments.
 *
 * Judgments live in their own columns (review_status, human_grade,
 * human_position). The retriever's original_position and the displayed
 * position are never changed, so every ranking can be compared later.
 */
final class ReviewStorage {

  public const STATUSES = ['pending', 'approved', 'rejected', 'corrected'];

  public const GRADES = [
    0 => 'Irrelevant',
    1 => 'Slightly relevant',
    2 => 'Relevant',
    3 => 'Highly relevant',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Runs, newest first.
   *
   * @param string|null $status
   *   Review status filter.
   * @param string|null $strategy
   *   Strategy filter.
   * @param int $limit
   *   Maximum rows; 0 for all.
   * @param int $offset
   *   Rows to skip.
   */
  public function listRuns(?string $status = NULL, ?string $strategy = NULL, int $limit = 50, int $offset = 0): array {
    $query = $this->database->select('med_eval_run', 'r')->fields('r')->orderBy('rid', 'DESC');
    if ($status === 'flagged') {
      $query->condition('review_flags', '', '<>')->condition('review_status', 'pending');
    }
    elseif ($status) {
      $query->condition('review_status', $status);
    }
    if ($strategy) {
      $query->condition('strategy', $strategy);
    }
    if ($limit) {
      $query->range($offset, $limit);
    }
    return $query->execute()->fetchAllAssoc('rid', \PDO::FETCH_ASSOC);
  }

  /**
   * Run counts by review status.
   */
  public function counts(): array {
    $counts = array_fill_keys(self::STATUSES, 0);
    foreach ($this->database->query('SELECT review_status, COUNT(*) AS n FROM {med_eval_run} GROUP BY review_status') as $row) {
      $counts[$row->review_status] = (int) $row->n;
    }
    $counts['flagged'] = (int) $this->database->query("SELECT COUNT(*) FROM {med_eval_run} WHERE review_flags <> '' AND review_status = 'pending'")->fetchField();
    return $counts;
  }

  /**
   * One run by UUID, or NULL.
   */
  public function loadRun(string $run_id): ?array {
    $run = $this->database->select('med_eval_run', 'r')->fields('r')->condition('run_id', $run_id)->execute()->fetchAssoc();
    return $run ?: NULL;
  }

  /**
   * Topics of a run in displayed order.
   */
  public function loadResults(int $rid): array {
    return $this->database->select('med_eval_result', 'e')
      ->fields('e')
      ->condition('rid', $rid)
      ->orderBy('position')
      ->execute()
      ->fetchAllAssoc('topic_id', \PDO::FETCH_ASSOC);
  }

  /**
   * Store a review.
   *
   * @param int $rid
   *   Run row ID.
   * @param string $status
   *   One of STATUSES.
   * @param array $topics
   *   Topic ID => ['grade' => 0–3 or NULL, 'position' => int]. Positions are
   *   renumbered 1..n in the given order of positions.
   * @param string $comment
   *   Reviewer comment.
   * @param string $corrected
   *   Corrected answer; required when $status is "corrected".
   * @param int $uid
   *   Reviewer user ID.
   */
  public function saveReview(int $rid, string $status, array $topics, string $comment, string $corrected, int $uid): void {
    if (!in_array($status, self::STATUSES, TRUE)) {
      throw new \InvalidArgumentException('Unknown review status.');
    }
    if ($status === 'corrected' && trim($corrected) === '') {
      throw new \InvalidArgumentException('A corrected answer is required.');
    }
    // Topic IDs can be numeric, so PHP array keys may be integers.
    $known = array_map('strval', array_keys($this->loadResults($rid)));
    uasort($topics, fn($a, $b) => (int) $a['position'] <=> (int) $b['position']);
    // Validate everything before the first write.
    foreach ($topics as $topic_id => $judgment) {
      if (!in_array((string) $topic_id, $known, TRUE)) {
        throw new \InvalidArgumentException('Unknown topic for this run.');
      }
      $grade = $judgment['grade'] ?? NULL;
      if ($grade !== NULL && $grade !== '' && !isset(self::GRADES[(int) $grade])) {
        throw new \InvalidArgumentException('Grades range from 0 to 3.');
      }
    }
    $transaction = $this->database->startTransaction();
    $position = 0;
    foreach ($topics as $topic_id => $judgment) {
      $grade = $judgment['grade'] ?? NULL;
      $this->database->update('med_eval_result')
        ->fields([
          'human_grade' => $grade === NULL || $grade === '' ? NULL : (int) $grade,
          'human_position' => ++$position,
        ])
        ->condition('rid', $rid)
        ->condition('topic_id', (string) $topic_id)
        ->execute();
    }
    $this->database->update('med_eval_run')
      ->fields([
        'review_status' => $status,
        'review_comment' => trim($comment) === '' ? NULL : trim($comment),
        'corrected_answer' => $status === 'corrected' ? trim($corrected) : NULL,
        'reviewer_uid' => $uid,
        'reviewed' => $this->time->getRequestTime(),
      ])
      ->condition('rid', $rid)
      ->execute();
    unset($transaction);
  }

  /**
   * Runs with their topics and judgments, for export.
   */
  public function export(?string $status = NULL): array {
    $runs = $this->listRuns($status, NULL, 0);
    $results = [];
    if ($runs) {
      $rows = $this->database->select('med_eval_result', 'e')->fields('e')->condition('rid', array_keys($runs), 'IN')->orderBy('rid')->orderBy('position')->execute();
      foreach ($rows as $row) {
        $results[$row->rid][] = (array) $row;
      }
    }
    $out = [];
    foreach ($runs as $rid => $run) {
      $item = $run;
      unset($item['rid'], $item['reviewer_uid']);
      foreach (['answer', 'config', 'timings'] as $json) {
        $item[$json] = $run[$json] === NULL ? NULL : json_decode($run[$json], TRUE);
      }
      $item['topics'] = array_map(function (array $row): array {
        unset($row['rid']);
        $row['ranks'] = json_decode($row['ranks'], TRUE);
        return $row;
      }, $results[$rid] ?? []);
      $out[] = $item;
    }
    return $out;
  }

  /**
   * One CSV row per run topic (runs without topics get one row).
   */
  public function exportCsvRows(?string $status = NULL): array {
    $header = [
      'run_id', 'created', 'query', 'strategy', 'route', 'answer_status', 'review_status', 'model',
      'tokens_in', 'tokens_out', 'total_ms', 'review_flags', 'topic_id', 'title', 'score', 'original_position',
      'position', 'human_position', 'human_grade', 'used_as_source', 'cited', 'review_comment',
    ];
    $rows = [$header];
    foreach ($this->export($status) as $run) {
      foreach ($run['topics'] ?: [[]] as $topic) {
        $rows[] = [
          $run['run_id'], gmdate('c', (int) $run['created']), $run['query'], $run['strategy'], $run['route'],
          $run['answer_status'], $run['review_status'], $run['model'], $run['tokens_in'], $run['tokens_out'],
          $run['timings']['total'] ?? NULL, $run['review_flags'], $topic['topic_id'] ?? NULL, $topic['title'] ?? NULL, $topic['score'] ?? NULL,
          $topic['original_position'] ?? NULL, $topic['position'] ?? NULL, $topic['human_position'] ?? NULL,
          $topic['human_grade'] ?? NULL, $topic['used_as_source'] ?? NULL, $topic['cited'] ?? NULL, $run['review_comment'],
        ];
      }
    }
    return $rows;
  }

}
