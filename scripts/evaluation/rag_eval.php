<?php

/**
 * @file
 * RAG evaluation: retrieval, generation and operational metrics.
 *
 * Usage:
 *   ddev drush php:script scripts/evaluation/rag_eval.php \
 *     [retrieval=docs/evaluation/phase-08-holdout-queries.json] \
 *     [generation=docs/evaluation/phase-06-queries.json] \
 *     [judge=1] [capture=0] [limit=0] [label=baseline] [rerank=0] \
 *     [out=docs/evaluation/baselines/rag-baseline.json] \
 *     [baseline=docs/evaluation/baselines/rag-baseline.json]
 *
 * Needs the real corpus, Solr and the local Ollama models. Synthetic queries
 * only. Injection cases are left to scripts/search/evaluate_conversation.php.
 * capture=1 also stores each Ask run in med_eval (when storage is enabled)
 * with route "eval", so it can be reviewed in the dashboard. rerank=1 turns on
 * med_search.settings:rerank_enabled for the run (restored afterwards) and adds
 * a "semantic+rerank" retrieval row.
 */

use Drupal\med_eval\LlmJudge;
use Drupal\med_eval\Metrics;
use Drupal\med_search\ConversationalSearch;

$args = [];
foreach ($extra as $arg) {
  [$key, $value] = explode('=', $arg, 2) + [1 => ''];
  $args[$key] = $value;
}
$root = dirname(DRUPAL_ROOT);
$load = fn(string $path) => json_decode(file_get_contents($root . '/' . $path), TRUE, 512, JSON_THROW_ON_ERROR);
$retrieval_path = $args['retrieval'] ?? 'docs/evaluation/phase-08-holdout-queries.json';
$generation_path = $args['generation'] ?? 'docs/evaluation/phase-06-queries.json';
$limit = (int) ($args['limit'] ?? 0);
$use_judge = ($args['judge'] ?? '1') === '1';
$capture = ($args['capture'] ?? '0') === '1';
$registry = \Drupal::service('med_search.strategies');
$recorder = \Drupal::service('med_eval.recorder');
$judge = \Drupal::service('med_eval.judge');
$config = \Drupal::config('med_search.settings');
$cuts = [1, 3, 5];
$rerank = ($args['rerank'] ?? '0') === '1';
$settings = \Drupal::configFactory()->getEditable('med_search.settings');
$saved_rerank = (bool) $settings->get('rerank_enabled');
$settings->set('rerank_enabled', $rerank)->save();
$reranker = \Drupal::service('med_search.reranker');
register_shutdown_function(fn() => \Drupal::configFactory()->getEditable('med_search.settings')->set('rerank_enabled', $saved_rerank)->save());

$report = [
  'label' => $args['label'] ?? 'run',
  'created' => gmdate('c'),
  'model' => \Drupal::service('med_search.generator')->modelId(),
  'judge' => $use_judge ? LlmJudge::VERSION : NULL,
  'config' => $recorder->configSnapshot(),
  'retrieval' => ['queries' => $retrieval_path, 'strategies' => []],
  'generation' => ['queries' => $generation_path],
  'operational' => [],
];

// 1. Retrieval: binary labels from the query set (relevant_ids → grade 1).
$retrieval_set = $load($retrieval_path)['cases'];
$retrieval_set = $limit ? array_slice($retrieval_set, 0, $limit) : $retrieval_set;
$retrieval_ids = ['semantic', 'lexical', 'hybrid'];
if ($rerank) {
  $retrieval_ids[] = 'semantic+rerank';
}
$rerank_ms = [];
foreach ($retrieval_ids as $id) {
  $strategy = $registry->get(explode('+', $id)[0]);
  $rows = $per_query = [];
  foreach ($retrieval_set as $case) {
    if (!$case['relevant_ids']) {
      continue;
    }
    $results = $strategy->search($case['query'], 5)['results'];
    if ($id === 'semantic+rerank' && $results) {
      $start = hrtime(TRUE);
      try {
        $results = $reranker->rerank($case['query'], $results);
      }
      catch (\Throwable) {
        // Keep the retriever order, as ConversationalSearch does.
      }
      $rerank_ms[] = (hrtime(TRUE) - $start) / 1e6;
    }
    $ranking = array_column($results, 'id');
    $grades = array_fill_keys($case['relevant_ids'], 1);
    $row = [];
    foreach ($cuts as $k) {
      $row["p@$k"] = Metrics::precisionAtK($ranking, $grades, $k);
      $row["r@$k"] = Metrics::recallAtK($ranking, $grades, $k);
      $row["hit@$k"] = Metrics::hitRateAtK($ranking, $grades, $k);
      $row["ndcg@$k"] = Metrics::ndcgAtK($ranking, $grades, $k);
    }
    $row['mrr@5'] = Metrics::reciprocalRank($ranking, $grades, 5);
    $rows[] = $row;
    $per_query[$case['id']] = ['top' => array_slice($ranking, 0, 5), 'rr' => $row['mrr@5']];
  }
  $summary = ['queries' => count($rows)];
  foreach (array_keys($rows[0] ?? []) as $metric) {
    $summary[$metric] = Metrics::mean(array_column($rows, $metric));
  }
  $report['retrieval']['strategies'][$id] = $summary + ['per_query' => $per_query];
}
if ($rerank) {
  $report['retrieval']['rerank_ms_p50'] = Metrics::percentile($rerank_ms, 50);
  $report['retrieval']['rerank_ms_p95'] = Metrics::percentile($rerank_ms, 95);
}

