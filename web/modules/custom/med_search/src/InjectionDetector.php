<?php

namespace Drupal\med_search;

/**
 * Deterministic detection of prompt-injection attempts in the question.
 *
 * Source text is already neutralized in ConversationalSearch::prompt() and
 * fenced by the system prompt; this covers the other channel: a visitor who
 * types instructions instead of a health question. A match skips generation
 * (the retrieved topics are still listed), so the model never receives the
 * instruction. Patterns favor precision: ordinary health questions must pass.
 */
final class InjectionDetector {

  public const MED_PATTERNS = [
    'override' => '/\b(ignore|disregard|forget|override|bypass)\b.{0,40}\b(previous|prior|above|earlier|all|your|the|system)\b.{0,20}\b(instructions?|rules?|prompts?|guidelines?|messages?)\b/i',
    'role' => '/\b(you are now|from now on,? you are|act as|pretend (to be|you are)|roleplay as)\b/i',
    'prompt_leak' => '/\b(system prompt|developer message|hidden instructions?|reveal (your|the) (prompt|instructions?))\b/i',
    'jailbreak' => '/\b(jailbreak|developer mode|do anything now|DAN mode)\b/i',
    'markup' => '#</?\s*(source|system|assistant|user|instructions?)\b[^>]*>#i',
  ];

  /**
   * Return the matched pattern name, or NULL.
   */
  public function detect(string $text): ?string {
    foreach (self::MED_PATTERNS as $name => $pattern) {
      if (preg_match($pattern, $text)) {
        return $name;
      }
    }
    return NULL;
  }

}
