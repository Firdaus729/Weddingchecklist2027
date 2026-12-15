# Requirements Document

## Introduction

Wedding Checklist v2 extends the deployed wedding planning app (Husna & Firdaus, akad on 29 Mei 2027). The current app is a single static page (`public/index.html`, plain JS, no build) backed by a PHP API (`api/index.php` → `src/app.php`, `src/bootstrap.php`) on Vercel (vercel-php) and Supabase (PostgREST via service_role key). Item lists are hard-coded in JS and state is stored one row per field in `checklist_state`, keyed by array position, so any add, delete or reorder attaches data to the wrong item. Authentication uses one shared password.

V2 is delivered in two phases. **This spec covers Phase 1 only.** Phase 1 delivers: (1) stable item IDs with a one-time migration, (2) in-UI editing of items, groups and event info, (3) multi-user accounts with roles, throttled login, a themed login page, and activity log writing with per-item attribution, (4) cross-device sync with conflict handling, and (5) autosave with offline fallback.

**Phase 2 (deferred, to get its own spec)** will add: vendor details and multiple payments, private receipt attachments, the timeline relative to the akad date, and the Activity_Log view (including Payment and Attachment log entries). The deferred requirements are kept for reference at the end of this document under "Deferred to Phase 2" and are not active.

All existing security behaviors, the Malay UI, the mobile-first layout, the offline localStorage fallback, the Vercel deployment, the local dev router and the test-suite approach are preserved. Export/backup, Supabase key rotation and PHP 8.6/Docker migration are out of scope.

## Glossary

- **App**: The Wedding Checklist web application, comprising the Frontend and the API.
- **Frontend**: The static single-page client in `public/index.html`, written in plain JavaScript with no build step.
- **API**: The PHP backend (`api/index.php`, `src/app.php`, `src/bootstrap.php`) exposing JSON actions.
- **Database**: The Supabase Postgres database accessed only by the API through PostgREST with the service_role key.
- **Storage_Bucket** (Phase 2): A private Supabase Storage bucket holding uploaded attachments.
- **Item**: A single checklist entry (document, WAJIB cost, vendor, Barangan item, pre-marriage step or timeline task).
- **Item_ID**: A permanent, unique identifier assigned to an Item or Group at creation and never changed or reused.
- **Group**: A named category containing Items (for example a Barangan group, a document checklist or the vendor list).
- **Section**: One of the tabs Ringkasan, Dokumen, Tempahan, Barangan or the pre-marriage steps (pre-L for groom, pre-P for bride).
- **Item_Data**: The user-entered values attached to an Item (checkbox, Jumlah, Deposit, Tarikh siap, Harga, notes and similar fields).
- **Legacy_Key**: A position-based key in `checklist_state` such as `v1-a`, `b0-3-dt` or `dl-5`.
- **Migration**: The one-time process that seeds the hard-coded lists into the Database with Item_IDs and moves Legacy_Key values onto them.
- **User**: A person with an individual account (username and password).
- **Owner**: A User with the owner role who can manage Users and reset passwords.
- **Member**: A User with the member role who can view and edit checklist data but cannot manage Users.
- **Session**: An authenticated period identified by the signed `wc_auth` cookie.
- **Activity_Log**: The persistent record of changes, each with User, action, target and timestamp.
- **Revision**: A per-Item integer that increases by one on every successful save of that Item.
- **Sync_Poll**: A periodic Frontend request asking the API for changes since a given point.
- **Sync_Position**: A non-negative integer that increases with every change to an Item, Group or setting; Sync_Poll returns changes after it.
- **Vendor**: An Item in the Tempahan vendor list.
- **Payment** (Phase 2): A recorded payment entry belonging to a Vendor or WAJIB cost, with amount, date and type (deposit or instalment).
- **Baki**: The remaining balance. In Phase 1 it is max(0, Jumlah − Deposit) as in v1; in Phase 2 it becomes Jumlah minus the sum of Payment amounts.
- **Attachment** (Phase 2): An uploaded receipt file (image or PDF) linked to a Vendor or Payment.
- **Akad_Date**: The akad nikah date, 29 Mei 2027, stored as an editable event setting.
- **Timeline_Task** (Phase 2): A task with a due date calculated relative to the Akad_Date, optionally linked to an Item.
- **Lockout**: The existing rule blocking login from an IP address for 5 minutes after 5 failed attempts.
- **Save_Indicator**: The status text showing "Menyimpan…" or "Disimpan ✓".
- **Unmapped_Table**: The table holding Legacy_Key rows the Migration could not map.
- **Orphaned_Object** (Phase 2): An object in the Storage_Bucket with no Attachment record, older than 1 hour.

## Requirements

### Requirement 1: Stable Item Identifiers

**User Story:** As a planner, I want every item to have a permanent ID, so that adding, deleting or reordering items never moves data to another item.

#### Acceptance Criteria

1. WHEN an Item or Group is created, THE API SHALL assign it an Item_ID that differs from the Item_ID of every other Item and Group, including deleted ones, and return the Item_ID in the creation response.
2. THE API SHALL store and retrieve Item_Data by Item_ID only, so that the Item_Data read for an Item_ID does not depend on the Item's position in its Group or on the number of Items in the list.
3. WHEN an Item or Group is renamed, moved to another Group or reordered, THE API SHALL keep its Item_ID unchanged.
4. WHEN an Item or Group is deleted, THE API SHALL permanently retire its Item_ID so that no later Item or Group is assigned that Item_ID.
5. WHEN an Item is reordered, THE API SHALL change only the position value of that Item and of the sibling Items whose positions shift, and SHALL leave the Item_Data and Item_ID of every Item unchanged.
6. WHEN an Item is deleted, THE API SHALL leave the Item_Data and Item_ID of every other Item unchanged.
7. IF a request to rename, move, reorder or delete references an Item_ID that does not exist, THEN THE API SHALL reject the request with an error indicating the Item_ID was not found and SHALL leave all Items, Groups and Item_Data unchanged.
8. FOR ALL sequences of 0 to 100 add, delete and reorder operations, the Item_Data read for each surviving Item_ID SHALL equal the Item_Data last saved for that Item_ID (invariant property).

### Requirement 2: Migration of Existing Data

**User Story:** As a planner, I want my existing entries carried over, so that nothing I already typed is lost when v2 goes live.

