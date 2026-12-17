# Seeding System Pages

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend 0.2.0.
Last verified: 2026-12-17 (`tpfwb-activity-tracking`, page type `activity_tracking`; D321); 2026-12-16 (validate and reset page routes carry only the token, D313); 2026-12-12 (task `2026-12-11-database-fixes` fix 3: open-access pages via `AclRepository::getUserAcl()`); 2026-12-11 (the `down()` sample deletes texts by the `textOwnerKinds` lookup `id_text_owner_kinds`, task `2026-12-11-text-store-history` part 1); 2026-12-10 (`tpfwb-mobile-config` and its page type `mobile_config` stay without fields and `tpfwb-mail-config` keeps only its four sender properties: the mail and mobile app texts are system texts, shown in place by the configuration editor, `Version20261210100452`, `Version20261210101012`); 2026-12-09 (the words of a page are rows of `texts` and its other field values rows of `page_properties` / `section_properties`; `Version20261209075307` converts what the earlier seeds wrote; `down()` deletes the texts of a page or section itself); 2026-12-04 (seed files in `db/seed/`, no SelfHelp 1 dump; page type kind `system` / `settings`; `pages.is_system` removed; route parameters are `{param}` only).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

> **Audience:** backend developers + DevOps. Anyone who needs to add a new
> built-in CMS page that ships with every install (legal pages, login,
> two-factor, profile, error screens, etc.).

## 1. What is a "system page"?

A system page is a CMS-managed page that

- ships with every install (it is created by a Doctrine migration, not by a
  human in the admin UI),
- has page type `system` (`page_types.name = 'system'`, `page_types.kind = 'system'`),
  which makes `AdminPageService::deletePage()` reject any attempt to delete (or
  mark deleted) it and sets `rights.can_delete` to false for every caller
  (admins can still **edit** the content and translations — they just cannot
  remove the row),
