<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Entity\Group;
use App\Entity\Page;
use App\Entity\PagesSection;
use App\Entity\Section;
use App\Repository\DataTableRepository;
use App\Service\CMS\DataTableService;
use App\Service\Core\BaseService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Where an action names something of this install, and how a bundle writes it: the one place that knows the slots of
 * an action (the references of the other bundles are {@see BundleReferences}).
 *
 * | Slot | Stored as | Bundle |
 * | --- | --- | --- |
 * | `trigger_config.group_ids[*]` | group id | `@group:<name>` |
 * | `stop_rules[*].group_id` | group id | `@group:<name>` |
 * | `selected_target_groups[*]` | group name | `@group:<name>` |
 * | `blocks[*].jobs[*].job_add_remove_groups[*]` | group id or name | `@group:<name>` |
 * | `stop_rules[*].data_table_id` | table id | `@table:<name>` |
 * | `blocks[*].jobs[*].reminder_form_id` | table id, name or display name | `@table:<name>` |
 * | `blocks[*].jobs[*].(reminders[*].)notification.attachments[*]` | delivery URL of an asset | `@asset:<uuid>` |
 *
 * The trigger table of the action is the same kind of reference ({@see tableToken()}, {@see table()}). No field of
 * an action config names a page: the redirect URL of a push notification is free text and travels as it is.
 *
 * Import writes each slot in the form the action editor stores: a group id where the slot holds an id, the name of the
 * group where it holds a name (the task job too, unless the name is all digits, which the job that runs reads as an id),
 * the id of a table as a number in `stop_rules` and as a string in `reminder_form_id`, the delivery URL of an asset.
 *
 * Export turns the values into tokens; a value that names nothing on this install stays as it is. A table that
 * belongs to a form (its name is the id of the form section) travels as `@form:<page keyword>/<section name>` when a
 * live page holds that section and both names are set; otherwise the export is refused. Import turns every token into
 * the value of its slot; a token that cannot be resolved is a `bundle_reference` problem, and every problem of the
 * bundle is collected before anything is written. A value that is no token stays as written, so the save that follows
 * judges it like any save.
 */
final class ActionBundleReferences extends BaseService
{
    private const GROUP_ID = 'group_id';
    private const GROUP_NAME = 'group_name';
    private const GROUP_SPEC = 'group_spec';
    private const TABLE_ID = 'table_id';
    private const TABLE_SPEC = 'table_spec';
    private const ASSET = 'asset';
    private const FORM = '@form:';

    /** The place in the settings of an action (`trigger_config.`, `config.` and the keys below it) => the kind of the value. */
    private const SLOTS = [
        'trigger_config.group_ids.*' => self::GROUP_ID,
        'config.stop_rules.*.group_id' => self::GROUP_ID,
        'config.stop_rules.*.data_table_id' => self::TABLE_ID,
        'config.selected_target_groups.*' => self::GROUP_NAME,
        'config.blocks.*.jobs.*.job_add_remove_groups.*' => self::GROUP_SPEC,
        'config.blocks.*.jobs.*.reminder_form_id' => self::TABLE_SPEC,
        'config.blocks.*.jobs.*.notification.attachments.*' => self::ASSET,
        'config.blocks.*.jobs.*.reminders.*.notification.attachments.*' => self::ASSET,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataTableRepository $dataTableRepository,
        private readonly BundleReferences $references,
        private readonly AssetStorageService $assetStorage,
        private readonly DataTableService $dataTableService,
    ) {
    }

    /**
     * The settings of an action with every number of this install replaced by a reference.
     *
     * @param array<string, mixed>|null $triggerConfig
     * @param array<string, mixed>|null $config
     * @return array{trigger_config: array<string, mixed>|null, config: array<string, mixed>|null}
     * @throws \App\Exception\ServiceException 400 when the action names a table that has no portable name
     */
    public function toPortable(string $actionName, ?array $triggerConfig, ?array $config): array
    {
        $map = fn (string $kind, int|string $value, string $path): int|string => $this->tokenOf($actionName, $kind, $value);

        return [
            'trigger_config' => $triggerConfig === null ? null : $this->asAssocArray($this->rewrite($triggerConfig, 'trigger_config', 'trigger_config', $map)),
            'config' => $config === null ? null : $this->asAssocArray($this->rewrite($config, 'config', 'config', $map)),
        ];
    }

