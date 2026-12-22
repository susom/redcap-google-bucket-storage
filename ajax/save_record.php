<?php

namespace Stanford\GoogleStorage;
/** @var \Stanford\GoogleStorage\GoogleStorage $module */

// No-login page (surveys use it). The signed page token is the access control: see UploadGuard.php.
try {
    $module->authorizeUploadRequest(true);
    echo htmlentities(json_encode($module->saveRecord(), JSON_THROW_ON_ERROR), ENT_QUOTES);
} catch (UploadAccessException $e) {
    http_response_code(403);
    echo htmlentities(json_encode(array('status' => 'error', 'message' => $e->getMessage()), JSON_THROW_ON_ERROR), ENT_QUOTES);
} catch (\Throwable $e) {
    $module->emError($e->getMessage());
    http_response_code(500);
    echo htmlentities(json_encode(array('status' => 'error', 'message' => 'The request could not be completed. Please try again.'), JSON_THROW_ON_ERROR), ENT_QUOTES);
}
