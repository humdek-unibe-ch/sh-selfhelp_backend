<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Entity\Language;
use App\Exception\ServiceException;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\Core\BaseService;
use App\Service\Core\ConditionService;
use App\Service\Core\InterpolationService;
use App\Service\Sync\ClockBoundaries;

/**
 * Walks a section tree and prepares each section for the caller: its data (data_config, the rows of a repeater),
 * the interpolation of its texts, its visibility condition, and the clones a repeater makes for its rows. It
 * also renders the layout of one record of a data view.
 *
 * The order of the steps in {@see processSectionsRecursively()} is part of the contract (data flows from parent
 * to child, a condition sees the interpolated values) and must not change. The data_config work is
 * {@see SectionDataConfigLoader}, the rows of a repeater are {@see EntryRowResolver}.
 */
class SectionTreeProcessor extends BaseService
{
    /**
     * The scope names of the context of a section that a record or a data view's data_config can never
     * take over: the visitor and the site, the route and the position of the record in the page.
     */
    private const ROW_TEMPLATE_RESERVED_SCOPES = ['system', 'globals', 'route', 'route_requirements', '_index'];

    public function __construct(
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly DataService $dataService,
        private readonly FormRecordReader $formRecords,
        private readonly InterpolationService $interpolationService,
        private readonly ConditionService $conditionService,
        private readonly OptionLabelHydrator $optionLabelHydrator,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly SectionDataConfigLoader $dataConfigLoader,
        private readonly EntryRowResolver $entryRows,
    ) {
    }

