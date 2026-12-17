<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\System\SystemInstanceService;
use App\Service\Text\TextKey;
use Psr\Clock\ClockInterface;

/**
 * The action bundle (`tpfwb/action-bundle`, version 3.0): actions with their config, their texts and references to
 * the things of an install they name (decided 2026-12-09, F510).
 *
 * ```json
 * { "format": "tpfwb/action-bundle", "version": "3.0", "exported_at": "...", "core_version": "...",
 *   "actions": [ { "name": "Welcome mail", "trigger": "finished", "table": "@table:diary",
 *                  "trigger_config": { }, "config": { "blocks": [ ... ] },
 *                  "texts": { "block_<key>.job_<key>.notification.subject": { "de-CH": "...", "en-GB": "..." } } } ] }
 * ```
 *
 * `trigger` is the code of the trigger type, `table` the reference of the trigger table of a record trigger, `config`
 * the config as an object with the stable keys of its blocks, jobs and reminders. The config holds text keys only;
 * the texts travel in `texts` by key and locale. The references inside are {@see ActionBundleReferences}.
 *
 * Export reads each action through the normal detail, so the caller needs `admin.action.read` and the read grant of
 * each action in the selection (and the right to see arms for a randomized one). Import creates new actions with new
 * ids through {@see AdminActionService::createActions()}, the path of a normal creation: the caller needs
 * `admin.action.create`, read on the trigger table, update on the groups of a task job and view of the attachments, and
 * the creator's roles get the same grants as for any new action. The import is all or nothing and lists every problem
 * it finds before it writes anything.
 */
class ActionBundleService extends BaseService
{
    /** Most actions in one bundle (export and import). */
    public const MAX_ACTIONS = 100;

    /** The code of an entry that cannot be an action. */
    public const CODE_INVALID_ACTION = 'invalid_action';

    /** The code of a text in a locale this install does not have (a warning: the rest imports). */
    public const CODE_UNKNOWN_LOCALE = 'unknown_locale';

    public function __construct(
        private readonly AdminActionReader $reader,
        private readonly AdminActionService $actions,
        private readonly AdminActionTranslationService $texts,
        private readonly ActionBundleReferences $references,
        private readonly LanguageRepository $languageRepository,
        private readonly LookupService $lookups,
        private readonly SystemInstanceService $instance,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The action ids of the `ids` query parameter of the export: whole numbers separated by commas.
     *
     * @return list<int>
     * @throws ServiceException 400 when the parameter is missing, holds something else or names too many actions
     */
    public function idsOf(mixed $query): array
    {
        if (!is_string($query) || trim($query) === '') {
            $this->throwBadRequest('The query parameter "ids" is required: the ids of the actions to export, separated by commas');
        }
        $ids = [];
        foreach (explode(',', $query) as $part) {
            $part = trim($part);
            if ($part === '' || !ctype_digit($part) || (int) $part < 1) {
                $this->throwBadRequest(sprintf('"%s" is not an action id', $part));
            }
            $ids[(int) $part] = true;
        }
        if (count($ids) > self::MAX_ACTIONS) {
            $this->throwBadRequest(sprintf('A bundle holds at most %d actions (%d selected): export fewer actions at a time', self::MAX_ACTIONS, count($ids)));
        }

        return array_keys($ids);
    }

    /**
     * The bundle of the given actions.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     * @throws ServiceException 404 an action that does not exist, 403 one the caller may not read (the export is
     *         refused as a whole), 400 one that names a table of a form
     */
    public function export(array $ids): array
    {
        $locales = [];
        foreach ($this->languageRepository->findLiveLanguages() as $language) {
            $locales[(int) $language->getId()] = (string) $language->getLocale();
        }

        $nodes = [];
        foreach ($ids as $id) {
            $nodes[] = $this->node($id, $locales);
        }

        return BundleEnvelope::wrap(BundleEnvelope::FORMAT_ACTION, $this->instance->getCmsVersion(), \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), ['actions' => $nodes]);
    }

