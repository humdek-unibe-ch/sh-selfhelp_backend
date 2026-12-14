# User Validation APIs

- **Audience:** developers and integrators.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-08 (the controller calls `UserValidationCompletionService`; behaviour unchanged); 2026-11-30 (rewritten from the controller and schemas: the request has no `user_name`, `confirm_password` or `language_id`, and the answer holds no tokens; invented frontend and test samples removed).
- **Source of truth:** `src/Controller/Api/V1/Auth/UserValidationController.php`, `src/Service/Auth/UserValidationService.php`, `src/Service/Auth/UserValidationCompletionService.php`, `config/schemas/api/v1/requests/auth/complete_validation.json`, `config/schemas/api/v1/responses/auth/validate_token.json`, `config/schemas/api/v1/responses/auth/complete_validation.json`.

A new user (registered through a `register` section, or created by an admin) gets an email with a link `/validate/{user_id}/{token}`. The `validate` style on that page checks the token and then completes the account. Both routes are public (`api_routes.is_public`).

## Check the token

`GET /cms-api/v1/validate/{user_id}/{token}`

Reads only; changes nothing.

```json
{
  "data": {
    "user_id": 123,
    "email": "user@example.com",
    "name": "Jane Doe",
    "token_valid": true,
    "message": "Token is valid. You can proceed with account setup."
  }
}
```

Errors: `400` (token does not match, or `"Account is already active."`), `404` (user not found).

## Complete the account

`POST /cms-api/v1/validate/{user_id}/{token}/complete`

```json
{
  "password": "at-least-8-characters",
  "name": "Jane Doe",
  "section_id": 45,
  "form_inputs": { "section_812": "value" }
}
```

| Field | Rule |
| --- | --- |
| `password` | Required, 8 to 255 characters |
| `name` | Required, 1 to 255 characters |
| `section_id` | Optional: the `validate` section whose extra inputs are sent |
| `form_inputs` | Optional: extra inputs of that section, saved through `DataService::saveData` as the user's record |

No other key is accepted (`additionalProperties: false`).

What happens (`UserValidationCompletionService::complete()`): first `UserValidationService::validateToken()` runs in one transaction: the token is checked and cleared, the user is unblocked and set to status `active`, a welcome email is queued as a scheduled job, and a `transactions` row is written. Then the password and name are stored and the extra inputs saved. A refusal is a `ServiceException` (`400` with the reason, `404` for an unknown user) that the controller answers with the same status.

```json
{
  "data": {
    "message": "Account validation completed successfully",
    "user_id": 123,
    "email": "user@example.com",
    "name": "Jane Doe"
  }
}
```

The answer signs nobody in: the client sends the person to the login page.

Errors: `400` (invalid token, `"Account is already active."`, or a body the schema refuses), `404` (user not found), `500` (unexpected failure; logged).

A new validation email can be sent by an admin (see [07-admin-users.md](07-admin-users.md)); for an active user it is refused.

---

**Next:** [Admin Pages & Sections](./04-admin-pages-sections.md) | **Previous:** [User Profile Management](./02-user-profile.md) | **Back to:** [API Overview](./index.md)
