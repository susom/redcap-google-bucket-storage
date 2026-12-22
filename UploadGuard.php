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

    /** @var array|null verified page context: r record, e event_id, f instrument, i instance, s survey, u user, x expiry */
    private $uploadContext;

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
        return array_intersect_key($this->getFields(), $formFields);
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
        $q = db_query("select r.record from redcap_surveys_participants p
                       join redcap_surveys_response r on r.participant_id = p.participant_id
                       where p.hash = ? and p.participant_email is not null limit 1", [(string)$surveyHash]);
        $row = $q ? db_fetch_assoc($q) : null;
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
     * Split an object path built by buildUploadPath(). Null when it does not have that structure.
     * @return array|null prefix, record, event, instance, file
     */
    private function parseObjectPath($field, $path)
    {
        $parts = explode('/', (string)$path);
        $file = array_pop($parts);
        $event = $instance = null;
        if ($this->getProject()->longitudinal) {
            $instance = array_pop($parts);
            $event = array_pop($parts);
        } elseif (!empty($this->getProject()->RepeatingFormsEvents)) {
            $instance = array_pop($parts);
        }
        // Daily upload logs sit next to the files and list other paths.
        if ((string)$file === '' || preg_match('/^\d{4}-\d{2}-\d{2}\.log$/', $file) || array_pop($parts) !== $field || empty($parts)) {
            return null;
        }
        $record = array_pop($parts);
        return ['prefix' => implode('/', $parts), 'record' => $record, 'event' => $event, 'instance' => $instance, 'file' => $file];
    }

    /** Whether a path stored on the record really belongs to it (or, for staff, to a record they can open). */
    private function pathBelongsToContext($field, $path)
    {
        $parsed = $this->parseObjectPath($field, $path);
        if ($parsed === null || !$this->isConfiguredPrefix($field, $parsed['prefix'])) {
            return false;
        }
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
        // Public survey uploads are filed under a reserved id, and records can be renamed, so staff may open a stored
        // path of another record, but only one outside any Data Access Group limit.
        return !\Records::recordExists($this->getProjectId(), $parsed['record'])
            || $this->userMayAccessRecord($parsed['record'], $this->uploadUserRights());
    }

    private function getUploadEventName($eventId)
    {
        return (string)\REDCap::getEventNames(true, false, $eventId);
    }

    /** Paths stored in the field for the token's record, event and instance. */
    private function getStoredPaths($field)
    {
        $context = $this->uploadContext;
        $data = \REDCap::getData(['project_id' => $this->getProjectId(), 'return_format' => 'array',
            'records' => [$context['r']], 'events' => $context['e'], 'fields' => [\REDCap::getRecordIdField(), $field]]);
        $record = $data[$context['r']] ?? [];
        $form = $context['f'];
        $project = $this->getProject();
        if ($project->isRepeatingForm($context['e'], $form)) {
            $value = $record['repeat_instances'][$context['e']][$form][$context['i']][$field] ?? '';
        } elseif ($project->isRepeatingEvent($context['e'])) {
            $value = $record['repeat_instances'][$context['e']][''][$context['i']][$field] ?? '';
        } else {
            $value = $record[$context['e']][$field] ?? '';
        }
        return array_values(array_filter(array_map('trim', explode(',', (string)$value)), 'strlen'));
    }

    /** Resolve a requested download to an object path the caller may read. */
    public function requireReadablePath($field, $path, $ticket)
    {
        $path = is_string($path) ? trim($path) : '';
        if ($this->hasValidTicket($field, $path, $ticket)) {
            return $path;
        }
        foreach ($this->getStoredPaths($field) as $stored) {
            // Older versions HTML-escaped file names before storing them.
            if (($stored === $path || $stored === htmlspecialchars($path)) && $this->pathBelongsToContext($field, $stored)) {
                return $stored;
            }
        }
        throw new UploadAccessException('This file is not available from this page.');
    }

    /**
     * Uploaded paths posted by the page as {path: ticket}. Every one must carry a valid ticket.
     * @return string[]
     */
    private function requireTicketedPaths($field, $files)
    {
        $files = is_string($files) ? json_decode($files, true) : null;
        if (!is_array($files) || empty($files)) {
            throw new UploadAccessException('No uploaded file to save.');
        }
        foreach ($files as $path => $ticket) {
            if (!$this->hasValidTicket($field, (string)$path, $ticket)) {
                throw new UploadAccessException('This file was not uploaded from this page.');
            }
        }
        return array_map('strval', array_keys($files));
    }

    /** Save the field as stored paths + newly uploaded paths; nothing else on the record is written. */
    private function saveUploadedPaths($field, array $paths)
    {
        $context = $this->uploadContext;
        $value = implode(',', array_unique(array_merge($this->getStoredPaths($field), $paths)));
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