    /**
     * The settings of an action with every reference replaced by the value of this install.
     *
     * @param array<string, mixed>|null $triggerConfig
     * @param array<string, mixed>|null $config
     * @param string $path where the action stands in the bundle, e.g. `actions[0]`
     * @param list<array{path: string, code: string, message: string}> $errors the references nobody can resolve are added
     * @param-out list<array{path: string, code: string, message: string}> $errors
     * @return array{trigger_config: array<string, mixed>|null, config: array<string, mixed>|null}
     */
    public function resolve(?array $triggerConfig, ?array $config, string $path, array &$errors): array
    {
        $map = function (string $kind, int|string $value, string $slotPath) use (&$errors): int|string {
            return $this->valueOf($kind, $value, $slotPath, $errors);
        };

        return [
            'trigger_config' => $triggerConfig === null ? null : $this->asAssocArray($this->rewrite($triggerConfig, 'trigger_config', $path . '.trigger_config', $map)),
            'config' => $config === null ? null : $this->asAssocArray($this->rewrite($config, 'config', $path . '.config', $map)),
        ];
    }

    /**
     * The reference of a table an action names.
     *
     * @throws \App\Exception\ServiceException 400 when the table belongs to a form (it has no name another install knows)
     */
    public function tableToken(string $actionName, DataTable $table): string
    {
        $name = (string) $table->getName();
        if ($name === '' || ctype_digit($name)) {
            $form = $this->formTokenOf($table);
            if ($form !== null) {
                return $form;
            }
            $this->throwBadRequest(sprintf(
                'Cannot export the action "%s": it names the data table "%s" (id %d), which belongs to a form and has no name another install knows.',
                $actionName,
                (string) $table->getDisplayName() !== '' ? (string) $table->getDisplayName() : $name,
                (int) $table->getId(),
            ));
        }

        return BundleReferences::to(BundleReferences::TABLE, $name);
    }

    /**
     * The table of the action `table` member; null, with the problem added to `$errors`, when it is no table
     * reference or names no table of this install.
     *
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param-out list<array{path: string, code: string, message: string}> $errors
     */
    public function table(mixed $token, string $path, array &$errors): ?DataTable
    {
        if (is_string($token) && str_starts_with($token, self::FORM)) {
            $table = $this->formTableOf($token);
            if ($table === null) {
                $errors[] = $this->unresolved($path, self::FORM, $token, 'The form table "%s" does not exist on this install');
            }

            return $table;
        }

        $table = $this->references->tableOf($token);
        if ($table === null) {
            $errors[] = $this->unresolved($path, BundleReferences::TABLE, $token, 'The data table "%s" does not exist on this install');
        }

        return $table;
    }

    /**
     * @param callable(string, int|string, string): (int|string) $map kind of the slot, the value, where it stands => the new value
     */
    private function rewrite(mixed $node, string $slot, string $path, callable $map): mixed
    {
        if (is_array($node)) {
            $rewritten = [];
            foreach ($node as $key => $child) {
                $rewritten[$key] = $this->rewrite(
                    $child,
                    $slot . '.' . (is_int($key) ? '*' : $key),
                    $path . (is_int($key) ? '[' . $key . ']' : '.' . $key),
                    $map,
                );
            }

            return $rewritten;
        }

        $kind = self::SLOTS[$slot] ?? null;
        if ($kind === null || !(is_string($node) || is_int($node)) || $node === '') {
            return $node;
        }

        return $map($kind, $node, $path);
    }

    /** The token of a value of this install; the value itself when it names nothing here. */
    private function tokenOf(string $actionName, string $kind, int|string $value): int|string
    {
        switch ($kind) {
            case self::GROUP_ID:
            case self::GROUP_NAME:
            case self::GROUP_SPEC:
                $group = $this->groupOf($kind, $value);

                return $group !== null && (string) $group->getName() !== '' ? BundleReferences::to(BundleReferences::GROUP, (string) $group->getName()) : $value;

            case self::TABLE_ID:
            case self::TABLE_SPEC:
                $table = $this->tableOfValue($kind, $value);

                return $table !== null ? $this->tableToken($actionName, $table) : $value;

            default:
                $uuid = $this->assetStorage->uuidFromReference((string) $value);

                return $uuid !== null ? BundleReferences::to(BundleReferences::ASSET, $uuid) : $value;
        }
    }

    /**
     * The value of this install for a token; the value itself when it is no token.
     *
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param-out list<array{path: string, code: string, message: string}> $errors
     */
    private function valueOf(string $kind, int|string $value, string $path, array &$errors): int|string
    {
        if (!is_string($value) || !str_starts_with($value, '@')) {
            return $value;
        }

        switch ($kind) {
            case self::GROUP_ID:
            case self::GROUP_NAME:
            case self::GROUP_SPEC:
                $group = $this->references->groupOf($value);
                if ($group === null) {
                    $errors[] = $this->unresolved($path, BundleReferences::GROUP, $value, 'The group "%s" does not exist on this install');

                    return $value;
                }

                $name = (string) $group->getName();
                // The editor stores the name of a group; the job that runs reads digits as an id, so a name of digits is written as the id
                $asId = $kind === self::GROUP_ID || ($kind === self::GROUP_SPEC && ctype_digit($name));

                return $asId ? (int) $group->getId() : $name;

            case self::TABLE_ID:
            case self::TABLE_SPEC:
                $table = $this->table($value, $path, $errors);
                if ($table === null) {
                    return $value;
                }

                return $kind === self::TABLE_ID ? (int) $table->getId() : (string) $table->getId();

            default:
                $asset = $this->references->assetOf($value);
                if ($asset === null) {
                    $errors[] = $this->unresolved($path, BundleReferences::ASSET, $value, 'The asset "%s" does not exist on this install; import the asset bundle first');

                    return $value;
                }

                return AssetStorageService::URL_PREFIX . $asset->getUuid();
        }
    }

