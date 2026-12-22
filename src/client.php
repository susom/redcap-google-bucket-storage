<?php
namespace Stanford\GoogleStorage;
/** @var \Stanford\GoogleStorage\GoogleStorage $this */

$this->emLog('inside src/client.php');
?>
<!-- Warning dialog -->
<div id="upload-dialog" style="top: 10% !important; display: none"
     title="Upload Complete">File <strong id="uploaded-file-name"></strong> uploaded successfully
</div>
<!-- END Warning dialog -->

<script src="<?php echo $this->getUrl('assets/js/client.js') ?>"></script>
<script>
    <?php
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    // Surveys have no REDCap login, so they use the no-login URL; forms use the normal one. Both need the token.
    $settings = [
        'fields' => $this->getUploadFields($this->uploadContext['f']),
        'downloadLinks' => (object)$this->getDownloadLinks(),
        'getSignedURLAjax' => $this->getUrl('ajax/get_signed_url.php', $this->isSurvey(), $this->isSurvey()),
        'saveRecordURLAjax' => $this->getUrl('ajax/save_record.php', $this->isSurvey(), $this->isSurvey()),
        'uploadToken' => $this->makeUploadToken($this->uploadContext),
        'canUpload' => $this->isSurvey() || $this->userMayUpload($this->uploadContext['f']),
        'isSurvey' => $this->isSurvey(),
        'isAutoSaveDisabled' => $this->isAutoSaveDisabled(),
        'isLinkDisabled' => $this->isLinksDisabled(),
    ];
    ?>
    Object.assign(GoogleStorageModule.Client, <?php echo json_encode($settings, $flags) ?>);
    window.addEventListener("load",
        function () {
            setTimeout(function () {
                GoogleStorageModule.Client.init();
            }, 100)
        }
        , true);
</script>