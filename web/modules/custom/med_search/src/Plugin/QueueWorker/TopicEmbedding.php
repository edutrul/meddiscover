<?php

namespace Drupal\med_search\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\med_search\SemanticSearch;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Refreshes the embedding of the current published topic.
 *
 * TopicEmbeddingHooks enqueues a node ID after an eligible insert/update.
 * This worker performs the provider call later, keeping embedding latency and
 * provider failures out of the node-save request. Drupal cron discovers this
 * plugin through its queue ID, which matches the hook's queue name.
 *
 * Example (illustrative node ID and vector):
 * @code
 * Saved topic: node 42, title "Example", summary "Details".
 * Queue item data: 42 (integer; no node text is serialized).
 * processItem(42) -> indexTopics(42) -> input($current_node).
 * Document: "search_document: Title: Example\nDescription: \nSummary: Details"
 * Provider returns a vector, for example [1, 0, 0] in a synthetic test.
 * Stored row: topic_id = 42, input_text = document, embedding = vector.
 * @endcode
 * Actual model dimensions come from configuration. The worker reads current
 * content, including edits made after enqueueing, when it processes the ID.
 * If the hash is already current, indexTopics() skips the provider call.
 *
 * The cron time below is a 30-second queue-processing budget per cron run,
 * not a schedule of every 30 seconds. To process pending items manually:
 * @code
 * rtk proxy ddev drush queue:run med_topic_embedding
 * @endcode
 *
 * @see \Drupal\med_search\Hook\TopicEmbeddingHooks::queueEmbedding()
 * @see \Drupal\med_search\SemanticSearch::indexTopics()
 */
#[QueueWorker(
  id: 'med_topic_embedding',
  title: new TranslatableMarkup('Refresh health topic embeddings'),
  cron: ['time' => 30],
)]
final class TopicEmbedding extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(array $configuration, $plugin_id, $plugin_definition, private SemanticSearch $search) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('med_search.search'));
  }

  /**
   * Refresh the topic identified by one queued node ID.
   *
   * @param mixed $data
   *   Integer node ID supplied by TopicEmbeddingHooks::queueEmbedding(), for
   *   example 42. The payload contains no text or precomputed vector.
   *
   * @throws \Drupal\Core\Queue\SuspendQueueException
   *   When indexing raises a runtime failure. Suspend this queue's processing
   *   so the item can be retried later rather than discarded as completed.
   *
   * @see \Drupal\med_search\Hook\TopicEmbeddingHooks::queueEmbedding()
   * @see \Drupal\med_search\SemanticSearch::indexTopics()
   */
  public function processItem($data): void {
    try {
      // Pass the queued node ID to the indexer, not to query-time search().
      // indexTopics() reloads the current published English topic, builds its
      // input(), checks its hash, then generates/upserts a vector if changed.
      // Already-current or no-longer-eligible topics need no embedding call.
      // Normalize the mixed QueueWorker payload to indexTopics()'s integer ID.
      $this->search->indexTopics((int) $data);
    }
    catch (\RuntimeException) {
      throw new SuspendQueueException('Health topic embedding refresh is temporarily unavailable.');
    }
  }

}
