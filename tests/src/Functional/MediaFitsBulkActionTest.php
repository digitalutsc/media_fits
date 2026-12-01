<?php

namespace Drupal\Tests\media_fits\Functional;

use Drupal\advancedqueue\Entity\Queue;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the FITS action in the bulk form of the media overview.
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class MediaFitsBulkActionTest extends BrowserTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['media', 'views', 'media_fits'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The media items, keyed by name.
   *
   * @var \Drupal\media\MediaInterface[]
   */
  protected $media = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);
    Queue::create([
      'id' => 'fits',
      'label' => 'FITS',
      'backend' => 'database',
      'processor' => 'cron',
      'processing_time' => 90,
    ])->save();
    $this->config('media_fits.fitsconfig')->setData([
      'fits-method' => 'remote',
      'fits-server-url' => 'http://fits.invalid/fits/examine',
      'fits-path' => '',
      'fits-advancedqueue_id' => 'fits',
      'aqj-max-retries' => 5,
      'aqj-retry_delay' => 100,
      // Only the action queues media items in this test.
      'fits-extract-ingesting' => 0,
    ])->save();

    foreach (['alpha.txt', 'beta.txt'] as $name) {
      file_put_contents("public://$name", $name);
      $file = File::create(['uri' => "public://$name", 'status' => 1]);
      $file->save();
      $media = Media::create([
        'bundle' => 'document',
        'name' => $name,
        'field_media_file' => $file->id(),
      ]);
      $media->save();
      $this->media[$name] = $media;
    }
  }

  /**
   * Returns the media IDs queued in the "fits" queue.
   */
  protected function queuedMediaIds(): array {
    $payloads = $this->container->get('database')->select('advancedqueue', 'q')
      ->fields('q', ['payload'])
      ->condition('queue_id', 'fits')
      ->orderBy('job_id')
      ->execute()
      ->fetchCol();
    return array_map(fn ($payload) => json_decode($payload, TRUE)['mid'], $payloads);
  }

  /**
   * Applies the FITS action to the given rows of the media overview.
   *
   * @param string[] $names
   *   The names of the media items to select.
   */
  protected function applyFitsAction(array $names): void {
    $this->drupalGet('admin/content/media');
    $this->assertSession()->statusCodeEquals(200);
    $edit = ['action' => 'media_fits_action'];
    foreach ($names as $name) {
      $checkbox = $this->assertSession()->elementExists('xpath', '//tr[.//text()[normalize-space()="' . $name . '"]]//input[@type="checkbox"]');
      $edit[$checkbox->getAttribute('name')] = TRUE;
    }
    $this->submitForm($edit, 'Apply to selected items');
  }

  /**
   * Media editors can queue media items with the action.
   */
  public function testEditorAppliesAction(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'access media overview',
      'view media',
      'edit any document media',
    ]));
    $this->applyFitsAction(['alpha.txt', 'beta.txt']);
    $this->assertSession()->pageTextNotContains('No access to execute');
    $this->assertSession()->pageTextContains('FITS - Generate and Extract Technical metadata for Media was applied to 2 items.');
    $queued = $this->queuedMediaIds();
    sort($queued);
    $this->assertEquals([
      $this->media['alpha.txt']->id(),
      $this->media['beta.txt']->id(),
    ], $queued);
  }

  /**
   * Media administrators can queue media items with the action.
   */
  public function testAdministratorAppliesAction(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'access media overview',
      'administer media',
    ]));
    $this->applyFitsAction(['alpha.txt']);
    $this->assertSession()->pageTextContains('FITS - Generate and Extract Technical metadata for Media was applied to 1 item.');
    $this->assertEquals([$this->media['alpha.txt']->id()], $this->queuedMediaIds());
  }

  /**
   * Users who can't edit a media item can't queue it.
   */
  public function testViewerCannotApplyAction(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'access media overview',
      'view media',
      'edit own document media',
    ]));
    $this->applyFitsAction(['alpha.txt']);
    $this->assertSession()->pageTextContains('No access to execute FITS - Generate and Extract Technical metadata for Media on the Media alpha.txt.');
    $this->assertSame([], $this->queuedMediaIds());
  }

}
