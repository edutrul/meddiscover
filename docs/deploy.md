# Deployment to the demo server

The public demo at <https://meddiscover.eduardotelaya.com> runs the same DDEV project as local development, on a small CPU-only VPS behind the shared launchpad Caddy proxy. Every push to `main` deploys automatically once Foundation CI passes. You can also deploy by hand from **Actions → Deploy → Run workflow**.

## How it works

1. `.github/workflows/deploy.yml` runs after a successful Foundation run on a push to `main`. It also runs from a manual dispatch.
2. The workflow connects over SSH with a dedicated key and asks for exactly one commit: `deploy <sha>`. In the server's `authorized_keys`, that key is limited to a forced command:

   ```text
   restrict,command="bash /home/<user>/apps/meddiscover/scripts/deploy/deploy.sh" ssh-ed25519 AAAA… meddiscover-deploy
   ```

   `restrict` disables the shell, PTY and port, agent and X11 forwarding. The script ignores any command other than `deploy <40-hex sha>`, and refuses commits that are not on `origin/main`.
3. `scripts/deploy/deploy.sh` runs on the server and does the following:
   1. Takes a lock, so only one deploy runs at a time.
   2. Exports the database to `~/backups/meddiscover/db-<UTC timestamp>.sql.gz` and keeps the newest seven exports.
   3. Checks out the commit, then re-executes the freshly checked-out copy of itself.
   4. Runs `composer install`, `drush updatedb`, `drush config:import` and `drush cache:rebuild`.
   5. Runs smoke checks:
      - the home page returns 200;
      - the review dashboard returns 403 to anonymous visitors;
      - semantic search returns results for `migraine`;
      - Ask runs once for each curated example question. This loads the generation model and pre-computes those cached answers (see "Cached example answers" below).
   6. If any step after the checkout fails, it checks out the previous commit and imports the database backup.
4. Finally the workflow checks the public site from the outside.

Repository secrets used by the workflow:

| Secret | Contents |
|---|---|
| `DEPLOY_SSH_KEY` | Private half of the restricted key. It is used nowhere else. |
| `DEPLOY_KNOWN_HOSTS` | The server's host keys. The job uses `StrictHostKeyChecking=yes`. |
| `DEPLOY_HOST`, `DEPLOY_USER` | SSH target. Kept out of the public repository. |

## Server-only settings

The server uses a smaller generation model than local development. `drush config:import` would reset values stored in active configuration, so server-specific values live as overrides in the git-ignored `web/sites/default/settings.local.php`:

```php
$config['ai_provider_ollama.settings']['host_name'] = 'http://meddiscover-ollama';
$config['ai.settings']['default_providers']['chat']['model_id'] = 'meddiscover-qwen:0.5b';
$config['ai.settings']['default_providers']['chat_with_structured_response']['model_id'] = 'meddiscover-qwen:0.5b';
$config['med_search.settings']['generation_model_digest'] = '<digest of meddiscover-qwen:0.5b>';
$config['med_search.settings']['generation_max_tokens'] = 320;
$config['med_search.settings']['rag_sources'] = 1;
$config['med_search.settings']['rag_source_chars'] = 1200;
$config['med_search.settings']['rerank_enabled'] = FALSE;
// Thread-pinned copy of nomic (see "CPU and threads" below).
$config['ai.settings']['default_providers']['embeddings']['model_id'] = 'meddiscover-nomic:v1.5';
$config['med_search.settings']['model_digest'] = '<digest of meddiscover-nomic:v1.5>';
```

`med_eval.settings:enabled` stays `false` on the server (the exported default), so public visitors' searches are not stored. The LLM reranker stays off because qwen 0.5b is too weak to grade relevance; see [reranking](evaluation/reranking.md).

## Ollama on the server

Ollama runs in its own container (`meddiscover-ollama`), outside DDEV. Its configuration file, `compose.ollama.yml` on the server, sets the following limits:

| Setting | Value | Why |
|---|---|---|
| CPU | `cpuset: "0-3"` | The VPS has 6 vCPUs and no GPU. Ollama gets 4 fixed cores; see "CPU and threads" below. |
| Memory | 4.5 GB | |
| `OLLAMA_MAX_LOADED_MODELS` | `2` | The embedding model (`meddiscover-nomic:v1.5`, ~390 MB) and the generation model (`meddiscover-qwen:0.5b`, ~490 MB) stay in memory together. |
| `OLLAMA_NUM_PARALLEL` | `1` | |
| `OLLAMA_KEEP_ALIVE` | `-1` (forever) | With Ollama's default of 5 minutes, both models unloaded after a quiet spell. The next visitor then paid ~9 s to reload the embedding model and ~6 s to reload qwen. Both models together use under 1 GB of the 4.5 GB limit, so nothing is gained by unloading them. Write `-1`, not `1`: a bare number is seconds, so `1` would unload the models after one second. |

Measured on the server, warm, using the service calls rather than HTTP:

