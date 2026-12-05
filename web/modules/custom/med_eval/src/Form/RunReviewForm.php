<?php

namespace Drupal\med_eval\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\med_eval\ReviewRouter;
use Drupal\med_eval\ReviewStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Review one run: topic relevance, human ranking and the answer.
 */
final class RunReviewForm extends FormBase {

  public function __construct(
    private readonly ReviewStorage $storage,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('med_eval.review_storage'), $container->get('date.formatter'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'med_eval_run_review';
  }

  /**
   * Page title: the redacted query.
   */
  public function title(string $run_id): string {
    $run = $this->storage->loadRun($run_id);
    return $run ? (string) $this->t('Review: @query', ['@query' => $run['query']]) : (string) $this->t('Review');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $run_id = NULL): array {
    $run = $run_id ? $this->storage->loadRun($run_id) : NULL;
    if (!$run) {
      throw new NotFoundHttpException();
    }
    $results = $this->storage->loadResults((int) $run['rid']);
    $form_state->set('med_eval_rid', (int) $run['rid']);
    $form['#attached']['library'][] = 'med_eval/admin';
    $form['#cache']['max-age'] = 0;

    $timings = json_decode($run['timings'], TRUE) ?: [];
    $config = json_decode($run['config'], TRUE) ?: [];
    $form['summary'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['med-eval-summary']],
      '#rows' => [
        [
          $this->t('Query (redacted)'),
          $run['query'] . ($run['redactions'] ? ' ' . $this->t('(@n redactions)', ['@n' => $run['redactions']]) : ''),
        ],
        [$this->t('Route → strategy'), $run['route'] . ' → ' . $run['strategy']],
        [
          $this->t('Outcome'),
          trim(($run['answer_status'] ?? '—') . ' ' . ($run['answer_reason'] ?? '')) . ($run['error'] ? ' · ' . $run['error'] : ''),
        ],
        [
          $this->t('Model'),
          ($run['model'] ?? '—') . ($run['tokens_in'] !== NULL ? ' · ' . $this->t('@in in / @out out tokens', [
            '@in' => $run['tokens_in'],
            '@out' => $run['tokens_out'],
          ]) : '') . ($run['cost'] !== NULL ? ' · $' . $run['cost'] : ''),
        ],
        [
          $this->t('Latency (ms)'),
          implode(' · ', array_map(fn($k, $v) => "$k " . number_format((float) $v), array_keys($timings), $timings)) ?: '—',
        ],
        [
          $this->t('Settings'),
          implode(' · ', array_map(fn($k) => "$k=" . json_encode($config[$k] ?? NULL), [
            'rag_strategy',
            'threshold',
            'result_limit',
            'rag_sources',
            'system_prompt_sha1',
          ])),
        ],
        [
          $this->t('Review flags'),
          implode('; ', array_map(
            fn($flag) => ReviewRouter::FLAGS[$flag] ?? $flag,
            array_filter(explode(',', (string) $run['review_flags'])),
          )) ?: '—',
        ],
        [
          $this->t('Stored'),
          $this->t('@date · run @id', [
            '@date' => $this->dateFormatter->format((int) $run['created'], 'short'),
            '@id' => $run['run_id'],
          ]),
        ],
      ],
    ];

    $form['topics_help'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('Retrieved topics: grade and drag into your ideal order'),
    ];
    $form['topics'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Topic'),
        $this->t('Score'),
        $this->t('Retriever #'),
        $this->t('Reranked #'),
        $this->t('Shown #'),
        $this->t('Source / cited'),
        $this->t('Relevance'),
        $this->t('Weight'),
      ],
      '#empty' => $this->t('This run retrieved no topics.'),
      '#tabledrag' => [['action' => 'order', 'relationship' => 'sibling', 'group' => 'med-eval-weight']],
    ];
    // Start from the reviewer's saved order when there is one.
    uasort($results, fn($a, $b) => [
      $a['human_position'] ?? PHP_INT_MAX,
      $a['position'],
    ] <=> [$b['human_position'] ?? PHP_INT_MAX, $b['position']]);
    $weight = 0;
    foreach ($results as $topic_id => $result) {
      $title = $result['title'] !== '' ? $result['title'] : $topic_id;
      $form['topics'][$topic_id] = [
        '#attributes' => ['class' => ['draggable']],
        '#weight' => $weight,
        'topic' => $result['nid'] ? [
          '#type' => 'link',
          '#title' => $title,
          '#url' => Url::fromRoute('entity.node.canonical', ['node' => $result['nid']]),
          '#attributes' => ['target' => '_blank'],
        ] : ['#plain_text' => $title],
        'score' => ['#plain_text' => $result['score'] === NULL ? '—' : number_format((float) $result['score'], 4)],
        'original' => ['#plain_text' => $result['original_position']],
        'reranked' => ['#plain_text' => $result['rerank_position'] === NULL ? '—' : $result['rerank_position'] . ' (' . number_format((float) $result['rerank_score'], 0) . ')'],
        'shown' => ['#plain_text' => $result['position']],
        'flags' => ['#plain_text' => ($result['used_as_source'] ? $this->t('source') : '—') . ($result['cited'] ? ' · ' . $this->t('cited') : '')],
        'grade' => [
          '#type' => 'select',
          '#title' => $this->t('Relevance of @topic', ['@topic' => $title]),
          '#title_display' => 'invisible',
          '#options' => [
            0 => $this->t('0 · Irrelevant'),
            1 => $this->t('1 · Slightly relevant'),
            2 => $this->t('2 · Relevant'),
            3 => $this->t('3 · Highly relevant'),
          ],
          '#empty_option' => $this->t('- Not graded -'),
          '#default_value' => $result['human_grade'],
        ],
        'weight' => [
          '#type' => 'weight',
          '#title' => $this->t('Weight for @topic', ['@topic' => $title]),
          '#title_display' => 'invisible',
          '#default_value' => $weight,
          '#delta' => max(10, count($results)),
          '#attributes' => ['class' => ['med-eval-weight']],
        ],
      ];
      $weight++;
    }

