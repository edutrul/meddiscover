<?php

/**
 * @file
 * Keeps loaded Ollama models, installed models and Drupal's pins in sync.
 *
 * Usage:
 *   ddev drush php:script scripts/ollama/models.php check
 *   ddev drush php:script scripts/ollama/models.php update <model> [no-pull]
 *
 * Why: with OLLAMA_KEEP_ALIVE=-1, Ollama keeps serving the copy of a model
 * that is already in memory after `ollama pull` or `ollama create` replaces
 * it on disk; `/api/ps` keeps reporting the old digest while `/api/tags`
 * reports the new one.
 *
 * "check" unloads every loaded model whose digest differs from the installed
 * one, then verifies that Drupal's pinned digests (embedding: model_digest,
 * generation: generation_model_digest) match the installed models. It fails
 * (non-zero exit) when a pin does not match, so deployments fail before
 * visitors see the "pinned model has changed" error.
 *
 * "update" pulls the model (skipped with no-pull, e.g. for a model rebuilt
 * with `ollama create`), unloads the stale copy, moves the Drupal pin to the
 * new digest and, for the embedding model, re-indexes the topics, because
 * vectors from two model builds are not comparable. The pin is rewritten in
 * settings.local.php when it is overridden there (the demo server), otherwise
 * in active configuration; export and commit that change.
 */

use GuzzleHttp\ClientInterface;

$args = array_values($extra ?? []);
$command = $args[0] ?? '';
if (!in_array($command, ['check', 'update'], TRUE) || ($command === 'update' && empty($args[1]))) {
  throw new \InvalidArgumentException('Usage: models.php check | update <model> [no-pull]');
}

$ollama = \Drupal::config('ai_provider_ollama.settings');
$base = rtrim((string) $ollama->get('host_name'), '/') . ':' . (int) $ollama->get('port');
$http = \Drupal::httpClient();
$roles = med_models_roles();

if ($command === 'update') {
  $model = $args[1];
  $before = med_models_installed($http, $base)[$model] ?? NULL;
  if (($args[2] ?? '') !== 'no-pull') {
    echo "Pulling $model...\n";
    $http->request('POST', "$base/api/pull", ['json' => ['model' => $model, 'stream' => FALSE], 'timeout' => 3600]);
  }
  $after = med_models_installed($http, $base)[$model] ?? NULL;
  if ($after === NULL) {
    throw new \RuntimeException("$model is not installed.");
  }
  echo $before === $after ? "$model is unchanged ($after).\n" : "$model changed: " . ($before ?? 'none') . " -> $after.\n";
  med_models_unload_stale($http, $base);
  $key = array_search($model, $roles, TRUE);
  if ($key !== FALSE && (string) \Drupal::config('med_search.settings')->get($key) !== $after) {
    med_models_set_pin($key, $after);
    if ($key === 'model_digest') {
      echo "Re-indexing topics with the new embedding model...\n";
      echo json_encode(\Drupal::service('med_search.search')->indexTopics()) . "\n";
    }
  }
}

med_models_unload_stale($http, $base);
// Drush treats exit() as abnormal termination; a failed check throws instead.
if (!med_models_check_pins($http, $base, $roles)) {
  throw new \RuntimeException('A pinned model digest does not match the installed model.');
}

/**
 * Maps each Drupal pin key to the model it pins.
 */
function med_models_roles(): array {
  $providers = \Drupal::config('ai.settings')->get('default_providers');
  return [
    'model_digest' => $providers['embeddings']['model_id'] ?? '',
    'generation_model_digest' => $providers['chat_with_structured_response']['model_id'] ?? '',
  ];
}

/**
 * Returns installed models as name => digest.
 */
function med_models_installed(ClientInterface $http, string $base): array {
  $tags = json_decode((string) $http->request('GET', "$base/api/tags")->getBody(), TRUE);
  return array_column($tags['models'] ?? [], 'digest', 'name');
}

/**
 * Unloads loaded models whose digest differs from the installed copy.
 */
function med_models_unload_stale(ClientInterface $http, string $base): void {
  $installed = med_models_installed($http, $base);
  $running = json_decode((string) $http->request('GET', "$base/api/ps")->getBody(), TRUE);
  foreach ($running['models'] ?? [] as $loaded) {
    $name = $loaded['name'];
    if (($installed[$name] ?? NULL) === $loaded['digest']) {
      continue;
    }
    // keep_alive 0 is how `ollama stop` unloads a model, embedding or not.
    $http->request('POST', "$base/api/generate", ['json' => ['model' => $name, 'keep_alive' => 0]]);
    echo "Unloaded stale $name (loaded " . substr($loaded['digest'], 0, 12) . ', installed ' . substr($installed[$name] ?? 'none', 0, 12) . ").\n";
  }
}

/**
 * Reports whether every Drupal pin matches the installed model.
 */
function med_models_check_pins(ClientInterface $http, string $base, array $roles): bool {
  $installed = med_models_installed($http, $base);
  $config = \Drupal::config('med_search.settings');
  $ok = TRUE;
  foreach ($roles as $key => $model) {
    $pinned = (string) $config->get($key);
    $actual = $installed[$model] ?? 'not installed';
    if ($pinned === $actual) {
      echo "OK $model ($key " . substr($pinned, 0, 12) . ").\n";
      continue;
    }
    $ok = FALSE;
    echo "MISMATCH $model: $key pins " . substr($pinned, 0, 12) . ', installed ' . substr($actual, 0, 12) . ". Run: models.php update $model no-pull\n";
  }
  return $ok;
}

/**
 * Moves a pin to a new digest where it is defined.
 */
function med_models_set_pin(string $key, string $digest): void {
  $file = DRUPAL_ROOT . '/' . \Drupal::getContainer()->getParameter('site.path') . '/settings.local.php';
  $pattern = '/(\$config\[\'med_search\.settings\'\]\[\'' . $key . '\'\]\s*=\s*\')[0-9a-f]{64}(\';)/';
  $source = is_file($file) ? file_get_contents($file) : '';
  if (preg_match($pattern, $source)) {
    file_put_contents($file, preg_replace($pattern, '${1}' . $digest . '${2}', $source));
    echo "Pinned $key in settings.local.php.\n";
  }
  else {
    \Drupal::configFactory()->getEditable('med_search.settings')->set($key, $digest)->save();
    echo "Pinned $key in active configuration. Export (drush cex) and commit it.\n";
  }
  // Make this process see the new pin, including settings.php overrides.
  $GLOBALS['config']['med_search.settings'][$key] = $digest;
  \Drupal::configFactory()->reset('med_search.settings');
}
