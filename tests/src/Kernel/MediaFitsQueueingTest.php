<?php

namespace Drupal\Tests\media_fits\Kernel;

use Drupal\advancedqueue\Entity\Queue;
use Drupal\context\Entity\Context;
use Drupal\Core\Form\FormState;
use Drupal\system\Entity\Action;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests when media items are queued for FITS: the insert hook and the action.
 *
 * @group media_fits
 */
#[RunTestsInSeparateProcesses]
class MediaFitsQueueingTest extends MediaFitsKernelTestBase {

  /**
   * A new media item is queued once, with the configured retry settings.
   */
  public function testInsertQueuesJob(): void {
    $this->setFitsConfig(['aqj-max-retries' => 3, 'aqj-retry_delay' => 60]);
    $media = $this->createFileMedia('report.txt');

    $jobs = $this->getJobs();
    $this->assertCount(1, $jobs);
    $this->assertSame('media_fits_job', $jobs[0]->getType());
    $this->assertSame([
      'mid' => $media->id(),
      'media_name' => 'report.txt',
      'type' => 'media',
      'action' => 'extract_Fits',
      'max_tries' => 3,
      'retry_delay' => 60,
    ], $jobs[0]->getPayload());

    // Saving the media item again doesn't queue it again.
    $media->setName('Renamed')->save();
    $this->assertCount(1, $this->getJobs());
  }

  /**
   * Nothing is queued while the module is not configured.
   */
  public function testInsertWithoutConfiguration(): void {
    // As installed: the settings form was never saved.
    $this->createFileMedia('report.txt');
    // Saved with the queue left at "-- Select --".
    $this->setFitsConfig(['fits-advancedqueue_id' => '0']);
    $this->createFileMedia('report2.txt');
    // Extraction on upload switched off.
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $this->createFileMedia('report3.txt');
    $this->assertSame(0, (int) $this->container->get('database')
      ->query('SELECT COUNT(*) FROM {advancedqueue}')->fetchField());
  }

  /**
   * A configured queue that no longer exists doesn't break media saving.
   */
  public function testInsertWithDeletedQueue(): void {
    $this->setFitsConfig(['fits-advancedqueue_id' => 'deleted_queue']);
    $media = $this->createFileMedia('report.txt');
    $this->assertFalse($media->isNew());
    $this->assertSame(0, (int) $this->container->get('database')
      ->query('SELECT COUNT(*) FROM {advancedqueue}')->fetchField());
  }

  /**
   * The "Fits on media" context decides whether media items are queued.
   */
  public function testContext(): void {
    $this->setFitsConfig();
    $context = Context::load('media_fits');
    $this->assertNotNull($context);

    // Disabled context: nothing is queued.
    $context->set('disabled', TRUE)->save();
    $this->createFileMedia('disabled.txt');
    $this->assertCount(0, $this->getJobs());

    // A condition on the media type, as sites can add in the Context UI.
    $context->set('disabled', FALSE);
    $context->addCondition([
      'id' => 'entity_bundle:media',
      'bundles' => ['image' => 'image'],
      'negate' => FALSE,
      'context_mapping' => ['media' => '@media_fits.media_route_context_provider:media'],
    ]);
    $context->save();
    $this->createFileMedia('document.txt');
    $this->assertCount(0, $this->getJobs());

    $this->createMediaType('file', ['id' => 'image', 'label' => 'Image']);
    $media = $this->createFileMedia('image.txt', 'x', 'image');
    $jobs = $this->getJobs();
    $this->assertCount(1, $jobs);
    $this->assertEquals($media->id(), $jobs[0]->getPayload()['mid']);
  }

