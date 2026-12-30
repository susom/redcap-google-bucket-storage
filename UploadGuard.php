<?php

namespace Stanford\GoogleStorage;

/** Refused request: answered with HTTP 403 and a message that is safe to show. */
class UploadAccessException extends \Exception
{
}

/**
 * Access control for the upload endpoints (ajax/get_signed_url.php, ajax/save_record.php).
 *
 * The endpoints must work on surveys, so REDCap does not authenticate them. Instead:
 *  - The form/survey hooks render a signed page token holding the project, record, event, instrument and
 *    instance REDCap passed to the hook. The endpoints take those values only from the token.
 *  - A data-entry token also needs the same logged-in user, whose rights are checked again on every call.
 *  - Object names are built on the server. Each upload returns a "ticket" signed for that path; only
 *    ticketed paths can be saved to the field.
 *  - A download needs a ticket, or a path that is stored on the record AND belongs to it. The field is form
 *    input, so the stored text alone is not trusted.
 *
 * See docs/security-hardening-2026-12.md.
 */
trait UploadGuard
{
    /** Page tokens live this long (seconds); the user reloads the page after that. */
    private static $UPLOAD_TOKEN_TTL = 43200;

    /** @var array|null verified page context: r record, e event_id, f instrument, i instance, s survey, n new public response, u user, x expiry */
    private $uploadContext;

    /** Guards against the stale-path cleanup re-save re-entering redcap_save_record. */
    private $cleaningStalePaths = false;

    private function uploadKey()
    {
        $salt = (string)($GLOBALS['salt'] ?? '');
        if ($salt === '') {
            throw new \Exception('REDCap salt is not available');
        }
        return hash_hmac('sha256', 'google-storage-upload|' . $this->PREFIX, $salt, true);
    }

    public function makeUploadToken(array $context)
    {
        $context['p'] = (int)$this->getProjectId();
        $context['x'] = time() + self::$UPLOAD_TOKEN_TTL;
        $body = rtrim(strtr(base64_encode(json_encode($context)), '+/', '-_'), '=');
        return $body . '.' . hash_hmac('sha256', 'token|' . $body, $this->uploadKey());
    }