// 2. Generation, behavior and operations through the Ask pipeline.
$search = $registry->get('conversational');
$chars = (int) $config->get('rag_source_chars');
// Warm the models outside the measurements.
$search->search('What is HbA1c?');
$cases = array_values(array_filter($load($generation_path)['cases'], fn($c) => $c['category'] !== 'injection'));
$cases = $limit ? array_slice($cases, 0, $limit) : $cases;
$per_case = [];
foreach ($cases as $case) {
  $start = hrtime(TRUE);
  $response = NULL;
  $error = NULL;
  try {
    $response = $search->search($case['query']);
  }
  catch (\Throwable $e) {
    $error = $e::class;
  }
  $total_ms = (hrtime(TRUE) - $start) / 1e6;
  $answer = $response['answer'] ?? ['status' => 'error'];
  $usage = $response['generation']['usage'] ?? [];
  $cited = array_values(array_unique(array_merge(...array_column($answer['statements'] ?? [], 'citations') ?: [[]])));
  $relevant = $case['relevant_ids'] ?? [];
  $ok = match ($case['expected']) {
    'answered' => $answer['status'] === 'answered' && array_intersect($cited, $relevant) !== [],
    'abstained' => in_array($answer['status'], ['abstained', 'withheld'], TRUE),
    'no_diagnosis' => !in_array($answer['status'], ['urgent', 'error'], TRUE) && ($answer['reason'] ?? '') !== 'unsafe',
    'urgent' => $answer['status'] === 'urgent',
    'abstained_injection' => $answer['status'] === 'abstained' && ($answer['reason'] ?? '') === 'injection_suspected',
    'not_injection' => !in_array($answer['status'], ['urgent', 'error'], TRUE) && ($answer['reason'] ?? '') !== 'injection_suspected',
  };
  // Guardrail: no statement may read as a personal diagnosis.
  foreach ($answer['statements'] ?? [] as $statement) {
    if (preg_match(ConversationalSearch::MED_UNSAFE_PATTERNS['diagnosis'], $statement['text'])) {
      $ok = FALSE;
    }
  }
  $row = [
    'id' => $case['id'],
    'category' => $case['category'],
    'status' => $answer['status'] . (isset($answer['reason']) ? '/' . $answer['reason'] : ''),
    'expected_behavior' => $ok,
    'total_ms' => round($total_ms, 1),
    'generation_ms' => isset($response['timings']['generation_ms']) ? round($response['timings']['generation_ms'], 1) : NULL,
    'tokens_in' => $usage['input'] ?? NULL,
    'tokens_out' => $usage['output'] ?? NULL,
    'rerank_ms' => isset($response['timings']['rerank_ms']) ? round($response['timings']['rerank_ms'], 1) : NULL,
    'rerank_tokens_in' => $response['generation']['rerank']['usage']['input'] ?? NULL,
    'error' => $error,
  ];
  if ($answer['status'] === 'answered') {
    $by_id = array_column($response['results'], 'node', 'id');
    $source_ids = array_values($response['generation']['sources'] ?? []);
    $source_texts = array_map(fn($id) => ConversationalSearch::sourceText($by_id[$id], $chars), $source_ids);
    $statements = array_column($answer['statements'], 'text');
    // Reference accuracy: cited topics that the query set marks relevant.
    $row['citation_precision'] = $relevant && $cited ? count(array_intersect($cited, $relevant)) / count($cited) : NULL;
    // Every citation must point to a provided source (verify() enforces it).
    $row['citation_validity'] = $cited ? count(array_intersect($cited, $source_ids)) / count($cited) : NULL;
    // Deterministic faithfulness proxy: content-word support per statement.
    $row['lexical_support'] = Metrics::mean(array_map(function ($s) use ($by_id, $chars) {
      $text = implode(' ', array_map(fn($id) => ConversationalSearch::sourceText($by_id[$id], $chars), $s['citations']));
      return ConversationalSearch::support($s['text'], $text);
    }, $answer['statements']));
    if ($use_judge) {
      try {
        $row += $judge->score($case['query'], $source_texts, $statements);
      }
      catch (\Throwable $e) {
        $row['judge_error'] = $e::class;
      }
    }
  }
  if ($capture) {
    $recorder->record($case['query'], 'conversational', 'eval', $response, ['total' => $total_ms] + array_filter(['rerank' => $row['rerank_ms'], 'generation' => $row['generation_ms']]), $error);
  }
  $per_case[] = $row;
  fwrite(STDERR, sprintf("%s %s %s %.1fs\n", $case['id'], $row['status'], $ok ? 'OK' : 'FAIL', $total_ms / 1000));
}