- semantic retrieval: 0.1–0.3 s;
- urgent and abstained answers: under 1 s;
- a generated answer: 5–11 s, almost all of it CPU generation of the structured JSON answer at 10–17 tokens/s.

### CPU and threads

On 2026-12-06 a visitor's Ask took 35 s. The query embedding alone took 10 s, although both models were loaded. Two causes added up:

1. **CPU quota throttling.** `cpus: 4` is a CFS quota: up to 4 CPUs' worth of time per 100 ms, spread over all 6 host cores. llama.cpp runs short bursts on every thread, exhausts the quota and is paused until the next period. During 5 test embeddings the container was throttled for 14 s in total (`nr_throttled` / `throttled_usec` in the container's `cpu.stat`).
2. **Thread oversubscription.** Without `num_thread`, llama.cpp starts one thread per host core (6). Its threads spin-wait for each other, so when there are more threads than usable cores, or another process holds a core, every operation waits for the slowest thread. With `cpuset: "0-3"` and the default thread count, a 3-token embedding still took about 2 s. With `num_thread` set to 4, 2 or 1, it took 0.08–0.2 s.

The fix:

- **`cpuset: "0-3"` instead of `cpus: 4`.** The cores are fixed, so there is no quota to exhaust.
- **A fixed thread count for each model.** `meddiscover-qwen:0.5b` already had `num_thread 4`. For embeddings, `meddiscover-nomic:v1.5` is the same nomic weights with `num_thread 4`, built from the server-side `Ollama.Modelfile.meddiscover-nomic`:

  ```text
  FROM nomic-embed-text:v1.5
  PARAMETER num_thread 4
  ```

  A new model name means a new digest. Changing it therefore takes the two overrides above, plus a re-index with `scripts/search/index.php`: 24 topics took about 1.5 minutes.

Measured with qwen, 4 threads was faster than 3 or 2. Any other model added to this Ollama should also pin `num_thread` to the cores it can use.

The models are loaded into memory again in three cases:

- the container restarts (`restart: unless-stopped` brings it back, and the first search loads the models);
- someone runs `ollama stop`;
- a deployment runs, because its smoke checks load both models.

### Token limit for answers

qwen 0.5b pretty-prints its JSON answer: line breaks and indentation around every statement. Those whitespace tokens count toward `generation_max_tokens`. With the earlier server value of 192, answers of four or five statements ran out of tokens partway through the JSON. Drupal treats a truncated answer as a failure, so the visitor waited 7–9 s and then got "unavailable".

On 2026-12-06 I compared three settings on six questions:

| Setting | Answered | Average time |
|---|---|---|
| 192 tokens | 3/6 | 4.3 s |
| 192 tokens, plus asking for compact JSON | 3/6 | 5.5 s (the model abstained more) |
| **320 tokens** | **5/6** | **3.9 s** |

With 320, long answers finish instead of being thrown away, so the average time drops too. The local default (gemma3:12b, 800 tokens) is unaffected.

### Where the rest of a request's time goes

Measured on 2026-12-06 for one cached example question:

| Where it was measured | Time |
|---|---|
| Search alone (what the developer panel shows) | 0.1–0.4 s |
| Full Ask request, from inside the web container | 0.65–0.7 s (+ Drupal building and rendering the page, ~0.3–0.5 s) |
| Full Ask request, from the server through Caddy | 0.8–0.9 s |
| Full Ask request, from a laptop in the Americas | about 2 s to the first byte on a fresh connection |

That last number is mostly distance. The VPS is in France and the round trip from the Americas is about 177 ms. A new HTTPS connection costs about 0.4 s (TCP plus TLS) before the request is even sent. Browsers reuse the connection, and Caddy advertises HTTP/3, so later searches pay less. The remaining gap between the panel's "Total server time" and the browser is network time plus page rendering. Only a server closer to visitors would reduce it.

### Cached example answers

The three Ask examples under the search box are the demo path. On this CPU they would take 5–11 s each, so their verified model output is cached:

- **Only `ConversationalSearch::MED_CACHED_QUESTIONS`.** These are the examples in `SearchForm`. Questions a visitor types are never cached or stored.
- **The key is a hash of everything that shapes the output:** the system prompt, the full user prompt (question plus source text), the JSON schema, the model, its pinned digest and the token limit. Changing the content, the model or the configuration therefore regenerates the answer. Output is deterministic (temperature 0, fixed seed), so a cached answer equals a fresh one.
- **Citation and safety verification still run on every hit.** Only `answered` output is stored, so a withheld answer is retried on the next request.
- **The cache lives in `cache.default`.** Every `drush cr` empties it, and the deploy smoke checks then pre-compute all three answers.
- **Hits are visible.** The developer details panel shows "Answer cache: hit", and `generation.cache` in the response is `hit`, `miss` or `off`.

Measured locally: the first request took 17.6 s, and the cached one 0.01 s.

### Why two models

Every RAG pipeline in this project uses two models with different jobs:

