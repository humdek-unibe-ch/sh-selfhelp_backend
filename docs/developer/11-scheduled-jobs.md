# Scheduled Jobs and Action Runtime

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-17 (`retention_cleanup` also deletes `activity_events` past `activity_retention_days`; D321); 2026-12-17 (push sends to every device with the matching Firebase app key; `users.device_token` and `firebase_config` are gone, D315); 2026-12-16 (runner settings history, journal kind `scheduler_settings`, D319; tick, concurrency and per-run limit come from env; the runner row no longer holds `interval_seconds` or `max_jobs_per_run`, D316; core job `retention_cleanup`); 2026-12-11 (blinding covers the Translations screen: `ActionTranslationAdapter` leaves out randomized actions); 2026-12-08 (the classes of the split of `JobSchedulerService` and `ActionSchedulerService`: `ScheduledJobExecutor`, `ScheduledJobDispatcher`, `EmailJobExecutor`, `NotificationJobExecutor`, `FirebaseMessagingClient`, `UnfinishedJobService`, `ScheduledJobStatusService`, `RecurringJobRequeuer`, `ScheduledJobCacheInvalidator`, `ActionJobContentBuilder`; the behaviour is unchanged); 2026-12-04 (every email job brings its recipient snapshot and every job has `config.schedule`; nothing reads a job without them).
Source of truth: Runtime code, configuration, migrations, and tests in this repository.

## Overview

`scheduled_jobs` is the one queue of the platform. **An action only plans**: when something happens it turns its config
into jobs; nothing in the planning path sends a message. A runner picks a job up when it is due and delivers it.

What can fire an action (the trigger kinds, lookup group `actionTriggerTypes`):

| Trigger | Fires when | Planned in the transaction of |
| --- | --- | --- |
| `started`, `finished`, `updated`, `deleted` | a record of the action's table is saved or deleted (`DataService`) | the record |
| `group_joined`, `group_left` | a user joins or leaves a group | the membership change (`MembershipRecorder`) |
| `user_registered` | a registration is completed (validation done) | the registration |
| `user_inactive` | the daily scan finds a user whose last login is older than `inactive_days`, with no trigger log for this action since that login | the recurring job of the scan |
| `time` | a local time of day comes for the members of the action's groups (`trigger_config`) | the recurring job of the time triggers |

The four record triggers need a data table; the other three leave `id_data_tables` empty.

## Runtime Flow

### 1. The event queues one planning job

Inside the transaction of the event, `ActionPlanQueue` queues one core job of type `action_plan` (a rolled-back event
leaves no job). Its config says what happened and to whom (`trigger`, `table_id`, `record_ref`, `record_id`, `user_id`,
`context`, `transaction_by`, `attempts`) and **which actions matched at that moment, each pinned to the version it had
then**: `actions: [{ "action_ref": "action:12@v3", "paused": false }]`. An action created, edited, paused or resumed
after the event does not change the plan, and a retry plans from the same versions.

The cleanup that belongs to the event runs in the same transaction, before the job is queued, so the new plan is never
touched by it: a deleted record cancels the queued jobs of its earlier triggers (never the jobs of its own `deleted`
plan), a finished form removes its reminders and applies the `form_finished` stop rules.

### 2. The planner plans in one transaction

After the commit the job runs in this process (`ActionPlanQueue::runNow`, which then also runs the jobs of the plan that
are due: an "immediately" email goes out in the request that caused it). When that does not happen (the process died,
immediate execution is switched off) the scheduler tick runs it.

`ActionJobExecutor` claims the job (`queued` to `running`), `ActionPlanner` plans every pinned action, and the claim,
the child jobs, one `action_trigger_logs` row per action, the randomization counts and assignments and the job's own
`done` are **one transaction**. A process that dies before that commit leaves the job `queued` and nothing else; after
it, everything exists and the job is `done`, so a retry can never plan twice. The in-process run and the scheduler claim
the same way: the second one finds the job `done`.

A plan that fails rolls back completely. The job gets the attempt count in its config, a backoff (30 s, doubled per
attempt) and one trigger-log row `error` per pinned action. After 5 attempts it ends `failed` with the error and opens a
`planning_failed` item on the needs-attention list. The record or membership change that caused it stays committed.

The planner reads the submitted values from the **record version** (`record_ref`), not from the live row. It calls the
condition service for every condition it meets (action, block, job, reminder); the trigger log keeps the values each
condition was judged on, so a skip says exactly why: `"outcome": { "planned": false, "reason": "condition_false",
"inputs": { "score": 7 } }`. The reasons of a plan that planned nothing are `paused`, `condition_false`,
`condition_error`, `no_recipient`, `arm_removed` and `error`; a job that could not be dated names `missing_record_date` or
`invalid_record_date` (and opens a `missing_record_date` item), and a job of a plugin that is gone names `plugin_missing`.

### 3. What a planned job carries

Every job has `action_ref` (the version it was planned from), `record_ref` for record triggers, `position` (the stable
keys of its block, job, reminder and repetition: the identity of the job inside the action), `arm` (the block key a
randomized action picked), `id_action_trigger_logs`, `attempt` and, for a skip or a cancellation, `reason`. No two live
jobs share action version, record version, position and recipient.

### 4. Delivery: claim, send, record

