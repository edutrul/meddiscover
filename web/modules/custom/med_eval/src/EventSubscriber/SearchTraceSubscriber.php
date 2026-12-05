<?php

namespace Drupal\med_eval\EventSubscriber;

use Drupal\med_eval\RunRecorder;
use Drupal\med_search\Event\SearchTraceEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stores search traces when run storage is enabled.
 */
final class SearchTraceSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly RunRecorder $recorder,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [SearchTraceEvent::MED_NAME => 'onTrace'];
  }

  /**
   * Store the run; storage failures never break the search page.
   */
  public function onTrace(SearchTraceEvent $event): void {
    try {
      $this->recorder->record($event->query, $event->strategy, $event->route, $event->response, $event->timings, $event->error);
    }
    catch (\Throwable $e) {
      // Class only: messages can contain the query.
      $this->logger->warning('Search run storage failed: @class.', ['@class' => $e::class]);
    }
  }

}