- is published by `SystemPagePublisher` after migrations (pages of kind `system` only),
- carries one or more sections that hold the actual content,
- keeps its words in the text store (`texts`: one row per page or section, key and
  language) and the values of its other fields in `page_properties` /
  `section_properties` ([cms-translation.md](./cms-translation.md#where-translations-live)), and
- is reachable from the dynamic slug catch-all (`src/app/[[...slug]]/page.tsx`
  in the frontend) like any other CMS page.

**Settings pages** (kind `settings`: `tpfwb-cms-preferences`, `tpfwb-global-values`,
`tpfwb-global-css`, `tpfwb-mail-config`, `tpfwb-mobile-config`, `tpfwb-activity-tracking`) are also never deleted
(`rights.can_delete` false) and are read live without publish. Each has its own
page type with `kind = settings` and its fields in `rel_fields_page_types`
(`tpfwb-mobile-config` has none: the configuration editor shows the `mobile.update_*`
system texts on it, as it shows the `mail.*` texts on `tpfwb-mail-config`). To
add a new settings page: create its type (name + kind settings), link its fields,
seed the page row, all in a generated migration.

The shipped catalogue is:

| Keyword | Type | Notes |
|---|---|---|
| `home`                      | landing page                    | open access (`is_open_access = 1`) |
| `login`                     | login form                      | open access; uses `login` style component |
| `two-factor-authentication` | 2FA verification                | open access; uses `two-factor-auth` style |
| `reset_password`            | password-reset flow             | open access; uses `reset-password` style for `/reset` and `/reset/{token}` (`token` `[a-f0-9]{64}`) |
| `validate`                  | account-activation form         | open access; uses `validate` style. URL pattern is `/validate/{token}` (`token` `[a-f0-9]{32}`), the page's seeded canonical route (`page_routes`): `GET /pages/resolve` maps the path to keyword `validate` and the style reads `token` from the resolved `route_params`. |
| `profile`                   | full profile management         | authenticated; uses `profile` style |
| `missing`                   | friendly 404                    | open access; **headless**; rich content |
| `no_access`                 | "access denied" for signed-in   | open access; **headless**; rich content + button. URL `/no-access`; the page's route (`page_routes`) maps the URL to the page. |
| `no_access_guest`           | "access denied" for guests      | open access; **headless**; URL `/no-access-guest`, same routing as `no_access`. |
| `agb`                       | Terms & Conditions              | operator-specific text; default scaffolding shipped |
| `impressum`                 | Imprint / version + license info | shipped with default version table; operators add legal contact |
| `disclaimer`                | Disclaimer                      | operator-specific text; default scaffolding shipped |
| `privacy`                   | GDPR privacy notice             | open access; full GDPR-compliant content |

As of the pre-release DB cutover, system pages are seeded entirely by
`migrations/Version20260501000400.php` — the page rows, the page-level
field translations (privacy notice URL, title, headless flag, …), the
sections, the per-locale section translations, and the page ACL rows are
all inserted by that single seed migration. It calls
`SeedFilesTrait::seedTable()` (`migrations/SeedFilesTrait.php`) once per
table, which loads the TPF Workbench seed files `db/seed/pages.sql`,
`sections.sql`, `rel_pages_sections.sql`, `sections_fields_translation.sql`,
`pages_fields_translation.sql` and `page_acl_groups.sql`. Seed files use
TPF Workbench table and column names only: one `INSERT` per file, one row per
line, ids written out. No SelfHelp 1 dump is read, and rows nothing in
TPF Workbench uses are not seeded. Before 1.0 a seeded row changes by editing
its line in the file; the later migrations (`Version20260501000500..000900`
and every follow-up) apply on top of the seeded state.

The seed files `sections_fields_translation.sql` and `pages_fields_translation.sql`
and the migrations `Version20260501000400..000900` write the two translation
tables that existed when they were written. `Version20261209075307` (the text
store) copies those rows into `texts`, `section_properties` and
`page_properties` and drops the old tables, so a migration written after it
writes the new tables (section 3.1).

## 2. The components in play

### Frontend styled components

For pages that are forms, we already have purpose-built styled components:

| Style name      | Frontend file                                          | What it renders |
|-----------------|--------------------------------------------------------|-----------------|
| `login`         | `src/app/components/frontend/styles/LoginStyle.tsx`    | email + password form |
| `two-factor-auth` | `src/app/components/frontend/styles/TwoFactorAuthStyle.tsx` | 6-digit code form |
| `reset-password` | `src/app/components/frontend/styles/ResetPasswordStyle.tsx` | reset request + set-new-password flow |
| `validate`      | `src/app/components/frontend/styles/ValidateStyle.tsx` | name + password + confirm |
| `profile`       | `src/app/components/frontend/styles/ProfileStyle.tsx`  | full profile management |

Each of these reads its labels, alert messages, button text, and styling
options from CMS fields (`label_user`, `label_pw`, `alert_fail`, etc.).
Seeding a system page that uses one of them is a one-section affair: insert
one row in `sections` with the correct `id_styles`, then populate its
fields and translations.

### Generic content components

For pages that are descriptive (privacy, agb, missing, no_access, …) we
build the content out of the same Mantine-flavoured catalogue admins use
in the UI:

- `paper` / `card` / `card-segment` — visual containers
- `title` (`title_order: 1` / `2` / `3`) — headings
- `text` — paragraphs
- `theme-icon` (`web_left_icon`: a tabler icon name like `IconShield`)
- `alert` (`color`: `blue` / `green` / `yellow` / `red`)
- `list` + `list-item` — bullet/ordered lists
- `divider` — visual separators
- `button` (`label`, `page_keyword`) — call-to-action

The full field catalogue per style is queryable from the DB:

```sql
SELECT s.name AS style, f.name AS field, sf.default_value, sf.title
FROM styles s
JOIN rel_fields_styles sf ON sf.id_styles = s.id
JOIN fields f ON f.id = sf.id_fields
WHERE s.name = '<style_name>'
ORDER BY f.name;
```

### Backend safeguard

`AdminPageService::deletePage()` throws a `ServiceException` with
`HTTP 403` when the target page's type kind is `system` or `settings`:

```php
if ($page->isSystem()) {
    throw new ServiceException(
        'Cannot delete system pages. ...',
        Response::HTTP_FORBIDDEN
    );
}
```

That is the only place in the code that enforces the flag — admins still
load, edit, and translate the page through the normal admin endpoints. Do
not bypass this check from a custom service.

### Frontend fallback for login + 2FA

`/login` and `/two-factor-authentication` are special: if the CMS payload
is empty or the BFF call fails the slug catch-all
(`src/app/[[...slug]]/page.tsx`) redirects to the static escape-hatch
routes `src/app/auth/login/page.tsx` and
`src/app/auth/two-factor-authentication/page.tsx`. Those routes are
hardcoded React forms that talk directly to the auth API — they exist so
the platform is recoverable even if a migration is broken or an admin
accidentally empties the page. **Never delete those routes.**

The day-to-day URLs (`/login`, `/two-factor-authentication`) are served
by the slug catch-all from CMS content. The static `/auth/...` routes
are reached only as a redirect fallback. The `proxy.ts` admin-gate also
points at `/login`, so an unauthenticated visit to `/admin/...` lands on
the CMS login page first; only when the CMS payload is empty does the
slug catch-all bounce to `/auth/login`.

### URL → keyword aliases

Some shipped pages keep a kebab-case URL but a snake-case CMS keyword:

| URL                | Keyword             |
|--------------------|---------------------|
| `/no-access`       | `no_access`         |
| `/no-access-guest` | `no_access_guest`   |
| `/reset`           | `reset_password`    |

No client keeps a map for this: each page owns the routes that point at it
(`page_routes`, see [27-db-driven-public-routing.md](./27-db-driven-public-routing.md)),
and the slug catch-all resolves the path with `GET /pages/resolve`. The
parameterised auth pages are the routes `/validate/{token}`
(the `validate` page) and `/reset/{token}` (the reset-password page);
a route pattern names a parameter `{param}`, and the SelfHelp 1 tokens such as
`[i:uid]` are refused with a 400. The style renderers read
`token` from the resolved `route_params` to switch into activation /
set-password mode.

### `is_headless` and the error pages

`missing`, `no_access`, and `no_access_guest` are flagged
`is_headless = 1` so they render without the website chrome (header,
footer, locale switcher). A 404 wrapped in normal navigation is jarring
and tends to convince admins the platform itself is broken. The auth
pages (`login`, `two-factor-authentication`) are also headless for the
same reason. Polishing these pages further is fine, but do not remove
the headless flag.

## 3. Anatomy of a seeding migration

The canonical reference is `migrations/Version20260501000500.php` (the
privacy migration). Every other system-page migration follows the exact
same skeleton.

### 3.1 What `up()` writes

A single migration touches up to four tables:

1. **`pages`** — only when the page row does not already exist. Use
   `INSERT IGNORE ... WHERE keyword = '<keyword>'` so re-runs are no-ops.
   **For the pages already shipped by `db/seed/pages.sql` (login, home,
   profile…) this step is skipped — only the content is seeded.**

2. **`texts`** (owner kind `page`, key `title` / `description`) — page-level
   `title` and `description` per locale (used for the `<title>` tab text, the
   meta description, and the footer link label). Languages are numbered from 1:
   use the id of the locale in `languages`.

3. **`page_acl_groups`** — one row per group that should see the page.
   The convention is:

   | group | `acl_select` |
   |---|---|
   | `subject`    | 1 |

   Page ACL is one right, `select` (rule 4.6): the insert, update and delete
   columns are gone, and a write that sends them is refused.

   Admins need no row: the admin role bypasses page ACLs. Since core 0.1.43
   `subject` is the one built-in group on a fresh install, and it is flagged
   `add_to_new_pages`; every other group is custom and never seeded. (Older
   seed migrations still write rows for the former `admin` and `therapist`
   groups; `Version20261103112133` removes both groups and their ACL rows go
   with them.) A seeding migration writes the `subject` row itself; a page
   created later in the CMS gets `select` for every group that has
   `add_to_new_pages` set, with no code involved. Anonymous visitors are
   handled by the `is_open_access` flag, not by ACL rows.

4. **`sections` + `rel_pages_sections` + `rel_sections_hierarchy` + `section_properties` + `texts`**:
   - one row per section
   - `rel_pages_sections` for top-level sections (link to the page)
   - `rel_sections_hierarchy` for nested children (link to the parent section)
   - one `section_properties` row per non-translatable field (it has no
     language; a section setting that is empty, or `debug` that is off, is not stored)
   - one `texts` row (owner kind `section`, key = the field name) per
     (translatable field × locale) combination

### 3.2 What `down()` deletes

`pages.id` cascades into `rel_pages_sections`, `page_properties`, and
`page_acl_groups` — but **not** into `sections`, and **not into `texts`**:
`texts` has no foreign key to its owner (the owner is a page or a section, as
its `textOwnerKinds` lookup `id_text_owner_kinds` says), so a migration that creates pages or sections must delete
their texts itself, before it deletes the owner. `sections.id` cascades into
`section_properties`. A migration written after the text store does it through
a name-prefix pattern:

```php
public function down(Schema $schema): void
{
    $this->addSql("DELETE FROM `texts` WHERE `id_text_owner_kinds` = (SELECT `id` FROM `lookups` WHERE `type_code` = 'textOwnerKinds' AND `lookup_code` = 'section') AND `owner_id` IN (SELECT `id` FROM `sections` WHERE `name` LIKE 'privacy-%')");
    $this->addSql("DELETE FROM `sections` WHERE `name` LIKE 'privacy-%'");
    $this->addSql("DELETE FROM `texts` WHERE `id_text_owner_kinds` = (SELECT `id` FROM `lookups` WHERE `type_code` = 'textOwnerKinds' AND `lookup_code` = 'page') AND `owner_id` IN (SELECT `id` FROM `pages` WHERE `keyword` = 'privacy')");
    $this->addSql("DELETE FROM `pages` WHERE `keyword` = 'privacy'");
}
```

If the page row already existed before the migration (e.g. seeded by
`db/seed/pages.sql`), `down()` only deletes the **sections** — not the
page row itself — so the catalogue stays consistent across rollbacks.

### 3.3 Idempotency

- `INSERT IGNORE` is used everywhere a unique constraint exists
  (`pages.keyword`, the unique key of `texts`, the primary keys of
  `page_properties` and `section_properties`, `sections.name` if unique,
  `page_acl_groups` PK).
- The migration tracker prevents re-runs in normal use, so the only
  realistic re-run scenario is a developer running a single migration by
  number after partially completing it. The `INSERT IGNORE` pattern keeps
  that case harmless.
- `sections` does **not** have a unique constraint on `name`, so re-running
  would create duplicates. Use the `down()` → `up()` flow for re-seeding.

### 3.4 SQL escaping

The migrations interpolate strings directly into SQL because every value
is a literal known at migration-author time. The `escape()` helper in the
privacy migration handles the only two characters that can break a
single-quoted SQL literal:

```php
private function escape(string $value): string
{
    return str_replace(["\\", "'"], ["\\\\", "\\'"], $value);
}
```

Do **not** widen this to handle generic user input — these migrations are
not used at runtime.

## 4. Step-by-step: adding a new system page

### Step 1 — Decide the page metadata

| Field | Typical value |
|---|---|
| `keyword`              | URL-safe identifier (`my-page`)     |
| `url`                  | `/my-page` (or with router params)  |
| `id_page_types`        | `system` (resolves to `page_types` row named `system`, kind `system`) |
| `id_page_access_types` | `mobile_and_web` (lookup `pageAccessTypes`) |
| `is_open_access`       | `1` for pre-login pages, `0` otherwise |

Menu membership is configured through `navigation_menu_items` (menu builder), not page columns.

If the page should appear in the admin pages tree but not in any nav
menu, do not create a navigation menu item for it.

### Step 2 — Decide the page content shape

Pick one of two approaches:

#### A. Form pages — one styled-component section

```
[
  {
    "section_name": "<keyword>-<style>",
    "style_name": "login",            // or two-factor-auth, validate, etc.
    "fields": {
      "label_user":   { "en-GB": "Email", "de-CH": "E-Mail" },
      "label_pw":     { "en-GB": "Password", "de-CH": "Passwort" },
      "label_login":  { "en-GB": "Sign in", "de-CH": "Anmelden" },
      "alert_fail":   { "en-GB": "...", "de-CH": "..." },
      "login_title":  { "en-GB": "Welcome back", "de-CH": "Willkommen zurück" },
    }
  }
]
```

The labels come from the styled component (look at the React `*.tsx`
file). Properties marked "non-translatable" (boolean toggles, sizes, …)
go under the `all` locale; user-visible strings go under each real
locale.

#### B. Content pages — a tree of generic styles

For pages like `privacy`, `missing`, or `home` you assemble a tree out of
the generic styles. The convention used in this codebase is a flat list
of section descriptors that the migration walks once — see
`Version20260501000500::SECTIONS`. Each entry is either a top-level
section (`rel_pages_sections` row) or a nested child (`rel_sections_hierarchy`
row keyed by its parent's `key`).

A typical "friendly status page" pattern (404, no-access, etc.):

```
- paper                        ← visual container
  ├── theme-icon               ← large coloured icon
  ├── title (h1)               ← "Page not found"
  ├── text                     ← short explanation paragraph
  └── button                   ← "Go home" CTA
```

A typical "rich content" pattern (privacy, agb, …):

```
- title (h1)                   ← page heading
- text                         ← intro
- title (h2)                   ← section heading
- text                         ← body paragraph
- list                         ← bullet list
  ├── list-item
  ├── list-item
  └── …
- divider                      ← visual rest
- … repeat …
```

### Step 3 — Create the migration file

Filename: `migrations/Version<timestamp>.php`. Copy the structure of
`Version20260501000500.php`:

1. Constants for the page keyword, URL, footer position, and the page meta
   per locale.
2. A `SECTIONS` constant array describing every section in display order.
   Each entry: `key`, `style`, optional `parent`, `fields`, `translations`.
3. `up()` calls helper methods: `insertPageRow()` (skip if the page row
   already ships in `db/seed/pages.sql`), `insertPageTranslations()` (rows of
   `texts`), `insertAclRows()`, `insertSections()` (rows of `sections`,
   `section_properties` and `texts`). Copy the structure, not the table names:
   `Version20260501000500` wrote the two translation tables of its day.
4. `down()` deletes sections by `name LIKE '<prefix>-%'` and (when the
   migration also created the page row) deletes the page by keyword.

### Step 4 — Add the React fallback if it is a critical-auth page

If the new page MUST keep working when the CMS is unreachable
(login, 2FA), add it to the `FALLBACK_KEYWORDS` map in
`src/app/[[...slug]]/page.tsx` (frontend):

```ts
const FALLBACK_KEYWORDS: Record<string, string> = {
    'login': '/auth/login',
    'two-factor-authentication': '/auth/two-factor-authentication',
    // <-- new keyword here
};
```

Also create the static fallback route under `src/app/auth/<keyword>/page.tsx`
with a hardcoded React form that talks directly to the auth API.

### Step 5 — Run the migration

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

Nothing has to be cleared by hand. After every successful run the backend
clears the API route lists and the permissions cache category
(`MigrationsCacheInvalidationListener`, F216), and once the database is at
the latest version `PublishSystemPagesAfterMigrationsListener` publishes
system pages that were never published, or that the platform itself
published and whose draft changed. Visitors only ever see the live copy
(`pages.published_json`), so a seeded page that is not published is
invisible to them. A system page an editor published is left alone and
logged as a warning (F140).

If a cached result still looks stale during development, use the admin
cache screen or `POST /admin/cache/clear/all` (permission `admin.cache.clear`).

### Step 6 — Verify

```bash
# 1. Page row + flags
php bin/console doctrine:query:sql \
  "SELECT p.keyword, pt.kind, p.is_open_access FROM pages p JOIN page_types pt ON pt.id = p.id_page_types WHERE p.keyword='<keyword>'"

# 2. Section count
php bin/console doctrine:query:sql \
  "SELECT COUNT(*) FROM rel_pages_sections ps JOIN pages p ON p.id=ps.id_pages WHERE p.keyword='<keyword>'"

# 3. Frontend nav exposes the page
curl -s "http://localhost:8000/cms-api/v1/pages/by-keyword/<keyword>" | jq '.data.page.keyword'
```

## 5. Catalogue of shipped seeding migrations

| Migration | Pages seeded | Why one migration vs many |
|---|---|---|
| `Version20260501000500` | `privacy` | First migration in this family; demonstrates the pattern in isolation. |
| `Version20260501000600` | `login`, `two-factor-authentication`, `reset_password`, `validate`, `profile`, `home`, `missing`, `no_access`, `no_access_guest`, `agb`, `impressum`, `disclaimer` | All grouped because they ship together as the "out-of-the-box system surface". Splitting into 12 migrations would multiply the cache-clear step and add nothing testable. |
| `Version20260501000700` | privacy CSS polish | Layers a `css` value on top of the privacy sections (written to `sections_fields_translation`; `Version20261209075307` turned it into the `css` property of the section). Kept distinct so cosmetic tweaks can be reverted without touching the GDPR copy. |
| `Version20260501000800` | publishing flags + cleanup + section CSS polish | Publishes the auth / status pages by setting `is_open_access = 1`; flags `missing` / `no_access` / `no_access_guest` as `is_headless = 1`; physically deletes `profile-link` and `logout` (pure-action pages with no body content); writes Tailwind utility classes onto `sections.css` for every system page so the rendered layout is centred, padded, and visually grouped. |

## 6. Common pitfalls

1. **Page not published.** A seeded page is a draft until it is published.
   The migration listener publishes system pages after the run (Step 5); a
   non-system page seeded by a migration must be published by an editor.
   The cache is Redis (`CacheService`); migrations clear the route and
   permission caches themselves, so there are no APCu pools to clear.

2. **Forgetting the `page_acl_groups` rows.** Without them only the admin
   role sees the page (it bypasses ACL). `subject` users will get a 404
   from the navigation API even though the row exists in `pages`.

3. **Forgetting the `is_open_access` flag on pre-login pages.** Login,
   2FA, reset-password, validate, no-access-guest, privacy, agb,
   impressum, disclaimer, and missing are reachable without a session,
   so they MUST set `is_open_access = 1`. The
   `AclRepository::getUserAcl()` query (no stored procedure since
   `Version20261211235651`, D270) has a `UNION ALL` branch that exposes
   open-access pages to anonymous visitors; without the flag the page is
   invisible to logged-out users.

4. **Mixing translatable and property fields.** A field is either
   translatable (`fields.translatable = 1`: its words are `texts` rows, one per
   locale) or not (a property: one `section_properties` / `page_properties` row
   with no language). Property fields (booleans, sizes, options) appear in the
   migration under `'fields'`; translatable fields (labels, paragraphs) appear
   under `'translations'`. The stores decide by the field, so a label written as
   a property, or a property written as a text, is not read back where the
   renderer looks for it.

5. **Reusing a section name.** `sections.name` is not enforced unique
   by the schema, but is treated as a stable handle by the migration
   helpers (parent lookup, `down()` clean-up). Use a per-page prefix —
   e.g. `<keyword>-<key>` — to guarantee no two migrations collide.

6. **Editing an applied migration.** Don't. Add a follow-up migration
   that does an `UPDATE` (or a `DELETE` + `INSERT` pair) instead. The
   `Version20260501000700` privacy-polish migration is an example of a
   non-destructive follow-up that adds CSS classes to existing sections
   rather than rewriting them.

## 7. Reference

- `migrations/Version20260501000500.php` — the privacy seeding migration
- `migrations/Version20260501000600.php` — the system-page bulk seeding
- `migrations/Version20260501000700.php` — privacy CSS polish (non-destructive follow-up)
- `migrations/Version20260501000800.php` — publishing flags + cleanup + section CSS polish
- `AdminPageService::deletePage()` (`src/Service/CMS/Admin/AdminPageService.php`) — kind `system` / `settings` refusal
- `src/EventListener/PublishSystemPagesAfterMigrationsListener.php` — publishes system pages after a migration run
- `src/app/[[...slug]]/page.tsx` (frontend) — slug catch-all + fallback redirect + URL aliasing
- `src/app/components/cms/admin-shell/admin-navbar/AdminNavbar.tsx` (frontend) — sidebar grouping for footer + system pages
- `src/app/components/shared/auth/AuthButton.tsx` (frontend) — fallback profile dropdown when `profile-link` is absent
- `docs/developer/13-acl-system.md` — ACL row semantics
- `docs/developer/08-cms-architecture.md` — pages / sections / fields model