    /**
     * Process sections recursively with proper data inheritance and sequential operations
     *
     * CRITICAL ORDER: This order must be maintained for correct functionality
     * 1. Interpolate data_config fields using parent data (for filters that reference parent data)
     * 2. Retrieve data from data_config (using interpolated filters)
     * 3. Interpolate ALL content fields using combined parent + own data
     * 4. Evaluate condition to determine if section should be included
     * 5. Process children recursively with inherited data
     *
     * @param array<int, array<string, mixed>> $sections The sections to process
     * @param array<array-key, mixed> $parentData Parent data to inherit (default empty array)
     * @param int|null $userId User ID for condition evaluation
     * @param int $languageId Language ID for data retrieval
     * @return list<array<string, mixed>> Processed sections that pass conditions
     */
    public function processSectionsRecursively(array $sections, array $parentData = [], ?int $userId = null, int $languageId = Language::INDEPENDENT_ID, bool $rowTemplate = false, int $pageId = 0): array
    {
        $processedSections = [];

        foreach ($sections as $section) {
            // Step 1: CRITICAL - Interpolate data_config fields using parent data
            // This allows filters like "record_id = {{parent.record_id}}" to work
            $this->dataConfigLoader->interpolateDataConfigInSection($section, $parentData, $rowTemplate);

            // Step 2: Apply section data (for form-record sections). Route
            // params flow in so the form-record edit mode (`load_record_from`)
            // can prefill the URL-addressed record.
            $routeParams = [];
            if (is_array($parentData['route'] ?? null)) {
                foreach ($parentData['route'] as $routeKey => $routeValue) {
                    $routeParams[(string) $routeKey] = $routeValue;
                }
            }
            $this->sectionUtilityService->applySectionData($section, $languageId, $routeParams);

            // Step 3: Retrieve data from data_config (now with properly interpolated filters)
            $this->dataConfigLoader->retrieveSectionData($section, $parentData, $languageId, $rowTemplate);

            // Step 4: Merge parent data with newly retrieved data efficiently
            $sectionData = $this->mergeDataEfficiently($parentData, $this->asArray($section['retrieved_data'] ?? []));

            // Step 4b: Guarantee the public route scope ({{route.*}}) survives
            // data binding (issue #30). `loop` may still bind rows through
            // `data_config`, but entry-list / entry-record load rows from style
            // property fields. A retrieved scope accidentally named `route` must
            // never shadow the URL-derived route params that descendant sections
            // (e.g. entry-list filters with `{{route.*}}`, or entry-record
            // `load_record_from`) depend on.
            if (isset($parentData['route'])) {
                $sectionData['route'] = $parentData['route'];
            }

            // Step 4c: Entry row hydration (issue #30). entry-list / entry-record
            // load their rows ONLY from style property fields (`data_table`,
            // `own_entries_only`, `filter` on lists, `load_record_from` on
            // entry-record, …) — never from `data_config.table`.
            // `data_config` on the same section may still run above (Step 3) to
            // populate helper scopes in `$sectionData` (e.g. `filters`) that an
            // entry-list author `filter` may reference via `{{filters.*}}`.
            $styleName = isset($section['style_name']) ? $this->asString($section['style_name']) : '';
            $isRepeater = $styleName === StyleNames::STYLE_ENTRY_LIST || $styleName === StyleNames::STYLE_LOOP;
            $entryRows = [];
            if ($isRepeater || $styleName === StyleNames::STYLE_ENTRY_RECORD) {
                $entryRows = $this->entryRows->resolveEntryRows($section, $sectionData, $languageId, $pageId);
                if ($entryRows === [] && $styleName === StyleNames::STYLE_LOOP) {
                    $entryRows = $this->entryRows->resolveLoopFieldRows($section, $sectionData);
                }
                if (!$isRepeater && isset($entryRows[0])) {
                    $sectionData = array_merge($sectionData, $entryRows[0]);
                    if (isset($parentData['route'])) {
                        $sectionData['route'] = $parentData['route'];
                    }
                }
            }

            // entry-record-delete needs the bound row's record id as a real
            // FIELD (both renderers read `record_id` off the section to call
            // the delete API), not just as an interpolation token.
            if ($styleName === StyleNames::STYLE_ENTRY_RECORD_DELETE && !isset($section['record_id'])) {
                $recordId = $sectionData['record_id'] ?? null;
                if (is_int($recordId) || is_float($recordId) || (is_string($recordId) && $recordId !== '')) {
                    $section['record_id'] = ['content' => (string) $recordId];
                }
            }
            // A delete is refused without the version of the record it is based on (409 when it is old),
            // so the page also offers the version the bound record has right now, read live next to its
            // id. A record that no longer exists offers none and the renderers keep the button off.
            if ($styleName === StyleNames::STYLE_ENTRY_RECORD_DELETE) {
                $boundId = is_array($section['record_id'] ?? null) ? ($section['record_id']['content'] ?? null) : null;
                if (is_string($boundId) && ctype_digit($boundId) && (int) $boundId > 0) {
                    try {
                        $section['record_version'] = ['content' => (string) $this->dataService->getRecordVersion((int) $boundId)];
                    } catch (ServiceException) {
                        unset($section['record_version']);
                    }
                }
            }

            // Step 5: CRITICAL - Interpolate ALL content fields using combined data
            // Now we have both parent data and newly retrieved data available
            // (The condition of a section in a row template is not interpolated as text, not even in debug mode:
            // its tokens are resolved in the decoded condition at Step 6.)
            $this->applyOptimizedInterpolationPass($section, $sectionData, !$rowTemplate);

            // Step 6: Evaluate condition using fully interpolated data.
            // $languageId is propagated so conditions that reference the `language`
            // system variable match the current render language instead of a
            // hard-coded default of 1 (seen as "English never unlocks for de_CH").
            // Inside the layout of one record of a data view the condition may also read the record and the
            // route: its `{{tokens}}` are resolved from the data of the section (see evaluateSectionCondition).
            $conditionResult = $this->evaluateSectionCondition($section, $userId, $languageId, $rowTemplate ? $sectionData : null);

            // Step 7: Handle condition results with debug support
            if ($conditionResult['passes']) {
                // Condition passes: include section with children
                // Add condition debug info if available
                if (isset($conditionResult['debug'])) {
                    $section['condition_debug'] = $conditionResult['debug'];
                }

                // Step 8: Process children recursively with inherited data.
                // entry-list / loop are data-bound repeaters: their children
                // are a TEMPLATE cloned once per bound row (the web/mobile
                // renderers just render the already-cloned children). No rows
                // -> no children.
                // A data view is a list whose records are served page by page
                // by its own endpoint: its children are the TEMPLATE of one
                // record and stay as stored here; they are rendered once per
                // record of the list state (renderRowTemplate) and never ship
                // with the page itself.
                if (isset($section['children']) && is_array($section['children'])) {
                    /** @var array<int, array<string, mixed>> $children */
                    $children = $section['children'];
                    if ($styleName === StyleNames::STYLE_DATA_VIEW) {
                        $section['children'] = $children;
                    } elseif ($isRepeater) {
                        $section['children'] = $this->hydrateEntryListChildren($children, $entryRows, $sectionData, $userId, $languageId, $rowTemplate, $pageId);
                    } else {
                        $section['children'] = $this->processSectionsRecursively($children, $sectionData, $userId, $languageId, $rowTemplate, $pageId);
                    }
                }

                // Step 9: `retrieved_data` is internal scaffolding for the
                // interpolation pass that just ran on this section. Once we're
                // here every `{{var}}` in `content`/`css`/etc has been
                // substituted, so the field has no FE consumer (verified by
                // ripgrep against `sh-selfhelp_frontend/src` — zero hits) and
                // payload bloat is real for list widgets that load hundreds of
                // rows. Keep it only for sections that explicitly opt into
                // debug mode so the admin inspector can still show the data
                // that drove the render.
                $this->cleanupInternalSectionScaffolding($section);

                $processedSections[] = $section;
            } elseif (isset($section['debug']) && $section['debug']) {
                // Condition failed but debug is enabled: include section without children
                // Add condition debug info for debugging purposes
                if (isset($conditionResult['debug'])) {
                    $section['condition_debug'] = $conditionResult['debug'];
                }

                // Remove children for failed conditions with debug enabled
                $section['children'] = [];

                // No cleanup here: this branch only fires when `debug=true`,
                // so we keep `retrieved_data` for the admin inspector.
                $processedSections[] = $section;
            }
            // Condition failed and debug not enabled: skip section entirely (do nothing)
        }

        return $processedSections;
    }

