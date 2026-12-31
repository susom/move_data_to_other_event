# Moving data between events (2026-12)

- The request that moves or clones data is a POST with REDCap's CSRF token, and the page checks the project, the user's rights and the
  record's Data Access Group first.
- REDCap replaces jQuery's `$.post` with its own `function(url, data)`. Call it that way: the form with one options object sends the
  request to a wrong address ("404 Not Found").
- "Migrate" empties the source with `''`. With `NULL`, current REDCap keeps the old values, and the step that moves the leftovers then
  crashed (`master`: unquoted field names in the SQL) or stored each value twice.
- Record `0` is a valid record. The record that was checked is the one that is moved, also when the page address names another one.
- Closed dialogs stay in the page. Only the open one gets the loading picture, so it can be removed again after an error.

Tested with a fake project: Clone and Migrate in the browser (390 and 1280 px), an error answer after a closed dialog, and moving text,
a zero, checkboxes and a file. On `master` the same Migrate stops with a REDCap error page.

## Form rights

- The rights per form come from `REDCap::getUserRights()`. The framework's `getRights()` does not split them by form, so everybody except
  super users was refused.
- View & edit is 130 or higher in current REDCap, and 1 or 3 in older projects. The check uses `UserRights::hasDataViewingRights()`.
- Test: with 130 and 1 the form is copied, with 129 (read only) and 128 (no access) it is refused.