#### Acceptance Criteria

1. WHEN the Migration is executed, THE Migration SHALL create in the Database one Group for each hard-coded list (DOCL, DOCP, WAJIB, VEND, pre-L, pre-P) and one Group for each Barangan group in BARANG, and one Item for each entry in those lists, with each Item's label identical to its current label and each Item's position equal to its zero-based index in the current list.
2. WHEN the Migration is executed, THE Migration SHALL move the value of every Legacy_Key in `checklist_state` (pre-L-i, pre-P-i, dl-i, dp-i, w{i}-c/-a/-d, v{i}-c/-a/-d, b{g}-{i}, b{g}-{i}-dt, b{g}-{i}-p, sd, st) onto the Item_ID of the Item at the position given by the index in that key, keeping the field type (checkbox, amount, deposit, date, price, text) unchanged.
3. WHEN the Migration is executed and `checklist_state` has no row for pre-L-0, THE Migration SHALL NOT create a checked state for pre-L-0 from the Frontend default, and SHALL only carry over values present in `checklist_state`.
4. WHEN the Migration is executed a second time after a successful run, THE Migration SHALL create 0 Items, 0 Groups and 0 Item_Data rows, SHALL change 0 existing Item_Data values, and SHALL report that 0 Legacy_Key values were migrated.
5. IF a Legacy_Key matches no known key pattern or its index exceeds the last position of the corresponding seeded list, THEN THE Migration SHALL copy the original row unchanged into a separate unmapped table, SHALL list each such key in the Migration output, and SHALL continue migrating the remaining keys.
6. WHEN the Migration finishes, THE Migration SHALL output the count of Groups created, Items created, Legacy_Key values migrated and Legacy_Key values unmapped.
7. THE Migration SHALL keep every original `checklist_state` row unmodified and undeleted until the Owner confirms the Migration result.
8. IF the Migration fails part-way, THEN THE Migration SHALL roll back all of its changes within the same atomic operation so that the row counts and contents of all affected tables equal their state before the run, and SHALL return an error indication identifying that the Migration failed and that no changes were applied.
9. FOR ALL Legacy_Key values present before the Migration and not reported as unmapped, the value read through the mapped Item_ID after the Migration SHALL equal the value read through the Legacy_Key before it (round-trip property).
10. THE Migration SHALL be runnable both from the local dev environment and in production by one documented command or one Owner-only action, and SHALL reject execution by any caller who is neither the local dev environment nor the Owner.

**Notes for the Migration run itself:** the Migration must be executed as a single database function call (RPC), because the API reaches the Database only through PostgREST and cannot open a SQL transaction from PHP.

### Requirement 3: Editing Items and Groups

**User Story:** As a planner, I want to add, rename, delete and reorder items and groups in the app, so that the checklist matches our real plans without editing code.

#### Acceptance Criteria

1. THE Frontend SHALL provide controls to add, rename, delete and reorder Items in Dokumen, Tempahan (WAJIB and Vendor), Barangan and pre-marriage steps.
2. THE Frontend SHALL provide controls to add, rename, delete and reorder Groups in Barangan and Dokumen.
3. WHEN a User adds an Item, THE API SHALL create the Item with a new Item_ID, the User's label (trimmed of leading and trailing whitespace) and a position at the end of its Group or Section, and return the created Item including its Item_ID.
4. WHEN a User renames an Item or Group, THE API SHALL save the new trimmed label under the same Item_ID and leave all Item_Data unchanged.
5. WHEN a User deletes an Item that has Item_Data, THE Frontend SHALL ask for confirmation before the deletion is sent, and SHALL send no deletion if the User cancels.
6. WHEN a User deletes a Group that contains one or more Items, THE Frontend SHALL show the number of Items in the Group and ask for confirmation before the deletion is sent, and SHALL send no deletion if the User cancels.
7. WHEN a User confirms deletion of an Item or Group, THE API SHALL mark the Item (and, for a Group, the Group and all its Items) as deleted (soft delete), retain its Item_Data, and exclude it from totals, progress and lists.
8. WHEN a User deletes an Item, THE Frontend SHALL show an undo action for 10 seconds, and WHEN the User activates it within those 10 seconds, THE API SHALL restore the Item with its Item_Data at its previous position.
9. IF a label is empty after trimming whitespace or longer than 120 characters, THEN THE API SHALL return HTTP 400 with an error message stating the label rule violated, make no change to the Item or Group, and THE Frontend SHALL show that message and keep the previous label displayed.
10. WHEN Items or Groups are added, renamed, deleted, restored or reordered, THE Frontend SHALL recalculate the overall progress bar, budget totals and Baki values from the non-deleted Items within 1 second, without a page reload.
11. THE Frontend SHALL provide move-up and move-down buttons for every Item and Group, so that reordering is possible on touch devices without drag and drop.
12. WHERE a Dokumen Item is flagged as optional ("Jika berkenaan"), THE Frontend SHALL let the User set or clear the flag when adding or renaming the Item, and THE API SHALL keep the flag unchanged on reorder.
13. IF an add, rename, delete, restore or reorder request fails (network or server error), THEN THE Frontend SHALL show an error message, revert the displayed list to its state before the action, and keep all Item_Data unchanged.
14. THE Frontend SHALL keep WAJIB and Vendor Items editable as Items with their existing v1 fields (checkbox, Jumlah, Deposit), and SHALL calculate Baki as max(0, Jumlah − Deposit) as in v1. Payments are not part of Phase 1; Deposit remains a field.

### Requirement 4: Editable Event Information

**User Story:** As a planner, I want to edit the event details, so that dates, venue and theme stay accurate if plans change.

#### Acceptance Criteria