    /**
     * Render the row template of a data view once per record of a list page.
     *
     * The sections placed inside a data view are the layout of ONE record. Like
     * the children of an `entry-list`, they are processed once per row with the
     * row's values as interpolation data, so `{{title}}`, `{{record_id}}` and
     * `{{_<field>_label}}` resolve per record and every normal section feature
     * (translations, conditions, classes) keeps working. The values arrive
     * already limited to what the list shows, keyed by the stored field key; they
     * are mapped to the input names of a form-owned table and get the translated
     * option labels exactly as the rows of an `entry-list` do.
     *
     * The context of every section is built in one order, and what comes first cannot be changed by what
     * comes later:
     *
     * 1. the identity of the visitor and the site (`{{system.*}}`, `{{globals.*}}`), set fresh for every section;
     * 2. the declared context of the page: the route (`{{route.*}}`, validated by the page's routes) and the
     *    values the author gave the data view itself (its `data_config`, read once for the whole list), each
     *    under the scope name the author chose;
     * 3. the record: its projected columns, `record_id`, `entry_date` and `_index`, at the top level.
     *
     * A column whose name is also a scope name (a form input called `route` or `system`) is therefore not
     * available as a bare `{{token}}` in the layout; it never replaces a scope. A condition of a section of
     * the layout reads the same context (see {@see self::evaluateSectionCondition()}); a section's own
     * `data_config` filters may name the record (`{{record_id}}`) and the route (`{{route.id}}`).
     *
     * @param list<array<string, mixed>> $template the sections inside the data view, as the page tree holds them
     * @param list<array<string, mixed>> $rows one token map per record
     * @param array<string, string> $routeParams the route parameters of the page ({{route.*}}), already validated
     * @param array<string, string> $routeRequirements the requirements of the route that matched
     * @param mixed $supportingConfig the stored `data_config` of the data view itself (JSON text, array or null)
     * @return list<list<array<string, mixed>>> the processed sections of each record, in the order of $rows
     */
    public function renderRowTemplate(
        array $template,
        array $rows,
        int $dataTableId,
        ?int $userId,
        int $languageId,
        array $routeParams = [],
        array $routeRequirements = [],
        mixed $supportingConfig = null,
    ): array {
        if ($rows === []) {
            return [];
        }
        if ($template === []) {
            return array_fill(0, count($rows), []);
        }

        $keyed = [];
        foreach ($this->formRecords->remapEntriesToInputNames($dataTableId, $rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowArray = [];
            foreach ($row as $key => $value) {
                $rowArray[(string) $key] = $value;
            }
            $keyed[] = $rowArray;
        }

        $dataTable = $this->dataService->getDataTableById($dataTableId);
        $tableName = $dataTable !== null ? (string) $dataTable->getName() : '';
        if ($tableName !== '' && $keyed !== []) {
            $keyed = $this->optionLabelHydrator->hydrate($keyed, $tableName, $languageId);
        }

        $declared = PageRouteScope::build($routeParams, $routeRequirements);
        $declared = array_merge($this->supportingScopes($supportingConfig, $declared, $languageId), $declared);
        $reserved = array_fill_keys(array_merge(array_keys($declared), self::ROW_TEMPLATE_RESERVED_SCOPES), true);

        $rendered = [];
        foreach ($keyed as $index => $rowArray) {
            $context = array_merge(array_diff_key($rowArray, $reserved), $declared);
            $context['_index'] = $index;
            $rendered[] = $this->processSectionsRecursively($template, $context, $userId, $languageId, true);
        }

        return $rendered;
    }

    /**
     * The supporting values the author gave a data view itself: its `data_config`, read once for the whole
     * list with the route as the only context (the same way any section reads its data_config), one scope
     * per entry. A scope can never be called like the identity scopes or the route.
     *
     * @param array<array-key, mixed> $declared the route scope
     * @return array<string, mixed> scope name => values
     */
    private function supportingScopes(mixed $config, array $declared, int $languageId): array
    {
        if ($config === null || $config === '' || $config === []) {
            return [];
        }

        $holder = ['data_config' => $config];
        $this->dataConfigLoader->interpolateDataConfigInSection($holder, $declared, true);
        $this->dataConfigLoader->retrieveSectionData($holder, $declared, $languageId, true);

        $scopes = [];
        foreach ($this->asArray($holder['retrieved_data'] ?? []) as $name => $values) {
            if (is_string($name) && !in_array($name, self::ROW_TEMPLATE_RESERVED_SCOPES, true)) {
                $scopes[$name] = $values;
            }
        }

        return $scopes;
    }

    /**
     * Clone the entry-list / loop child template once per bound row and
     * process each clone with the row's columns flattened into the
     * interpolation data (so `{{name}}` / `{{record_id}}` resolve per row).
     * The inherited `route` scope is re-pinned after the flatten (same rule
     * as Step 4b).
     *
     * @param array<int, array<string, mixed>> $templateChildren
     * @param list<array<string, mixed>> $rows
     * @param array<array-key, mixed> $sectionData
     * @return list<array<string, mixed>>
     */
    private function hydrateEntryListChildren(array $templateChildren, array $rows, array $sectionData, ?int $userId, int $languageId, bool $rowTemplate = false, int $pageId = 0): array
    {
        $hydrated = [];
        foreach ($rows as $row) {
            $rowData = array_merge($sectionData, $row);
            if (isset($sectionData['route'])) {
                $rowData['route'] = $sectionData['route'];
            }
            foreach ($this->processSectionsRecursively($templateChildren, $rowData, $userId, $languageId, $rowTemplate, $pageId) as $child) {
                $hydrated[] = $child;
            }
        }

        return $hydrated;
    }

    /**
     * Drop backend-only fields from a section before it ships in the API
     * response. Currently this only removes `retrieved_data` from sections
     * whose `debug` flag is not `true` — see Step 9 above for context.
     *
     * @param array<string, mixed> $section Section reference (mutated in place).
     */
    private function cleanupInternalSectionScaffolding(array &$section): void
    {
        $debugEnabled = !empty($section['debug']);
        if (!$debugEnabled && array_key_exists('retrieved_data', $section)) {
            unset($section['retrieved_data']);
        }
    }

    /**
     * Efficiently merge parent and section data
     * Avoids unnecessary array_merge when one array is empty
     *
     * @param array<array-key, mixed> $parentData
     * @param array<array-key, mixed> $sectionData
     * @return array<array-key, mixed>
     */
    private function mergeDataEfficiently(array $parentData, array $sectionData): array
    {
        if (empty($parentData)) {
            return $sectionData;
        }
        if (empty($sectionData)) {
            return $parentData;
        }
        return array_merge($parentData, $sectionData);
    }

    /**
     * Apply optimized interpolation pass for ALL fields using combined data
     * This happens after data retrieval so all parent + own data is available
     *
     * @param array<string, mixed> &$section The section to interpolate
     * @param array<array-key, mixed> $interpolationData The combined data to use for interpolation
     */
    private function applyOptimizedInterpolationPass(array &$section, array $interpolationData, bool $conditionAsText = true): void
    {
        if (empty($interpolationData)) {
            return;
        }

        // Check if debug is enabled for this section
        $isDebugEnabled = isset($section['debug']) && $section['debug'];
        $interpolateCondition = $isDebugEnabled && $conditionAsText;

        $this->noteClockTexts($section);

        // Update section's retrieved_data for interpolation access
        $section['retrieved_data'] = $interpolationData;

        // Interpolate direct string fields that exist
        $directStringFields = ['css', 'css_mobile'];
        if ($interpolateCondition) {
            $directStringFields[] = 'condition';
        }

        foreach ($directStringFields as $field) {
            if (isset($section[$field]) && is_string($section[$field])) {
                $section[$field] = $this->interpolationService->interpolate($section[$field], $interpolationData);
            }
        }

        // Interpolate the content field if it exists
        if (isset($section['content']) && is_array($section['content'])) {
            $section['content'] = $this->interpolationService->interpolateArray($section['content'], $interpolationData);
        }

        // Interpolate only fields that actually exist in this section
        $this->interpolateExistingContentFields($section, $interpolationData, $interpolateCondition);
    }

    /**
     * Report the clock tokens (`{{system.current_date}}` and the like) in the texts of one section
     * that are about to be interpolated: such a text changes by itself as time passes, which the
     * page reports as `sync.valid_until`. Only the section's own fields are read, never its children.
     *
     * @param array<string, mixed> $section
     */
    private function noteClockTexts(array $section): void
    {
        foreach (['css', 'css_mobile'] as $field) {
            if (isset($section[$field]) && is_string($section[$field])) {
                $this->clockBoundaries->noteText($section[$field]);
            }
        }
        if (isset($section['content'])) {
            $this->clockBoundaries->noteTexts($section['content']);
        }
        foreach ($section as $fieldValue) {
            if (is_array($fieldValue) && isset($fieldValue['content']) && is_string($fieldValue['content'])) {
                $this->clockBoundaries->noteText($fieldValue['content']);
            }
        }
    }

    /**
     * Interpolate only content fields that actually exist in the section
     * Much more efficient than checking 100+ field names
     *
     * @param array<string, mixed> &$section The section to process
     * @param-out array<string, mixed> $section
     * @param array<array-key, mixed> $interpolationData Data for interpolation
     * @param bool $includeCondition Whether to include condition field
     */
    private function interpolateExistingContentFields(array &$section, array $interpolationData, bool $includeCondition = false): void
    {
        foreach ($section as $fieldName => $fieldValue) {
            // Skip non-content fields
            if (!is_array($fieldValue) || !isset($fieldValue['content'])) {
                continue;
            }

            // Special handling for condition field
            if ($fieldName === 'condition' && $includeCondition) {
                $fieldValue['content'] = $this->interpolationService->interpolateConditionWithDebug($section, $interpolationData);
                $section[$fieldName] = $fieldValue;
                continue;
            }

            // Interpolate content if it's a string
            if (is_string($fieldValue['content'])) {
                $fieldValue['content'] = $this->interpolationService->interpolate($fieldValue['content'], $interpolationData);
                $section[$fieldName] = $fieldValue;
            }
        }
    }

    /**
     * Evaluate condition for a section
     *
     * @param array<string, mixed> $section The section to evaluate
     * @param int|null $userId User ID for condition evaluation
     * @param int $languageId Language of the current render; forwarded to ConditionService
     *                        so the `language` system variable matches the request language.
     * @param array<array-key, mixed>|null $tokenData The data a `{{token}}` of the condition is read from; given for the
     *                        sections of a record template only (the condition of any other section is left as it is)
     * @return array{passes: bool, debug?: array<string, mixed>} Result with 'passes' boolean and optional 'debug' info
     */
    private function evaluateSectionCondition(array $section, ?int $userId, int $languageId = Language::INDEPENDENT_ID, ?array $tokenData = null): array
    {
        if (!isset($section['condition']) || empty($section['condition'])) {
            return ['passes' => true];
        }

        $condition = $section['condition'];
        // Conditions are stored as JSON strings or already-decoded arrays. Any
        // other (non-empty) type is not a valid condition, so treat it as "no
        // condition" instead of passing it to ConditionService (which only
        // accepts array|string|null and would otherwise raise a TypeError).
        if (!is_string($condition) && !is_array($condition)) {
            return ['passes' => true];
        }

        // A section inside the layout of one record of a data view: the condition may name the record and the
        // route (`{"==": [{"var": "{{status}}"}, "late"]}`, `{{route.record_id}}`). Its tokens are resolved in
        // the decoded condition from the data of the section, so a value can never change the shape of the
        // condition or pick a system variable. Everything else evaluates the stored condition as it always did.
        $authored = $condition;
        if ($tokenData !== null) {
            $condition = $this->interpolationService->interpolateCondition($condition, $tokenData);
        }

        /** @var array{result: bool, fields?: mixed, debug?: array<string, mixed>} $conditionResult */
        $conditionResult = $this->conditionService->evaluateCondition(
            $condition,
            $userId,
            $this->asString($section['keyword'] ?? 'unknown'),
            $languageId
        );

        // `condition_debug` travels with the section to every visitor. The condition of a record template is shown
        // as the author wrote it (with its tokens): the values it was resolved with belong to a record or to a
        // supporting table and may be cells the layout never draws. Only a section with `debug` switched on shows them.
        $shown = $tokenData !== null && empty($section['debug']) ? $authored : $condition;

        return [
            'passes' => $conditionResult['result'],
            'debug' => $this->conditionService->buildConditionDebug($conditionResult, $shown),
        ];
    }
}