    /**
     * Create the actions of a bundle.
     *
     * @param array<string, mixed> $bundle
     * @return array{imported: int, actions: list<array{id: int, name: string}>, warnings: list<array{path: string, code: string, message: string}>}
     * @throws ServiceException 400 `bundle_format`, `bundle_version`, `bundle_reference` or `bundle_invalid` (every
     *         problem listed, nothing created); 403 or 400 when a normal creation of an action would refuse it (nothing
     *         created)
     */
    public function import(array $bundle): array
    {
        BundleEnvelope::assertImportable($bundle, BundleEnvelope::FORMAT_ACTION);
        $entries = $bundle['actions'] ?? null;
        if (!is_array($entries) || $entries === [] || !array_is_list($entries) || count($entries) > self::MAX_ACTIONS) {
            throw BundleEnvelope::problemsRefusal([
                $this->problem('actions', self::CODE_INVALID_ACTION, sprintf('"actions" must be a list of 1 to %d actions', self::MAX_ACTIONS)),
            ]);
        }

        $idByLocale = [];
        foreach ($this->languageRepository->findLiveLanguages() as $language) {
            $idByLocale[(string) $language->getLocale()] = (int) $language->getId();
        }

        $errors = [];
        $warnings = [];
        $items = [];
        foreach ($entries as $index => $entry) {
            $items[] = $this->plan($entry, 'actions[' . $index . ']', $idByLocale, $errors, $warnings);
        }
        if ($errors !== []) {
            throw BundleEnvelope::problemsRefusal($errors, $warnings);
        }

        $created = [];
        foreach ($this->actions->createActions($items) as $action) {
            $created[] = ['id' => $this->asInt($action['id'] ?? 0), 'name' => $this->asString($action['name'] ?? '')];
        }

        return ['imported' => count($created), 'actions' => $created, 'warnings' => $warnings];
    }

    /**
     * One action as a bundle member.
     *
     * @param array<int, string> $locales language id => locale
     * @return array<string, mixed>
     */
    private function node(int $actionId, array $locales): array
    {
        // The read check of the detail, the one of an arm-blinded action included
        $this->reader->getActionById($actionId);
        $action = $this->reader->findLive($actionId);

        $name = (string) $action->getName();
        $node = ['name' => $name, 'trigger' => (string) $action->getActionTriggerType()?->getLookupCode()];

        $table = $action->getDataTable();
        if ($table !== null) {
            $node['table'] = $this->references->tableToken($name, $table);
        }

        $settings = $this->references->toPortable(
            $name,
            $action->getTriggerConfig(),
            $this->asAssocOrNull(ActionRevisionAdapter::decodeStored($action->getConfig())),
        );
        if ($settings['trigger_config'] !== null) {
            $node['trigger_config'] = $settings['trigger_config'];
        }
        if ($settings['config'] !== null) {
            $node['config'] = $settings['config'];
        }

        $texts = $this->textsOf($actionId, $locales);
        if ($texts !== []) {
            $node['texts'] = $texts;
        }

        return $node;
    }

    /**
     * The texts of an action as a bundle carries them: key => locale => text.
     *
     * @param array<int, string> $locales language id => locale
     * @return array<string, array<string, string>>
     */
    private function textsOf(int $actionId, array $locales): array
    {
        $texts = [];
        foreach ($this->texts->textsOf($actionId) as $key => $byLanguage) {
            foreach ($byLanguage as $languageId => $content) {
                if (isset($locales[$languageId]) && $locales[$languageId] !== '') {
                    $texts[(string) $key][$locales[$languageId]] = $content;
                }
            }
        }
        ksort($texts);
        foreach ($texts as &$byLocale) {
            ksort($byLocale);
        }
        unset($byLocale);

        return $texts;
    }

    /**
     * What the creation of the action of one bundle member takes (the body of `POST /admin/actions`), with every
     * reference resolved. The problems of the entry are added to `$errors`; the result is then not to be used.
     *
     * @param array<string, int> $idByLocale
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param list<array{path: string, code: string, message: string}> $warnings
     * @param-out list<array{path: string, code: string, message: string}> $errors
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return array<string, mixed>
     */
    private function plan(mixed $entry, string $path, array $idByLocale, array &$errors, array &$warnings): array
    {
        if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
            $errors[] = $this->problem($path, self::CODE_INVALID_ACTION, 'An action must be an object');

            return [];
        }
        $entry = $this->asAssocArray($entry);

