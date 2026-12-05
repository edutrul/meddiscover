<?php

namespace Drupal\Tests\med_eval\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\med_eval\LlmJudge;
use Drupal\med_search\GeneratorInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Judge prompt, schema and score validation with a stub generator.
 */
#[Group('med_eval')]
final class LlmJudgeTest extends UnitTestCase {

  /**
   * Scores are normalized; sources and statements are numbered data.
   */
  public function testScoresAndPrompt(): void {
    $generator = $this->createMock(GeneratorInterface::class);
    $generator->expects($this->once())->method('generate')
      ->with(LlmJudge::SYSTEM, $this->callback(function (string $user): bool {
        return str_contains($user, "[1] A1C. ‹b›Blood test‹/b›") && str_contains($user, '1. A1C measures blood sugar.');
      }), $this->callback(fn(array $schema) => $schema['required'] === [
        'answer_relevance',
        'faithfulness',
        'context_relevance',
      ]))
      ->willReturn(['answer_relevance' => 5, 'faithfulness' => 3, 'context_relevance' => 1]);
    $scores = (new LlmJudge($generator))->score('What is HbA1c?', ['A1C. <b>Blood test</b>'], ['A1C measures blood sugar.']);
    $this->assertSame(['answer_relevance' => 1.0, 'faithfulness' => 0.5, 'context_relevance' => 0.0], $scores);
  }

  /**
   * Out-of-range scores are rejected, not clamped.
   */
  public function testInvalidScore(): void {
    $generator = $this->createMock(GeneratorInterface::class);
    $generator->method('generate')->willReturn([
      'answer_relevance' => 6,
      'faithfulness' => 3,
      'context_relevance' => 1,
    ]);
    $this->expectException(\RuntimeException::class);
    (new LlmJudge($generator))->score('q', ['s'], ['a']);
  }

}
