<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\CmsApp;
use App\Entity\Page;
use App\Exception\ServiceException;
use App\Repository\CmsAppRepository;
use App\Service\Core\BaseService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The CMS app of a CMS-in-CMS bundle: whether a bundle is one, the contract it must meet (a `cms_app` object and
 * a valid `cms_app_role` on every page), and the app shell an import creates or reuses.
 */
class PageBundleCmsApp extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CmsAppRepository $cmsAppRepository,
        private readonly CmsAppService $cmsAppService,
        private readonly PageBundleRoutePrefix $routePrefix,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * True when this bundle is a CMS-in-CMS template/app export that must carry
     * first-class `cms_app` metadata (no dual-format / legacy silent import).
     *
     * @param array<string, mixed> $bundle
     * @param list<array<string, mixed>> $pages
     */
    public function bundleLooksLikeCmsInCms(array $bundle, array $pages): bool
    {
        foreach (is_array($bundle['tags'] ?? null) ? $bundle['tags'] : [] as $tag) {
            if (is_string($tag) && strtolower($tag) === 'cms-in-cms') {
                return true;
            }
        }

        foreach ($pages as $page) {
            if (array_key_exists('cms_app_role', $page) && $page['cms_app_role'] !== null && $page['cms_app_role'] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Create or reuse a CMS app shell for an import.
     *
     * Keyword prefixes from the examples gallery (`demo_team_members_`) may
     * contain underscores / mixed case that are legal for page keywords but
     * illegal for cms_apps.slug. Sanitise to kebab-case before create.
     * If an empty shell with that slug already exists, reuse it; if it already
     * has pages, fail with a clear conflict so operators can delete the shell
     * (Admin → CMS Apps → Delete shell) or change the keyword prefix.
     *
     * @param array<string, mixed> $cmsAppPayload
     */
    public function resolveCmsAppIdForImport(array $cmsAppPayload, string $keywordPrefix): int
    {
        $bundleSlug = trim($this->asString($cmsAppPayload['slug'] ?? ''));
        $name = trim($this->asString($cmsAppPayload['name'] ?? $bundleSlug));
        $description = isset($cmsAppPayload['description'])
            ? $this->asString($cmsAppPayload['description'])
            : null;

        $rawSlug = $bundleSlug;
        if ($keywordPrefix !== '') {
            $rawSlug = $bundleSlug !== ''
                ? $this->routePrefix->prefixKeyword($keywordPrefix, $bundleSlug)
                : $keywordPrefix;
        }

        $slug = $this->sanitizeCmsAppSlug($rawSlug);
        if ($slug === '') {
            $slug = 'app-' . substr(md5((string) $this->clock->now()->getTimestamp() . (string) hrtime(true)), 0, 8);
        }

        $existing = $this->cmsAppRepository->findOneBySlug($slug);
        if ($existing instanceof CmsApp) {
            $pageCount = (int) $this->entityManager->getRepository(Page::class)->count(['cmsApp' => $existing]);
            if ($pageCount > 0) {
                throw ServiceException::withText(
                    'cms_app_slug_taken',
                    sprintf(
                        'A CMS app with slug "%s" already has %d assigned page(s). '
                        . 'Delete that app shell under Admin → CMS Apps (pages and records are kept), '
                        . 'or change the keyword prefix and import again.',
                        $slug,
                        $pageCount
                    ),
                    Response::HTTP_CONFLICT
                );
            }

            if ($name !== '' && $existing->getName() !== $name) {
                $this->cmsAppService->updateApp((int) $existing->getId(), [
                    'name' => $name,
                    'description' => $description,
                ]);
            }

            return (int) $existing->getId();
        }

        $createdApp = $this->cmsAppService->createApp(
            $name !== '' ? $name : $slug,
            $slug,
            $description !== null && trim($description) !== '' ? $description : null,
        );

        return $this->asInt($createdApp['id'] ?? null);
    }

    /**
     * Normalise an imported CMS app slug to the kebab-case contract.
     */
    private function sanitizeCmsAppSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }

    /**
     * Enforce cms_app name/slug + a valid cms_app_role on every page.
     *
     * @param array<string, mixed> $bundle
     * @param list<array<string, mixed>> $pages
     * @param array<string, mixed>|null $cmsAppPayload
     */
    public function assertCmsInCmsBundleContract(array $bundle, array $pages, ?array $cmsAppPayload): void
    {
        unset($bundle);

        if ($cmsAppPayload === null) {
            throw ServiceException::withText(
                'cms_app_missing',
                'CMS-in-CMS bundles require a top-level "cms_app" object with name and slug. '
                . 'Legacy page-only CMS app bundles are no longer supported.',
                Response::HTTP_BAD_REQUEST
            );
        }

        $name = trim($this->asString($cmsAppPayload['name'] ?? ''));
        $slug = trim($this->asString($cmsAppPayload['slug'] ?? ''));
        if ($name === '' || $slug === '') {
            throw ServiceException::withText(
                'cms_app_name_slug_required',
                'cms_app.name and cms_app.slug are required on CMS-in-CMS bundles.',
                Response::HTTP_BAD_REQUEST
            );
        }

        if ($this->sanitizeCmsAppSlug($slug) === '') {
            throw ServiceException::withText(
                'invalid_cms_app_slug',
                'cms_app.slug must contain at least one letter or number '
                . '(lowercase letters, numbers and hyphens after import normalisation).',
                Response::HTTP_BAD_REQUEST
            );
        }

        if ($pages === []) {
            throw ServiceException::withText(
                'cms_app_pages_missing',
                'CMS-in-CMS bundles must include at least one page with a cms_app_role.',
                Response::HTTP_BAD_REQUEST
            );
        }

        foreach ($pages as $page) {
            $keyword = $this->asString($page['keyword'] ?? '(unknown)');
            if (!array_key_exists('cms_app_role', $page) || $page['cms_app_role'] === null || $page['cms_app_role'] === '') {
                throw ServiceException::withText(
                    'cms_app_role_required',
                    sprintf('Page "%s" is missing required cms_app_role for a CMS-in-CMS bundle.', $keyword),
                    Response::HTTP_BAD_REQUEST
                );
            }
            $role = $this->asString($page['cms_app_role']);
            if (!CmsAppRole::isValid($role)) {
                throw ServiceException::withText(
                    'invalid_cms_app_role',
                    sprintf(
                        'Page "%s" has invalid cms_app_role "%s". Allowed: %s.',
                        $keyword,
                        $role,
                        implode(', ', CmsAppRole::ALL)
                    ),
                    Response::HTTP_BAD_REQUEST
                );
            }
        }
    }
}
