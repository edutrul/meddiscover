# ADR 010: Whole-topic embeddings and queued refresh

- Date: 2026-12-02
- Status: Documents the existing implementation; no runtime change
- Scope: Clarification of ADR 003, issues #106, #108 and #110

## Context

The approved corpus is 24 English MedlinePlus health topics. Search returns
topics, and content editors can update their Drupal nodes. Embeddings must match
the current searchable text without making a node-save request wait for AI.
[ADR 003](003-semantic-search.md) records the original input-size checks and
calibration. This ADR explains the current code without claiming a new benchmark.

## Decision: one document and vector per topic

[`SemanticSearch::input()`](../../web/modules/custom/med_search/src/SemanticSearch.php)
concatenates labeled fields in a fixed order: title, description and plain-text
summary, followed by alternative terms and MeSH labels when `include_metadata`
is enabled. A synthetic example is:

```text
search_document: Title: Example
Description: Short description
Summary: Full topic summary
Alternative terms: Alias one; Alias two
MeSH: Descriptor one
```

These fields describe the same topic. Combining them gives its single vector
both the summary and useful terminology. Original Drupal fields stay separate;
the exact combined string is stored as `input_text` beside its embedding and
SHA-256 hash. `topic-v1` identifies this input format; slot `topic` identifies
the whole-topic embedding. Missing/empty fields are guarded by Field API checks.

**Field concatenation and chunking solve different problems.** Concatenation
builds a document from structured fields. Chunking would divide that document
into smaller passages, each with its own vector. They could be used together.
Concatenation alone does not reduce token count or prevent oversized inputs.

| Option | Rationale and tradeoff |
|---|---|
| One concatenated document per topic (chosen) | The approved inputs fitted the configured context in the original validation. Matches topic-level results, keeps full-topic context together and makes hashing/storage/ranking simple. A small relevant detail may be diluted by other topic text. |
| Multiple passage chunks per topic (deferred) | Can help with long documents and passage-specific retrieval. Requires chunk boundaries, stable IDs, possible overlap, multiple vectors, topic deduplication/score aggregation and passage-level provenance. No comparative evaluation here establishes that it improves this corpus. |
| Separate vectors per field (deferred) | Could weight field-specific matches, but requires combining scores and handling sparse fields. The current retrieval/evaluation contract uses one topic vector. |

[`AiEmbedder`](../../web/modules/custom/med_search/src/AiEmbedder.php) uses the
Drupal AI embeddings provider with strict input handling (`truncate: FALSE`) and
configured dimensions/context. Oversized input should fail rather than silently
lose text through the patched Ollama integration. Revisit chunking when longer
documents exceed that context or reviewed evaluation shows passage retrieval
helps. Recheck the full concatenated input, including metadata, after corpus or
model changes. Conversational `sourceText()` truncation limits prompt excerpts;
it is not embedding chunking or a separate passage index.

## Decision: defer generation through Drupal's queue

The node save stores content first. Embedding generation is a separate operation
because provider requests can be slow or fail. This keeps provider latency and
availability out of the save request, at the cost of delayed search freshness.

```mermaid
sequenceDiagram
    participant Editor
    participant Hook as TopicEmbeddingHooks
    participant Queue as med_topic_embedding queue
    participant Worker as TopicEmbedding worker
    participant Indexer as SemanticSearch
    participant Provider as AI embeddings provider
    participant DB as pgvector storage
    Editor->>Hook: Save node (insert/update)
    Hook->>Queue: createItem(integer node ID)
    Note over Queue,Worker: Later: Drupal cron or Drush queue:run
    Queue->>Worker: processItem(item data)
    Worker->>Indexer: indexTopics(node ID)
    Indexer->>Indexer: Acquire shared lock; load eligible node; build input/hash
    alt Stored hash/dimensions are current for model and input version
        Indexer-->>Worker: Skip provider call
    else Embedding missing or changed
        Indexer->>Provider: Verify model and embed full input
        Provider-->>Indexer: Validated vector
        Indexer->>DB: Atomic upsert of vector, text and metadata
    end
    Indexer->>Indexer: Release lock in finally
    Worker-->>Queue: Return successfully; runner deletes item
```

1. [`TopicEmbeddingHooks::queueEmbedding()`](../../web/modules/custom/med_search/src/Hook/TopicEmbeddingHooks.php)
   implements `hook_node_insert` and `hook_node_update` through Drupal attributes.
   It accepts only published English `med_health_topic` nodes on the default
   revision. If the original node was published and its `input()` is unchanged,
   no item is added.
