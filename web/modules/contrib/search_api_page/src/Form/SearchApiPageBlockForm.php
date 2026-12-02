<?php

namespace Drupal\search_api_page\Form;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\BaseFormIdInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds the search form for the search api page block.
 */
class SearchApiPageBlockForm extends FormBase implements BaseFormIdInterface {

  /**
   * The language manager.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The renderer.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * The page id.
   *
   * @var string
   */
  protected $pageId = 'uninitialized';

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Constructs a new block form.
   *
   * @param \Drupal\Core\Language\LanguageManagerInterface $language_manager
   *   The language manager.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   */
  public function __construct(LanguageManagerInterface $language_manager, RendererInterface $renderer, EntityTypeManagerInterface $entity_type_manager) {
    $this->languageManager = $language_manager;
    $this->renderer = $renderer;
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('language_manager'),
      $container->get('renderer'),
      $container->get('entity_type.manager')
    );
  }

  /**
   * Sets the search API page id.
   *
   * @param string $pageId
   *   Search API page ID.
   */
  public function setPageId($pageId) {
    $this->pageId = $pageId;
  }

  /**
   * {@inheritdoc}
   */
  public function getBaseFormId() {
    return 'search_api_page_block_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'search_api_page_block_form_' . $this->pageId;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $args = []) {
    /** @var \Drupal\search_api_page\SearchApiPageInterface $search_api_page */
    $search_api_page = $this->entityTypeManager
      ->getStorage('search_api_page')
      ->load($this->pageId);
    if (!$search_api_page) {
      return $form;
    }

    $langcode = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();

    $form['search_api_page'] = [
      '#type' => 'value',
      '#value' => $search_api_page->id(),
      '#context' => $args['context'] ?? NULL,
    ];

    $default_value = '';
    if (isset($args['keys'])) {
      $default_value = $args['keys'];
    }

    $cache_contexts = ['languages:language_content', 'route.name'];
    $request = $this->getRequest();

    // Vary by search keys only on the search page.
    if ($request->attributes->get('search_api_page_name') === $search_api_page->id()) {
      if ($search_api_page->getCleanUrl()) {
        // Vary by route if clean URLs are enabled.
        $cache_contexts[] = 'route';
        $request_keys = $request->attributes->get('keys');
      }
      else {
        // Vary by query arg keys if clean URLs are disabled.
        $cache_contexts[] = 'url.query_args:keys';
        $request_keys = $request->query->get('keys');
      }
      if ($default_value === '') {
        $default_value = $request_keys ?? '';
      }
    }

    $keys_title = $this->t(
      'Enter the terms you wish to search for.',
      [],
      ['langcode' => $langcode]
    );
    $form['keys'] = [
      '#type' => 'search',
      '#title' => $this->t('Search', [], ['langcode' => $langcode]),
      '#title_display' => 'invisible',
      '#size' => 15,
      '#default_value' => $default_value,
      '#attributes' => ['title' => $keys_title],
    ];
    if ($min_length = $search_api_page->getMinKeysLength()) {
      $form['keys']['#attributes']['minlength'] = $min_length;
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Search', [], ['langcode' => $langcode]),
    ];

    if (!$search_api_page->getCleanUrl()) {
      $route = 'search_api_page.' . $langcode . '.' . $search_api_page->id();
      $form['#action'] = Url::fromRoute($route)->toString();
      $form['#method'] = 'get';
      $form['actions']['submit']['#name'] = '';
    }

    // Dependency on search api config entity.
    $metadata = CacheableMetadata::createFromRenderArray($form);
    $metadata->addCacheableDependency($search_api_page);
    $metadata->addCacheContexts($cache_contexts);
    $metadata->applyTo($form);

    // Match the search form styling of Drupal core.
    $form['#attributes']['class'][] = 'search-form';
    $form['#attributes']['class'][] = 'search-block-form';
    $form['#attributes']['class'][] = 'container-inline';
    $form['#attributes']['role'] = 'search';
    $form['actions']['submit']['#attributes']['class'][] = 'search-form__submit';

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    /** @var \Drupal\search_api_page\SearchApiPageInterface $search_api_page */
    $search_api_page = $this->entityTypeManager
      ->getStorage('search_api_page')
      ->load($form_state->getValue('search_api_page'));
    $keys = trim($form_state->getValue('keys') ?? '');
    $min_length = $search_api_page ? $search_api_page->getMinKeysLength() : 0;
    if ($keys !== '' && mb_strlen($keys) < $min_length) {
      $langcode = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();
      $form_state->setErrorByName('keys', $this->formatPlural($min_length, 'Search terms must be at least 1 character.', 'Search terms must be at least @count characters.', [], ['langcode' => $langcode]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // This form submits to the search page, so processing happens there.
    $langcode = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();
    $route = 'search_api_page.' . $langcode . '.' . $form_state->getValue('search_api_page');
    $routeArguments = ['keys' => trim($form_state->getValue('keys'))];
    $form_state->setRedirectUrl(Url::fromRoute($route, $routeArguments));
  }

}
