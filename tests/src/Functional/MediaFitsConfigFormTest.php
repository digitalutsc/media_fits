<?php

namespace Drupal\Tests\media_fits\Functional;

use Drupal\advancedqueue\Entity\Queue;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form at admin/config/system/media_fits.
 *
 * The form switches the server URL and command fields with AJAX; without
 * JavaScript, as here, the field for a method appears once it is saved.
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class MediaFitsConfigFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['media', 'media_fits'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The settings form URL.
   *
   * @var \Drupal\Core\Url
   */
  protected $url;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Queue::create([
      'id' => 'fits',
      'label' => 'FITS',
      'backend' => 'database',
      'processor' => 'cron',
      'processing_time' => 90,
    ])->save();
    $this->url = Url::fromRoute('media_fits.fits_config_form');
  }

  /**
   * Only site administrators can open the form.
   *
   * The form sets the command the server runs for each upload, and where
   * uploaded files are sent. Content editors on the DSU sites have "access
   * administration pages".
   */
  public function testAccess(): void {
    $this->drupalGet($this->url);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    $this->drupalGet($this->url);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser([
      'access administration pages',
      'administer site configuration',
    ]));
    $this->drupalGet($this->url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Media Fits Configuration');

    // The form is listed under Configuration > System.
    $this->drupalGet('admin/config/system');
    $this->assertSession()->linkExists('Fits for Media');
    $this->assertSession()->linkByHrefExists('/admin/config/system/media_fits');
  }

  /**
   * Configures the web service from a fresh install, then the command line.
   */
  public function testConfigure(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'access administration pages',
      'administer site configuration',
    ]));
    $this->drupalGet($this->url);
    $session = $this->assertSession();
    $session->optionExists('method', 'remote');
    $session->optionExists('method', 'local');
    $session->optionExists('advancedqueue-id', 'fits');
    $session->fieldValueEquals('number-of-retries', '5');
    $session->fieldValueEquals('retries-delay', '100');
    $session->fieldNotExists('server-url');
    $session->fieldNotExists('fits-path');
    $session->linkByHrefExists('/admin/config/system/queues/add');

    // First save: the URL field isn't on the form yet.
    $this->submitForm([
      'method' => 'remote',
      'advancedqueue-id' => 'fits',
      'number-of-retries' => '3',
      'retries-delay' => '60',
    ], 'Save configuration');
    $session->statusMessageContains('The configuration options have been saved.');
    $config = $this->config('media_fits.fitsconfig');
    $this->assertSame('remote', $config->get('fits-method'));
    $this->assertSame('fits', $config->get('fits-advancedqueue_id'));
    $this->assertSame(3, $config->get('aqj-max-retries'));
    $this->assertSame(60, $config->get('aqj-retry_delay'));
    $this->assertSame(1, $config->get('fits-extract-ingesting'));

    // Now the URL can be set.
    $session->fieldExists('server-url');
    $session->fieldNotExists('fits-path');
    $this->submitForm([
      'server-url' => 'http://fits:8080/fits/examine',
    ], 'Save configuration');
    $this->resetAll();
    $config = $this->config('media_fits.fitsconfig');
    $this->assertSame('http://fits:8080/fits/examine', $config->get('fits-server-url'));
    $this->assertSame('', $config->get('fits-path'));
    $this->assertSame(1, $config->get('fits-extract-ingesting'));
    $session->fieldValueEquals('server-url', 'http://fits:8080/fits/examine');
    $session->fieldValueEquals('method', 'remote');
    $session->fieldValueEquals('advancedqueue-id', 'fits');
    $session->fieldValueEquals('number-of-retries', '3');

    // Switch to the command line: the URL is cleared.
    $this->submitForm(['method' => 'local'], 'Save configuration');
    $this->resetAll();
    $config = $this->config('media_fits.fitsconfig');
    $this->assertSame('local', $config->get('fits-method'));
    $this->assertSame('', $config->get('fits-server-url'));
    $session->fieldNotExists('server-url');
    $this->submitForm(['fits-path' => '/opt/fits/fits.sh'], 'Save configuration');
    $this->resetAll();
    $config = $this->config('media_fits.fitsconfig');
    $this->assertSame('/opt/fits/fits.sh', $config->get('fits-path'));
    $this->assertSame('fits', $config->get('fits-advancedqueue_id'));
    $session->fieldValueEquals('fits-path', '/opt/fits/fits.sh');
  }

  /**
   * The form shows the settings the production sites have.
   */
  public function testProductionSettings(): void {
    $this->config('media_fits.fitsconfig')->setData([
      'fits-method' => 'remote',
      'fits-server-url' => 'https://fits.example.com:8443/fits/examine',
      'fits-path' => '',
      'fits-advancedqueue_id' => 'fits',
      'aqj-max-retries' => 5,
      'aqj-retry_delay' => 100,
      'fits-extract-ingesting' => 1,
    ])->save();
    $this->drupalLogin($this->drupalCreateUser([
      'access administration pages',
      'administer site configuration',
    ]));
    $this->drupalGet($this->url);
    $session = $this->assertSession();
    $session->fieldValueEquals('method', 'remote');
    $session->fieldValueEquals('server-url', 'https://fits.example.com:8443/fits/examine');
    $session->fieldValueEquals('advancedqueue-id', 'fits');

    // Saving unchanged keeps every value.
    $before = $this->config('media_fits.fitsconfig')->get();
    $this->submitForm([], 'Save configuration');
    $this->resetAll();
    $this->assertEquals($before, $this->config('media_fits.fitsconfig')->get());
  }

}
