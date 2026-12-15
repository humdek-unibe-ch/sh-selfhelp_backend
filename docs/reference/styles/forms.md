# Form styles

Audience: Developers and CMS administrators.
Status: active.
Applies to: TPF Workbench form styles (`@tpfwb/shared` `forms` category).
Last verified: 2026-12-15 (data-view one-record mode, export, language preview, text length on both list styles); 2026-12-09 (text store part 2: the header label of an entry-table column is the text `fields_map.<field_key>` and the field `fields_map_labels` is gone; the labels of controls, quick actions and slider marks are texts of their items; every field named under "Distinctive fields" is linked by its style in the seed, so the names of fields that no style links are gone from the docs); 2026-12-09 (the label of an option is a text of the option (`<field>.<code>`), the field `option_labels` is gone); 2026-12-08 (the record of a `load_record_from` form and the row template tokens are read by `FormRecordReader`, after the split of `DataService`; the row template is rendered by `SectionTreeProcessor::renderRowTemplate()` after the `PageService` split); 2026-12-01 (list labels follow the translation chain).
Source of truth: backend field/style migrations and `OptionLabelHydrator`, `@tpfwb/shared` form types/helpers, the `admin/styles/schema` endpoint, and web/mobile renderers.

Form styles collect input from visitors and (for the two form containers) save
it. Read [`_conventions.md`](./_conventions.md) first; common fields and standard
Mantine cosmetic props are not repeated below.

## How forms work (developers)

- A **form container** (`form-log`, `form-record`, or `entry-record-form`) wraps a set of input
  styles and a submit button. On submit it gathers each input by its `name`
  and persists the values.
- `form-record` keeps **one record per user**, updated on each submit (plain profile form; text **name** identifies the data table). `entry-record-form` is the **route-aware** variant for list/detail and CMS-in-CMS (create on a bare route, edit when a record id is in the URL). `form-log`
  is **append-only** — every submit adds a new row. Which behaviour applies is
  decided by the **style** itself, not by a field.
- Each input's `name` is the data column; `value` seeds an initial value;
  `is_required` enforces presence client- and server-side.
- The `translatable` flag on text inputs marks whether the **submitted value**
  is treated as translatable content.

## How forms work (administrators)

1. Add a `form-record` (profile-like, editable) or `form-log` (survey-like, one
   entry per submit) section.
2. Drag input styles inside it (text input, select, radio, …).
3. Give every input a unique **name** — that is the column the answer is saved
   under.
4. Set the submit/cancel button labels and the success message on the form
   container.

## Entry on behalf of a participant (`allow_on_behalf`)

The form containers `form-log`, `form-record` and the list `entry-form-list` carry the checkbox **Allow entry on
behalf** (`allow_on_behalf`, off by default; added by migration `Version20261128172300`, December 2026 rework,
contract C6). It exists for interviews and paper diaries: somebody other than the participant types the answers in.

**Administrators.**