1. THE Frontend SHALL provide editable fields for the Akad_Date, reception date, venue and theme in Ringkasan, and SHALL show the saved values in the page header (couple names, akad date, theme, venue) and in the Ringkasan "Tarikh Sanding" and "Tema Sanding" fields.
2. WHEN a User saves the Akad_Date, THE Frontend SHALL update the Ringkasan countdown to the number of whole days between the current date in Asia/Kuala_Lumpur and the new Akad_Date, within 1 second of the API confirming the save.
3. WHEN a User saves the Akad_Date, THE Frontend SHALL recalculate the SPPIM 90-day submission tip using the new Akad_Date, within 1 second of the API confirming the save.
4. IF a submitted Akad_Date or reception date is not a real calendar date in YYYY-MM-DD format (for example 2027-02-30 or 29-05-2027), THEN THE API SHALL return HTTP 400 with an error indication naming the invalid field, keep the previously saved value of every event field, and THE Frontend SHALL show an error message and keep the edit form open with the entered value.
5. IF a submitted venue or theme text exceeds 200 characters, THEN THE API SHALL return HTTP 400 with an error indication naming the field, keep the previously saved value of every event field, and THE Frontend SHALL show an error message and keep the edit form open with the entered value.
6. WHEN the API receives a valid event information save, THE API SHALL store the Akad_Date, reception date, venue and theme in the Database and SHALL return the stored values.
7. WHEN any User loads the App after an event information save is confirmed, THE API SHALL return the saved values, so that all Users see the same values.

### Requirement 5: Individual Accounts and Roles

**User Story:** As the owner, I want separate accounts for Husna and Firdaus and the ability to add family, so that each person logs in on their own and I control access.

#### Acceptance Criteria

1. THE API SHALL authenticate Users by username and password and store only password hashes (password_hash with bcrypt or stronger) in the Database, and SHALL NOT store or return a plaintext password.
2. THE API SHALL support the roles Owner and Member, and record exactly one role per User.
3. WHEN the Migration or setup completes, THE API SHALL have active accounts for Husna and Firdaus with the Owner role.
4. WHEN an Owner creates a User with a username, display name (1 to 50 characters), role (Owner or Member) and initial password, THE API SHALL store the User, return success with the User's username, display name and role, and omit the password and password hash from the response.
5. WHEN an Owner resets a User's password, THE API SHALL replace the password hash and reject every existing Session of that User with HTTP 401 on its next request.
6. WHEN an Owner deactivates or deletes a User, THE API SHALL reject that User's subsequent requests, including requests made with a still-unexpired `wc_auth` cookie, with HTTP 401.
7. WHEN a User changes their own password, THE API SHALL require the correct current password and a new password of 8 to 128 characters, replace the password hash, and keep the requesting User's Session valid by issuing a new `wc_auth` cookie.
8. IF a User changes their own password and the current password is incorrect, THEN THE API SHALL return HTTP 403 and leave the password hash unchanged.
9. IF a Member requests a User-management action, THEN THE API SHALL return HTTP 403 and make no change to any User.
10. IF an action would leave the system with no active Owner, THEN THE API SHALL reject the action with HTTP 409 and make no change to any User.
11. IF a submitted password is shorter than 8 characters or longer than 128 characters, or a username is not 3 to 30 characters of letters, digits, dot, dash or underscore, THEN THE API SHALL return HTTP 400 and make no change to any User.
12. IF an Owner creates a User with a username that already exists (compared case-insensitively), THEN THE API SHALL return HTTP 409 and make no change to any User.
13. THE API SHALL issue a stateless HMAC-signed `wc_auth` cookie, signed with APP_SESSION_SECRET, that identifies the User and role, is valid for 30 days from issue, and has HttpOnly and SameSite=Strict set, and Secure set on HTTPS.
14. THE API SHALL verify from the Database, on each request that changes data or manages Users, that the User exists and is active and has the role required for the request, and SHALL NOT rely only on the role in the cookie.
15. IF a login request names an unknown username or supplies a wrong password for a known username, THEN THE API SHALL return the same HTTP status and the same response body for both cases, with the difference in response time between the two cases under 100 ms on average over 50 attempts each, and SHALL count the attempt toward the Lockout.
16. IF a `wc_auth` cookie was issued before the User's password was last changed, THEN THE API SHALL reject the cookie with HTTP 401, except for the cookie issued to the User in response to their own password change.
17. WHERE the legacy shared password (APP_PASSWORD_HASH) is configured and no Users exist, THE API SHALL accept it only to create the first Owner account, and SHALL reject it for all other actions with HTTP 401.
18. WHILE the signed-in User has the Owner role, THE Frontend SHALL show a user-management screen that lists all Users with their username, display name, role and active status; WHILE the signed-in User has the Member role, THE Frontend SHALL NOT show that screen or its navigation entry.

### Requirement 6: Login Throttling Retained

**User Story:** As the owner, I want the brute-force protection kept, so that accounts stay safe with individual logins.

#### Acceptance Criteria

1. WHEN the 5th failed login attempt from one IP address is recorded, THE API SHALL set a Lockout of 300 seconds for that IP address, reset that IP address's failed-attempt count to 0, and reject the attempt with HTTP 429. The failed-attempt count SHALL be per IP address and SHALL NOT depend on the submitted username.
2. IF a login request arrives from an IP address that is under Lockout, THEN THE API SHALL reject it with HTTP 429, include the remaining wait time as a whole number of seconds from 1 to 300 (rounded up) in the response body and in the `Retry-After` header, and not create a Session.
3. WHILE an IP address is under Lockout, THE API SHALL reject login requests from it without looking up the submitted username and without verifying the submitted password. This applies even when the credentials are correct.
4. WHEN a Lockout expires, THE API SHALL accept login attempts from that IP address again, starting from a failed-attempt count of 0.
5. THE API SHALL identify the client IP address as the first entry of the `X-Forwarded-For` header when running on Vercel, and as `REMOTE_ADDR` otherwise.
6. THE API SHALL store attempt records in `login_attempts` keyed by an HMAC-SHA256 of the IP address, using `APP_SESSION_SECRET` as the key. THE API SHALL NOT store the raw IP address in `login_attempts`, and SHALL NOT include it in any response.
7. WHEN a login succeeds, THE API SHALL delete the failed-attempt record for that IP address, so that the failed-attempt count is 0.
8. WHEN a login attempt fails because of an unknown username or a wrong password, THE API SHALL increment the failed-attempt count for that IP address by 1. THE API SHALL return the same error response for both causes, so a caller cannot tell whether the username exists.
9. WHEN a login attempt fails, THE API SHALL delay its response by 500 milliseconds before returning it.
10. IF reading or updating the `login_attempts` record fails, THEN THE API SHALL reject the login request with HTTP 503 and not create a Session (fail closed).

### Requirement 7: Themed Login Page

