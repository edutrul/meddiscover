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
      - one Ask request runs, which loads the generation model so the first visitor does not wait for it.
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
$config['med_search.settings']['generation_max_tokens'] = 192;
$config['med_search.settings']['rag_sources'] = 1;
$config['med_search.settings']['rag_source_chars'] = 1200;
$config['med_search.settings']['rerank_enabled'] = FALSE;
```

`med_eval.settings:enabled` stays `false` on the server (the exported default), so public visitors' searches are not stored. The LLM reranker stays off because qwen 0.5b is too weak to grade relevance; see [reranking](evaluation/reranking.md).

## Ollama on the server

Ollama runs in its own container (`meddiscover-ollama`), outside DDEV. Its configuration file, `compose.ollama.yml` on the server, sets the following limits:

| Setting | Value | Why |
|---|---|---|
| CPU | 4 cores | The VPS has no GPU. |
| Memory | 4.5 GB | |
| `OLLAMA_MAX_LOADED_MODELS` | `2` | The embedding model (`nomic-embed-text:v1.5`, ~390 MB) and the generation model (`meddiscover-qwen:0.5b`, ~490 MB) stay in memory together. |
| `OLLAMA_NUM_PARALLEL` | `1` | |
| `OLLAMA_KEEP_ALIVE` | `24h` | With Ollama's default of 5 minutes, both models unloaded after a quiet spell. The next visitor then paid ~9 s to reload the embedding model and ~6 s to reload qwen. |

Measured on the server, warm, using the service calls rather than HTTP:

- semantic retrieval: 0.1–0.5 s;
- urgent and abstained answers: under 1 s;
- a generated answer: 10–15 s, almost all of it CPU generation at about 30 tokens/s.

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
