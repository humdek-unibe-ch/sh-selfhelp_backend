# Push apps and notifications

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (admin Firebase apps, `POST /notifications/opened`; D315, F421, F695).
Source of truth: `src/Controller/Api/V1/Admin/AdminPushController.php`, `src/Service/Push/FirebaseAppService.php`, `src/Controller/Api/V1/Frontend/NotificationController.php`, `src/Service/Push/PushOpenService.php`, `config/schemas/api/v1/requests/admin/push/`, `config/schemas/api/v1/responses/admin/push/`, `config/schemas/api/v1/requests/frontend/notification_opened.json`.

How push is sent is in [push-notifications.md](../../developer/push-notifications.md). Device register and logout are in [01-authentication.md](01-authentication.md).

Every answer uses the standard envelope (`status`, `message`, `error`, `logged_in`, `meta`, `data`). An app item has exactly `id`, `app_id`, `label`, `project_id`, `key_hint`, `created_at`, `updated_at`. No answer holds `service_account` or `private_key`.

## Admin Firebase apps

| Route | Permission | Body / query | Answer | Errors |
| --- | --- | --- | --- | --- |
| `GET /cms-api/v1/admin/push/apps` | `admin.push.read` | — | `{ "apps": [ <item> ] }` of live apps | |
| `POST /cms-api/v1/admin/push/apps` | `admin.push.update` | `{ "app_id", "label", "service_account" }` (`service_account` is the JSON text of the key) | the app item, `201` | `400 firebase_key_invalid` when the text is not a service-account object with non-empty `project_id`, `client_email`, `private_key` and `private_key_id`; `409 name_taken` when a live app already has that `app_id` |
| `PUT /cms-api/v1/admin/push/apps/{id}` | `admin.push.update` | `{ "label"?, "service_account"? }` | the app item | as above; `404` when missing or marked |
| `DELETE /cms-api/v1/admin/push/apps/{id}` | `admin.push.update` | — | `{ "deleted": true }` | `404` |
| `POST /cms-api/v1/admin/push/apps/{id}/restore` | `admin.push.update` | — | the app item | `404`; `409 name_taken` while a live app holds the `app_id` |
| `GET /cms-api/v1/admin/push/apps/{id}/history` | `admin.push.read` | `page`, `page_size` | history of kind `firebase_app` | `404` |

The stored key is encrypted (`enc:v1:`). History names a key change `changed (…<hint>)` with the last four characters of `private_key_id`. The request log masks the key `service_account`.

## Open a push

`POST /cms-api/v1/notifications/opened` is signed in. Body `{ "job": <job public id> }`. Answer `{ "opened": true }` when this caller is a notification recipient of that job and had not opened it. Otherwise `{ "opened": false }` and nothing is written. A malformed body is `400 request_invalid`.