`ScheduledJobExecutor::executeJob()` claims a due job with one guarded `UPDATE` (committed), sends **outside** the claim
transaction, and records the result in its own transaction. Two runners, two ticks or a runner and a manual run never
both run a job.

- A false execution condition ends `skipped` with reason `condition_false`; an exception in a condition ends `failed`
  with reason `condition_error` and opens a `condition_error` item. A stop rule of kind `date` skips with `stopped`.
- A job that sends (email, push, or a plugin type whose handler implements `PluginScheduledJobDeliveryAwareInterface`)
  and stays `running` longer than the runner's stale limit becomes **`delivery_unknown`** at the next tick, with one
  `delivery_unknown` item per job. Nothing sends it again by itself: an administrator who checked says `sent` (the job
  becomes `done`) or `resend` (it queues as the next `attempt` and goes out once) through
  `POST /admin/scheduled-jobs/{jobId}/resolve-delivery`. Any other type that stays `running` ends `failed` with reason
  `stale`. The planning job never reaches this rule.
- Every mail carries the header `X-TPF Workbench-Job: <job id>/<attempt>`. It lets a mail log answer "was this sent"; it is not
  a duplicate guard.
- A failed delivery opens a `delivery_failed` item. Failed jobs are not retried.

### 5. Edits, pauses and stops

- **Edit with queued jobs.** Saving or deleting an action that has queued jobs answers `409 queued_jobs_decision_required`
  until the request says `queued_jobs: keep | cancel | apply_text`. `keep` leaves them on their old `action_ref`; `cancel`
  marks them deleted (reason `action_changed`); `apply_text` re-renders the texts of the queued jobs whose job key still
  exists with unchanged non-text content (`400 apply_text_not_possible` when the change is more than text). Dates,
  recipients, conditions and arm stay. Nothing is ever replanned.
- **Pause.** A paused action plans nothing (trigger log reason `paused`) and the runner does not claim its queued jobs.
  Resuming with overdue jobs answers `409 overdue_decision_required` until the request says `overdue: send | skip`
  (skipped jobs get reason `paused_skipped`). Pausing and resuming each write an action version.
- **Stop rules** (`stop_rules` in the config): `form_finished` (a finished save of that table cancels the queued jobs of
  this action for the user), `group_left` (a membership change cancels them), `date` (jobs after the date are skipped at
  execution). Cancelled jobs are marked deleted with a reason.
- **Dry run.** `POST /admin/actions/{actionId}/dry-run` (`admin.action.read`) with a `user_id`, a `record_ref` or both
  runs `ActionPlanner` with `dryRun` against the current version and answers the outcome tree: for each block and job
  the type, recipient, date and rendered subject, or the reason it plans nothing. It writes nothing (no job, trigger log,
  counter or assignment) and a randomized action never draws. A record the caller may not read the history of, or a user
  the caller may not access, is a `404`.
- **Record deleted.** The queued jobs planned from the record are cancelled; the jobs of the `deleted` trigger's own plan
  stay.
- **Timezone moves.** A job planned for a local wall-clock time ("07:00", `from_record_field` with a time) moves with the
  participant's timezone; an "after N hours" job keeps its instant (the job stores which kind it is).

## Versions and stable keys

An action is a versioned item (concept rule 5.6b): every create and update writes an `action` revision (name, trigger,
table, trigger config, config, texts, paused state) and the version is named `action:<id>@v<n>`. The history, compare and
restore routes read that journal. A delete marks the action deleted (it can be restored); nothing is removed.

Blocks, jobs and reminders carry a `key` (12 to 32 characters `a-z0-9`) that the **server** assigns and keeps. Counts,
assignments, `arm`, `position`, the match of `apply_text` and the translation keys (`block_<key>.job_<key>.notification.subject`)
all use the keys, so reordering blocks changes nothing about who got what, and a copied block gets keys of its own.

## Randomization

A randomized action keeps `action_randomization_counts` (picks per block key, updated under a row lock, for even
presentation), `action_assignments` (one row per participant in `sticky` mode: the first draw is stored and reused;
`per_trigger` draws each time) and `action_random_sequences` (the position in the seeded sequence). The draw is a pure
function of the action's `random_seed`, the method and the position (`hmac-sha256-v1`), so two databases with the same
seed and arrival order give the same assignments, and a concurrent draw never shares a position. Each assignment keeps the
algorithm, the position, the inputs and the `action_ref` it was drawn under.

- **Arm lock.** Changing the arms (adding, removing or reweighting a block) of a randomized action that has a real
  assignment answers `409 randomization_locked` with `data.assigned_count`; the request repeats with
  `randomization_change: "confirm"`, and the version is labelled `Allocation change confirmed (N assigned)`.
- **Summary.** The action detail carries `randomization_summary` (method, blocks, drawn count, mode and seed, and, as
  limits, what blinding does not hide) for the methods section of a paper. It holds the seed, so only a caller who may
  see arms gets it.
- **Blinding.** A caller without `admin.action.arms.read` sees no arm and no randomized block text: the action detail,
  history and compare answer `403 arms_hidden`, the job lists, job transactions and task-job config show `Hidden
  (randomized)`, trigger logs have no `blocks`, a group added by a randomized block shows no group name in the
  membership history, and the Translations screen lists, exports and saves no text of the action.

## Test participants

