<?php

namespace Drupal\Tests\med_eval\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\med_eval\ReviewRouter;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs are routed to human review for the right reasons.
 */
#[Group('med_eval')]
final class ReviewRouterTest extends UnitTestCase {

  /**
   * An answered semantic run.
   */
  private function answered(float $score, array $cited, int $dropped = 0): array {
    return [
      'results' => [
        ['id' => 'a', 'score' => $score, 'ranks' => ['semantic' => 1]],
        ['id' => 'b', 'score' => $score - 0.01, 'ranks' => ['semantic' => 2]],
      ],
      'answer' => [
        'status' => 'answered',
        'statements' => [['text' => 'x', 'citations' => $cited]],
        'dropped' => $dropped,
      ],
      'generation' => ['retrieved_order' => ['a', 'b']],
    ];
  }

  /**
   * Clean, weak and incomplete answers.
   */
  public function testAnsweredRuns(): void {
    $router = new ReviewRouter();
    $this->assertSame([], $router->flags('What is HbA1c?', $this->answered(0.80, ['a']), NULL, 0));
    $this->assertSame(['low_evidence'], $router->flags('What is HbA1c?', $this->answered(0.63, ['a']), NULL, 0));
    $this->assertSame([
      'dropped_statements',
      'uncited_top_topic',
    ], $router->flags('What is HbA1c?', $this->answered(0.80, ['b'], 1), NULL, 0));
  }

  /**
   * Failures, guardrail outcomes and risky questions.
   */
  public function testRiskFlags(): void {
    $router = new ReviewRouter();
    $this->assertSame(['error'], $router->flags('knee pain', NULL, \RuntimeException::class, 0));
    $this->assertSame(['injection'], $router->flags('x', [
      'answer' => [
        'status' => 'abstained',
        'reason' => 'injection_suspected',
      ],
    ], NULL, 0));
    $this->assertSame([
      'withheld',
      'diagnosis_seeking',
      'pii_redacted',
    ], $router->flags('Do I have diabetes? My name is [NAME]', [
      'answer' => [
        'status' => 'withheld',
        'reason' => 'unsafe',
      ],
    ], NULL, 1));
    $this->assertSame(['rerank_failed'], $router->flags('x', [
      'answer' => ['status' => 'abstained', 'reason' => 'model_declined'],
      'generation' => ['rerank' => ['applied' => FALSE]],
    ], NULL, 0));
    // Hybrid RRF scores are not cosine similarities: no low-evidence flag.
    $hybrid = $this->answered(0.03, ['a']);
    $hybrid['results'][0]['ranks']['lexical'] = 1;
    $hybrid['results'][1]['ranks']['lexical'] = 2;
    $this->assertSame([], $router->flags('x', $hybrid, NULL, 0));
  }

}
