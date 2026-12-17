# Admin Scheduled Jobs APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (a failed push names `no_device` / `no_key`; the recipient's devices and the Firebase app of each device, D315); 2026-12-08 (the job runs through `ScheduledJobExecutor`, after the split of `JobSchedulerService`; the routes and payloads are unchanged); 2026-11-28.
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

Scheduled jobs are concrete queue entries created by actions or by direct system scheduling.

Admins can:

- inspect queued jobs
- inspect execution history
- execute a job manually
- cancel a queued job
- mark a job as deleted
- decide a job whose delivery is unknown
- read what needs attention ([Admin Actions](./14-admin-actions.md#needs-attention))

## Common Concepts

### Status values

- `Queued`
- `Running`
- `Done`
- `Failed`
- `Cancelled`
- `Deleted`: a job that was cancelled by a person, by a change of its action, a stop rule, the deletion of its record or an
  erasure. The row stays; its `reason` says why.
- `Skipped`: the job did not run on purpose (its condition was false, a stop date had passed, a paused action was resumed with
  `skip`). The `reason` says which. The older statuses `skipped_user_disabled_notifications` and
  `skipped_user_disabled_emails` stay for a participant who switched that channel off.
- `Delivery unknown`: the job claimed to send, then the process died or timed out, so nobody knows whether the message left.
  Nothing sends it again by itself; a person decides ([below](#resolve-an-unknown-delivery)).

### Job types

- `Email`
- `Notification`
- `Task`

The planning job of a trigger is a core job of its own type, `action_plan`. It expands the configs of the actions the trigger
pinned into the jobs above and ends `done`; a planning job that fails is retried with growing waits and then opens a
`planning_failed` item. See [Scheduled Jobs and Action Runtime](../../developer/11-scheduled-jobs.md).

### Action-linked jobs

Jobs created from action execution keep links to:

- action, and the version it was planned from (`action_ref`, `action:<id>@v<n>`)
- source data table
- source data row, and the version of the record (`record_ref`, `record:<id>@v<n>`)
- the trigger log row that planned the job (`trigger_log_id`)
- where in the action it comes from (`position`: block, job and reminder keys and indexes, and the iteration)
- the arm the participant drew, for a randomized action (`arm`)
- parent scheduled job for reminders

## Get Scheduled Jobs

**Endpoint:** `GET /cms-api/v1/admin/scheduled-jobs`

### Query parameters

- `page`
- `pageSize`
- `search`
- `status`
- `jobType`
- `dateFrom`
- `dateTo`
- `dateType`
- `sort`
- `sortDirection`

### Example

```http
GET /cms-api/v1/admin/scheduled-jobs?page=1&pageSize=20&status=queued&jobType=email
Authorization: Bearer <token>
```

### Response shape

Returns:

- `scheduled_jobs`
- `totalCount`
- `page`
- `pageSize`
- `totalPages`

Each job includes:

- `id`
- `id_users`
- `user_email`
- `action_name`
- `data_table_name`
- `data_row`
- `job_types`
- `status`
- `description`
- `date_scheduled`
- `date_created`
- `date_to_be_executed`
- `date_executed`
- `config`
- `action_ref`, `record_ref`, `position`, `arm`, `trigger_log_id`
- `attempt` (a resend after an unknown delivery is the next attempt), `reason` (why it ended as it did: `condition_false`,
  `condition_error`, `stopped`, `paused_skipped`, `arm_removed`, `stale`, `timeout`, `delivery_confirmed`, ...)
- `subject_user_id` (the user the job is about; `id_users` is its recipient, `null` for a job to an external address)
- `redacted_at` (when the content of the job was removed because the participant's data was erased)

For a job of a randomized action a caller without the permission `admin.action.arms.read` gets `arm_hidden: true`, no `arm`,
no block key or index in `position`, and the texts replaced by `Hidden (randomized)`. See
[Blinding](./14-admin-actions.md#blinding).

## Get Scheduled Job Stats

**Endpoint:** `GET /cms-api/v1/admin/scheduled-jobs/stats` (permission `admin.scheduled_job.read`)

Returns `{ total, queued, done, failed, deleted }` for all jobs, from one grouped
query. It ignores the list filters. The status counts are independent (deleted
jobs still count toward `total`), so they do not have to sum to `total`.

## Get One Scheduled Job

**Endpoint:** `GET /cms-api/v1/admin/scheduled-jobs/{jobId}`

Use this to inspect the full job payload and transaction history.

## Execute a Scheduled Job

**Endpoint:** `POST /cms-api/v1/admin/scheduled-jobs/{jobId}/execute`

This runs the selected job immediately through `ScheduledJobExecutor`.

Supported execution types:

- email jobs
- push notification jobs
- task jobs

### Example

```http
POST /cms-api/v1/admin/scheduled-jobs/123/execute
Authorization: Bearer <token>
```

## Cancel a Scheduled Job

**Endpoint:** `POST /cms-api/v1/admin/scheduled-jobs/{jobId}/cancel`

Use this for queued jobs that should no longer run.

Jobs that are already `running`, `done`, or `failed` cannot be cancelled.

## Delete a Scheduled Job

**Endpoint:** `DELETE /cms-api/v1/admin/scheduled-jobs/{jobId}`

This is a soft delete. The row is kept for audit purposes and the status changes to `deleted`.

## Resolve an Unknown Delivery

**Endpoint:** `POST /cms-api/v1/admin/scheduled-jobs/{jobId}/resolve-delivery` (permission `admin.scheduled_job.manage`)

For a job with the status `delivery_unknown`. Body (both fields required):

```json
{ "outcome": "sent", "note": "Checked the mail log: delivered at 08:03." }
```

- `outcome: "sent"`: somebody checked that the message was delivered; the job becomes `done` (reason `delivery_confirmed`).
- `outcome: "resend"`: the job is queued again as its next attempt and runs on the next tick.
- `note` (1 to 500 characters) is kept in the transaction log of the job.

The open `delivery_unknown` item of the job closes as handled. For a job of an action the caller needs the right to view
that action. A job in another status answers `409` (`reason: not_delivery_unknown`); `resend` of a job whose content an
erasure removed answers `409` (`reason: job_redacted`). The answer is the job with its transactions, as in
[Get One Scheduled Job](#get-one-scheduled-job).

## Get Job Transactions

**Endpoint:** `GET /cms-api/v1/admin/scheduled-jobs/{jobId}/transactions`

This shows the audit log for:

- creation
- cancellation
- deletion
- execution result
- mail send result
- notification send result
- task execution result

## Manual Execution Outside the API

The same scheduler can also be driven from console commands:

```bash
php bin/console app:scheduled-jobs:execute-due
php bin/console app:scheduled-jobs:execute-one 123
```

## How to Read Job Config

The `config` payload usually contains some combination of:

- `email`
- `notification`
- `task`
- `condition`
- `schedule`
- `action_job_type`

### Examples

Email job:

```json
{
  "email": {
    "recipient_emails": "user@example.com",
    "subject": "Welcome",
    "body": "<p>Hello</p>"
  },
  "schedule": {
    "job_schedule_types": "immediately"
  }
}
```

Task job:

```json
{
  "task": {
    "task_type": "add_group",
    "groups": ["subject"]
  }
}
```

## Troubleshooting

### Job executes and fails

Check:

- email recipients exist
- notification target user has a row in `devices`
- a live Firebase app exists for that device's `app_id` ([push.md](push.md); keys are not CMS preferences)
- task groups exist
- on-execute condition still evaluates to true

### A job is `delivery_unknown`

It is waiting for a person. Look at the mail log or the push provider, then decide with
[`resolve-delivery`](#resolve-an-unknown-delivery).

### A job ended `skipped`, `failed` or `deleted`

Read its `reason` and its transactions. `condition_false` and `condition_error` come from the on-execute condition,
`stopped` from a stop rule, `paused_skipped` from a resume that chose to skip, `action_changed` from an edit or delete of the
action that cancelled its queued jobs, `stale` or `timeout` from a process that did not finish. Failures and unknown deliveries
also appear in the [needs-attention list](./14-admin-actions.md#needs-attention).

### Job never executes automatically

Check:

- `date_to_be_executed`
- cron for `app:scheduled-jobs:execute-due`
- job status is still `queued`
- the action of the job is not paused (a paused action's queued jobs are not claimed)

---

**Next:** [Admin Actions](./14-admin-actions.md) | **Previous:** [Admin Audit](./12-admin-audit.md) | **Back to:** [API Overview](../../README.md)
