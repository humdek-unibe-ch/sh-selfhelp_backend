<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\SystemTextsRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The system texts as the clients and the administrators see them: `publicTexts()` answers `GET /texts/{audience}`
 * (every text of one audience in the request language), `listForAdmin()` and `writeEntries()` the System texts screen
 * (`GET` / `PUT /admin/texts/system`) and the Translations screen (kind `system`). An override is a text of the owner
 * `system` (owner id 0); every write of one is a version of the journal kind `system_texts` (D264), clears the cache
 * category `texts` and sends the `texts` notice.
 */
final class SystemTextService
{
    /** The answer code of a save over a text someone else changed since the screen read it (D265). */
    public const TEXT_CHANGED = 'text_changed';

    /** The English text of {@see self::TEXT_CHANGED}, the same on the System texts and the global values screens. */
    public const TEXT_CHANGED_MESSAGE = 'Someone else changed these texts since you opened them. Reload, then make your change again.';

    public function __construct(
        private readonly SystemTextCatalogue $catalogue,
        private readonly SystemTextResolver $resolver,
        private readonly RequestLanguage $language,
        private readonly TextStore $texts,
        private readonly CacheService $cache,
        private readonly ChangeNoticeService $notices,
        private readonly TransactionService $transactions,
        private readonly LanguageRepository $languages,
        private readonly TranslationResolver $translations,
        private readonly Connection $connection,
        private readonly RevisionRecorder $recorder,
        private readonly SystemTextsRevisionAdapter $journalAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * Throws `409 text_changed` when a stored text differs from the one the person saw (D265). Compared by
     * {@see TranslationUnitRow::hashOf()}: sha256 of the stored text, `''` when there is none (an empty text counts as
     * none, as in the list). Call it inside the revision's lock, so a second save cannot pass it at the same time.
     *
     * @param array<string, array<int, string>> $stored key => language id => stored content
     * @param list<array{0: string, 1: int, 2: string}> $seen key, language id, seen hash
     *
     * @throws ServiceException 409 `text_changed` with `data.entries = [{key, language_id}]`
     */
    public static function assertUnchanged(array $stored, array $seen): void
    {
        $changed = [];
        foreach ($seen as [$key, $languageId, $seenHash]) {
            $content = $stored[$key][$languageId] ?? null;
            if (TranslationUnitRow::hashOf(TextStore::isMissing($content) ? null : $content) !== $seenHash) {
                $changed[] = ['key' => $key, 'language_id' => $languageId];
            }
        }
        if ($changed !== []) {
            throw ServiceException::withText(self::TEXT_CHANGED, self::TEXT_CHANGED_MESSAGE, Response::HTTP_CONFLICT, ['entries' => $changed]);
        }
    }

    /**
     * Every text of one audience (`web` or `mobile`: plugin texts of that audience included) in the request language.
     *
     * @return array{language_id: int, texts: array<string, string>}
     */
    public function publicTexts(string $audience, ?int $languageId): array
    {
        $id = $this->language->languageId($languageId);
        if ($this->languages->find($id) === null) {
            $id = $this->translations->effectiveDefaultLanguageId();
        }
        $default = $this->translations->effectiveDefaultLanguageId();

        return $this->cache
            ->withCategory(CacheService::CATEGORY_TEXTS)
            ->getItem(sprintf('public_texts_%s_%d_d%d', $audience, $id, $default), function () use ($audience, $id): array {
                $keys = array_keys($this->catalogue->forAudience($audience));
                sort($keys);

                return ['language_id' => $id, 'texts' => $this->resolver->resolveMany($keys, $id)];
            });
    }

    /**
     * Every system text with its value in every real language and where the value comes from.
     *
     * @return array{entries: list<array{key: string, group: string, plugin_id: string|null, format: string, placeholders: list<string>, required_placeholders: list<string>, values: list<array{language_id: int, locale: string, value: string, source: string, override: string|null, override_hash: string}>}>}
     */
    public function listForAdmin(): array
    {
        $entries = $this->catalogue->entries();
        ksort($entries);
        $keys = array_keys($entries);

        $byLanguage = [];
        foreach ($this->realLanguages() as $languageId => $locale) {
            $byLanguage[$languageId] = [$locale, $this->resolver->explainMany($keys, $languageId)];
        }

        $list = [];
        foreach ($entries as $key => $entry) {
            $values = [];
            foreach ($byLanguage as $languageId => [$locale, $explained]) {
                $values[] = [
                    'language_id' => $languageId,
                    'locale' => $locale,
                    'value' => $explained[$key]['value'],
                    'source' => $explained[$key]['source'],
                    'override' => $explained[$key]['override'],
                    'override_hash' => TranslationUnitRow::hashOf($explained[$key]['override']),
                ];
            }
            $list[] = [
                'key' => $key,
                'group' => $entry->group,
                'plugin_id' => $entry->pluginId,
                'format' => $entry->format,
                'placeholders' => $entry->placeholders,
                'required_placeholders' => $entry->requiredPlaceholders,
                'values' => $values,
            ];
        }

        return ['entries' => $list];
    }

    /**
     * Writes overrides: each entry sets the text of one key in one language (the default language included);
     * `content: null` removes the override, so the shipped text shows again. Everything that can refuse is checked
     * before the first write; all entries are written in one transaction, as one version of the journal kind
     * `system_texts`. An entry with `seen_hash` (the System texts screen) is refused with `409 text_changed` when the
     * stored override is no longer the one the person saw; then nothing is written (D265).
     *
     * @param list<array<string, mixed>> $entries `{key, language_id, content, seen_hash?}`
     * @param string $source the door of the version (`dataRevisionSources`): `admin` for the screen, `translation` for the Translations screen
     *
     * @throws ServiceException 400 `system_text_unknown`, `language_unknown`, `placeholder_missing`; 409 `text_changed`
     */
    public function writeEntries(array $entries, string $source = LookupService::DATA_REVISION_SOURCES_ADMIN): void
    {
        $catalogue = $this->catalogue->entries();
        $languages = $this->realLanguages();

        $writes = [];
        foreach ($entries as $entry) {
            $key = $entry['key'] ?? null;
            if (!is_string($key) || !isset($catalogue[$key])) {
                throw ServiceException::withText('system_text_unknown', 'There is no system text with this key.', Response::HTTP_BAD_REQUEST, ['key' => is_string($key) ? $key : null]);
            }
            $languageId = $entry['language_id'] ?? null;
            if (!is_int($languageId) || !isset($languages[$languageId])) {
                throw ServiceException::withText('language_unknown', 'There is no language with this id.', Response::HTTP_BAD_REQUEST, ['language_id' => is_int($languageId) ? $languageId : 0]);
            }
            $content = $entry['content'] ?? null;
            $content = is_string($content) ? $content : null;
            if ($content !== null) {
                foreach ($catalogue[$key]->requiredPlaceholders as $placeholder) {
                    if (!str_contains($content, '{{' . $placeholder . '}}')) {
                        throw ServiceException::withText(
                            'placeholder_missing',
                            sprintf('The text must keep the placeholder {{%s}}.', $placeholder),
                            Response::HTTP_BAD_REQUEST,
                            ['key' => $key, 'language_id' => $languageId, 'placeholder' => $placeholder],
                        );
                    }
                }
            }
            $seenHash = $entry['seen_hash'] ?? null;
            $writes[] = [$key, $languageId, $content, is_string($seenHash) ? $seenHash : null];
        }

        $this->journaled(function () use ($writes): void {
            $seen = [];
            foreach ($writes as [$key, $languageId, , $seenHash]) {
                if ($seenHash !== null) {
                    $seen[] = [$key, $languageId, $seenHash];
                }
            }
            if ($seen !== []) {
                $stored = $this->texts->all(
                    TextStore::OWNER_SYSTEM,
                    [SystemTextResolver::OWNER_ID],
                    array_values(array_unique(array_column($seen, 1))),
                    array_values(array_unique(array_column($seen, 0))),
                )[SystemTextResolver::OWNER_ID] ?? [];
                self::assertUnchanged($stored, $seen);
            }

            foreach ($writes as [$key, $languageId, $content]) {
                if ($content === null || TextStore::isMissing($content)) {
                    $this->texts->delete(TextStore::OWNER_SYSTEM, SystemTextResolver::OWNER_ID, $key, $languageId);
                } else {
                    $this->texts->write(TextStore::OWNER_SYSTEM, SystemTextResolver::OWNER_ID, $key, $languageId, $content);
                }
            }
            $this->transactions->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'texts',
                null,
                false,
                sprintf('System texts: %d override(s) written or reset (%s).', count($writes), implode(', ', array_unique(array_column($writes, 0)))),
            );
        }, $source);

        $this->changed();
    }