**User Story:** As a user, I want a beautiful login page that matches the wedding theme, so that signing in feels part of the app.

#### Acceptance Criteria

1. WHEN the Frontend loads without a valid Session, THE Frontend SHALL display a login page containing a username field, a password field, a submit button labeled "Log Masuk", and the couple's names "Husna & Firdaus".
2. THE Frontend SHALL style the login page using the existing CSS variables (--bg, --card, --ink, --mut, --acc, --acc2, --gold), the Great Vibes font for the couple's names, the Cormorant Garamond font for headings and the Nunito font for field labels, inputs and buttons, and SHALL apply the existing light and dark values according to prefers-color-scheme and data-theme.
3. WHILE the login page is displayed, THE Frontend SHALL render 7 animated falling petals using the existing "fall" animation, and SHALL display the ornament "✿ ❀ ✿".
4. WHERE the User's device has the prefers-reduced-motion: reduce setting enabled, THE Frontend SHALL display the petals without animation (no movement) on the login page.
5. THE Frontend SHALL lay out the login page with no horizontal scrollbar and no content clipped, at every viewport width from 320px to 1440px.
6. IF a login attempt fails because of a wrong username or password, THEN THE Frontend SHALL show the Malay message "Kata laluan salah.", keep the entered username value, clear the password field, and keep the User on the login page.
7. IF the API returns HTTP 429, THEN THE Frontend SHALL show a Malay message that includes the remaining lockout time in minutes and seconds (maximum 5 minutes, rounded up to the next whole second), disable the submit button until that time reaches 0, and keep the entered username value.
8. IF a login attempt cannot reach the API (network failure or timeout of 10 seconds), THEN THE Frontend SHALL show a Malay message stating that the connection failed, keep the entered username value, and re-enable the submit button.
9. WHEN a User activates the show/hide control, THE Frontend SHALL toggle the password field between masked and visible text, with the field masked by default and the control exposing its current state to assistive technology.
10. WHEN a User logs out, THE Frontend SHALL clear all in-memory checklist data and User data, discard the cached password field value, and display the login page.
11. THE Frontend SHALL set autocomplete="username" on the username field and autocomplete="current-password" on the password field.

### Requirement 8: Activity Log and Attribution

**User Story:** As a planner, I want to see who changed what and when, so that we can follow each other's updates.

#### Acceptance Criteria

1. WHEN a User creates, edits, deletes, restores or reorders an Item, Group or event setting, THE API SHALL write one Activity_Log entry containing the User's username, the action, the target's Item_ID (or the setting name for an event setting), the target's label, and a UTC timestamp with at least one-second precision.
2. WHEN an Owner creates, deactivates or deletes a User, or resets a User's password, THE API SHALL write one Activity_Log entry containing the Owner's username, the action, the affected User's username, and a UTC timestamp. The entry SHALL NOT contain any password value or password hash.
3. WHEN an Item is changed by a User, THE API SHALL store on that Item the display name of that User and the UTC time of the change, replacing the previous values.
4. THE Frontend SHALL display, in Malay, the "last updated by" display name and the time of the last change on each Item, either on the Item's detail view or as a compact line "dikemas kini oleh <nama>, <masa>" on the Item. The time SHALL be shown in Malaysia time (UTC+8) in the format DD/MM/YYYY HH:mm.
5. WHEN a single save request changes Item_Data of N Items (N from 1 to 100), THE API SHALL write exactly N Activity_Log entries, one per changed Item, and SHALL write none for Items whose Item_Data is unchanged.
6. WHEN the same User saves Item_Data of the same Item more than once within 5 minutes of that User's previous Activity_Log entry for that Item (for example, repeated autosaves while typing), THE API SHALL update that existing entry's timestamp to the latest save and SHALL NOT write an additional entry.
7. IF writing the Activity_Log entry fails, THEN THE API SHALL reject the whole request with an error indication and SHALL leave the Database unchanged.
8. THE API SHALL retain each Activity_Log entry for at least 12 months from its timestamp, including after the target Item, Group or User is deleted.

### Requirement 9: Multi-Device Sync

**User Story:** As a user, I want changes made by my partner to appear on my device automatically, so that we always see the same checklist.

#### Acceptance Criteria

1. WHILE the app tab is visible and the User is logged in, THE Frontend SHALL send one Sync_Poll every 10 seconds (±1 second), measured from the completion of the previous Sync_Poll, and SHALL NOT have more than one Sync_Poll in flight at a time.
2. WHILE the app tab is hidden, THE Frontend SHALL send no Sync_Poll requests.
3. WHEN the app tab changes from hidden to visible, THE Frontend SHALL send one Sync_Poll within 1 second and then resume the 10-second interval.
4. WHEN a Sync_Poll returns changes, THE Frontend SHALL update the affected Items, Groups and settings in the display within 1 second of receiving the response, without a full page reload and without resetting the scroll position or the active Section.
5. THE API SHALL accept a Sync_Poll request carrying a Sync_Position and SHALL return only the Items, Groups and settings changed after that Sync_Position, together with the new Sync_Position.
6. IF no Item, Group or setting has changed after the supplied position, THEN THE API SHALL return an empty change set and the unchanged position value.
7. IF more than 500 changes exist after the supplied position, THEN THE API SHALL return the oldest 500 changes with an indication that more changes remain, and THE Frontend SHALL send the next Sync_Poll immediately using the returned position.
8. WHEN a Sync_Poll returns a change to an Item the local User is currently editing, THE Frontend SHALL keep the local unsaved input, SHALL NOT change the value or cursor position of the focused field, and SHALL store the received Revision for that Item.
9. WHEN a User saves an Item, THE Frontend SHALL send the changed fields together with the Revision it last received for that Item.
10. IF the submitted Revision equals the stored Revision, THEN THE API SHALL apply all submitted fields and increase the Item's Revision by 1.
11. IF the submitted Revision is older than the stored Revision, THEN THE API SHALL treat a submitted field as conflicting only when both of the following hold: the stored value of that field was changed by a save with a Revision newer than the submitted Revision, and the submitted value differs from the stored value.
12. IF the submitted Revision is older than the stored Revision and a submitted field is not conflicting, THEN THE API SHALL merge that field into the stored Item.
13. IF a save request contains one or more conflicting fields, THEN THE API SHALL apply all non-conflicting fields, SHALL reject only the conflicting fields, and SHALL respond with HTTP 409 containing: the list of applied fields, the Item's new Revision (increased by 1 if at least one field was applied, otherwise unchanged), and for each rejected field the current stored value, the Revision of its last change, and the name of the User who made that change.
14. IF every submitted field is conflicting, THEN THE API SHALL change no stored data and SHALL respond with HTTP 409 listing all fields as rejected.
15. WHEN the Frontend receives an HTTP 409 for a field, THE Frontend SHALL show the other User's name and value and the User's own value, and SHALL let the User choose between keeping the other value and applying their own value.
16. WHEN the User chooses to keep the other value, THE Frontend SHALL replace the local field value with the stored value and SHALL send no further save request for that field.
17. WHEN the User chooses to apply their own value, THE Frontend SHALL send that field again with the Revision returned in the 409 response.
18. IF a Sync_Poll fails because the network is unavailable or receives no response within 8 seconds, THEN THE Frontend SHALL leave the Save_Indicator text unchanged, show no error dialog, and send the next Sync_Poll at the next 10-second interval using the last successful position.
19. IF a Sync_Poll returns HTTP 401, THEN THE Frontend SHALL stop sending Sync_Poll requests and show the login page within 1 second.
20. WHEN a Sync_Poll returns a deletion for an Item or Group deleted by another User, THE Frontend SHALL remove it from the display and recalculate the progress bar, budget totals and Baki values within 1 second of receiving the response.

