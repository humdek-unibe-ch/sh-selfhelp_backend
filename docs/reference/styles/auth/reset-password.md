# `reset-password` style

Audience: Developers and CMS administrators.
Status: active.
Applies to: TPF Workbench (auth password-reset flow, `@tpfwb/shared`, frontend renderer).
Last verified: 2026-12-16 (the set-password route is `/reset/{token}`, token `[a-f0-9]{64}`; the reset POST carries only `{token, password}`; D313); 2026-12-10 (the mail copy is the system texts `mail.recovery.*`); 2026-12-09 (the field flag is `translatable` (was `display`)); 2026-10-27.
Source of truth: `IResetPasswordStyle` in `@tpfwb/shared`, `ResetPasswordStyle.tsx`, `AuthController::forgotPassword`/`resetPassword`, `PasswordResetService`, `MailTemplateService`, and the seeded `page_routes` (migration `Version20260710093044`).

## Summary

The password-reset flow. The same section renders **two screens** depending on
the URL:

- `/reset` — the "forgot password" request form (visitor enters their email).
- `/reset/{token}` — the "set a new password" form, reached from the
  link in the recovery email.

The recovery email's **content is not configured on this style**. It is rendered
from the system texts `mail.recovery.subject` / `mail.recovery.body` (`config/texts/mail.yaml`)
by `MailTemplateService`, exactly like the validation, welcome, and 2FA emails.
The recovery email is a **system mail** (`required_system`), so it is delivered
even when the recipient disabled platform emails in their profile.

- **Category:** auth
- **Can have children:** no
- **Renderer:** `tpfwb-frontend/src/app/components/frontend/styles/ResetPasswordStyle.tsx`
- **Shared type:** `tpfwb-shared/src/types/styles/auth.ts` (`IResetPasswordStyle`)

## For administrators