    /**
     * The history of the overrides (journal kind `system_texts`), newest first.
     *
     * @return array<string, mixed>
     */
    public function getHistory(int $page = 1, int $pageSize = 20): array
    {
        return $this->revisionHistory->page(SystemTextsRevisionAdapter::KIND, SystemTextsRevisionAdapter::ITEM_ID, $page, $pageSize);
    }

    /**
     * Removes the overrides of a plugin's system texts (keys `<plugin id>.*`) as one version of the journal kind
     * `system_texts` with the door `system` (a plugin purge, D264). Opens its own transaction when none is active.
     *
     * @return int the number of override rows removed
     */
    public function removePluginOverrides(string $pluginId): int
    {
        $removed = 0;
        $this->journaled(function () use ($pluginId, &$removed): void {
            $removed = $this->texts->pruneKeys(TextStore::OWNER_SYSTEM, SystemTextResolver::OWNER_ID, $pluginId . '.', []);
        }, LookupService::DATA_REVISION_SOURCES_SYSTEM);

        $this->changed();

        return $removed;
    }

    /**
     * Runs the writes in one transaction as one version of the overrides (journal kind `system_texts`). The recorder
     * locks the set before the writes run, so a check inside them sees what no other writer can change meanwhile.
     *
     * @param callable(): void $writes
     */
    private function journaled(callable $writes, string $source): void
    {
        $ownTransaction = !$this->connection->isTransactionActive();
        if ($ownTransaction) {
            $this->connection->beginTransaction();
        }
        try {
            $this->recorder->around($this->journalAdapter, SystemTextsRevisionAdapter::ITEM_ID, new RevisionWrite(source: $source), $writes);
            if ($ownTransaction) {
                $this->connection->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e;
        }
    }

    /** Clients read the system texts again: the cache category `texts` goes and the `texts` notice is sent. */
    private function changed(): void
    {
        $this->cache->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
        $this->notices->systemTextsChanged();
    }

    /** @return array<int, string> language id => locale, every real language */
    private function realLanguages(): array
    {
        $languages = [];
        foreach ($this->languages->findLiveLanguages() as $language) {
            if ($language->getId() !== null) {
                $languages[$language->getId()] = (string) $language->getLocale();
            }
        }
        ksort($languages);

        return $languages;
    }
}
