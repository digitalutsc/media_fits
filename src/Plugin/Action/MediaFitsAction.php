<?php

namespace Drupal\media_fits\Plugin\Action;

use Drupal\Core\Action\ActionBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\advancedqueue\Entity\Queue;
use Drupal\advancedqueue\Job;

/**
 * Provides a 'MediaFitsAction' action.
 *
 * @Action(
 *  id = "media_fits_action",
 *  label = @Translation("FITS - Generate and Extract Technical metadata for Media"),
 *  type = "media",
 *  category = @Translation("Custom")
 * )
 */
class MediaFitsAction extends ActionBase {

  /**
   * Implements access()
   */
  public function access($media, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    /** @var \Drupal\file\MediaInterface $file */
    $access = $media->access('update', $account, TRUE);
    return $return_as_object ? $access : $access->isAllowed();
  }

  /**
   * Implements execute().
   */
  public function execute($media = NULL) {
    /** @var \Drupal\media\Entity\Media $media */
    $config = \Drupal::config('media_fits.fitsconfig');
    // Create a job and add to Advanced Queue.
    $payload = [
      'mid' => $media->id(),
      'media_name' => $media->getName(),
      'type' => $media->getEntityTypeId(),
      'action' => "extract_Fits",
      'max_tries' => $config->get("aqj-max-retries"),
      'retry_delay' => $config->get("aqj-retry_delay"),
    ];

    $job = Job::create('media_fits_job', $payload);
    if ($job instanceof Job) {
      $q = Queue::load($config->get("fits-advancedqueue_id"));
      if (!$q) {
        // A queue deleted after it was chosen in the settings.
        \Drupal::logger('media_fits')->error('The FITS queue %queue does not exist: %media was not queued for FITS.', [
          '%queue' => $config->get("fits-advancedqueue_id"),
          '%media' => $media->getName(),
        ]);
        return;
      }
      $q->enqueueJob($job);
    }
  }

}
