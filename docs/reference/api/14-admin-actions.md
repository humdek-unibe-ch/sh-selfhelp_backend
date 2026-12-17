# Admin Actions APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-16 (a form's table travels as `@form:<page keyword>/<section name>`, F607); 2026-12-09 (text store, task `2026-12-04-text-store` part 2: the texts of an action are rows of the text store, owner `action`; a notification subject or body holds a text key and a literal text answers `400 action_text_literal`, an index key `400 action_text_index_key`; the two bundle routes `GET /admin/actions/export` and `POST /admin/actions/import`; there is no language-independent row, so `language_independent_not_translatable` is gone); 2026-12-04 (an action condition has one shape, the text the action editor saves, and any other shape is refused on save); 2026-12-01 (the refusal of an action text under language id `1` and the Translations screen's save; the rest as verified on 2026-11-28).
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

An action says what should be planned when something happens. It has:

- one **trigger** (see below)
- for record triggers, one data table (`id_data_tables`)
- an optional `trigger_config` for the triggers that do not listen to a table
- one JSON `config` (blocks, jobs, reminders, randomizer, stop rules)

When the trigger fires, the runtime queues one planning job that expands the config into scheduled jobs; the planner
writes one **trigger log** row per action that says what it planned or why it planned nothing. Nothing is sent while
planning: the jobs are delivered by the scheduler when they are due. See
[Scheduled Jobs and Action Runtime](../../developer/11-scheduled-jobs.md).

An action is a **versioned item**: every create and update writes a version (`action:<id>@v<n>`), and every job and
trigger log names the version it was planned from (`action_ref`). Editing an action never changes jobs that are already
planned unless the request says so.

## Trigger Types

| Trigger | Table | Fires when |
| --- | --- | --- |
| `started` | required | a save the caller marks `trigger_type: started` (a form that was opened, not finished) |
| `finished` | required | the default create/submit save |
| `updated` | required | an update save of an existing row |
| `deleted` | required | `DataService::deleteData()` removes a record |
| `group_joined` | none | a user joins a group of `trigger_config.group_ids` (none named: any group) |
| `group_left` | none | a user leaves such a group |
| `user_registered` | none | a registration is completed (validation done); `group_ids` optional |
| `user_inactive` | none | a user's last login is older than `trigger_config.inactive_days`; once per inactivity period |
| `time` | none | `trigger_config.time.at` (HH:MM, optionally on `days_of_week`) comes in the timezone of each member of `group_ids` |

`trigger_config` is checked against the trigger when the action is saved: `group_ids` is required for `group_joined`,
`group_left` and `time`, `inactive_days` (1 or more) for `user_inactive`, `time` for `time`. A record trigger needs
`id_data_tables`; the other triggers refuse it.

## Routes

