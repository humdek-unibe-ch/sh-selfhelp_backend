<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Controller\Api\V1\Admin;

use App\Service\CMS\Admin\PromptTemplateService;
use App\Service\CMS\Admin\StyleCatalogService;
use App\Service\CMS\Admin\StyleSchemaService;
use App\Service\Core\ApiResponseFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for managing styles in the admin API
 */
class AdminStyleController extends AbstractController
{
    public function __construct(
        private readonly StyleCatalogService $styleCatalogService,
        private readonly StyleSchemaService $styleSchemaService,
        private readonly PromptTemplateService $promptTemplateService,
        private readonly ApiResponseFormatter $apiResponseFormatter,
    ) {
    }

    /**
     * Get all styles grouped by style group with relationship information
     *
     * Returns styles with:
     * - Basic style information (id, name, description, type)
     * - canHaveChildren flag
     * - Relationship constraints (allowedChildren, allowedParents)
     */
    public function getStyles(): JsonResponse
    {
        return $this->apiResponseFormatter->formatSuccess(
            $this->styleCatalogService->getGroupedStyles(),
            'responses/style/styleGroups'
        );
    }

    /**
     * Return the full style/field schema used by import validation and the
     * frontend codegen script.
     *
     * GET /cms-api/v1/admin/styles/schema
     */
    public function getStylesSchema(): JsonResponse
    {
        return $this->apiResponseFormatter->formatSuccess(
            $this->styleSchemaService->getSchema(),
            'responses/style/stylesSchema'
        );
    }

    /**
     * Render the AI section-generation prompt template markdown on demand.
     *
     * The base markdown lives in this repo (`docs/ai/prompt_template_base.md`)
     * and is combined with the live style/field catalog from
     * {@see StyleSchemaService}. No disk artefact / build step is required —
     * the prompt is always in sync with the database.
     *
     * GET /cms-api/v1/admin/ai/section-prompt-template
     *
     * Additive, back-compatible query parameters (no params = legacy behaviour:
     * the full prompt as `text/markdown`):
     * - `format=json` returns the structured style catalog (the same shape as
     *   `/admin/styles/schema`) in the standard JSON envelope, for machine
     *   callers that build their own prompt. `format=markdown` (default) returns
     *   the rendered prompt markdown.
     * - `styles=a,b,c` restricts the catalog to those style names (compact /
     *   task-filtered prompt). Always request a style's required slot children
     *   too. Unknown names are ignored; an empty/absent value = the full catalog.
     *
     * Permission: admin.page.export (same as export/import). Locked down via rel_api_routes_permissions.
     */
    public function getSectionPromptTemplate(Request $request): Response
    {
        $only = $this->parseStyleFilter($request->query->get('styles'));
        $format = strtolower((string) $request->query->get('format', 'markdown'));

        if ($format === 'json') {
            $schema = $this->promptTemplateService->filterSchema(
                $this->styleSchemaService->getSchema(),
                $only
            );
            return $this->apiResponseFormatter->formatSuccess(
                $schema,
                'responses/style/stylesSchema'
            );
        }

        try {
            $markdown = $this->promptTemplateService->render($only);
        } catch (\RuntimeException $e) {
            return $this->apiResponseFormatter->formatError(
                $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        $response = new Response($markdown);
        $response->headers->set('Content-Type', 'text/markdown; charset=utf-8');
        $response->headers->set('Cache-Control', 'private, max-age=60');
        return $response;
    }

    /**
     * Parse the additive `?styles=a,b,c` filter into a clean allow-list.
     *
     * @return list<string>|null Null when no usable filter was supplied (full catalog).
     */
    private function parseStyleFilter(mixed $raw): ?array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $names = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $name): bool => $name !== ''
        )));
        return $names === [] ? null : $names;
    }
}
