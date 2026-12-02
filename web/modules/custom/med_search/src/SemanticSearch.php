<?php

namespace Drupal\med_search;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Indexes topic inputs and performs exact PostgreSQL cosine search.
 */
final class SemanticSearch {

  /**
   * Version of the reproducible topic text used for hashes and embeddings.
   */
  public const MED_INPUT_VERSION = 'topic-v1';

  private const MED_TOPIC_BUNDLE = 'med_health_topic';

  /**
   * The approved corpus is English, regardless of the site default language.
   *
   * Core LANGCODE_DEFAULT is 'x-default', not an English content langcode.
   */
  private const MED_CORPUS_LANGCODE = 'en';

  private const MED_EMBEDDING_SLOT = 'topic';

  private const MED_MAX_QUERY_LENGTH = 500;

  private const MED_MAX_RESULTS = 20;

  /**
   * Indexing lock lifetime in seconds (15 minutes), not an acquisition wait.
   *
   * The lock is not renewed; runs must finish within this lifetime to retain
   * mutual exclusion. See ADR 010 for queue and concurrency limitations.
   */
  private const MED_INDEX_LOCK_TIMEOUT = 900;

  /**
   * Nanoseconds per millisecond: 1e6 means 1,000,000.
   *
   * The hrtime(TRUE) function returns nanoseconds.
   * Divide elapsed nanoseconds by this value to report milliseconds.
   * For example, 2,500,000 ns / 1,000,000 = 2.5 ms.
   */
  private const MED_NANOSECONDS_PER_MILLISECOND = 1_000_000;

  /**
   * Construct the indexer/retriever with Drupal storage and provider services.
   *
   * @param \Drupal\Core\Database\Connection $db
   *   Drupal database connection with the pgvector extension enabled.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Loads topics through node storage and entity queries.
   * @param \Drupal\med_search\EmbedderInterface $embedder
   *   Validates the model and generates document/query vectors.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Supplies med_search.settings (model identity, dimensions and limits).
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   Serializes indexing runs.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Supplies the embedding generation timestamp.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   Account used to check view access during retrieval.
   */
  public function __construct(
    private Connection $db,
    private EntityTypeManagerInterface $entities,
    private EmbedderInterface $embedder,
    private ConfigFactoryInterface $configFactory,
    private LockBackendInterface $lock,
    private TimeInterface $time,
    private AccountInterface $currentUser,
  ) {}

  /**
   * Build precisely the same document representation for indexing/freshness.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Topic whose title, description, summary and optional metadata are read.
   *   Absent or empty fields contribute blank text; references without a
   *   descriptor label are omitted. No source fields are changed.
   *
   * @return string
   *   One document, not chunks. With metadata disabled, for example:
   *   @code
   *   search_document: Title: Example
   *   Description: Text
   *   Summary: Details
   *   @endcode
   *   With metadata enabled, these lines are appended:
   *   @code
   *   Alternative terms: Alias one; Alias two
   *   MeSH: Descriptor one; Descriptor two
   *   @endcode
   *   Preserves the topic-v1 format so unchanged inputs keep their hashes.
   */
  public function input(NodeInterface $node): string {
    $text = 'search_document: Title: ' . $node->label()
      . "\nDescription: " . self::fieldText($node, 'field_med_description')
      . "\nSummary: " . self::fieldText($node, 'field_med_summary_plain');
    if ($this->configFactory->get('med_search.settings')->get('include_metadata')) {
      $text .= "\nAlternative terms: " . implode('; ', self::alternativeTerms($node))
        . "\nMeSH: " . implode('; ', self::meshLabels($node));
    }
    return $text;
  }

