<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\CMS\Admin\NavigationExportImportService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminNavigationController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminNavigationService $adminNavigationService,
        private readonly NavigationExportImportService $navigationExportImportService,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    /**
     * GET /cms-api/v1/admin/navigation
     */
    public function getOverview(): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->adminNavigationService->getAdminOverview(),
                null,
                Response::HTTP_OK
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * GET /cms-api/v1/admin/navigation/menus/{menu_key}/preview
     */
    public function previewMenu(string $menu_key, Request $request): JsonResponse
    {
        try {
            $languageId = $request->query->getInt('language_id') ?: null;

            return $this->responseFormatter->formatSuccess(
                $this->adminNavigationService->getMenuPreview($menu_key, $languageId),
                null,
                Response::HTTP_OK
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * PUT /cms-api/v1/admin/navigation/menus/{menu_key}
     */
    public function updateMenu(string $menu_key, Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/update_navigation_menu', $this->jsonSchemaValidationService);
            /** @var array<string, mixed> $data */

            return $this->responseFormatter->formatSuccess(
                $this->adminNavigationService->updateMenuDefinition($menu_key, $data),
                null,
                Response::HTTP_OK
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * POST /cms-api/v1/admin/navigation/menus/{menu_key}/items
     */
    public function createMenuItem(string $menu_key, Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/create_navigation_menu_item', $this->jsonSchemaValidationService);
            /** @var array<string, mixed> $data */

            return $this->responseFormatter->formatSuccess(
                $this->adminNavigationService->createMenuItem($menu_key, $data),
                null,
                Response::HTTP_CREATED
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * PUT /cms-api/v1/admin/navigation/items/{item_id}
     */
    public function updateMenuItem(int $item_id, Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/update_navigation_menu_item', $this->jsonSchemaValidationService);
            /** @var array<string, mixed> $data */

            return $this->responseFormatter->formatSuccess(
                $this->adminNavigationService->updateMenuItem($item_id, $data),
                null,
                Response::HTTP_OK
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * DELETE /cms-api/v1/admin/navigation/items/{item_id}
     */
    public function deleteMenuItem(int $item_id): JsonResponse
    {
        try {
            $this->adminNavigationService->deleteMenuItem($item_id);

            return $this->responseFormatter->formatSuccess(['deleted' => true], null, Response::HTTP_OK);
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * GET /cms-api/v1/admin/navigation/items/{item_id}/history
     *
     * The history of a menu item (journal kind `navigation_item`), newest first: one revision per change of its place,
     * its target, its settings and its texts in any language. The same shape as `GET /admin/groups/{groupId}/history`.
     * There is no restore route: the journal is the trace.
     */
    public function getMenuItemHistory(int $item_id, Request $request): JsonResponse
    {
        return $this->history(fn (int $page, int $pageSize): array => $this->adminNavigationService->getMenuItemHistory($item_id, $page, $pageSize), $request);
    }

    /**
     * GET /cms-api/v1/admin/navigation/menus/{menu_key}/history
     *
     * The history of a menu's settings (journal kind `navigation_menu`): preset, depth, item limit, children navigation,
     * breadcrumbs and pager; newest first, in the shape of the other history routes.
     */
    public function getMenuHistory(string $menu_key, Request $request): JsonResponse
    {
        return $this->history(fn (int $page, int $pageSize): array => $this->adminNavigationService->getMenuHistory($menu_key, $page, $pageSize), $request);
    }

    /**
     * GET /cms-api/v1/admin/navigation/settings/history
     *
     * The history of the navigation settings and the logo alt per language (journal kind `navigation_settings`),
     * newest first, in the shape of the other history routes.
     */
    public function getSettingsHistory(Request $request): JsonResponse
    {
        return $this->history(fn (int $page, int $pageSize): array => $this->adminNavigationService->getSettingsHistory($page, $pageSize), $request);
    }

    /**
     * One page of a history, with the `page` and `page_size` query values.
     *
     * @param callable(int, int): array<string, mixed> $read
     */
    private function history(callable $read, Request $request): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $read(
                    max(1, (int) $request->query->get('page', 1)),
                    max(1, (int) $request->query->get('page_size', 20)),
                ),
                null,
                Response::HTTP_OK
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * PUT /cms-api/v1/admin/navigation/menus/{menu_key}/reorder
     */
    public function reorderMenuItems(string $menu_key, Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/reorder_navigation_menu_items', $this->jsonSchemaValidationService);
            $order = $data['items'] ?? [];
            if (!is_array($order)) {
                $order = [];
            }
            /** @var list<array{item_id: int, position: int, parent_item_id?: int|null}> $typedOrder */
            $typedOrder = array_values(array_filter($order, 'is_array'));
            $this->adminNavigationService->reorderMenuItems($menu_key, $typedOrder);

            return $this->responseFormatter->formatSuccess(['reordered' => true], null, Response::HTTP_OK);
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * PUT /cms-api/v1/admin/navigation/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/update_navigation_settings', $this->jsonSchemaValidationService);
            /** @var array<string, mixed> $data */

            return $this->responseFormatter->formatSuccess(
                $this->adminNavigationService->updateSettings($data),
                null,
                Response::HTTP_OK
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * POST /cms-api/v1/admin/navigation/export
     */
    public function exportNavigation(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/export_navigation', $this->jsonSchemaValidationService);
            $options = is_array($data['options'] ?? null) ? $this->toAssocArray($data['options']) : [];

            return $this->responseFormatter->formatSuccess(
                $this->navigationExportImportService->exportBundle($options),
                null,
                Response::HTTP_OK,
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * POST /cms-api/v1/admin/navigation/import/validate
     */
    public function validateImportNavigation(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/import_navigation', $this->jsonSchemaValidationService);
            $bundle = $this->toAssocArray($data['bundle'] ?? []);
            $options = is_array($data['options'] ?? null) ? $this->toAssocArray($data['options']) : [];

            return $this->responseFormatter->formatSuccess(
                $this->navigationExportImportService->validateImport($bundle, $options),
                null,
                Response::HTTP_OK,
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * POST /cms-api/v1/admin/navigation/import
     */
    public function importNavigation(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/import_navigation', $this->jsonSchemaValidationService);
            $bundle = $this->toAssocArray($data['bundle'] ?? []);
            $options = is_array($data['options'] ?? null) ? $this->toAssocArray($data['options']) : [];
            $dryRun = $request->query->getBoolean('dry_run');
            if ($dryRun) {
                return $this->responseFormatter->formatSuccess(
                    $this->navigationExportImportService->validateImport($bundle, $options),
                    null,
                    Response::HTTP_OK,
                );
            }

            return $this->responseFormatter->formatSuccess(
                $this->navigationExportImportService->importBundle($bundle, $options),
                null,
                Response::HTTP_OK,
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener format the 400 with field errors.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }
}
