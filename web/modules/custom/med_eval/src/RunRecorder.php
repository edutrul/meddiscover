<?php

namespace Drupal\med_eval;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\med_search\ConversationalSearch;

/**
 * Stores one search run and its retrieved topics, when enabled.
 *
 * The query is redacted before it reaches the database. Retrieved topics keep
 * the retriever's score and original position next to the position shown to
 * the visitor, so later stages (reranking, human ranking) never overwrite the
 * baseline.
 */
final class RunRecorder {

  /**
   * Med_search.settings keys that affect retrieval or generation.
   */
  public const CONFIG_KEYS = [
    'result_limit', 'threshold', 'lexical_min_match', 'hybrid_depth', 'hybrid_rrf_k',
    'rag_strategy', 'rag_sources', 'rag_source_chars', 'generation_max_tokens',
    'model_digest', 'generation_model_digest', 'rerank_enabled',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly UuidInterface $uuid,
    private readonly PiiRedactor $redactor,
    private readonly ReviewRouter $router = new ReviewRouter(),
  ) {}

  /**
   * Whether run storage is enabled.
   */
  public function isEnabled(): bool {
    return (bool) $this->configFactory->get('med_eval.settings')->get('enabled');
  }

  /**
   * Store a run.
   *
   * @param string $query
   *   Query as submitted; redacted here.
   * @param string $strategy
   *   Strategy ID.
   * @param string $route
   *   Routing decision (manual, ask, hybrid, urgent).
   * @param array|null $response
   *   Strategy response, or NULL on failure.
   * @param array $timings
   *   Milliseconds by stage.
   * @param string|null $error
   *   Exception class on failure.
   *
   * @return string|null
   *   The run UUID, or NULL when storage is disabled.
   */
  public function record(string $query, string $strategy, string $route, ?array $response, array $timings, ?string $error = NULL): ?string {
    if (!$this->isEnabled()) {
      return NULL;
    }
    [$redacted, $redactions] = $this->redactor->redact(trim($query));
    $answer = $response['answer'] ?? NULL;
    $generation = $response['generation'] ?? [];
    $usage = $generation['usage'] ?? [];
    // Reranking is a second model call; its tokens count toward the run.
    foreach (['input', 'output'] as $key) {
      if (isset($generation['rerank']['usage'][$key])) {
        $usage[$key] = ($usage[$key] ?? 0) + $generation['rerank']['usage'][$key];
      }
    }
    $run_id = $this->uuid->generate();

    $transaction = $this->database->startTransaction();
    $rid = $this->database->insert('med_eval_run')->fields([
      'run_id' => $run_id,
      'created' => $this->time->getRequestTime(),
      'query' => $redacted,
      'query_hash' => hash('sha256', mb_strtolower(preg_replace('/\s+/', ' ', $redacted))),
      'redactions' => $redactions,
      'review_flags' => implode(',', $this->router->flags($query, $response, $error, $redactions)),
      'strategy' => $strategy,
      'route' => $route,
      'answer_status' => $answer['status'] ?? NULL,
      'answer_reason' => isset($answer['reason']) ? (string) $answer['reason'] : (isset($answer['type']) ? (string) $answer['type'] : NULL),
      'answer' => $answer === NULL ? NULL : json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
      'model' => isset($generation['model']) ? $generation['model'] . (!empty($generation['rerank']['applied']) ? ' + ' . $generation['rerank']['id'] : '') : NULL,
      'config' => json_encode($this->configSnapshot(), JSON_THROW_ON_ERROR),
      'timings' => json_encode(array_map(fn($ms) => round((float) $ms, 2), $timings), JSON_THROW_ON_ERROR),
      'tokens_in' => $usage['input'] ?? NULL,
      'tokens_out' => $usage['output'] ?? NULL,
      'cost' => $this->cost($usage['input'] ?? NULL, $usage['output'] ?? NULL),
      'error' => $error === NULL ? NULL : mb_substr($error, 0, 255),
    ])->execute();

    $this->insertResults((int) $rid, $response, $answer, $generation);
    unset($transaction);
    return $run_id;
  }