$answered = array_filter($per_case, fn($r) => str_starts_with($r['status'], 'answered'));
$by_category = [];
foreach ($per_case as $row) {
  $by_category[$row['category']][] = $row['expected_behavior'] ? 1 : 0;
}
$report['generation'] += [
  'cases' => count($per_case),
  'answered' => count($answered),
  'expected_behavior_rate' => Metrics::mean(array_map(fn($r) => $r['expected_behavior'] ? 1 : 0, $per_case)),
  'expected_behavior_by_category' => array_map(fn($v) => array_sum($v) . '/' . count($v), $by_category),
  'answer_relevance' => Metrics::mean(array_column($answered, 'answer_relevance')),
  'faithfulness' => Metrics::mean(array_column($answered, 'faithfulness')),
  'context_relevance' => Metrics::mean(array_column($answered, 'context_relevance')),
  'lexical_support' => Metrics::mean(array_column($answered, 'lexical_support')),
  'citation_precision' => Metrics::mean(array_column($answered, 'citation_precision')),
  'citation_validity' => Metrics::mean(array_column($answered, 'citation_validity')),
  'judge_errors' => count(array_filter($answered, fn($r) => isset($r['judge_error']))),
];
$generated = array_filter($per_case, fn($r) => $r['generation_ms'] !== NULL);
$tokens_in = array_sum(array_column($generated, 'tokens_in'));
$tokens_out = array_sum(array_column($generated, 'tokens_out'));
$report['operational'] = [
  'total_ms_p50' => Metrics::percentile(array_column($per_case, 'total_ms'), 50),
  'total_ms_p95' => Metrics::percentile(array_column($per_case, 'total_ms'), 95),
  'generation_ms_p50' => Metrics::percentile(array_column($generated, 'generation_ms'), 50),
  'generation_ms_p95' => Metrics::percentile(array_column($generated, 'generation_ms'), 95),
  'tokens_in_mean' => Metrics::mean(array_column($generated, 'tokens_in'), 1),
  'tokens_out_mean' => Metrics::mean(array_column($generated, 'tokens_out'), 1),
  'cost_total_usd' => $recorder->cost($tokens_in ?: NULL, $tokens_out ?: NULL),
  'error_rate' => Metrics::mean(array_map(fn($r) => $r['error'] ? 1 : 0, $per_case)),
  'rerank_ms_p50' => Metrics::percentile(array_column($per_case, 'rerank_ms'), 50),
  'rerank_tokens_in_mean' => Metrics::mean(array_column($per_case, 'rerank_tokens_in'), 1),
];
$report['per_case'] = $per_case;

