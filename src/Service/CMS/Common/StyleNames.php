<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Common;

final class StyleNames
{
   
    /**
     * A section that other pages and sections may show: the only kind (with what lies inside it) the server lets stand in
     * more than one place (`400 section_not_shareable` otherwise).
     */
    public const STYLE_REF_CONTAINER = 'ref-container';

    /**
     * Style that is used for form record
     */
    public const STYLE_FORM_RECORD = 'form-record';

    /**
     * Generic repeater: clones its child template once per row of the style's
     * `loop` table (columns and rows in that field).
     */
    public const STYLE_LOOP = 'loop';

    /**
     * The participant-facing list over one data table: a server-rendered page
     * of records with search / sort / filters, and the create, view, edit and
     * delete workflow around them (see App\Service\CMS\FormList). The list is
     * itself the form: its input children are the form body and it owns the
     * data table (unless `data_table` points at another table).
     */
    public const STYLE_ENTRY_FORM_LIST = 'entry-form-list';

    /**
     * Read-only list over one data table for public or composed pages: the same
     * server-rendered list state as `entry-form-list`, without any write.
     */
    public const STYLE_DATA_VIEW = 'data-view';

    /**
     * Styles whose state is served by the list endpoints.
     */
    public const LIST_STYLE_NAMES = [
        self::STYLE_ENTRY_FORM_LIST,
        self::STYLE_DATA_VIEW,
    ];

    /**
     * Form file upload input; its files are stored by FormFileUploadService.
     */
    public const STYLE_FILE_INPUT = 'file-input';

    /**
     * "About the platform" block. The backend adds the `about` payload to every
     * section of this style when the page is served, after the page cache is
     * read, because the detail shown depends on the caller (see
     * PageServeTimeAdditions::withPlatformAboutOnPage and PlatformAboutService).
     */
    public const STYLE_VERSION = 'version';

    /**
     * Styles that may submit data (standalone forms and the entry list that is
     * its own form). A form-style section below an `entry-form-list` is refused.
     */
    public const FORM_STYLE_NAMES = [
        'form-record',
        'form-log',
        self::STYLE_ENTRY_FORM_LIST,
    ];

    /**
     * Styles that are never drawn inside the row template of a data view: the
     * view only reads, so it holds no form, and a list inside a list would share
     * the page's list names. Sections of these styles are left out of the template.
     */
    public const ROW_TEMPLATE_EXCLUDED_STYLE_NAMES = [
        'form-record',
        'form-log',
        self::STYLE_ENTRY_FORM_LIST,
        self::STYLE_DATA_VIEW,
    ];
}