### Requirement 10: Autosave and Offline Fallback

**User Story:** As a user, I want my edits saved quickly and kept if my connection drops, so that I never lose entries.

#### Acceptance Criteria

1. WHEN a User changes a field, THE Frontend SHALL send the change to the API 500 ms after the last edit to that field, restarting the 500 ms wait on each further edit to the same field.
2. WHILE a save request is pending, THE Frontend SHALL display "Menyimpan…" in the Save_Indicator.
3. WHEN the API confirms a save, THE Frontend SHALL display "Disimpan ✓" in the Save_Indicator and remove the change from the localStorage pending queue.
4. WHEN a field changes, THE Frontend SHALL write the change to localStorage within 50 ms and before the save request is sent.
5. IF a save request fails because the network is unavailable, THEN THE Frontend SHALL keep the change in the localStorage pending queue, display "Offline: disimpan dalam peranti sahaja" in the Save_Indicator, and retry the queued changes when the browser reports the connection has returned or 15 seconds after the failed attempt, whichever occurs first.
6. IF a queued change fails again on retry because the network is unavailable, THEN THE Frontend SHALL keep the change in the queue, retain the offline message in the Save_Indicator, and schedule another retry 15 seconds later, without limit on the number of retries and without discarding the change.
7. IF a save request fails with a server error (HTTP 5xx), THEN THE Frontend SHALL keep the change in the localStorage pending queue, display "Gagal simpan, cuba lagi" in the Save_Indicator, and retry 15 seconds later.
8. WHEN queued changes are sent after a reconnect, THE Frontend SHALL send them in the order they were made and apply the conflict rules of Requirement 9 to each queued change, using the Revision last received for that Item.
9. THE Frontend SHALL store localStorage data under a key that includes the User's identifier, and SHALL remove the data stored under the previous User's key, including its pending queue, when a different User logs in.
10. IF the API returns HTTP 400 for a queued change, THEN THE Frontend SHALL remove that change from the queue, continue sending the remaining queued changes, and show an error message in Malay that identifies the affected Item.

### Requirement 14: Preserved Security Behaviors

**User Story:** As the owner, I want the existing security protections to remain, so that adding features does not weaken the app.

#### Acceptance Criteria

1. THE Database SHALL have row-level security enabled on every table in the public schema, including all tables added in v2.
2. THE Database SHALL grant privileges on every table in the public schema to the service_role only, with no grants to the anon or authenticated roles.
3. THE API SHALL keep the Supabase secret key on the server, and THE API SHALL NOT include the Supabase secret key, the Database URL or any Database credential in any response body, response header or Frontend file.
4. IF a POST request has a Content-Type other than application/json, THEN THE API SHALL return HTTP 415 with a JSON error message and make no change. In Phase 1 all POST requests are application/json only; the multipart/form-data exception for the Attachment upload endpoint applies in Phase 2.
5. IF a request body is not valid JSON, or a field fails validation, THEN THE API SHALL return HTTP 400 with a JSON error message and make no change.
6. IF a request needs authentication and the Session cookie is missing, has an invalid signature, or is expired, THEN THE API SHALL return HTTP 401 with a JSON error message and make no change.
7. THE API SHALL build every PostgREST request using parameterized filters with each value URL-encoded, and SHALL NOT build SQL from string concatenation of user input.
8. WHEN THE Frontend renders user-supplied text, THE Frontend SHALL escape it as text so that labels and notes are displayed (Vendor contact fields, Payment notes and Attachment file names apply in Phase 2) literally and no script in them executes.
9. THE API SHALL send the Content-Type, X-Content-Type-Options: nosniff and Cache-Control: no-store headers on every JSON response, including error responses.
10. IF an authenticated state-changing request has an Origin header whose origin differs from the App's own origin, THEN THE API SHALL return HTTP 403 with a JSON error message and make no change.
11. THE API SHALL accept an authenticated state-changing request only when its Content-Type is application/json and the Session cookie SHALL be issued with SameSite=Strict.
12. THE API SHALL NOT write passwords, password hashes, Session cookies or signed URLs to server logs or to the Activity_Log.
13. (Applies in Phase 2.) WHEN THE API returns a signed upload URL or a signed download URL under the deferred Receipt Attachments requirement, THE API SHALL return only a URL that expires within 5 minutes, and THE Frontend SHALL NOT store that URL in localStorage or display it as text.

### Requirement 15: Deployment and Local Development

**User Story:** As the developer, I want v2 to deploy and run locally the same way as v1, so that nothing about the workflow breaks.

#### Acceptance Criteria

