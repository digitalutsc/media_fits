<?php

namespace Drupal\Tests\media_fits\Kernel;

use Drupal\advancedqueue\Job;
use Drupal\media\Entity\Media;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the FITS job: the call to FITS and storing its output on the media.
 *
 * The web service is a fake (tests/fixtures/fits_service.php, served by the
 * test web server) and so is the command line (tests/fixtures/fits.sh).
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class MediaFitsJobTest extends MediaFitsKernelTestBase {

  /**
   * The web service gets the file and its FITS output is stored as JSON.
   */
  public function testRemoteValidResponse(): void {
    $this->setFitsConfig();
    $contents = "A plain text file for FITS.\n";
    $media = $this->createFileMedia('report.txt', $contents);
    $this->assertCount(1, $this->getJobs());

    $this->assertNoPhpErrors($this->processQueue());

    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_SUCCESS, $job->getState());
    $this->assertStringContainsString('Get Fits Technical Metadata successfully', $this->jobMessage($job));
    $fits = $this->storedFits($media->id());
    // The request carried the file as the "datafile" part, named after it.
    $this->assertSame('report.txt', $fits['fileinfo']['filename']);
    $this->assertSame((string) strlen($contents), $fits['fileinfo']['size']);
    $this->assertSame(md5($contents), $fits['fileinfo']['md5checksum']);
    $this->assertSame('1.6.0', $fits['@attributes']['version']);
    $this->assertSame('text/plain', $fits['identification']['identity']['@attributes']['mimetype']);
    // Storing the output didn't queue the media item again.
    $this->assertCount(1, $this->getJobs());
  }

  /**
   * File names with quotes and non-ASCII characters reach FITS unchanged.
   */
  public function testRemoteFileNames(): void {
    $this->setFitsConfig();
    $media = $this->createFileMedia("O'Brien & Sons – été.txt");
    $this->assertNoPhpErrors($this->processQueue());
    $this->assertSame("O'Brien & Sons – été.txt", $this->storedFits($media->id())['fileinfo']['filename']);
  }

  /**
   * An error status from FITS fails the job and keeps it for a retry.
   */
  public function testRemoteErrorStatus(): void {
    $this->setFitsConfig(['fits-server-url' => $this->fitsServiceUrl('error')]);
    $media = $this->createFileMedia('report.txt');

    $this->assertNoPhpErrors($this->processQueue());

    [$job] = $this->getJobs();
    // The retry settings from the configuration apply: the job is queued
    // again, 100 seconds later.
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertEquals(1, $job->getNumRetries());
    $this->assertGreaterThanOrEqual(\Drupal::time()->getCurrentTime() + 100, $job->getAvailableTime());
    $this->assertStringContainsString('500 Internal Server Error', $this->jobMessage($job));
    $this->assertNull($this->storedFits($media->id()));
  }

  /**
   * Once the retries are used up, the job fails for good.
   */
  public function testRetriesExhausted(): void {
    $this->setFitsConfig([
      'fits-server-url' => $this->fitsServiceUrl('error'),
      'aqj-max-retries' => 0,
    ]);
    $this->createFileMedia('report.txt');
    $this->assertNoPhpErrors($this->processQueue());
    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_FAILURE, $job->getState());
    $this->assertEquals(0, $job->getNumRetries());
  }

  /**
   * An empty or malformed FITS answer fails the job without PHP warnings.
   */
  public function testRemoteEmptyAndMalformedResponses(): void {
    foreach (['empty', 'malformed'] as $mode) {
      $this->setFitsConfig(['fits-server-url' => $this->fitsServiceUrl($mode)]);
      $media = $this->createFileMedia("$mode.txt");

      $this->assertNoPhpErrors($this->processQueue(), "PHP errors for the $mode answer:");

      $jobs = $this->getJobs();
      $job = end($jobs);
      $this->assertSame(Job::STATE_QUEUED, $job->getState(), $mode);
      $this->assertEquals(1, $job->getNumRetries(), $mode);
      $this->assertStringContainsString('Unable to generate technical metadata for file', $this->jobMessage($job), $mode);
      $this->assertNull($this->storedFits($media->id()), $mode);
    }
  }

  /**
   * A FITS service that can't be reached fails the job.
   */
  public function testRemoteUnreachable(): void {
    $this->setFitsConfig(['fits-server-url' => 'http://127.0.0.1:1/fits/examine']);
    $media = $this->createFileMedia('report.txt');
    $this->assertNoPhpErrors($this->processQueue());
    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertStringContainsString('Get Fits XML:', $this->jobMessage($job));
    $this->assertNull($this->storedFits($media->id()));
  }

  /**
   * A media item whose file is gone from disk fails without PHP warnings.
   */
  public function testRemoteMissingFile(): void {
    $this->setFitsConfig();
    $media = $this->createFileMedia('gone.txt');
    unlink('public://gone.txt');

    $this->assertNoPhpErrors($this->processQueue());

    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertStringContainsString('public://gone.txt', $this->jobMessage($job));
    $this->assertNull($this->storedFits($media->id()));
  }

  /**
   * The command line FITS gets the file's local path.
   */
  public function testLocalValidOutput(): void {
    $this->useRealPublicDirectory();
    $this->setFitsConfig([
      'fits-method' => 'local',
      'fits-server-url' => '',
      'fits-path' => $this->fitsCommand(),
    ]);
    $contents = "Local FITS.\n";
    $media = $this->createFileMedia('local.txt', $contents);

    $this->assertNoPhpErrors($this->processQueue());

    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_SUCCESS, $job->getState());
    $fits = $this->storedFits($media->id());
    $this->assertSame('local.txt', $fits['fileinfo']['filename']);
    $this->assertSame((string) strlen($contents), $fits['fileinfo']['size']);
  }

  /**
   * Quotes and non-ASCII characters in a file name reach the FITS command.
   */
  public function testLocalFileNameWithQuote(): void {
    $this->useRealPublicDirectory();
    $this->setFitsConfig([
      'fits-method' => 'local',
      'fits-server-url' => '',
      'fits-path' => $this->fitsCommand(),
    ]);
    $quote = $this->createFileMedia("O'Brien.txt");
    $unicode = $this->createFileMedia('été – தமிழ் "1".txt');

    $this->assertNoPhpErrors($this->processQueue());

    foreach ($this->getJobs() as $job) {
      $this->assertSame(Job::STATE_SUCCESS, $job->getState(), $this->jobMessage($job));
    }
    $this->assertSame("O'Brien.txt", $this->storedFits($quote->id())['fileinfo']['filename']);
    $this->assertSame('été – தமிழ் "1".txt', $this->storedFits($unicode->id())['fileinfo']['filename']);
  }

  /**
   * A file name can't run shell commands on the server.
   *
   * The path was put between single quotes in the command line, so a quote
   * in the name ended the argument. Editors choose the names of the files
   * they upload.
   */
  public function testLocalFileNameCannotRunCommands(): void {
    $directory = $this->useRealPublicDirectory();
    $this->setFitsConfig([
      'fits-method' => 'local',
      'fits-server-url' => '',
      'fits-path' => $this->fitsCommand(),
    ]);
    $name = "x'; touch fits-injected; echo '.txt";
    $media = $this->createFileMedia($name);

    $cwd = getcwd();
    chdir($directory);
    try {
      $errors = $this->processQueue();
    }
    finally {
      chdir($cwd);
    }

    $this->assertFileDoesNotExist($directory . '/fits-injected', 'The file name ran a shell command.');
    $this->assertNoPhpErrors($errors);
    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_SUCCESS, $job->getState(), $this->jobMessage($job));
    $this->assertSame($name, $this->storedFits($media->id())['fileinfo']['filename']);
  }

  /**
   * A FITS command that prints nothing fails the job.
   */
  public function testLocalNoOutput(): void {
    $this->useRealPublicDirectory();
    $this->setFitsConfig([
      'fits-method' => 'local',
      'fits-server-url' => '',
      'fits-path' => 'true',
    ]);
    $media = $this->createFileMedia('local.txt');
    $this->assertNoPhpErrors($this->processQueue());
    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertStringContainsString('Failed to get Fits Technical Metadata.', $this->jobMessage($job));
    $this->assertNull($this->storedFits($media->id()));
  }

  /**
   * A job for a media item that was deleted fails.
   */
  public function testDeletedMedia(): void {
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $media = $this->createFileMedia('report.txt');
    $mid = $media->id();
    $media->delete();
    $job = $this->enqueueFitsJob($mid);

    $this->assertNoPhpErrors($this->processQueue());

    $job = $this->reloadJob($job);
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertStringContainsString('Failed to get the media.', $this->jobMessage($job));
  }

  /**
   * A media item whose file entity was deleted fails.
   */
  public function testDeletedFile(): void {
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $media = $this->createFileMedia('report.txt');
    $media->get('field_media_file')->entity->delete();
    $job = $this->enqueueFitsJob($media);

    $this->assertNoPhpErrors($this->processQueue());

    $job = $this->reloadJob($job);
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertStringContainsString('Failed to get the file in the media.', $this->jobMessage($job));
  }

  /**
   * A media type without the FITS field is reported, not changed.
   */
  public function testMediaTypeWithoutFitsField(): void {
    $this->createMediaType('file', ['id' => 'archive', 'label' => 'Archive']);
    $this->setFitsConfig();
    $media = $this->createFileMedia('archive.txt', 'zip', 'archive');
    $changed = $media->getChangedTime();

    $this->assertNoPhpErrors($this->processQueue());

    [$job] = $this->getJobs();
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertSame("Media doesn't have JSON Fits field", $this->jobMessage($job));
    $this->assertSame($changed, Media::load($media->id())->getChangedTime());
  }

  /**
   * A media item whose source is not a file is reported.
   */
  public function testNonFileSource(): void {
    $this->enableModules(['media_test_source']);
    $this->createMediaType('test', ['id' => 'remote', 'label' => 'Remote']);
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $media = Media::create([
      'bundle' => 'remote',
      'name' => 'Remote',
      'field_media_test' => 'value',
    ]);
    $media->save();
    $job = $this->enqueueFitsJob($media);

    $this->assertNoPhpErrors($this->processQueue());

    $job = $this->reloadJob($job);
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertStringContainsString("Failed to get the media's source file.", $this->jobMessage($job));
  }

  /**
   * The PRONOM lookup finds a term of the pronom vocabulary by name.
   */
  public function testSearchPronom(): void {
    Term::create(['vid' => 'pronom', 'name' => 'fmt/43'])->save();
    $term = Term::create(['vid' => 'pronom', 'name' => 'x-fmt/111']);
    $term->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Term::create(['vid' => 'tags', 'name' => 'fmt/18'])->save();

    /** @var \Drupal\media_fits\Plugin\AdvancedQueue\JobType\MediaFitsJob $job_type */
    $job_type = $this->container->get('plugin.manager.advancedqueue_job_type')
      ->createInstance('media_fits_job');
    $this->assertEquals($term->id(), $job_type->searchPronom('x-fmt/111'));
    $this->assertSame(-1, $job_type->searchPronom('fmt/18'));
    $this->assertSame(-1, $job_type->searchPronom('fmt/999'));
    $this->assertSame(-1, $job_type->searchPronom(NULL));
  }

}
