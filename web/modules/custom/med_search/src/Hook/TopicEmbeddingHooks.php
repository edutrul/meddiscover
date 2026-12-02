<?php

namespace Drupal\med_search\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\med_search\SemanticSearch;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Queues embedding work when a published topic's searchable text changes.
 *
 * Embedding generation calls an external AI provider and can be slow or fail.
 * Deferring it keeps that provider call out of the node-save request. The queue
 * stores only the node ID; its worker later loads the latest eligible content.
 * Until refreshed, stale embeddings are excluded by SemanticSearch::search().
 *
 * Flow: node insert/update -> queueEmbedding() -> med_topic_embedding queue
 * -> TopicEmbedding::processItem() -> SemanticSearch::indexTopics($node_id).
 *
 * @see \Drupal\med_search\Plugin\QueueWorker\TopicEmbedding::processItem()
 * @see \Drupal\med_search\SemanticSearch::indexTopics()
 */
final class TopicEmbeddingHooks {

  public function __construct(
    #[Autowire(service: 'med_search.search')]
    private SemanticSearch $search,
    #[Autowire(service: 'queue')]
    private QueueFactory $queue,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() and hook_ENTITY_TYPE_update().
   *
   * @param \Drupal\node\NodeInterface $node
   *   Saved node. Only published English health topics on the default revision
   *   are queued, and updates with unchanged embedding input are skipped.
   */
  #[Hook('node_insert')]
  #[Hook('node_update')]
  public function queueEmbedding(NodeInterface $node): void {
    if ($node->bundle() !== 'med_health_topic' || !$node->isPublished()
      || !$node->isDefaultRevision() || $node->language()->getId() !== 'en') {
      return;
    }
    // Skip when the embedding input did not change (for example, an alias or
    // a field that is not embedded).
    $original = $node->getOriginal();
    if ($original && $original->isPublished() && $this->search->input($original) === $this->search->input($node)) {
      return;
    }
    // Enqueue the integer node ID (for example, 42), not the node or its text.
    // EntityInterface::id() permits string|int|null. These post-save hooks
    // receive a saved node; the cast normalizes its ID to our integer payload.
    // This does not generate a vector: Drupal passes this payload as $data to
    // TopicEmbedding::processItem() when cron or Drush processes this queue.
    $this->queue->get('med_topic_embedding')->createItem((int) $node->id());
  }

}
