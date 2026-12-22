<?php

namespace Drupal\test_computed_field_plugins\Plugin\ComputedField;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\computed_field\Attribute\ComputedField;
use Drupal\computed_field\Field\ComputedFieldDefinitionWithValuePluginInterface;
use Drupal\computed_field\Plugin\ComputedField\ComputedFieldBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Computed field which is configurable.
 */
#[ComputedField(
  id: "test_configurable",
  label: new TranslatableMarkup("Test configurable"),
  field_type: "string",
)]
class TestConfigurable extends ComputedFieldBase implements PluginFormInterface, ConfigurableInterface {

  /**
   * {@inheritdoc}
   */
  public function computeValue(EntityInterface $host_entity, ComputedFieldDefinitionWithValuePluginInterface $computed_field_definition): array {
    return [
      0 => $this->configuration['string'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'string' => '',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguration() {
    return $this->configuration;
  }

  /**
   * {@inheritdoc}
   */
  public function setConfiguration(array $configuration) {
    $this->configuration = $configuration + $this->defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $options = [
      'cake',
      'pie',
      // Value which will fail validation.
      'bad',
    ];

    $form['string'] = [
      '#type' => 'radios',
      '#title' => 'String to output',
      '#options' => array_combine($options, $options),
    ];

    // This allows testing that the plugin form has access to the configuration
    // from the default value in the host form. Testing the default value of the
    // form element is no good, as that is set by the form element.
    $form['default'] = [
      '#markup' => 'default: ' . $this->configuration['string'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    $value = $form_state->getValue('string');
    if ($value == 'bad') {
      $form_state->setError($form['string'], 'The value is bad.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
  }

}
