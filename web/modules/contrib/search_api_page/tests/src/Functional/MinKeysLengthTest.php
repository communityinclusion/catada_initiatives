<?php

namespace Drupal\Tests\search_api_page\Functional;

use Drupal\search_api_page\Entity\SearchApiPage;

/**
 * Tests the minimum search length setting.
 *
 * @group search_api_page
 */
class MinKeysLengthTest extends FunctionalTestBase {

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    $this->drupalLogin($this->adminUser);
    $this->setupSearchApi();
    $this->setUpPage($this->index);
  }

  /**
   * Tests that there is no minimum by default.
   */
  public function testDefault() {
    $this->assertSame(0, SearchApiPage::load('search')->getMinKeysLength());

    $this->drupalGet('/search');
    $this->assertSession()->elementAttributeNotExists('css', 'input[name="keys"]', 'minlength');

    $this->drupalGet('/search/Owl');
    $this->assertSession()->pageTextNotContains('Search terms must be at least');
  }

  /**
   * Tests the minimum length with clean URLs.
   */
  public function testCleanUrls() {
    $this->setMinKeysLength(4);
    $assert_session = $this->assertSession();

    $this->drupalGet('/search');
    $assert_session->elementAttributeContains('css', 'input[name="keys"]', 'minlength', '4');

    // Form validation.
    $this->submitForm(['keys' => 'Owl'], 'Search');
    $assert_session->pageTextContains('Search terms must be at least 4 characters.');
    $assert_session->pageTextNotContains('results found');

    $this->submitForm(['keys' => 'Owls'], 'Search');
    $assert_session->pageTextContains('9 results found');
    $assert_session->pageTextNotContains('Search terms must be at least');

    // Keys in the URL.
    $this->drupalGet('/search/Owl');
    $assert_session->pageTextContains('Search terms must be at least 4 characters.');
    $assert_session->pageTextNotContains('results found');

    // Multibyte characters count as one character each.
    $this->drupalGet('/search/Éöü');
    $assert_session->pageTextContains('Search terms must be at least 4 characters.');

    // Empty searches are allowed.
    $this->drupalGet('/search');
    $assert_session->pageTextNotContains('Search terms must be at least');
  }

  /**
   * Tests the minimum length without clean URLs.
   */
  public function testQueryUrls() {
    $this->setMinKeysLength(4);
    SearchApiPage::load('search')->set('clean_url', FALSE)->save();
    \Drupal::service('router.builder')->rebuild();
    $assert_session = $this->assertSession();

    $this->drupalGet('/search', ['query' => ['keys' => 'Owl']]);
    $assert_session->pageTextContains('Search terms must be at least 4 characters.');
    $assert_session->pageTextNotContains('results found');

    $this->drupalGet('/search', ['query' => ['keys' => 'Owls']]);
    $assert_session->pageTextContains('9 results found');
  }

  /**
   * Sets the minimum length in the page form.
   *
   * @param int $length
   *   The minimum length.
   */
  protected function setMinKeysLength($length) {
    $this->drupalGet('admin/config/search/search-api-pages/search');
    $this->submitForm(['min_keys_length' => $length], 'Save');
    $search_api_page = \Drupal::entityTypeManager()
      ->getStorage('search_api_page')
      ->loadUnchanged('search');
    $this->assertSame($length, $search_api_page->getMinKeysLength());
  }

}
