<?php

namespace Drupal\Tests\search_api_page\Functional;

use Drupal\search_api\Entity\Index;
use Drupal\search_api_page\Entity\SearchApiPage;

/**
 * Tests highlighted titles in search results.
 *
 * @group search_api_page
 */
class HighlightTitleTest extends FunctionalTestBase {

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    $this->drupalLogin($this->adminUser);
    $this->setupSearchApi();

    $index = Index::load($this->index->id());
    $title = \Drupal::service('search_api.fields_helper')->createField($index, 'title', [
      'label' => 'Title',
      'datasource_id' => 'entity:node',
      'property_path' => 'title',
      'type' => 'text',
    ]);
    $index->addField($title);
    $highlight = \Drupal::service('search_api.plugin_helper')
      ->createProcessorPlugin($index, 'highlight', ['highlight' => 'always']);
    $index->addProcessor($highlight);
    $index->save();
    $index->reindex();
    $this->indexItems($index->id());

    $this->setUpPage($index);
    SearchApiPage::load('search')->set('style', 'search_results')->save();
  }

  /**
   * Tests that titles are not highlighted by default.
   */
  public function testDefault() {
    $this->assertFalse(SearchApiPage::load('search')->highlightTitles());

    $this->drupalGet('/search/number10');
    $this->assertSession()->pageTextContains('1 result found');
    $this->assertEquals('Item number10', $this->resultTitleHtml());
  }

  /**
   * Tests that a matching title is highlighted.
   */
  public function testTitleHighlighted() {
    $this->enableHighlightTitles();

    $this->drupalGet('/search/number10');
    $this->assertSession()->pageTextContains('1 result found');
    $this->assertEquals('Item <strong>number10</strong>', $this->resultTitleHtml());
  }

  /**
   * Tests that a title without a match is not highlighted.
   */
  public function testTitleWithoutMatch() {
    $this->enableHighlightTitles();

    $this->drupalGet('/search/Strigiformes');
    $this->assertSession()->pageTextContains('9 results found');
    $this->assertStringNotContainsString('<strong>', $this->resultTitleHtml());
  }

  /**
   * Enables the setting in the page form.
   */
  protected function enableHighlightTitles() {
    $this->drupalGet('admin/config/search/search-api-pages/search');
    $this->submitForm(['highlight_titles' => TRUE], 'Save');
    $search_api_page = \Drupal::entityTypeManager()
      ->getStorage('search_api_page')
      ->loadUnchanged('search');
    $this->assertTrue($search_api_page->highlightTitles());
  }

  /**
   * Returns the inner HTML of the first result title link.
   *
   * @return string
   *   The title HTML.
   */
  protected function resultTitleHtml() {
    $link = $this->getSession()->getPage()->find('css', 'h3 > a');
    $this->assertNotNull($link);
    return trim($link->getHtml());
  }

}
