<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Action;
use App\Entity\Language;
use App\Repository\LanguageRepository;
use App\Service\Action\ActionTemplateContextBuilder;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use App\Exception\ServiceException;

/**
 * The texts of actions: owner `action` of the text store, one text per key the action's config names
 * (`block_<key>.job_<key>.notification.subject`, ...) and real language (rule 6.2b).
 *
 * The action services write texts only through this class, inside the action's own write (journal kind `action`,
 * cache of the action category). A config holds only keys: a literal text or an index key is refused before
 * ({@see \App\Service\Action\ActionKeyService::assertTextKeys()}).
 */
class AdminActionTranslationService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly TextStore $texts,
        private readonly LanguageRepository $languageRepository,
        private readonly CacheService $cache,
        private readonly ActionTemplateContextBuilder $templateContextBuilder,
        private readonly RevisionRecorder $recorder,
        private readonly ActionRevisionAdapter $actionAdapter,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * The texts of an action follow the stable keys of its blocks, jobs and reminders (contract C17): a text stored
     * under a key the client made up moves to the key based name; when one old key became several (a copied block)
     * the other names get a copy. An old key that the config still refers to (the original of a copied block) keeps
     * its text and every new name gets a copy. A name that holds a text already keeps it.
     *
     * @param array<string, list<string>> $renames old text key => the key based names that took its place
     * @param list<string> $kept the text keys the new config still refers to
     */
    public function followKeys(int $actionId, array $renames, array $kept = []): void
    {
        if ($renames === []) {
            return;
        }

        $stored = $this->texts->all(TextStore::OWNER_ACTION, [$actionId])[$actionId] ?? [];
        foreach ($renames as $oldKey => $newKeys) {
            foreach ($stored[$oldKey] ?? [] as $languageId => $content) {
                foreach (array_values(array_unique($newKeys)) as $newKey) {
                    if (isset($stored[$newKey][$languageId])) {
                        continue;
                    }
                    $this->texts->write(TextStore::OWNER_ACTION, $actionId, $newKey, $languageId, $content);
                    $stored[$newKey][$languageId] = $content;
                }
                if (!in_array($oldKey, $kept, true)) {
                    $this->texts->delete(TextStore::OWNER_ACTION, $actionId, $oldKey, $languageId);
                }
            }
        }
    }

    /**
     * The texts of an action.
     *
     * @param int|null $languageId only this language; null = every language
     *
     * @return list<array{translation_key: string, content: string, language: array{id: int, locale: string, language: string}}>
     * @throws ServiceException 404 the action does not exist
     */
    public function getTranslations(int $actionId, ?int $languageId = null): array
    {
        $action = $this->entityManager->find(Action::class, $actionId);
        if (!$action instanceof Action) {
            throw ServiceException::withText('action_not_found', 'Action not found', Response::HTTP_NOT_FOUND);
        }

        $cacheKey = "action_translations_{$actionId}" . ($languageId ? "_lang_{$languageId}" : '');

        /** @var list<array{translation_key: string, content: string, language: array{id: int, locale: string, language: string}}> */
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->getItem(
                $cacheKey,
                function () use ($actionId, $languageId): array {
                    $languages = $this->languagesById();
                    $rows = [];
                    $byKey = $this->texts->all(TextStore::OWNER_ACTION, [$actionId], $languageId !== null ? [$languageId] : null)[$actionId] ?? [];
                    ksort($byKey);
                    foreach ($byKey as $key => $byLanguage) {
                        ksort($byLanguage);
                        foreach ($byLanguage as $rowLanguageId => $content) {
                            $rows[] = $this->formatTranslation((string) $key, $languages[$rowLanguageId] ?? null, $rowLanguageId, $content);
                        }
                    }

                    return $rows;
                }
            );
    }

    /**
     * Create or update texts of an action, as one version of the action (journal kind `action`).
     *
     * @param array<int, array<string, mixed>> $translations entries `{translation_key, id_languages, content}`
     *
     * @return array{created: list<array<string, mixed>>, updated: list<array<string, mixed>>}
     * @throws ServiceException 400 a deprecated `@` placeholder or an unknown language, 404 the action does not exist
     */
    public function bulkCreateTranslations(int $actionId, array $translations): array
    {
        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $action = $this->entityManager->find(Action::class, $actionId);
            if (!$action instanceof Action || $action->isDeleted()) {
                throw ServiceException::withText('action_not_found', 'Action not found', Response::HTTP_NOT_FOUND);
            }

            // The texts are part of the action: a change of them is a version of the action (kind `action`, C2). Inside
            // the save of the action itself this scope is nested and records nothing of its own.
            $scope = $this->recorder->begin($this->actionAdapter, $actionId);

            $languages = $this->languagesById();
            $stored = $this->texts->all(TextStore::OWNER_ACTION, [$actionId])[$actionId] ?? [];
            $created = [];
            $updated = [];
            foreach ($translations as $translationData) {
                $languageId = $this->asInt($translationData['id_languages'] ?? null);
                $translationKey = $this->asString($translationData['translation_key'] ?? null);
                $content = $this->asString($translationData['content'] ?? null);

                // Reject deprecated `@user`-style placeholders: action template content must use the canonical
                // {{recipient.*}} / {{record.*}} / {{system.*}} scopes rendered by ActionTemplateContextBuilder.
                if ($this->templateContextBuilder->hasLegacyPlaceholders($content)) {
                    throw ServiceException::withText(
                        'deprecated_placeholders',
                        sprintf(
                            'Translation "%s" uses deprecated @-placeholders. Use the {{recipient.*}}, {{record.*}} and {{system.*}} scopes instead.',
                            $translationKey
                        ),
                        Response::HTTP_BAD_REQUEST
                    );
                }
                if (!isset($languages[$languageId])) {
                    throw ServiceException::withText('language_not_found', 'Language not found: ' . $languageId, Response::HTTP_BAD_REQUEST);
                }

                $isNew = !isset($stored[$translationKey][$languageId]);
                $this->texts->write(TextStore::OWNER_ACTION, $actionId, $translationKey, $languageId, $content);
                $stored[$translationKey][$languageId] = $content;
                $formatted = $this->formatTranslation($translationKey, $languages[$languageId], $languageId, $content);
                if ($isNew) {
                    $created[] = $formatted;
                } else {
                    $updated[] = $formatted;
                }
            }

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'texts',
                $actionId,
                (object) [
                    'created_count' => count($created),
                    'updated_count' => count($updated),
                ],
                'Bulk action translations operation for action ID: ' . $actionId
            );

            $this->recorder->finish($scope, new RevisionWrite(transactionId: $transaction->getId()));

            $this->entityManager->commit();
            $this->invalidateTranslationCache();

            return ['created' => $created, 'updated' => $updated];
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e instanceof ServiceException ? $e : ServiceException::withText(
                'failed_bulk_create_translations',
                'Failed to bulk create translations: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous_exception' => $e->getMessage()]
            );
        }
    }

    /**
     * The texts of an action in one language as they would be written by {@see bulkCreateTranslations()}, keyed by
     * text key (an empty text is missing). Used by the Translations screen and the action bundle.
     *
     * @return array<string, array<int, string>> text key => language id => text
     */
    public function textsOf(int $actionId): array
    {
        return $this->texts->all(TextStore::OWNER_ACTION, [$actionId])[$actionId] ?? [];
    }

    /**
     * The text of a key of an action along the translation chain of a language (the language, then the effective
     * default; an empty text counts as missing); the key itself when there is none.
     */
    public function resolveTranslation(int $actionId, string $translationKey, int $languageId): string
    {
        $chain = $this->translationResolver->chain($languageId);

        return $this->texts->resolved(TextStore::OWNER_ACTION, [$actionId], $chain, [$translationKey])[$actionId][$translationKey] ?? $translationKey;
    }

    /**
     * The text of a key of an action in the effective default language; the key itself when there is none.
     */
    public function resolveTranslationForDefaultLanguage(int $actionId, string $translationKey): string
    {
        $chain = [$this->translationResolver->effectiveDefaultLanguageId()];

        return $this->texts->resolved(TextStore::OWNER_ACTION, [$actionId], $chain, [$translationKey])[$actionId][$translationKey] ?? $translationKey;
    }

    /**
     * @return array{translation_key: string, content: string, language: array{id: int, locale: string, language: string}}
     */
    private function formatTranslation(string $key, ?Language $language, int $languageId, string $content): array
    {
        return [
            'translation_key' => $key,
            'content' => $content,
            'language' => [
                'id' => $languageId,
                'locale' => (string) $language?->getLocale(),
                'language' => (string) $language?->getLanguage(),
            ],
        ];
    }

    /** @return array<int, Language> */
    private function languagesById(): array
    {
        $out = [];
        foreach ($this->languageRepository->findLiveLanguages() as $language) {
            if ($language->getId() !== null) {
                $out[$language->getId()] = $language;
            }
        }

        return $out;
    }

    private function invalidateTranslationCache(): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_ACTIONS)
            ->invalidateAllListsInCategory();
    }
}
