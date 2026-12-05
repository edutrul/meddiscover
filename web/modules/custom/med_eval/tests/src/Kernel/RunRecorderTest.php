<?php

namespace Drupal\Tests\med_eval\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\med_search\Event\SearchTraceEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Opt-in storage of redacted runs, positions, tokens and retention.
 */
#[Group('med_eval')]
#[RunTestsInSeparateProcesses]
final class RunRecorderTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['med_search', 'med_eval']);
    $this->installSchema('med_eval', ['med_eval_run', 'med_eval_result']);
  }

  /**
   * A conversational response: S1 and S2 used as sources, S2 cited, reordered.
   */
  private function response(): array {
    return [
      // Cited topic first, as ConversationalSearch displays it.
      'results' => [
        ['id' => 'topic-b', 'title' => 'Topic B', 'score' => 0.71, 'ranks' => ['semantic' => 2]],
        ['id' => 'topic-a', 'title' => 'Topic A', 'score' => 0.80, 'ranks' => ['semantic' => 1]],
        ['id' => 'topic-c', 'title' => 'Topic C', 'score' => 0.65, 'ranks' => ['semantic' => 3]],
      ],
      'timings' => [],
      'notices' => [],
      'answer' => [
        'status' => 'answered',
        'statements' => [['text' => 'Fact.', 'citations' => ['topic-b']]],
        'dropped' => 0,
      ],
      'generation' => [
        'model' => 'gemma3:12b',
        'usage' => ['input' => 1200, 'output' => 300, 'total' => 1500],
        'retrieved_order' => ['topic-a', 'topic-b', 'topic-c'],
        'sources' => ['S1' => 'topic-a', 'S2' => 'topic-b'],
      ],
    ];
  }

  /**
   * Disabled by default: nothing is stored.
   */
  public function testDisabledByDefault(): void {
    $this->container->get('event_dispatcher')->dispatch(new SearchTraceEvent('What is HbA1c?', 'conversational', 'ask', $this->response(), ['total' => 10]), SearchTraceEvent::MED_NAME);
    $this->assertSame(0, (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {med_eval_run}')->fetchField());
  }

  /**
   * Enabled: the trace event stores a redacted run with both positions.
   */
  public function testStoresRedactedRunWithPositions(): void {
    $this->config('med_eval.settings')->set('enabled', TRUE)->set('cost_per_1k_input', 0.5)->set('cost_per_1k_output', 1.5)->save();
    $this->container->get('event_dispatcher')->dispatch(new SearchTraceEvent('My name is John Smith, what is HbA1c? jane@example.org', 'conversational', 'ask', $this->response(), [
      'total' => 1234.567,
      'generation' => 1000.0,
    ]), SearchTraceEvent::MED_NAME);
    $db = $this->container->get('database');
    $run = $db->query('SELECT * FROM {med_eval_run}')->fetchAssoc();
    $this->assertSame('My name is [NAME], what is HbA1c? [EMAIL]', $run['query']);
    $this->assertSame(2, (int) $run['redactions']);
    $this->assertStringNotContainsString('John', json_encode($run));
    $this->assertSame([
      'conversational',
      'ask',
      'answered',
      'gemma3:12b',
    ], [$run['strategy'], $run['route'], $run['answer_status'], $run['model']]);
    $this->assertSame([1200, 300], [(int) $run['tokens_in'], (int) $run['tokens_out']]);
    $this->assertEqualsWithDelta(0.6 + 0.45, (float) $run['cost'], 0.000001);
    $this->assertSame(['total' => 1234.57, 'generation' => 1000], json_decode($run['timings'], TRUE));
    $config = json_decode($run['config'], TRUE);
    $this->assertSame('semantic', $config['rag_strategy']);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $config['system_prompt_sha1']);
    $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $run['run_id']);
    // Routed to review: personal data, and the top retrieved topic uncited.
    $this->assertSame('uncited_top_topic,pii_redacted', $run['review_flags']);

    $rows = $db->query('SELECT topic_id, original_position, position, used_as_source, cited, score FROM {med_eval_result} ORDER BY position')->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame([
      ['topic-b', 2, 1, 1, 1],
      ['topic-a', 1, 2, 1, 0],
      ['topic-c', 3, 3, 0, 0],
    ], array_map(fn($r) => [
      $r['topic_id'],
      (int) $r['original_position'],
      (int) $r['position'],
      (int) $r['used_as_source'],
      (int) $r['cited'],
    ], $rows));
    $this->assertEqualsWithDelta(0.71, (float) $rows[0]['score'], 0.0001);
  }

  /**
   * Failures store the exception class only; unknown tokens mean no cost.
   */
  public function testFailureAndUnknownTokens(): void {
    $this->config('med_eval.settings')->set('enabled', TRUE)->save();
    $recorder = $this->container->get('med_eval.recorder');
    $recorder->record('knee pain', 'hybrid', 'hybrid', NULL, ['total' => 5], \RuntimeException::class);
    $run = $this->container->get('database')->query('SELECT * FROM {med_eval_run}')->fetchAssoc();
    $this->assertSame(\RuntimeException::class, $run['error']);
    $this->assertNull($run['cost']);
    $this->assertNull($run['tokens_in']);
    $this->assertNull($recorder->cost(NULL, NULL));
  }

  /**
   * Retention deletes old runs and their topics.
   */
  public function testPurge(): void {
    $this->config('med_eval.settings')->set('enabled', TRUE)->set('retention_days', 1)->save();
    $recorder = $this->container->get('med_eval.recorder');
    $recorder->record('old', 'conversational', 'ask', $this->response(), ['total' => 1]);
    $recorder->record('new', 'conversational', 'ask', $this->response(), ['total' => 1]);
    $db = $this->container->get('database');
    $old = (int) $db->query("SELECT rid FROM {med_eval_run} WHERE query = 'old'")->fetchField();
    $db->update('med_eval_run')->fields(['created' => 1])->condition('rid', $old)->execute();
    $this->assertSame(1, $recorder->purge());
    $this->assertSame(['new'], $db->query('SELECT query FROM {med_eval_run}')->fetchCol());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {med_eval_result} WHERE rid = :rid', [':rid' => $old])->fetchField());
  }

}
