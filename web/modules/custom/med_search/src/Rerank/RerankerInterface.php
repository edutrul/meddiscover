<?php

namespace Drupal\med_search\Rerank;

/**
 * Reorders retrieved topics for a query, after retrieval.
 */
interface RerankerInterface {

  /**
   * Reranker ID, stored with each run.
   */
  public function id(): string;

  /**
   * Rerank retrieved results.
   *
   * @param string $query
   *   The query.
   * @param array $results
   *   Retriever results (each with 'id', 'node', 'score', 'ranks').
   *
   * @return array
   *   The same results, reordered. Each gains 'rerank_score' and
   *   ranks['rerank']; the retriever 'score' and ranks are kept.
   *
   * @throws \RuntimeException
   *   When the reranker is unavailable; callers keep the retriever order.
   */
  public function rerank(string $query, array $results): array;

}