| Model | Job | Output |
|---|---|---|
| Embedding: `nomic-embed-text:v1.5` (`meddiscover-nomic:v1.5` on the server) | Turns a topic or a query into a vector, so pgvector can find topics with similar meaning. This is the semantic search, used by every search mode and by Ask's retrieval step. | 768 numbers |
| Generation: `meddiscover-qwen:0.5b` on the server, `gemma3:12b` locally | Writes Ask's short, cited answer from the retrieved topics. | Text |

Hosted APIs follow the same split, even when one SDK hides it. For example, OpenAI pairs `text-embedding-3-small` with a chat model, and Gemini pairs `text-embedding-004` with a chat model. Using one model for both jobs is possible: Ollama can return embeddings from a chat model. It is a poor trade here, for three reasons:

- Generative models are not trained so that texts with similar meaning produce nearby vectors, so retrieval quality drops.
- The vector size changes (768 → 896 for qwen 0.5b), which means a pgvector column change and a full re-index.
- The frozen evaluation baseline (P@1 0.88) would no longer describe the system.

Dropping the generation model instead would keep search but remove Ask and its guardrails. Neither option makes anything faster: both models fit in memory together, and the slow part is CPU generation.

### Updating a model

`OLLAMA_KEEP_ALIVE=-1` keeps the loaded copy in memory, but it does not block updates. One detail matters: after `ollama pull` or `ollama create` replaces a model on disk, Ollama keeps serving the old copy already in memory. `/api/ps` keeps reporting the old digest while `/api/tags` reports the new one. This was verified on 2026-12-06 by rebuilding a test model while it was loaded.

`scripts/ollama/models.php` handles this:

```sh
# Pull, unload the stale copy, move the Drupal pin and (embedding model only) re-index:
ddev drush php:script scripts/ollama/models.php update nomic-embed-text:v1.5
# For a model rebuilt with `ollama create` (e.g. configure-launchpad-search.sh for qwen):
ddev drush php:script scripts/ollama/models.php update meddiscover-qwen:0.5b no-pull
# Unload stale copies and verify the pins without changing anything else:
ddev drush php:script scripts/ollama/models.php check
```

What the script does:

- **Unloads stale copies.** Any loaded model whose digest differs from the installed one is unloaded with `keep_alive: 0`, the same thing `ollama stop` does. The next request loads the new copy.
- **Moves the pin.** Drupal refuses to use a model whose digest differs from its pin: `generation_model_digest` for Ask and `model_digest` for embeddings. The script rewrites the pin in `settings.local.php` when it is overridden there, as on the server. Otherwise it writes the pin to active configuration, which you then export and commit.
- **Re-indexes after an embedding-model update.** Vectors from two different model builds are not comparable.
- **Runs on every deployment.** `deploy.sh` calls `check` before the smoke checks. A stale copy is therefore unloaded, and a pin that does not match the installed model fails the deploy and rolls it back. Visitors never see the "pinned model has changed" error.

### Sharing Ollama with more RAG systems

Keeping models loaded forever is right for one or two systems. When more systems (LangChain, LangGraph or others) join this server, follow these rules:

- **One shared Ollama.** Point new containers at `meddiscover-ollama` over the `launchpad_ai` network instead of running an Ollama per project.
- **One shared embedding model.** Use `nomic-embed-text:v1.5` everywhere it fits: it is small and stays loaded for every system. Each system still needs its own vectors, stored and indexed per system.
- **Few, shared generation models.** Each 1–4B model takes 1–3.5 GB. With `OLLAMA_MAX_LOADED_MODELS=2`, a third model evicts one of the others even with `-1`, and that brings back the reload delays.
- **Set keep-alive per request, not globally.** Ollama accepts `keep_alive` on each API call, and LangChain's `ChatOllama` and `OllamaEmbeddings` expose it. Keep models that are always in use at `-1` and occasional ones at `5m`.
- **Budget memory.** The sum of models kept at `-1` must fit comfortably under the container limit. If it does not, raise the limit and `OLLAMA_MAX_LOADED_MODELS`, or move to a larger or GPU server.
- **Expect a queue for generation.** With 4 CPUs and `OLLAMA_NUM_PARALLEL=1`, simultaneous generations wait for each other.

## Rollback by hand

```sh
cd ~/apps/meddiscover
git log --oneline -5                       # find the previous good commit
chmod u+w web/sites/default && git checkout --force --detach <sha> && chmod a-w web/sites/default
ddev composer install --no-interaction
ddev import-db --file=~/backups/meddiscover/db-<timestamp>.sql.gz
ddev drush cr
```

## First-time setup (already done on 2026-12-06)

1. Back up the database and code.
2. Turn the copied directory into a git checkout of `origin/main`. Untracked server files stay untouched: the launchpad compose and Caddy files, and `compose.ollama.yml`.
3. Move the server's AI configuration into the `settings.local.php` overrides above.
4. Add the restricted public key to `~/.ssh/authorized_keys` and set the repository secrets.
