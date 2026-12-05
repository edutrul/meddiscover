<?php

namespace Drupal\med_search\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Full trace of one search request, for opt-in evaluation storage.
 *
 * Unlike SearchCompletedEvent, this event carries the query text and the full
 * response. Only subscribers that redact and store it behind an explicit
 * opt-in (med_eval) may listen to it. Aggregate analytics must keep using
 * SearchCompletedEvent.
 */
final class SearchTraceEvent extends Event {

  public const MED_NAME = 'med_search.search_trace';

  /**
   * Constructs the event.
   *
   * @param string $query
   *   The query as submitted.
   * @param string $strategy
   *   Strategy ID that produced the response.
   * @param string $route
   *   Routing decision: "manual" when the visitor chose a strategy page,
   *   otherwise the HomepageRouter route (ask, hybrid, urgent).
   * @param array|null $response
   *   The strategy response, or NULL when the search failed.
   * @param array $timings
   *   Milliseconds by stage, as in SearchCompletedEvent.
   * @param string|null $error
   *   Exception class when the search failed. Never the message.
   */
  public function __construct(
    public readonly string $query,
    public readonly string $strategy,
    public readonly string $route,
    public readonly ?array $response,
    public readonly array $timings,
    public readonly ?string $error = NULL,
  ) {}

}