        $name = $entry['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            $errors[] = $this->problem($path . '.name', self::CODE_INVALID_ACTION, 'An action needs a name');
        }
        $trigger = $entry['trigger'] ?? null;
        $triggerId = is_string($trigger) ? $this->lookups->getLookupIdByCode(LookupService::ACTION_TRIGGER_TYPES, $trigger) : null;
        if ($triggerId === null) {
            $errors[] = $this->problem($path . '.trigger', self::CODE_INVALID_ACTION, sprintf('"%s" is not an action trigger of this install', is_scalar($trigger) ? (string) $trigger : ''));
        }

        $data = ['name' => is_string($name) ? $name : '', 'id_action_trigger_types' => $triggerId];
        if (($entry['table'] ?? null) !== null) {
            $table = $this->references->table($entry['table'], $path . '.table', $errors);
            if ($table !== null) {
                $data['id_data_tables'] = (int) $table->getId();
            }
        }

        $settings = $this->references->resolve(
            $this->objectOrNull($entry['trigger_config'] ?? null, $path . '.trigger_config', $errors),
            $this->objectOrNull($entry['config'] ?? null, $path . '.config', $errors),
            $path,
            $errors,
        );
        if ($settings['trigger_config'] !== null) {
            $data['trigger_config'] = $settings['trigger_config'];
        }
        if ($settings['config'] !== null) {
            $data['config'] = $settings['config'];
        }
        $data['translations'] = $this->translations($entry['texts'] ?? null, $path . '.texts', $idByLocale, $errors, $warnings);

        return $data;
    }

    /**
     * The `translations` of a creation for the `texts` of a bundle member. A locale this install does not have is left
     * out and reported in `$warnings`.
     *
     * @param array<string, int> $idByLocale
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param list<array{path: string, code: string, message: string}> $warnings
     * @param-out list<array{path: string, code: string, message: string}> $errors
     * @param-out list<array{path: string, code: string, message: string}> $warnings
     * @return list<array{translation_key: string, id_languages: int, content: string}>
     */
    private function translations(mixed $texts, string $path, array $idByLocale, array &$errors, array &$warnings): array
    {
        if ($texts === null) {
            return [];
        }
        if (!is_array($texts) || ($texts !== [] && array_is_list($texts))) {
            $errors[] = $this->problem($path, self::CODE_INVALID_ACTION, '"texts" must be an object: text key => locale => text');

            return [];
        }

        $entries = [];
        foreach ($texts as $key => $byLocale) {
            $key = (string) $key;
            try {
                TextKey::assertValid($key);
            } catch (ServiceException|\InvalidArgumentException $e) {
                $errors[] = $this->problem($path . '.' . $key, self::CODE_INVALID_ACTION, $e->getMessage());
                continue;
            }
            if (!is_array($byLocale)) {
                $errors[] = $this->problem($path . '.' . $key, self::CODE_INVALID_ACTION, 'The texts of a key must be an object: locale => text');
                continue;
            }
            foreach ($byLocale as $locale => $content) {
                $locale = (string) $locale;
                if (!is_string($content)) {
                    $errors[] = $this->problem($path . '.' . $key . '.' . $locale, self::CODE_INVALID_ACTION, 'A text must be a string');
                    continue;
                }
                if (!isset($idByLocale[$locale])) {
                    $warnings[] = $this->problem($path . '.' . $key . '.' . $locale, self::CODE_UNKNOWN_LOCALE, sprintf('The locale "%s" is not installed; its text was skipped', $locale));
                    continue;
                }
                $entries[] = ['translation_key' => $key, 'id_languages' => $idByLocale[$locale], 'content' => $content];
            }
        }

        return $entries;
    }

    /**
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param-out list<array{path: string, code: string, message: string}> $errors
     * @return array<string, mixed>|null
     */
    private function objectOrNull(mixed $value, string $path, array &$errors): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = $this->problem($path, self::CODE_INVALID_ACTION, 'This must be an object');

            return null;
        }

        return $this->asAssocArray($value);
    }

    /**
     * @param array<mixed>|null $value
     * @return array<string, mixed>|null
     */
    private function asAssocOrNull(?array $value): ?array
    {
        return $value === null ? null : $this->asAssocArray($value);
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private function problem(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }
}
