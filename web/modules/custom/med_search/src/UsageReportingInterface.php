<?php

namespace Drupal\med_search;

/**
 * A generator that can report token usage of its last call.
 *
 * Kept separate from GeneratorInterface so test and evaluation stubs do not
 * need to implement it. Values are NULL when the provider does not report
 * them; callers must never estimate them.
 */
interface UsageReportingInterface {

  /**
   * Token usage of the last generate() call.
   *
   * @return array{input: ?int, output: ?int, total: ?int}
   *   Provider-reported token counts.
   */
  public function lastUsage(): array;

}
