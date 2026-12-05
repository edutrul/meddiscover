<?php

namespace Drupal\med_eval\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\med_eval\EvalReport;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Human-labeled retrieval metrics and operational metrics.
 */
final class MetricsController extends ControllerBase {

  public function __construct(
    private readonly EvalReport $report,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('med_eval.report'), $container->get('datetime.time'));
  }

  /**
   * The metrics page.
   */
  public function report(Request $request): array {
    $days = min(365, max(1, (int) ($request->query->get('days') ?: 30)));
    $labeled = $this->report->humanLabeled();
    $ops = $this->report->operational($this->time->getRequestTime() - $days * 86400);
    $f = fn($v, int $d = 3) => $v === NULL ? '—' : number_format((float) $v, $d);

    $build['#attached']['library'][] = 'med_eval/admin';
    $build['#cache']['max-age'] = 0;
    $build['retrieval_title'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Retrieval quality against human grades'),
    ];
    $build['retrieval_help'] = [
      '#markup' => '<p>' . $this->t('@n reviewed runs. Relevant means grade 2 (Relevant) or 3 (Highly relevant); NDCG uses the full 0–3 grades. Each row scores a different ranking of the same topics against the same labels.', ['@n' => $labeled['runs']]) . '</p>',
    ];
    $rows = [];
    foreach ($labeled['rankings'] as $label => $m) {
      $rows[] = [
        $label,
        $m['runs'],
        $f($m['p@3']),
        $f($m['mrr@5']),
        $f($m['ndcg@3']),
        $f($m['ndcg@5']),
        $f($m['hit@1']),
        $f($m['hit@3']),
      ];
    }
    $build['retrieval'] = [
      '#type' => 'table',
      '#header' => ['Ranking', 'Runs', 'P@3', 'MRR@5', 'NDCG@3', 'NDCG@5', 'Hit@1', 'Hit@3'],
      '#rows' => $rows,
      '#empty' => $this->t('Grade topics on a run page to see human-labeled metrics.'),
    ];

    $build['ops_title'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Operations, last @days days', ['@days' => $days]),
    ];
    $rows = [];
    foreach (['all' => $ops['all']] + $ops['by_strategy'] as $label => $s) {
      $rows[] = [
        $label,
        $s['runs'],
        $f($s['total_ms_p50'], 0),
        $f($s['total_ms_p95'], 0),
        $f($s['generation_ms_p50'], 0),
        $f($s['tokens_in_mean'], 1) . ' / ' . $f($s['tokens_out_mean'], 1),
        '$' . $f($s['cost_usd'], 4),
        $f($s['error_rate']),
      ];
    }
    $build['ops'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Strategy'),
        $this->t('Runs'),
        $this->t('Total p50 ms'),
        $this->t('Total p95 ms'),
        $this->t('Generation p50 ms'),
        $this->t('Tokens in / out (mean)'),
        $this->t('Cost'),
        $this->t('Error rate'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No runs in this period.'),
    ];
    $build['outcomes'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Outcomes and reviews'),
      '#items' => [
        $this->t('Answer outcomes: @list', ['@list' => $this->pairs($ops['outcomes'])]),
        $this->t('Review status: @list', ['@list' => $this->pairs($ops['reviews'])]),
        $this->t('Approval rate of reviewed answers: @rate', ['@rate' => $f($ops['approval_rate'])]),
      ],
    ];
    return $build;
  }

  /**
   * Formats a count map as "key n, key n".
   */
  private function pairs(array $counts): string {
    return $counts ? implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($counts), $counts)) : '—';
  }

}
