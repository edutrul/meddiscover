<?php

namespace Drupal\med_eval\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * RAG evaluation settings, validated by schema constraints.
 */
final class EvalSettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'med_eval_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['med_eval.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Store redacted search runs'),
      '#description' => $this->t('Off by default. When on, each search stores the query after removing emails, URLs, phone numbers, dates, long numbers and self-introduced names, plus the retrieved topics, scores, answer, settings, latency and tokens. Redaction cannot catch every identifier: enable only for evaluation.'),
      '#config_target' => 'med_eval.settings:enabled',
    ];
    $form['retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep runs for (days)'),
      '#min' => 1,
      '#max' => 365,
      '#config_target' => 'med_eval.settings:retention_days',
    ];
    $form['cost_per_1k_input'] = [
      '#type' => 'number',
      '#title' => $this->t('Cost per 1,000 input tokens (USD)'),
      '#description' => $this->t('0 for a local model.'),
      '#step' => 0.000001,
      '#min' => 0,
      '#config_target' => 'med_eval.settings:cost_per_1k_input',
    ];
    $form['cost_per_1k_output'] = [
      '#type' => 'number',
      '#title' => $this->t('Cost per 1,000 output tokens (USD)'),
      '#step' => 0.000001,
      '#min' => 0,
      '#config_target' => 'med_eval.settings:cost_per_1k_output',
    ];
    return parent::buildForm($form, $form_state);
  }

}