    /**
     * The group a value names: by id for an id slot, by name for a name slot, either for a slot that takes both
     * (an id when it is all digits, as the job that runs reads it).
     */
    private function groupOf(string $kind, int|string $value): ?Group
    {
        $repository = $this->entityManager->getRepository(Group::class);
        $byId = $kind === self::GROUP_ID || ($kind === self::GROUP_SPEC && ctype_digit((string) $value));
        $group = $byId ? $repository->find((int) $value) : $repository->findOneBy(['name' => (string) $value]);

        return $group instanceof Group ? $group : null;
    }

    /**
     * The table a value names: an id, or for a slot that takes more the name or the display name of a live table, as
     * the reminder reads it.
     */
    private function tableOfValue(string $kind, int|string $value): ?DataTable
    {
        if (is_string($value) && str_starts_with($value, self::FORM)) {
            return $this->formTableOf($value);
        }
        if (is_int($value) || ctype_digit($value)) {
            return $this->dataTableRepository->find((int) $value);
        }
        if ($kind === self::TABLE_ID) {
            return null;
        }

        return $this->dataTableRepository->findOneBy(['name' => $value, 'deletedAt' => null])
            ?? $this->dataTableRepository->findOneBy(['displayName' => $value, 'deletedAt' => null]);
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private function unresolved(string $path, string $prefix, mixed $token, string $message): array
    {
        $name = BundleReferences::nameOf($prefix, $token);
        if ($name === null) {
            return [
                'path' => $path,
                'code' => BundleEnvelope::CODE_REFERENCE,
                'message' => sprintf('"%s" is not a reference of the kind this place takes (write %s<name>)', is_scalar($token) ? (string) $token : '', $prefix),
            ];
        }

        return ['path' => $path, 'code' => BundleEnvelope::CODE_REFERENCE, 'message' => sprintf($message, $name)];
    }

    /**
     * `@form:<page keyword>/<section name>` when a live page holds the form section of this table; null when
     * the section has no name, the page has no keyword, or no live page holds it (the export then refuses).
     */
    private function formTokenOf(DataTable $table): ?string
    {
        $name = (string) $table->getName();
        if ($name === '' || !ctype_digit($name)) {
            return null;
        }
        $section = $this->entityManager->find(Section::class, (int) $name);
        if (!$section instanceof Section) {
            return null;
        }
        $sectionName = (string) $section->getName();
        if ($sectionName === '') {
            return null;
        }
        $page = $this->livePageOf($section);
        if ($page === null) {
            return null;
        }
        $keyword = (string) $page->getKeyword();
        if ($keyword === '') {
            return null;
        }

        return self::FORM . $keyword . '/' . $sectionName;
    }

    /**
     * The form table `@form:<keyword>/<section name>` names on this install: the live page, the section of
     * that name on it, then the table of that section (created when it is still missing).
     */
    private function formTableOf(string $token): ?DataTable
    {
        $rest = BundleReferences::nameOf(self::FORM, $token);
        if ($rest === null) {
            return null;
        }
        $slash = strpos($rest, '/');
        if ($slash === false) {
            return null;
        }
        $keyword = substr($rest, 0, $slash);
        $sectionName = substr($rest, $slash + 1);
        if ($keyword === '' || $sectionName === '') {
            return null;
        }

        $page = $this->entityManager->getRepository(Page::class)->findOneBy([
            'keyword' => $keyword,
            'deletedAt' => null,
        ]);
        if (!$page instanceof Page) {
            return null;
        }

        foreach ($this->entityManager->getRepository(PagesSection::class)->findBy(['page' => $page]) as $link) {
            $section = $link->getSection();
            if ($section instanceof Section && (string) $section->getName() === $sectionName) {
                return $this->dataTableService->createDataTableForFormSection($section);
            }
        }

        return null;
    }

    /** The live page of lowest id that holds the section, or null. */
    private function livePageOf(Section $section): ?Page
    {
        $chosen = null;
        foreach ($this->entityManager->getRepository(PagesSection::class)->findBy(['section' => $section]) as $link) {
            $page = $link->getPage();
            if (!$page instanceof Page || $page->isDeleted()) {
                continue;
            }
            if ($chosen === null || (int) $page->getId() < (int) $chosen->getId()) {
                $chosen = $page;
            }
        }

        return $chosen;
    }
}
