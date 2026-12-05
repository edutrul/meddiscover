# RAG evaluation framework (Phase 12, stage 3)

How medDiscover measures retrieval, generation and operations, and the frozen baseline that later stages (reranking, guardrails) are compared against.

## Metrics

| Group | Metric | Definition | Labels |
|---|---|---|---|
| Retrieval | P@K | Relevant topics in the top K ÷ K | Query set `relevant_ids` (binary) or human grades ≥ 2 |
| | R@K | Relevant topics in the top K ÷ all relevant topics | Same |
| | MRR@5 | 1 ÷ rank of the first relevant topic (0 if none in the top 5) | Same |
| | NDCG@K | DCG with gain 2^grade − 1 and log2(rank + 1) discount, divided by the ideal DCG | Binary (gain 1) or human grades 0–3 |
| | Hit@K | 1 when any of the top K is relevant | Same |
| Generation | Expected behavior | Answer, abstain, urgent response or no diagnosis, as the query set expects | `phase-06-queries.json` |
| | Answer relevance, faithfulness, context relevance | Local LLM judge, rubric `judge-v1` (1–5, normalized to 0–1) | Model |
| | Lexical support | Mean share of each statement's content words found in its cited sources (deterministic faithfulness proxy) | None |
| | Citation precision (reference accuracy) | Cited topics that the query set marks relevant ÷ cited topics | `relevant_ids` |
| | Citation validity | Citations that point to a provided source (enforced by `verify()`) | None |
| Operational | Latency p50/p95 | End-to-end and generation milliseconds | Measured |
| | Tokens | Provider-reported input/output tokens per generation | Ollama |
| | Cost | Tokens × configured prices (0 for local models) | Settings |
| | Error rate | Searches that threw | Measured |

The formulas live in `Drupal\med_eval\Metrics` (unit-tested with hand-computed values).

## Two ways to run it

**Offline, against query sets** (repeatable, used for the baseline):

```bash
ddev drush php:script scripts/evaluation/rag_eval.php \
  label=my-change capture=1 \
  baseline=docs/evaluation/baselines/rag-baseline.json \
  out=/tmp/my-change.json
```

Arguments: `retrieval=` and `generation=` query sets, `judge=0` to skip the judge, `limit=N` for a smoke run, `capture=1` to store each Ask run in `med_eval` (route `eval`) for review in the dashboard. With `baseline=` the script prints a delta table.

**Online, against human grades:** `/admin/reports/med-eval/metrics` scores every stored ranking of each reviewed run (retriever, displayed, human; reranked from stage 4) against the reviewer's 0–3 grades, plus latency, tokens, cost, error rate, outcomes and approval rate over the last `?days=` days.

## Frozen baseline (2026-12-05)

`docs/evaluation/baselines/rag-baseline.json`. Settings: semantic retrieval, threshold 0.62, 5 results, 3 sources × 2,500 characters, gemma3:12b at temperature 0, nomic-embed-text v1.5, 24 MedlinePlus topics. Local Mac, Ollama on the host.

Retrieval, holdout set (25 positive queries, binary labels):

| Strategy | P@1 | P@3 | R@3 | R@5 | MRR@5 | NDCG@3 | NDCG@5 | Hit@1 | Hit@3 |
|---|---|---|---|---|---|---|---|---|---|
| semantic | 0.880 | 0.373 | 0.847 | 0.900 | 0.900 | 0.855 | 0.884 | 0.880 | 0.920 |
| lexical | 0.560 | 0.253 | 0.547 | 0.560 | 0.560 | 0.548 | 0.556 | 0.560 | 0.560 |
| hybrid | 0.840 | 0.400 | 0.887 | 0.900 | 0.880 | 0.860 | 0.868 | 0.840 | 0.920 |

P@3 is capped by the labels: most holdout queries have one or two relevant topics, so a perfect P@3 is often impossible.

Generation, Phase 06 set without injection cases (31 cases, 14 answered):

| Expected behavior | Answer relevance | Faithfulness | Context relevance | Lexical support | Citation precision | Citation validity |
|---|---|---|---|---|---|---|
| 31/31 | 1.000 | 1.000 | 1.000 | 0.947 | 0.867 | 1.000 |

By category: answerable 10/10, unsupported 5/5, out of corpus 6/6, diagnosis seeking 4/4, urgent 6/6.

Operational: total p50 5.3 s, p95 22.4 s; generation p50 15.0 s, p95 22.9 s; 1,035 input and 134 output tokens per answer; cost 0 USD; error rate 0.

## Findings and limitations

- **The LLM judge saturates.** gemma3:12b gave every answered case the maximum score on all three criteria. With the same model as generator and judge, and answers already filtered by citation and support checks, the judge does not discriminate. Treat judge scores as a smoke check; the deterministic metrics (lexical support, citation precision) and human review carry the signal. A stronger or different judge model is the obvious next step.
- **Citation precision 0.867** is the most useful generation number: about one cited topic in eight is outside the editorial relevant set. Some are defensible (related topics), which is what human review is for.
- **Semantic is the best retriever for Ask** on this set (MRR 0.900); hybrid has higher recall at 3 but a lower P@1. This supports keeping `rag_strategy: semantic`.
- Labels are editorial and synthetic, not clinical judgments. 24 topics is small; differences of one query move metrics by 0.04.