1. Switch **Allow entry on behalf** on for the form (or the list) the interviewer should use.
2. Give the roles of the interviewers the permission `form.on_behalf` (in the role's permissions). Nobody but the
   superuser role holds it by default.
3. Put the interviewers into the groups of their participants with a role that may *update* those groups. Whom a person
   may fill a form in for is whom they manage: groups say who is whose, roles edit. *Read* access to a group is not
   enough.
4. The renderer (the web renderer from frontend 0.2.0, the release that `supports.frontend >=0.2.0` names) shows a
   participant picker above the form to a person who holds `form.on_behalf`. The interviewer picks the participant and
   submits. The record belongs to the participant; the record history and the participant timeline show who entered it.
   The actions of the form run for the participant.

A form without the setting refuses a participant even from a user who holds the right and manages them
(`403 user_not_managed`, reason `on_behalf_not_allowed`).

**Developers.** The setting is an ordinary field of the section, read from the effective (published) configuration when
the write arrives, never from the request. The picker is `GET /cms-api/v1/users/managed` (permission `form.on_behalf`;
participants the caller manages as `{id, label}`), and a write names the participant with `on_behalf_of_user_id` in
the JSON body or as a multipart text part. `OnBehalfGuard` decides all three conditions (the form allows it, the
caller holds `form.on_behalf`, the caller manages the participant) after the page, the section and the operation are
authorized and **before** an upload is stored or a row is written; every refusal is `403 user_not_managed` with
`data.reason`. The revision gets `actor_kind: on_behalf` (actor = the caller, owner = the participant). Contract and
refusals: [17-form-submissions.md](../api/17-form-submissions.md#entering-a-record-on-behalf-of-a-participant-c6);
the picker route is a core route, so a plugin's own page can use it too (see the plugin developer guide).

---

## form-log

**Purpose.** Append-only form: each submit stores a **new** row.

**Administrators.** Use for surveys, journals, check-ins — anything where every submission should be kept. Optionally show an auto-styled heading (`title` + `description`) above the form; set the save label, the success/error messages **and their alert headings** (`alert_success` / `alert_success_title`, `alert_error` / `alert_error_title`); turn on a confirm-before-submit dialog (`confirm_submit` + `confirm_message`); and optionally a cancel URL/label. For CMS-in-CMS forms shown inside a modal (a page with `open_in_modal`), enable **Close modal on save** (`close_modal_on_save`) so a successful submit closes the overlay and refreshes the parent list, and/or set **Redirect on save** (`redirect_on_save`) to navigate somewhere afterwards. Both are web-only. Switch on **Allow entry on behalf** (`allow_on_behalf`, off by default) when an interviewer, coach or teacher should fill the form in *for a participant*: a signed-in user who holds the right `form.on_behalf` and manages the participant (update on one of the participant's groups) picks the participant above the form; the record then belongs to the participant and the history names who entered it. See [on behalf entry](#entry-on-behalf-of-a-participant-allow_on_behalf).

**Developers.** Renders a `<form>` over its input children (mobile: a custom composite); persists a new data row per submit. The heading, alert titles and confirm dialog render on **both** web (Mantine) and mobile. `close_modal_on_save` / `redirect_on_save` are honoured only by the web `FormStyle` (via the `PageModalContext` + the Next.js router); on a successful submit it invalidates the page-content query so the underlying list re-renders. Mobile ignores both.

**Distinctive fields.** `title` / `description` (optional heading, content), `data_table` (`select-data_table`, a numeric `data_tables.id` at runtime), `btn_save_label`, `alert_success` / `alert_success_title`, `alert_error` / `alert_error_title`, `confirm_submit` + `confirm_message` (optional confirm dialog), `close_modal_on_save` (web, close the surrounding modal on save), `redirect_on_save` (web, navigate after save), `redirect_at_end`, `btn_cancel_url`, `btn_cancel_label`, `allow_on_behalf` (checkbox, `0` default: allow entry on behalf of a managed participant), and the shared button knobs (`buttons_size`, `buttons_radius`, `buttons_variant`, `buttons_position`, `buttons_order`, `btn_save_color`, `btn_cancel_color`, `spacing`).

**Children.** Yes (input styles + a submit).

---

## form-record

**Purpose.** Plain record form: keeps a **single record per user**, updated on each submit. Use for editable profiles/settings where the latest values replace the previous ones — not for CMS list/detail edit pages (use `entry-record-form` instead).

**Administrators.** Same fields as `form-log` plus a separate **update** button label/colour (`btn_update_label` / `btn_update_color`) used once a record already exists. Set the text **name** field to the data-table slug (the form section creates/owns the table automatically). `own_entries_only` = `1` (default) scopes loads and saves to the current user's row. With **Allow entry on behalf** (`allow_on_behalf`) on, a save an interviewer makes for a participant belongs to the participant: the "own record" the save is scoped to is the participant's (see [on behalf entry](#entry-on-behalf-of-a-participant-allow_on_behalf)).

**Developers.** On submit, updates the user's existing record (or creates it the first time), prefilled from the user's latest own record in `section_data`. Once a record exists the submit button uses `btn_update_label` + `btn_update_color`; button order honours `buttons_order` (`save-cancel` = primary first, the default). No route-parameter edit mode — that lives on `entry-record-form`.

**Distinctive fields.** All `form-log` fields except `data_table`, plus `btn_update_label`, `btn_update_color`, `name` (text data-table identifier), and `own_entries_only` (`1` default).

**Children.** Yes.

---

## entry-record-form

**Purpose.** Route-aware record form for **CMS and public** surfaces: blank route = create; route with a record id = edit that row (permission-gated).

**Administrators.** Use for CMS-in-CMS and public list/detail patterns. Set **Data table** to an existing table or leave empty to use the table owned by this section. Set **Load record from route parameter** (`load_record_from`, e.g. `record_id` on `/team-members/{record_id}`) so the edit page prefills that record; the create page (no param) stays empty. `own_entries_only` = `0` allows editing other users' records (needs UPDATE data access on the table; admins always pass). Pair with **Close modal on save** on CMS modal forms.

**Developers.** Record context comes **only** from the URL when `load_record_from` is set: the backend resolves the route param (`FormRecordReader::getFormRecordDataForRecord`, `DataAccessSecurityService::canUpdateOwnedRecord`), serves that record (all languages) in `section_data`, and without the param the form stays empty (create mode). The web/mobile renderer submits updates with `update_based_on.record_id`; `FormController::updateForm` enforces the same rule. Registered in `BasicStyle` beside `form-record` (same `FormStyle` renderer).

**Distinctive fields.** All `form-record` container fields except text `name` and `allow_on_behalf`, plus `data_table` (`select-data_table`; stores a numeric `data_tables.id` at runtime — leave empty to use the table owned by this section), `load_record_from` (route param name), and `own_entries_only` (`0` default for shared/admin editing).

**Children.** Yes.

---

## entry-form-list

The list **is** the form: put the inputs directly inside it. Leave **Data table** empty to own the table; set it to another table to only delete and run quick actions (no inputs, add or edit). A nested form style is refused (`form_inside_list`).

**Purpose.** "Entry List with Form": a **server-rendered list of the records of a form** with search, sort, filters and paging, from which a visitor **adds, views, edits and deletes** records, in a modal or on the page, with optional **quick actions** (one click that changes a record) and **history** (earlier versions, comparison, restore). By default each visitor sees and changes **only their own records** (participant lists, to-do lists); turn that off for a team-managed list (CMS-in-CMS).

**Administrators.** Drop it on a page and put the **inputs directly inside** it (do not nest a `form-record`, `form-log`, `entry-record-form` or another list — that is refused with `form_inside_list`). Leave **Data table** empty so this list owns its table on first submit; set it to another table for an admin list that only deletes and runs quick actions. Choose the visible **columns** (label, sortable, searchable, format), the **filter controls** above the list (text, select, multi select, yes/no, date range, number range), the **default order**, the **page size** and, only if the list should never show everything the table holds, a **fixed filter** (a boundary the visitor cannot widen). Switch what is offered with **Allow add / edit / delete**; choose **Form presentation** (`modal` or `page`) and **Layout** (`table` or `cards`). **Quick actions** are one-click changes you define (`{"id","set":{"column":"value"},"when":{filter}}`; the label and the confirmation text of an action are texts of the action in each language, `quick_actions.<id>` and `quick_actions.<id>.confirm`, and a text inside the stored JSON is refused with `400 text_in_structure`): they work even when **Allow edit** is off (foreign-table admin lists), as long as the caller may change the record (own, or own entries off plus the table update grant). **Show history** lets visitors see earlier versions of a record, compare two versions and restore one (a restore is a new version; nothing is rewound); for someone else's record on a shared list, history still needs **Allow edit** and the table update grant. Switch on **Allow entry on behalf** (`allow_on_behalf`) to let an interviewer fill the list's form for a participant they manage: they pick the participant above the list and then add, edit and delete that participant's entries (the participant's own entries are "own" for that request; see [on behalf entry](#entry-on-behalf-of-a-participant-allow_on_behalf)). A page with several lists gives each its own **List name** (`list_key`); the list's state lives in the address as `<name>.page`, `<name>.q`, `<name>.sort`, `<name>.f.<filter>`, `<name>.record` and `<name>.mode`, so a refresh, the back button and a shared link all work. See [../../user/entry-lists.md](../../user/entry-lists.md).

**Developers.** The server decides, clients draw. `FormListConfigReader` is the only reader of the section fields (validation in `FormListConfigValidator`, author-time and on import). The rows come from the one query engine (`App\Service\CMS\DataQuery\DataQueryEngine`; see [../../developer/data-query-engine.md](../../developer/data-query-engine.md)): the owner scope plus the fixed filter bound every read, the search/sort/filters/page only narrow it, ids are paged **before** cells are read, and only the configured columns are materialized. The state is added to the page payload after the page cache as `list_state` (or `list_error`) on the list section and is served on interaction by `GET /cms-api/v1/lists/{section_id}/state` ([../api/22-form-lists.md](../api/22-form-lists.md)). Creating, editing and deleting go through the ordinary form endpoints (`FormController`), which ask `FormListGuard` for the list's operations, own-records rule and table binding; a quick action is `POST /lists/{id}/records/{record}/actions/{action}` with only the record's version in the body. Every request is read through **one effective configuration**: the published version of the page, or the draft only for a caller who may edit the page and asked for the preview (`EffectivePageResolver`, `EffectiveFormFactory`; guest `401`, others without edit rights `403`); the list state, the form, the conditions, the quick actions, the history and the row templates never mix the two. A write body is untrusted: it may carry only inputs of that form and nothing that names the owner or the trigger, and the input rules (required, range, options, format, read-only, conditions, files) apply to a normal save, to the value a quick action assigns and to a restore alike (`FormInputValidator`); a record number only exists inside the list's dataset (`FormListBoundary`, checked again under the write lock). Every write goes through `DataService::saveData` / `deleteData`, so audit, actions, cache invalidation and the **record revision** (`data_rows.version`, the revision journal `revisions*`; `expected_version` is required: missing or malformed = `400`, stale save = `409 stale_version`) happen once. History is read-only access to those revisions ([../../developer/record-history.md](../../developer/record-history.md)). Bundles name the table by owner token and the columns by input name ([../../developer/form-lists.md](../../developer/form-lists.md)). Responses of pages that contain a list are `private, no-store`.

**Distinctive fields.** List: `list_key`, `data_table`, `list_layout`, `form_presentation`, `page_size`, `list_columns`, `list_sort`, `list_controls`, `list_fixed_filter`, `quick_actions`, `own_entries_only` (`1` default), `allow_create`, `allow_update`, `allow_delete` (`1` default), `show_history` (`0` default), `allow_export` (`0` default; CSV of the rows the visitor sees), `label_export` (translatable), `show_language_preview` (`0` default; web language switch for this list), `text_length` (`0` = complete text in list rows), `label_add`, `label_empty`, `label_search`, `label_confirm_delete` (translatable: a label missing in the visitor's language shows the default language's text, then the style's own default; see [cms-translation.md](../../developer/cms-translation.md)), plus `title` and `spacing`. The words inside the structured properties are texts of the section: the header of a column is `list_columns.<field>`, the label of a control `list_controls.<id>` and of one of its choices `list_controls.<id>.option.<value>`, the label and the confirmation text of a quick action `quick_actions.<id>` and `quick_actions.<id>.confirm` (see [Structured properties and their texts](./_conventions.md#structured-properties-and-their-texts)). Form (same defaults as `form-record`, migration `Version20261117091217`): `name`, `btn_save_label`, `btn_save_color`, `btn_update_label`, `btn_update_color`, `btn_cancel_label`, `btn_cancel_color`, `alert_success`, `alert_success_title`, `alert_error`, `alert_error_title`, `confirm_submit`, `confirm_message`, `buttons_size`, `buttons_radius`, `buttons_variant`, `buttons_position`, `buttons_order`, `redirect_at_end`, plus `allow_on_behalf` (`0` default, migration `Version20261128172300`). Exact defaults and grammar: `config/schemas/api/v1/common/_form_list_state.json`, `FormListConfig::defaultsFor()` and the list seed `Version20261113120844` / `Version20261216080000`.

**Children.** Yes — the **inputs** of the form (and ordinary layout sections). Not a nested form style.

---

## input

**Purpose.** A plain HTML `<input>` (no Mantine wrapper).

**Administrators.** A low-level input when you want raw control. Set the HTML `type_input` (text, hidden, number, …), `name`, `placeholder`, min/max, and required. With `locked_after_submit` on, a value that is set cannot be edited any more (not in a `form-log`).

**Developers.** Renders a bare `<input type={type_input}>`. `translatable` marks the value as translatable.

**Distinctive fields.** `label`, `type_input`, `name`, `value`, `placeholder`, `is_required`, `min`, `max`, `disabled`, `locked_after_submit`, `web_left_icon` / `web_right_icon`, `web_variant`, `translatable`.

**Children.** No.

---

## text-input

**Purpose.** Mantine `TextInput` — a single-line text field.

**Administrators.** The standard one-line text question. Set `label`, `name`, `placeholder`, `description` (helper text), and required.

**Developers.** Renders `<TextInput>`. Supports left/right icons and a variant. `max_length` caps characters on both platforms (HTML / RN `maxLength`); the `mobile_*` knobs map to the native keyboard (`keyboardType` / `autoCapitalize` / `secureTextEntry`) and are mobile-only.

**Distinctive fields.** `label`, `name`, `value`, `placeholder`, `description`, `is_required`, `disabled`, `web_left_icon` / `web_right_icon`, `web_text_input_variant`, `max_length` (web + mobile), `mobile_keyboard_type` / `mobile_auto_capitalize` / `mobile_secure_entry` (mobile-only keyboard knobs), `mobile_input_variant` (mobile-only HeroUI Native primary/secondary field style), `translatable`.

**Children.** No.

---

## textarea

**Purpose.** Mantine `Textarea` — a multi-line text field.

**Administrators.** For longer free-text answers. Control the visible rows (`rows`, or autosize between `min_rows` and `max_rows`) and the resize behaviour. For formatted long-form content use the `rich-text-editor` style instead.

**Developers.** Renders `<Textarea>`. Autosize via `autosize` + min/max rows.

**Distinctive fields.** `label`, `name`, `value`, `placeholder`, `description`, `is_required`, `disabled`, `locked_after_submit`, `rows`, `autosize`, `min_rows` / `max_rows`, `web_textarea_resize`, `web_textarea_variant`, `web_variant`, `web_left_icon` / `web_right_icon`, `max_length` (web + mobile), `mobile_auto_capitalize` / `mobile_textarea_variant` (mobile-only), `translatable`.

**Children.** No.

---

## rich-text-editor

**Purpose.** Tiptap rich-text editor on web; a documented-subset source editor with a live preview on mobile.

**Administrators.** For formatted long-form content (bold, lists, links). Set `label`, `name`, placeholder, and description.

**Developers.** Renders a Tiptap editor on web (`web_rich_text_editor_*` toggle bubble menu, task lists, text colour). On mobile (`components/styles/forms/RichTextEditor.tsx`) full WYSIWYG is out of scope; it edits the rich-text **source** (HTML/markdown markup) in a multiline field with a live `react-native-render-html` preview, preserving the exact submitted string so a richer editor can replace it later without a data migration.

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `disabled`, `web_rich_text_editor_variant`, `rich_text_editor_placeholder`, `web_rich_text_editor_bubble_menu`, `web_rich_text_editor_text_color`, `web_rich_text_editor_task_list`, `translatable`.

**Children.** No.

---

## select

**Purpose.** A dropdown select (HTML `select` / Mantine `Select`).

**Administrators.** A dropdown of predefined options. The section inspector's Options grid stores stable codes in `options` and the label of each option as a text of the option per language (`options.<code>`); allow multiple (`is_multiple`), live search (`searchable`) and clearing (`clearable`).

**Developers.** Renders a select through the shared option resolver; `options` is the language-neutral serialized catalog; the server fills the `label` of each item for the active language. `max` caps multi-select count. Stored rows contain codes only; hydration emits `_{name}_label` or `_{name}_labels`.

**Distinctive fields.** `label`, `name`, `value`, `placeholder`, `options`, `is_multiple`, `max`, `searchable`, `clearable`, `is_required`, `disabled`, `locked_after_submit`, `mobile_select_presentation` (mobile-only: how the option list opens — bottom-sheet / dialog / popover). The label of each option is the text `options.<code>` (see [Structured properties and their texts](./_conventions.md#structured-properties-and-their-texts)).

**Children.** No.

---

## radio

**Purpose.** Mantine `Radio` / `RadioGroup` — pick exactly one option.

**Administrators.** A single-choice question. Configure codes and multilingual labels in the Options grid (`radio_options`, the labels are texts of the options), choose the orientation, and optionally render them as selectable cards.

**Developers.** Renders a `<Radio.Group>` through the shared option resolver. Rows store the selected code and hydration emits `_{name}_label`. `web_radio_card` switches to card style; `web_use_input_wrapper` adds a label/description wrapper.

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `disabled`, `locked_after_submit`, `radio_options`, `orientation`, `web_radio_label_position`, `web_radio_variant`, `web_radio_card`, `tooltip_label` / `web_tooltip_position`, `web_use_input_wrapper`.

**Children.** No.

---

## checkbox

**Purpose.** Mantine `Checkbox` — a single on/off box.

**Administrators.** A yes/no or opt-in checkbox. Set `name`, the checked value (`checkbox_value`), label position, and required.

**Developers.** Renders `<Checkbox>`. `label_position` puts the label left/right on both platforms; `web_use_input_wrapper` adds description support.

A single boolean checkbox is not an option catalog and has no option texts.

**Distinctive fields.** `label`, `name`, `value`, `checkbox_value`, `is_required`, `disabled`, `locked_after_submit`, `description`, `label_position` (left/right, shared), `toggle_switch` (present the box as a toggle switch), `web_checkbox_icon`, `web_checkbox_checked` / `web_checkbox_indeterminate` (initial state, web), `web_use_input_wrapper`, `mobile_checkbox_variant` (mobile-only HeroUI Native primary/secondary).

**Children.** No.

---

## slider

**Purpose.** Mantine `Slider` — pick a single number on a track.

**Administrators.** A draggable scale (e.g. 0–10 rating). Set min/max/step, marks, and whether the value label is always shown.

**Developers.** Renders `<Slider>` on web. Marks come from `slider_marks_values`, a language-neutral property of `{ "value": number }` items; the label of a mark is the text `slider_marks_values.<value>` and the server fills it into the item as `label` for the language of the request (a `label` inside the stored property is refused with `400 text_in_structure`; [Structured properties and their texts](./_conventions.md#structured-properties-and-their-texts)). On mobile (`components/styles/forms/Slider.tsx`) it renders the HeroUI Native `Slider` compound (draggable single thumb + tap-to-position) bound to the form value through `web_numeric_min` / `web_numeric_max` / `web_numeric_step`.

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `disabled`, `locked_after_submit`, `web_numeric_min` / `web_numeric_max` / `web_numeric_step`, `slider_marks_values`, `web_slider_show_label`, `web_slider_labels_always_on`, `web_slider_inverted`, `web_slider_required`, `mobile_slider_show_value` (mobile-only: toggle the HeroUI Native value bubble).

**Children.** No.

---

## range-slider

**Purpose.** Mantine `RangeSlider` — pick a **range** (two handles).

**Administrators.** For "from–to" numeric ranges. Same options as `slider`, applied to two thumbs.

**Developers.** Renders `<RangeSlider>` on web. Marks come from `range_slider_marks_values`, a property of the same shape as `slider_marks_values` (the label of a mark is the text `range_slider_marks_values.<value>`). On mobile (`components/styles/forms/RangeSlider.tsx`) it renders the HeroUI Native `Slider` compound in two-thumb mode (its value supports `number[]`), serialising the pair to the canonical `"lo,hi"` form value.

**Distinctive fields.** `label`, `name`, `value`, `description`, `disabled`, `web_numeric_min` / `web_numeric_max` / `web_numeric_step`, `range_slider_marks_values`, `web_range_slider_show_label`, `web_range_slider_labels_always_on`, `web_range_slider_inverted`, `mobile_range_slider_show_value` (mobile-only: toggle the HeroUI Native value bubble).

**Children.** No.

---

## datepicker

**Purpose.** Mantine date/time picker.

**Administrators.** Collect a date, date-range, or date+time. Choose the picker `type`, display format, min/max dates, locale, first day of week, time grid, and more.

**Developers.** Renders the appropriate Mantine date input from `web_datepicker_type`. The many `web_datepicker_*` fields map to Mantine `@mantine/dates` props.

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `disabled`, `web_datepicker_type`, `web_datepicker_format`, `web_datepicker_locale`, `datepicker_placeholder`, `web_datepicker_min_date` / `web_datepicker_max_date`, `web_datepicker_first_day_of_week`, `web_datepicker_weekend_days`, `web_datepicker_clearable`, `web_datepicker_allow_deselect`, `web_datepicker_readonly`, `web_datepicker_with_time_grid`, `web_datepicker_consistent_weeks`, `web_datepicker_hide_outside_dates`, `web_datepicker_hide_weekends`, `web_datepicker_time_step`, `web_datepicker_time_format`, `web_datepicker_date_format`, `web_datepicker_time_grid_config`, `web_datepicker_with_seconds`.

**Children.** No.

---

## switch

**Purpose.** Mantine `Switch` — a toggle.

**Administrators.** An on/off toggle (a friendlier checkbox). Set on/off labels and the value stored for the on state.

**Developers.** Renders `<Switch>`. `web_switch_on_value` defines the value stored when the switch is on (`1` when empty); the off state stores `0`. `web_switch_with_thumb_indicator` shows a coloured dot in the thumb; `web_switch_thumb_icon` renders an optional icon inside the thumb (both web-only).

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `disabled`, `switch_on_label` / `switch_off_label`, `web_switch_on_value`, `web_label_position`, `web_use_input_wrapper`, `web_switch_with_thumb_indicator`, `web_switch_thumb_icon`.

**Children.** No.

---

## combobox

**Purpose.** Mantine `Combobox` — a searchable, optionally creatable/multi-select dropdown.

**Administrators.** A power dropdown for long option lists. Configure codes and multilingual labels in the Options grid (`combobox_options`, the labels are texts of the options); it can be searchable, creatable, multi-select, and clearable.

**Developers.** Renders a Combobox through the shared option resolver. `web_combobox_multi_select` determines whether hydration emits `_{name}_labels`; `_searchable`, `_creatable`, and `_clearable` toggle behaviours.

**Distinctive fields.** `label`, `name`, `value`, `placeholder`, `description`, `is_required`, `disabled`, `combobox_options`, `web_combobox_multi_select`, `web_combobox_searchable`, `web_combobox_creatable`, `web_combobox_clearable`, `web_combobox_separator`, `web_multi_select_max_values`, `mobile_select_presentation` (mobile-only: reuses the select renderer; bottom-sheet / dialog / popover).

**Children.** No.

---

## color-input

**Purpose.** Mantine `ColorInput` — a text field with a colour swatch/picker.

**Administrators.** Let users enter or pick a colour. Set the format (hex/rgb/hsl).

**Developers.** Renders `<ColorInput>`. `web_color_input_with_eye_dropper` shows the screen eye-dropper, `web_color_input_disallow_input` makes it pick-only, `web_color_input_with_preview` shows the selected-colour swatch in the field (all web-only).

**Distinctive fields.** `label`, `name`, `value`, `placeholder`, `description`, `is_required`, `disabled`, `web_color_format`, `web_color_input_with_eye_dropper`, `web_color_input_disallow_input`, `web_color_input_with_preview`.

**Children.** No.

---

## color-picker

**Purpose.** Mantine `ColorPicker` — an inline colour picker surface.

**Administrators.** A full colour picker (saturation/hue/alpha) shown inline. Configure the swatches, the swatches per row and the accessibility labels of the sliders.

**Developers.** Renders `<ColorPicker>`; `web_color_picker_swatches` is the preset list (a JSON array of colours) shown `web_color_picker_swatches_per_row` per row. The accessibility labels of the saturation, hue and alpha sliders are the translatable fields `color_picker_saturation_label`, `color_picker_hue_label` and `color_picker_alpha_label`.

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `web_color_format`, `web_color_picker_swatches`, `web_color_picker_swatches_per_row`, `color_picker_saturation_label` / `color_picker_hue_label` / `color_picker_alpha_label`, `full_width`.

**Children.** No.

---

## file-input

**Purpose.** Mantine `FileInput` (web) / media picker (mobile) — upload files.

**Administrators.** Let users attach files. Set accepted types, max size, max count, multiple, and (web) drag-and-drop. Uploaded files are private by default; turn on **Files Public** (`files_public`) so viewers of a page that shows the record may open the files through the section-scoped list route (not via a shared `/forms/files/...` link). The switch applies to all files of the field, old and new. Draft records stay hidden when the public list/detail filters on `status = published`.

**Developers.** Renders `<FileInput>` on web. On mobile (`components/styles/forms/FileInput.tsx`) it uses `expo-image-picker` and enforces the `web_file_input_accept` / `web_file_input_max_size` constraints client-side before accepting the file (`_fileValidation.ts`). Always enforce server-side size/type/path validation on upload too (see the assets reference); generic non-image documents on mobile are a follow-up once `expo-document-picker` is added. On submit the backend treats a field as a file upload only when its section style is `file-input` (any `name` works); a file sent under any other field name is rejected with `400`, never silently dropped. Uploaded files live outside the document root (`var/form-files/`). Owner and table READ use `GET /cms-api/v1/forms/files/{record_id}/{field}`; page viewers use `GET /cms-api/v1/lists/{section}/records/{record}/files/{field}` when `files_public` is on (F165; see [22-form-lists.md](../api/22-form-lists.md)).

**Distinctive fields.** `label`, `name`, `description`, `placeholder`, `is_required`, `disabled`, `files_public`, `web_file_input_multiple`, `web_file_input_accept`, `web_file_input_clearable`, `web_file_input_max_size`, `web_file_input_max_files`, `web_file_input_drag_drop`, `web_left_icon` / `web_right_icon`.

**Children.** No.

---

## number-input

**Purpose.** Mantine `NumberInput` — a numeric field with steppers.

**Administrators.** For numbers. Set min/max/step, decimal places, and clamp behaviour.

**Developers.** Renders `<NumberInput>`. `web_number_input_prefix` / `_suffix` add currency/unit affixes; `_thousand_separator` groups thousands; `_allow_negative` permits negatives; `_hide_controls` hides the steppers (all web-only).

**Distinctive fields.** `label`, `name`, `value`, `placeholder`, `description`, `is_required`, `web_numeric_min` / `web_numeric_max` / `web_numeric_step`, `web_number_input_decimal_scale`, `web_number_input_clamp_behavior`, `web_number_input_prefix`, `web_number_input_suffix`, `web_number_input_thousand_separator`, `web_number_input_allow_negative`, `web_number_input_hide_controls`.

**Children.** No.

---

## segmented-control

**Purpose.** Mantine `SegmentedControl` — a horizontal set of mutually exclusive buttons.

**Administrators.** A compact single-choice toggle (e.g. Day/Week/Month). Configure stable codes and multilingual labels in the Options grid (`segmented_control_data`, the labels are texts of the options).

**Developers.** Renders `<SegmentedControl data>` through the shared option resolver; rows store one code and hydration emits `_{name}_label`.

**Distinctive fields.** `label`, `name`, `value`, `description`, `is_required`, `disabled`, `segmented_control_data`, `orientation`, `readonly`, `web_segmented_control_item_border`.

**Children.** No.

---

## rating

**Purpose.** Mantine `Rating` — a star (or smiley) rating control.

**Administrators.** A star-rating question. Set the number of stars, fractional steps, and optionally smiley icons; can be read-only for display.

**Developers.** Renders `<Rating>`. `web_rating_use_smiles` switches to smiley icons.

**Distinctive fields.** `label`, `name`, `value`, `description`, `disabled`, `readonly`, `web_rating_count`, `web_rating_fractions`, `web_rating_use_smiles`, `web_rating_empty_icon` / `web_rating_full_icon`, `web_rating_highlight_selected_only`.

**Children.** No.

---

## progress

**Purpose.** Mantine `Progress` — a single progress bar.

**Administrators.** Show completion (e.g. survey progress). Set the `value` (0–100), colour, and striped/animated style.

**Developers.** Renders `<Progress value>`.

**Distinctive fields.** `value`, `web_progress_striped`, `web_progress_animated`, `web_progress_transition_duration`.

**Children.** No.

---

## progress-root

**Purpose.** Mantine `Progress.Root` — a container for **multiple** progress sections (a segmented bar).

**Administrators.** Use when one bar must show several coloured segments. Add `progress-section` children.

**Developers.** Renders `<Progress.Root>`; children are `progress-section`. `radius` rounds the bar on both platforms (web `radius`, mobile `borderRadius`).

**Distinctive fields.** `web_progress_auto_contrast`, `size`, `radius` (web + mobile).

**Children.** Yes (`progress-section`).

---

## progress-section

**Purpose.** Mantine `Progress.Section` — one coloured segment inside a `progress-root`.

**Administrators.** Place inside `progress-root`. Set this segment's `value`, colour, and optional tooltip.

**Developers.** Renders `<Progress.Section value>`.

**Distinctive fields.** `value`, `label`, `web_progress_striped`, `web_progress_animated`, `tooltip_label` / `web_tooltip_position`.

**Children.** No.

---

## entry-table

**Purpose.** The built-in admin CRUD grid over a form's records (renamed from `show-user-input` in core v0.1.33, migration `Version20260710093048`): renders previously submitted entries from a data table as a searchable/sortable table with optional add / edit / delete actions and CSV export.

**Administrators.** Drop it on a page to show back what people have submitted. Point `data_table` at the form's table. By default each column header shows the data column's curated **display name** (so renaming a form input or curating a column label updates the header automatically). Use **Column mapping** to pick which columns appear (`fields_map`, ordered `field_key` list) and give a chosen column its own **header label** per language (a text of that column, `fields_map.<field_key>`) to override a specific header. Optionally show an auto-styled heading above the list (`title`) and customise the empty-state message (`empty_text`, default "No entries found."). Two switches control *whose* data is shown and *what* can be deleted:

- **Own Entries Only** (`own_entries_only`, default on) — each user sees only their **own** submissions. Turn it **off** to show **all** users' entries (only do this where viewing everyone's data is allowed; it is still subject to data-access permissions).
- **Delete** (`delete_entry`, default on) — shows a per-row delete button. A user may always delete **their own** record; deleting **another user's** record additionally requires the table's delete data-access permission. The confirmation dialog copy is set by the translatable `delete_modal_title` / `delete_modal_body`.

Optional table behaviour: search (`dt_searching`), sorting (`dt_sortable` + `dt_default_order_column` / `dt_default_order_dir`), pagination (`dt_paginate`), the row-count footer (`dt_info`), a CSV export button (`csv_export`), and a leading timestamp column (`show_timestamp`).

**CMS-in-CMS controls.** Two optional URL fields turn the table into an admin CRUD list:

- **Add new URL** (`add_url`) — when set, an "Add new" button is shown above the table linking to a create form (typically a page with `open_in_modal` on web, so it opens as an overlay; mobile opens the page via the normal modal/route rule).
- **Edit URL** (`edit_url`) — a URL **template** (e.g. `/cms/team/{record_id}`). When set, each row the user may edit (`_can_edit !== false`) gets an edit action; the single-brace `{record_id}` placeholder is substituted client-side with that row's id at click time (it is **not** a `{{…}}` backend interpolation token). The CMS-in-CMS wizard points it at the record edit page (an `entry-record-form` / `form-record` in edit mode). Web uses a pencil ActionIcon; mobile uses an Edit button that calls `navigateToPage`.

**Developers.** Web renders as a Mantine Table (`EntryTableStyle.tsx`); **mobile renders the entries as a list of cards** (`components/styles/forms/EntryTable.tsx`, theme-aware via `useAppColors`) — the desktop-only DataTable options (`dt_*`, `web_table_*`) and CSV export are intentionally ignored on mobile, while `title`, `empty_text`, `add_url`, `edit_url`, and delete honour the same server flags on both platforms. Rows come from the configured data table; when `own_entries_only = 1` the query is scoped to the current user. **Header/cell keying (v2, issue #56):** the section payload carries `entries` keyed by the immutable `field_key` plus a `field_labels` map (`field_key => display_name`); the renderer defaults headers to `field_labels[field_key]` (falling back to the key) and reads each cell by `field_key`, so a rename only moves the label. **`fields_map`** (a property, `translatable = 0`) is an ordered JSON array of `field_key` values selecting visible columns. The header label of a column is the text `fields_map.<field_key>` of the section in each language (the items are plain values, so the server serves the resolved labels in the section's `field_labels` map, over the column's display name; an empty label means the display name; there is no `fields_map_labels` field any more, migration `Version20261209182708`). A bundle names the columns by input name in `fields_map` and in the keys of the header texts; the import rewrites both to the resolved `field_key` values (`EntryTablePortability`). Standard projection columns (`record_id`, `entry_date`, …) are not in `field_labels` and render under their own key. **Per-row action flags:** the own-vs-permission rules are **centralised** in `DataAccessSecurityService` (`canDeleteOwnedRecord()` / `canUpdateOwnedRecord()`) so the display checks (`SectionUtilityService` computing `_can_delete` / `_can_edit` per row) and the enforcement checks (`FormController::deleteForm` / `updateForm`) stay in lockstep: own record → always deletable/editable; another user's record → only with the data table's `delete` / `update` bit on a shared (`own_entries_only` off) section. The shared contract is `IEntryTableStyle` / `IEntryTableEntry` in `@tpfwb/shared` (`src/types/styles/forms.ts`); the frontend imports those types directly (no local duplicate).

**Distinctive fields.** `title` (optional heading, content), `empty_text` (empty-state message, content), `data_table` (numeric `data_tables.id` at runtime; bundle exports use portable `@section:<owner>` tokens), `fields_map` (ordered column catalog of immutable `field_key` values, property; the header label of a column is the text `fields_map.<field_key>`), `own_entries_only`, `show_timestamp`, `show_language_preview` (web: a language selector above the grid that reloads the translatable column values in the chosen language), `delete_entry`, `csv_export` (web), `add_url` ("Add new" link), `edit_url` (per-row edit template with `{record_id}`), `dt_sortable`, `dt_searching`, `dt_paginate`, `dt_info`, `dt_default_order_column`, `dt_default_order_dir`, `delete_modal_title` / `delete_modal_body` (translatable), and the Mantine Table props `web_table_striped`, `web_table_highlight_on_hover`, `web_table_with_table_border`, `web_table_with_column_borders`, `web_table_with_row_borders`, `web_table_sticky_header`, `web_table_caption_side`.

**Children.** No.

---

## data-view

**Purpose.** A **read-only** list of the records of a data table for **public or signed-in visitors**: a table, cards, or **a layout you compose from sections** (blog cards, an event wall, a contact directory, quotes), with search, sort, filters and paging — or **one record** from the page address (a news article page). It never writes, whoever the visitor is.

**Administrators.** Choose **What to show**: *A list* (many records) or *One record* (the entry named in the page address). Point **Data table** at the table and **choose the columns** the visitors may see; a public view always needs explicit columns, and a column you do not choose never leaves the server. For one record, set **Record from address** (`load_record_from`, for example `record_id` on `/news/{record_id}`) and **Text when not found**. For a list, add **filter controls**, a **fixed filter**, optional **Allow CSV export**, **Show language preview** and **Text length** (0 = complete). **Own entries only** is off by default.

**Compose the record yourself (`custom` layout).** Set **Layout** to *Custom* and place sections **inside the view**: they are the layout of **one record** (a card, a title, a badge, an image, a button), and the server draws them once for every record on the page. Write the column names in double braces — `{{title}}`, `{{event_date}}`, `{{record_id}}`, and `{{_status_label}}` for the translated label of a choice — and the view shows the value of each record there. Only columns you chose (plus `record_id` and `entry_date`) can be used; a form, an entry list or another data view inside the view is left out. **Record container classes** (`list_row_css`, for example `grid grid-cols-1 md:grid-cols-3 gap-6`) style the element that holds the records on the web; the phone stacks them. A view set to *Custom* without sections shows cards. Keep **Records per page** small for a rich layout (6 to 12): every record carries its drawn sections.

**Developers.** Same foundation as `entry-form-list` (`FormListConfigReader`, `FormListStateService`, the query engine, the `list_state` payload and `GET /lists/{id}/state`) with every write capability removed on the server: no create/edit/delete, no quick actions, no history, `mode=edit` and `mode=create` refused. Private columns are projected out in the query, not hidden by the renderer; an uploaded file is described without any path and delivered only through the file endpoint, which keeps its own access rules. Person-identifying row fields (`user_name`, `user_code`, `id_users`) cannot be columns, controls or sorts. Detail links come from `detail_url`.

**Row template (layout `custom`).** The sections inside the view are the template of one record. `SectionTreeProcessor::renderRowTemplate()` processes them once per record with the record's values as interpolation data, exactly like the clones of an `entry-list` (translations, conditions that do not read the row, classes), and `FormListStateService` returns the result as `rows[].sections` of the list state, with `list.has_template` and `list.row_css`. The page payload itself carries **no children** for a data view (`FormListPageStateService::decorate` strips them), so a visitor receives each record's drawn sections once, in the state, and a visitor can never read a column the view did not project. Tokens are the input names of a form-owned table (`FormRecordReader::remapEntriesToInputNames`) plus `record_id`, `entry_date`, `_index` and `_<field>_label` (`OptionLabelHydrator`); a file column is not a token (its download link is the column). The styles in `StyleNames::ROW_TEMPLATE_EXCLUDED_STYLE_NAMES` (`form-record`, `form-log`, `entry-record-form`, `entry-form-list`, `data-view`) are left out of the template when it is drawn. Limits: a condition cannot read a value of the row, `{{route.*}}` is not available inside the template, and the size of the state grows with the complexity of the template times `page_size`. `list_layout = custom` is refused on an `entry-form-list` (its child is its form).

**Distinctive fields.** `view_mode` (`list` / `record`, default `list`), `load_record_from` (record mode; route parameter name, default `record_id`), `label_not_found` (translatable), `list_key`, `data_table`, `list_layout` (`table`, `cards`, `custom`; forced `custom` in record mode), `list_row_css` (web only, used by `custom`; plain class names, at most 300 characters), `page_size`, `list_columns`, `list_sort`, `list_controls`, `list_fixed_filter`, `own_entries_only` (`0` default), `detail_url`, `allow_export`, `label_export`, `show_language_preview`, `text_length`, `label_empty`, `label_search` (translatable, the same fallback), plus `title` and `spacing`. In record mode export and language preview are off and texts are always complete. The words inside the structured properties are texts of the section: the header of a column is `list_columns.<field>`, the label of a control `list_controls.<id>` and the label of one of its choices `list_controls.<id>.option.<value>` (see [Structured properties and their texts](./_conventions.md#structured-properties-and-their-texts)); a column or control without an id is refused on save.

**Children.** Yes: with the layout `custom` (and in record mode) the sections inside the view are the template of one record. With `table` or `cards` they are ignored.

---

## Related references

- [_conventions.md](./_conventions.md) — common fields and Mantine prop conventions.
- [../api/22-form-lists.md](../api/22-form-lists.md) — list state, quick action and history endpoints.
- [composite.md](./composite.md) — `entry-list` / `entry-record` that display saved form data.
- [index.md](./index.md) — full style catalog.
