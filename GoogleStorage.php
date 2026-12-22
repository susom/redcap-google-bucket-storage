<?php

namespace Stanford\GoogleStorage;

require_once "emLoggerTrait.php";
require_once "UploadGuard.php";
#require __DIR__ . '/vendor/autoload.php';

# Imports the Google Cloud client library
use Google\Cloud\Storage\StorageClient;
use Google\Cloud\Storage\Bucket;
use function Amp\Iterator\filter;

# test commit

/**
 * Class GoogleStorage
 * @package Stanford\GoogleStorage
 * @property \Google\Cloud\Storage\StorageClient $client
 * @property \Google\Cloud\Storage\Bucket[] $buckets
 * @property array $instances
 * @property array $fields
 * @property array $record
 * @property array $downloadLinks
 * @property array $bucketPrefix
 * @property array $filesPath
 * @property \Project $project
 * @property string $recordId
 * @property int $eventId
 * @property int $instanceId
 * @property bool $linksDisabled
 * @property bool $isSurvey
 * @property bool $autoSaveDisabled
 */
class GoogleStorage extends \ExternalModules\AbstractExternalModule
{

    use emLoggerTrait;
    use UploadGuard;


    /**
     * @var \Google\Cloud\Storage\StorageClient
     */
    private $client;

    /**
     * @var \Google\Cloud\Storage\Bucket[]
     */
    private $buckets;

    /**
     * @var array
     */
    private $instances;

    private $project;

    private $fields;

    private $recordId;

    private $eventId;

    private $instanceId;

    private $record;

    private $downloadLinks;

    private $bucketPrefix;

    private $filesPath;

    private $linksDisabled;

    private $isSurvey;

    private $autoSaveDisabled;


    /**
     * @param string $path
     */
    public function includeFile($path)
    {
        include_once $path;
    }

    private function prepareGoogleStorageFields()
    {
        $fields = array();
        $re = '/^@GOOGLE-STORAGE=/m';
        foreach ($this->getProject()->metadata as $name => $field) {
            preg_match_all($re, $field['misc'], $matches, PREG_SET_ORDER, 0);
            if (!empty($matches)) {
                $fields[$name] = str_replace('@GOOGLE-STORAGE=', '', $field['misc']);
            }
            unset($matches);
        }
        $this->setFields($fields);
    }

    public function getFieldInstrument($field)
    {
        foreach ($this->getProject()->forms as $name => $form) {
            if (array_key_exists($field, $form['fields'])) {
                return $name;
            }
        }
    }


    /**
     * Save uploaded files to the field they were uploaded for. Call authorizeUploadRequest() first.
     */
    public function saveRecord()
    {
        if ($this->isAutoSaveDisabled()) {
            throw new UploadAccessException('Auto-save is turned off. Submit the form to save the file.');
        }
        $field = $this->requireUploadField($_POST['field_name'] ?? null);
        $path = $this->requireTicketedPath($field);
        $value = $this->appendUploadedPath($field, $path);
        $this->prepareDownloadLinks();
        $this->uploadLogFile($this->uploadActor(), $this->uploadContext['r'], $this->uploadContext['e'], $field, $path);
        return array('status' => 'success', 'links' => $this->getDownloadLinks(), 'value' => $value);
    }

    private function prepareLogPath($path)
    {
        $lofFile = date('Y-m-d') . '.log';
        $path = $this->getFullPrefix($path) . $lofFile;
        return $path;
    }

    private function getFullPrefix($path)
    {
        return substr($path, 0, strrpos($path, '/') + 1);
    }

