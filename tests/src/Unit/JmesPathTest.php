<?php

namespace Drupal\Tests\media_fits\Unit;

use Drupal\media_fits\Plugin\AdvancedQueue\JobType\MediaFitsJob;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the JMESPath helpers of the FITS job.
 *
 * Field descriptions name the FITS values to copy as [{jmespath}].
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class JmesPathTest extends UnitTestCase {

  /**
   * FITS output, decoded as the job stores it.
   *
   * @var array
   */
  protected $fits = [
    'identification' => [
      'identity' => [
        '@attributes' => ['format' => 'Plain text', 'mimetype' => 'text/plain'],
      ],
    ],
    'fileinfo' => ['filename' => 'report.txt', 'size' => '28'],
    'metadata' => ['text' => ['charset' => 'US-ASCII']],
  ];

  /**
   * The job type.
   *
   * @var \Drupal\media_fits\Plugin\AdvancedQueue\JobType\MediaFitsJob
   */
  protected $jobType;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->jobType = new MediaFitsJob([], 'media_fits_job', []);
  }

  /**
   * The paths are read from a field description.
   */
  public function testGetJmespath(): void {
    $this->assertSame('fileinfo.size', $this->jobType->getJmespath('File size [{fileinfo.size}]'));
    $this->assertSame(
      ['fileinfo.filename', 'identification.identity."@attributes".mimetype'],
      $this->jobType->getJmespath('[{fileinfo.filename}] or [{identification.identity."@attributes".mimetype}]')
    );
    $this->assertSame('', $this->jobType->getJmespath('No path here'));
    $this->assertSame('', $this->jobType->getJmespath(''));
  }

  /**
   * A path finds its value; for several paths, the first non-empty one wins.
   */
  public function testJmesPathSearch(): void {
    $this->assertSame('28', $this->jobType->jmesPathSearch('fileinfo.size', $this->fits));
    $this->assertSame('text/plain', $this->jobType->jmesPathSearch('identification.identity."@attributes".mimetype', $this->fits));
    $this->assertNull($this->jobType->jmesPathSearch('fileinfo.missing', $this->fits));
    $this->assertSame('US-ASCII', $this->jobType->jmesPathSearch([
      'fileinfo.missing',
      'metadata.text.charset',
      'fileinfo.filename',
    ], $this->fits));
    $this->assertNull($this->jobType->jmesPathSearch(['a.b', 'c.d'], $this->fits));
    $this->assertSame('', $this->jobType->jmesPathSearch([], $this->fits));
  }

}
