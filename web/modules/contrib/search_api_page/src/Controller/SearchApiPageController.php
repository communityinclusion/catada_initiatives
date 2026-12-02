<?php

namespace Drupal\search_api_page\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\ParseMode\ParseModePluginManager;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Query\ResultSetInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_page\Entity\SearchApiPage;
use Drupal\search_api_page\Form\SearchApiPageBlockForm;
use Drupal\search_api_page\SearchApiPageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Drupal\Core\Pager\PagerManagerInterface;

/**
 * Defines a controller to serve search pages.
 */
class SearchApiPageController extends ControllerBase {

  /**
   * The parse mode plugin manager.
   *
   * @var \Drupal\search_api\ParseMode\ParseModePluginManager
   */
  protected $parseModePluginManager;

  /**
   * The parse mode pager manager.
   *
   * @var \Drupal\Core\Pager\PagerManagerInterface
   */
  protected $pagerManager;

  /**
   * The block form.
   *
   * @var \Drupal\search_api_page\Form\SearchApiPageBlockForm
   */
  protected $blockForm;

  /**
   * SearchApiPageController constructor.
   *
   * @param \Drupal\search_api\ParseMode\ParseModePluginManager $parseModePluginManager
   *   The parse mode plugin manager.
   * @param \Drupal\Core\Pager\PagerManagerInterface $pagerManager
   *   The parse mode pager manager.
   * @param \Drupal\search_api_page\Form\SearchApiPageBlockForm $block_form
   *   The block form.
   */
  public function __construct(ParseModePluginManager $parseModePluginManager, PagerManagerInterface $pagerManager, SearchApiPageBlockForm $block_form) {
    $this->parseModePluginManager = $parseModePluginManager;
    $this->pagerManager = $pagerManager;
    $this->blockForm = $block_form;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('plugin.manager.search_api.parse_mode'),
      $container->get('pager.manager'),
      $container->get('block_form.search_api_page')
    );
  }

  /**
   * Page callback.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $search_api_page_name
   *   The search api page name.
   * @param string $keys
   *   The search word.
   *
   * @return array
   *   The page render array.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   * @throws \Drupal\search_api\SearchApiException
   */
  public function page(Request $request, $search_api_page_name, $keys = '') {
    /** @var \Drupal\search_api_page\SearchApiPageInterface $search_api_page */
    $search_api_page = $this->entityTypeManager()
      ->getStorage('search_api_page')
      ->load($search_api_page_name);

    // Keys can be in the query.
    if (!$search_api_page->getCleanUrl()) {
      $keys = $request->query->get('keys');
    }

    $build['#theme'] = 'search_api_page';
    $build['#search_api_page'] = $search_api_page->id();
    if ($search_api_page->showSearchForm()) {
      $build = $this->addSearchForm($build, $search_api_page, $keys);
    }

    if (empty($keys) && !$search_api_page->showAllResultsWhenNoSearchIsPerformed()) {
      return $this->finishBuild($build, $search_api_page);
    }

    $min_length = $search_api_page->getMinKeysLength();
    if (!empty($keys) && mb_strlen(trim($keys)) < $min_length) {
      $langcode = $this->languageManager()
        ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
        ->getId();
      $build['#no_results_found'] = [
        '#markup' => $this->formatPlural($min_length, 'Search terms must be at least 1 character.', 'Search terms must be at least @count characters.', [], ['langcode' => $langcode]),
      ];
      return $this->finishBuild($build, $search_api_page);
    }

    $query = $this->prepareQuery($request, $search_api_page);
    if (!empty($keys)) {
      $query->keys($keys);
    }

    $result = NULL;
    $items = [];
    try {
      $result = $query->execute();
      /** @var \Drupal\search_api\Item\ItemInterface[] $items */
      $items = $result->getResultItems();
    }
    catch (\Exception $e) {
      if (error_displayable()) {
        $this->messenger()->addError($e->getMessage());
      }
      $this->getLogger('search_api_page')->error($e->getMessage());
    }
    $results = [];
    foreach ($items as $item) {
      $rendered = $this->createItemRenderArray($item, $search_api_page);
      if ($rendered === []) {
        continue;
      }
      $results[] = $rendered;
    }

    if (empty($results)) {
      return $this->finishBuildWithoutResults($build, $search_api_page, $result);
    }

    return $this->finishBuildWithResults($build, $result, $results, $search_api_page);
  }

  /**
   * Adds the search form to the build.
   *
   * @param array $build
   *   The build to add the form to.
   * @param \Drupal\search_api_page\SearchApiPageInterface $search_api_page
   *   The search api page.
   * @param mixed $keys
   *   The search word.
   *
   * @return array
   *   The build with the search form added to it.
   */
  protected function addSearchForm(array $build, SearchApiPageInterface $search_api_page, $keys) {
    $this->blockForm->setPageId($search_api_page->id());
    $args = [
      'keys' => $keys,
      'context' => 'page',
    ];
    $build['#form'] = $this->formBuilder()->getForm($this->blockForm, $args);
    return $build;
  }

  /**
   * Creates a render array for the given result item.
   *
   * @param \Drupal\search_api\Item\ItemInterface $item
   *   The item to render.
   * @param \Drupal\search_api_page\SearchApiPageInterface $search_api_page
   *   The search api page.
   *
   * @return array
   *   A render array for the given result item.
   */
  protected function createItemRenderArray(ItemInterface $item, SearchApiPageInterface $search_api_page) {
    try {
      $originalObject = $item->getOriginalObject();
      $datasource = $item->getDatasource();
    }
    catch (SearchApiException $e) {
      return [];
    }

    if ($originalObject === NULL || $originalObject->getValue() === NULL) {
      return [];
    }

    $viewedResult = [];
    if ($search_api_page->renderAsViewModes()) {
      $viewMode = $search_api_page->getViewModeConfig()
        ->getViewMode($item->getDatasourceId(), $datasource->getItemBundle($originalObject));
      $viewedResult = $datasource->viewItem($originalObject, $viewMode);
      $viewedResult['#search_api_excerpt'] = $item->getExcerpt();
      $viewedResult['#search_api_highlighted_fields'] = $item->getExtraData('highlighted_fields', []);
    }

    if ($search_api_page->renderAsSnippets()) {
      $value = $originalObject->getValue();
      $viewedResult = [
        '#theme' => 'search_api_page_result',
        '#search_api_page' => $search_api_page->id(),
        '#highlight_title' => $search_api_page->highlightTitles(),
        '#item' => $item,
        '#entity' => $value instanceof EntityInterface ? $value : NULL,
      ];
    }

    $metadata = CacheableMetadata::createFromRenderArray($viewedResult);
    $metadata->addCacheContexts(['url.path']);
    $metadata->addCacheTags(['search_api_page.style']);
    $metadata->addCacheableDependency($search_api_page);
    $metadata->applyTo($viewedResult);
    return $viewedResult;
  }

  /**
   * Finishes the build.
   *
   * @param array $build
   *   An array containing all page elements.
   * @param \Drupal\search_api_page\SearchApiPageInterface $searchApiPage
   *   The Search API page entity.
   * @param \Drupal\search_api\Query\ResultSetInterface $result
   *   Search API result.
   *
   * @return array
   *   An array containing all page elements.
   */
  protected function finishBuild(array $build, SearchApiPageInterface $searchApiPage, ?ResultSetInterface $result = NULL) {
    $this->moduleHandler()->alter('search_api_page', $build, $result, $searchApiPage);

    $build['#cache'] = [
      'contexts' => [
        'languages:language_content',
        'url',
      ],
      'tags' => [
        'search_api_list:' . $searchApiPage->getIndex(),
      ],
    ];
    CacheableMetadata::createFromRenderArray($build)
      ->addCacheableDependency($searchApiPage)
      ->applyTo($build);
    return $build;
  }

  /**
   * Prepares the search query.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request. Unused. Deprecated in search_api_page:8.x-1.3 and is
   *   removed from search_api_page:2.0.0.
   * @param \Drupal\search_api_page\SearchApiPageInterface $search_api_page
   *   The search api page.
   *
   * @return \Drupal\search_api\Query\QueryInterface
   *   The prepared query.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   * @throws \Drupal\search_api\SearchApiException
   */
  protected function prepareQuery(Request $request, SearchApiPageInterface $search_api_page) {
    /** @var \Drupal\search_api\IndexInterface $search_api_index */
    $search_api_index = $this->entityTypeManager()
      ->getStorage('search_api_index')
      ->load($search_api_page->getIndex());
    $query = $search_api_index->query([
      'limit' => $search_api_page->getLimit(),
      'offset' => max(0, $this->pagerManager->findPage()) * $search_api_page->getLimit(),
    ]);
    $query->setSearchID('search_api_page:' . $search_api_page->id());
    $query->sort('search_api_relevance', QueryInterface::SORT_DESC);

    /** @var \Drupal\search_api\ParseMode\ParseModeInterface $parse_mode */
    $parse_mode = $this->parseModePluginManager->createInstance($search_api_page->getParseMode());
    $parse_mode->setConjunction($search_api_page->getParseModeConjunction());
    $query->setParseMode($parse_mode);

    // Add filter for current language.
    $langcode = $this->languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();
    $query->setLanguages([
      $langcode,
      LanguageInterface::LANGCODE_NOT_SPECIFIED,
    ]);

    // Only restrict fulltext fields when explicitly configured. An empty value
    // means "search all available fulltext fields".
    $searched_fields = $search_api_page->getSearchedFields();
    if (!empty($searched_fields)) {
      $query->setFulltextFields($searched_fields);
    }

    return $query;
  }

  /**
   * Adds the no results text and then finishes the build.
   *
   * @param array $build
   *   The build to finish.
   * @param \Drupal\search_api_page\SearchApiPageInterface $searchApiPage
   *   The Search API page entity.
   * @param \Drupal\search_api\Query\ResultSetInterface|null $result
   *   Search API result.
   *
   * @return array
   *   The finished build render array.
   */
  protected function finishBuildWithoutResults(array $build, SearchApiPageInterface $searchApiPage, ?ResultSetInterface $result = NULL) {
    $langcode = $this->languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    $build['#no_results_found'] = [
      '#markup' => $this->t('Your search yielded no results.', [], ['langcode' => $langcode]),
    ];

    $build['#search_help'] = [
      '#markup' => $this->t('<ul>
<li>Check if your spelling is correct.</li>
<li>Remove quotes around phrases to search for each word individually. <em>bike shed</em> will often show more results than <em>&quot;bike shed&quot;</em>.</li>
<li>Consider loosening your query with <em>OR</em>. <em>bike OR shed</em> will often show more results than <em>bike shed</em>.</li>
</ul>', [], ['langcode' => $langcode]),
    ];
    return $this->finishBuild($build, $searchApiPage, $result);
  }

  /**
   * Adds the results to the given build and then finishes it.
   *
   * @param array $build
   *   The build.
   * @param \Drupal\search_api\Query\ResultSetInterface $result
   *   Search API result.
   * @param array $results
   *   The result item render arrays.
   * @param \Drupal\search_api_page\SearchApiPageInterface $search_api_page
   *   The search api page.
   *
   * @return array
   *   The finished build.
   */
  protected function finishBuildWithResults(array $build, ResultSetInterface $result, array $results, SearchApiPageInterface $search_api_page) {
    $langcode = $this->languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    $build['#search_title'] = [
      '#markup' => $this->t('Search results', [], ['langcode' => $langcode]),
    ];

    $build['#no_of_results'] = [
      '#markup' => $this->formatPlural($result->getResultCount(), '1 result found', '@count results found', [], ['langcode' => $langcode]),
    ];

    $build['#results'] = $results;

    $this->pagerManager->createPager($result->getResultCount(), $search_api_page->getLimit());
    $build['#pager'] = [
      '#type' => 'pager',
    ];

    return $this->finishBuild($build, $search_api_page, $result);
  }

  /**
   * Title callback.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $search_api_page_name
   *   The search api page name.
   * @param string $keys
   *   The search word.
   *
   * @return string
   *   The page title.
   */
  public function title(Request $request, $search_api_page_name = NULL, $keys = '') {
    $langcode = $this->languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    // Provide a default title if no search API page name is provided.
    if ($search_api_page_name === NULL) {
      return $this->t('Search', [], ['langcode' => $langcode]);
    }

    // Temporarily switch config override language to the content language
    // so the entity label is returned in the correct language.
    $original_language = $this->languageManager()->getConfigOverrideLanguage();
    $content_language = $this->languageManager()->getLanguage($langcode);
    if ($content_language) {
      $this->languageManager()->setConfigOverrideLanguage($content_language);
    }

    /** @var \Drupal\search_api_page\SearchApiPageInterface $search_api_page */
    $search_api_page = SearchApiPage::load($search_api_page_name);
    $label = $search_api_page->label();

    $this->languageManager()->setConfigOverrideLanguage($original_language);

    return $label;
  }

}
