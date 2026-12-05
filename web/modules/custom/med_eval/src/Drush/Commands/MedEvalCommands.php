<?php

namespace Drupal\med_eval\Drush\Commands;

use Drupal\med_eval\RunRecorder;
use Drupal\med_search\HomepageRouter;
use Drupal\med_search\SearchStrategyRegistry;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Captures and purges stored search runs from the terminal.
 */
final class MedEvalCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    #[Autowire(service: 'med_eval.recorder')]
    private readonly RunRecorder $recorder,
    #[Autowire(service: 'med_search.strategies')]
    private readonly SearchStrategyRegistry $strategies,
    #[Autowire(service: 'med_search.homepage_router')]
    private readonly HomepageRouter $router,
  ) {
    parent::__construct();
  }

  /**
   * Runs queries through the homepage routing and stores each run.
   */
  #[CLI\Command(name: 'med-eval:capture')]
  #[CLI\Argument(name: 'queries', description: 'One or more queries.')]
  #[CLI\Option(name: 'strategy', description: 'Force a strategy ID instead of homepage routing.')]
  #[CLI\Usage(name: 'drush med-eval:capture "What is HbA1c?" "knee pain"', description: 'Store two routed runs.')]
  public function capture(array $queries, array $options = ['strategy' => NULL]): void {
    if (!$this->recorder->isEnabled()) {
      throw new \RuntimeException('Run storage is disabled. Enable it at /admin/config/search/med-eval.');
    }
    foreach ($queries as $query) {
      if ($options['strategy']) {
        $route = 'manual';
        $strategy = $this->strategies->get($options['strategy']);
      }
      else {
        $route = $this->router->route($query);
        $strategy = $this->strategies->get($route === HomepageRouter::MED_HYBRID ? 'hybrid' : 'conversational');
      }
      $start = hrtime(TRUE);
      $response = NULL;
      $error = NULL;
      try {
        $response = $strategy->search($query);
      }
      catch (\Throwable $e) {
        $error = $e::class;
      }
      $timings = self::timings($response['timings'] ?? [], (hrtime(TRUE) - $start) / 1e6);
      $run = $this->recorder->record($query, $strategy->id(), $route, $response, $timings, $error);
      $this->output()->writeln(sprintf('%s  %s/%s  %s  %d topics  %.0f ms', $run, $route, $strategy->id(), $response['answer']['status'] ?? ($error ? 'error' : '-'), count($response['results'] ?? []), $timings['total']));
    }
  }

  /**
   * Deletes runs older than the retention period.
   */
  #[CLI\Command(name: 'med-eval:purge')]
  public function purge(): void {
    $this->output()->writeln(sprintf('Deleted %d runs.', $this->recorder->purge()));
  }

  /**
   * Stage timings in the SearchCompletedEvent vocabulary.
   */
  public static function timings(array $t, float $total): array {
    return array_filter([
      'total' => $total,
      'embedding' => $t['embedding_ms'] ?? NULL,
      'retrieval' => ($t['semantic_ms'] ?? 0) + ($t['lexical_ms'] ?? 0) + ($t['fusion_ms'] ?? 0) ?: NULL,
      'rerank' => $t['rerank_ms'] ?? NULL,
      'generation' => $t['generation_ms'] ?? NULL,
    ], fn($v) => $v !== NULL);
  }

}
