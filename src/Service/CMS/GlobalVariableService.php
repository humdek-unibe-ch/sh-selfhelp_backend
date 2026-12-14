<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Service\Core\LookupService;
use App\Service\Revision\Kind\GlobalValuesRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Core\BaseService;
use App\Service\Sync\ChangeNoticeService;
use App\Service\Text\SystemTextService;
use App\Service\Text\TextStore;
use App\Util\TranslationContentHelper;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The global values (`{{globals.<name>}}`): owner `global` of the text store, owner id 0, one text per variable name
 * and real language. They are live: a change reaches every page at once.
 *
 * This is the one service that reads and writes them: the variable resolvers, the mail templates, the admin routes
 * `GET`/`PUT /admin/texts/global` and the Translations screen go through it. A write clears the page caches (pages
 * interpolate the values) and sends the change notice `global_values` (rule 3.4).
 */
class GlobalVariableService extends BaseService implements ResetInterface
{
    /** The owner id of the global values: they are one set. */
    public const OWNER_ID = 0;

    /** What a variable name may be: it is written as `{{globals.<name>}}`. */
    public const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,99}$/D';

    /** The answer code of a name that is no variable name. */
    public const INVALID_NAME = 'global_name_invalid';

    // Request-scoped memoization. Symfony shared services live for a single HTTP request,
    // so these properties act as a zero-overhead in-request cache. Without them the
    // values were read 200+ times on pages that interpolate many sections, each
    // hitting MySQL round-trip latency. See SectionTreeProcessor::processSectionsRecursively.
    // A long-lived worker (and a test that changes the default language) forgets them
    // through {@see self::reset()}.
    /** @var array<int, array<string, string>> keyed by languageId */
    private array $memoizedGlobalValuesByLanguage = [];

    public function __construct(
        private readonly TextStore $texts,
        private readonly LanguageRepository $languageRepository,
        private readonly CacheService $cache,
        private readonly TranslationResolver $translationResolver,
        private readonly ChangeNoticeService $notices,
        private readonly Connection $connection,
        private readonly RevisionRecorder $recorder,
        private readonly GlobalValuesRevisionAdapter $journalAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * Get global variable VALUES for a specific language
     *
     * One value per variable name: the requested language's value when it is not missing, else the
     * effective default language's value (the translation chain, per variable). A variable that is
     * missing everywhere along the chain is still listed, with its (empty) stored value.
     *
     * @param int $languageId Language ID to get values for
     * @return array<string, string> Array of variable names to their values (e.g., ['my_var' => 'english'])
     */
    public function getGlobalVariableValues(int $languageId): array
    {
        if (array_key_exists($languageId, $this->memoizedGlobalValuesByLanguage)) {
            return $this->memoizedGlobalValuesByLanguage[$languageId];
        }

        // The chain ends in the effective default language, so it is part of the key: a change of
        // the default is a new entry, never a stale one.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = TranslationResolver::chainFor($languageId, $defaultLanguageId);
        $cacheKey = "global_variable_values_{$languageId}_d{$defaultLanguageId}";

        /** @var array<string, string> $values */
        $values = $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->getItem($cacheKey, function () use ($chain): array {
                $values = [];
                foreach ($this->texts->all(TextStore::OWNER_GLOBAL, [self::OWNER_ID], $chain)[self::OWNER_ID] ?? [] as $name => $byLanguage) {
                    // Only the languages of the chain are read: a variable no language of the chain holds is not listed
                    $picked = TranslationResolver::pickAlong($byLanguage, $chain);
                    // Keep the variable listed (empty) when no language of the chain fills it.
                    $values[(string) $name] = $picked ?? '';
                }
                ksort($values);

                return $values;
            });

        return $this->memoizedGlobalValuesByLanguage[$languageId] = $values;
    }

    public function reset(): void
    {
        $this->memoizedGlobalValuesByLanguage = [];
    }

    /**
     * The tokens of every global variable (`globals.<name>` => itself), for the variable pickers.
     *
     * @return array<string, string>
     */
    public function getGlobalVariableNames(): array
    {
        $variables = [];
        foreach ($this->names() as $name) {
            $token = 'globals.' . $name;
            // Token doubles as its own label; map keys dedupe.
            $variables[$token] = $token;
        }

        return $variables;
    }

    /**
     * Every global variable with its text per language, for the admin screen (`GET /admin/texts/global`).
     *
     * @return array{entries: list<array{key: string, texts: list<array{language_id: int, locale: string, content: string, content_hash: string}>}>}
     */
    public function listForAdmin(): array
    {
        $locales = [];
        foreach ($this->languageRepository->findLiveLanguages() as $language) {
            if ($language->getId() !== null) {
                $locales[$language->getId()] = (string) $language->getLocale();
            }
        }

        $stored = $this->texts->all(TextStore::OWNER_GLOBAL, [self::OWNER_ID])[self::OWNER_ID] ?? [];
        ksort($stored);
        $entries = [];
        foreach ($stored as $name => $byLanguage) {
            ksort($byLanguage);
            $texts = [];
            foreach ($byLanguage as $languageId => $content) {
                $texts[] = [
                    'language_id' => $languageId,
                    'locale' => $locales[$languageId] ?? '',
                    'content' => $content,
                    'content_hash' => TranslationUnitRow::hashOf($content),
                ];
            }
            $entries[] = ['key' => (string) $name, 'texts' => $texts];
        }

        return ['entries' => $entries];
    }

    /**
     * Writes global values (`PUT /admin/texts/global`): each entry sets the text of a variable in one language, the
     * default language included; `content: null` deletes that language's text, and a variable without any text is
     * gone. All entries are written in one transaction, then the page caches are cleared and the notice sent. An entry
     * with `seen_hash` is refused with `409 text_changed` when the stored text is no longer the one the person saw
     * (`''`: there was none); then nothing is written (D265).
     *
     * @param list<array<string, mixed>> $entries `{key, language_id, content, seen_hash?}`
     * @throws ServiceException 400 `global_name_invalid`, `language_unknown`; 409 `text_changed`
     */
    public function writeEntries(array $entries): void
    {
        $languageIds = [];
        foreach ($this->languageRepository->findLiveLanguages() as $language) {
            if ($language->getId() !== null) {
                $languageIds[$language->getId()] = true;
            }
        }

        // Everything that can refuse is checked before the first write
        $writes = [];
        foreach ($entries as $entry) {
            $name = $entry['key'] ?? null;
            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw ServiceException::withText(
                    self::INVALID_NAME,
                    'A global value needs a name of letters, digits and underscores.',
                    Response::HTTP_BAD_REQUEST,
                    ['code' => self::INVALID_NAME, 'key' => is_string($name) ? $name : null],
                );
            }
            $languageId = $entry['language_id'] ?? null;
            if (!is_int($languageId) || !isset($languageIds[$languageId])) {
                throw new ServiceException(
                    'language_unknown',
                    Response::HTTP_BAD_REQUEST,
                    ['code' => 'language_unknown', 'language_id' => is_int($languageId) ? $languageId : 0],
                );
            }
            $content = $entry['content'] ?? null;
            $seenHash = $entry['seen_hash'] ?? null;
            $writes[] = [$name, $languageId, is_string($content) ? $content : null, is_string($seenHash) ? $seenHash : null];
        }

        $this->journaled(function () use ($writes): void {
            $seen = [];
            foreach ($writes as [$name, $languageId, , $seenHash]) {
                if ($seenHash !== null) {
                    $seen[] = [$name, $languageId, $seenHash];
                }
            }
            if ($seen !== []) {
                $stored = $this->texts->all(
                    TextStore::OWNER_GLOBAL,
                    [self::OWNER_ID],
                    array_values(array_unique(array_column($seen, 1))),
                    array_values(array_unique(array_column($seen, 0))),
                )[self::OWNER_ID] ?? [];
                SystemTextService::assertUnchanged($stored, $seen);
            }

            foreach ($writes as [$name, $languageId, $content]) {
                $this->writeOne($name, $languageId, $content);
            }
        }, LookupService::DATA_REVISION_SOURCES_ADMIN);
        $this->changed();
    }

    /**
     * The history of the global values (journal kind `global_values`), newest first.
     *
     * @return array<string, mixed>
     */
    public function getHistory(int $page = 1, int $pageSize = 20): array
    {
        return $this->revisionHistory->page(GlobalValuesRevisionAdapter::KIND, GlobalValuesRevisionAdapter::ITEM_ID, $page, $pageSize);
    }

    /**
     * Sets the text of one variable in one language (the Translations screen); null or an empty text removes it.
     * Clears the caches and sends the notice.
     */
    public function writeText(string $name, int $languageId, ?string $content): void
    {
        $this->journaled(fn () => $this->writeOne($name, $languageId, $content), LookupService::DATA_REVISION_SOURCES_TRANSLATION);
        $this->changed();
    }

    /**
     * Runs the writes in one transaction as one revision of the global values (journal kind `global_values`).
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
            $this->recorder->around($this->journalAdapter, GlobalValuesRevisionAdapter::ITEM_ID, new RevisionWrite(source: $source), $writes);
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

    /**
     * The names of every global variable, sorted.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_map('strval', array_keys($this->texts->all(TextStore::OWNER_GLOBAL, [self::OWNER_ID])[self::OWNER_ID] ?? []));
        sort($names);

        return $names;
    }

    private function writeOne(string $name, int $languageId, ?string $content): void
    {
        if ($content === null || TranslationContentHelper::isEffectivelyEmpty($content)) {
            $this->texts->delete(TextStore::OWNER_GLOBAL, self::OWNER_ID, $name, $languageId);

            return;
        }
        $this->texts->write(TextStore::OWNER_GLOBAL, self::OWNER_ID, $name, $languageId, $content);
    }

    /** Every page may interpolate a global value: their caches go, and everybody reads again. */
    private function changed(): void
    {
        $this->reset();
        $this->cache->withCategory(CacheService::CATEGORY_PAGES)->invalidateCategory();
        $this->notices->globalValuesChanged();
    }
}
