<?php

namespace Drupal\Tests\media_fits\Kernel;

use Drupal\advancedqueue\Entity\Queue;
use Drupal\advancedqueue\Job;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Base class for the media_fits kernel tests.
 *
 * Sets up a site like the DSU ones: a "document" media type (file source)
 * that exists before media_fits is installed, so the module's optional
 * config adds the FITS JSON field to it, an advanced queue "fits" and the
 * module's settings as the sites store them.
 */
abstract class MediaFitsKernelTestBase extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'text',
    'filter',
    'media',
    'taxonomy',
  ];

  /**
   * The "fits" queue.
   *
   * @var \Drupal\advancedqueue\Entity\QueueInterface
   */
  protected $queue;

  /**
   * A real directory used as public:// by tests that need local paths.
   *
   * @var string|null
   */
  protected $realPublicDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'field', 'file', 'image', 'media']);
    // User 1 is a super user: create it so the test users are not.
    $this->createUser();

    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);
    $this->container->get('module_installer')->install(['media_fits']);

    $this->queue = Queue::create([
      'id' => 'fits',
      'label' => 'FITS',
      'backend' => 'database',
      'backend_configuration' => ['lease_time' => 300],
      'processor' => 'cron',
      'processing_time' => 90,
      'locked' => FALSE,
    ]);
    $this->queue->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->realPublicDirectory) {
      $this->container->get('file_system')
        ->deleteRecursive($this->realPublicDirectory);
    }
    parent::tearDown();
  }

  /**
   * Saves the module settings, as the production sites store them.
   *
   * @param array $overrides
   *   Values replacing the production ones.
   */
  protected function setFitsConfig(array $overrides = []): void {
    $this->config('media_fits.fitsconfig')->setData($overrides + [
      'fits-method' => 'remote',
      'fits-server-url' => $this->fitsServiceUrl('valid'),
      'fits-path' => '',
      'fits-advancedqueue_id' => 'fits',
      'aqj-max-retries' => 5,
      'aqj-retry_delay' => 100,
      'fits-extract-ingesting' => 1,
    ])->save();
  }

  /**
   * Returns the URL of the fake FITS web service (tests/fixtures).
   *
   * @param string $mode
   *   The answer the service gives (see fits_service.php).
   */
  protected function fitsServiceUrl(string $mode): string {
    $base_url = getenv('SIMPLETEST_BASE_URL');
    if (!$base_url) {
      $this->markTestSkipped('SIMPLETEST_BASE_URL is needed for the fake FITS web service.');
    }
    $path = $this->container->get('extension.list.module')->getPath('media_fits');
    return rtrim($base_url, '/') . "/$path/tests/fixtures/fits_service.php?mode=$mode";
  }

  /**
   * Returns the FITS command that runs the fake fits.sh (tests/fixtures).
   */
  protected function fitsCommand(): string {
    $path = $this->container->get('extension.list.module')->getPath('media_fits');
    return 'sh ' . escapeshellarg($this->root . "/$path/tests/fixtures/fits.sh");
  }

  /**
   * Makes public:// a real directory, so that realpath() works on it.
   *
   * KernelTestBase keeps public:// on vfsStream, which has no local path.
   */
  protected function useRealPublicDirectory(): string {
    $this->realPublicDirectory = sys_get_temp_dir() . '/media_fits_' . $this->randomMachineName();
    mkdir($this->realPublicDirectory, 0777, TRUE);
    $this->setSetting('file_public_path', $this->realPublicDirectory);
    return $this->realPublicDirectory;
  }

  /**
   * Creates a media item of a type with a file source.
   *
   * @param string $filename
   *   The file name, stored as public://<filename>.
   * @param string $contents
   *   The file contents.
   * @param string $bundle
   *   The media type.
   */
  protected function createFileMedia(string $filename, string $contents = "Hello FITS\n", string $bundle = 'document'): MediaInterface {
    $uri = 'public://' . $filename;
    file_put_contents($uri, $contents);
    $file = File::create([
      'uri' => $uri,
      'filename' => $filename,
      'status' => 1,
    ]);
    $file->save();
    $media_type = MediaType::load($bundle);
    $source_field = $media_type->getSource()
      ->getSourceFieldDefinition($media_type)
      ->getName();
    $media = Media::create([
      'bundle' => $bundle,
      'name' => $filename,
      $source_field => $file->id(),
    ]);
    $media->save();
    return $media;
  }

  /**
   * Returns the jobs of a queue, oldest first.
   *
   * @param string $queue_id
   *   The queue ID.
   *
   * @return \Drupal\advancedqueue\Job[]
   *   The jobs.
   */
  protected function getJobs(string $queue_id = 'fits'): array {
    $ids = $this->container->get('database')->select('advancedqueue', 'q')
      ->fields('q', ['job_id'])
      ->condition('queue_id', $queue_id)
      ->orderBy('job_id')
      ->execute()
      ->fetchCol();
    $backend = Queue::load($queue_id)->getBackend();
    return array_map([$backend, 'loadJob'], $ids);
  }

  /**
   * Adds a FITS job for a media item to the "fits" queue.
   *
   * @param \Drupal\media\MediaInterface|int $media
   *   The media item or a media ID.
   */
  protected function enqueueFitsJob($media): Job {
    $mid = $media instanceof MediaInterface ? $media->id() : $media;
    $job = Job::create('media_fits_job', [
      'mid' => $mid,
      'media_name' => 'test',
      'type' => 'media',
      'action' => 'extract_Fits',
      'max_tries' => 5,
      'retry_delay' => 100,
    ]);
    $this->queue->enqueueJob($job);
    return $job;
  }

  /**
   * Processes the "fits" queue and returns the PHP errors raised meanwhile.
   *
   * @return string[]
   *   The warnings, notices and deprecations raised, as "type: message".
   */
  protected function processQueue(): array {
    return $this->collectPhpErrors(function () {
      $this->container->get('advancedqueue.processor')->processQueue($this->queue);
    });
  }

  /**
   * Runs a callable and returns the PHP errors it raised.
   *
   * @param callable $callable
   *   The code to run.
   *
   * @return string[]
   *   The warnings, notices and deprecations raised, as "type: message".
   */
  protected function collectPhpErrors(callable $callable): array {
    $errors = [];
    set_error_handler(function ($type, $message) use (&$errors) {
      if (!(error_reporting() & $type)) {
        // Silenced with @.
        return FALSE;
      }
      $names = [
        E_WARNING => 'Warning',
        E_NOTICE => 'Notice',
        E_DEPRECATED => 'Deprecated',
        E_USER_WARNING => 'User warning',
        E_USER_NOTICE => 'User notice',
        E_USER_DEPRECATED => 'User deprecated',
      ];
      $errors[] = ($names[$type] ?? $type) . ': ' . $message;
      return TRUE;
    });
    try {
      $callable();
    }
    finally {
      restore_error_handler();
    }
    return $errors;
  }

  /**
   * Asserts that no PHP errors were raised.
   *
   * @param string[] $errors
   *   The errors, as returned by collectPhpErrors().
   * @param string $message
   *   A message to prefix to the errors listed on failure.
   */
  protected function assertNoPhpErrors(array $errors, string $message = ''): void {
    $this->assertSame([], $errors, trim($message . "\n" . implode("\n", $errors)));
  }

  /**
   * Returns a job's message as plain text.
   *
   * The job type stores its outcome as a %placeholder: HTML-escaped and
   * wrapped in <em>.
   *
   * @param \Drupal\advancedqueue\Job $job
   *   The job.
   */
  protected function jobMessage(Job $job): string {
    return trim(html_entity_decode(strip_tags((string) $job->getMessage()), ENT_QUOTES));
  }

  /**
   * Reloads a job from the queue backend.
   *
   * @param \Drupal\advancedqueue\Job $job
   *   The job.
   */
  protected function reloadJob(Job $job): Job {
    return $this->queue->getBackend()->loadJob($job->getId());
  }

  /**
   * Returns the decoded FITS JSON stored on a media item.
   *
   * @param int $mid
   *   The media ID.
   */
  protected function storedFits($mid): ?array {
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache([$mid]);
    $value = $storage->load($mid)->get('field_media_file_fits')->value;
    return $value === NULL ? NULL : json_decode($value, TRUE);
  }

}
