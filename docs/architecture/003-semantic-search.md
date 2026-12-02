# ADR 003: Local embeddings and exact pgvector retrieval in Drupal

- Date: 2026-11-24
- Status: Implemented; pending review
- Approved scope: Phase 03, issue #5. No lexical/hybrid search, RAG, recommendations or analytics.

Current implementation note (2026-12-02): the original provider discussion below
records the Phase 03 decision. The current implementation uses `AiEmbedder`
through Drupal AI and the patched Ollama provider. See
[ADR 010: whole-topic embeddings and queued refresh](010-embedding-lifecycle.md)
for the current input/chunking decision, node hooks, queue worker, indexing lock
and limitations, and the [module README](../../web/modules/custom/med_search/README.md)
for current provider setup. Historical calibration results below are preserved.

## Context

MVP 1 requires a Drupal form that turns a natural-language query into semantic results from the 24 imported English Health Topics. The PLAN requires PostgreSQL with pgvector inside the Drupal database, exact retrieval (no HNSW/IVFFlat), no separate vector database and no real patient data.

## Decision

### Provider and model

Use a local [Ollama](https://ollama.com) server with `nomic-embed-text:v1.5`, pinned by its manifest digest `0a109f422b47e3a30ba2b10eca18548e944e8a23073ee3f3e947efcf3c45e59f`.

- Measured output: 768 finite dimensions with a nonzero norm.
- Context: 2,048 tokens requested with `truncate: false`. The longest topic input embedded without truncation, so oversize input fails loudly instead of silently losing text.
- The model uses task prefixes: `search_document:` for topic inputs and `search_query:` for queries.
- Local inference sends no query or corpus text to a third party and needs no API key.

The previously installed local model (`gemma3:4b`) is a completion/vision model and does not serve embeddings, so it was not used.

### Drupal integration

A small `med_search` module contains:

- `OllamaEmbedder`: a Guzzle client for `/api/tags` and `/api/embed`. It checks the model name and digest before each use, validates the vector's dimensions and values, and replaces provider exceptions with generic messages so query text is never logged.
- `SemanticSearch`: builds the deterministic topic input (`topic-v1`), indexes topics and runs the exact cosine query.
- `SemanticSearchForm`: a Form API page at `/search/semantic` using the `access content` permission and the active Olivero theme.

Drupal AI and its [Ollama Provider](https://www.drupal.org/project/ai_provider_ollama) remain candidates for embedding generation. The initial implementation used the direct adapter while the integrations were prerelease. In a live HTTP comparison with Ollama 0.40.18, the endpoint used by Ollama Provider 1.2.0-rc3 reproduced the same cosine distance for a short query. For a longer input made from three MedlinePlus summaries, `/v1/embeddings` returned HTTP 200 and reported 2,048 prompt tokens. The direct `/api/embed` request with `truncate: false` and a 2,048-token context returned HTTP 400. This compared endpoints directly.

Keep the direct adapter until strict handling of oversized input is available through the provider and the integration can preserve model-digest and vector validation. Track strict mode in [Drupal issue #3612033](https://git.drupalcode.org/project/ai_provider_ollama/-/work_items/3612033) and adoption in [medDiscover issue #17](https://github.com/edutrul/meddiscover/issues/17). Before switching, exercise the provider end to end in Drupal with both inputs.

### Storage

`med_topic_embeddings` (created by `hook_schema()` with a pgvector `vector` column) stores one row per topic, model digest, slot and input version. The table holds the model name, digest, dimensions, SHA-256 content hash, the exact input text and the generation time. Database constraints enforce `vector_dims(embedding) = dimensions` and a cascading foreign key to `node.nid`. No topic content is duplicated outside this reproducible input record.

The topic input concatenates title, meta description, plain-text summary, also-called and see-reference terms, and MeSH descriptor labels. Adding the alias/MeSH metadata improved calibration similarities for vocabulary queries such as “What is HbA1c?” (0.652 → 0.682). It is controlled by `include_metadata`.

### Indexing and freshness

`scripts/search/index.php` takes a lock and verifies the pinned model. It embeds only topics whose input hash, dimensions or model digest changed, then upserts on the unique key. Reruns create no duplicates; an unchanged corpus reports `generated: 0, skipped: 24`.

### SemanticSearch API examples and defensive behavior

`SemanticSearch::input(NodeInterface $node)` accepts a Drupal node and returns
one reproducible document string. It uses `hasField()` and `isEmpty()` before
reading text fields or following MeSH references. Missing/empty text fields
contribute blank text; missing referenced entities and missing/empty descriptor
labels are omitted. It does not change the original fields. For example, with
metadata enabled, a synthetic node could produce:

```text
search_document: Title: Example
Description: Short text
Summary: Details
Alternative terms: Alias one; Alias two; Reference
MeSH: Synthetic MeSH
```

With metadata disabled, the last two lines are absent. The populated `topic-v1`
representation is unchanged, preserving existing embedding hashes.

`indexTopics(?int $topic_id = NULL)` accepts a positive node ID or `NULL` for all
eligible topics. It uses a Drupal entity query with `NodeInterface::PUBLISHED`.
The corpus language remains explicitly English (`MED_CORPUS_LANGCODE`), even
if the site's default language changes. Core `LanguageInterface::LANGCODE_DEFAULT`
is the special marker `x-default`, not the content language code `en`.
Unknown, unpublished or non-English IDs produce zero counts; nonpositive IDs
are rejected before acquiring the indexing lock. An illustrative response is:

```php
['generated' => 1, 'skipped' => 23]
```

Embedding storage is a custom Schema API table, not a content entity. Reads use
Drupal Database API `select()` and writes use `upsert()` with the composite key
`topic_id`, `model_digest`, `slot`, `input_version`. This retains atomic PostgreSQL
conflict handling. Bound vector literals are accepted as the column's vector type.
Only the pgvector cosine calculation needs a database-specific expression through
`addExpression()`, with the query vector passed as a bound parameter.

`search('synthetic query', 0.5, 2, FALSE)` passes the question, minimum cosine
similarity, maximum accepted results and optional embedding-debug flag. Omitting
the threshold or limit uses configuration. Blank/overlong queries, nonfinite or
out-of-range thresholds, and limits outside 1–20 are rejected before calling AI.
The response is a PHP array containing real node objects, not serialized nodes.
This example shows its shape; the scores and timings below are illustrative,
not measured relevance results:

```php
[
  'results' => [
    ['node' => $topic_node, 'similarity' => 1.0], // NodeInterface object.
  ],
  'embedding_ms' => 12.0,
  'retrieval_ms' => 3.0,
]
```

An empty result has `'results' => []` and the same timing keys. With the fourth
argument `TRUE`, an additional `embedding_debug` array contains `model`, `input`
(the prefixed question) and `response` (`dimensions` and the actual `embedding`
array). Debug data contains the question and must not be logged by default.
Freshness, language, publication and current-account view access are checked
before applying the result limit. Provider failures propagate to callers;
the indexing lock is released in a `finally` block even on failure.

Regression coverage in `SemanticSearchTest` uses real Drupal fields and isolated
PostgreSQL tables with synthetic three-dimensional vectors, without external AI:

```sh
rtk proxy ddev exec vendor/bin/phpunit web/modules/custom/med_search/tests/src/Kernel/SemanticSearchTest.php
```

At query time, a row whose stored hash no longer matches the topic's current input is ignored until it is reindexed. The same applies to topics that are unpublished, non-English or inaccessible to the user, so stale vectors are never shown.

### Retrieval

The query is a bound-parameter SQL statement:
`1 - (embedding <=> CAST(:vector AS vector))`, filtered by model digest, dimensions and input version and ordered by similarity. Without an ANN index, PostgreSQL computes the exact cosine distance for every row. Freshness and access filters run before the result limit, so filtered rows cannot hide valid lower-ranked topics.

Defaults (`med_search.settings`): threshold `0.62`, limit `5` (allowed range 1–20). Queries must be 1–500 characters.

### Threshold

The 0.62 threshold was selected from calibration queries only. In calibration, the lowest top-ranked expected topic scored 0.682 and the highest out-of-domain query scored 0.553. Held-out and out-of-corpus scope-probe queries were then run unchanged. See [semantic evaluation](../evaluation/semantic-search.md).

## Privacy

The form disables form caching, uses POST and keeps results in temporary form state only. Provider errors are replaced before they reach Drupal logging. `scripts/search/check_privacy.php` confirms that a synthetic test query is absent from `cache_form` and `watchdog`. Evaluation uses only synthetic queries.

## Alternatives and consequences

- **Hosted embedding APIs** would add credentials, cost and third-party data transfer for no measured benefit on 24 topics.
- **Approximate indexes** (HNSW/IVFFlat) are out of scope; exact search over 24 rows takes about 1–2 ms.
- **Solr dense vectors / a separate vector database** violate the single-database requirement.
- **Chunking** was deferred because the approved topic inputs fit the model context.
  Field concatenation creates one topic document; it does not split text into
  passages. [ADR 010](010-embedding-lifecycle.md) records the alternatives,
  tradeoffs and conditions for revisiting this choice.

Search requires a reachable Ollama server with the pinned digest. If the provider is missing or changed, the form shows a generic “temporarily unavailable” message and never falls back to stale or mismatched vectors. Changing the model or input format requires a new digest or `MED_INPUT_VERSION` and a full reindex. Old rows remain until they are explicitly removed.
