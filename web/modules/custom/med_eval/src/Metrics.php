<?php

namespace Drupal\med_eval;

/**
 * Standard ranking metrics over one ranked list.
 *
 * Rankings are lists of topic IDs, best first. Relevance is a map of topic ID
 * to graded relevance (0–3, or 1 for binary labels); missing IDs count as 0.
 * A topic is "relevant" when its grade reaches the threshold (default 1; use
 * 2 with human grades so "slightly relevant" does not count).
 */
final class Metrics {

  /**
   * Share of the top K that is relevant (divides by K, not by results).
   */
  public static function precisionAtK(array $ranking, array $grades, int $k, int $threshold = 1): float {
    return count(self::relevantInTop($ranking, $grades, $k, $threshold)) / $k;
  }

  /**
   * Share of all relevant topics found in the top K; NULL with none.
   */
  public static function recallAtK(array $ranking, array $grades, int $k, int $threshold = 1): ?float {
    $total = count(array_filter($grades, fn($g) => $g >= $threshold));
    return $total ? count(self::relevantInTop($ranking, $grades, $k, $threshold)) / $total : NULL;
  }

  /**
   * Reciprocal rank of the first relevant topic in the top K, else 0.
   */
  public static function reciprocalRank(array $ranking, array $grades, int $k, int $threshold = 1): float {
    foreach (array_slice(array_values($ranking), 0, $k) as $i => $id) {
      if (($grades[$id] ?? 0) >= $threshold) {
        return 1 / ($i + 1);
      }
    }
    return 0.0;
  }

  /**
   * Returns 1 when any of the top K is relevant, else 0.
   */
  public static function hitRateAtK(array $ranking, array $grades, int $k, int $threshold = 1): float {
    return self::relevantInTop($ranking, $grades, $k, $threshold) ? 1.0 : 0.0;
  }

  /**
   * Normalized DCG with exponential gain (2^grade − 1); NULL with no gains.
   */
  public static function ndcgAtK(array $ranking, array $grades, int $k): ?float {
    $ideal = array_values(array_filter($grades, fn($g) => $g > 0));
    rsort($ideal);
    $idcg = self::dcg(array_slice($ideal, 0, $k));
    if ($idcg == 0) {
      return NULL;
    }
    $gains = array_map(fn($id) => $grades[$id] ?? 0, array_slice(array_values($ranking), 0, $k));
    return self::dcg($gains) / $idcg;
  }

  /**
   * Mean of non-NULL values, rounded; NULL for an empty list.
   */
  public static function mean(array $values, int $precision = 3): ?float {
    $values = array_filter($values, fn($v) => $v !== NULL);
    return $values ? round(array_sum($values) / count($values), $precision) : NULL;
  }

  /**
   * Nearest-rank percentile (p in 0–100); NULL for an empty list.
   */
  public static function percentile(array $values, float $p): ?float {
    $values = array_values(array_filter($values, fn($v) => $v !== NULL));
    if (!$values) {
      return NULL;
    }
    sort($values);
    return (float) $values[max(0, (int) ceil($p / 100 * count($values)) - 1)];
  }

  /**
   * Discounted cumulative gain of grades in rank order.
   */
  private static function dcg(array $grades): float {
    $sum = 0.0;
    foreach (array_values($grades) as $i => $grade) {
      $sum += (2 ** $grade - 1) / log($i + 2, 2);
    }
    return $sum;
  }

  /**
   * Relevant IDs among the top K.
   */
  private static function relevantInTop(array $ranking, array $grades, int $k, int $threshold): array {
    return array_filter(array_slice(array_values($ranking), 0, $k), fn($id) => ($grades[$id] ?? 0) >= $threshold);
  }

}
