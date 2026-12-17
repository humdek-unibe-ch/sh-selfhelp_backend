<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Architecture layers (Deptrac)

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-16 (section Time: system time from `ClockInterface`, a person's time from `UserClock`, guard `ClockGuardTest`, D320); 2026-12-10 (`RequestContext::requestedLanguageId()`, `RequestLanguage`, message keys resolved only in `ApiResponseFormatter`, task `2026-12-04-text-store` part 3); 2026-12-09 (the baseline is empty: the two field translation repositories are gone with the text store (F575)); 2026-12-08 (state after task `2026-12-08-architecture-cleanup`: baseline of two entries, class sizes).
Source of truth: `deptrac.yaml`, `deptrac.baseline.yaml`, `src/Http/RequestContext.php`, `src/Service/Text/RequestLanguage.php`, `src/Http/FileResponse.php`, `src/Service/CMS/DeliveredFile.php`, `src/Service/Core/UserClock.php`, `tests/Unit/Architecture/ClockGuardTest.php`, and `composer deptrac` in this repository.

Deptrac enforces the backend layer rules of `concepts/rules.md` **1.4b**.
It runs in the same CI job as PHPStan (`core-backend-check`) and fails on
any new layer break. The baseline is empty: the two old breaks (the field
translation repositories) went with those classes when the text store replaced
the field translation tables (F575).

## Layers

| Layer | Collects | May depend on | Must not depend on |
| --- | --- | --- | --- |
| `Controller` | `App\Controller\` | `Service`, `ApiResponseFormatter`, `Entity`, `HttpStatus`, `HttpRequest`, `Infrastructure`, `Vendor` | `Repository`, `Persistence` |
| `Service` | `App\Service\` except `ApiResponseFormatter` | `Service`, `ApiResponseFormatter`, `Repository`, `Entity`, `Persistence`, `HttpStatus`, `Infrastructure`, `Vendor` | `HttpRequest`, `Controller` |
| `ApiResponseFormatter` | `App\Service\Core\ApiResponseFormatter` | `Service`, `Entity`, `HttpStatus`, `HttpRequest`, `Infrastructure`, `Vendor` | (named exception: may build responses) |
| `Repository` | `App\Repository\` | `Entity`, `Persistence`, `Vendor`, `Infrastructure` | `Service`, `Controller` |
| `Entity` | `App\Entity\` | `Entity`, `Repository` (Doctrine `repositoryClass` only), `Vendor` | `Service`, `Controller` |
| `Persistence` | `Doctrine\ORM\EntityManagerInterface`, `Doctrine\ORM\QueryBuilder`, `Doctrine\DBAL\Connection`, `Doctrine\DBAL\Query\QueryBuilder`, `Doctrine\Persistence\ManagerRegistry` | (external tokens) | — |
| `HttpStatus` | `Symfony\Component\HttpFoundation\Response`, `Symfony\Component\HttpFoundation\File\UploadedFile` | (external tokens) | — |
| `HttpRequest` | `Request`, `RequestStack`, `JsonResponse`, `BinaryFileResponse`, `StreamedResponse`, `ResponseHeaderBag`, everything under `Symfony\Component\HttpKernel\` | (external tokens) | — |
| `Infrastructure` | every other `App\` class (`Command`, `EventListener`, `Http`, `Security`, `Plugin`, `Routing`, `Util`, `Navigation`, `Doctrine`, `DataFixtures`, `Exception`, …) | all App layers plus Persistence / HTTP / Vendor | — |
| `Vendor` | locked production package roots (`Symfony\`, `Doctrine\`, `Psr\`, `JsonSchema\`, `Lexik\`, `JWadhams\`, `Composer\`, `Nelmio\`, `Jfcherng\`, `Mustache\`, `Predis\`, `Twig\`, `Monolog\`, `Egulias\`, `Lcobucci\`), excluding the Persistence and HTTP tokens above | (external tokens) | — |

## Allowed exceptions

- **`Response` status-code constants** and **`UploadedFile`** in services (`HttpStatus`): decided 2026-12-07; services must not take request objects or build responses.
- **`repositoryClass` on entities**: naming the repository in the Doctrine mapping attribute is not a runtime call; Entity → Repository is allowed for that.
- **`ApiResponseFormatter`**: the one service allowed to use `HttpRequest` (builds `JsonResponse`). It is **not** in the baseline; it has its own layer.
- **Unconstrained folders**: everything under `Infrastructure` is not judged as Controller / Service / Repository / Entity. New product code still belongs in the four layers when it fits them.

## The request in a service (request context)

A service never takes a `Request` or a `RequestStack`. What it may know about
the request it runs in comes from one class, `App\Http\RequestContext`
(`src/Http/RequestContext.php`, layer `Infrastructure`), as plain values:

| Method | Answers |
| --- | --- |
| `hasRequest()` | `true` for a web request; `false` in a command, a queue worker or a test without a pushed request |
| `tokenPayload()` | the decoded JWT payload the token authenticator stored on the request (`array`), or `null` |
| `method()`, `path()`, `pathInfo()`, `host()`, `body()` | the HTTP method; the base URL plus the path info (never the query string, which may carry a secret); the path info alone; the host; the raw body |
| `clientAddress()` | the address Symfony resolves: the peer, or the `X-Forwarded-For` address of a trusted proxy (`SYMFONY_TRUSTED_PROXIES`). The login throttle keeps its own, stricter rule in `AuthThrottleService::visitorAddress()` |
| `userAgent()`, `clientType()`, `referrerHost()` | the headers `User-Agent`, `X-Client-Type` and `X-Referrer-Host`, as sent |
| `requestedLanguageId()` | the `language_id` query parameter as a positive whole number, else `null` |

Outside a request every method answers `null` (`false` for `hasRequest()`);
the service decides what that means. The class holds no business rule, calls
no service and keeps no state (it reads the `RequestStack` on every call), so
it needs no reset. Test it with a pushed `Request` (`tests/Unit/Http/RequestContextTest.php`).

Who uses it: `UserContextService` (token payload), `TransactionService` (path),
`RevisionTraceResolver` (is there a request), `DataAccessSecurityService`
(method, address, user agent, path and body of an audit row),
`VariableResolverService` (path info, client type), `PageViewTrackerService`
(address, user agent, host, referrer host) and the token authenticator that
stores the payload (`JWTTokenAuthenticator`, constant `RequestContext::TOKEN_PAYLOAD_ATTRIBUTE`).

**The request language.** "In which language does this request run" has one answer, `App\Service\Text\RequestLanguage::languageId(?int $explicit)`:
the explicit language, else `RequestContext::requestedLanguageId()`, else the signed-in user's language, else the
effective default language. Pages, system texts, server messages and the recheck of a form's condition on submit use
it. A service raises a message as a key (`ServiceException::keyed`, `MessageText`), never as a text in a language it
picked: the key is resolved in `ApiResponseFormatter` only, in `RequestLanguage`'s language
([05-api-patterns.md](05-api-patterns.md#error-handling-pattern)). A mail goes to a recipient, not to the caller, so it
takes the recipient's language first (`MailTemplateService`).

A value that is the **input** of the use case is not read by the service: the
controller reads it and passes it on. `PageController` hands the access mode to
`PageViewTrackerService::recordView(int $pageId, string $mode)`;
`AdminAuditController` builds a `DataAccessAuditFilter` from the query string
and `AdminAuditService::getDataAccessLogs()` takes that value.

Other facts a service used to get from the framework are injected values:
`JsonSchemaValidationService` takes the project directory
(`#[Autowire('%kernel.project_dir%')]`), `PlatformAboutService` takes the
Symfony version (`#[Autowire('%tpfwb.symfony_version%')]`, parameter in
`config/services.yaml`), and `LanguageService` throws `ServiceException`
(code = HTTP status) where it used to build a response.

## Time

A class in `src/` does not read the clock itself: no `time()`, no `microtime()`,
no `date()` or `gmdate()` without a timestamp, no `new DateTime()` /
`new DateTimeImmutable()` meaning "now", no relative `strtotime()`.
`ClockGuardTest` (`tests/Unit/Architecture/ClockGuardTest.php`) fails on those
reads. Its allowlist is empty.

System time comes from the injected `Psr\Clock\ClockInterface` (the Symfony
`clock` service). FrameworkBundle registers it. A service that stamps a moment
for the platform reads `$this->clock->now()`.

A decision about one person comes from `App\Service\Core\UserClock`. It is
built on the same clock: `realNow()` is UTC from `ClockInterface::now()`, and
`now($userId)` adds a test participant's `test_clock_offset_seconds`. Planning
dates, the scheduler wake, conditions and page `valid_until`, reminder windows
and days since last login use that person's time. Moments stored for caches
and `valid_until` are real UTC: a viewer-time moment is noted as
`moment − offsetSeconds`.

An entity never reads the clock. A constructor or method that stamps a time
takes `\DateTimeImmutable $now` (or the named instant). The caller passes
`$this->clock->now()`, or the person's time where the decision is about that
person. A repository never reads the clock: a query that needs "now" takes
`\DateTimeImmutable $now`.

A duration is `hrtime(true)` in nanoseconds, divided by 1 000 000 for
milliseconds. Tests freeze the clock as
[15-testing-guidelines.md](15-testing-guidelines.md#deterministic-time-clocksensitivetrait--mockclock)
describes.

## A file to send

A service that decides to hand a stored file to the client returns a
`DeliveredFile` (`App\Service\CMS\DeliveredFile`: absolute path, name, content
type, and `inline` or `attachment`). The controller draws it with
`App\Http\FileResponse::of($file)`: a `BinaryFileResponse` under the name and
disposition the service chose, answered `private`, `no-store`, `nosniff` and
with a sandboxing `Content-Security-Policy`. `FormFileDelivery::of()` and
`FormListCurrentFileService::fileFromRow()` produce the value for the form file
routes; `PluginRecordFiles` draws the plugin record files the same way, so
every delivery of a person's file carries the same headers.

## Where the HTTP plumbing and shared helpers live

Classes that read or answer HTTP, or that a repository needs, are not in
`App\Service`:

| Class | Namespace | Why |
| --- | --- | --- |
| `JWTService`, `AuthThrottleService`, `AuthAttemptGuard` | `App\Security` | token reading and throttling by address are HTTP plumbing |
| `ApiRequestLoggerService` | `App\EventListener` | a kernel event subscriber |
| `DeletedFilter`, `ActionConfig` | `App\Util` | values a repository uses, so they cannot be services |
| `RequestContext`, `FileResponse` | `App\Http` | the request context and the file response above |

A moved class keeps no alias (rule 8.1); `config/services.yaml`, the docs and the tests name the new class.

## Where a repository's service call went

A repository calls no service. Where one did, the call moved up into a service
that calls the repository and then the other service:

| Was in a repository | Now |
| --- | --- |
| `AclRepository::getUserAcl()` cached the rows | `ACLService::cachedUserAcl()` caches `AclRepository::getUserAcl()` (user scope) |
| `SectionRepository` cached the section tree of a page | `PageSectionsReader` (`App\Service\CMS`) caches `SectionRepository::fetchSectionsHierarchicalByPageId()` |
| `DataTableRepository::getDataTableWith*()` and `batchesWith*()` ran the query engine | `LegacyDataTableReader` (`App\Service\CMS`) runs the engine; the repository keeps `getDataTableIdByName()` |
| `ScheduledJobRepository` excluded a job type through a service constant | the caller passes the type code: `findStaleRunningRows($threshold, string $excludedTypeCode)` |

## Where a controller's data access went

A controller calls services only. A controller that read a repository or the
database now asks a service:

| Controller | Service |
| --- | --- |
| `AdminDataAccessController` | `AdminDataAccessService::getRolesWithPermissions()` |
| `AdminStyleController` | `StyleCatalogService::getGroupedStyles()` |
| `AssetController` | `AssetAccessService::findForDelivery()` |
| `AuthController` | `LoginService::findUser()`, `issueTwoFactorCode()`, `verifyTwoFactorCode()`; `JWTService::revokeRefreshToken()` |
| `UserValidationController` | `UserValidationService::requireUserForToken()`, `UserValidationCompletionService::complete()` |
| `HealthController` | `DatabaseReadinessService::isAvailable()` |
| `PluginManifestController` | `PluginAdminService::publicFeatureFlags()` |

## No plugin code in core

`composer deptrac` runs with `--fail-on-uncovered`. A dependency from `src/`
on a class that is neither `App\`, a PHP built-in, nor in the `Vendor` /
Persistence / HTTP layers fails. That catches an accidental import of a
plugin namespace (or any other unknown root).

## Baseline (F575)

File: `deptrac.baseline.yaml`, imported from `deptrac.yaml`.

It is empty (`skip_violations: {}`). It held two entries, both Repository →
Service: the two field translation repositories read through
`TranslationResolver`. The text store (task `2026-12-04-text-store`, part 1)
deleted both classes, and the entries went with them. The file stays so that
`deptrac.yaml` keeps its import. A new break is fixed, not added. Never put
`ApiResponseFormatter` into it.

## Class size (rule 1.4d)

Size is a review question, not a Deptrac rule: a change that pushes a
controller or service past 800 lines, or gives a class a second job, says why
in its report. Task `2026-12-08-architecture-cleanup` (parts 5 to 10) split
the 28 files over 800 lines under `src/Controller` and `src/Service` by job.
Where callers and tests already used a class, it stayed as the entry point and
hands the work to the classes split from it (for example `RevisionJournal` to
`RevisionJournalWriter`, `RevisionJournalReader` and `RevisionJournalEraser`).

One file stays over 800 lines (scan of 2026-12-08):

| Class | Lines | Why it stays |
| --- | --- | --- |
| `App\Service\Cache\Core\CacheService` | 935 | One job (the keyed, scoped cache with its statistics counters) in about 390 lines of code; the rest is the documentation of its public methods. It is plugin API (`concepts/plugins.md` 2a) and an immutable builder whose copies carry their category and scopes, so a split would change its constructor for every plugin and test that builds it. The usage guide lives in [17-global-cache-system.md](./17-global-cache-system.md). |

Check: list the files over 800 lines under `src/Controller` and `src/Service`
(any line counter; the task used PowerShell `Get-Content ... .Count`).

## How to run

```bash
composer deptrac
```

That expands to:

```bash
deptrac analyse --no-progress --fail-on-uncovered
```

No database or kernel boot is required. Config: `deptrac.yaml` at the
repository root. Cache: `.deptrac.cache` (gitignored).

## How to read a violation

A console line names the depender, the forbidden dependency, and the
layer of that dependency (for example `(Persistence)` or `(HttpRequest)`).
Fix by moving the call behind a service (controller → repository), by
asking the request context or taking a plain value from the controller
(service → `Request`), by returning a value the controller turns into the
response (service → response), or by moving the service call out of the
repository into a service. Do **not** extend the baseline.

## CI

Job `core-phpstan` in `.github/workflows/core-backend-check.yml` runs
`composer deptrac` after `composer phpstan`, with no `continue-on-error`
and no `|| true`.

Related: [24-core-phpstan-gate.md](./24-core-phpstan-gate.md),
[23-ci-quality-gate.md](./23-ci-quality-gate.md).
