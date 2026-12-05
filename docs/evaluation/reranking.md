# Optional reranking (Phase 12, stage 4)

A post-retrieval stage for Ask: the local model grades each retrieved topic 0–3 for the question, and the best graded topics become the sources. It is **off by default** and toggled at `/admin/config/search/med-search` ("Rerank retrieved topics before answering") or `med_search.settings:rerank_enabled`.

Semantic retrieval, the homepage router and hybrid search are unchanged. Only the Ask pipeline reorders its sources.

## How it works

- `Rerank\LlmReranker` (`llm-pointwise-v1`): one structured call grades every candidate from its title and the first 300 characters of its description. Grades are validated: every candidate exactly once, integers 0–3. Ties keep the retriever order, so a reranker that cannot tell topics apart changes nothing.
- `ConversationalSearch` reranks after retrieval and before choosing sources. When reranking fails, it keeps the retriever order and records the error class. Reranking never blocks an answer.
- Nothing is overwritten. Each result keeps its retriever `score` and `ranks['semantic']`, and gains `rerank_score` and `ranks['rerank']`. `med_eval` stores `original_position`, `rerank_position` and `rerank_score` next to `position` and the human ranking. Rerank tokens are added to the run's token count and latency appears as the `rerank` stage.
- The dashboard metrics tab adds a **reranked** row, scored against the same human grades as the retriever and displayed rankings. The run review page shows a "Reranked #" column.

## Why an LLM reranker and not a cross-encoder

A cross-encoder (for example bge-reranker) needs a new Python service and model in DDEV. The LLM reranker reuses the existing Drupal AI + Ollama stack, adds no infrastructure and can be measured today. `RerankerInterface` keeps the door open for a cross-encoder implementation.

## Results against the frozen baseline (2026-12-05)

Same settings as the baseline plus reranking: `docs/evaluation/baselines/rag-rerank-llm.json`.

| Metric | Baseline | Rerank | Δ |
|---|---|---|---|
| Retrieval P@1 (holdout, 25 queries) | 0.880 | 0.920 | +0.040 |
| Retrieval MRR@5 | 0.900 | 0.920 | +0.020 |
| Retrieval NDCG@3 / NDCG@5 | 0.855 / 0.884 | 0.862 / 0.891 | +0.007 / +0.007 |
| Retrieval Hit@3, R@5 | 0.920, 0.900 | 0.920, 0.900 | 0 |
| Ask expected behavior (31 cases) | 31/31 | 31/31 | 0 |
| Citation precision | 0.867 | 0.817 | −0.050 |
| Lexical support | 0.947 | 0.940 | −0.007 |
| Rerank latency in Ask, p50 | – | 3.6 s | +3.6 s |
| End-to-end p95 | 22.4 s | 27.6 s | +5.3 s |
| Rerank input tokens per call | – | 450 | +450 |
| Cost | $0 | $0 | local model |

The end-to-end p50 went down (5.3 → 4.8 s) because p50 is dominated by cases that never reach generation (urgent and abstained). Generation latency varies by several seconds between runs, so compare p95 and the rerank stage itself.

## Recommendation

**Keep reranking off by default.** On this corpus it fixes one ranking in 25 (P@1 +0.04), but costs about 3.6 s per answer and slightly lowers citation precision. The semantic retriever is already strong on 24 topics, so a reranker has little room to help. Turn it on for demos or for a larger corpus, and judge it with the human-graded "reranked" row in the dashboard.
