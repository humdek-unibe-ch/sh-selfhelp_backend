# CMS Preferences and Timezones

- **Audience:** backend developers.
- **Status:** active.
- **Applies to:** SelfHelp 2 backend 0.2.0.
- **Last verified:** 2026-12-03 (mobile update texts moved to `sh-mobile-config`; earlier: the effective default is read through `TranslationResolver`; the lowest real language is cached).
- **Source of truth:** `src/Service/CMS/CmsPreferenceService.php`, `src/Service/CMS/Admin/AdminCmsPreferenceService.php`, `src/Service/CMS/Admin/PageFieldService.php`, `src/Service/Core/QueuedJobTimezoneAdjustmentService.php`.

## Where the preferences live

Instance preferences are page fields of the system page `sh-cms-preferences` (`CmsPreferenceService::SH_CMS_PREFERENCES_KEYWORD`), stored in `pages_fields_translation` on the language-independent row (id 1). There is no preferences table. See `concepts/concepts.md`, "Settings pages".

| Field | Meaning | Read with |
| --- | --- | --- |
| `default_language_id` | The CMS default language. Never the language-independent row: saving `1` is refused with 400 (`PageFieldService`). | `getDefaultLanguageId()` (raw, may be null), `getEffectiveDefaultLanguageId()` (the setting, else the real language with the lowest id) |
| `default_timezone` | Id of a `timezones` lookup row (IANA code such as `Europe/Zurich`). | `getDefaultTimezoneId()`, `getDefaultTimezone()`, `getDefaultTimezoneCode()` (falls back to `Europe/Zurich`) |
| `anonymous_users` | Number of anonymous users. | `getAnonymousUsers()` |
| `firebase_config` | Firebase configuration text for push. | `getFirebaseConfig()` |

Mobile update-screen texts are not preferences: they live on the separate configuration
page `sh-mobile-config` (see [cms-translation.md](cms-translation.md)).

Code that reads a per-language text does not read the default language here: it asks `TranslationResolver` for the chain (`chain()`, `effectiveDefaultLanguageId()`), which calls `getEffectiveDefaultLanguageId()` (rule 2.8, [cms-translation.md](cms-translation.md)). `getDefaultLanguageId()` (the raw setting) is read only by the preference services and `LanguageService`. `tests/Unit/Architecture/TranslationFallbackGuardTest.php` enforces both, with a short recorded allowlist for code that needs the default language as an identity, not as text. No `?? 1` (rule 2.7).

## Reading and caching

`CmsPreferenceService::getCmsPreferences()` reads all four fields in one query and caches them in category `cms_preferences`, scoped to the preferences page. When the page is missing it returns defaults (timezone `Europe/Zurich`, everything else empty).

`getEffectiveDefaultLanguageId()` returns the setting when it names a real language; otherwise the lowest real language id, read once with `LanguageRepository::findLowestRealLanguageId()` and kept as the list entry `lowest_real_language_id` of the `languages` cache category (a list, so adding, changing or deleting a language in the language admin clears it).

`AdminCmsPreferenceService::getCmsPreferences()` adds the default language object for the admin.

## Writing

Preferences are edited like any page: the admin page editor saves the fields of `sh-cms-preferences`. After a save of that page, `AdminPageService` empties every cache category, because the default language and timezone feed almost every cached result.

## API

| Route | Permission | What |
| --- | --- | --- |
| `GET /admin/cms-preferences` | `admin.cms_preferences.read` | `id`, `default_language_id`, `default_language` (`id`, `locale`, `language` or null), `anonymous_users`, `firebase_config`, `default_timezone` |
| `PUT /auth/user/timezone` | signed in | Body `{ "timezone_id": <lookup id> }`; sets the caller's timezone |

## Timezones

- Every time is stored in UTC; output is converted to the CMS timezone (`getDefaultTimezoneCode()`) where the API does so (rule 2, schema changes 4).
- A user has `users.id_timezones` (a `timezones` lookup). Without one the CMS default applies.
- A user's timezone change moves their queued future jobs to the same local time: `ProfileService` calls `QueuedJobTimezoneAdjustmentService::adjustForUser()`. Only jobs planned for a local wall-clock time move. New scheduling code goes through `ActionScheduleCalculatorService` (rule 6.2c). See [11-scheduled-jobs.md](11-scheduled-jobs.md).

Related: [cms-translation.md](cms-translation.md), [17-global-cache-system.md](17-global-cache-system.md).
