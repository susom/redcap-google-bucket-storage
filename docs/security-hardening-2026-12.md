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

## Review follow-ups

- Users in a Data Access Group can open files filed under another record only if that record exists in their group.
  For a renamed record, or an older public survey upload, a user without a group limit has to fetch the file.
- Files uploaded on the public survey link before the record has its id are tied to the record when the survey is
  submitted (`redcap_save_record`, stored in the module log), so they stay available on later pages.
- Saving a path is locked per field, and the page merges save responses, so parallel uploads all stay.
- Files stored before repeating forms or events were turned on are still recognised.
- The current folder settings apply to pages that are already open.
- A configured prefix ending in `/` works on surveys.

## Second review (2026-12-22)

- **More than one layout can match a path** (a record named like the upload field). Each match is checked, not only
  the first.
- **A page open during a folder change** is told to reload when it tries to save, instead of storing a file that can
  no longer be opened.
- **Opening a form reads the record once**, not once per upload field.
- An error in the module never stops the form or survey page.

## Known, not changed

- With auto-save on, an upload on the **public** survey link is saved to a reserved record id, and submitting the
  survey creates another record. It worked this way before. Use "Prevent Auto-Save" for public surveys.
- File size is not limited by the signed link; that needs a bucket CORS change.

## Tests (local REDCap 17.6.7, local fake storage server, fake data)

Requests without a token, or with an altered, borrowed or other-project token, get 403, as do other fields,
other records' files and unticketed paths. In a real browser: staff upload, repeat upload, second field, reload,
download; read-only user; user in a Data Access Group; private and public survey; auto-save off; longitudinal project with a repeating form.
Not tested against real Google Cloud Storage.