Place a `reset-password` section on your "forgot password" page (usually linked
from the [`login`](./login.md) page's `label_pw_reset` link). It handles both
the "request a reset link" screen and the "set a new password" screen reached
from the recovery email. Fill in the text for both modes so visitors see the
right labels and success/error states at each step.

The **content of the recovery email** and the **post-reset confirmation email**
are edited centrally on the mail-config page (the `Recovery` and `Password
Changed` subject/body fields), not on this style — the same place the
validation, welcome, and 2FA emails are edited.

Keep the success message deliberately vague ("If that email exists, we sent a
link") so the form does not reveal which addresses are registered.

## For developers

The reset-password page owns two seeded `page_routes` (plus the legacy
`/reset-password` alias): canonical `/reset` and `/reset/{token}`
(requirement `token = [a-f0-9]{64}`). The backend resolver
extracts the params, so the style reads `route_params.token`
(from `GET /pages/resolve`) — **not** the raw slug — to
decide which screen to render:

- **Request mode** (`/reset`, no params): posts the email to
  `POST /auth/forgot-password`. The endpoint always returns a generic success (no
  account enumeration), except when the address hit the rate limit
  (`AUTH_RECOVERY_MAX_REQUESTS` / `AUTH_RECOVERY_WINDOW`): then it answers `429`
  with `data.retry_after` and sends no email, and the renderer shows
  `alert_rate_limited`. The limit counts every address, known or not, so the
  `429` reveals nothing about accounts. For a known active account,
  `PasswordResetService::requestReset()` stores the SHA-256 hex of a one-time token
  on the user (`users.password_reset_token`) and sends the `mail_recovery` email immediately via the job
  scheduler. The link points at `<FRONTEND_BASE_URL>/reset/{token}` (64 hex characters).
- **Set-password mode** (`/reset/{token}`, params present): posts the
  new password and the token to `POST /auth/reset-password` as `{token, password}`. A body with `id_users` is `400 request_invalid`.
  `PasswordResetService::resetPassword()` looks up the hashed token, sets the password,
  clears the token (single-use), sends the `mail_password_changed` confirmation
  email immediately, and the UI redirects to login.

The `token` route parameter name is `snake_case` and identical
across backend, frontend, and mobile (see
[27-db-driven-public-routing.md](../../../developer/27-db-driven-public-routing.md)).

The email copy comes from `MailTemplateService` (the system texts
`mail.recovery.subject` / `mail.recovery.body`), **not** from this style's
legacy `subject_user` field. The mail is `required_system`, so it bypasses the
user's email preference. See
[Authentication APIs](../../api/01-authentication.md#forgot-password-request-a-reset-link).

## Fields

`translatable`: `1` = translatable content, `0` = internal config. Exact defaults
live in the DB / `admin/styles/schema` endpoint.

| Field | Type | `translatable` | Purpose |
|-------|------|-----------|---------|
| `placeholder` | text | 1 | Placeholder for the email input (request mode). |
| `label_pw_reset` | text | 1 | Submit button label (request mode). |
| `alert_success` | text | 1 | Confirmation shown after submitting the email form (request mode). |
| `alert_rate_limited` | text | 1 | Shown (inline orange alert on web, inline text on mobile) when too many reset emails were requested for an address (backend `429`); `{minutes}` = remaining wait, rounded up. Seeded en-GB/de-CH on `reset-sys-form` (`Version20261027085407`). Both renderers use the shared `getRateLimitRetryAfter` / `formatRateLimitMessage` helpers (`@tpfwb/shared` `>= 1.22.0`). |
| `color` | color-picker | 0 | Submit/link-button accent colour (cross-platform via the shared mapper; default `blue`). |
| `reset_title` | text | 1 | Heading shown above the set-password form when the reset token is present in the URL. |
| `reset_label_pw` | text | 1 | Label for the new-password input on the set-password form. |
| `reset_pw_placeholder` | text | 1 | Placeholder for the new-password input. |
| `reset_label_pw_confirm` | text | 1 | Label for the confirm-password input. |
| `reset_pw_confirm_placeholder` | text | 1 | Placeholder for the confirm-password input. |
| `reset_label_submit` | text | 1 | Submit button label for the set-password form. |
| `reset_success_title` | text | 1 | Alert title shown after the password has been reset. |
| `reset_alert_success` | text | 1 | Alert body shown after the password has been reset. |
| `reset_redirect_text` | text | 1 | Countdown text shown while redirecting to login after a successful reset. Must contain `{seconds}`. |
| `reset_error_invalid_token` | text | 1 | Fallback message for an invalid or expired reset link. |
| `reset_error_pw_short` | text | 1 | Validation message when the new password is shorter than 8 characters. |
| `reset_error_pw_mismatch` | text | 1 | Validation message when the two entered passwords do not match. |
| `spacing` | spacing | 0 | Inherited from `IStyleWithSpacing`. |

> Verified against the live `admin/styles/schema` on 2026-06-22: the legacy
> `type` / `subject_user` / `is_html` fields are **not** in the DB catalog and the
> earlier doc rows for them were removed. The request-mode copy fields
> (`placeholder`, `label_pw_reset`, `alert_success`) **are** live and read by the
> renderer's "request a reset link" screen — they are not superseded by the
> `reset_*` set, which drives the separate "set a new password" screen.

## Related files

| File | Purpose |
|------|---------|
| `tpfwb-frontend/.../styles/ResetPasswordStyle.tsx` | Request + set-new-password renderer (mode chosen from the URL). |
| `src/Controller/Api/V1/Auth/AuthController.php` | `forgotPassword` / `resetPassword` endpoints. |
| `src/Service/Auth/PasswordResetService.php` | Issues/consumes the token and sends the recovery mail. |
| `src/Service/Auth/MailTemplateService.php` | Renders the `mail_recovery` email from the central mail config. |

## Related references

- [login.md](./login.md) — links here via `label_pw_reset`.
- [_conventions.md](../_conventions.md) — common fields.

## Change history

- `2026-10-27` — Added the translatable `alert_rate_limited` field (`Version20261027085407`) shown when the password-recovery rate limit answers `429`.
