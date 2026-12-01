<?php

namespace Drupal\Tests\media_fits\Kernel;

use Drupal\Core\Config\Schema\SchemaCheckTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the post update that fixes the types of existing settings.
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class SettingsSchemaUpdateTest extends MediaFitsKernelTestBase {

  use SchemaCheckTrait;

  /**
   * {@inheritdoc}
   *
   * The test stores settings that don't match the schema, as old sites do.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * The settings of the production sites are valid after the update.
   */
  public function testProductionSettings(): void {
    $name = 'media_fits.fitsconfig';
    // As stored on the DSU sites (stories also has fits-server-endpoint).
    $this->config($name)->setData([
      '_core' => ['default_config_hash' => '4vS-6JPoKH4MQw3gx7au3AMahNsb-pc_8Ksns9f8rag'],
      'media_fits' => NULL,
      'fits-method' => 'remote',
      'fits-server-url' => $this->fitsServiceUrl('valid'),
      'fits-path' => '',
      'fits-advancedqueue_id' => 'fits',
      'aqj-max-retries' => '5',
      'aqj-retry_delay' => '100',
      'fits-extract-ingesting' => 1,
      'fits-server-endpoint' => '',
    ])->save(TRUE);
    $typed_config = $this->container->get('config.typed');
    $this->assertIsArray($this->checkConfigSchema($typed_config, $name, $this->config($name)->getRawData()));

    \Drupal::moduleHandler()->loadInclude('media_fits', 'php', 'media_fits.post_update');
    media_fits_post_update_settings_schema_types();

    $data = $this->config($name)->getRawData();
    $this->assertArrayNotHasKey('media_fits', $data);
    $this->assertSame(5, $data['aqj-max-retries']);
    $this->assertSame(100, $data['aqj-retry_delay']);
    $this->assertSame(1, $data['fits-extract-ingesting']);
    $this->assertSame('remote', $data['fits-method']);
    $this->assertSame('fits', $data['fits-advancedqueue_id']);
    $this->assertSame('', $data['fits-path']);
    $this->assertSame('', $data['fits-server-endpoint']);
    $this->assertSame('4vS-6JPoKH4MQw3gx7au3AMahNsb-pc_8Ksns9f8rag', $data['_core']['default_config_hash']);
    $this->assertTrue($this->checkConfigSchema($typed_config, $name, $data));

    // New media items are still queued, with the retry settings as integers.
    $media = $this->createFileMedia('report.txt');
    [$job] = $this->getJobs();
    $this->assertEquals($media->id(), $job->getPayload()['mid']);
    $this->assertSame(5, $job->getPayload()['max_tries']);
  }

  /**
   * A site that never saved the settings form is left as it is.
   */
  public function testNoSettings(): void {
    \Drupal::moduleHandler()->loadInclude('media_fits', 'php', 'media_fits.post_update');
    media_fits_post_update_settings_schema_types();
    $this->assertTrue($this->config('media_fits.fitsconfig')->isNew());
  }

}