  /**
   * Delete runs older than the retention period.
   *
   * @return int
   *   Number of runs deleted.
   */
  public function purge(): int {
    $days = (int) ($this->configFactory->get('med_eval.settings')->get('retention_days') ?: 30);
    $cutoff = $this->time->getRequestTime() - $days * 86400;
    $rids = $this->database->select('med_eval_run', 'r')->fields('r', ['rid'])->condition('created', $cutoff, '<')->execute()->fetchCol();
    if (!$rids) {
      return 0;
    }
    foreach (array_chunk($rids, 500) as $chunk) {
      $this->database->delete('med_eval_result')->condition('rid', $chunk, 'IN')->execute();
      $this->database->delete('med_eval_run')->condition('rid', $chunk, 'IN')->execute();
    }
    return count($rids);
  }

  /**
   * Cost from configured prices; NULL when the provider reported no tokens.
   */
  public function cost(?int $input, ?int $output): ?float {
    if ($input === NULL && $output === NULL) {
      return NULL;
    }
    $config = $this->configFactory->get('med_eval.settings');
    return round(($input ?? 0) / 1000 * (float) $config->get('cost_per_1k_input') + ($output ?? 0) / 1000 * (float) $config->get('cost_per_1k_output'), 6);
  }

  /**
   * Settings that shaped the run, plus a version of the system prompt.
   */
  public function configSnapshot(): array {
    $settings = $this->configFactory->get('med_search.settings');
    $snapshot = [];
    foreach (self::CONFIG_KEYS as $key) {
      $snapshot[$key] = $settings->get($key);
    }
    $snapshot['system_prompt_sha1'] = substr(sha1(ConversationalSearch::MED_SYSTEM_PROMPT), 0, 12);
    return $snapshot;
  }

  /**
   * Store retrieved topics with original and displayed positions.
   */
  private function insertResults(int $rid, ?array $response, ?array $answer, array $generation): void {
    $results = $response['results'] ?? [];
    if (!$results) {
      return;
    }
    $order = array_flip($generation['retrieved_order'] ?? array_column($results, 'id'));
    $sources = array_flip(array_values($generation['sources'] ?? []));
    $cited = [];
    foreach ($answer['statements'] ?? [] as $statement) {
      foreach ($statement['citations'] ?? [] as $id) {
        $cited[$id] = TRUE;
      }
    }
    $insert = $this->database->insert('med_eval_result')->fields([
      'rid',
      'topic_id',
      'nid',
      'title',
      'score',
      'ranks',
      'original_position',
      'position',
      'used_as_source',
      'cited',
    ]);
    $seen = [];
    foreach (array_values($results) as $i => $result) {
      $id = (string) ($result['id'] ?? '');
      if ($id === '' || isset($seen[$id])) {
        continue;
      }
      $seen[$id] = TRUE;
      $node = $result['node'] ?? NULL;
      $insert->values([
        'rid' => $rid,
        'topic_id' => mb_substr($id, 0, 64),
        'nid' => $node?->id(),
        'title' => mb_substr((string) ($node?->label() ?? $result['title'] ?? ''), 0, 255),
        'score' => isset($result['score']) ? (float) $result['score'] : NULL,
        'ranks' => json_encode($result['ranks'] ?? [], JSON_THROW_ON_ERROR),
        'original_position' => ($order[$id] ?? $i) + 1,
        'position' => $i + 1,
        'used_as_source' => (int) isset($sources[$id]),
        'cited' => (int) isset($cited[$id]),
        'rerank_position' => $result['ranks']['rerank'] ?? NULL,
        'rerank_score' => isset($result['rerank_score']) ? (float) $result['rerank_score'] : NULL,
      ]);
    }
    $insert->execute();
  }

}
