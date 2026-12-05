<?php

namespace Drupal\Tests\med_eval\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\med_eval\Metrics;
use PHPUnit\Framework\Attributes\Group;

/**
 * Hand-computed values for the ranking metrics.
 */
#[Group('med_eval')]
final class MetricsTest extends UnitTestCase {

  /**
   * Binary labels: relevant topics b and d, found at ranks 2 and 4.
   */
  public function testBinaryMetrics(): void {
    $ranking = ['a', 'b', 'c', 'd', 'e'];
    $grades = ['b' => 1, 'd' => 1, 'z' => 1];
    $this->assertSame(0.4, Metrics::precisionAtK($ranking, $grades, 5));
    $this->assertSame(1 / 3, Metrics::precisionAtK($ranking, $grades, 3));
    $this->assertSame(2 / 3, Metrics::recallAtK($ranking, $grades, 5));
    $this->assertSame(0.5, Metrics::reciprocalRank($ranking, $grades, 5));
    $this->assertSame(0.0, Metrics::reciprocalRank($ranking, $grades, 1));
    $this->assertSame(0.0, Metrics::hitRateAtK($ranking, $grades, 1));
    $this->assertSame(1.0, Metrics::hitRateAtK($ranking, $grades, 2));
    $this->assertNull(Metrics::recallAtK($ranking, [], 5));
  }

  /**
   * Graded NDCG: gains 2^g − 1, log2(rank + 1) discount.
   */
  public function testGradedNdcg(): void {
    $grades = ['a' => 1, 'b' => 3, 'c' => 2];
    // Ideal order b, c, a: 7 + 3/log2(3) + 1/2.
    $idcg = 7 + 3 / log(3, 2) + 0.5;
    $dcg = 1 + 7 / log(3, 2) + 3 / 2;
    $this->assertEqualsWithDelta($dcg / $idcg, Metrics::ndcgAtK(['a', 'b', 'c'], $grades, 3), 1e-12);
    $this->assertEqualsWithDelta(1.0, Metrics::ndcgAtK(['b', 'c', 'a'], $grades, 3), 1e-12);
    // Threshold 2: "slightly relevant" a does not count.
    $this->assertSame(0.0, Metrics::reciprocalRank(['a', 'x'], $grades, 2, 2));
    $this->assertNull(Metrics::ndcgAtK(['a'], ['a' => 0], 3));
  }

  /**
   * Aggregates.
   */
  public function testAggregates(): void {
    $this->assertSame(0.667, Metrics::mean([1, 0.5, 0.5, NULL]));
    $this->assertNull(Metrics::mean([NULL]));
    $this->assertSame(30.0, Metrics::percentile([10, 50, 20, 40, 30, 60], 50));
    $this->assertSame(60.0, Metrics::percentile([10, 50, 20, 40, 30, 60], 95));
  }

}
