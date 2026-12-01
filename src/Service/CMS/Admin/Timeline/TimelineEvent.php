<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

/**
 * One line of the participant timeline (contract C7).
 *
 * An event the caller may not see in full is still a line: it keeps its place, its time and its kind, so the order of
 * the timeline stays true, but its title is neutral and it carries no detail and no names (`visible: false`).
 *
 * `meta` is what the sources hand to {@see TimelineLinker}; it is never sent to a client.
 */
final readonly class TimelineEvent
{
    /**
     * @param array{user_id: int|null, label: string|null, kind: string} $actor who did it
     * @param array<string, int|string> $refs the things the event is about (`record_ref`, `action_ref`, `job_id`, `trigger_log_id`, `membership_ref`, `table_id`, `group_id`, `role_id`); the references a record was written under (`content_ref`, `page_ref`) are facts of the event and sit in its detail
     * @param array<string, mixed>|null $detail the facts of the event; null on an event the caller may not see
     * @param array{caused_by?: string, causes?: list<string>} $links how the event connects to others on the timeline
     * @param array<string, mixed> $meta what {@see TimelineLinker} needs; not part of the response
     */
    public function __construct(
        public TimelinePosition $position,
        public string $id,
        public TimelineKind $kind,
        public array $actor,
        public array $refs,
        public string $title,
        public ?array $detail,
        public bool $visible,
        public array $links = [],
        public array $meta = [],
    ) {
    }

    /** @param array{caused_by?: string, causes?: list<string>} $links */
    public function withLinks(array $links): self
    {
        return new self($this->position, $this->id, $this->kind, $this->actor, $this->refs, $this->title, $this->detail, $this->visible, $links, $this->meta);
    }

    /**
     * The event as the API sends it.
     *
     * @return array{id: string, at: string, kind: string, actor: array{user_id: int|null, label: string|null, kind: string}, refs: array<string, int|string>|\stdClass, title: string, detail: array<string, mixed>|null, links: array{caused_by?: string, causes?: list<string>}|\stdClass, visible: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'at' => $this->position->at(),
            'kind' => $this->kind->value,
            'actor' => $this->actor,
            // An empty map is an empty JSON object, not an empty list.
            'refs' => $this->refs === [] ? new \stdClass() : $this->refs,
            'title' => $this->title,
            'detail' => $this->detail,
            'links' => $this->links === [] ? new \stdClass() : $this->links,
            'visible' => $this->visible,
        ];
    }
}
