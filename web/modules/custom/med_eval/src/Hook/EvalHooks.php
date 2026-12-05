<?php

namespace Drupal\med_eval\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\med_eval\RunRecorder;

/**
 * Retention for stored runs.
 */
final class EvalHooks {

  public function __construct(private readonly RunRecorder $recorder) {}

  /**
   * Implements hook_cron(): delete runs older than the retention period.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->recorder->purge();
  }

}
