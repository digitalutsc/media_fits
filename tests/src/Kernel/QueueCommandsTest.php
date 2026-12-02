<?php

namespace Drupal\Tests\media_fits\Kernel;

use Drupal\media_fits\Drush\Commands\QueueCommands;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests the media-fits:queue Drush command.
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class QueueCommandsTest extends MediaFitsKernelTestBase {

  /**
   * The messages logged by the command, as "level: message".
   *
   * @var \ArrayObject
   */
  protected $logged;

  /**
   * The command.
   *
   * @var \Drupal\media_fits\Drush\Commands\QueueCommands
   */
  protected $command;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!class_exists(DrushLoggerManager::class)) {
      $this->markTestSkipped('Drush is not installed.');
    }
    // No queueing on insert: only the command adds jobs.
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);

    $this->logged = new \ArrayObject();
    $logger = new DrushLoggerManager();
    $logger->add('test', new class($this->logged) extends AbstractLogger {

      /**
       * Constructs the logger.
       *
       * @param \ArrayObject $logged
       *   Where the messages go.
       */
      public function __construct(private \ArrayObject $logged) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->logged[] = $level . ': ' . preg_replace('/\s+/', ' ', (string) $message);
      }

    });
    $this->command = new QueueCommands();
    $this->command->setLogger($logger);
  }

  /**
   * Media IDs given with --mids are queued; unknown ones are skipped.
   */
  public function testQueueMids(): void {
    $first = $this->createFileMedia('first.txt');
    $second = $this->createFileMedia('second.txt');

    $errors = $this->collectPhpErrors(function () use ($first, $second) {
      $this->command->queueMediaJobs('fits', [
        'mids' => $first->id() . ', 999,' . $second->id(),
        'csv' => NULL,
      ]);
    });
    $this->assertNoPhpErrors($errors);

    $jobs = $this->getJobs();
    $this->assertEquals([$first->id(), $second->id()], array_map(fn ($job) => $job->getPayload()['mid'], $jobs));
    $this->assertEquals([
      'mid' => $first->id(),
      'media_name' => 'first.txt',
      'type' => 'media',
      'action' => 'extract_Fits',
      'max_tries' => 5,
      'retry_delay' => 100,
    ], $jobs[0]->getPayload());
    $this->assertContains('warning: Media with ID 999 not found. Skipping.', $this->logged->getArrayCopy());
    $this->assertContains('notice: Finished processing. Total queued jobs: 2.', $this->logged->getArrayCopy());
  }

  /**
   * Media IDs in a CSV file are queued, without the header row.
   */
  public function testQueueCsv(): void {
    $first = $this->createFileMedia('first.txt');
    $second = $this->createFileMedia('second.txt');
    $csv = 'public://media.csv';
    file_put_contents($csv, "mid,name\n{$first->id()},\"First, with a comma\"\n\n{$second->id()},second\n");

    $errors = $this->collectPhpErrors(function () use ($csv) {
      $this->command->queueMediaJobs('fits', ['csv' => $csv, 'mids' => NULL]);
    });
    $this->assertNoPhpErrors($errors);

    $this->assertEquals([$first->id(), $second->id()], array_map(fn ($job) => $job->getPayload()['mid'], $this->getJobs()));
  }

  /**
   * Errors: an unknown queue, no option.
   */
  public function testErrors(): void {
    $media = $this->createFileMedia('first.txt');

    $this->command->queueMediaJobs('missing', ['mids' => $media->id(), 'csv' => NULL]);
    $this->assertSame(['error: Unable to load advanced queue with ID missing.'], $this->logged->getArrayCopy());

    $this->logged->exchangeArray([]);
    $this->command->queueMediaJobs('fits', ['mids' => NULL, 'csv' => NULL]);
    $this->assertSame(['error: Please provide either the --csv or --mids option.'], $this->logged->getArrayCopy());

    $this->assertCount(0, $this->getJobs());
  }

}
