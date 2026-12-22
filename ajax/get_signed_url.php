<?php

namespace Stanford\GoogleStorage;
/** @var \Stanford\GoogleStorage\GoogleStorage $module */

// No-login page (surveys use it). The signed page token is the access control: see UploadGuard.php.
try {
    $action = $_POST['action'] ?? '';
    if ($action === 'upload') {
        $context = $module->authorizeUploadRequest(true);
        $fieldName = $module->requireUploadField($_POST['field_name'] ?? null);
        $contentType = $module::safeContentType($_POST['content_type'] ?? '');
        $fileName = $module::uniqueFileName($_POST['file_name'] ?? '');
        $prefix = $module->getFieldBucketPrefix($fieldName);
        $path = $module->buildUploadPath($prefix, $fieldName, $fileName, $context['r'], $context['e'], $context['i']);
        $url = $module->getGoogleStorageSignedUploadUrl($module->getBucket($fieldName), $path, $contentType);
        $module->registerTemporaryUpload($fieldName, $path);
        \REDCap::logEvent(($context['s'] ? '[survey-respondent]' : USERID) . " generated Upload signed URL for $path", '', null, $context['r'], $context['e']);
        echo htmlentities(json_encode(array('status' => 'success', 'url' => $url, 'path' => $path, 'content_type' => $contentType, 'ticket' => $module->makeUploadTicket($fieldName, $path)), JSON_THROW_ON_ERROR), ENT_QUOTES);
    } elseif ($action === 'download') {
        $context = $module->authorizeUploadRequest(false);
        if ($module->isLinksDisabled()) {
            throw new UploadAccessException('Downloads are turned off here.');
        }
        $fieldName = $module->requireUploadField($_POST['field_name'] ?? null);
        $path = $module->requireReadablePath($fieldName, $_POST['file_name'] ?? null, $_POST['ticket'] ?? null);
        $link = $module->getGoogleStorageSignedUrl($module->getBucket($fieldName), $path);
        \REDCap::logEvent(($context['s'] ? '[survey-respondent]' : USERID) . " generated Download signed URL for $path", '', null, $context['r'], $context['e']);
        echo htmlentities(json_encode(array('status' => 'success', 'link' => $link), JSON_THROW_ON_ERROR), ENT_QUOTES);
    } else {
        throw new UploadAccessException('Unknown action.');
    }
} catch (UploadAccessException $e) {
    http_response_code(403);
    echo htmlentities(json_encode(array('status' => 'error', 'message' => $e->getMessage()), JSON_THROW_ON_ERROR), ENT_QUOTES);
} catch (\Throwable $e) {
    $module->emError($e->getMessage());
    http_response_code(500);
    echo htmlentities(json_encode(array('status' => 'error', 'message' => 'The request could not be completed. Please try again.'), JSON_THROW_ON_ERROR), ENT_QUOTES);
}
