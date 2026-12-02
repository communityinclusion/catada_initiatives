<?php

namespace Drupal\csv_importer\Plugin;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\file\FileRepositoryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a base class for ImporterBase plugins.
 *
 * @see \Drupal\csv_importer\Annotation\Importer
 * @see \Drupal\csv_importer\Plugin\ImporterManager
 * @see \Drupal\csv_importer\Plugin\ImporterInterface
 * @see plugin_api
 */
abstract class ImporterBase extends PluginBase implements ImporterInterface {

  use StringTranslationTrait;

  /**
   * Fields driving the import itself, excluded from field access filtering.
   */
  const FIELDS_CONTROL = ['langcode'];

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The config service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $config;

  /**
   * The file repository service.
   *
   * @var \Drupal\file\FileRepositoryInterface
   */
  protected $fileRepository;

  /**
   * The module handler service.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The logger factory service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The language manager service.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The stream wrapper manager service.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected $streamWrapperManager;

  /**
   * The current user service.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Constructs ImporterBase object.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param string $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config
   *   The config service.
   * @param \Drupal\file\FileRepositoryInterface $file_repository
   *   The file repository service.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory service.
   * @param \Drupal\Core\Language\LanguageManagerInterface $language_manager
   *   The language manager service.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface $stream_wrapper_manager
   *   The stream wrapper manager service.
   * @param \Drupal\Core\Session\AccountProxyInterface $current_user
   *   The current user service.
   */
  final public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, ConfigFactoryInterface $config, FileRepositoryInterface $file_repository, ModuleHandlerInterface $module_handler, LoggerChannelFactoryInterface $logger_factory, LanguageManagerInterface $language_manager, Connection $database, TimeInterface $time, MessengerInterface $messenger, StreamWrapperManagerInterface $stream_wrapper_manager, AccountProxyInterface $current_user) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->entityTypeManager = $entity_type_manager;
    $this->config = $config;
    $this->fileRepository = $file_repository;
    $this->moduleHandler = $module_handler;
    $this->loggerFactory = $logger_factory;
    $this->languageManager = $language_manager;
    $this->database = $database;
    $this->time = $time;
    $this->messenger = $messenger;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->currentUser = $current_user;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
      $container->get('file.repository'),
      $container->get('module_handler'),
      $container->get('logger.factory'),
      $container->get('language_manager'),
      $container->get('database'),
      $container->get('datetime.time'),
      $container->get('messenger'),
      $container->get('stream_wrapper_manager'),
      $container->get('current_user')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function data() {
    $csv = $this->configuration['csv'];
    $return = [];

    if ($csv && is_array($csv)) {
      $csv_fields = $csv[0];
      unset($csv[0]);
      foreach ($csv as $index => $data) {
        foreach ($data as $key => $content) {
          if ($content === NULL || $content === '') {
            continue;
          }

          if (isset($csv_fields[$key])) {
            $content = Unicode::convertToUtf8($content, mb_detect_encoding($content) ?: 'UTF-8');
            $fields = explode('|', $csv_fields[$key]);

            if (preg_match(static::REGEX_MULTIPLE, $content, $matches)) {
              if (isset($matches[2])) {
                $content = explode('+', $matches[2]);
              }
            }

            $field = $fields[0];
            if (count($fields) > 1) {
              foreach ($fields as $key => $in) {
                $return['content'][$index][$field][$in] = $content;
              }
            }
            elseif (isset($return['content'][$index][$field])) {
              $prev = $return['content'][$index][$field];
              $return['content'][$index][$field] = [];

              if (is_array($prev)) {
                $prev[] = $content;
                $return['content'][$index][$field] = $prev;
              }
              else {
                $return['content'][$index][$field][] = $prev;
                $return['content'][$index][$field][] = $content;
              }
            }
            else {
              $return['content'][$index][current($fields)] = $content;
            }
          }
        }

        if (isset($return['content'][$index])) {
          $return['content'][$index] = array_intersect_key($return['content'][$index], array_flip($this->configuration['fields']));
        }
      }
    }

    $this->moduleHandler->invokeAll('csv_importer_pre_import', [&$return]);

    return $return;
  }

  /**
   * {@inheritdoc}
   */
  public function add($contents, array &$context) {
    if (!$contents) {
      return NULL;
    }

    if (!isset($context['sandbox']['progress'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['max'] = count($contents);
    }

    $context['sandbox']['progress']++;
    $context['message'] = $this->t('Import entity %index out of %max', [
      '%index' => $context['sandbox']['progress'],
      '%max' => $context['sandbox']['max'],
    ]);

    if (!isset($contents[$context['sandbox']['progress']])) {
      $context['finished'] = 1;
      return $context;
    }

    $entity_type = $this->configuration['entity_type'];
    $entity_type_bundle = $this->configuration['entity_type_bundle'];
    $entity_definition = $this->entityTypeManager->getDefinition($entity_type);

    $content = $contents[$context['sandbox']['progress']];

    if ($entity_definition->hasKey('bundle') && $entity_type_bundle) {
      $content[$entity_definition->getKey('bundle')] = $this->configuration['entity_type_bundle'];
    }

    foreach ($content as $key => $item) {
      $content[$key] = $this->attach($item);
    }

    /** @var \Drupal\Core\Entity\Sql\SqlContentEntityStorage $entity_storage  */
    $entity_storage = $this->entityTypeManager->getStorage($this->configuration['entity_type']);

    try {
      $entity = NULL;
      $saved = NULL;

      if (!empty($content[$entity_definition->getKey('id')])) {
        $entity = $entity_storage->load($content[$entity_definition->getKey('id')]);
      }

      $languages = $this->languageManager->getLanguages();
      $langcode_default = $this->languageManager->getDefaultLanguage()->getId();
      $langcode = $this->languageManager->isMultilingual() && !empty($content['langcode']) && isset($languages[$content['langcode']]) ? $content['langcode'] : $langcode_default;

      if ($entity) {
        if (!$entity->access('update', $this->currentUser)) {
          return $this->denied($context, 'update');
        }

        if ($entity->hasTranslation($langcode)) {
          $translation = $entity->getTranslation($langcode);
        }
        else {
          $translation = $entity->addTranslation($langcode);
        }

        $content = $this->allowed($translation, $content, $context);

        foreach ($content as $field => $value) {
          if ($field !== 'langcode') {
            $translation->set($field, $value);
          }
        }

        $saved = $translation;

        if ($translation->save()) {
          $id = $entity->id();
          $context['results']['updated'][] = $id;

          if ($langcode_default !== $langcode) {
            $context['results']['translations'][] = $id;
          }
        }
      }
      else {
        $bundle_key = $entity_definition->getKey('bundle');
        $values_empty = [];

        if ($bundle_key) {
          $values_empty[$bundle_key] = $content[$bundle_key] ?? $entity_type_bundle;
        }

        if ($entity_definition->hasKey('langcode')) {
          $values_empty[$entity_definition->getKey('langcode')] = $langcode;
        }

        $entity_empty = $entity_storage->create($values_empty);

        if (!$entity_empty->access('create', $this->currentUser)) {
          return $this->denied($context, 'create');
        }

        $entity = $entity_storage->create($this->allowed($entity_empty, $content, $context));
        $saved = $entity;

        if ($entity->save()) {
          $id = $entity->id();
          $context['results']['added'][] = $id;

          if ($langcode_default !== $langcode) {
            $context['results']['translations'][] = $id;
          }
        }
      }
    }
    catch (\Throwable $exception) {
      $row = $context['sandbox']['progress'];
      $context['results']['skipped'][] = $row;

      $missing = $saved instanceof FieldableEntityInterface ? $this->missing($saved, $exception->getMessage()) : [];

      if ($missing) {
        $this->messenger->addError($this->t('Row @row was skipped because required fields are empty: @fields', [
          '@row' => $row,
          '@fields' => implode(', ', $missing),
        ]));
      }
      else {
        $message = preg_split('/[\r\n]|: (SELECT|INSERT|UPDATE|DELETE) /', $exception->getMessage())[0];

        $this->messenger->addError($this->t('Row @row could not be saved: @message', [
          '@row' => $row,
          '@message' => $message,
        ]));
      }
    }

    $context['finished'] = $context['sandbox']['max'] > 0
      ? $context['sandbox']['progress'] / $context['sandbox']['max']
      : 1;

    return $context;
  }

  /**
   * Record a row skipped because the current user lacks entity access.
   *
   * @param array $context
   *   The batch context.
   * @param string $operation
   *   The entity operation that was denied.
   *
   * @return array
   *   The batch context.
   */
  protected function denied(array &$context, string $operation): array {
    $row = $context['sandbox']['progress'];
    $context['results']['denied'][] = $row;

    $this->loggerFactory->get('csv_importer')->warning('Row @row skipped: user %user is not allowed to @operation @entity_type entities.', [
      '@row' => $row,
      '%user' => $this->currentUser->getAccountName(),
      '@operation' => $operation,
      '@entity_type' => $this->configuration['entity_type'],
    ]);

    $context['finished'] = $context['sandbox']['max'] > 0
      ? $context['sandbox']['progress'] / $context['sandbox']['max']
      : 1;

    return $context;
  }

  /**
   * Remove the values the current user is not allowed to edit.
   *
   * Field level access is checked separately from entity access so that
   * restricted fields, such as the roles or password of a user, cannot be set
   * from a CSV by an account that may create the entity but not edit those
   * fields.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the values are imported into.
   * @param array $content
   *   The values keyed by field name.
   * @param array $context
   *   The batch context.
   *
   * @return array
   *   The values the current user is allowed to edit.
   */
  protected function allowed(EntityInterface $entity, array $content, array &$context): array {
    if (!$entity instanceof FieldableEntityInterface) {
      return $content;
    }

    $row = $context['sandbox']['progress'];
    $definitions = $entity->getFieldDefinitions();
    $definition = $entity->getEntityType();
    $refused = [];

    $control = static::FIELDS_CONTROL;

    foreach (['id', 'uuid', 'bundle', 'revision'] as $key) {
      if ($definition->hasKey($key)) {
        $control[] = $definition->getKey($key);
      }
    }

    foreach ($content as $field => $value) {
      if (!isset($definitions[$field]) || in_array($field, $control, TRUE)) {
        continue;
      }

      if (!$entity->get($field)->access('edit', $this->currentUser)) {
        $refused[] = $field;
        unset($content[$field]);
      }
    }

    if ($refused) {
      $context['results']['refused'][$row] = $refused;

      $this->loggerFactory->get('csv_importer')->warning('Row @row: user %user is not allowed to set the field(s) @fields, which were ignored.', [
        '@row' => $row,
        '%user' => $this->currentUser->getAccountName(),
        '@fields' => implode(', ', $refused),
      ]);
    }

    return $content;
  }

  /**
   * Get the empty required fields the failed save reports.
   *
   * Checked after the save attempt so that values set while the entity is
   * saved, by any module, are already in place. Only the fields named by the
   * exception are returned, so that required fields unrelated to the failure
   * are not reported.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity that could not be saved.
   * @param string $message
   *   The message of the exception raised by the save.
   *
   * @return array
   *   Names of the required fields the failure reports as empty.
   */
  protected function missing(FieldableEntityInterface $entity, string $message): array {
    $missing = [];

    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if (!$definition->isRequired() || !$entity->get($name)->isEmpty()) {
        continue;
      }

      if (preg_match('/\b' . preg_quote($name, '/') . '(_[a-z0-9_]+)?\b/i', $message)) {
        $missing[] = $name;
      }
    }

    return $missing;
  }

  /**
   * Attach file(s) from file path(s).
   *
   * Only Drupal stream-wrapper URIs (for example public:// or private://) and
   * remote http(s) URLs are accepted. Bare local filesystem paths are rejected
   * to avoid disclosing arbitrary server files referenced from the CSV.
   *
   * @param mixed $item
   *   A file path string or an array of file paths.
   *
   * @return mixed
   *   File ID for single file, array of file references for multiple files,
   *   or the original item if not a valid file path.
   */
  protected function attach($item) {
    $default_scheme = $this->config->get('system.file')->get('default_scheme');

    if (is_string($item)) {
      $scheme = $this->streamWrapperManager->getScheme($item);
      $is_allowed = ($scheme && $this->streamWrapperManager->isValidScheme($scheme))
        || in_array($scheme, ['http', 'https'], TRUE);

      if ($is_allowed && ($data = @file_get_contents($item)) !== FALSE) {
        $created = $this->fileRepository->writeData($data, $default_scheme . '://' . basename($item), FileExists::Replace);
        return $created->id();
      }

      return $item;
    }

    if (is_array($item)) {
      $ids = [];
      foreach ($item as $path) {
        if (!is_string($path)) {
          continue;
        }

        $scheme = $this->streamWrapperManager->getScheme($path);
        $is_allowed = ($scheme && $this->streamWrapperManager->isValidScheme($scheme))
          || in_array($scheme, ['http', 'https'], TRUE);

        if ($is_allowed && ($data = @file_get_contents($path)) !== FALSE) {
          $created = $this->fileRepository->writeData($data, $default_scheme . '://' . basename($path), FileExists::Replace);
          $ids[] = ['target_id' => $created->id()];
        }
      }
      return !empty($ids) ? $ids : $item;
    }

    return $item;
  }

  /**
   * {@inheritdoc}
   */
  public function finished($success, array $results, array $operations) {
    if ($success) {
      $added_count = isset($results['added']) ? count($results['added']) : 0;
      $updated_count = isset($results['updated']) ? count($results['updated']) : 0;
      $translation_count = isset($results['translations']) ? count($results['translations']) : 0;
      $skipped_count = isset($results['skipped']) ? count($results['skipped']) : 0;
      $denied_count = isset($results['denied']) ? count($results['denied']) : 0;
      $refused = isset($results['refused']) ? array_unique(array_merge(...array_values($results['refused']))) : [];

      $this->history($results);

      $this->messenger->addMessage(
        $this->t('@added_count new content added, @updated_count updated and translations created for @translations_count content.', [
          '@added_count' => $added_count,
          '@updated_count' => $updated_count,
          '@translations_count' => $translation_count,
        ]),
      );

      if ($skipped_count) {
        $this->messenger->addWarning(
          $this->t('@skipped_count row(s) were skipped because they could not be saved.', [
            '@skipped_count' => $skipped_count,
          ]),
        );
      }

      if ($denied_count) {
        $this->messenger->addWarning(
          $this->t('@denied_count row(s) were skipped because you do not have permission to create or edit this content.', [
            '@denied_count' => $denied_count,
          ]),
        );
      }

      if ($refused) {
        $this->messenger->addWarning(
          $this->t('Some values were ignored because you do not have permission to set the field(s): @fields.', [
            '@fields' => implode(', ', $refused),
          ]),
        );
      }
    }
    else {
      $this->messenger->addError($this->t('The import process encountered errors.'));
    }
  }

  /**
   * Save the import history.
   *
   * @param array $results
   *   The import results.
   */
  protected function history(array $results): void {
    $added_ids = $results['added'] ?? [];
    $updated_ids = $results['updated'] ?? [];
    $ids = array_merge($added_ids, $updated_ids);

    if (empty($ids)) {
      return;
    }

    $csv_entity = $this->configuration['csv_entity'] ?? NULL;
    $name = '';
    $path = '';

    if ($csv_entity) {
      $name = $csv_entity->getFilename();
      $path = $csv_entity->getFileUri();
    }

    $this->database->insert('csv_importer_history')
      ->fields([
        'name' => $name,
        'path' => $path,
        'entity_type' => $this->configuration['entity_type'],
        'entity_bundle' => $this->configuration['entity_type_bundle'] ?? '',
        'imported_count' => count($ids),
        'entity_ids' => serialize($ids),
        'import_date' => $this->time->getRequestTime(),
        'status' => 0,
      ])
      ->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function process() {
    if ($data = $this->data()) {
      $process['operations'][] = [
        [$this, 'add'],
        [$data['content']],
      ];

      $process['finished'] = [$this, 'finished'];
      batch_set($process);
    }
    else {
      $this->messenger->addError($this->t('The import process encountered errors. No data is available for processing. Please check the CSV file and ensure it is saved in UTF-8 format.'));
    }
  }

}
