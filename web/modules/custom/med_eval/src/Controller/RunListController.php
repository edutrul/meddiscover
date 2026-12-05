<?php

namespace Drupal\med_eval\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Drupal\med_eval\ReviewStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Run history with review filters, and JSON/CSV export.
 */
final class RunListController extends ControllerBase {

  public function __construct(
    private readonly ReviewStorage $storage,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('med_eval.review_storage'), $container->get('date.formatter'));
  }

  /**
   * The run history.
   */
  public function list(Request $request): array {
    $status = $this->filter($request->query->get('status'), [...ReviewStorage::STATUSES, 'flagged']);
    $strategy = $this->filter($request->query->get('strategy'), ['semantic', 'lexical', 'hybrid', 'conversational']);
    $page = max(0, (int) $request->query->get('page'));
    $counts = $this->storage->counts();

    $build['#attached']['library'][] = 'med_eval/admin';
    $build['enabled'] = [
      '#type' => 'container',
      '#access' => !$this->config('med_eval.settings')->get('enabled'),
      '#attributes' => ['class' => ['messages', 'messages--warning']],
      'text' => ['#markup' => $this->t('Run storage is off. Enable it in <a href=":url">RAG evaluation settings</a> or with a local settings override.', [':url' => Url::fromRoute('med_eval.settings')->toString()])],
    ];
    $tabs = [];
    foreach (array_merge([NULL, 'flagged'], ReviewStorage::STATUSES) as $key) {
      $label = $key === NULL ? $this->t('All (@n)', ['@n' => array_sum(array_intersect_key($counts, array_flip(ReviewStorage::STATUSES)))]) : $this->t('@status (@n)', [
        '@status' => ucfirst($key),
        '@n' => $counts[$key],
      ]);
      $tabs[] = [
        '#type' => 'link',
        '#title' => $label,
        '#url' => Url::fromRoute('med_eval.runs', [], [
          'query' => array_filter([
            'status' => $key,
            'strategy' => $strategy,
          ]),
        ]),
        '#attributes' => ['class' => array_filter(['med-eval-filter', $key === $status ? 'is-active' : NULL])],
      ];
    }
    $build['filters'] = [
      '#theme' => 'item_list',
      '#items' => $tabs,
      '#attributes' => ['class' => ['med-eval-filters']],
    ];
    $build['export'] = [
      '#theme' => 'item_list',
      '#attributes' => ['class' => ['med-eval-filters']],
      '#items' => [
        [
          '#type' => 'link',
          '#title' => $this->t('Export JSON'),
          '#url' => Url::fromRoute('med_eval.export', ['format' => 'json'], ['query' => array_filter(['status' => $status])]),
        ],
        [
          '#type' => 'link',
          '#title' => $this->t('Export CSV'),
          '#url' => Url::fromRoute('med_eval.export', ['format' => 'csv'], ['query' => array_filter(['status' => $status])]),
        ],
      ],
    ];

    $rows = [];
    foreach ($this->storage->listRuns($status, $strategy, 50, $page * 50) as $run) {
      $timings = json_decode($run['timings'], TRUE) ?: [];
      $flags = array_filter(explode(',', (string) $run['review_flags']));
      $rows[] = [
        $this->dateFormatter->format((int) $run['created'], 'short'),
        [
          'data' => [
            '#type' => 'link',
            '#title' => $run['query'] === '' ? '—' : $run['query'],
            '#url' => Url::fromRoute('med_eval.review', ['run_id' => $run['run_id']]),
          ],
        ],
        $run['route'] . ' → ' . $run['strategy'],
        $run['error'] ? $this->t('error') : ($run['answer_status'] ?? '—'),
        isset($timings['total']) ? number_format($timings['total']) . ' ms' : '—',
        $run['tokens_in'] === NULL ? '—' : $run['tokens_in'] . ' / ' . $run['tokens_out'],
        ['data' => ['#markup' => '<span class="med-eval-status med-eval-status--' . $run['review_status'] . '">' . $run['review_status'] . '</span>' . ($flags ? ' <span class="med-eval-status med-eval-status--flagged" title="' . htmlspecialchars(implode(', ', $flags)) . '">⚑ ' . count($flags) . '</span>' : '')]],
      ];
    }
    $build['runs'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('When'),
        $this->t('Query (redacted)'),
        $this->t('Route → strategy'),
        $this->t('Outcome'),
        $this->t('Latency'),
        $this->t('Tokens in / out'),
        $this->t('Review'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No stored runs match this filter.'),
    ];
    $build['pager'] = [
      '#type' => 'container',
      'prev' => [
        '#type' => 'link',
        '#access' => $page > 0,
        '#title' => $this->t('‹ Newer'),
        '#url' => Url::fromRoute('med_eval.runs', [], [
          'query' => array_filter([
            'status' => $status,
            'strategy' => $strategy,
            'page' => $page - 1,
          ]),
        ]),
      ],
      'next' => [
        '#type' => 'link',
        '#access' => count($rows) === 50,
        '#title' => $this->t('Older ›'),
        '#url' => Url::fromRoute('med_eval.runs', [], [
          'query' => array_filter([
            'status' => $status,
            'strategy' => $strategy,
            'page' => $page + 1,
          ]),
        ]),
      ],
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * Export runs, topics and judgments as JSON or CSV.
   */
  public function export(string $format, Request $request): Response {
    $status = $this->filter($request->query->get('status'), [...ReviewStorage::STATUSES, 'flagged']);
    $name = 'med-eval-runs' . ($status ? "-$status" : '') . '-' . gmdate('Ymd-His');
    if ($format === 'json') {
      $response = new JsonResponse($this->storage->export($status));
      $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    else {
      $handle = fopen('php://temp', 'r+');
      foreach ($this->storage->exportCsvRows($status) as $row) {
        fputcsv($handle, array_map([self::class, 'csvCell'], $row), ',', '"', '');
      }
      rewind($handle);
      $response = new Response(stream_get_contents($handle), 200, ['Content-Type' => 'text/csv; charset=utf-8']);
      fclose($handle);
    }
    $response->headers->set('Content-Disposition', "attachment; filename=\"$name.$format\"");
    $response->headers->set('Cache-Control', 'no-store');
    return $response;
  }

  /**
   * Neutralize spreadsheet formulas in exported cells.
   */
  public static function csvCell(mixed $value): string {
    $value = (string) $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
  }

  /**
   * A query value from an allowlist, or NULL.
   */
  private function filter(mixed $value, array $allowed): ?string {
    return is_string($value) && in_array($value, $allowed, TRUE) ? $value : NULL;
  }

}
