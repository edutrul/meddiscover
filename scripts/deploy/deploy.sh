#!/usr/bin/env bash
# Deploys a commit of origin/main to the demo server. Runs ON the server.
#
# Invoked by the GitHub Actions "Deploy" workflow through a restricted SSH key
# whose forced command is this script, so the requested commit arrives in
# SSH_ORIGINAL_COMMAND ("deploy <40-hex sha>"). It can also be run by hand:
#   scripts/deploy/deploy.sh [<sha>]
#
# Steps: lock, back up the database, check out the commit, re-exec the freshly
# checked-out copy of this script, then composer install, updb, cim, cr, smoke
# checks and model warm-up. Before the smoke checks it unloads Ollama models
# whose loaded copy is older than the installed one and verifies the pins. Any failure after the checkout restores the previous
# commit and the database backup.
set -Eeuo pipefail

APP_DIR="${MED_APP_DIR:-$HOME/apps/meddiscover}"
BACKUP_DIR="${MED_BACKUP_DIR:-$HOME/backups/meddiscover}"
PUBLIC_URL="${MED_PUBLIC_URL:-https://meddiscover.eduardotelaya.com}"
KEEP_BACKUPS=7

log() { printf '[deploy %s] %s\n' "$(date -u +%H:%M:%S)" "$*"; }

# Resolves the commit to deploy from the SSH forced command or the argument.
requested_sha() {
  local request="${SSH_ORIGINAL_COMMAND:-${1:-}}"
  request="${request#deploy}"
  request="${request// /}"
  if [[ -z "$request" ]]; then
    git rev-parse origin/main
  elif [[ "$request" =~ ^[0-9a-f]{40}$ ]]; then
    printf '%s\n' "$request"
  else
    log "Rejected request: expected 'deploy <40-hex sha>'."
    exit 2
  fi
}

# Phase 1: runs from the currently deployed copy of this script.
checkout() {
  cd "$APP_DIR"
  exec 9>"$BACKUP_DIR/.deploy.lock"
  flock -n 9 || { log 'Another deployment is running.'; exit 3; }

  git fetch --quiet origin main
  local sha previous stamp
  sha="$(requested_sha "${1:-}")"
  git merge-base --is-ancestor "$sha" origin/main \
    || { log "Commit $sha is not on origin/main."; exit 2; }
  previous="$(git rev-parse HEAD)"

  stamp="$(date -u +%Y%m%d-%H%M%S)"
  log "Backing up the database to db-$stamp.sql.gz."
  ddev export-db --file="$BACKUP_DIR/db-$stamp.sql.gz" >/dev/null
  # Keep the newest backups only; deploy backups are disposable.
  ls -1t "$BACKUP_DIR"/db-*.sql.gz | tail -n +$((KEEP_BACKUPS + 1)) | xargs -r rm --

  log "Checking out $sha (was $previous)."
  # Drupal makes sites/default read-only; git needs to replace tracked files.
  chmod u+w web/sites/default
  git checkout --quiet --force --detach "$sha"
  chmod a-w web/sites/default

  # Re-exec the new copy so the remaining steps run the deployed logic.
  exec 9>&-
  exec bash scripts/deploy/deploy.sh --after-checkout "$previous" "$BACKUP_DIR/db-$stamp.sql.gz"
}

rollback() {
  local previous="$1" backup="$2"
  log "FAILED. Restoring $previous and the database backup."
  cd "$APP_DIR"
  chmod u+w web/sites/default
  git checkout --quiet --force --detach "$previous"
  chmod a-w web/sites/default
  ddev composer install --no-interaction --prefer-dist --quiet || true
  ddev import-db --file="$backup" >/dev/null
  ddev drush cr >/dev/null
  log 'Rollback finished. The deployment failed; see the output above.'
}

smoke() {
  local status
  status="$(curl -s -o /dev/null -w '%{http_code}' "$PUBLIC_URL/")"
  [[ "$status" == 200 ]] || { log "Home page returned $status."; return 1; }
  # Anonymous visitors must be denied, not shown, the review dashboard.
  status="$(curl -s -o /dev/null -w '%{http_code}' "$PUBLIC_URL/admin/reports/med-eval")"
  [[ "$status" == 403 ]] || { log "Review dashboard returned $status, expected 403."; return 1; }
  # Semantic retrieval end to end; this also loads the embedding model.
  ddev drush php:eval '
    $r = \Drupal::service("med_search.search")->search("migraine");
    if (empty($r["results"])) { throw new \RuntimeException("Semantic search returned no results."); }
    echo "Semantic search: " . count($r["results"]) . " results.\n";'
  # Load the generation model and pre-compute the curated example answers, so
  # the demo questions are instant (cache:rebuild above emptied the cache).
  # A withheld example is not cached and is simply generated on first use.
  ddev drush php:eval '
    $search = \Drupal::service("med_search.strategy.conversational");
    foreach (\Drupal\med_search\ConversationalSearch::MED_CACHED_QUESTIONS as $question) {
      $r = $search->search($question);
      echo "Ask warm-up \"$question\": " . ($r["answer"]["status"] ?? "unknown") . ", cache " . ($r["generation"]["cache"] ?? "-") . ".\n";
    }'
}

# Phase 2: runs from the newly checked-out copy.
after_checkout() {
  local previous="$1" backup="$2"
  cd "$APP_DIR"
  trap 'rollback "$previous" "$backup"' ERR
  log 'composer install'
  ddev composer install --no-interaction --prefer-dist --quiet
  log 'drush updatedb'
  ddev drush updatedb -y
  log 'drush config:import'
  ddev drush config:import -y
  ddev drush cache:rebuild
  log 'Ollama models: unload stale copies, verify Drupal pins'
  ddev drush php:script scripts/ollama/models.php check
  log 'Smoke checks'
  smoke
  trap - ERR
  log "Deployed $(git rev-parse --short HEAD)."
}

main() {
  mkdir -p "$BACKUP_DIR"
  if [[ "${1:-}" == --after-checkout ]]; then
    after_checkout "$2" "$3"
  else
    checkout "${1:-}"
  fi
}

# Bash reads scripts incrementally; wrapping the body in main() makes the whole
# file parse before the checkout above can replace it.
main "$@"
exit