    private function uploadLogFile($userId, $recordId, $eventId, $field, $path)
    {
        $logPath = $this->prepareLogPath($path);
        $signedURL = $this->getGoogleStorageSignedUrl($this->getBucket($field), $logPath);
        $uploadURL = $this->getGoogleStorageSignedUploadUrl($this->getBucket($field), $logPath, 'text/plain');
        $content = file_get_contents($signedURL);
        if ($content == false) {
            $content = "user_id,record_id,event_name,field,path,created_at\n";
        }
        $eventName = $this->getProject()->getUniqueEventNames($eventId);
        $content .= "$userId,$recordId,$eventName,$field,$path," . time() . "\n";

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $uploadURL);
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        curl_setopt($curl, CURLOPT_HTTPHEADER, array('Content-Type: text/plain'));
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "PUT");
        curl_setopt($curl, CURLOPT_POSTFIELDS, $content);
        if ($response = curl_exec($curl) === false) {
            throw new \LogicException(curl_error($curl));
        }
        curl_close($curl);
    }

    public function redcap_data_entry_form_top($project_id, $record, $instrument, $event_id, $group_id = null, $repeat_instance = 1)
    {
        // REDCap passes null until the record is first saved; the page has already checked access to this id.
        $recordId = (string)$record !== '' ? $record : ($_GET['id'] ?? '');
        $this->renderUploadClient($recordId, $instrument, $event_id, $repeat_instance, false);
    }

    public function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id = null, $survey_hash = null, $response_id = null, $repeat_instance = 1)
    {
        try {
            $recordId = $this->getSurveyRecord($record, $survey_hash);
        } catch (\Throwable $e) {
            $this->emError($e->getMessage());
            return;
        }
        $this->renderUploadClient($recordId, $instrument, $event_id, $repeat_instance, true);
    }

    /**
     * Print the upload script with a signed token for the record REDCap opened. See UploadGuard.php.
     */
    private function renderUploadClient($recordId, $instrument, $eventId, $instanceId, $isSurvey)
    {
        try {
            if (empty($this->getUploadFields($instrument))) {
                return;
            }
            // New respondent on the public survey link: auto-save needs a reserved record id. Without auto-save the
            // upload only needs its own folder, so don't use up record numbers.
            $isNew = $isSurvey && $recordId === null;
            if ($isNew) {
                $recordId = $this->isAutoSaveDisabled()
                    ? 'new-' . bin2hex(random_bytes(8))
                    : \REDCap::reserveNewRecordId($this->getProjectId());
            }
            if ((string)$recordId === '') {
                return;
            }
            $this->setIsSurvey($isSurvey);
            $this->setRecordId((string)$recordId);
            $this->setEventId((int)$eventId);
            $this->setInstanceId(max(1, (int)$instanceId));
            $this->uploadContext = [
                'r' => (string)$recordId, 'e' => (int)$eventId, 'f' => $instrument, 'i' => max(1, (int)$instanceId),
                's' => $isSurvey ? 1 : 0, 'n' => $isNew ? 1 : 0, 'u' => $isSurvey ? '' : USERID,
            ];
            $this->prepareDownloadLinks();
            $this->includeFile("src/client.php");
        } catch (\Throwable $e) {
            // Never break the form or survey page.
            $this->emError($e->getMessage());
        }
    }

    /**
     * get list of all files under specific prefix
     * @param \Google\Cloud\Storage\Bucket $bucket
     * @param string $prefix
     * @return array
     */
    private function getPrefixObjects($bucket, $prefix)
    {
        $files = array();
        $objects = $bucket->objects(array('prefix' => $prefix));
        foreach ($objects as $object) {
            $re = '/[0-9]{4}-[0-9]{2}-[0-9]{2}.log/m';

            preg_match_all($re, $object->name(), $matches, PREG_SET_ORDER, 0);

            if (!empty($matches)) {
                continue;
            }
            $files[] = $object->name();
        }
        return $files;
    }

    /**
     * Files to list on the page: stored in the field, belonging to this record, and still in the bucket.
     */
    public function prepareDownloadLinks()
    {
        $links = array();
        $fields = $this->getUploadFields($this->uploadContext['f']);
        $stored = $this->getStoredPathsOf(array_keys($fields));
        foreach ($fields as $field => $bucketName) {
            $bucket = $this->getBucket($field);
            if (is_null($bucket)) {
                $this->emDebug("Bucket is null for $field");
                continue;
            }
            $listed = array();
            foreach ($stored[$field] as $path) {
                if (!$this->pathBelongsToContext($field, $path)) {
                    continue;
                }
                $prefix = $this->getFullPrefix($path);
                if (!isset($listed[$prefix])) {
                    $listed[$prefix] = $this->getPrefixObjects($bucket, $prefix);
                }
                if (in_array($path, $listed[$prefix], true)) {
                    $links[$field][$path] = '';
                }
            }
        }
        $this->setDownloadLinks($links);
    }

    /**
     * The project uses its own service account and buckets. Staff may open files stored before the configured prefix
     * was changed; survey respondents only files under the current one.
     */
    private function isConfiguredPrefix($field, $prefix)
    {
        return empty($this->uploadContext['s']) || $prefix === (string)$this->getFieldBucketPrefix($field);
    }

    public function buildUploadPath($prefix, $fieldName, $fileName, $recordId, $eventId, $instanceId)
    {
        $prefix = $prefix != '' ? $prefix . '/' : '';

        if ($this->getProject()->longitudinal) {
            return $prefix . $recordId . '/' . $fieldName . '/' . $this->getUploadEventName($eventId) . '/' . $instanceId . '/' . $fileName;
        }
        if (!empty($this->getProject()->RepeatingFormsEvents)) {
            return $prefix . $recordId . '/' . $fieldName . '/' . $instanceId . '/' . $fileName;
        }

        return $prefix . $recordId . '/' . $fieldName . '/' . $fileName;
    }

    /**
     * @param \Google\Cloud\Storage\Bucket $bucket
     * @param string $objectName
     * @param int $duration
     * @return string
     * @throws \Exception
     */
    public function getGoogleStorageSignedUrl($bucket, $objectName, $duration = 50)
    {
        $url = $bucket->object($objectName)->signedUrl(new \DateTime('+ ' . $duration . ' seconds'),
            [
                'version' => 'v4',
            ]);
        return $url;
    }

    /**
     * @param \Google\Cloud\Storage\Bucket $bucket
     * @param string $objectName
     * @param int $duration
     * @return string
     * @throws \Exception
     */
    public function getGoogleStorageSignedUploadUrl($bucket, $objectName, $contentType = 'text/plain', $duration = 3600)
    {
        if (!$bucket) {
            throw new \Exception("Bucket is empty");
        }
        $url = $bucket->object($objectName)->signedUrl(new \DateTime('+ ' . $duration . ' seconds'),
            [
                'method' => 'PUT',
                'contentType' => $contentType,
                'version' => 'v4',
            ]);
        return $url;
    }

    /**
     * @return \Google\Cloud\Storage\StorageClient
     */
    public function getClient()
    {
        if (!$this->client) {
            $this->setClient(new StorageClient(['keyFile' => json_decode($this->getProjectSetting('google-api-token'), true), 'projectId' => $this->getProjectSetting('google-project-id')]));
        }
        return $this->client;
    }

    /**
     * @param \Google\Cloud\Storage\StorageClient $client
     */
    public function setClient(StorageClient $client)
    {
        $this->client = $client;
    }

    /**
     * @param string $fieldName
     * @return \Google\Cloud\Storage\Bucket
     */
    public function getBucket($fieldName)
    {
        $bucketName = $this->getFields()[$fieldName];
        return $this->getBuckets()[$bucketName];
    }

    /**
     * @param string $fieldName
     * @return string
     */
    public function getFieldBucketPrefix($fieldName)
    {
        $bucketName = $this->getFields()[$fieldName];
        return $this->getBucketPrefix()[$bucketName];
    }

    /**
     * @return Bucket[]
     */
    public function getBuckets()
    {
        if (!$this->buckets) {
            $this->setBuckets();
        }
        return $this->buckets;
    }

    /**
     * @param Bucket[] $buckets
     */
    public function setBuckets()
    {
        $buckets = array();
        if (!empty($this->getInstances())) {

            foreach ($this->getInstances() as $instance) {
                $buckets[$instance['google-storage-bucket']] = $this->getClient()->bucket($instance['google-storage-bucket']);
            }
        }
        $this->buckets = $buckets;
    }


    /**
     * @return array
     */
    public function getInstances()
    {
        if (!$this->instances && isset($_GET['pid']) && $this->getProjectSetting('google-api-token') != '' && $this->getProjectSetting('google-project-id') != '') {
            $this->setInstances();
        }
        return $this->instances;
    }

    /**
     */
    public function setInstances()
    {
        $this->instances = $this->getSubSettings('instance', $this->getProjectId());
    }

    /**
     * @return \Project
     */
    public function getProject()
    {
        if (!$this->project) {
            global $Proj;
            $this->setProject($Proj);
        }
        return $this->project;
    }

    /**
     * @param \Project $project
     */
    public function setProject(\Project $project)
    {
        $this->project = $project;
    }

    /**
     * @return array
     */
    public function getFields()
    {
        if (!$this->fields) {
            $this->prepareGoogleStorageFields();
        }
        return $this->fields;
    }

    /**
     * @param array $fields
     */
    public function setFields($fields)
    {
        $this->fields = $fields;
    }

    /**
     * @return string
     */
    public function getRecordId()
    {
        return $this->recordId;
    }

    /**
     * @return string
     */
    public function setRecordId()
    {
        $temp = func_get_args();
        $recordId = $temp[0];
        $this->recordId = $recordId;
    }

    /**
     * @param string $recordId
     */
    public function send($removeDisplayName = false, $recipientIsSurveyParticipant = null, $enforceProtectedEmail = false, $emailCategory = null, $lang_id = null)
    {
        $this->recordId = $recordId;
    }

    /**
     * @return int
     */
    public function getEventId()
    {
        return $this->eventId;
    }

    /**
     * @param int $eventId
     */
    public function setEventId($eventId)
    {
        $this->eventId = $eventId;
    }

    /**
     * @return int
     */
    public function getInstanceId()
    {
        return $this->instanceId;
    }

    /**
     * @param int $instanceId
     */
    public function setInstanceId($instanceId)
    {
        $this->instanceId = $instanceId;
    }

    /**
     * @return array
     */
    public function getRecord()
    {
        return $this->record;
    }

    /**
     * @param array $record
     */
    public function setRecord($recordId)
    {
        $param = array(
            'project_id' => $this->getProjectId(),
            'return_format' => 'array',
            'events' => $this->getEventId(),
            'records' => [$recordId]
        );
        $data = array();
        $record = \REDCap::getData($param);
        $this->record = $record;
    }

    /**
     * @return array
     */
    public function getDownloadLinks()
    {
        return $this->downloadLinks;
    }

    /**
     * @param array $downloadLinks
     */
    public function setDownloadLinks($downloadLinks)
    {
        $this->downloadLinks = $downloadLinks;
    }

    /**
     * @return array
     */
    public function getBucketPrefix(): array
    {
        if (!$this->bucketPrefix) {
            $this->setBucketPrefix();
        }
        return $this->bucketPrefix;
    }

    /**
     * @param array $bucketPrefix
     */
    public function setBucketPrefix(): void
    {
        $prefix = array();
        if (!empty($this->getInstances())) {

            foreach ($this->getInstances() as $instance) {
                $prefix[$instance['google-storage-bucket']] = $instance['google-storage-bucket-prefix'];
            }
        }
        $this->bucketPrefix = $prefix;
    }

    /**
     * @return array
     */
    public function getFilesPath()
    {
        return $this->filesPath;
    }

    /**
     * @param array $filesPath
     */
    public function setFilesPath(array $filesPath): void
    {
        $this->filesPath = $filesPath;
    }

    /**
     * @return bool
     */
    public function isLinksDisabled(): bool
    {
        if (!is_null($this->getProjectSetting('disable-file-link'))) {
            return $this->getProjectSetting('disable-file-link');
        } else {
            return false;
        }
    }


    /**
     * @return bool
     */
    public function isSurvey(): bool
    {
        return $this->isSurvey;
    }

    /**
     * @param bool $isSurvey
     */
    public function setIsSurvey($isSurvey): void
    {
        $this->isSurvey = $isSurvey;
    }

    /**
     * @return bool
     */
    public function isAutoSaveDisabled(): bool
    {
        if (!is_null($this->getProjectSetting('disable-auto-save'))) {
            return $this->getProjectSetting('disable-auto-save');
        } else {
            return false;
        }
    }

    /**
     * @param bool $autoSaveDisabled
     */
    public function setAutoSaveDisabled($autoSaveDisabled): void
    {
        $this->autoSaveDisabled = $autoSaveDisabled;
    }


}