    $form['answer'] = [
      '#type' => 'details',
      '#title' => $this->t('Answer'),
      '#open' => TRUE,
    ];
    $answer = json_decode((string) $run['answer'], TRUE) ?: [];
    $items = [];
    foreach ($answer['statements'] ?? [] as $statement) {
      $items[] = $statement['text'] . ' [' . implode(', ', $statement['citations']) . ']';
    }
    $form['answer']['statements'] = $items
      ? ['#theme' => 'item_list', '#items' => $items]
      : ['#markup' => '<p>' . $this->t('No generated statements (@status).', ['@status' => $run['answer_status'] ?? $this->t('no answer for this strategy')]) . '</p>'];
    $form['answer']['review_status'] = [
      '#type' => 'radios',
      '#title' => $this->t('Verdict'),
      '#options' => [
        'pending' => $this->t('Pending'),
        'approved' => $this->t('Approve: the answer and topics are correct'),
        'rejected' => $this->t('Reject: wrong, unsupported or unsafe'),
        'corrected' => $this->t('Correct: write the right answer'),
      ],
      '#default_value' => $run['review_status'],
    ];
    $form['answer']['corrected_answer'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Corrected answer'),
      '#default_value' => $run['corrected_answer'],
      '#rows' => 4,
      '#states' => [
        'visible' => [':input[name="review_status"]' => ['value' => 'corrected']],
        'required' => [':input[name="review_status"]' => ['value' => 'corrected']],
      ],
    ];
    $form['review_comment'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Reviewer comment'),
      '#default_value' => $run['review_comment'],
      '#rows' => 3,
      '#description' => $this->t('Do not enter patient data.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save review'),
      '#button_type' => 'primary',
    ];
    $form['actions']['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to runs'),
      '#url' => Url::fromRoute('med_eval.runs', [], ['query' => ['status' => 'pending']]),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('review_status') === 'corrected' && trim((string) $form_state->getValue('corrected_answer')) === '') {
      $form_state->setErrorByName('corrected_answer', $this->t('Write the corrected answer, or choose another verdict.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $topics = [];
    foreach ((array) $form_state->getValue('topics') as $topic_id => $values) {
      $topics[$topic_id] = ['grade' => $values['grade'] ?? NULL, 'position' => (int) $values['weight']];
    }
    $this->storage->saveReview(
      (int) $form_state->get('med_eval_rid'),
      (string) $form_state->getValue('review_status'),
      $topics,
      (string) $form_state->getValue('review_comment'),
      (string) $form_state->getValue('corrected_answer'),
      (int) $this->currentUser()->id(),
    );
    $this->messenger()->addStatus($this->t('Review saved.'));
  }

}