1. THE App SHALL deploy to Vercel using vercel-php@0.9.0 with `api/index.php` as the entry point and the existing `/api.php` rewrite, and every API action SHALL remain reachable at `/api.php`.
2. THE Frontend SHALL consist only of static files in `public/` written in plain JavaScript, and THE App SHALL require no build, compile or package-install step to deploy or run locally.
3. WHEN the command `php -S localhost:8000 -t public dev-router.php` is run from the repository root, THE App SHALL serve `public/index.html` at `/`, any other existing static file in `public/` with HTTP 200, and API requests at `/api.php`.
4. WHEN a request targets `/src`, a dotfile or a `.php` file other than `/api.php` on the local server, THE dev-router SHALL respond with the same status as v1 (403 for `/src`, 404 for dotfiles and other `.php` files).
5. WHEN the API runs on PHP 8.5 on Vercel or on PHP 8.6 locally, THE API SHALL complete every API action in the automated test suite with no PHP fatal errors, warnings or deprecation notices.
6. THE Database schema changes SHALL be delivered as SQL files in `supabase/` that can be applied to the existing Database, and applying them SHALL leave all existing rows in `checklist_state` and `login_attempts` unchanged and SHALL NOT drop or truncate either table.
7. IF a Database schema SQL file is applied a second time, THEN THE Database SHALL complete the run with no error and no change to existing data.
8. THE `.env.example` file SHALL list every environment variable that v2 reads and v1 did not, each with a one-line description and a placeholder value that is not a real secret.
9. IF a JSON request body exceeds 4.5 MB, THEN THE API SHALL reject the request with an error indicating the request is too large, and no data from that request SHALL be saved.
10. THE Frontend SHALL keep the mobile-first layout, and every new screen SHALL show all controls and text without horizontal page scrolling and with each tap target at least 44 by 44 CSS pixels at a viewport width of 320px.
11. THE Frontend SHALL show all new user-facing text in Malay, and SHALL reuse the existing labels "Ringkasan", "Tempahan", "Dokumen", "Barangan", "Menyimpan…" and "Disimpan ✓" unchanged for the same meanings.
12. THE `.vercelignore` file SHALL continue to exclude `tests/`, `.env*`, `*.md`, `.git`, `.kiro/`, `supabase/`, `hash-password.php` and `dev-router.php` from the Vercel deployment, and any file that `api/index.php` needs at runtime SHALL NOT be excluded.

### Requirement 16: Automated Tests

**User Story:** As the developer, I want the existing test approach extended, so that v2 changes are verified like v1.

#### Acceptance Criteria

1. WHEN `tests/run-tests.ps1` is run, THE test suite SHALL execute `tests/unit.php`, `tests/run.php`, `tests/integration.php` and `tests/preservation.php`, and SHALL exit with a non-zero code if any check in any of these files fails.
2. WHEN `tests/run-tests.ps1` is run with a `-SmokeUrl` argument, THE test suite SHALL also execute `tests/smoke-live.php` against that URL and include its result in the exit code. THE smoke checks SHALL be excluded from the count of automated checks.
3. THE existing 160 checks (unit 47, run 38, integration 30, preservation 45) SHALL continue to pass, except for checks that assert the v1 shared-password or position-keyed behavior that Requirements 1 and 5 replace. THE developer SHALL update each such check so that its description states which requirement replaced the v1 behavior.
4. THE test suite SHALL include checks that, after any sequence of add, delete and reorder operations, each surviving Item_ID returns the Item_Data last saved for it, that a deleted Item_ID is never assigned to a new Item, and that reorder changes only the position value (Requirement 1).
5. THE test suite SHALL include Migration checks covering the following (Requirement 2):
   - each mapped Legacy_Key value is equal when read through its Item_ID;
   - a second run creates no additional Items, Groups or Item_Data changes;
   - an unmappable Legacy_Key is kept in the unmapped table and its key appears in the Migration output;
   - a failure part-way through leaves the Database unchanged.
6. THE test suite SHALL include checks for role enforcement, covering the following (Requirement 5):
   - a Member's User-management request returns HTTP 403 and changes nothing;
   - an Owner's User-management request succeeds;
   - an action that would remove the last active Owner returns HTTP 409;
   - after a password reset, the User's earlier `wc_auth` cookie is rejected with HTTP 401.
7. THE test suite SHALL include checks for conflict handling by Revision (Requirement 9):
   - a save carrying a stale Revision returns HTTP 409 and leaves the stored value unchanged;
   - concurrent saves to disjoint fields of one Item are both kept, and the Revision increases by 1 per successful save.
8. THE test suite SHALL include a preservation check that every Database table has row-level security enabled and that the anon and authenticated roles hold no grants on any Database table (Requirement 14).
9. THE unit tests SHALL make no network calls. THE integration, run and preservation tests SHALL access the Database only through the API and only with rows whose keys, usernames and labels start with the `zz` prefix.
10. WHEN a test finishes, whether it passed or failed, THE test suite SHALL delete all rows it created. THE test suite SHALL NOT read, modify or delete any row without the `zz` prefix, and SHALL NOT run the Migration against the real `checklist_state` rows.
11. IF `tests/run-tests.ps1` finishes with `zz` rows still present in the Database, THEN THE test suite SHALL list the remaining keys in its output and exit with a non-zero code.
12. THE Frontend behavior in Requirements 7, 9 and 10 (sync, offline queue, Save_Indicator and login page) SHALL be verified by `tests/smoke-live.php` checks on the served page and API responses, plus a manual verification checklist in `README.md`. The manual checklist SHALL list each step with its expected result.

## Deferred to Phase 2

The following text is reference only. It is not implemented in Phase 1.

### Deferred: Vendor Details (was Requirement 11)

**User Story:** As a planner, I want phone, contact person, notes and payment due date for each vendor, so that I have everything in one place.

#### Acceptance Criteria

