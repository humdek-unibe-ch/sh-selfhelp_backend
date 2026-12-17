# CMS Preferences and Timezones

- **Audience:** backend developers.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-17 (`firebase_config` is gone; Firebase keys live on `firebase_apps`, D315, F695); 2026-12-16 (`request_log_retention_days`, D317); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: effective default uses cached `live_language_ids`; marked languages cannot be the default); 2026-12-10 (the mobile update texts are system texts); 2026-12-09 (the preferences are `page_properties`; the default language must be a language of the install; the lowest live language is cached); 2026-12-03 (mobile update texts moved to `tpfwb-mobile-config`; earlier: the effective default is read through `TranslationResolver`; the lowest real language is cached).
- **Source of truth:** `src/Service/CMS/CmsPreferenceService.php`, `src/Service/CMS/Admin/AdminCmsPreferenceService.php`, `src/Service/CMS/Admin/PageFieldService.php`, `src/Service/Core/QueuedJobTimezoneAdjustmentService.php`.

## Where the preferences live

Instance preferences are page fields of the system page `tpfwb-cms-preferences` (`CmsPreferenceService::TPFWB_CMS_PREFERENCES_KEYWORD`), stored in `page_properties` (the value of a property has no language). There is no preferences table. See `concepts/concepts.md`, "Settings pages".

| Field | Meaning | Read with |
| --- | --- | --- |
| `default_language_id` | The CMS default language: the id of a live language of the install. A value that names no language, or a marked language, is refused with `400 language_unknown` (`PageFieldService`). | `getDefaultLanguageId()` (raw, may be null), `getEffectiveDefaultLanguageId()` (the setting when it names a live language, else the lowest live id) |
| `default_timezone` | Id of a `timezones` lookup row (IANA code such as `Europe/Zurich`). | `getDefaultTimezoneId()`, `getDefaultTimezone()`, `getDefaultTimezoneCode()` (falls back to `Europe/Zurich`) |
| `anonymous_users` | Number of anonymous users. | `getAnonymousUsers()` |
| `request_log_retention_days` | Days to keep `api_request_logs` rows. Default 90. `0` keeps them for ever. | `getRequestLogRetentionDays()` |

Firebase keys that send push are not a preference: they are `firebase_apps` rows ([push-notifications.md](push-notifications.md)).

Mobile update-screen texts are not preferences: they are system texts `mobile.update_*`
(see [26-texts.md](../reference/api/26-texts.md)).

Code that reads a per-language text does not read the default language here: it asks `TranslationResolver` for the chain (`chain()`, `effectiveDefaultLanguageId()`), which calls `getEffectiveDefaultLanguageId()` (rule 2.8, [cms-translation.md](cms-translation.md)). `getDefaultLanguageId()` (the raw setting) is read only by the preference services and `LanguageService`. `tests/Unit/Architecture/TranslationFallbackGuardTest.php` enforces both, with a short recorded allowlist for code that needs the default language as an identity, not as text. No `?? 1` (rule 2.7).

## Reading and caching

`CmsPreferenceService::getCmsPreferences()` reads the preference fields in one query and caches them in category `cms_preferences`, scoped to the preferences page. When the page is missing it returns defaults (timezone `Europe/Zurich`, request-log retention 90, everything else empty).

`getEffectiveDefaultLanguageId()` returns the setting when it names a live language (checked against the cached list `live_language_ids` of the `languages` category, owned by `CmsPreferenceService::liveLanguageIds()`); otherwise the lowest live id from `LanguageRepository::findLowestLiveLanguageId()`, kept as the list entry `lowest_language_id` of the same category (adding, changing, marking or restoring a language in the language admin clears the category lists). A marked language cannot become the default (`400 language_unknown`).

`AdminCmsPreferenceService::getCmsPreferences()` adds the default language object for the admin.

## Writing

Preferences are edited like any page: the admin page editor saves the fields of `tpfwb-cms-preferences`. After a save of that page, `AdminPageService` empties every cache category, because the default language and timezone feed almost every cached result.

## API

| Route | Permission | What |
| --- | --- | --- |
| `GET /admin/cms-preferences` | `admin.cms_preferences.read` | `id`, `default_language_id`, `default_language` (`id`, `locale`, `language` or null), `anonymous_users`, `default_timezone`, `request_log_retention_days` |
| `PUT /auth/user/timezone` | signed in | Body `{ "timezone_id": <lookup id> }`; sets the caller's timezone |

## Timezones

- Every time is stored in UTC; output is converted to the CMS timezone (`getDefaultTimezoneCode()`) where the API does so (rule 2, schema changes 4).
- A user has `users.id_timezones` (a `timezones` lookup). Without one the CMS default applies.
- A user's timezone change moves their queued future jobs to the same local time: `ProfileService` calls `QueuedJobTimezoneAdjustmentService::adjustForUser()`. Only jobs planned for a local wall-clock time move. New scheduling code goes through `ActionScheduleCalculatorService` (rule 6.2c). See [11-scheduled-jobs.md](11-scheduled-jobs.md).

Related: [cms-translation.md](cms-translation.md), [17-global-cache-system.md](17-global-cache-system.md).