  /**
   * Collect nonempty alternative terms in their original field/item order.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Topic with optional also-called and see-reference fields.
   *
   * @return string[]
   *   For example, ['Alias one', 'Alias two', 'Reference'], or an empty list.
   */
  private static function alternativeTerms(NodeInterface $node): array {
    $aliases = [];
    foreach (['field_med_also_called', 'field_med_see_reference'] as $field) {
      if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
        continue;
      }
      foreach ($node->get($field) as $item) {
        if (!$item->isEmpty()) {
          $aliases[] = (string) $item->get('value')->getValue();
        }
      }
    }
    return $aliases;
  }

  /**
   * Collect nonempty descriptor labels from the topic's MeSH references.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Topic with an optional MeSH entity-reference field.
   *
   * @return string[]
   *   For example, ['Synthetic MeSH']. Missing fields, dangling references and
   *   missing/empty labels are omitted; reference order is preserved.
   */
  private static function meshLabels(NodeInterface $node): array {
    if (!$node->hasField('field_med_mesh') || $node->get('field_med_mesh')->isEmpty()) {
      return [];
    }
    $labels = [];
    /** @var \Drupal\taxonomy\TermInterface $term */
    foreach ($node->get('field_med_mesh')->referencedEntities() as $term) {
      $label = self::fieldText($term, 'field_med_descriptor_label');
      if ($label !== '') {
        $labels[] = $label;
      }
    }
    return $labels;
  }

  /**
   * Read a single-value text field, treating absent or empty fields as blank.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   A topic or referenced taxonomy term.
   * @param string $field
   *   Machine name of a text field with a value property.
   *
   * @return string
   *   The first item's text, or an empty string when unavailable.
   */
  private static function fieldText(FieldableEntityInterface $entity, string $field): string {
    if (!$entity->hasField($field) || $entity->get($field)->isEmpty()) {
      return '';
    }
    return (string) $entity->get($field)->first()->get('value')->getValue();
  }

  /**
   * Generate missing/changed embeddings; publish each row only after success.
   *
   * @param int|null $topic_id
   *   A positive node ID to reindex, or NULL for all published English topics.
   *   An unknown or ineligible ID produces zero generated/skipped counts.
   *
   * @return array{generated: int, skipped: int}
   *   For example, ['generated' => 1, 'skipped' => 23]. Unchanged inputs skip
   *   provider calls; changed inputs atomically replace the matching row.
   *
   * @throws \InvalidArgumentException
   *   When the supplied topic ID is not positive.
   * @throws \RuntimeException
   *   When another run holds the lock or the embedding provider fails.
   *
   * @see docs/architecture/010-embedding-lifecycle.md
   */
  public function indexTopics(?int $topic_id = NULL): array {
    if ($topic_id !== NULL && $topic_id < 1) {
      throw new \InvalidArgumentException('The topic ID must be positive.');
    }
    // Share one lock across queue workers and manual full/topic indexing runs.
    // While valid, it avoids duplicate provider calls and competing writes.
    // Upsert uniqueness alone prevents duplicate rows, not duplicate AI work.
    if (!$this->lock->acquire('med_search_index', self::MED_INDEX_LOCK_TIMEOUT)) {
      throw new \RuntimeException('A topic embedding import is already running.');
    }
    try {
      $config = $this->configFactory->get('med_search.settings');
      $storage = $this->entities->getStorage('node');
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', self::MED_TOPIC_BUNDLE)
        ->condition('langcode', self::MED_CORPUS_LANGCODE)->condition('status', NodeInterface::PUBLISHED);
      if ($topic_id !== NULL) {
        $query->condition('nid', $topic_id);
      }
      $ids = $query->execute();
      $model_verified = FALSE;
      $counts = ['generated' => 0, 'skipped' => 0];
      foreach ($storage->loadMultiple($ids) as $node) {
        $text = $this->input($node);
        $hash = hash('sha256', $text);
        $existing = $this->db->select('med_topic_embeddings', 'e')
          ->fields('e', ['content_hash', 'dimensions'])
          ->condition('topic_id', $node->id())
          ->condition('model_digest', $config->get('model_digest'))
          ->condition('input_version', self::MED_INPUT_VERSION)
          ->condition('slot', self::MED_EMBEDDING_SLOT)
          ->execute()->fetchAssoc();
        if ($existing && $existing['content_hash'] === $hash && (int) $existing['dimensions'] === (int) $config->get('dimensions')) {
          $counts['skipped']++;
          continue;
        }
        if (!$model_verified) {
          $this->embedder->verifyModel();
          $model_verified = TRUE;
        }
        $vector = $this->embedder->embed($text);
        // PostgreSQL accepts the bound vector literal as the column's type.
        $this->db->upsert('med_topic_embeddings')
          ->key(['topic_id', 'model_digest', 'slot', 'input_version'])
          ->fields([
            'topic_id' => $node->id(),
            'model_digest' => $config->get('model_digest'),
            'slot' => self::MED_EMBEDDING_SLOT,
            'input_version' => self::MED_INPUT_VERSION,
            'model' => $this->embedder->modelId(),
            'dimensions' => $config->get('dimensions'),
            'content_hash' => $hash,
            'input_text' => $text,
            'embedding' => json_encode($vector, JSON_THROW_ON_ERROR),
            'generated_at' => $this->time->getCurrentTime(),
          ])
          ->execute();
        $counts['generated']++;
      }
      return $counts;
    }
    finally {
      // Release on success or exception; expiration covers abandoned runs.
      $this->lock->release('med_search_index');
    }
  }

  /**
   * Ranks accessible topics using pgvector cosine similarity.
   *
   * The embedQuery() method converts the question to a vector in the same
   * space as the precomputed topic vectors. "What is HbA1c?" can match A1C.
   * The caller receives accepted topics and scores for display or use as
   * conversational evidence. Embedding debug output can include the vector.
   *
   * @param string $query
   *   Nonblank question, at most MED_MAX_QUERY_LENGTH characters after trim.
   * @param float|null $threshold
   *   Minimum cosine similarity in [-1, 1], or NULL for the configured value.
   * @param int|null $limit
   *   Maximum accepted results, from 1 to MED_MAX_RESULTS, or NULL for config.
   * @param bool $includeEmbedding
   *   Include model/input/vector debug data in the response when TRUE.
   *
   * @return array
   *   Results contain node objects and computed similarity values, followed by
   *   embedding_ms and retrieval_ms timings. No accepted topics means an empty
   *   results list. Optional embedding_debug contains model, input and response
   *   (dimensions and embedding). See docs/architecture/003-semantic-search.md
   *   for illustrative inputs and response shapes.
   *
   * @throws \InvalidArgumentException
   *   When the query, threshold or result limit is invalid.
   * @throws \RuntimeException
   *   When the embedding provider fails or its pinned model changes.
   *
   * @see \Drupal\med_search\AiEmbedder::embedQuery()
   */
  public function search(string $query, ?float $threshold = NULL, ?int $limit = NULL, bool $includeEmbedding = FALSE): array {
    $query = trim($query);
    if ($query === '' || mb_strlen($query) > self::MED_MAX_QUERY_LENGTH) {
      throw new \InvalidArgumentException(sprintf('Enter a query between 1 and %d characters.', self::MED_MAX_QUERY_LENGTH));
    }
    $config = $this->configFactory->get('med_search.settings');
    $threshold ??= (float) $config->get('threshold');
    $limit ??= (int) $config->get('result_limit');
    if (!is_finite($threshold) || $threshold < -1 || $threshold > 1 || $limit < 1 || $limit > self::MED_MAX_RESULTS) {
      throw new \InvalidArgumentException('Invalid search threshold or result limit.');
    }
    $start = hrtime(TRUE);
    $vector = $this->embedder->embedQuery($query);
    $embedding_ms = (hrtime(TRUE) - $start) / self::MED_NANOSECONDS_PER_MILLISECOND;
    $start = hrtime(TRUE);
    // Filter freshness/access before limiting the exact ranking, so stale rows
    // cannot hide valid lower-ranked topics.
    $ranking = $this->db->select('med_topic_embeddings', 'e')
      ->fields('e', ['topic_id', 'content_hash'])
      ->condition('model_digest', $config->get('model_digest'))
      ->condition('dimensions', $config->get('dimensions'))
      ->condition('input_version', self::MED_INPUT_VERSION)
      ->condition('slot', self::MED_EMBEDDING_SLOT);
    // The Database API has no cosine operator; keep only this pgvector-specific
    // expression, binding the vector rather than interpolating it into SQL.
    $ranking->addExpression('1 - (e.embedding <=> CAST(:vector AS vector))', 'similarity', [
      ':vector' => json_encode($vector, JSON_THROW_ON_ERROR),
    ]);
    $rows = $ranking->orderBy('similarity', 'DESC')->orderBy('topic_id')->execute()->fetchAll();
    $storage = $this->entities->getStorage('node');
    $results = [];
    foreach ($rows as $row) {
      if ((float) $row->similarity < $threshold) {
        continue;
      }
      /** @var \Drupal\node\NodeInterface|null $node */
      $node = $storage->load($row->topic_id);
      if (!$node || $node->bundle() !== self::MED_TOPIC_BUNDLE || !$node->isPublished()
        || $node->language()->getId() !== self::MED_CORPUS_LANGCODE || !$node->access('view', $this->currentUser)
        || hash('sha256', $this->input($node)) !== $row->content_hash) {
        continue;
      }
      $results[] = ['node' => $node, 'similarity' => (float) $row->similarity];
      if (count($results) === $limit) {
        break;
      }
    }
    $response = [
      'results' => $results,
      'embedding_ms' => $embedding_ms,
      'retrieval_ms' => (hrtime(TRUE) - $start) / self::MED_NANOSECONDS_PER_MILLISECOND,
    ];
    if ($includeEmbedding) {
      $response['embedding_debug'] = [
        'model' => $this->embedder->modelId(),
        'input' => $this->embedder->queryInput($query),
        'response' => ['dimensions' => count($vector), 'embedding' => $vector],
      ];
    }
    return $response;
  }

}