A user with `users.is_test` draws from a separate test sequence, never changes the real counts and never locks an arm.
`POST /admin/users/{id}/test-clock` (`advance` `1d`, `1w` or `<n>h`, or `reset`) moves the clock of that user only. Every
clock decision of the planner, the runner, the inactivity scan and the time triggers asks `UserClock` with the user id, so
a job planned "after 1 day" runs on the next tick once the test participant's clock was moved a day, while the same job of
a real participant stays queued.

## Needs attention

`attention_items` lists what a person has to look at: `planning_failed`, `delivery_failed`, `delivery_unknown`,
`condition_error`, `paused_overdue` (a resume with overdue jobs) and `missing_record_date`. There is one open item per
cause (a cause that is a job is named by the job; any other by kind, user and action), it closes by itself when its cause
is gone, or by hand with a note (`POST /admin/attention/{itemId}/resolve`). `GET /admin/attention` shows the open items of
the actions the caller may view, plus the items of plugin-queued jobs to a holder of `admin.scheduled_job.read`; the detail
of a randomized action is hidden from a caller without the right to see arms. Changes are announced with the change-notice
tag `attention`.

## Where an action shows up for a participant: the timeline

`GET /admin/users/{userId}/timeline` ([07-admin-users.md](../reference/api/07-admin-users.md#get-the-participant-timeline))
puts the runtime above next to the participant's records and memberships, newest first. A job is up to two lines
(`job_planned`, then `job_sent`, `job_failed` or `job_skipped`, or `job_cancelled`), a job whose texts were brought to a
newer version of the action gets `job_converted`, a trigger that planned nothing is `trigger_skipped` with its reason, and
`links` join them: a record version `causes` the jobs it planned, a reminder is `caused_by` its parent job. The internal
`action_plan` job is not a line (except one that failed). A caller who may not read scheduled jobs sees neutral lines
(time and kind only); a caller who may not see arms sees a randomized action's job without arm, block and texts.

Two moments are not columns of the job: when it was cancelled and when its texts were converted. The timeline reads them
from the audit journal of the job (`transactions`, by table and row, `idx_transactions_table_entry`) through the sentence
the writer logs: `Job cancelled by user` and `Job marked as deleted` (`ScheduledJobStatusService`), `Scheduled job marked as
deleted (<reason>)` (`ActionCleanupService`) and `Texts applied from <ref> to a job planned from <ref>`
(`ActionQueuedJobService`). **Do not reword those sentences without updating `JobTimelineSource`:**
`ParticipantTimelineRealFlowsTest` ends a job through every path and fails when a sentence changed.

## Erasure and redaction

Cleaning a user (`UserDataCleanerService`) deletes their trigger logs, assignments and attention items, keeps the
counts and sequence positions, and redacts the jobs **about** them that were sent to someone else (found through
`id_subject_users`): recipient, status, dates and `action_ref` stay; texts, values and `record_ref` go and `redacted_at`
is set. A queued one is also cancelled with reason `subject_erased`. Erasing a data table does the same for the jobs its
rows planned (reason `table_erased`) and strips `record_ref` and `inputs` from the trigger logs. A redacted job in
`delivery_unknown` stays so; `resend` answers `409 job_redacted`.

## Core Services

All services live in `src/Service/Action/` unless noted.

| Service | Responsibility |
| --- | --- |
| `ActionPlanQueue` | queues the `action_plan` job of every trigger, with the pinned actions; runs it after the commit |
| `ActionJobExecutor` | claims and finishes a planning job in one transaction; retry, backoff, trigger-log `error`, attention |
| `ActionPlanner` | plans the pinned actions of a job; dry run (`dryRun`) writes nothing |
| `ActionSchedulerService`, `ActionScheduleCalculatorService` | blocks, jobs, reminders to `ScheduledJob` rows; dates per recipient in their timezone (`UserClock`), also from a record field |
| `ActionJobContentBuilder` | what a planned job says: its texts rendered for one recipient, the addresses of a mail, the email, notification and plugin config |
| `ActionConfigRuntimeService`, `ActionTemplateContextBuilder` | decode the config, interpolate `{{variables}}` with the record version's values |
| `ActionRecipientResolverService`, `ActionConditionEvaluatorService` | recipients; conditions with the values they were judged on |
| `ActionRandomizer`, `SeededDraw`, `ActionRandomizationSummary` | counts, sticky assignments, seeded sequences, summary |
| `ActionStopRuleService`, `ActionCleanupService` | stop rules and the cancellations of record, form and reminder cleanup |
| `ActionTriggerScanner`, `CoreRecurringJobs`, `ActionMembershipHook` | inactivity and time triggers (recurring core jobs); group and registration triggers from the membership transaction |
| `ActionRevisionService`, `ActionKeyService` | the `action` journal and the stable keys |
| `ActionLifecycleService`, `ActionQueuedJobService` | pause, resume, delete, restore; keep, cancel or apply text for queued jobs |
| `ActionAccessService`, `ActionBlinding` | resource type `action` (view, update, delete grants) and the arm blinding |
| `Core\JobSchedulerService` | creates the job rows: config, recipient snapshots, reminder metadata, the wake signal |
| `Core\ScheduledJobExecutor`, `Core\ScheduledJobDispatcher`, `Core\RecurringJobRequeuer` | claim, run by job type and record one job; queue the next run of a recurring job |
| `Core\EmailJobExecutor`, `Core\NotificationJobExecutor`, `Core\FirebaseMessagingClient` | the delivery of an email and of a push (Firebase HTTP v1) |
| `Core\UnfinishedJobService`, `Core\ScheduledJobStatusService` | `delivery_unknown` or `failed` for a job left running; cancel, delete, skip and `resolve-delivery` |
| `Core\ScheduledJobCacheInvalidator` | what a change of one job clears in the cache |
| `Core\UserClock`, `Core\AttentionService`, `Core\ScheduledJobEraser` | the clock per user, the needs-attention table, redaction |
| `Core\TaskJobExecutorService` | add and remove groups (task jobs) |

Action email and notification templates use Mustache `{{...}}` placeholders only. `ActionTemplateContextBuilder` exposes
`{{recipient.email}}`, `{{recipient.name}}`, `{{recipient.user_name}}`, `{{recipient.code}}`, `{{recipient.timezone}}`,
`{{record.field_name}}`, `{{system.project_name}}` and `{{system.platform_url}}`. `overwrite_variables` changes only the
schedule fields of a job (`send_after`, `send_after_type`, `send_on_day_at`, `custom_time`): it is the submitter's own
schedule choice. A recipient can no longer be replaced by a validation code (`impersonate_user_code` is gone).

## Scheduled Job Persistence

Core job state stays on `ScheduledJob` (`scheduled_jobs`): `id_users` (the recipient), `id_subject_users` (the participant
the job is about), `id_actions`, `action_ref`, `id_data_tables`, `id_data_rows`, `record_ref`, `position`, `arm`,
`id_action_trigger_logs`, status, dates, `attempt`, `reason` and `redacted_at`. The statuses (lookup group
`scheduledJobsStatus`) are `queued`, `running`, `done`, `failed`, `skipped`, `delivery_unknown`, the two `skipped_user_disabled_*`
and `deleted` (a cancelled job; the row stays).

Reminder-only metadata lives in `scheduled_job_reminders` (`ScheduledJobReminder`): the owning and parent job, the reminder
target data table and record version, and the reminder session start and end. That keeps reminder state out of
`scheduled_jobs` while cleanup and lineage queries still work.

## Database Migration

The reminder metadata refactor is applied through Symfony/Doctrine migrations.

### Upgrade the database

Run the pending migrations:

```bash
php bin/console doctrine:migrations:migrate
```

This will:

- create `scheduled_job_reminders`
- add the reminder foreign keys and indexes
- remove obsolete reminder columns from `scheduled_jobs` when they exist

### Preview the upgrade SQL

```bash
php bin/console doctrine:migrations:migrate --dry-run
```

If you want to compare Doctrine mapping vs current database state:

```bash
php bin/console doctrine:schema:update --dump-sql
```

### Downgrade the database

To roll back the last migration:

```bash
php bin/console doctrine:migrations:migrate prev
```

Or migrate to a specific version:

```bash
php bin/console doctrine:migrations:migrate 20260413130000
```

To roll back this specific migration after it has been applied, migrate to the previous version before `20260413130000`.

### Migration file

The reminder metadata table (`scheduled_job_reminders`) ships in the
canonical baseline:

- `migrations/Version20260501000000.php`

## Execution Surfaces

### Admin API

Existing endpoint is still available:

- `POST /cms-api/v1/admin/scheduled-jobs/{jobId}/execute`

### Console

Execute all due queued jobs:

```bash
php bin/console app:scheduled-jobs:execute-due
```

Optional limit:

```bash
php bin/console app:scheduled-jobs:execute-due --limit=50
```

Execute one job manually:

```bash
php bin/console app:scheduled-jobs:execute-one 123
```

### Docker scheduler (v1) and cron fallback

In Docker production the tick source is a dedicated `scheduler` container running
the command in a loop every `SCHEDULED_JOBS_TICK_SECONDS` (default 60), with up to
`SCHEDULED_JOBS_CONCURRENCY` (default 4) jobs at once; a job that is due at once
wakes the loop before the tick ends. The DB-backed runner settings decide whether
work actually runs. See the "Docker Runner" section above. For non-Docker/manual deployments a host cron works too:

```cron
* * * * * cd /path/to/tpfwb-backend && php bin/console app:scheduled-jobs:execute-due --env=prod --no-interaction >> var/log/scheduled-jobs.log 2>&1
```

For local backend development in this repository, the root `docker-compose.yml`
also includes a `scheduler` service that runs the same command every
`SCHEDULED_JOBS_TICK_SECONDS` seconds (default `60`) so the due-runner can be
tested without a host cron.

## Email Execution

Email jobs are executed directly by `EmailJobExecutor` (the dispatcher calls it for every job of type `email`).

Stored config includes:

- sender
- reply-to
- recipients
- subject
- body
- attachments

Attachments are assets only: each entry is an asset's delivery URL, resolved to
the asset's file when the mail is built. A server path or an unknown asset in a
stored config is skipped with a warning and the mail still goes out (see
[Email attachments](09-asset-management.md#email-attachments)).

## Push Notification Execution

Push notifications are sent through Firebase HTTP v1 by `NotificationJobExecutor`. Full behaviour: [push-notifications.md](push-notifications.md).

When the job is created, `JobSchedulerService` writes one `scheduled_job_recipients` row with channel `notification` for its user.

Requirements:

- the recipient has at least one row in `devices`
- a live `firebase_apps` row whose `app_id` matches that device

The job sends to every device of that person, with the key of that device's app. A device whose app has no key is skipped (`no_key`). An FCM answer `UNREGISTERED` or HTTP `404` removes the device. The job succeeds when at least one device answered `ok`. There is no retry. With no device it fails with `no_device`; with devices but no matching key it fails with `no_key`. The transaction line names the counts `sent`, `no_key`, `unregistered`, `error`. The message carries `notification {title, body}` and `data {"url": <job url or "">, "job": <job public id>}`.

## Communication Preferences and Delivery Policy

Issue #29: users carry two persisted booleans, `users.receives_notifications`
and `users.receives_emails` (default `1`), editable from the profile page
(`PUT /auth/user/communication-preferences`) and admin user management.

Every scheduled `email` / `notification` job carries a `delivery_policy`
(lookup group `scheduledJobDeliveryPolicies`):

- `respect_user_preferences` (default) — if the delivery target maps to a known
  `User` who disabled that channel, the job is **skipped** at execution time, not
  failed.
- `required_system` — account/security mail (validation, password reset, 2FA,
  account-deletion, admin activation/resend). It ignores `receives_emails` and is
  always delivered. Set only by trusted backend paths
  (`UserValidationService`, etc.), never exposed as a casual admin toggle.

Enforcement lives in `EmailJobExecutor::execute()` /
`NotificationJobExecutor::execute()` and returns a typed `ScheduledJobExecutionResult`
(`done` / `failed` / `skipped`). Skipped deliveries:

- end in status `skipped_user_disabled_emails` or
  `skipped_user_disabled_notifications` (never `failed`);
- log a `send_mail_skipped` / `send_notification_skipped` transaction;
- set `date_executed`;
- do not make the due-runner command exit non-zero.

### Recipient snapshots and fan-out

`scheduled_job_recipients` is the only recipient source of an email job. Every
producer brings the `recipients` list: the action planner (one job per resolved
recipient) and the mails the system sends (validation, password reset, 2FA).
`JobSchedulerService::scheduleJobStrict()` (which
`scheduleJob()` wraps) refuses an email job without one before the job row
exists (`InvalidArgumentException`, so a refused job leaves nothing behind) and
persists one snapshot per recipient (`channel`, `recipient_type`,
`recipient_email`, `id_users`, `delivery_policy`, `resolved_from`). The
executor reads the first email snapshot; nothing derives a recipient from
`config.email.recipient_emails` or `ScheduledJob::getUser()` any more, and a job
without a snapshot fails on the empty address.

`ActionSchedulerService` **fans out**: a multi-recipient action email schedules
one job per resolved recipient user, so each job has exactly one primary
recipient and one clear terminal status (`done` / `failed` / skipped). External
addresses with no matching `User` are sent when valid (no stored preference to
apply).

## User-Timezone-Aware Scheduling

Wall-clock action times (e.g. "send at 07:00") are calculated in the recipient's
timezone and persisted in UTC on `scheduled_jobs.date_to_be_executed`.
`ActionScheduleCalculatorService::calculateDates()` takes an
`ActionScheduleContext` (recipient timezone + clock), and
`ActionSchedulerService` calculates dates **per recipient** so two users in
different timezones get different UTC instants for the same local rule.

`config.schedule` stores the intent: `wall_clock`, `local_datetime`, `timezone`,
`timezone_source`, and the original `rule`. The `wall_clock` flag records the
kind of the schedule: an absolute local time ("at 07:00", "2 days before at
09:00", a time on a day) or a relative one ("after 2 hours", "after 30 minutes").
Every job has it: an action job brings the one it was planned with, and any
other job (a mail the system sends, a plugin job, a recurring or planning job)
is stamped when it is created (`JobSchedulerService::storeJobConfig()`) with its
execution instant in the timezone of the person it belongs to, or the CMS
default (`wall_clock` false, `kind` `relative`). Nothing reads a job without
`config.schedule`.

When a user changes timezone, `ProfileService::updateTimezone()` calls
`QueuedJobTimezoneAdjustmentService::adjustForUser()`, which moves **only** the
user's **queued, future** jobs that were planned for a local wall-clock time, by
re-anchoring each job's intended local time to the new timezone. A job planned
"after N hours/minutes" keeps its instant: the participant did not become any
more or less overdue by travelling. The service logs a transaction and
invalidates scheduled-job caches. Moving the timezone forward can make jobs come
due; the runner then sends them in execution-time order
(`date_to_be_executed ASC, id ASC`) on its next tick.

Every clock decision of planning and running (the planner, the runner, the
inactivity scan, the time triggers, and the timezone move's "future") asks
`UserClock` with the user id. For a real
user it is the real time; for a test participant it is the real time plus
`users.test_clock_offset_seconds` (see [Test participants](#test-participants)).

## Docker Runner

The Docker scheduler container ticks `app:scheduled-jobs:execute-due` every
minute; the command delegates to `ScheduledJobRunnerService::runDueJobs()`, which
owns the operational concerns (settings, lock, run history). All
per-job execution still flows through the single
`ScheduledJobExecutor::executeJob()` entrypoint.

- `scheduled_job_runner_settings` — singleton row: `enabled`, `lock_ttl_seconds`,
  `stale_running_after_seconds`, `retention_max_runs`. Tick, concurrency and the
  per-run limit are env: `SCHEDULED_JOBS_TICK_SECONDS` (60), `SCHEDULED_JOBS_CONCURRENCY`
  (4), `SCHEDULED_JOBS_LIMIT` (50). A tick always runs.
  `GET /admin/scheduled-jobs/runner/settings/history` (`admin.scheduled_job.read`)
  lists the journal kind `scheduler_settings`.
- Core recurring job `retention_cleanup` runs daily at 02:30 UTC and deletes request-log rows past `request_log_retention_days`, then `activity_events` older than `activity_retention_days` (`0` keeps activity for ever).
- `scheduled_job_runner_runs` — one row per tick with trigger, status, counts
  (due/attempted/done/failed/skipped), timing, and `lock_acquired`.
- **Atomic claim:** `ScheduledJobRepository::claimQueuedJobForExecution()` runs
  `UPDATE ... WHERE id = :id AND id_job_status = queued`, so overlapping ticks
  cannot execute the same job twice. `scheduled_jobs.date_started` records the
  claim time and powers stale-running detection.
- **Lock:** a non-blocking Symfony Lock named `scheduled_jobs_runner`; lock
  contention records a `skipped_locked` run and exits success. Clustered/Docker
  deployments must set `LOCK_DSN=redis://redis:6379`.

### Console options

```bash
php bin/console app:scheduled-jobs:execute-due [--limit=N] [--force] [--dry-run] [--json] [--concurrency=N] [--woken]
```

- `--limit` caps jobs this tick (DB-level `setMaxResults`).
- `--force` bypasses the enabled flag (used by "Run now"). When `--limit` is omitted the command uses `SCHEDULED_JOBS_LIMIT` (default 50).
- `--dry-run` reports due counts / policy state without executing.
- `--json` emits a machine-readable summary for health tooling.
- `--concurrency=N` (1 to 32) runs each due job in its own child process, up to N at once, with the timeout of its
  job type. Without it the jobs run one after the other in this process. See
  [Parallel jobs and timeouts](#parallel-jobs-and-timeouts).
- `--woken` marks a tick that follows a wake signal: the tick runs now. See
  [Wake signal](#wake-signal-immediate-jobs-start-at-once).

```bash
php bin/console app:scheduled-jobs:wait --timeout=60
```

Waits for the wake signal for at most `--timeout` seconds, prints `woken` or `timeout`, and exits `0` either way. It is
the pause of the scheduler loop (it replaces `sleep`).

Exit `0` for normal completion (including policy/lock skips and cleanly
failed/skipped jobs); exit `1` only for infrastructure failure.

### Admin runner API

Under `/cms-api/v1/admin/scheduled-jobs/runner` (see
`AdminScheduledJobRunnerController`):

- `GET status` — settings, last run, queue counts, stale/health flags
  (`admin.scheduled_job.read`).
- `PUT settings`, `POST enable`, `POST disable` (`admin.scheduled_job.manage`).
- `GET settings/history` — journal kind `scheduler_settings` (`admin.scheduled_job.read`).
- `POST run-now` — `runDueJobs(trigger: manual, force: true)`
  (`admin.scheduled_job.execute`).

## Wake signal: immediate jobs start at once

Contract C13. `scheduled_jobs` stays the one queue (rule 6.1); the wake signal is only a doorbell, so a job that is
due now does not wait for the next tick.

- **Push.** When `JobSchedulerService::scheduleJob()` creates a job that is due now or earlier, it pushes one entry
  onto the Redis list `tpfwb:scheduled_jobs:wake` **after the commit** (`LPUSH`, then `LTRIM 0 0`: the list never
  holds more than one entry, because the entry only says "look at the queue"). Nothing is pushed when the transaction
  rolls back. A push that fails is logged as a warning and ignored: the job then starts at the next tick.
- **Wait.** `app:scheduled-jobs:wait --timeout=<s>` blocks on the list (`BLPOP`, in calls of at most 20 seconds),
  consumes the entry, prints `woken` or `timeout`, and exits `0`. When Redis cannot be reached it sleeps for the
  timeout instead, so the scheduler keeps its pace.
- **Entrypoints.** `docker/scheduler/entrypoint.sh` and `docker/scheduler/prod-entrypoint.sh` run `execute-due`,
  then `wait --timeout="${SCHEDULED_JOBS_TICK_SECONDS:-60}"`, and start again. After `woken` the next `execute-due`
  gets `--woken`. The enabled flag and the lock still apply; the per-run limit is `SCHEDULED_JOBS_LIMIT`. An
  immediate job therefore starts within about two seconds; jobs that are due later still run at the ticks. A tick always runs.
- **Configuration.** The list name is the parameter `tpfwb.scheduled_jobs.wake_key`
  (`config/packages/scheduled_jobs.yaml`); the test environment appends the `TEST_TOKEN` of the test database, so
  parallel test runs on one Redis do not wake each other. The meaning of `SCHEDULED_JOBS_TICK_SECONDS` did not
  change: it is the longest time between two ticks.

## Parallel jobs and timeouts

Contract C22. `execute-due --concurrency=<n>` runs each due job in its own child process,
`app:scheduled-jobs:execute-one <id> --by-cron-job`, up to `n` at once (1 to 32). A slow or stuck job then holds up
neither the other jobs nor the scheduler. Both scheduler entrypoints pass
`--concurrency="${SCHEDULED_JOBS_CONCURRENCY:-4}"`; set the environment variable `SCHEDULED_JOBS_CONCURRENCY` on the
`scheduler` container to change it. Without the option the command runs the jobs one after the other in its own
process, as before.

- **No job runs twice.** The child's `ScheduledJobExecutor::executeJob()` claims the job with one guarded `UPDATE`
  (`claimQueuedJobForExecution()`), so two runners, two ticks or a runner and a manual run never both execute a job.
- **Timeout per job type.** A plugin sets `scheduledJobs[].timeoutSeconds` (10 to 900) in its manifest; every other
  job type, the core ones included, gets 120 seconds (`ScheduledJobTimeouts`). A child that is still running after
  that is stopped (killed after a grace period of 3 seconds). The runner then ends the job
  (`UnfinishedJobService::endTimedOutJob()`), unless it reached an end state in the meantime: a job that sends and had been
  claimed becomes `delivery_unknown` with reason `timeout` (the claim is committed before the send, so the message may have
  gone out; see [Delivery](#4-delivery-claim-send-record)); any other job, and a job that was never claimed, becomes
  `failed` with the reason `timeout` in the transaction log. The other jobs of the tick run on. A child that dies by itself
  (a fatal error) leaves the job `running` once it had claimed it: the tick ends it later (`delivery_unknown` for a job that
  sends, `failed` with reason `stale` for any other); one that died before the claim leaves it queued.
- **Not limited.** A job that is run inside the process of the caller, for example `execute-one <id>` typed by hand,
  is not interrupted.
- **Lock.** While children run, the runner keeps its `scheduled_jobs_runner` lock alive.

## Jobs of plugins

A plugin declares job types in its manifest (`scheduledJobs[]`: `type`, `capability`, `label`, optional
`actionPlannable`, `configSchema`, `resourceFields`, `timeoutSeconds`) and implements
`PluginScheduledJobHandlerInterface`. The job is an ordinary `scheduled_jobs` row of that type; the scheduler hands it
to the handler when it is due. How actions plan such jobs:
[Admin Actions](../reference/api/14-admin-actions.md#plugin-job-types).

### Queue a job from code

`App\Plugin\ScheduledJob\PluginJobQueueInterface` (contract C13), for a listener of a domain event or any plugin
service:

```php
$id = $queue->queueNow('example-plugin', 'example_sync_job', ['item_id' => 12], $userId);
$id = $queue->queueAt('example-plugin', 'example_sync_job', ['item_id' => 12], null, new \DateTimeImmutable('+1 hour'));
```

- Both create a normal row (status queued) with the given config and user (`null` for a job of the system) and return
  its id. A job that is due at once wakes the scheduler after the commit.
- The plugin must be enabled and offer the type; the config must not use the keys the host owns (`condition`,
  `schedule`, `action_job_type`, `recurring`); the user must exist. Otherwise `\InvalidArgumentException`.
- Keep the config small and free of secrets; read secrets through `PluginSettingsInterface` when the job runs
  ([Admin plugin settings](../reference/api/24-admin-plugin-settings.md)).

### Recurring jobs

Contract C25. A plugin declares `recurringJobs: [{ name, type, cron, description }]`, `type` being one of its own
`scheduledJobs` types and `cron` a five-field schedule in UTC no closer than five minutes. There is no second queue:
the host keeps **exactly one queued job per entry**, a normal row of that type with the config
`{"recurring": "<name>"}`, due at the next time the cron matches (`PluginRecurringJobs`).

- On install, update and enable the row is created, re-aligned when the cron changed, and rows of entries the
  manifest no longer declares are removed. Enabling twice leaves one row.
- After **every** run, whatever its result (done, failed, timed out), the next row is queued, so a failed run never
  ends the series.
- On disable and uninstall the queued rows are removed.
- A scheduler that was down misses nothing: the overdue job runs once when it is back, and the next one is queued
  from that run.
- Everything that changes the rows runs under the lock `plugin_recurring_jobs`, so a lifecycle change and a finished
  run cannot both queue the next job. The lifecycle link is `PluginRecurringJobsListener`; a failure there is logged
  and never undoes the lifecycle change (the next enable or update repairs the queue).

## End-to-End Example

### Example action config concept

Form submit on `sleep_diary` with trigger `finished`:

- action condition: none
- block 1:
  - job 1: email immediately
  - job 2: add user to group after 1 day
  - reminder 1: push reminder after 2 hours

### Runtime sequence

1. frontend posts form data
2. `DataService::saveData()` inserts the row, writes the record version (`record:55@v1`) and, in the same transaction,
   `ActionPlanQueue` queues one `action_plan` job that pins the matching actions (`action:12@v3`)
3. the transaction commits
4. the planning job runs in this process: one transaction claims it, `ActionPlanner` interpolates the config with the
   values of `record:55@v1`, resolves the recipients, and `ActionSchedulerService` creates
   - the email scheduled job
   - the task scheduled job
   - the child reminder scheduled job

   each with `action_ref`, `record_ref` and `position`, plus one `action_trigger_logs` row (`planned: true`); the planning
   job ends `done` in the same transaction
5. the due email job is claimed (committed), sent outside the transaction, and recorded `done`
6. the delayed jobs stay queued until the scheduler tick reaches them (or an administrator runs them by hand)

## Extending Safely

To add a new action-driven job type:

1. extend `ActionSchedulerService::resolveScheduledJobType()`
2. persist its config in `JobSchedulerService::storeJobConfig()`
3. execute it in `ScheduledJobDispatcher::executeByType()`; if it sends something outside the database, make
   `ScheduledJobDispatcher::isSendingType()` know it (a plugin handler implements `PluginScheduledJobDeliveryAwareInterface`),
   so a job that was started and never finished becomes `delivery_unknown` and not `failed`
4. document it in admin docs
5. add tests, and a case in `tests/Service/Action/ActionSchedulingInvariantTest.php` if it changes what a plan produces

## Troubleshooting

### Job not scheduled

Check:

- was the form saved through `DataService`? Is there an `action_plan` job for the record, and what is its status
  (`queued` and retrying, `failed` with the error, `done`)?
- does the action trigger type match the save event, and was the action live (not deleted) when the record was saved? A plan
  uses the actions that matched **at that moment**.
- what does the trigger log of the action say (`GET /admin/actions/{id}/trigger-logs`)? A plan that planned nothing names the
  reason (`paused`, `condition_false` with the values the condition was judged on, `no_recipient`, `missing_record_date`, ...)
- did recipient resolution return no users?
- did `clear_existing_jobs_*` remove an older queued entry and no new one get created because of conditions?
- is the needs-attention list (`GET /admin/attention`) showing a `planning_failed` item?

### Job queued but not executed

Check:

- is `date_to_be_executed` in the past (on the owner's clock: a test participant's clock may be ahead)?
- is the action paused? A paused action's queued jobs are not claimed until it is resumed.
- was it an immediate job that failed during execution?
- did the on-execute condition fail (`skipped`, reason `condition_false`) or raise an error (`failed`, `condition_error`)?
- is the job `delivery_unknown`? It was started and never finished; nothing sends it again until an administrator decides
  (`resolve-delivery`).
- does the email job have valid recipients?
- does the notification job have a device and a Firebase key for that device's `app_id`? (`no_device` / `no_key` in the transaction)
- is cron running `app:scheduled-jobs:execute-due`?

## Files to Know

- `src/Service/CMS/DataService.php`
- `src/Controller/Api/V1/Auth/UserValidationController.php`
- `src/Service/Action/ActionPlanQueue.php`, `ActionJobExecutor.php`, `ActionPlanner.php` (the planning job)
- `src/Service/Action/ActionSchedulerService.php`, `ActionJobContentBuilder.php`
- `src/Service/Action/ActionScheduleCalculatorService.php`
- `src/Service/Action/ActionTemplateContextBuilder.php`
- `src/Service/Action/ActionRandomizer.php`, `SeededDraw.php`, `ActionBlinding.php`, `ActionAccessService.php`
- `src/Service/Action/ActionRevisionService.php`, `ActionKeyService.php`, `ActionLifecycleService.php`, `ActionQueuedJobService.php`
- `src/Service/Action/ActionTriggerScanner.php`, `CoreRecurringJobs.php`, `ActionMembershipHook.php`, `ActionStopRuleService.php`
- `src/Service/Core/UserClock.php`, `AttentionService.php`, `ScheduledJobEraser.php`
- `tests/Service/Action/ActionSchedulingInvariantTest.php` (seeded invariant test of the scheduler, group `golden`)
- `src/Service/Core/JobSchedulerService.php` (creates the jobs)
- `src/Service/Core/ScheduledJobExecutor.php`, `ScheduledJobDispatcher.php`, `RecurringJobRequeuer.php`, `ScheduledJobCacheInvalidator.php` (claim, run by type, record)
- `src/Service/Core/EmailJobExecutor.php`, `NotificationJobExecutor.php`, `FirebaseMessagingClient.php` (delivery)
- `src/Service/Core/UnfinishedJobService.php`, `ScheduledJobStatusService.php` (jobs left running; cancel, delete, resolve delivery)
- `src/Service/Core/ScheduledJobRunnerService.php`
- `src/Service/Core/QueuedJobTimezoneAdjustmentService.php`
- `src/Service/Core/ScheduledJobExecutionResult.php`
- `src/Service/Core/TaskJobExecutorService.php`
- `src/Command/ScheduledJobsExecuteDueCommand.php`
- `src/Command/ScheduledJobsWaitCommand.php`, `src/Service/Core/ScheduledJobWakeSignal.php` (C13)
- `src/Service/Core/ScheduledJobProcessPool.php`, `src/Service/Core/ScheduledJobTimeouts.php` (C22)
- `src/Plugin/ScheduledJob/PluginJobQueue.php`, `PluginJobQueueInterface.php`, `PluginRecurringJobs.php`, `PluginActionJobTypes.php` (C12, C13, C25)
- `src/EventListener/PluginRecurringJobsListener.php`
- `docker/scheduler/entrypoint.sh`, `docker/scheduler/prod-entrypoint.sh`, `config/packages/scheduled_jobs.yaml`
- `src/Controller/Api/V1/Admin/AdminScheduledJobRunnerController.php`
- `src/Entity/ScheduledJob.php`, `ScheduledJobRecipient.php`, `ScheduledJobRunnerSetting.php`, `ScheduledJobRunnerRun.php`
- `migrations/Version20260501000000.php` (canonical baseline; defines `scheduled_jobs` + `scheduled_job_reminders`)
- `migrations/Version20260605081254.php` (communication preferences + Docker runner schema/lookups/permission/routes)
