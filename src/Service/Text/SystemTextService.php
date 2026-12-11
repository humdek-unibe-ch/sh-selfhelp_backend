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
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The system texts as the clients and the administrators see them: `publicTexts()` answers `GET /texts/{audience}`
 * (every text of one audience in the request language), `listForAdmin()` and `writeEntries()` the System texts screen
 * (`GET` / `PUT /admin/texts/system`) and the Translations screen (kind `system`). An override is a text of the owner
 * `system` (owner id 0); writing one clears the cache category `texts` and sends the `texts` notice.
 */
final class SystemTextService
{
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
    ) {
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
     * @return array{entries: list<array{key: string, group: string, plugin_id: string|null, format: string, placeholders: list<string>, required_placeholders: list<string>, values: list<array{language_id: int, locale: string, value: string, source: string, override: string|null}>}>}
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
     * before the first write; all entries are written in one transaction.
     *
     * @param list<array<string, mixed>> $entries `{key, language_id, content}`
     *
     * @throws ServiceException 400 `system_text_unknown`, `language_unknown`, `placeholder_missing`
     */
    public function writeEntries(array $entries): void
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
            $writes[] = [$key, $languageId, $content];
        }

        $ownTransaction = !$this->connection->isTransactionActive();
        if ($ownTransaction) {
            $this->connection->beginTransaction();
        }
        try {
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
            if ($ownTransaction) {
                $this->connection->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e;
        }

        $this->cache->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
        $this->notices->systemTextsChanged();
    }

    /** @return array<int, string> language id => locale, every real language */
    private function realLanguages(): array
    {
        $languages = [];
        foreach ($this->languages->findAllLanguages() as $language) {
            if ($language->getId() !== null) {
                $languages[$language->getId()] = (string) $language->getLocale();
            }
        }
        ksort($languages);

        return $languages;
    }
}