2. `createItem((int) $node->id())` stores only the node ID, for example integer
   `42`. Drupal's entity ID contract allows `string|int|null`; casting normalizes
   a saved ID to this queue's integer payload. It does not generate a vector.
3. [`TopicEmbedding::processItem()`](../../web/modules/custom/med_search/src/Plugin/QueueWorker/TopicEmbedding.php)
   receives that payload and calls `$this->search->indexTopics((int) $data)`.
   Here `$search` is the service property; `indexTopics()` performs indexing,
   whereas `search()` takes a question and retrieves results.
4. The indexer reloads current eligible content. If node 42 changed again after
   enqueueing, it indexes the latest content, not a serialized old node. If the
   node was deleted, unpublished or became ineligible, no vector is generated.
5. Hash/dimensions checks skip unchanged rows for the selected model digest,
   input version and slot. Otherwise the provider generates a vector and the
   Database API upserts it on the composite key. The runner removes an item
   after successful processing.

Cron discovers the matching `med_topic_embedding` plugin. Its `cron: ['time' =>
30]` is a processing budget, not an every-30-seconds schedule or a hard timeout
on an individual AI request. Pending items can also be processed manually:

```sh
rtk proxy ddev drush queue:run med_topic_embedding
```

## Decision: share an indexing lock

`indexTopics()` acquires Drupal's `med_search_index` lock for both queued topic
refreshes and manual indexing, including the full-corpus
[`scripts/search/index.php`](../../scripts/search/index.php) entry point.
While the lock is valid, a second process cannot acquire it and start competing
indexing work. For example, a manual run during cron indexing is rejected.
This avoids duplicate provider calls and competing writes based on the same
old hash. The unique upsert key prevents duplicate rows; it does not prevent
duplicate AI work by itself.

`MED_INDEX_LOCK_TIMEOUT = 900` means a 15-minute expiration, **not** a wait for
acquisition and not a runtime limit. A failed acquisition throws immediately.
`finally` releases the lock after success or an exception; expiration permits
recovery from an abandoned lock. There is no renewal: a run that outlives the
lease can overlap another run. This is a coarse global lock, so even refreshes
of different topics are serialized while it is valid.

The worker converts indexing `RuntimeException`s (including lock contention or
provider failure) into `SuspendQueueException`. Drupal cron releases the claimed
item and stops processing this queue for that pass, allowing a later retry.
The indexer does not itself schedule retries or provide backoff/dead-letter logic.

## Consequences and operational limits

- Delivery is not exactly once. Repeated saves can queue repeated IDs; there is
  no queue-item deduplication. A later item normally finds the current hash and
  skips generation. Atomic writes and the shared lock complement that check.
- Queue processing depends on cron or an explicit runner; saving alone does not
  start a background daemon. The queue's item claim/lease and the 900-second
  application indexing lock are separate mechanisms. Long provider calls can
  outlast a claim; the global lock protects indexing only while it remains valid.
- The lock does not block node edits. A concurrent save can make a generated
  vector stale; query-time hash checks exclude it until refreshed. This is not
  an atomic content snapshot across saving, indexing and searching.
- Search also filters unpublished/non-English/inaccessible nodes and incompatible
  model/input records. Content can temporarily disappear from semantic results
  while its replacement embedding is pending; old rows need not be deleted first.
- Node hooks do not enqueue all affected topics when a referenced MeSH term,
  metadata setting or model changes independently. Reindex affected topics or
  the corpus explicitly; automatic propagation and old-row cleanup remain
  separate work. Do not infer those features from this queue.

## Alternatives and validation

Synchronous generation would tie saves to the provider. A separate worker service
would add infrastructure beyond the POC's needs. Per-topic locks or queue-item
deduplication may improve throughput later, but the current small corpus uses
core queues and a single Drupal lock.

[`SemanticSearchTest`](../../web/modules/custom/med_search/tests/src/Kernel/SemanticSearchTest.php)
exercises real fields, node-save hooks, the database queue and registered worker
with isolated PostgreSQL tables and synthetic vectors. It verifies integer
payloads, latest-content processing, stored input/vector, idempotent duplicate
processing and unchanged-save skipping. It does not simulate concurrent processes,
lease expiration or external AI quality. This documentation adds no new runtime
behavior or relevance measurements.
