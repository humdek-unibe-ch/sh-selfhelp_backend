# `profile` style

Audience: Developers and CMS administrators.
Status: active.
Applies to: TPF Workbench (self-service account management, `@tpfwb/shared`, frontend renderer).
Last verified: 2026-12-18 (German profile texts of the activity switch, F720); 2026-12-17 (`activity_share_label`, `activity_share_description`; D321); 2026-12-09 (the field flag is `translatable` (was `display`)); 2026-06-05.
Source of truth: `IProfileStyle` in `@tpfwb/shared`, `ProfileStyle.tsx`, `App\Service\Auth\ProfileService`, and `App\Controller\Api\V1\Auth\ProfileController`.

## Summary

A complete self-service account page for the signed-in user. It shows account
information and provides five actions: change display name, change timezone,
change password, manage communication preferences (notifications/emails), and
delete the account. The CMS also holds copy for an activity share switch
(`activity_share_label`, `activity_share_description`). Every label, description, button, success message, and error
message is CMS-managed and translatable, so the whole page can be localised
without code.

- **Category:** auth
- **Can have children:** no
- **Renderer:** `tpfwb-frontend/src/app/components/frontend/styles/ProfileStyle.tsx`
- **Shared type:** `tpfwb-shared/src/types/styles/auth.ts` (`IProfileStyle`)
- **Backend:** `App\Service\Auth\ProfileService` (via `App\Controller\Api\V1\Auth\ProfileController`)

## For administrators

Place a single `profile` section on a logged-in-only page. Because it bundles
several panels, the field list is large but organised by panel — you only need
to translate the labels for the panels you keep. Appearance fields let you show
the panels as an **accordion** or as plain stacked cards, set columns, and pick
a card variant/radius/shadow.

Each action panel has its own labels, a success message, and per-error messages
(e.g. "current password wrong", "passwords do not match") so users get precise
feedback in their language.

## For developers

`ProfileStyle.tsx` renders the panels and calls `ProfileController` endpoints,
which delegate to `ProfileService` for the actual mutations (name, timezone,
password, deletion). All copy is read from the style fields with safe fallbacks.
The account-info panel renders read-only user data returned by the backend.

## Fields by panel

`translatable`: content/label fields are translatable (`1`); appearance toggles are
config (`0`). Exact defaults live in the DB / `admin/styles/schema` endpoint.

### Account information (read-only)

`profile_title` (page heading), `profile_account_info_title`, and the labels
`profile_label_email`, `profile_label_username`, `profile_label_name`,
`profile_label_created`, `profile_label_last_login`, `profile_label_timezone`.

### Change display name

`profile_name_change_title`, `profile_name_change_description`,
`profile_name_change_label`, `profile_name_change_placeholder`,
`profile_name_change_button`, `profile_name_change_success`, and the errors
`profile_name_change_error_required`, `profile_name_change_error_invalid`,
`profile_name_change_error_general`.

### Change timezone

`profile_timezone_change_title`, `profile_timezone_change_description`,
`profile_timezone_change_label`, `profile_timezone_change_placeholder`,
`profile_timezone_change_button`, `profile_timezone_change_success`, and the
errors `profile_timezone_change_error_required`,
`profile_timezone_change_error_general`.

### Change password

`profile_password_reset_title`, `profile_password_reset_description`, the field
labels `profile_password_reset_label_current` / `_new` / `_confirm`, the
matching placeholders `profile_password_reset_placeholder_current` / `_new` /
`_confirm`, the `profile_password_reset_button`,
`profile_password_reset_success`, and the errors
`profile_password_reset_error_current_required`, `_current_wrong`,
`_new_required`, `_confirm_required`, `_mismatch`, `_weak`, `_general`.

### Communication preferences (issue #29)

`profile_communication_preferences_title`,
`profile_communication_preferences_description`,
`profile_receive_notifications_label`, `profile_receive_notifications_description`,
`profile_receive_emails_label`, `profile_receive_emails_description`,
`profile_communication_preferences_button`,
`profile_communication_preferences_success`, and
`profile_communication_preferences_error_general`.

Two toggles let the user control whether the backend may send them **scheduled
notifications** and **(non-essential) emails**. The scheduled-job executor
enforces these at delivery time: jobs with `delivery_policy =
respect_user_preferences` are skipped for a user who disabled that channel,
while `required_system` account/security mail is always delivered. The backend
delivery preference is independent of the OS push-notification permission (it
does not request OS permission and does not delete the device push token). Saved
through `PUT /auth/user/communication-preferences`
(`ProfileService::updateCommunicationPreferences`).

### Activity share

`activity_share_label` (default English "Share my activity with the study team";
German `de-CH` "Meine Aktivität mit dem Studienteam teilen")
and `activity_share_description` (default English "Which pages you open and how
long you stay. You can change this at any time."; German `de-CH` "Welche Seiten
Sie öffnen und wie lange Sie dort bleiben. Sie können das jederzeit ändern.").
Both are translatable `text` fields linked to `profile`, seeded on
`profile-sys-profile`. The preference is saved through
`PUT /auth/user/activity-preference` (`ProfileService::setActivityChoice`).
The layers that decide whether a switch is shown are in
[activity-tracking.md](../../../developer/activity-tracking.md).

### Delete account

`profile_delete_title`, `profile_delete_description`,
`profile_delete_alert_text`, `profile_delete_modal_warning`,
`profile_delete_label_email`, `profile_delete_placeholder_email`,
`profile_delete_button`, `profile_delete_success`, and the errors
`profile_delete_error_email_required`, `profile_delete_error_email_mismatch`,
`profile_delete_error_general`. Deletion requires the user to retype their email
as confirmation.

### Appearance (config)

`profile_use_accordion`, `profile_accordion_multiple`,
`profile_accordion_default_opened`, `profile_gap`, `profile_columns`,
`profile_variant`, `profile_radius`, `profile_shadow`.

### Generic alerts

`alert_success`, `alert_fail`, `alert_del_success`, `alert_del_fail`.

## Related files

| File | Purpose |
|------|---------|
| `src/Service/Auth/ProfileService.php` | Name/timezone/password/communication-preferences/delete operations. |
| `src/Controller/Api/V1/Auth/ProfileController.php` | Profile endpoints. |
| `migrations/Version20260605083956.php` | Seeds the communication-preferences CMS fields/translations. |
| `migrations/Version20261217075246.php` | Seeds `activity_share_label` and `activity_share_description` on `profile`. |
| `tpfwb-frontend/.../styles/ProfileStyle.tsx` | Web renderer. |
| `tpfwb-mobile/components/styles/auth/Profile.tsx` | Mobile CMS renderer (+ `CommunicationPreferences.tsx`). |

## Related references

- [_conventions.md](../_conventions.md) — common fields.
- [index.md](../index.md) — full style catalog.