  /**
   * The action queues the media items it runs on.
   */
  public function testAction(): void {
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $first = $this->createFileMedia('first.txt');
    $second = $this->createFileMedia('second.txt');
    $this->assertCount(0, $this->getJobs());

    $action = Action::load('media_fits_action');
    $this->assertSame('media', $action->getType());
    $action->execute([$first, $second]);

    $mids = array_map(fn ($job) => $job->getPayload()['mid'], $this->getJobs());
    $this->assertEquals([$first->id(), $second->id()], $mids);
  }

  /**
   * The action is available to users who may edit the media item.
   */
  public function testActionAccess(): void {
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $media = $this->createFileMedia('report.txt');
    $action = Action::load('media_fits_action');

    $admin = $this->createUser(['administer media']);
    $editor = $this->createUser(['view media', 'edit any document media']);
    $updater = $this->createUser(['view media', 'update any media']);
    $viewer = $this->createUser(['view media']);
    $this->assertTrue($action->getPlugin()->access($media, $admin));
    $this->assertTrue($action->getPlugin()->access($media, $editor));
    $this->assertTrue($action->getPlugin()->access($media, $updater));
    $this->assertFalse($action->getPlugin()->access($media, $viewer));
    $this->assertTrue($action->getPlugin()->access($media, $editor, TRUE)->isAllowed());
  }

  /**
   * The context reaction runs the action set in its configuration.
   */
  public function testReaction(): void {
    $this->setFitsConfig(['fits-extract-ingesting' => 0]);
    $media = $this->createFileMedia('report.txt');
    $manager = $this->container->get('plugin.manager.context_reaction');

    /** @var \Drupal\media_fits\Plugin\ContextReaction\MediaFitsReaction $reaction */
    $reaction = $manager->createInstance('media_fits_reaction', ['actions' => 'media_fits_action']);
    $this->assertSame('Perform a pre-configured action.', (string) $reaction->summary());
    $reaction->execute($media);
    $this->assertCount(1, $this->getJobs());

    // An action that doesn't exist (any more) does nothing.
    $reaction = $manager->createInstance('media_fits_reaction', ['actions' => 'missing']);
    $reaction->execute($media);
    $this->assertCount(1, $this->getJobs());
  }

  /**
   * The reaction's form offers the FITS action and saves the choice.
   */
  public function testReactionForm(): void {
    $manager = $this->container->get('plugin.manager.context_reaction');
    $reaction = $manager->createInstance('media_fits_reaction', ['actions' => 'media_fits_action']);
    $form_state = new FormState();
    $form = $reaction->buildConfigurationForm([], $form_state);
    $this->assertSame([
      'Media' => ['media_fits_action' => 'FITS - Generate and Extract Technical metadata for Media'],
    ], $form['actions']['#options']);
    $this->assertSame('media_fits_action', $form['actions']['#default_value']);

    $form_state->setValue('actions', 'media_fits_action');
    $reaction->submitConfigurationForm($form, $form_state);
    $this->assertSame([
      'id' => 'media_fits_reaction',
      'actions' => 'media_fits_action',
      'saved' => FALSE,
    ], $reaction->getConfiguration());

    // Without the action (deleted on the site), the form still builds.
    Action::load('media_fits_action')->delete();
    $errors = $this->collectPhpErrors(function () use ($manager, &$form) {
      $reaction = $manager->createInstance('media_fits_reaction', []);
      $form = $reaction->buildConfigurationForm([], new FormState());
    });
    $this->assertNoPhpErrors($errors);
    $this->assertSame([], $form['actions']['#options']);
  }

  /**
   * The queue used is the configured one.
   */
  public function testOtherQueue(): void {
    Queue::create([
      'id' => 'fits_new',
      'label' => 'FITS (new)',
      'backend' => 'database',
      'processor' => 'cron',
      'processing_time' => 90,
    ])->save();
    $this->setFitsConfig(['fits-advancedqueue_id' => 'fits_new']);
    $this->createFileMedia('report.txt');
    $this->assertCount(0, $this->getJobs());
    $this->assertCount(1, $this->getJobs('fits_new'));
  }

}