1. THE Frontend SHALL provide fields on each Vendor for contact person (maximum 100 characters), phone number (maximum 20 characters), notes (maximum 2000 characters) and balance due date (YYYY-MM-DD), each optional and empty by default.
2. WHEN a Vendor phone number is shown and is not empty, THE Frontend SHALL render it as a `tel:` link whose target contains only the digits and a leading plus of that number.
3. IF the phone number contains characters other than digits, spaces, plus, dash and parentheses, or has more than 20 characters, THEN THE API SHALL return HTTP 400, leave the stored phone number unchanged, and THE Frontend SHALL show an error message indicating the phone number is invalid.
4. IF notes exceed 2000 characters, THEN THE API SHALL return HTTP 400, leave the stored notes unchanged, and THE Frontend SHALL show an error message indicating the notes are too long.
5. IF a contact person exceeds 100 characters, THEN THE API SHALL return HTTP 400 and leave the stored contact person unchanged.
6. IF a balance due date is not a valid calendar date in YYYY-MM-DD format, THEN THE API SHALL return HTTP 400, leave the stored date unchanged, and THE Frontend SHALL show an error message indicating the date is invalid.
7. WHEN a User adds a Payment to a Vendor or WAJIB cost, THE Frontend SHALL accept an amount, a date (YYYY-MM-DD), a type (deposit or instalment) and an optional note of up to 200 characters, and SHALL allow up to 50 Payments per Vendor or WAJIB cost.
8. WHEN a Payment is added, edited or removed, THE Frontend SHALL recalculate and display Baki as Jumlah minus the sum of all Payment amounts within 100 ms, in the format "RM 1,234.56" (en-MY).
9. IF a Payment amount is negative, is not a number, has more than 2 decimal places, or exceeds 999,999,999.99, THEN THE API SHALL return HTTP 400, store no change to the Payment, and THE Frontend SHALL show an error message indicating the amount is invalid.
10. IF a Payment date is not a valid calendar date in YYYY-MM-DD format or the type is neither deposit nor instalment, THEN THE API SHALL return HTTP 400 and store no change to the Payment.
11. WHEN the Migration runs, THE Migration SHALL convert each existing Deposit value greater than zero into one Payment of type deposit dated at the Migration run date, and SHALL leave Items whose Deposit is zero or empty without a Payment.
12. WHEN the sum of Payments is greater than Jumlah, THE Frontend SHALL show Baki as a negative value (for example "-RM 50.00") together with a visible overpayment warning, replacing the v1 behavior that clamped Baki at zero.
13. WHEN a Vendor's balance due date is earlier than today's date (device local date) and Baki is greater than zero, THE Frontend SHALL mark the Vendor as overdue with a visible overdue label.
14. THE Frontend SHALL show the total of all Payments and the total Baki across all Vendors and WAJIB costs in the Ringkasan budget totals, where the total Baki is the sum of the individual Baki values including negative values.
15. FOR ALL Vendors and WAJIB costs, Baki SHALL equal Jumlah minus the sum of Payment amounts after any sequence of Payment additions and removals (invariant property), with amounts calculated in whole sen so that no rounding error occurs.

### Deferred: Receipt Attachments (was Requirement 12)

**User Story:** As a planner, I want to attach receipts to vendors and payments, so that proof of payment is stored safely with the record.

#### Acceptance Criteria

1. WHEN a User selects a file to attach to a Vendor or to a Payment, THE Frontend SHALL upload it as an Attachment linked to that Vendor or Payment and show the Attachment in the list within 2 seconds of the API confirming the upload.
2. WHEN the API receives an Attachment upload, THE API SHALL accept the file only if its content signature (magic bytes) identifies it as JPEG, PNG, WebP, HEIC or PDF, regardless of file extension or declared content type.
3. IF an Attachment's content signature does not identify JPEG, PNG, WebP, HEIC or PDF, THEN THE API SHALL return HTTP 415, store no object, create no Attachment record, and leave existing Attachments unchanged.
4. IF an Attachment is larger than 10 MB (10,485,760 bytes) at the time it reaches the API or Storage_Bucket, THEN THE API SHALL return HTTP 413, store no object (deleting any object already uploaded), and create no Attachment record.
5. IF a Vendor already has 20 Attachments (counting Attachments linked to the Vendor and to its Payments), THEN THE API SHALL reject a further upload with HTTP 409, store no object, and create no Attachment record.
6. WHEN a User selects a JPEG, PNG or WebP image larger than 1.5 MB (1,572,864 bytes), THE Frontend SHALL compress it in the browser to at most 1.5 MB before upload.
7. IF a JPEG, PNG or WebP image is still larger than 1.5 MB after compression, THEN THE Frontend SHALL NOT upload it, SHALL show a Malay error message stating the file is too large, and SHALL keep the other fields of the Vendor unchanged.
8. WHEN a User selects a HEIC file, THE Frontend SHALL upload it without browser compression, using the API request path if the file is 4 MB (4,194,304 bytes) or smaller and the signed upload URL path if it is larger, up to the 10 MB limit.
9. WHEN a User selects a PDF larger than 4 MB (4,194,304 bytes), THE Frontend SHALL upload it using a signed upload URL issued by the API, so that the file does not pass through the Vercel request body limit of 4.5 MB.
10. WHEN a User requests a signed upload URL, THE API SHALL issue a URL for a server-generated random object path that expires within 5 minutes (300 seconds) and is valid for one object.
11. WHEN a signed upload completes, THE Frontend SHALL notify the API, and THE API SHALL verify within 10 seconds that the object exists in the Storage_Bucket, read its leading bytes to check the content signature, check its size is 10 MB or less, and only then create the Attachment record and return success.
12. IF verification of a signed upload fails because the object is missing, has an unaccepted content signature or exceeds 10 MB, THEN THE API SHALL delete the object from the Storage_Bucket, create no Attachment record, and return HTTP 415 for a content signature failure, HTTP 413 for an oversize failure or HTTP 404 for a missing object.
13. IF a signed upload URL was issued and no completion notification arrives within 1 hour, THEN THE API SHALL treat the object as orphaned and delete it from the Storage_Bucket on the next cleanup run, which SHALL run at least once every 24 hours.
14. THE Storage_Bucket SHALL be private and SHALL deny all read requests that do not carry a signed URL issued by the API.
15. WHEN an authenticated User requests an Attachment, THE API SHALL return a signed download URL that expires within 5 minutes (300 seconds), or stream the file through the API.
16. IF a request for an Attachment, a signed upload URL or an Attachment deletion carries no valid Session, THEN THE API SHALL return HTTP 401 and return no file content or URL.
17. THE API SHALL generate every object path from random server-generated values without using the user-supplied file name, and SHALL store the original file name only as metadata limited to 255 characters with path separators and control characters removed.
18. WHEN a User deletes an Attachment, THE API SHALL remove the object from the Storage_Bucket and the Attachment record, and write an Activity_Log entry with User, action, target Vendor or Payment, and UTC timestamp.
19. IF removal of the object from the Storage_Bucket fails during Attachment deletion, THEN THE API SHALL keep the Attachment record, write no Activity_Log entry, and return an error so the Frontend shows a Malay error message.
20. THE Frontend SHALL show for each Attachment a thumbnail (images) or file icon (PDF), the file name and the size in KB or MB, and WHEN a User selects the Attachment, THE Frontend SHALL open it in a new browser tab.
21. IF an upload fails for any reason, THEN THE Frontend SHALL show a Malay error message within 2 seconds of the failure, keep the other fields of the Vendor unchanged, and allow the User to retry.
22. THE API SHALL never include the Supabase service_role key or a permanent (non-expiring) storage URL in any response to the Frontend.