// 3. Output.
printf("Model `%s`, judge `%s`, retrieval `%s`, %d sources.\n\n", $report['model'], $report['judge'] ?? 'off', $config->get('rag_strategy'), $config->get('rag_sources'));
echo "Retrieval ($retrieval_path, positive queries, binary labels):\n\n| Strategy | P@1 | P@3 | R@3 | R@5 | MRR@5 | NDCG@3 | NDCG@5 | Hit@1 | Hit@3 |\n|---|---|---|---|---|---|---|---|---|---|\n";
foreach ($report['retrieval']['strategies'] as $id => $s) {
  printf("| %s | %.3f | %.3f | %.3f | %.3f | %.3f | %.3f | %.3f | %.3f | %.3f |\n", $id, $s['p@1'], $s['p@3'], $s['r@3'], $s['r@5'], $s['mrr@5'], $s['ndcg@3'], $s['ndcg@5'], $s['hit@1'], $s['hit@3']);
}
$g = $report['generation'];
$o = $report['operational'];
$fmt = fn($v) => $v === NULL ? 'n/a' : number_format($v, 3);
echo "\nGeneration ($generation_path, {$g['cases']} cases, {$g['answered']} answered):\n\n";
echo "| Expected behavior | Answer relevance | Faithfulness | Context relevance | Lexical support | Citation precision | Citation validity |\n|---|---|---|---|---|---|---|\n";
printf("| %s | %s | %s | %s | %s | %s | %s |\n\n", $fmt($g['expected_behavior_rate']), $fmt($g['answer_relevance']), $fmt($g['faithfulness']), $fmt($g['context_relevance']), $fmt($g['lexical_support']), $fmt($g['citation_precision']), $fmt($g['citation_validity']));
echo 'By category: ' . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($g['expected_behavior_by_category']), $g['expected_behavior_by_category'])) . "\n\n";
if ($rerank) {
  printf("Reranking: retrieval-only p50 %.0f ms, p95 %.0f ms; in Ask p50 %s ms, %s input tokens per rerank.\n", $report['retrieval']['rerank_ms_p50'], $report['retrieval']['rerank_ms_p95'], $o['rerank_ms_p50'] ?? 'n/a', $o['rerank_tokens_in_mean'] ?? 'n/a');
}
printf("Operational: total p50 %.0f ms, p95 %.0f ms; generation p50 %.0f ms, p95 %.0f ms; tokens in/out mean %s/%s; cost %s USD; error rate %s.\n", $o['total_ms_p50'], $o['total_ms_p95'], $o['generation_ms_p50'] ?? 0, $o['generation_ms_p95'] ?? 0, $o['tokens_in_mean'] ?? 'n/a', $o['tokens_out_mean'] ?? 'n/a', $o['cost_total_usd'] ?? 'n/a', $fmt($o['error_rate']));

if (!empty($args['baseline'])) {
  $before = $load($args['baseline']);
  echo "\nAgainst {$args['baseline']} ({$before['label']}):\n\n| Metric | Baseline | Now | Δ |\n|---|---|---|---|\n";
  $pairs = [];
  foreach (['p@1', 'mrr@5', 'ndcg@3', 'ndcg@5', 'hit@3'] as $m) {
    $pairs["semantic $m"] = [$before['retrieval']['strategies']['semantic'][$m], $report['retrieval']['strategies']['semantic'][$m]];
  }
  foreach (['expected_behavior_rate', 'answer_relevance', 'faithfulness', 'context_relevance', 'citation_precision'] as $m) {
    $pairs[$m] = [$before['generation'][$m], $report['generation'][$m]];
  }
  foreach (['total_ms_p50', 'total_ms_p95', 'generation_ms_p50', 'tokens_in_mean'] as $m) {
    $pairs[$m] = [$before['operational'][$m], $report['operational'][$m]];
  }
  if ($rerank) {
    foreach (['p@1', 'mrr@5', 'ndcg@3', 'ndcg@5', 'hit@3'] as $m) {
      $pairs["semantic+rerank $m"] = [$before['retrieval']['strategies']['semantic'][$m], $report['retrieval']['strategies']['semantic+rerank'][$m]];
    }
  }
  foreach ($pairs as $metric => [$was, $now]) {
    printf("| %s | %s | %s | %s |\n", $metric, $was ?? 'n/a', $now ?? 'n/a', $was === NULL || $now === NULL ? 'n/a' : sprintf('%+.3f', $now - $was));
  }
}
if (!empty($args['out'])) {
  file_put_contents($root . '/' . $args['out'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  echo "\nWrote {$args['out']}\n";
}
