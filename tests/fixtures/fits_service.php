<?php

/**
 * @file
 * A stand-in for the FITS web service, used by the media_fits tests.
 *
 * It answers like FITS' /fits/examine: a multipart POST with the file in the
 * "datafile" part. The "mode" query parameter selects the answer:
 * - valid: FITS XML describing the uploaded part (name, size, MD5).
 * - empty: a 200 response with an empty body.
 * - malformed: a 200 response with truncated XML.
 * - error: a 500 response, as FITS gives when it fails on a file.
 * Nothing is stored; the upload is only measured.
 */

header('Content-Type: text/xml; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  exit;
}
// This script runs outside Drupal: there is no request stack.
// phpcs:ignore DrupalPractice.Variables.GetRequestData.SuperglobalAccessedWithVar
$upload = $_FILES['datafile'] ?? NULL;
if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
  http_response_code(400);
  echo 'No datafile part.';
  exit;
}

// phpcs:ignore DrupalPractice.Variables.GetRequestData.SuperglobalAccessedWithVar
switch ($_GET['mode'] ?? 'valid') {
  case 'empty':
    exit;

  case 'malformed':
    echo '<?xml version="1.0" encoding="UTF-8"?><fits><identification>';
    exit;

  case 'error':
    http_response_code(500);
    echo 'FITS could not examine the file.';
    exit;
}

$name = htmlspecialchars($upload['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
$size = filesize($upload['tmp_name']);
$md5 = md5_file($upload['tmp_name']);
echo <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<fits xmlns="http://hul.harvard.edu/ois/xml/ns/fits/fits_output" version="1.6.0">
  <identification>
    <identity format="Plain text" mimetype="text/plain" toolname="FITS" toolversion="1.6.0">
      <tool toolname="Droid" toolversion="6.7.0"/>
      <externalIdentifier toolname="Droid" toolversion="6.7.0" type="puid">x-fmt/111</externalIdentifier>
    </identity>
  </identification>
  <fileinfo>
    <filename>$name</filename>
    <size>$size</size>
    <md5checksum>$md5</md5checksum>
  </fileinfo>
</fits>
XML;