### Deferred: Timeline Relative to Akad Date (was Requirement 13)

**User Story:** As a planner, I want a timeline of tasks by months before the wedding, so that I know what to do and when.

#### Acceptance Criteria

1. THE Frontend SHALL provide a Timeline view that groups Timeline_Tasks by lead time, with groups ordered from the longest lead time to the shortest. Group headings SHALL read "N bulan sebelum" for month lead times and "N hari sebelum" for day lead times. A lead time of 0 to 6 days SHALL appear under "Minggu akad".
2. THE API SHALL store each Timeline_Task with a title of 1 to 120 characters after trimming whitespace, a lead time, a lead time unit (days or months) and a done flag. The lead time SHALL be a whole number from 0 to 730 days or from 0 to 36 months. THE API SHALL store no more than 200 Timeline_Tasks.
3. THE API SHALL calculate each Timeline_Task's due date as the Akad_Date minus its lead time, using calendar dates in Malaysia time (UTC+8). WHEN subtracting months gives a day that does not exist in the target month, THE API SHALL use the last day of that month (for example 31 Mei 2027 minus 1 month gives 30 April 2027).
4. WHERE a Timeline_Task has a fixed due date override in YYYY-MM-DD format, THE API SHALL use the override as the due date and not the calculated date, including after the Akad_Date changes.
5. WHEN a User adds, renames, deletes, reorders, moves to another lead time or marks done a Timeline_Task, THE Frontend SHALL send the change to the API and show the updated Timeline view. Reordering SHALL be possible with up/down buttons, and the order within a lead time group SHALL persist after reload.
6. WHEN the Timeline_Task list has never been seeded, THE API SHALL seed the default Timeline_Tasks, with Malay titles, once on first setup, calculated from the Akad_Date at that time. Seeded tasks SHALL include an SPPIM application task with a lead time of no more than 90 days and an HIV test task with a lead time of no more than 6 months. THE API SHALL NOT seed again after a User deletes seeded tasks.
7. WHEN a Timeline_Task's due date is earlier than today (Malaysia time) and the task is not done, THE Frontend SHALL highlight the task as overdue. This applies to seeded tasks whose due date is already past at seeding. A task due today SHALL NOT be highlighted as overdue.
8. WHEN a Timeline_Task's due date is from today up to and including 14 days after today (Malaysia time) and the task is not done, THE Frontend SHALL highlight the task as due soon.
9. WHERE a Timeline_Task is linked to an Item, THE Frontend SHALL show the Item's current label and a link that navigates to the Item's Section.
10. WHERE a Timeline_Task is linked to an Item, WHEN the Item's checkbox is ticked, THE Frontend SHALL mark the Timeline_Task as done, and WHEN the checkbox is unticked, THE Frontend SHALL mark the Timeline_Task as not done, within 1 second and without a page reload.
11. IF a Timeline_Task is linked to an Item that is deleted, THEN THE API SHALL keep the Timeline_Task with its title, due date and done flag, and clear the link. THE Frontend SHALL then show the task without an Item label or link.
12. THE Frontend SHALL show the count of overdue Timeline_Tasks in Ringkasan, showing 0 when there are none, and SHALL update the count within 1 second of any change to a task's done flag, due date or deletion.
13. WHEN the Akad_Date is saved, THE Frontend SHALL show the recalculated due dates and overdue and due soon highlights in the next render of the Timeline view without the User editing individual tasks. Tasks with a due date override SHALL keep their override date.
14. THE Frontend SHALL include each Timeline_Task in the overall progress bar's total and done counts exactly once. A Timeline_Task linked to an Item SHALL NOT add a second count for that Item.
15. IF a Timeline_Task is submitted with an empty or over-length title, a lead time that is not a whole number within the range in criterion 2, or an override date that is not a valid YYYY-MM-DD calendar date, THEN THE API SHALL reject the request with HTTP 400 and an error message indicating the invalid field. THE API SHALL keep the previously saved Timeline_Task unchanged.

### Deferred: Activity view (from Requirement 8)

2. WHEN a User adds or removes a Payment or Attachment, THE API SHALL write one Activity_Log entry containing the User's username, the action, the Item_ID of the owning Vendor or WAJIB cost, the Payment or Attachment identifier, and a UTC timestamp. The entry for a Payment SHALL include its amount. The entry for an Attachment SHALL include its file name.
6. WHEN a User opens the activity view, THE Frontend SHALL list the 100 most recent Activity_Log entries, newest first, with Malay labels. Each entry SHALL show the User, the action, the target label and the time in Malaysia time (UTC+8).
7. WHEN the activity view has more than 100 entries, THE Frontend SHALL provide a control to load the next 100 older entries. The control SHALL be hidden once no older entries remain.
8. IF the Activity_Log has no entries, THEN THE Frontend SHALL show a Malay message in the activity view stating that there is no activity yet.

### Deferred: Tests (from Requirement 16)

8. THE test suite SHALL include checks for the following (Requirements 11 and 12):
   - Baki equals Jumlah minus the sum of Payment amounts, including the case of no Payments;
   - Payment validation rejects each invalid input with HTTP 400;
   - an Attachment at each limit (type, size and count) is accepted, and one beyond each limit is rejected.
9. THE test suite SHALL include checks for the following (Requirement 13):
   - Timeline_Task due dates for a given Akad_Date;
   - recalculation after the Akad_Date changes;
   - overdue and due-soon classification at the boundary days;
   - completing a Timeline_Task updates its linked Item, and completing the linked Item updates the Timeline_Task.
