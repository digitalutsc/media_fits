<?php

namespace Drupal\Tests\media_fits\Kernel;

use Drupal\context\Entity\Context;
use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\system\Entity\Action;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what installing the module sets up, with strict config schema checks.
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class MediaFitsInstallTest extends MediaFitsKernelTestBase {

  use SchemaCheckTrait;

  /**
   * The module's configuration is installed and matches its schema.
   */
  public function testInstalledConfig(): void {
    $action = Action::load('media_fits_action');
    $this->assertSame('media_fits_action', $action->getPlugin()->getPluginId());
    $this->assertSame('media', $action->getType());

    $context = Context::load('media_fits');
    $this->assertFalse($context->disabled());
    $this->assertSame([], $context->getConditions()->getInstanceIds());
    $this->assertSame('media_fits_action', $context->getReaction('fits_reaction')->getConfiguration()['actions']);

    $this->assertSame('PRONOM', Vocabulary::load('pronom')->label());

    $storage = FieldStorageConfig::loadByName('media', 'field_media_file_fits');
    $this->assertSame('json_native', $storage->getType());
    // Only the media types that exist get the field.
    $this->assertNotNull(FieldConfig::loadByName('media', 'document', 'field_media_file_fits'));
    $this->assertNull(FieldConfig::loadByName('media', 'image', 'field_media_file_fits'));

    // The settings are stored when the settings form is saved.
    $this->assertTrue($this->config('media_fits.fitsconfig')->isNew());

    $typed_config = $this->container->get('config.typed');
    foreach ([
      'system.action.media_fits_action',
      'context.context.media_fits',
      'field.storage.media.field_media_file_fits',
      'field.field.media.document.field_media_file_fits',
      'taxonomy.vocabulary.pronom',
    ] as $name) {
      $this->assertTrue($this->checkConfigSchema($typed_config, $name, $this->config($name)->get()), $name);
    }
  }

  /**
   * The settings as the production sites store them match the schema.
   */
  public function testSettingsSchema(): void {
    $this->setFitsConfig([
      'fits-server-url' => 'https://fits.example.com/fits/examine',
    ]);
    $name = 'media_fits.fitsconfig';
    $this->assertTrue($this->checkConfigSchema($this->container->get('config.typed'), $name, $this->config($name)->get()));
  }

  /**
   * Uninstalling removes the module's configuration.
   */
  public function testUninstall(): void {
    $this->container->get('module_installer')->uninstall(['media_fits']);
    $this->assertNull(Action::load('media_fits_action'));
    $this->assertNull(Context::load('media_fits'));
    $this->assertTrue($this->config('media_fits.fitsconfig')->isNew());
  }

}
