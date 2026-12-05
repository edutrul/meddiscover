<?php

namespace Drupal\Tests\med_search\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\med_search\GeneratorInterface;
use Drupal\med_search\Rerank\LlmReranker;
use PHPUnit\Framework\Attributes\Group;

/**
 * Reranking keeps retriever data, sorts by grade and rejects bad output.
 */
#[Group('med_search')]
final class LlmRerankerTest extends UnitTestCase {

  /**
   * Three retrieved topics with retriever ranks.
   */
  private function results(): array {
    $results = [];
    foreach (['Allergy', 'Anaphylaxis', 'Hay Fever'] as $i => $title) {
      $node = new \stdClass();
      $node->field_med_description = (object) ['value' => "$title description <b>"];
      $results[] = [
        'id' => "t$i",
        'node' => new class($title, $node) {

          public function __construct(private string $title, object $node) {
            $this->field_med_description = $node->field_med_description;
          }

          /**
           * Dynamic field, as on a node.
           */
          // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
          public object $field_med_description;

          /**
           * Title, as on a node.
           */
          public function label(): string {
            return $this->title;
          }

        },
        'score' => 0.7 - $i / 100,
        'ranks' => ['semantic' => $i + 1],
      ];
    }
    return $results;
  }

  /**
   * Grades reorder candidates; ties keep the retriever order.
   */
  public function testRerank(): void {
    $generator = $this->createMock(GeneratorInterface::class);
    $generator->expects($this->once())->method('generate')
      ->with(LlmReranker::SYSTEM, $this->callback(fn(string $p) => str_contains($p, 'C3: Hay Fever — Hay Fever description ‹b›')))
      ->willReturn([
        'grades' => [
        ['candidate' => 'C1', 'grade' => 1],
        ['candidate' => 'C2', 'grade' => 2],
        ['candidate' => 'C3', 'grade' => 2],
        ],
      ]);
    $reranked = (new LlmReranker($generator))->rerank('What causes hay fever?', $this->results());
    $this->assertSame(['t1', 't2', 't0'], array_column($reranked, 'id'));
    $this->assertSame([
      ['semantic' => 2, 'rerank' => 1],
      ['semantic' => 3, 'rerank' => 2],
      ['semantic' => 1, 'rerank' => 3],
    ], array_column($reranked, 'ranks'));
    $this->assertSame([2.0, 2.0, 1.0], array_column($reranked, 'rerank_score'));
    // The retriever score is preserved.
    $this->assertSame(0.69, $reranked[0]['score']);
  }

  /**
   * Missing, duplicate or out-of-range grades fail instead of guessing.
   */
  public function testInvalidGrades(): void {
    foreach ([
      [['candidate' => 'C1', 'grade' => 1]],
      [['candidate' => 'C1', 'grade' => 1], ['candidate' => 'C1', 'grade' => 2], ['candidate' => 'C3', 'grade' => 0]],
      [['candidate' => 'C1', 'grade' => 4], ['candidate' => 'C2', 'grade' => 2], ['candidate' => 'C3', 'grade' => 0]],
    ] as $grades) {
      $generator = $this->createMock(GeneratorInterface::class);
      $generator->method('generate')->willReturn(['grades' => $grades]);
      try {
        (new LlmReranker($generator))->rerank('q', $this->results());
        $this->fail('Invalid grades must be rejected.');
      }
      catch (\RuntimeException) {
        $this->addToAssertionCount(1);
      }
    }
  }

}
