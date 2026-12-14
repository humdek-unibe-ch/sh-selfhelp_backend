<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\EntryTablePortability;
use App\Service\CMS\FormList\FormListConfigReader;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\Core\BaseService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relinks the columns of imported data views to the inputs of the imported forms: the `fields_map` of an entry table
 * and the columns of a list. A bundle names a column by its input name; the new form inputs have new ids, so the names
 * are rewritten to the new `section_<id>` field keys once the forms and their tables exist. The mapping itself lives
 * in {@see EntryTablePortability} and {@see FormListPortability}, which also write the names on export; this class
 * only finds the sections to relink and checks the result.
 */
class PageBundleColumnRelinker extends BaseService
{
    public function __construct(
        private readonly SectionRepository $sectionRepository,
        private readonly FormListPortability $listPortability,
        private readonly EntryTablePortability $entryTablePortability,
        private readonly FormListConfigValidator $listValidator,
        private readonly FormListConfigReader $listReader,
    ) {
    }

    /**
     * Give the imported lists the column keys of the form inputs the import has
     * created (the bundle names the columns by input name), then check each list
     * the way a save would: a bundle whose list cannot work with its data fails
     * the import instead of importing a list that shows an error.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     */
    public function relinkListColumns(array $newSectionIds, array $sourceNameToNewId): void
    {
        $sourceNames = array_flip($sourceNameToNewId);
        foreach ($newSectionIds as $sectionId) {
            $section = $this->sectionRepository->find($sectionId);
            $style = $section?->getStyle()?->getName();
            if ($section === null || $style === null || !in_array($style, StyleNames::LIST_STYLE_NAMES, true)) {
                continue;
            }

            $this->listPortability->relink($sectionId);

            $problems = $this->listValidator->problems($sectionId, $style, $this->listReader->rawFields($sectionId));
            if ($problems !== []) {
                $name = $sourceNames[$sectionId] ?? $section->getName();
                throw ServiceException::withText(
                    'bundle_list_invalid',
                    sprintf('Import failed: the list "%s" cannot work with its data: %s', $name, $problems[0]['message']),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['section_name' => $name, 'issues' => $problems]
                );
            }
        }
    }

    /**
     * Give the imported entry tables the column keys of the form inputs the import has created: the names of the
     * bundle in `fields_map` and in the keys of the header texts become the keys of the new inputs. Runs after
     * {@see BundleReferences::relinkTableProperties()}, so the `data_table` of an entry table is a table of this
     * install.
     *
     * @param list<int> $newSectionIds
     */
    public function relinkEntryTableColumns(array $newSectionIds): void
    {
        foreach ($newSectionIds as $sectionId) {
            $style = $this->sectionRepository->find($sectionId)?->getStyle()?->getName();
            if ($style === StyleNames::STYLE_ENTRY_TABLE) {
                $this->entryTablePortability->relink($sectionId);
            }
        }
    }
}
