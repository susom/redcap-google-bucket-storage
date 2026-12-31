<?php

namespace Stanford\GoogleStorage;
/** @var \Stanford\GoogleStorage\GoogleStorage $module */

// No-login page (surveys use it). The signed page token is the access control: see UploadGuard.php.
header('Content-Type: application/json; charset=utf-8');
$jsonFlags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS;
try {
    $module->authorizeUploadRequest(true);
    echo json_encode($module->saveRecord(), $jsonFlags);
} catch (UploadAccessException $e) {
    http_response_code(403);
    echo json_encode(array('status' => 'error', 'message' => $e->getMessage()), $jsonFlags);
} catch (\Throwable $e) {
    $module->emError($e->getMessage());
    http_response_code(500);
    echo json_encode(array('status' => 'error', 'message' => 'The request could not be completed. Please try again.'), $jsonFlags);
}
