<?php

namespace Drupal\med_eval;

use Drupal\Core\Database\Connection;

/**
 * Metrics over stored runs: human-labeled retrieval quality and operations.
 *
 * Retrieval metrics use reviewer grades (relevant = grade 2 or 3) and compare
 * every stored ranking of the same run against the same labels, so a new
 * ranking stage can be judged against the retriever and the reviewer.
 */
final class EvalReport {

  /**
   * Ranking columns: label => column, best first ascending.
   */
  public const RANKINGS = [
    'retriever' => 'original_position',
    'reranked' => 'rerank_position',
    'displayed' => 'position',
    'human' => 'human_position',
  ];

  public function __construct(private readonly Connection $database) {}

  /**
   * Retrieval metrics per ranking over runs with at least one human grade.
   */
  public function humanLabeled(): array {
    $runs = [];
    $query = $this->database->select('med_eval_result', 'e');
    $query->join('med_eval_run', 'r', 'r.rid = e.rid');
    $query->fields('e')->fields('r', ['strategy'])->isNotNull('e.human_grade');
    $graded = $query->execute()->fetchCol(0);
    if (!$graded) {
      return ['runs' => 0, 'rankings' => []];
    }
    $rows = $this->database->select('med_eval_result', 'e')->fields('e')->condition('rid', array_unique($graded), 'IN')->execute();
    foreach ($rows as $row) {
      $runs[$row->rid][] = (array) $row;
    }
    $metrics = [];
    foreach ($runs as $results) {
      $grades = array_map('intval', array_column(array_filter($results, fn($r) => $r['human_grade'] !== NULL), 'human_grade', 'topic_id'));
      foreach (self::RANKINGS as $label => $column) {
        $ranking = self::ranking($results, $column);
        if ($ranking === NULL) {
          continue;
        }
        $metrics[$label]['p@3'][] = Metrics::precisionAtK($ranking, $grades, 3, 2);
        $metrics[$label]['mrr@5'][] = Metrics::reciprocalRank($ranking, $grades, 5, 2);
        $metrics[$label]['ndcg@3'][] = Metrics::ndcgAtK($ranking, $grades, 3);
        $metrics[$label]['ndcg@5'][] = Metrics::ndcgAtK($ranking, $grades, 5);
        $metrics[$label]['hit@1'][] = Metrics::hitRateAtK($ranking, $grades, 1, 2);
        $metrics[$label]['hit@3'][] = Metrics::hitRateAtK($ranking, $grades, 3, 2);
      }
    }
    return [
      'runs' => count($runs),
      'rankings' => array_map(fn($m) => array_map([Metrics::class, 'mean'], $m) + ['runs' => count($m['p@3'])], $metrics),
    ];
  }

  /**
   * Operational metrics and outcomes over runs since a timestamp.
   */
  public function operational(int $since): array {
    $runs = $this->database->select('med_eval_run', 'r')
      ->fields('r', [
        'strategy',
        'answer_status',
        'review_status',
        'timings',
        'tokens_in',
        'tokens_out',
        'cost',
        'error',
      ])
      ->condition('created', $since, '>=')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $by_strategy = [];
    foreach ($runs as $run) {
      $by_strategy[$run['strategy']][] = $run;
    }
    $summarize = function (array $list): array {
      $timings = array_map(fn($r) => json_decode($r['timings'], TRUE) ?: [], $list);
      $generated = array_filter($list, fn($r) => $r['tokens_in'] !== NULL);
      return [
        'runs' => count($list),
        'total_ms_p50' => Metrics::percentile(array_column($timings, 'total'), 50),
        'total_ms_p95' => Metrics::percentile(array_column($timings, 'total'), 95),
        'generation_ms_p50' => Metrics::percentile(array_column($timings, 'generation'), 50),
        'tokens_in_mean' => Metrics::mean(array_column($generated, 'tokens_in'), 1),
        'tokens_out_mean' => Metrics::mean(array_column($generated, 'tokens_out'), 1),
        'cost_usd' => array_sum(array_map('floatval', array_column($list, 'cost'))),
        'error_rate' => Metrics::mean(array_map(fn($r) => $r['error'] ? 1 : 0, $list)),
      ];
    };
    $outcomes = array_count_values(array_map(fn($r) => $r['error'] ? 'error' : ($r['answer_status'] ?? 'list only'), $runs));
    $reviews = array_count_values(array_column($runs, 'review_status'));
    $decided = ($reviews['approved'] ?? 0) + ($reviews['rejected'] ?? 0) + ($reviews['corrected'] ?? 0);
    ksort($by_strategy);
    return [
      'all' => $summarize($runs),
      'by_strategy' => array_map($summarize, $by_strategy),
      'outcomes' => $outcomes,
      'reviews' => $reviews,
      'approval_rate' => $decided ? round(($reviews['approved'] ?? 0) / $decided, 3) : NULL,
    ];
  }

  /**
   * Topic IDs ordered by a position column; NULL when a position is missing.
   */
  public static function ranking(array $results, string $column): ?array {
    foreach ($results as $result) {
      if ($result[$column] === NULL) {
        return NULL;
      }
    }
    usort($results, fn($a, $b) => (int) $a[$column] <=> (int) $b[$column]);
    return array_map('strval', array_column($results, 'topic_id'));
  }

}
