# Push notifications

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (devices, Firebase apps per app id, send to every device, opened, `prompt_ref`, erase; D315, D305, F421, F695).
Source of truth: `src/Service/Push/`, `src/Service/Core/NotificationJobExecutor.php`, `src/Service/Core/FirebaseMessagingClient.php`, `src/Controller/Api/V1/Auth/DeviceController.php`, `src/Controller/Api/V1/Frontend/NotificationController.php`, `src/Controller/Api/V1/Admin/AdminPushController.php`, `src/Service/Core/UserDataCleanerService.php`, `migrations/Version20261217063728.php`.

The app registers one native Firebase token per device. An instance keeps one encrypted Firebase key per app. A push job sends to every device of its recipient with the key whose `app_id` matches that device. A tap is recorded. A later form save after that tap may store the job on the record.

## Devices

`devices` holds one row per token: `id_users`, `app_id` (the bundle id or package name the app reports), `platform` (`ios` or `android`), unique `token`, optional `device_name`, `os_version` and `app_version`, `created_at`, `last_seen_at`. `users.device_token` is gone.

`POST /cms-api/v1/auth/devices` (signed in, as `/auth/user/timezone`) registers the caller's device. The same token from another user moves the row to the caller and sets `last_seen_at` to now. `POST /cms-api/v1/auth/devices/remove` removes only the caller's own row. `POST /cms-api/v1/auth/logout` with `device_token` removes that device of the caller. Routes: [01-authentication.md](../reference/api/01-authentication.md).

## Firebase apps

`firebase_apps` holds one live row per `app_id`: `label`, `project_id` (from the key), `service_account` encrypted with `PluginSettingsCrypto` (prefix `enc:v1:`), `key_hint` (last four characters of `private_key_id`), `created_at`, `updated_at`, and the delete marker (`deleted_at`, `id_deleted_by_users`). `app_id` is unique among live rows in the service.

Admin routes under `/cms-api/v1/admin/push/apps` need `admin.push.read` to read and `admin.push.update` to write (update implies read). The answer never holds the key. See [push.md](../reference/api/push.md). The CMS preference field `firebase_config` is gone; `GET /admin/cms-preferences` does not return it.

A key that is not JSON, or that has no non-empty `project_id`, `client_email`, `private_key` or `private_key_id`, is `400 firebase_key_invalid`. A live row with the same `app_id` is `409 name_taken`. Delete marks the row; restore brings it back, or `409 name_taken` while another live row holds the `app_id`. History (`GET /admin/push/apps/{id}/history`, kind `firebase_app`) stores a key change as `changed (…<hint>)`, never the value.

## Sending

A notification job gets one `scheduled_job_recipients` row with channel `notification` when it is created. `NotificationJobExecutor::execute()` sends to every device of each notification recipient (or of the job's user when there is no such row). A recipient who turned notifications off is skipped unless the job is required.

For each device, `FirebaseAppService::credentialsFor($appId)` loads the live key. No matching key: the device is skipped and counted as `no_key`. Otherwise `FirebaseMessagingClient::send()` posts to Firebase HTTP v1 with `notification {title, body}` and `data {"url": <job url or "">, "job": <job public id>}`. Access tokens are cached per `client_email` for their lifetime minus 60 seconds.

An FCM answer `UNREGISTERED` or HTTP `404` removes that device. The job succeeds when at least one device answered `ok`. There is no retry (at most once). With no device it fails with `no_device`; with devices but no key it fails with `no_key`. The transaction line names the counts `sent`, `no_key`, `unregistered`, `error`.

Tests never call Firebase: they use a double of `FirebaseMessagingClient`.

## Opened and the prompt on a record

`POST /cms-api/v1/notifications/opened` with `{ "job": <job public id> }` sets `scheduled_job_recipients.opened_at` when the caller is a notification recipient of that job and it is not already set. The answer is `{ "opened": true }`. An unknown job, another person's job, or a second open answers `{ "opened": false }` and writes nothing.

`POST /forms/submit` and `PUT /forms/update` accept optional `prompt` (a job public id). When the caller is a notification recipient of that job, the record's `prompt_ref` is `job:<job id>`. Otherwise the key is ignored: no error, no write. A write without `prompt` leaves `prompt_ref` as it was. A write with another valid prompt replaces it. `prompt_ref` means the record was saved after that push was opened. It does not mean the push caused the save.

A plugin passes the same public id as the last named parameter of `PluginRecordWriterInterface::saveFor(..., prompt:)`. The host stores `prompt_ref` only when the actor is the owner and that owner is a notification recipient of the job. A manager writing for that owner does not store it. `saveWithoutOwner()` takes no prompt: a visitor is never a recipient. The plugin API version stays `0.1.0`.

The participant timeline shows a `job_opened` event at `opened_at` ([07-admin-users.md](../reference/api/07-admin-users.md)).

## Erase

`UserDataCleanerService::removeData()` deletes the person's devices with the rest of their data. Logout with `device_token` removes that device only.

## Keys stay secret

The stored column is encrypted. No route returns the key. `ApiRequestLoggerService::maskSecrets()` hides the exact key `service_account`, so the request log does not keep the JSON. History names only the hint.
