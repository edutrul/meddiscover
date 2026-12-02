<?php

namespace Drupal\Tests\med_search\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\med_search\EmbedderInterface;
use Drupal\med_search\SemanticSearch;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Core\Session\UserSession;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Real Field API input and PostgreSQL/pgvector indexing without external AI.
 */
#[Group('med_search')]
#[RunTestsInSeparateProcesses]
final class SemanticSearchTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'filter', 'text', 'link', 'datetime',
    'taxonomy', 'path_alias', 'migrate', 'search_api', 'search_api_solr',
    'key', 'ai', 'ai_provider_ollama', 'med_content', 'med_search',
  ];

  /**
   * Service using a deterministic synthetic embedder.
   */
  private SemanticSearch $search;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('med_search', ['med_topic_embeddings']);
    $this->installConfig(['system', 'node', 'field', 'med_search']);
    NodeType::create(['type' => 'med_health_topic', 'name' => 'Synthetic topic'])->save();
    NodeType::create(['type' => 'other', 'name' => 'Without topic fields'])->save();
    Vocabulary::create(['vid' => 'mesh', 'name' => 'Synthetic descriptors'])->save();
    foreach (['field_med_description', 'field_med_summary_plain', 'field_med_also_called', 'field_med_see_reference'] as $name) {
      $this->addField('node', 'med_health_topic', $name);
    }
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_med_mesh',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'entity_type' => 'node',
      'bundle' => 'med_health_topic',
      'field_name' => 'field_med_mesh',
      'label' => 'MeSH',
    ])->save();
    $this->config('med_search.settings')->set('dimensions', 3)
      ->set('model_digest', str_repeat('f', 64))->set('include_metadata', TRUE)->save();
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 1]));
    $embedder = $this->createMock(EmbedderInterface::class);
    $embedder->method('embed')->willReturn([1, 0, 0]);
    $embedder->method('embedQuery')->willReturn([1, 0, 0]);
    $embedder->method('modelId')->willReturn('synthetic-model');
    $this->search = new SemanticSearch(
      $this->container->get('database'), $this->container->get('entity_type.manager'),
      $embedder, $this->container->get('config.factory'),
      $this->container->get('lock'), $this->container->get('datetime.time'),
      $this->container->get('current_user'),
    );
  }

  /**
   * Add a real text field so guards are exercised against Drupal entities.
   */
  private function addField(string $entity_type, string $bundle, string $name): void {
    FieldStorageConfig::create([
      'entity_type' => $entity_type,
      'field_name' => $name,
      'type' => 'string',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'field_name' => $name,
      'label' => $name,
    ])->save();
  }

  /**
   * Missing/empty fields, dangling references and absent labels are safe.
   */
  public function testMissingAndEmptyFields(): void {
    $expected = "search_document: Title: Example\nDescription: \nSummary: \nAlternative terms: \nMeSH: ";
    foreach (['other', 'med_health_topic'] as $type) {
      $node = Node::create(['type' => $type, 'title' => 'Example']);
      $this->assertSame($expected, $this->search->input($node));
    }
    $term = Term::create(['vid' => 'mesh', 'name' => 'No descriptor field']);
    $term->save();
    $node->set('field_med_mesh', [['target_id' => $term->id()], ['target_id' => 999999]]);
    $this->assertSame($expected, $this->search->input($node));
    $this->addField('taxonomy_term', 'mesh', 'field_med_descriptor_label');
    $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->resetCache();
    $this->assertSame($expected, $this->search->input($node));
  }

  /**
   * Populated fields retain exactly the existing topic-v1 document format.
   */
  public function testInputCompatibility(): void {
    $this->addField('taxonomy_term', 'mesh', 'field_med_descriptor_label');
    $term = Term::create([
      'vid' => 'mesh',
      'name' => 'Descriptor',
      'field_med_descriptor_label' => 'Synthetic MeSH',
    ]);
    $term->save();
    $node = Node::create([
      'type' => 'med_health_topic',
      'title' => 'Example',
      'field_med_description' => 'Short text',
      'field_med_summary_plain' => 'Details',
      'field_med_also_called' => ['Alias one', 'Alias two'],
      'field_med_see_reference' => 'Reference',
      'field_med_mesh' => $term->id(),
    ]);
    $base = "search_document: Title: Example\nDescription: Short text\nSummary: Details";
    $this->assertSame($base . "\nAlternative terms: Alias one; Alias two; Reference\nMeSH: Synthetic MeSH", $this->search->input($node));
    $this->config('med_search.settings')->set('include_metadata', FALSE)->save();
    $this->assertSame($base, $this->search->input($node));
  }

  /**
   * Builders round-trip vectors, update atomically and filter before limiting.
   */
  public function testIndexingAndRetrieval(): void {
    $first = Node::create([
      'type' => 'med_health_topic',
      'title' => 'First',
      'langcode' => 'en',
      'status' => NodeInterface::PUBLISHED,
    ]);
    $first->save();
    $second = Node::create([
      'type' => 'med_health_topic',
      'title' => 'Second',
      'langcode' => 'en',
      'status' => NodeInterface::PUBLISHED,
    ]);
    $second->save();
    $this->assertSame(['generated' => 2, 'skipped' => 0], $this->search->indexTopics());
    $this->assertSame(['generated' => 0, 'skipped' => 2], $this->search->indexTopics());
    $result = $this->search->search('synthetic query', 0.5, 1);
    $this->assertSame($first->id(), $result['results'][0]['node']->id());
    $this->assertEqualsWithDelta(1.0, $result['results'][0]['similarity'], 0.000001);
    $first->set('field_med_description', 'Changed')->save();
    $result = $this->search->search('synthetic query', 0.5, 1);
    $this->assertSame($second->id(), $result['results'][0]['node']->id());
    $this->assertSame(['generated' => 1, 'skipped' => 1], $this->search->indexTopics());
    $count = $this->container->get('database')->select('med_topic_embeddings')->countQuery()->execute()->fetchField();
    $this->assertSame(2, (int) $count);
    $first->setUnpublished()->save();
    $second->setUnpublished()->save();
    $this->assertSame([], $this->search->search('synthetic query')['results']);
    $this->assertSame(['generated' => 0, 'skipped' => 0], $this->search->indexTopics());
    $this->expectException(\InvalidArgumentException::class);
    $this->search->indexTopics(0);
  }

  /**
   * A real node save queues an integer ID that the registered worker indexes.
   */
  public function testQueueProcessesLatestTopic(): void {
    $this->container->set('med_search.search', $this->search);
    $queue = $this->container->get('queue')->get('med_topic_embedding');
    $queue->createQueue();
    $node = Node::create([
      'type' => 'med_health_topic',
      'title' => 'Queued example',
      'langcode' => 'en',
      'status' => NodeInterface::PUBLISHED,
      'field_med_summary_plain' => 'Original details',
    ]);
    $node->save();
    $this->assertSame(1, $queue->numberOfItems());
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    /** @var \Drupal\node\NodeInterface $reloaded */
    $reloaded = $storage->load($node->id());
    $this->assertSame((int) $node->id(), (int) $reloaded->id());
    $item = $queue->claimItem();
    $this->assertIsInt($item->data);
    $this->assertSame((int) $reloaded->id(), $item->data);
    // Edit after enqueueing: the first item must index the latest content.
    $reloaded->set('field_med_summary_plain', 'Latest details')->save();
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('med_topic_embedding');
    $this->assertSame(30, $worker->getPluginDefinition()['cron']['time']);
    $worker->processItem($item->data);
    $queue->deleteItem($item);
    $db = $this->container->get('database');
    $row = $db->select('med_topic_embeddings', 'e')->fields('e')
      ->condition('topic_id', $reloaded->id())->execute()->fetchAssoc();
    $this->assertSame($this->search->input($reloaded), $row['input_text']);
    $this->assertStringContainsString('Latest details', $row['input_text']);
    $this->assertSame('[1,0,0]', $row['embedding']);
    // The second save queued another item; it must leave the row unchanged.
    $next = $queue->claimItem();
    $this->assertNotFalse($next);
    $worker->processItem($next->data);
    $queue->deleteItem($next);
    $again = $db->select('med_topic_embeddings', 'e')->fields('e')
      ->condition('topic_id', $reloaded->id())->execute()->fetchAssoc();
    $this->assertSame($row, $again);
    $this->assertSame(0, $queue->numberOfItems());
    // A save without embedding-input changes must not create more work.
    $reloaded->save();
    $this->assertSame(0, $queue->numberOfItems());
  }

}
