<?php

/**
 * @file
 * Post update functions for Fits for media.
 */

/**
 * Store the FITS settings with the types of the new config schema.
 */
function media_fits_post_update_settings_schema_types() {
  // Settings saved before the module had a schema store the retry settings
  // as strings, and the install left an empty "media_fits" key. Saving casts
  // each setting to its schema type.
  $config = \Drupal::configFactory()->getEditable('media_fits.fitsconfig');
  if ($config->isNew()) {
    return;
  }
  $config->clear('media_fits')->save();
}