| Route | Permission | What it does |
| --- | --- | --- |
| `GET /admin/actions` | `admin.action.read` | the actions the caller may view, each with `can_update` and `can_delete` |
| `GET /admin/actions/{actionId}` | `admin.action.read` | one action; for a randomized action `randomized`, and for a caller who may see arms `randomization_summary` and `random_seed` (a caller who may not gets `403 arms_hidden`) |
| `POST /admin/actions` | `admin.action.create` | create; the creator's roles get the grant on the new action |
| `PUT /admin/actions/{actionId}` | `admin.action.update` | update (a new version) |
| `DELETE /admin/actions/{actionId}` | `admin.action.delete` | mark deleted |
| `POST /admin/actions/{actionId}/restore` | `admin.action.delete` | bring a deleted action back |
| `POST /admin/actions/{actionId}/pause`, `/resume` | `admin.action.update` | stop and start planning |
| `POST /admin/actions/{actionId}/dry-run` | `admin.action.read` | what the current version would do; writes nothing |
| `GET /admin/actions/{actionId}/history` | `admin.action.read` | the versions, newest first |
| `GET /admin/actions/{actionId}/compare?from=&to=` | `admin.action.read` | what changed between two versions |
| `GET /admin/actions/{actionId}/trigger-logs` | `admin.action.read` | what each trigger planned, or why it did not |
| `GET /admin/actions/{actionId}/translations?language_id=` | `admin.action.read` | the texts of the action, every language or one: `[{ translation_key, content, language: { id, locale, language } }]` (a randomized action needs the right to see arms, `403 arms_hidden`) |
| `GET /admin/actions/plugin-job-types` | `admin.action.read` | the job types of enabled plugins |
| `GET /admin/actions/export?ids=1,2` | `admin.action.read` | one action bundle with the listed actions ([below](#export-and-import)) |
| `POST /admin/actions/import` | `admin.action.create` | create new actions from an action bundle ([below](#export-and-import)) |
| `GET /admin/attention`, `POST /admin/attention/{itemId}/resolve` | `admin.scheduled_job.read`, `.manage` | the needs-attention list ([below](#needs-attention)) |
| `POST /admin/scheduled-jobs/{jobId}/resolve-delivery` | `admin.scheduled_job.manage` | decide a job whose delivery is unknown ([below](#delivery-unknown)) |
| `POST /admin/users/{userId}/test-clock` | `admin.user.update` | move the clock of a test participant ([below](#test-participants)) |

A role holds the right to use a route; **which actions** it may use is a grant on each action (resource type `action`:
view, update, delete). The role that creates an action gets all three. A caller who may not view an action gets `404`
for it.

## Create Action

**Endpoint:** `POST /cms-api/v1/admin/actions`

Body: `name`, `id_action_trigger_types`, and as the trigger needs `id_data_tables` and `trigger_config`, `config`,
optional `translations`: `[{ "translation_key", "id_languages", "content" }]`, the texts of the action. A text of an
action is a row of the text store (owner `action`, one text per key and real language); the action has no table of its own
for them. The server assigns a stable `key` to every block, job and reminder that has none and stores their texts under
it.

A notification `subject` and `body` of a job (and of a reminder) hold a **text key**, never the text: for a job
`block_<block key>.job_<job key>.notification.subject` (`.body`), for a reminder
`block_<block key>.job_<job key>.reminders.<reminder key>.notification.subject` (`.body`). The text of each language is sent
in `translations` under that key. A text sent under a key the client made up for a new block, job or reminder is stored
under the key the server gave the element, so an editor can create an element and its texts in one save. Refusals:

| Status | `error` | Meaning |
| --- | --- | --- |
| 403 | | no right `admin.action.create`, no read right on the action's table, no update right on a group a task job (`add_group`, `remove_group`) names, or no view right on an attachment |
| 400 | `unknown_job_type`, `invalid_plugin_job_config` | see [Plugin Job Types](#plugin-job-types) |
| 400 | `action_text_literal` | a notification `subject` or `body` holds a text instead of a text key (`data.field` names it) |
| 400 | `action_text_index_key` | a text key names a block, job or reminder by its position (`block_0.job_1.notification.subject`) instead of by its key (`data.key` names it); older editors sent these, there is no compatibility path |
| 400 | | the trigger needs a table or a `trigger_config` it does not have, an attachment is not an uploaded asset |

Nothing is stored when a save is refused. The texts of an action can also be filled in language by language through the
Translations screen ([25-admin-translations.md](./25-admin-translations.md)), which writes one new version of the action
by the same path and asks the same `queued_jobs` question. A reader treats an empty text as missing and falls back along
the translation chain (the language, then the default language). The texts of an action travel with it in an
[action bundle](#export-and-import).

## Update Action

**Endpoint:** `PUT /cms-api/v1/admin/actions/{actionId}`

Any field of the create body, plus two answers to questions the server may ask. Blocks, jobs and reminders that the request
sends back with their `key` keep their identity; new ones get a key.

- **Queued jobs.** A save that writes a new version of an action with queued jobs answers
  `409 queued_jobs_decision_required` until the body has `queued_jobs`: `keep` (they run as planned, on their old
  `action_ref`), `cancel` (they are marked deleted) or `apply_text` (the new texts replace the old ones in the queued jobs
  whose job key still exists with unchanged non-text content; dates, recipients, conditions and arm stay). `apply_text`
  for a change that is more than text answers `400 apply_text_not_possible` and writes nothing.
- **Arms.** A change of the allocation of a randomized action (blocks, `random_elements`, even presentation, mode) when
  real participants were already assigned answers `409 randomization_locked` with `data.assigned_count` until the body has
  `randomization_change: "confirm"`. Assignments stay as they are; the version is labelled
  `Allocation change confirmed (N assigned)`. Test participants never lock an action.

Pausing, resuming and renaming are versions too. A save that changes nothing writes no version.

## Delete Action

**Endpoint:** `DELETE /cms-api/v1/admin/actions/{actionId}`

The action is marked deleted: it plans nothing, the list leaves it out, and `restore` brings it back. An action with
queued jobs answers `409 queued_jobs_decision_required` until the body has `queued_jobs`: `keep` (the queued jobs still run)
or `cancel`.

## Versions

`GET /admin/actions/{actionId}/history?page=&page_size=` lists the versions, newest first, with who saved each one, when,
and its label. `GET /admin/actions/{actionId}/compare?from=2&to=4` answers what changed between two versions (name,
trigger, table, config, texts, paused). Both read the journal, so a deleted action still has its history. A caller who may
not see arms gets `403 arms_hidden` for a randomized action (see [Blinding](#blinding)).

## Pause and Resume

A paused action plans nothing: a trigger that fires writes a trigger log row with the reason `paused`, and the runner does
not claim the action's queued jobs. `POST /admin/actions/{actionId}/pause` and `/resume` answer
`{ id, paused_at, version }`. A resume while queued jobs have become due answers `409 overdue_decision_required` with
`data.overdue_count` until the body has `overdue`: `send` (they run now) or `skip` (they end `skipped`, reason
`paused_skipped`). While a paused action has jobs that have become due, a `paused_overdue` item is open on the
needs-attention list; it closes by itself once the action runs again.

## Dry Run

`POST /admin/actions/{actionId}/dry-run` with `user_id`, `record_ref` (`record:<id>@v<n>`) or both runs the planner without
writing anything and answers `{ outcome }`: for each block and job what would be planned (type, recipient, date, rendered
subject), or why not. No job, trigger log, counter or assignment is written. A `record_ref` the caller may not read the
history of, or a user the caller may not access, answers `404`; a `record_ref` of another table `400
record_not_in_action_table`; a record owned by a different user than `user_id` `400 dry_run_inputs_mismatch`.

## Trigger Log

`GET /admin/actions/{actionId}/trigger-logs?page=&page_size=` lists what each trigger of the action did: the time, the
trigger, the user, the record version (`record_ref`), the action version (`action_ref`), the jobs it planned and the
`outcome`: `{ "planned": true, "blocks": [...] }`, or `{ "planned": false, "reason": "paused" }`. The reasons are `paused`,
`condition_false`, `condition_error`, `no_recipient`, `arm_removed`, `error`, and for a job that could not be dated
`missing_record_date` or `invalid_record_date`. A condition that decided something lists the values it was judged on, so
a skip says exactly why: `"inputs": { "score": 7 }`.

## Export and Import

An action travels as an **action bundle**: `tpfwb/action-bundle`, version `3.0`, the same envelope as every other
bundle (`format`, `version`, `exported_at`, `core_version`; a bundle of another format answers `400 bundle_format`, one of
another version `400 bundle_version` with `data.expected` and `data.received`, and there is no path for an older one).

**Export:** `GET /cms-api/v1/admin/actions/export?ids=1,2` (right `admin.action.read`). `ids` is a list of whole
numbers separated by commas, at most 100; anything else is `400`. Each action is read as `GET /admin/actions/{actionId}`
reads it, so the caller needs the view grant on **every** action of the selection: an action that does not exist is `404`,
one the caller may not view (or a randomized one whose arms the caller may not see, `arms_hidden`) is `403`, and either
refuses the whole export.

```json
{
  "format": "tpfwb/action-bundle",
  "version": "3.0",
  "exported_at": "<ISO 8601 time>",
  "core_version": "<core version>",
  "actions": [
    {
      "name": "Welcome mail",
      "trigger": "finished",
      "table": "@table:diary",
      "config": {
        "blocks": [
          {
            "key": "7f3a9c1d0b2e4a65",
            "block_name": "Welcome",
            "jobs": [
              {
                "key": "c5e1d2a9b8f04713",
                "job_name": "Send welcome mail",
                "job_type": "notification",
                "schedule_time": { "job_schedule_types": "immediately" },
                "notification": {
                  "notification_types": "email",
                  "recipient": "{{recipient.email}}",
                  "subject": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.subject",
                  "body": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.body",
                  "attachments": ["@asset:3f2c8a52-5b0e-4d7e-9a43-2f4f0d1c6b7a"]
                }
              }
            ]
          }
        ]
      },
      "texts": {
        "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.subject": { "de-CH": "Willkommen", "en-GB": "Welcome" },
        "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.body": { "de-CH": "<p>Hallo {{recipient.name}}</p>", "en-GB": "<p>Hello {{recipient.name}}</p>" }
      }
    }
  ]
}
```

An action is `{ name, trigger, table?, trigger_config?, config?, texts? }`: `trigger` is the code of the trigger type
(`finished`, `group_joined`, ...), `config` and `trigger_config` are the stored objects with the stable keys of their
blocks, jobs and reminders, and `texts` is `text key => locale => text` (the texts of every language of the install, by
the locale of the language). Where the config names a thing of this install by its id, the bundle names it by a
**reference** that another install can resolve: `@table:<name>` for the trigger table and the data tables of stop rules
and reminder forms, `@form:<page keyword>/<section name>` for a table that belongs to a form (its name is the id of the
form section), `@group:<name>` for the groups of a trigger, a stop rule, the target groups and the `add_group` /
`remove_group` jobs, `@asset:<uuid>` for the attachments of a notification. The paused state, the random seed, the
assignments, the planned jobs, the trigger logs and the versions belong to the install and are not exported. The form
token names the live page that holds the form section and that section's name. A form section without a name, a page
without a keyword, or a form table that no live page holds still refuses the export: the answer is `400` and names the
action and the table. Import finds the live page by keyword, the section by name among its sections, and calls
`DataTableService::createDataTableForFormSection`. A `@form:` that this install cannot resolve is `400 bundle_reference`.

**Import:** `POST /cms-api/v1/admin/actions/import` with `{ "bundle": { ... } }` (right `admin.action.create`; `401`
without a session). It creates **new** actions with new ids, through the path of a normal creation
(`AdminActionService::createAction`): the caller needs read on the trigger table, update on every group a task job names
and view on every attachment, and the creator's roles get the grants of any new action. The answer is `201`
`{ imported, actions: [{ id, name }], warnings }`. A name need not be unique, so importing a bundle twice makes two actions.

The import is **all or nothing**: one transaction holds every action, its texts, the creator's grants, its first version and
its log entry, and a refusal of the second action takes the first one back. Before anything is written the import checks the
whole bundle and lists every problem it finds:

| Status | `error` | Meaning |
| --- | --- | --- |
| 400 | `bundle_format`, `bundle_version` | the file is no action bundle of version `3.0` |
| 400 | `bundle_reference` | a `@table:`, `@form:`, `@group:` or `@asset:` that nothing on this install resolves; `data.errors` is a list of `{ path, code, message }` with the place in the bundle (`actions[0].table`) |
| 400 | `bundle_invalid` | any other problem (no name, a trigger code this install lacks, `texts` that is not `key => locale => text`, an entry that is no object, no actions or more than 100); the same `data.errors` list |
| 403 | | the caller may not create an action, read the trigger table, update a named task group or view an attachment |

A text in a locale this install does not have is left out and listed in `warnings` (`{ path, code: "unknown_locale",
message }`); everything else imports.

## Action Config Concepts

The config is one JSON object (`config/schemas/api/v1/requests/admin/action_config.json`). Its top-level keys:

- `blocks` (required): the blocks, each with its jobs
- `condition`: when it is false the whole action plans nothing
- `randomize`, `randomizer`, `randomization_mode`: see [Randomization](#randomization)
- `stop_rules`: see [Stop Rules](#stop-rules)
- `repeat`, `repeater`, `repeat_until_date`, `repeater_until_date`: see [Repetition](#repetition)
- `target_groups`, `selected_target_groups`: see [Target Groups](#target-groups)
- `overwrite_variables`, `selected_overwrite_variables`: see [Overwrite Variables](#overwrite-variables)
- `clear_existing_jobs_for_action`, `clear_existing_jobs_for_record_and_action`: see [Cleanup Flags](#cleanup-flags)

Every block, job and reminder has a stable `key` (12 to 32 characters `a-z0-9`). The server assigns one to every item that has
none, so an editor that does not know about keys still works. Send the keys back when you save: an item with its key keeps its
identity (its texts, its assignments and its history); an item without one is new. The texts of jobs and reminders are stored
under their key, so moving a block does not move a text.

## Blocks and Jobs

An action contains blocks.

Each block contains jobs.

Conditions can exist on:

- action
- block
- job
- reminder

If a condition fails, that level is skipped.

A condition has one shape: the text the action editor saves. It is an empty string for none, otherwise the JSON text of the
rule the condition builder made (the builder may wrap that text in a JSON string once more). The job and reminder
`on_job_execute.condition` is the same text. Saving an action with a condition in any other shape (an object such as
`{ "jsonLogic": … }`, a list, `null`, a number), or with text that is not the JSON of a rule, answers `400` naming where it sits,
for example `blocks.0.jobs.1.condition`. The planner and the job runner read only that text; a stored condition they cannot read
is an error (`condition_error`), never a pass.

A condition that cannot be judged (a malformed rule, an unknown field) is an error, not a pass: that level is skipped, the
trigger log says `condition_error` and the [needs-attention list](#needs-attention) gets an item. A condition that decided
something lists the values it was judged on in the trigger log.

## Supported Job Types

### `add_group`

Schedules a task job that adds the target user to one or more groups.

### `remove_group`

Schedules a task job that removes the target user from one or more groups.

### `notification`

Schedules either:

- an email job when `notification.notification_types = email`
- a push notification job when `notification.notification_types = push_notification`

### `notification_with_reminder`

Creates the main notification plus reminder child jobs.

### `notification_with_reminder_for_diary`

Same as above, plus reminder validity window metadata used to clean reminders once the target form is completed.

### Any other `job_type`

Any other `job_type` is a **plugin job**: a job type that an *enabled* plugin offers to actions (a `scheduledJobs[]`
entry with `actionPlannable: true` in its manifest). See [Plugin Job Types](#plugin-job-types).

## Plugin Job Types

A plugin that does work after a record is saved (call a service, build a report, send a message of its own kind)
declares a job type in its manifest. The editor then offers the type as a job, builds the job's form from the type's
schema, and the runtime plans the job like any other. The job is a normal `scheduled_jobs` row; the plugin's job
handler runs it when it is due.

### List the types

**Endpoint:** `GET /cms-api/v1/admin/actions/plugin-job-types`

Permission `admin.action.read` (route `admin_actions_plugin_job_types_get`). Response schema:
`config/schemas/api/v1/responses/admin/actions/plugin_job_types.json`. Only types of **enabled** plugins that declare
`actionPlannable: true` are listed.

```json
{
  "status": 200,
  "data": [
    {
      "type": "example_note_job",
      "plugin_id": "example-plugin",
      "label": "Add a note to an item",
      "config_schema": {
        "type": "object",
        "properties": {
          "item_id": { "type": "integer", "title": "Item" },
          "note": { "type": "string", "title": "Note", "maxLength": 200, "format": "variable-text" }
        },
        "required": ["item_id"]
      },
      "resource_fields": { "item_id": "example_item" }
    }
  ]
}
```

- `type` is the value to put in the job's `job_type`.
- `config_schema` is a flat JSON Schema (`type: object`, `properties`, `required`) of the job's `plugin_config`. A
  string property with `format: variable-text` may hold `{{variables}}`.
- `resource_fields` maps a property of `plugin_config` to the resource type of the plugin item it holds. The editor
  may bind only an item they are allowed to view.

### Use a type in an action

Put the type in `job_type` and the values in `plugin_config`. The other fields (`job_name`, `schedule_time`,
conditions, repetition) are the same as for a core job.

```json
{
  "job_name": "Note for the item owner",
  "job_type": "example_note_job",
  "plugin_config": { "item_id": 12, "note": "Hello {{recipient.name}}" },
  "schedule_time": { "job_schedule_types": "immediately" }
}
```

### What is checked when the action is saved

`POST /admin/actions` and `PUT /admin/actions/{actionId}` check every job whose type is not a core type. Nothing is
stored when a check fails.

| Status | `error` | Meaning |
| --- | --- | --- |
| 400 | `unknown_job_type` | No enabled plugin offers the type. `data.job_type` and `data.path` name the job. |
| 400 | `invalid_plugin_job_config` | `plugin_config` breaks the schema of the type (wrong type, missing required property, a property the type does not declare). `data.path` is the first failing path, for example `blocks.0.jobs.0.plugin_config.priority`; `data.errors` lists all failures as `{ path, message }`. |
| 403 | `resource_not_bindable` | A property listed in `resource_fields` names a plugin item the person saving may not view. The superuser may bind any item. |

Core job types are not checked against plugins.

### What is planned when a record is saved

For each recipient the runtime plans one scheduled job whose `type` is the plugin's job type:

- `plugin_config` is copied from the action. A property with `format: variable-text` has its `{{variables}}` resolved
  (`{{recipient.*}}`, `{{record.<field>}}`, `{{system.*}}`); every other property is passed on as saved.
- The job's config also holds `record_id`, `data_table_id` and `trigger` (the trigger type that fired).
- Scheduling, repetition, target groups, the action, block and job conditions, and the cleanup flags work as for core
  jobs. A reminder is always a core job.
- If the plugin was disabled or removed after the action was saved, nothing is planned for the job; it never falls
  back to a core job.

The scheduler hands the job to the plugin's `PluginScheduledJobHandlerInterface` when it is due. A job that is due at
once wakes the scheduler, see [Scheduled Jobs and Action Runtime](../../developer/11-scheduled-jobs.md#wake-signal-immediate-jobs-start-at-once).

## Scheduling Options

Each job supports:

- `immediately`
- `on_fixed_datetime`
- `after_period`
- `after_period_on_day_at_time`
- `from_record_field`

### `from_record_field`

Dates the job from a date the participant gave in the record: `field_key` (a field of the action's table that holds
`YYYY-MM-DD` or a date with a time), `offset_amount` with `offset_unit` (`minutes`, `hours`, `days`, `weeks`),
`direction` (`before` or `after`) and an optional `at_time` (HH:MM in the recipient's timezone; without it the time of the
date is kept). "2 days before at 09:00" on 2026-12-24 is 2026-12-22 09:00 in the recipient's timezone. A value without a
timezone is read in the recipient's timezone; a date alone is midnight there. A date that has already passed makes the job
due at once.

A record without a usable date plans nothing for this job: the trigger log says `missing_record_date` (the field is empty)
or `invalid_record_date` (it is not a date), and a `missing_record_date` item opens in the [needs-attention list](#needs-attention).
It closes by itself when a later save of the record has a date.

## Repetition

### Repeat

Use:

- `repeat: true`
- `repeater.occurrences`
- `repeater.frequency`
- optional `daysOfWeek`
- optional `daysOfMonth`

### Repeat Until Date

Use:

- `repeat_until_date: true`
- `repeater_until_date.deadline`
- `repeater_until_date.repeat_every`
- `repeater_until_date.frequency`
- optional `schedule_at`
- optional weekday/monthday restrictions

## Target Groups

If `target_groups` is enabled, the runtime resolves all users in `selected_target_groups` and schedules jobs for each user.

If it is disabled, the runtime targets the user who triggered the input save.

## Overwrite Variables

If `overwrite_variables` is enabled, selected form values can override scheduling inputs at runtime.

Supported overwrite variables:

- `send_after`
- `send_after_type`
- `send_on_day_at`
- `custom_time`

A form value can no longer replace the recipient: the former `impersonate_user_code` is gone, and a value of that name in a
record changes nothing. Use [target groups](#target-groups) to address other people.

## Cleanup Flags

### `clear_existing_jobs_for_action`

Before new jobs are created, queued jobs for the same action and user are soft-deleted.

### `clear_existing_jobs_for_record_and_action`

Before new jobs are created, queued jobs for the same action and same data row are soft-deleted.

Useful for resubmits and edits where older queued jobs should not still fire.

## Randomization

`randomize: true` makes the action draw blocks for each participant: of its `blocks` it plans only `randomizer.random_elements`
(default 1). `randomizer.even_presentation: true` draws the least presented blocks first, from counts the server keeps for real
participants (they cannot be edited). `randomization_mode` is `sticky` (the default: a participant keeps the blocks of the first
draw for every later trigger) or `per_trigger` (every trigger draws again).

The draws can be reproduced. The action gets a `random_seed` when it is created and keeps it. Draw number *n* of a sequence is a
pure function of the seed, the sequence and *n* (`hmac-sha256-v1`: a Fisher-Yates shuffle driven by HMAC-SHA256), so the same
seed and the same order of participants give the same assignments. Real participants and [test participants](#test-participants)
draw from separate sequences: a test participant never changes what a real participant gets and is not counted. The draw is
made in the planning transaction with the sequence locked, so two triggers at the same moment never share a position. A
[dry run](#dry-run) never draws.

The detail of a randomized action holds `randomized` and, for a caller who may see arms, `randomization_summary` (a plain
account for a methods section: the method, the blocks, how many are drawn, the seed and algorithm, how many participants were
assigned, every confirmed allocation change with its version and date) and `random_seed`. After real participants were
assigned, a change of the allocation is refused until the editor confirms it, see [Update Action](#update-action).

## Stop Rules

`stop_rules` lists reasons to stop sending a participant what the action queued. Each rule has a `kind`:

| `kind` | Field | The participant's queued jobs of the action stop when |
| --- | --- | --- |
| `form_finished` | `data_table_id` | the participant saves a finished record in that table |
| `group_left` | `group_id` | the participant leaves that group |
| `date` | `at` (UTC) | the date has passed: a job that would run after it is not run |

The first two cancel the queued jobs in the transaction of the save or of the membership change; they end deleted with the
reason `stopped`. A `date` rule is judged when the runner reaches the job: it ends `skipped` with the reason `stopped`.
Nothing is removed, so the job list still shows what was planned and why it did not run.

## Blinding

Somebody who runs a study should not have to know who got which arm. The permission `admin.action.arms.read` decides: it guards
no route, it changes what the others show (rule 4.14 names it as a response-shaping permission, the one kind that needs no
route). Without it, for a randomized action:

- `GET /admin/actions/{actionId}`, `history` and `compare` answer `403 arms_hidden`;
- a job shows no arm, no block, no group ids and no texts (they read `Hidden (randomized)`); the log of the job keeps what
  happened (`Job executed:`, `Job skipped:`, ...) and a group change reads `Group change by a randomized action`;
- the job list does not search inside the texts of the jobs of an arm;
- the trigger log keeps `planned` and the action-level reason, and nothing of the arm, the picks or the values a condition was
  judged on;
- the needs-attention list shows the item without its detail (`detail_hidden: true`).

An action counts as randomized when it randomizes now or ever assigned a participant or drew from its sequence, so a past arm
stays hidden after the action stopped randomizing. The roles that may update actions hold the right by default; taking it
from a role blinds that role.

Limits, which the randomization summary states as well: blinding hides the arms from the screens and the API, not from a
person who reads the database. Three things stay visible: differences between the arms in timing, in the number of jobs or
in the forms they use; the current members of a group that an arm adds people to, to everyone who may read that group (give
blinded roles no read on arm groups, or use neutral group names); and what a plugin randomizes by itself, which the seed
does not cover.

## Needs Attention

`GET /admin/attention?status=open|resolved&kind=&include_test=&page=&page_size=` is one list of what a person must look at
about planning and sending, newest first, limited to the actions the caller may view, with `open_count` for a dashboard badge.
Items of test participants are left out unless `include_test=true`. An item has a `kind`:

| `kind` | It means |
| --- | --- |
| `planning_failed` | the planning job of a trigger failed after all its attempts, so that trigger planned nothing |
| `delivery_failed` | a job that sends ended `failed` (the detail holds a short error message) |
| `delivery_unknown` | a job's delivery is unknown, see [Delivery Unknown](#delivery-unknown) |
| `condition_error` | the on-execute condition of a job raised an error; the job ended `failed` |
| `paused_overdue` | a paused action has jobs that became due (`overdue_count`) |
| `missing_record_date` | a record has no usable date for a `from_record_field` job |

There is one open item per cause: a repeated observation updates the item instead of adding another. An item closes by itself
when its cause is gone (the job is deleted, cancelled or erased, or later succeeds; the action runs again; the record has a
date) with `resolution: "auto"`. `POST /admin/attention/{itemId}/resolve` with `{ "note": "..." }` closes it by hand
(`resolution: "handled"`, the note is kept). The detail holds codes, ids and counts, never an address or a rendered text.
Reading the list needs `admin.scheduled_job.read`; resolving needs `admin.scheduled_job.manage`.

## Delivery Unknown

A job that sends (an email or a push notification) is claimed in one transaction and sent outside it. If the process dies or
runs into the time limit after the claim, nobody knows whether the message left. Such a job ends `delivery_unknown` with the
reason `timeout` or `stale`, and nothing sends it again by itself, because that could mean a participant gets it twice. A
`delivery_unknown` item opens in the needs-attention list. A job of any other type that is left running ends `failed` with the
reason `stale`.

`POST /admin/scheduled-jobs/{jobId}/resolve-delivery` (permission `admin.scheduled_job.manage`) decides it:

```json
{ "outcome": "sent", "note": "Checked the mail log: delivered at 08:03." }
```

- `sent`: somebody checked that the message was delivered; the job becomes `done` (reason `delivery_confirmed`).
- `resend`: the job is queued again as its next attempt and runs on the next tick.

Both close the item (`resolution: "handled"`) and keep the note in the transaction log of the job. A job that is not
`delivery_unknown` answers `409` (`reason: not_delivery_unknown`); `resend` of a job whose content an erasure removed answers
`409` (`reason: job_redacted`).

## Test Participants

A user marked `is_test` (field of the create and update user bodies) is a **test participant**. The runtime treats such a user
like any other, with three differences: the user has a test clock, draws from their own randomization sequence without being
counted, and their needs-attention items are left out of the list by default.

`POST /admin/users/{userId}/test-clock` (permission `admin.user.update`) moves the clock of a test participant:

```json
{ "advance": "1d" }
```

`advance` is `<n>h`, `<n>d` or `<n>w` and adds to the offset the user already has (never more than one year in all); `{ "reset": true }`
puts the clock back to the real time. A user who is not a test participant answers `400 not_a_test_user`. Everything that
decides by time for that person reads their clock: planning dates, which jobs are due, execution conditions, inactivity, time
triggers and stop dates. Jobs that become due run on the next scheduler tick, so a study team can see tomorrow's jobs today.

## Example Config

```json
{
  "target_groups": false,
  "overwrite_variables": true,
  "selected_overwrite_variables": ["send_after"],
  "clear_existing_jobs_for_record_and_action": true,
  "blocks": [
    {
      "key": "7f3a9c1d0b2e4a65",
      "block_name": "Welcome",
      "jobs": [
        {
          "key": "c5e1d2a9b8f04713",
          "job_name": "Send welcome mail",
          "job_type": "notification",
          "schedule_time": {
            "job_schedule_types": "immediately"
          },
          "notification": {
            "notification_types": "email",
            "from_email": "noreply@example.com",
            "from_name": "TPF Workbench",
            "reply_to": "support@example.com",
            "recipient": "{{recipient.email}}",
            "subject": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.subject",
            "body": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.body",
            "attachments": []
          }
        }
      ]
    }
  ]
}
```

The subject and the body are text keys; the texts are sent next to the config, one per key and language:

```json
{
  "translations": [
    { "translation_key": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.subject", "id_languages": 2, "content": "Willkommen" },
    { "translation_key": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.subject", "id_languages": 3, "content": "Welcome" },
    { "translation_key": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.body", "id_languages": 2, "content": "<p>Hallo {{recipient.name}}</p>" },
    { "translation_key": "block_7f3a9c1d0b2e4a65.job_c5e1d2a9b8f04713.notification.body", "id_languages": 3, "content": "<p>Hello {{recipient.name}}</p>" }
  ]
}
```

A literal `"subject": "Welcome"` is refused with `400 action_text_literal`.

### Email attachments

`notification.attachments` (also in the notification of a reminder) is a list
of **assets**, each given as the asset's delivery URL
(`/cms-api/v1/assets/<uuid>`; the frontend form `/api/assets/<uuid>` and an
absolute URL naming the same asset are accepted). Blank entries are ignored.
The check happens when the action is saved (`POST` and `PUT`), against the
person saving it, because the action later runs with system rights:

- a server file path, an external URL or anything else that is not an
  uploaded asset is refused with `400`;
- an asset that does not exist is refused with `400`;
- an asset the person saving may not view (the asset's groups, as on the
  website) is refused with `403`. The admin role may attach any asset.

Nothing is stored when a save is refused. When the mail is sent, only assets
resolve to a file: a server path in a stored config is skipped (with a warning
in the log) and the mail still goes out. Each attachment is named after its
asset uuid plus the extension of its mime type. The view right is checked at
save time only; restricting the asset's groups later does not change actions
that already name it.

### Template placeholders

Notification subject/body/recipient fields use Mustache `{{...}}` placeholders
only — the legacy at-style action placeholders are no longer supported.
Per-recipient scopes are rendered during fan-out:

- `{{recipient.email}}`, `{{recipient.name}}`, `{{recipient.user_name}}`,
  `{{recipient.code}}`, `{{recipient.timezone}}`
- `{{record.field_name}}` for submitted/source-row values
- `{{system.project_name}}`, `{{system.platform_url}}`

## End-User / Admin Usage Notes

When configuring actions:

1. choose the right trigger first
2. use conditions to narrow execution
3. use target groups carefully, because one save can schedule many jobs
4. use cleanup flags when an update should replace old queued jobs
5. use reminders only when the target form really exists and will be completed later
6. run a [dry run](#dry-run) before you save a change that plans many jobs
7. give a randomized action to a test participant first: their draws and clock are separate from the real participants

## How to Verify Your Action Worked

After saving input:

1. open the trigger log of the action: it says what the trigger planned, or why it planned nothing
2. open scheduled jobs admin list and filter by action, user, or source row
3. inspect the created job config (`action_ref`, `record_ref`, `position`, `arm`)
4. manually execute a queued job if needed
5. inspect job transactions
6. look at the [needs-attention list](#needs-attention) for items about the action

## Troubleshooting

### Nothing happens after save

Check:

- action is attached to the correct data table
- trigger type matches the save path
- action is not paused
- conditions are not failing (the trigger log shows `condition_false` with the values it was judged on)
- recipients resolve to real users (`no_recipient`)
- overwrite variables are present when required

### Jobs are created for the wrong user

Check:

- target groups
- the `id_users` stored in the saved form row

### A job planned nothing for a date field

Check the trigger log for `missing_record_date` or `invalid_record_date`: the field named by `field_key` is empty or is not
`YYYY-MM-DD` (optionally with a time). Fix the record and save it again; the needs-attention item closes by itself.

### A save of the action answers 409

- `queued_jobs_decision_required`: the action has queued jobs; send `queued_jobs` as `keep`, `cancel` or `apply_text`.
- `randomization_locked`: participants were already assigned; send `randomization_change: "confirm"` if the change is meant.
- `overdue_decision_required` (resume): jobs fell due while the action was paused; send `overdue` as `send` or `skip`.

### A job stays `delivery_unknown`

It is waiting for a person: see [Delivery Unknown](#delivery-unknown) and decide it with `resolve-delivery`.

### Reminder jobs stay queued even after form completion

Check:

- reminder target form id matches the completed form data table
- reminder job is still in the valid window

---

**Next:** [Frontend Pages](./15-frontend-pages.md) | **Previous:** [Admin Scheduled Jobs](./13-admin-scheduled-jobs.md) | **Back to:** [API Overview](../../README.md)
