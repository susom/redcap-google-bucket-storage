# Upload access control

## How it works

`ajax/get_signed_url` and `ajax/save_record` stay in `no-auth-pages` because surveys use them. `UploadGuard.php`
controls access to them:

- **Signed page token.** The form and survey hooks render a token with the project, record, event, instrument and
  instance that REDCap opened. The endpoints use only those values. A token lasts 12 hours.
- **Forms need a login.** A token from a data-entry form works only for the same logged-in user, and form rights,
  record creation and Data Access Group are checked on every call. Read-only users don't see the file picker.
- **Only `@GOOGLE-STORAGE` fields** on that instrument can be written. New files are added to the field; paths
  already stored in it are never dropped.
- **Unique file names.** The server names the file `<name>_<timestamp>_<random>.<ext>`, so uploads never replace
  an existing file.
- **Downloads** cover files uploaded from the open page, or stored on the record and filed under it.
- "Do not display link" and "Prevent Auto-Save" are now enforced on the server too.
- **Prefix changes.** Staff can still open files stored under an older bucket prefix. Survey respondents only see
  files under the current one.
- `src/test.php` is removed.

## What users will notice

- Uploading the same file name twice keeps both files, and file names carry a timestamp and random suffix.
- After 12 hours on one page, an upload asks the user to reload.

No bucket or CORS change is needed. The signing key comes from REDCap's own salt, so there is nothing to configure.

## Also fixed

- Uploading to a second field no longer clears the module's list for the first.
- Files on repeating forms are listed again, and the event folder uses the unique event name (it was `Array`).

## Known, not changed

- With auto-save on, an upload on the **public** survey link is saved to a reserved record id, and submitting the
  survey creates another record. It worked this way before. Use "Prevent Auto-Save" for public surveys.
- File size is not limited by the signed link; that needs a bucket CORS change.

## Tests (local REDCap 17.6.7, local fake storage server, fake data)

Requests without a token, or with an altered, borrowed or other-project token, get 403, as do other fields,
other records' files and unticketed paths. In a real browser: staff upload, repeat upload, second field, reload,
download; read-only user; user in a Data Access Group; private and public survey; auto-save off; longitudinal project with a repeating form.
Not tested against real Google Cloud Storage.
