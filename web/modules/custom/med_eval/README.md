# medDiscover RAG Evaluation

Opt-in, redacted storage of search runs. It is the data layer for human review, evaluation metrics, reranking comparisons and guardrail routing (Phase 12). **Off by default.**

## Table of contents

- How it works
- What a run stores
- Privacy
- Requirements
- Configuration
- Commands
- Tests
- Maintainers

## How it works

- `med_search` dispatches two events per search. `SearchCompletedEvent` carries aggregate-safe facts only and feeds `med_analytics`. `SearchTraceEvent` carries the query, the routing decision and the full response, and only `med_eval` listens to it.
- `EventSubscriber\SearchTraceSubscriber` hands the trace to `RunRecorder`. When storage is disabled nothing is written. A storage failure is logged by exception class and never breaks the search page.
- `ConversationalSearch` adds a `generation` block to its response: model ID, provider-reported token usage (`UsageReportingInterface`), the retriever order before cited topics move first, and the topics sent to the model as sources.
- `Hook\EvalHooks::cron()` deletes runs older than the retention period.

## What a run stores

| Table | Column | Content |
|---|---|---|
| `med_eval_run` | `run_id`, `created` | UUID and Unix timestamp |
| | `query`, `query_hash`, `redactions` | Redacted query, SHA-256 of the normalized redacted text, replacement count |
| | `strategy`, `route` | Strategy ID and routing decision (`manual`, `ask`, `hybrid`, `urgent`) |
| | `answer_status`, `answer_reason`, `answer` | Outcome, reason or urgent type, JSON statements with cited topic IDs |
| | `model`, `config` | Answer model and a snapshot of `med_search.settings` plus a system prompt version |
| | `timings` | Milliseconds by stage: total, embedding, retrieval, enrichment, generation |
| | `tokens_in`, `tokens_out`, `cost` | Provider-reported tokens (NULL when not reported, never estimated) and cost from configured prices |
| | `error` | Exception class only, never the message |
| `med_eval_result` | `topic_id`, `nid`, `title` | One row per retrieved topic |
| | `score`, `ranks` | Retriever score (cosine similarity, RRF or BM25) and per-signal ranks |
| | `original_position`, `position` | Retriever order and the order shown to the visitor |
| | `used_as_source`, `cited` | Sent to the model, cited by a verified statement |

Original positions are never overwritten. Later stages store their own ranking next to them.

## Human review dashboard

| Path | Purpose |
|---|---|
| `/admin/reports/med-eval` | Run history, newest first. Filters: review status (pending, approved, rejected, corrected) and `?strategy=`. Shows route, outcome, latency, tokens and review state |
| `/admin/reports/med-eval/run/{run_id}` | Review one run (see below) |
| `/admin/reports/med-eval/export/json` · `/export/csv` | Runs with topics and judgments; `?status=` filter. CSV cells that start with `=`, `+`, `-` or `@` are prefixed with `'` |

The review page shows the redacted query, route, outcome, model, tokens, latency by stage and the settings snapshot, then:

- **Retrieved topics** with score, retriever position, displayed position, and whether each was a source or cited.
- **Relevance grade** per topic: 0 Irrelevant, 1 Slightly relevant, 2 Relevant, 3 Highly relevant.
- **Human ranking:** drag rows into the ideal order (core `tabledrag`, no extra JavaScript framework; "Show row weights" works without a mouse).
- **Verdict:** approve, reject, or correct with a corrected answer, plus a reviewer comment.

`ReviewStorage` writes judgments to their own columns (`human_grade`, `human_position`, `review_status`, `corrected_answer`, `review_comment`, `reviewer_uid`, `reviewed`). `original_position` and `position` never change. Feedback is not used to train or tune anything.

Log in locally with `ddev drush uli`, then open `/admin/reports/med-eval?status=pending`. The permission is "Review medDiscover search runs".

## Review routing

`ReviewRouter` stores flags in `review_flags` (for example `low_evidence`, `diagnosis_seeking`, `pii_redacted`, `injection`). `/admin/reports/med-eval?status=flagged` lists pending runs that have flags. See `docs/evaluation/guardrails.md`.

## Metrics

- `Metrics`: P@K, R@K, MRR, NDCG@K (graded), Hit@K, mean and percentiles.
- `LlmJudge`: answer relevance, faithfulness and context relevance with the local model and the versioned rubric `judge-v1`.
- `EvalReport` and `/admin/reports/med-eval/metrics`: each stored ranking (retriever, displayed, human) scored against reviewer grades, plus operational metrics.
- `scripts/evaluation/rag_eval.php`: offline evaluation against query sets with a frozen baseline. See `docs/evaluation/rag-evaluation.md`.

## Privacy

The repository default is still "no query text stored". Enabling this module's storage is an explicit evaluation decision:

- `PiiRedactor` replaces emails, URLs, dates, phone numbers, numbers of six or more digits and self-introduced names ("my name is …", "me llamo …") before the insert. Clinical numbers such as "type 2" or "120 80" are kept.
- Pattern redaction cannot find every identifier, so storage is off by default, retention-limited (30 days by default) and restricted by permission.
- No user ID, IP address, session or cookie is stored.

## Requirements

- `med_search`.

## Configuration

| Path | Purpose | Permission |
|---|---|---|
| `/admin/config/search/med-eval` | `enabled` (default off), `retention_days` (30, range 1–365), token prices (0 for local models) | Administer medDiscover RAG evaluation |

The exported configuration keeps storage off. To enable it on one machine only, override it in the git-ignored `web/sites/default/settings.local.php`:

```php
$config['med_eval.settings']['enabled'] = TRUE;
```

## Commands

```bash
ddev drush med-eval:capture "What is HbA1c?" "knee pain when walking"   # Route like the homepage and store each run
ddev drush med-eval:capture --strategy=semantic "sleep apnea"            # Force a strategy
ddev drush med-eval:purge                                                # Apply retention now
```

## Tests

```bash
ddev exec vendor/bin/phpunit web/modules/custom/med_eval
```

- `Unit\PiiRedactorTest`: redaction and preserved clinical wording.
- `Kernel\ReviewStorageTest`: judgments kept apart from the retriever ranking, numeric topic IDs, validation before any write, export and CSV formula neutralization.
- `Kernel\RunRecorderTest`: off by default, redacted storage through the event, original vs displayed positions, sources and citations, tokens and cost, failure class, retention.

## Maintainers

medDiscover POC.
