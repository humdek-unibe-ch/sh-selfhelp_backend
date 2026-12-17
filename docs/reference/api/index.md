# TPF Workbench Backend API Reference

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (`activity.md`, preference, user-data `activity`, group `track_activity`; D321); 2026-12-17 (auth devices and `push.md`); 2026-12-10 (system texts and the error contract added); 2026-12-02 (Translations export and import added; the rest as verified on 2026-11-30: coverage note, outdated page marked).
Source of truth: Controllers in `src/Controller/Api/V1`, JSON schemas in `config/schemas/api/v1`, and the `api_routes` rows seeded by the migrations.

This is the endpoint-by-endpoint usage reference for the public and admin API. For the architectural patterns behind these endpoints, see [../../developer/05-api-patterns.md](../../developer/05-api-patterns.md).

## API basics

### Base URL

```
https://<your-domain>/cms-api/{version}/
```

Versioning is URL-based; `v1` is the current version.

### Response envelope

Every response is built by `ApiResponseFormatter` and uses this envelope:

```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2026-06-03T10:30:00+00:00"
  },
  "data": null
}
```

Error responses set `error` to a code, `message` to its text in the request language and `meta.message_key` to the
key of that text ([26-texts.md](26-texts.md#server-messages)), and add a `validation` array when field validation fails. Response-schema validation is opt-in through the
`VALIDATE_RESPONSE_SCHEMA` environment variable (off in production); see
[../../developer/05-api-patterns.md](../../developer/05-api-patterns.md).

### Authentication

Most endpoints require a JWT bearer token:

```
Authorization: Bearer <jwt-token>
```

See [01-authentication.md](01-authentication.md) for the login, refresh, 2FA, and logout flows.

## Endpoint guides

### Authentication and user management

- [01-authentication.md](01-authentication.md) - Login, logout, token refresh, 2FA, devices.
- [02-user-profile.md](02-user-profile.md) - Profile, name, password, timezone, activity preference, account deletion.
- [03-user-validation.md](03-user-validation.md) - Email validation and account activation.
- [user-management-api.md](user-management-api.md) - Outdated; superseded by 07.

### Admin - content management

- [04-admin-pages-sections.md](04-admin-pages-sections.md) - Page and section CRUD.
- [05-admin-languages.md](05-admin-languages.md) - Language management.
- [06-admin-assets.md](06-admin-assets.md) - File upload and asset management.
- [18-admin-data-tables.md](18-admin-data-tables.md) - Read, delete, and export form-submission data tables.
- [25-admin-translations.md](25-admin-translations.md) - The Translations screen: what is missing in a language, one save for many texts, unpublished translated pages, export and import (XLIFF / CSV), menu item history.
- [26-texts.md](26-texts.md) - System texts: the catalogue, the public `GET /texts/{audience}`, overrides through `GET`/`PUT /admin/texts/system`, which text is shown, `meta.message_key`.

### Admin - users and access

- [07-admin-users.md](07-admin-users.md) - Users, groups (`track_activity`), roles, memberships, timeline, impersonation, on-behalf picker.
- [19-admin-registration-codes.md](19-admin-registration-codes.md) - Single-use self-registration codes.

### Admin - system management

- [11-admin-cache.md](11-admin-cache.md) - Cache operations and monitoring.
- [12-admin-audit.md](12-admin-audit.md) - Security audit logging.
- [13-admin-scheduled-jobs.md](13-admin-scheduled-jobs.md) - Background job management.
- [14-admin-actions.md](14-admin-actions.md) - Automated action system.
- [20-admin-system-maintenance.md](20-admin-system-maintenance.md) - Instance-scoped version, update preflight, request, and status (TPF Workbench Manager flow).
- [21-admin-analytics.md](21-admin-analytics.md) - Anonymous page-view analytics and the today's-operations dashboard snapshot.
- [23-admin-resource-usage.md](23-admin-resource-usage.md) - Where a plugin resource is used (pages and actions).
- [24-admin-plugin-settings.md](24-admin-plugin-settings.md) - Settings and secrets a plugin declares: list, save, encryption, environment override.
- [push.md](push.md) - Firebase apps that send push, and `POST /notifications/opened`.
- [activity.md](activity.md) - Ingest of page time and clicks, activity settings, event list and CSV export.

### Public and forms

- [15-frontend-pages.md](15-frontend-pages.md) - Public page content access.
- [17-form-submissions.md](17-form-submissions.md) - Form input submission and storage.
- [22-form-lists.md](22-form-lists.md) - Entry List with Form and Data View: list state, URL grammar, quick actions, record history, restore.

## What these guides do not cover

The guides above are written by hand and cover the main areas. They do not
describe every route. The complete list, with methods, paths and permissions,
is generated: [../access/api-routes.json](../access/api-routes.json) and
[../permissions.md](../permissions.md) (`php bin/console app:access:export`;
CI fails when stale). Areas with no hand-written guide here (2026-11-30):
CMS apps (see [27-db-driven-public-routing.md](../../developer/27-db-driven-public-routing.md)),
navigation ([29-navigation-menu-builder.md](../../developer/29-navigation-menu-builder.md)),
plugins (`docs/plugins/`), system and manager loop
([25-instance-scoped-system-layer.md](../../developer/25-instance-scoped-system-layer.md)),
data access ([19-data-access-management.md](../../developer/19-data-access-management.md)),
page versions ([18-page-versioning-publishing.md](../../developer/18-page-versioning-publishing.md)),
search, lookups, styles, interpolation variables, the mobile preview session, and
the needs-attention list.

## JSON schemas

Requests and responses validate against schemas under `config/schemas/api/v1/`:

- Request schemas: `config/schemas/api/v1/requests/`
- Response schemas: `config/schemas/api/v1/responses/`

Each endpoint guide links the exact schema files for its operations.

## Route and permission discovery

Routes are database-backed (`api_routes`) and loaded by `ApiRouteLoader`. The
admin API exposes the route catalog with required permissions; see
[../api-routes-table.md](../api-routes-table.md) for the `api_routes` columns and
[../../developer/02-dynamic-routing.md](../../developer/02-dynamic-routing.md) for
how routes are loaded.