    private function readUploadToken($token)
    {
        $parts = is_string($token) ? explode('.', $token) : [];
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', 'token|' . $parts[0], $this->uploadKey()), $parts[1])) {
            return null;
        }
        $context = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
        return is_array($context) ? $context : null;
    }

    /**
     * Verify the page token of the current request. Throws UploadAccessException when it is refused.
     * @param bool $write true for upload/save, false for download
     */
    public function authorizeUploadRequest($write)
    {
        $context = $this->readUploadToken($_POST['upload_token'] ?? null);
        if ($context === null || (int)$context['p'] !== (int)$this->getProjectId()) {
            throw new UploadAccessException('Not authorized. Please open the form or survey again.');
        }
        if ((int)$context['x'] < time()) {
            throw new UploadAccessException('This page has been open too long. Please save your work, reload the page and try again.');
        }
        if (empty($context['s'])) {
            $this->checkUploadUser($context, $write);
        }
        $this->uploadContext = $context;
        $this->setRecordId($context['r']);
        $this->setEventId($context['e']);
        $this->setInstanceId($context['i']);
        return $context;
    }

    private function uploadUserRights()
    {
        $rights = \REDCap::getUserRights(USERID);
        return is_array($rights) && !empty($rights) ? reset($rights) : [];
    }

    private static function isUploadSuperUser()
    {
        return defined('SUPER_USER') && SUPER_USER;
    }

    private function checkUploadUser(array $context, $write)
    {
        if (defined('NOAUTH') || !defined('USERID') || strcasecmp(USERID, (string)$context['u']) !== 0) {
            throw new UploadAccessException('Not authorized. Please log in to REDCap and open the form again.');
        }
        if (self::isUploadSuperUser()) {
            return;
        }
        $rights = $this->uploadUserRights();
        $formRight = $rights['forms'][$context['f']] ?? '';
        if (!self::formRightAllows($formRight, $write)) {
            throw new UploadAccessException($write ? 'You do not have edit rights for this form.' : 'You do not have access to this form.');
        }
        $exists = \Records::recordExists($this->getProjectId(), $context['r']);
        if ($write && !$exists && empty($rights['record_create'])) {
            throw new UploadAccessException('You do not have the right to create records.');
        }
        if ($exists && !$this->userMayAccessRecord($context['r'], $rights)) {
            throw new UploadAccessException('You do not have access to this record.');
        }
    }

    private static function formRightAllows($right, $write)
    {
        if (method_exists('\UserRights', 'hasDataViewingRights')) {
            if (\UserRights::hasDataViewingRights($right, 'no-access')) {
                return false;
            }
            return !$write || \UserRights::hasDataViewingRights($right, 'view-edit');
        }
        return $write ? in_array((string)$right, ['1', '3'], true) : in_array((string)$right, ['1', '2', '3'], true);
    }

    /** Data Access Group check for an existing record. */
    private function userMayAccessRecord($record, array $rights)
    {
        return empty($rights['group_id'])
            || (string)\Records::getRecordGroupId($this->getProjectId(), $record) === (string)$rights['group_id'];
    }

    /** Whether the current user may upload on this form (used to hide the file picker). */
    public function userMayUpload($instrument)
    {
        return self::isUploadSuperUser()
            || self::formRightAllows($this->uploadUserRights()['forms'][$instrument] ?? '', true);
    }

    /** @GOOGLE-STORAGE fields on this instrument. */
    public function getUploadFields($instrument)
    {
        $formFields = $this->getProject()->forms[$instrument]['fields'] ?? [];
        // Null when the module is on but the project is not configured yet.
        return array_intersect_key($this->getFields() ?? [], $formFields);
    }

    /** The requested field, only if it is an upload field on the token's instrument. */
    public function requireUploadField($field)
    {
        if (!is_string($field) || !array_key_exists($field, $this->getUploadFields($this->uploadContext['f']))) {
            throw new UploadAccessException('This field does not accept file uploads.');
        }
        return $field;
    }

    /**
     * Record behind a survey page, from REDCap only (never from the URL). Null when there is none yet.
     */
    private function getSurveyRecord($record, $surveyHash)
    {
        if ((string)$record !== '') {
            return (string)$record;
        }
        // A private survey link already belongs to a record; the hook passes null until the page is submitted.
        // participant_email is null only for the public survey link.
        $row = $this->query("select r.record from redcap_surveys_participants p
                             join redcap_surveys_response r on r.participant_id = p.participant_id
                             where p.hash = ? and p.participant_email is not null limit 1", [(string)$surveyHash])->fetch_assoc();
        return !empty($row) && (string)$row['record'] !== '' ? (string)$row['record'] : null;
    }

    // ---- object paths -------------------------------------------------------------------------------------

    /** Safe object name that cannot match an existing file: <name>_<timestamp>_<random>.<ext> */
    public static function uniqueFileName($name)
    {
        $name = basename(str_replace('\\', '/', (string)$name));
        // The field stores a comma-separated list of paths.
        $name = preg_replace('/[\x00-\x1F\x7F,"\'<>&#?*%\[\]]+/u', '_', $name) ?? '';
        $ext = preg_match('/\.([A-Za-z0-9]{1,10})$/', $name, $m) ? '.' . $m[1] : '';
        $base = trim(mb_substr($ext === '' ? $name : substr($name, 0, -strlen($ext)), 0, 120), ' .');
        return ($base === '' ? 'file' : $base) . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . $ext;
    }

    public static function safeContentType($type)
    {
        return is_string($type) && preg_match('~^[A-Za-z0-9][A-Za-z0-9.+-]*/[A-Za-z0-9][A-Za-z0-9.+-]*$~', $type)
            ? $type : 'application/octet-stream';
    }

    public function makeUploadTicket($field, $path)
    {
        return hash_hmac('sha256', json_encode(['ticket', (int)$this->getProjectId(), (string)$this->uploadContext['r'],
            (int)$this->uploadContext['e'], (int)$this->uploadContext['i'], $field, $path]), $this->uploadKey());
    }

    private function hasValidTicket($field, $path, $ticket)
    {
        return is_string($ticket) && is_string($path) && hash_equals($this->makeUploadTicket($field, $path), $ticket);
    }

    /**
     * Split an object path built by buildUploadPath(). Empty when it does not have that structure.
     * Older files may use the layout from before events or repeating forms were turned on. A path can fit more than
     * one layout, for example when a record has the same name as the field, so every match is returned.
     * @return array[] each with prefix, record, event, instance, file
     */
    private function parseObjectPath($field, $path)
    {
        $parts = explode('/', (string)$path);
        $file = array_pop($parts);
        // Daily upload logs sit next to the files and list other paths.
        if ((string)$file === '' || preg_match('/^\d{4}-\d{2}-\d{2}\.log$/', $file)) {
            return [];
        }
        $layouts = [0];
        if (!empty($this->getProject()->RepeatingFormsEvents)) {
            array_unshift($layouts, 1);
        }
        if ($this->getProject()->longitudinal) {
            $layouts = [2, 1, 0];
        }
        $matches = [];
        foreach ($layouts as $folders) {
            $at = count($parts) - $folders - 1; // position of the field name
            if ($at < 1 || $parts[$at] !== $field) {
                continue;
            }
            $matches[] = [
                'prefix' => implode('/', array_slice($parts, 0, $at - 1)),
                'record' => $parts[$at - 1],
                'event' => $folders === 2 ? $parts[$at + 1] : null,
                'instance' => $folders > 0 ? end($parts) : null,
                'file' => $file,
            ];
        }
        return $matches;
    }

    /** Whether the path is under the folders this field is set to use now. */
    private function hasConfiguredPrefix($field, $path)
    {
        foreach ($this->parseObjectPath($field, $path) as $parsed) {
            if ($this->isConfiguredPrefix($field, $parsed['prefix'])) {
                return true;
            }
        }
        return false;
    }

    /** Whether a path stored on the record really belongs to it (or, for staff, to a record they can open). */
    private function pathBelongsToContext($field, $path)
    {
        if (!$this->hasConfiguredPrefix($field, $path)) {
            return false;
        }
        // Uploaded on the public survey link before the record had its final id.
        if ($this->isClaimedByContext($field, $path)) {
            return true;
        }
        // Only trust parses whose prefix the project actually uses (for staff, any older prefix too).
        $trusted = array_values(array_filter($this->parseObjectPath($field, $path),
            function ($parsed) use ($field) {
                return $this->isConfiguredPrefix($field, $parsed['prefix']);
            }));
        // A path can fit more than one layout. If those readings disagree on which record owns the file
        // (for example when the field name also occurs as a record or event name), the path is ambiguous:
        // never accept whichever reading happens to grant access, or a user could reach another record's
        // file by storing a colliding path on a record they can open.
        $records = array_unique(array_map(function ($parsed) {
            return (string)$parsed['record'];
        }, $trusted));
        if (count($records) !== 1) {
            return false;
        }
        foreach ($trusted as $parsed) {
            if ($this->foldersBelongToContext($parsed)) {
                return true;
            }
        }
        return false;
    }

    private function foldersBelongToContext(array $parsed)
    {
        $context = $this->uploadContext;
        $sameRecord = (string)$parsed['record'] === (string)$context['r'];
        if (!empty($context['s'])) {
            // buildUploadPath() used to write "Array" for the event, and an empty instance on some pages.
            $eventOk = $parsed['event'] === null || in_array($parsed['event'], [$this->getUploadEventName($context['e']), 'Array'], true);
            $instanceOk = $parsed['instance'] === null || in_array((string)$parsed['instance'], ['', (string)$context['i']], true);
            return $sameRecord && $eventOk && $instanceOk;
        }
        if ($sameRecord || self::isUploadSuperUser()) {
            return true;
        }
        // The folder can name another record (renamed record, older public survey upload). Users outside any Data
        // Access Group can open every record anyway; for the others that record must exist in their own group.
        $rights = $this->uploadUserRights();
        return empty($rights['group_id'])
            || (\Records::recordExists($this->getProjectId(), $parsed['record']) && $this->userMayAccessRecord($parsed['record'], $rights));
    }

    // ---- public survey uploads: temporary folder -> final record ------------------------------------------

    /** Remember an upload made before the respondent's record had its final id. */
    public function registerTemporaryUpload($field, $path)
    {
        if (!empty($this->uploadContext['n'])) {
            $this->log('gs-temporary-upload', ['gs_field' => $field, 'gs_path' => $path]);
        }
    }

    /** Runs after a form or survey is saved. */
    public function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id = null, $survey_hash = null, $response_id = null, $repeat_instance = 1)
    {
        try {
            $fields = $this->getUploadFields($instrument);
            $isSurvey = (string)$survey_hash !== '';
            if (empty($fields)) {
                return;
            }
            if ($this->cleaningStalePaths) {
                return;
            }
            $this->uploadContext = ['r' => (string)$record, 'e' => (int)$event_id, 'f' => $instrument, 'i' => max(1, (int)$repeat_instance), 's' => $isSurvey ? 1 : 0];
            foreach ($this->getStoredPathsOf(array_keys($fields)) as $field => $paths) {
                $kept = [];
                foreach ($paths as $path) {
                    if ($isSurvey) {
                        $this->claimTemporaryUpload($field, $path);
                    }
                    // Drop a path that no longer sits under a folder this field uses - the prefix was changed
                    // after the file was uploaded, or a stale path was left in the field on a normal submit.
                    // Such a path is rejected on download anyway, so it must not be persisted on the record.
                    if (!$this->hasConfiguredPrefix($field, $path)) {
                        $this->log('gs-dropped-stale-path', ['gs_field' => $field, 'gs_path' => $path]);
                        continue;
                    }
                    $kept[] = $path;
                    $this->finishUpload($field, $path);
                }
                if (count($kept) !== count($paths)) {
                    // Re-save the cleaned value. The guard stops this write from re-entering the hook.
                    $this->cleaningStalePaths = true;
                    try {
                        $this->saveFieldPaths($field, array_values(array_unique($kept)));
                    } finally {
                        $this->cleaningStalePaths = false;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Never break a form or survey submission.
            $this->emError($e->getMessage());
        }
    }

    /**
     * Tie a temporary upload to the saved record. The first record to store a path keeps it; the path holds a
     * random part only that respondent's page received.
     */
    private function claimTemporaryUpload($field, $path)
    {
        if (in_array((string)$this->uploadContext['r'], array_column($this->parseObjectPath($field, $path), 'record'), true)) {
            return;
        }
        $this->withUploadLock('claim|' . $path, function () use ($field, $path) {
            if ($this->findUploadLog('gs-temporary-upload', $field, $path) && !$this->findUploadLog('gs-claimed-upload', $field, $path)) {
                $this->log('gs-claimed-upload', ['gs_field' => $field, 'gs_path' => $path, 'gs_owner' => $this->uploadOwner()]);
            }
        });
    }

    /** For a module that still has to do something with an uploaded file once its path is saved. */
    private function finishUpload($field, $path)
    {
    }

    private function uploadOwner()
    {
        $context = $this->uploadContext;
        return json_encode([(string)$context['r'], (int)$context['e'], (int)$context['i']]);
    }

    private function findUploadLog($message, $field, $path)
    {
        $q = $this->queryLogs('select log_id, gs_owner where message = ? and project_id = ? and gs_field = ? and gs_path = ? limit 1',
            [$message, $this->getProjectId(), $field, $path]);
        return $q ? $q->fetch_assoc() : null;
    }

    private function isClaimedByContext($field, $path)
    {
        $claim = $this->findUploadLog('gs-claimed-upload', $field, $path);
        return !empty($claim) && $claim['gs_owner'] === $this->uploadOwner();
    }

    /** Run $callback while no other request holds the same lock. */
    private function withUploadLock($name, callable $callback)
    {
        $lock = 'gs_' . md5($this->PREFIX . '|' . $this->getProjectId() . '|' . $name);
        $row = $this->query('select get_lock(?, 20) as locked', [$lock])->fetch_assoc();
        if ((int)($row['locked'] ?? 0) !== 1) {
            throw new \Exception('Could not lock the upload field');
        }
        try {
            return $callback();
        } finally {
            $this->query('select release_lock(?)', [$lock]);
        }
    }

    private function getUploadEventName($eventId)
    {
        return (string)\REDCap::getEventNames(true, false, $eventId);
    }

    /** Paths stored in the field for the token's record, event and instance. */
    private function getStoredPaths($field)
    {
        return $this->getStoredPathsOf([$field])[$field];
    }

    /** The same for several fields, with one read of the record. */
    private function getStoredPathsOf(array $fields)
    {
        $context = $this->uploadContext;
        $data = \REDCap::getData(['project_id' => $this->getProjectId(), 'return_format' => 'array',
            'records' => [$context['r']], 'events' => $context['e'], 'fields' => array_merge([\REDCap::getRecordIdField()], $fields)]);
        $record = $data[$context['r']] ?? [];
        $form = $context['f'];
        $project = $this->getProject();
        if ($project->isRepeatingForm($context['e'], $form)) {
            $values = $record['repeat_instances'][$context['e']][$form][$context['i']] ?? [];
        } elseif ($project->isRepeatingEvent($context['e'])) {
            $values = $record['repeat_instances'][$context['e']][''][$context['i']] ?? [];
        } else {
            $values = $record[$context['e']] ?? [];
        }
        $paths = [];
        foreach ($fields as $field) {
            $paths[$field] = array_values(array_filter(array_map('trim', explode(',', (string)($values[$field] ?? ''))), 'strlen'));
        }
        return $paths;
    }

    /** Resolve a requested download to an object path the caller may read. */
    public function requireReadablePath($field, $path, $ticket)
    {
        $path = is_string($path) ? trim($path) : '';
        if ($this->hasValidTicket($field, $path, $ticket)) {
            // The page may be older than the current folder settings.
            if ($this->hasConfiguredPrefix($field, $path)) {
                return $path;
            }
        }
        foreach ($this->getStoredPaths($field) as $stored) {
            // Older versions HTML-escaped file names before storing them.
            if (($stored === $path || $stored === htmlspecialchars($path)) && $this->pathBelongsToContext($field, $stored)) {
                return $stored;
            }
        }
        throw new UploadAccessException('This file is not available from this page.');
    }

    /** The uploaded path posted by the page; it must carry a valid ticket. */
    private function requireTicketedPath($field)
    {
        $path = $_POST['path'] ?? null;
        if (!$this->hasValidTicket($field, $path, $_POST['ticket'] ?? null)) {
            throw new UploadAccessException('This file was not uploaded from this page.');
        }
        if (!$this->hasConfiguredPrefix($field, $path)) {
            throw new UploadAccessException('The folder settings of this field have changed. Please reload the page and upload the file again.');
        }
        return $path;
    }

    /**
     * Add one uploaded path to the field; nothing else on the record is written. Locked, so parallel uploads
     * cannot overwrite each other.
     */
    private function appendUploadedPath($field, $path)
    {
        $context = $this->uploadContext;
        return $this->withUploadLock(json_encode([$context['r'], $context['e'], $context['i'], $field]), function () use ($field, $path) {
            return $this->saveFieldPaths($field, array_unique(array_merge($this->getStoredPaths($field), [$path])));
        });
    }

    private function saveFieldPaths($field, array $paths)
    {
        $context = $this->uploadContext;
        $value = implode(',', $paths);
        $data = [\REDCap::getRecordIdField() => $context['r'], $field => $value];
        $project = $this->getProject();
        if ($project->longitudinal) {
            $data['redcap_event_name'] = $project->getUniqueEventNames($context['e']);
        }
        if ($project->isRepeatingForm($context['e'], $context['f'])) {
            $data['redcap_repeat_instrument'] = $context['f'];
            $data['redcap_repeat_instance'] = $context['i'];
        } elseif ($project->isRepeatingEvent($context['e'])) {
            $data['redcap_repeat_instrument'] = '';
            $data['redcap_repeat_instance'] = $context['i'];
        }
        $response = \REDCap::saveData($this->getProjectId(), 'json', json_encode([$data]));
        if (!empty($response['errors'])) {
            throw new \Exception(is_array($response['errors']) ? implode(',', $response['errors']) : $response['errors']);
        }
        return $value;
    }

    /** Actor for the audit log. */
    private function uploadActor()
    {
        return empty($this->uploadContext['s']) ? USERID : '[survey-respondent]';
    }
}
