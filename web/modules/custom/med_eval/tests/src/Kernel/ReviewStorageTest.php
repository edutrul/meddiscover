<?php

namespace Drupal\Tests\med_eval\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\med_eval\Controller\RunListController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Human judgments are stored apart from the retriever ranking.
 */
#[Group('med_eval')]
#[RunTestsInSeparateProcesses]
final class ReviewStorageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'filter',
    'text',
    'link',
    'datetime',
    'taxonomy',
    'path_alias',
    'migrate',
    'search_api',
    'search_api_solr',
    'key',
    'ai',
    'ai_provider_ollama',
    'med_content',
    'med_search',
    'med_eval',
  ];

  /**
   * Stored run row ID.
   */
  private int $rid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['med_search', 'med_eval']);
    $this->installSchema('med_eval', ['med_eval_run', 'med_eval_result']);
    $this->config('med_eval.settings')->set('enabled', TRUE)->save();
    // Numeric topic IDs, as local nodes without a source ID produce.
    $response = [
      'results' => [
        ['id' => '101', 'title' => 'Allergy', 'score' => 0.70, 'ranks' => ['semantic' => 1]],
        ['id' => '102', 'title' => 'Hay Fever', 'score' => 0.66, 'ranks' => ['semantic' => 2]],
        ['id' => '103', 'title' => 'Anaphylaxis', 'score' => 0.64, 'ranks' => ['semantic' => 3]],
      ],
      'answer' => ['status' => 'answered', 'statements' => [['text' => 'Fact.', 'citations' => ['101']]]],
    ];
    $run_id = $this->container->get('med_eval.recorder')->record('=HYPERLINK("x") allergies', 'conversational', 'ask', $response, ['total' => 9]);
    $this->rid = (int) $this->container->get('med_eval.review_storage')->loadRun($run_id)['rid'];
  }

  /**
   * New runs are pending; a review stores grades and the human order only.
   */
  public function testReviewKeepsOriginalRanking(): void {
    $storage = $this->container->get('med_eval.review_storage');
    $this->assertSame([
      'pending' => 1,
      'approved' => 0,
      'rejected' => 0,
      'corrected' => 0,
      'flagged' => 0,
    ], $storage->counts());
    $storage->saveReview($this->rid, 'corrected', [
      '101' => ['grade' => '1', 'position' => 2],
      '102' => ['grade' => '3', 'position' => -1],
      '103' => ['grade' => '', 'position' => 5],
    ], ' Hay Fever first. ', 'Corrected text.', 7);

    $rows = array_map(fn($r) => [
      (int) $r['original_position'],
      (int) $r['position'],
      $r['human_position'] === NULL ? NULL : (int) $r['human_position'],
      $r['human_grade'] === NULL ? NULL : (int) $r['human_grade'],
    ], $storage->loadResults($this->rid));
    $this->assertSame([
      101 => [1, 1, 2, 1],
      102 => [2, 2, 1, 3],
      103 => [3, 3, 3, NULL],
    ], $rows);
    $run = $storage->listRuns('corrected')[$this->rid];
    $this->assertSame([
      'corrected',
      'Hay Fever first.',
      'Corrected text.',
      7,
    ], [$run['review_status'], $run['review_comment'], $run['corrected_answer'], (int) $run['reviewer_uid']]);
    $this->assertSame([], $storage->listRuns('pending'));
  }

  /**
   * Invalid reviews are rejected before any write.
   */
  public function testInvalidReviewsWriteNothing(): void {
    $storage = $this->container->get('med_eval.review_storage');
    foreach ([
      ['approved', ['101' => ['grade' => '1', 'position' => 0], '999' => ['grade' => '1', 'position' => 1]], ''],
      ['approved', ['101' => ['grade' => '4', 'position' => 0]], ''],
      ['corrected', [], ''],
      ['maybe', [], ''],
    ] as [$status, $topics, $corrected]) {
      try {
        $storage->saveReview($this->rid, $status, $topics, '', $corrected, 1);
        $this->fail("Review must be rejected: $status");
      }
      catch (\InvalidArgumentException) {
      }
    }
    $this->assertSame(0, (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {med_eval_result} WHERE human_position IS NOT NULL')->fetchField());
    $this->assertSame(1, $storage->counts()['pending']);
  }

  /**
   * Metrics score every ranking of the run against the human grades.
   */
  public function testHumanLabeledMetrics(): void {
    $this->container->get('med_eval.review_storage')->saveReview($this->rid, 'approved', [
      '102' => ['grade' => '3', 'position' => 0],
      '101' => ['grade' => '1', 'position' => 1],
      '103' => ['grade' => '0', 'position' => 2],
    ], '', '', 1);
    $report = $this->container->get('med_eval.report');
    $labeled = $report->humanLabeled();
    $this->assertSame(1, $labeled['runs']);
    // Retriever order 101, 102, 103: the only relevant topic is second.
    $this->assertSame(0.5, $labeled['rankings']['retriever']['mrr@5']);
    $this->assertSame(0.0, $labeled['rankings']['retriever']['hit@1']);
    $this->assertSame(1.0, $labeled['rankings']['human']['ndcg@3']);
    $this->assertLessThan(1.0, $labeled['rankings']['retriever']['ndcg@3']);
    $ops = $report->operational(0);
    $this->assertSame(1, $ops['all']['runs']);
    $this->assertSame(['answered' => 1], $ops['outcomes']);
    $this->assertSame(1.0, $ops['approval_rate']);
  }

  /**
   * Exports carry topics and judgments; CSV cells cannot run formulas.
   */
  public function testExport(): void {
    $storage = $this->container->get('med_eval.review_storage');
    $storage->saveReview($this->rid, 'approved', ['101' => ['grade' => '3', 'position' => 0]], '', '', 1);
    $export = $storage->export('approved');
    $this->assertCount(1, $export);
    $this->assertArrayNotHasKey('reviewer_uid', $export[0]);
    $this->assertSame(['semantic' => 1], $export[0]['topics'][0]['ranks']);
    $this->assertSame(['total' => 9], $export[0]['timings']);
    $csv = $storage->exportCsvRows();
    $this->assertSame('run_id', $csv[0][0]);
    $this->assertCount(4, $csv);
    $this->assertSame("'=HYPERLINK(\"x\") allergies", RunListController::csvCell($csv[1][2]));
    $this->assertSame('allergies', RunListController::csvCell('allergies'));
  }

}
