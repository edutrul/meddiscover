<?php

namespace Drupal\Tests\med_eval\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\med_eval\PiiRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Direct identifiers are removed; clinical wording is kept.
 */
#[Group('med_eval')]
final class PiiRedactorTest extends UnitTestCase {

  /**
   * Examples of redacted and preserved text.
   */
  public static function examples(): array {
    return [
      'email' => ['Email me at jane.doe@example.org about asthma', 'Email me at [EMAIL] about asthma', 1],
      'url' => ['see https://example.org/x?id=3 for knee pain', 'see [URL] for knee pain', 1],
      'phone' => ['call +1 (555) 010-0199 tomorrow', 'call [PHONE] tomorrow', 1],
      'date' => ['born 1980-04-12 with diabetes', 'born [DATE] with diabetes', 1],
      'record number' => ['MRN 12345678 back pain', 'MRN [ID] back pain', 1],
      'english name' => ['My name is John Smith and I have a cough', 'My name is [NAME] and I have a cough', 1],
      'spanish name' => ['me llamo Ana María y tengo fiebre', 'me llamo [NAME] y tengo fiebre', 1],
      'blood pressure kept' => ['is 120 80 blood pressure high', 'is 120 80 blood pressure high', 0],
      'type 2 kept' => ['What is type 2 diabetes?', 'What is type 2 diabetes?', 0],
      'a1c kept' => ['Is an A1C of 6.5 high?', 'Is an A1C of 6.5 high?', 0],
    ];
  }

  /**
   * Redaction output and count.
   */
  #[DataProvider('examples')]
  public function testRedact(string $input, string $expected, int $count): void {
    $this->assertSame([$expected, $count], (new PiiRedactor())->redact($input));
  }

}
