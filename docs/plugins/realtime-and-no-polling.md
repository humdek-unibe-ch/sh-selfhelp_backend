# Realtime & The No-Polling Rule

Audience: Plugin authors and backend developers.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-18 (own id is the public id, D329); 2026-12-17 (one stream; lifecycle is `plugin-state` with `change`; plugin updates use event `plugin` and the wrapped payload, D318); 2026-11-30 (host topics and the SDK hook checked against the code).
Source of truth: Plugin layer code and the schemas under this folder.

The TPF Workbench plugin ecosystem is **realtime-first**: every state
change that a UI depends on is published as a Mercure event, and
**no UI is allowed to poll the backend**. This is a hard architecture
rule.

## Why no polling

Polling kills the host in three ways:

1. **Trust cost** — every poll authenticates a JWT, walks the ACL,
   and re-reads the caller's permissions (`UserPermissionService::getUserPermissions()`). At
   1 Hz × 500 admins, that's ~500 ACL evaluations per second purely
   to ask "did anything change?".
2. **Cache cost** — polling invalidates the request-level cache on
   every request; the realtime path leaves the cache hot.
3. **UX cost** — the UI is **always** at least one poll interval out
   of date. Realtime UIs feel instant.

We accept the operational complexity of running a Mercure hub in
exchange for the above.

## The plugin realtime contract

Two kinds of topics carry plugin traffic:

| Topic | Who publishes | What |
|-------|---------------|------|
| `<prefix>/plugins/state` | the host (`PluginStateMercurePublisher`) | Event `plugin-state` with `change` `installed`, `enabled`, `disabled`, `updated`, `uninstalled` or `purged`; event `plugin-operation-progress` for each operation step. One admin topic; authorized by `AdminPluginStateTopicGrant`. |
| `<prefix>/plugin/<pluginId>/<topicKey>[/<param>/<value>]*` | the plugin, through `PluginRealtimePublisherInterface::publish()` | Topics the plugin declares in `realtimeTopics` of its manifest. Mercure event name `plugin`; payload `{"pluginId", "event", "payload"}`. |

A client hears both on the one stream of `GET /auth/events` ([31-live-sync-change-notices.md](../developer/31-live-sync-change-notices.md)). Stored-data changes stay `res:` tags of `changed`.

`<prefix>` is `MERCURE_TOPIC_PREFIX` (`MercureTopicResolver`). Live changes of
plugin **items** (a survey, a script) do not use plugin topics: the plugin reports
them with `PluginResourceServiceInterface::changed()` and the host sends a
`res:<type>:<id>` change notice ([host-hooks.md](./host-hooks.md),
[31-live-sync-change-notices.md](../developer/31-live-sync-change-notices.md)).

## Consuming on the frontend (web)

Plugins call the shared hook `usePluginRealtime` from
`@tpfwb/shared/plugin-sdk` (`src/plugin-sdk/realtime.ts`):

```tsx
import { usePluginRealtime } from '@tpfwb/shared/plugin-sdk';

usePluginRealtime({
  pluginId: 'tpfwb-pl-survey_js',
  topic: 'surveys/{surveyId}/responses',
  // values for the {placeholders}, then a message handler
});
```

The hook subscribes with the host's subscriber token (from
`GET /auth/events`), reconnects with exponential backoff (capped at 30 s), never
polls (when it cannot connect it reports `isOnline = false`), and unsubscribes on
unmount.

## Consuming on mobile

Mobile uses the wrapper described in
[`mobile-plugins.md`](./mobile-plugins.md); the API surface to plugin
authors is identical.

## Consuming inside the backend (PHP)

Some plugins need to **publish** their own topics. They depend on
`PluginRealtimePublisherInterface`:

```php
public function __construct(
    private readonly PluginRealtimePublisherInterface $realtime,
) {}

public function onResponseSaved(int $sectionId, int $userId): void
{
    $this->realtime->publish(
        pluginId: 'tpfwb-pl-survey_js',
        topicKey: 'survey/response/saved',
        payload: ['sectionId' => $sectionId, 'userId' => $userId],
    );
}
```

The publisher enforces the topic prefix, JWT signing, and an
`audience` claim that scopes the message to the right set of
subscribers (so admin-only events are not delivered to
unauthenticated subscribers).

### Updates for one user (`audience: 'user'`)

For a message that belongs to one person (the progress of their export, the result of their job), publish with
`audience: 'user'` and `topicParams: ['userId' => <positive integer user id>]`. The plugin keeps passing the integer;
the host puts the person's public id into the topic:

```php
$this->realtime->publish(
    'example-plugin',
    'export-progress',
    ['exportId' => 42, 'percent' => 60],
    ['audience' => 'user', 'topicParams' => ['userId' => $userId]],
);
```

- The topic is `…/plugin/<pluginId>/<topicKey>/userId/<public id>` and the update is **always private**.
- **Only that user's subscriber token carries the topic.** `GET /cms-api/v1/auth/events` lists the topics of the
  signed-in user in `pluginTopics` and in the `mercure.subscribe` claim of the token: for every topic key an *enabled*
  plugin declares in `realtimeTopics`, the topic with that user's public id, and no other user's. A guest gets none. A topic
  that declares a `requiredPermission` goes only to users who hold it.
- `publish()` throws `\InvalidArgumentException` for `audience: 'user'` without a positive `userId`, with another topic
  parameter, or when `userId` is used with any other audience: the name `userId` is reserved for this audience, so a
  topic that the host grants is never published to for another purpose. An unknown user id is dropped with a warning.
- `GET /auth/events` lists each granted plugin topic in `pluginTopics` and in `topics` with events `["plugin", "changed"]`.
- The payload carries IDs and numbers, no content (see the topic naming rules below).

## Mercure hub reachability

The doctor's `mercure` site check does an HTTP GET against the
configured `MERCURE_PUBLIC_URL`. Any response is accepted — even
HTTP 401/400 — because the goal is to detect a **down** hub, not an
**unauthenticated** request. A `504 Gateway Timeout` or connection
refused trips the check to `error`.

## Topic naming rules

| Rule                                    | Why                                |
|-----------------------------------------|------------------------------------|
| Always `plugin/{pluginId}/…`            | Lets the publisher enforce the prefix per plugin. |
| Slash-separated, lower-case             | Mercure topic matching uses URI templates. |
| No PII in the topic itself              | Topics show in dev tools and logs. |
| Payload contains only IDs, not the full row | Subscribers re-fetch through the cached API to get the latest. |

## When polling is allowed

**Never**, with one exception: the `tpfwb:plugin:doctor` command
is allowed to poll the lock file at a 1 Hz tick when running with
`--watch`, because the doctor is a CLI tool and the lock file is on
local disk.

If you find yourself reaching for `setInterval` in a plugin UI, stop
and reach for a Mercure topic instead. The host-side cost of adding a
new topic is zero; the host-side cost of a new poll source is high.

## Related docs

- [Architecture](./architecture.md) (§ Realtime)
- [Mobile plugins](./mobile-plugins.md)
- [Plugin operations & rollback](./plugin-operations-and-rollback.md)
