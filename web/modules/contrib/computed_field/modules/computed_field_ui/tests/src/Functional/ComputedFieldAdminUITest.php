<?php

declare(strict_types=1);

namespace Drupal\Tests\computed_field_ui\Functional;

use Drupal\Tests\block\Traits\BlockCreationTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\EntityTrait;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the admin UI for computed fields.
 */
#[Group('computed_field_ui')]
#[RunTestsInSeparateProcesses]
class ComputedFieldAdminUITest extends BrowserTestBase {

  use BlockCreationTrait;
  use ContentTypeCreationTrait;
  use EntityTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'block',
    'user',
    'node',
    'computed_field',
    'field_ui',
    'computed_field_ui',
    'test_computed_field_plugins',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->container->get('entity_type.manager');

    // We need the local actions as that has the link to add a computed field.
    $this->placeBlock('local_actions_block');
  }

  /**
   * Tests the admin UI for adding and editing a computed field.
   */
  public function testComputedFieldAdminUi(): void {
    $admin_user = $this->setUpCurrentUser(admin: TRUE);
    $this->drupalLogin($admin_user);

    $this->createContentType(['type' => 'alpha'], FALSE);

    $this->drupalGet('/admin/structure/types/manage/alpha/fields');
    $session = $this->getSession();
    $this->assertSame(Response::HTTP_OK, $session->getStatusCode());

    $this->clickLink('Add computed field');

    $page = $this->getSession()->getPage();

    $page->fillField('label', 'My field');
    $page->selectFieldOption('plugin[plugin_id]', 'test_configurable');
    // Rely on the fact that the machine name will fail validation to make the
    // form rebuild with the plugin configuration form element now showing.
    $page->pressButton('Save settings');

    $web_assert = $this->assertSession();
    $web_assert->pageTextContains('String to output');

    // The machine name widget is just JavaScript, so we need to fill in the
    // value for it.
    $page->fillField('field_name', 'my_field');
    $page->selectFieldOption('plugin[plugin_configuration][string]', 'cake');
    $page->pressButton('Save settings');

    $web_assert->pageTextContains('computed_my_field');

    // Check the computed field config entity has been correctly saved.
    $computed_field = $this->entityTypeManager->getStorage('computed_field')->load('node.alpha.computed_my_field');
    $this->assertNotEmpty($computed_field);

    $this->assertEquals('computed_my_field', $computed_field->get('field_name'));
    $this->assertEquals('node', $computed_field->get('entity_type'));
    $this->assertEquals('alpha', $computed_field->get('bundle'));
    $this->assertEquals('test_configurable', $computed_field->get('plugin_id'));
    $this->assertEquals(['string' => 'cake'], $computed_field->get('plugin_config'));

    // Edit the computed field.
    $this->clickLink('Edit');

    $web_assert->pageTextContains('String to output');
    $web_assert->pageTextContains('default: cake');
    $page->selectFieldOption('plugin[plugin_configuration][string]', 'pie');
    $page->pressButton('Save settings');

    // Have to reset the config factory too.
    // @see https://www.drupal.org/project/drupal/issues/3643939
    $this->container->get('config.factory')->reset();
    $computed_field = $this->reloadEntity($computed_field);
    $this->assertEquals(['string' => 'pie'], $computed_field->get('plugin_config'));

    // Test the plugin's validation correctly gets the configuration subform
    // values and can thus fail validation when necessary.
    $this->clickLink('Edit');
    $web_assert->pageTextContains('default: pie');
    $web_assert->pageTextContains('String to output');
    $page->selectFieldOption('plugin[plugin_configuration][string]', 'bad');
    $page->pressButton('Save settings');
    $web_assert->pageTextContains('The value is bad.');
}

}
