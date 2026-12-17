<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Bundle;

use App\Entity\Action;
use App\Entity\Asset;
use App\Entity\DataTable;
use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\Role;
use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Action\ActionKeyService;
use App\Service\CMS\Admin\ActionBundleReferences;
use App\Service\CMS\Admin\ActionBundleService;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminActionService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Service\CMS\DataTableService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use App\Util\ActionConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The action bundle (`tpfwb/action-bundle` 3.0, F510, P2-A8).
 *
 * An export names the trigger table, the groups and the attachments of an action by reference (`@table:`, `@group:`,
 * `@asset:`) and carries its texts by key and locale. An import creates new actions through the path of a normal
 * creation: the same checks, the same texts, the same grants for the creator, the same journal. It is all or nothing,
 * and a problem of the bundle lists every reference nobody can resolve before anything is written.
 *
 * The route rights (`admin.action.read` for the export, `admin.action.create` for the import, 401 for a guest) are
 * asked in `AdminActionControllerTest`. The data is qa_-prefixed; DAMA rolls every test back.
 */
#[Group('integration')]
#[Group('security')]
final class ActionBundleTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const TABLE = 'qa_ab_table';
    private const BLOCK = 'qaabblock000001';
    private const MAIL = 'qaabmailjob0001';
    private const TASK = 'qaabtaskjob0001';
    private const GERMAN = 'Willkommen im Programm';
    private const ENGLISH = 'Welcome to the programme';
    private const GROUP = 'qa_ab_group';

    // -- the export ----------------------------------------------------------------------------------------------------

    #[TestDox('An action with a German subject, a trigger table, a group and an attachment exports as an action bundle with references and texts')]
    public function testAnActionExportsAsAnActionBundleWithReferencesAndTexts(): void
    {
        $world = $this->sourceAction();

        $bundle = $this->export([$world['id']]);

        self::assertSame('tpfwb/action-bundle', $bundle['format']);
        self::assertSame(BundleEnvelope::FORMAT_ACTION, $bundle['format']);
        self::assertSame('3.0', $bundle['version']);
        self::assertNotSame('', self::asString($bundle['exported_at']));
        self::assertNotSame('', self::asString($bundle['core_version']));

        $entry = self::asArray(self::asList($bundle['actions'])[0]);
        self::assertSame('qa_ab_welcome', $entry['name']);
        self::assertSame(LookupService::ACTION_TRIGGER_TYPES_FINISHED, $entry['trigger']);
        self::assertSame('@table:' . self::TABLE, $entry['table'], 'The trigger table travels by name.');
        self::assertArrayNotHasKey('trigger_config', $entry, 'A record trigger has no settings of its own.');
        self::assertSame(['@group:' . self::GROUP], self::jsonGet($entry, 'config', 'blocks', 0, 'jobs', 1, 'job_add_remove_groups'), 'The group of a task job travels by name.');
        self::assertSame(['@asset:' . $world['uuid']], self::jsonGet($entry, 'config', 'blocks', 0, 'jobs', 0, 'notification', 'attachments'), 'The attachment travels by the uuid of its asset.');

        $subjectKey = ActionKeyService::textKey(self::BLOCK, self::MAIL, null, 'subject');
        self::assertSame($subjectKey, self::jsonGet($entry, 'config', 'blocks', 0, 'jobs', 0, 'notification', 'subject'), 'The config holds the key of the text, not the text.');
        self::assertSame(['de-CH' => self::GERMAN, 'en-GB' => self::ENGLISH], self::jsonGet($entry, 'texts', $subjectKey), 'The texts travel by key and locale.');

        $json = (string) json_encode($bundle, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('id_data_tables', $json, 'No number of this install is in the bundle.');
        self::assertStringNotContainsString('"job_add_remove_groups":[' . $world['group'] . ']', $json);
    }

    #[TestDox('A trigger that listens to a group travels with the name of the group and has no table')]
    public function testAGroupTriggerTravelsWithTheNameOfItsGroup(): void
    {
        $groupId = (int) (new GroupFactory($this->em))->createGroup('qa_ab_trigger_group')->getId();
        $created = $this->asAdmin()->createAction([
            'name' => 'qa_ab_joined',
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_GROUP_JOINED),
            'trigger_config' => ['group_ids' => [$groupId]],
            'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::MAIL)])]),
            'translations' => $this->translations(),
        ]);

        $bundle = $this->export([self::coerceInt($created['id'])]);
        $entry = self::asArray(self::asList($bundle['actions'])[0]);

        self::assertSame(LookupService::ACTION_TRIGGER_TYPES_GROUP_JOINED, $entry['trigger']);
        self::assertArrayNotHasKey('table', $entry, 'A group trigger listens to no table.');
        self::assertSame(['group_ids' => ['@group:qa_ab_trigger_group']], $entry['trigger_config']);

        $result = $this->import($bundle);
        $newId = self::coerceInt(self::asArray(self::asList($result['actions'])[0])['id']);
        self::assertNotSame(self::coerceInt($created['id']), $newId);
        $row = $this->db()->fetchAssociative('SELECT id_data_tables, trigger_config FROM actions WHERE id = :id', ['id' => $newId]);
        self::assertIsArray($row);
        self::assertNull($row['id_data_tables']);
        self::assertSame(['group_ids' => [$groupId]], $this->json($row['trigger_config']), 'The name of the group became its id here.');
    }

    #[TestDox('Every place of an action that names a group, table or asset of the install becomes a reference and comes back as the value that place holds')]
    public function testEverySlotThatNamesAThingOfTheInstallBecomesAReferenceAndComesBack(): void
    {
        $references = $this->service(ActionBundleReferences::class);
        $groupId = (int) (new GroupFactory($this->em))->createGroup('qa_ab_slot_group')->getId();
        $tableId = $this->tableId('qa_ab_slot_table');
        $uuid = $this->asset('qa-ab-slot.pdf');
        $url = AssetStorageService::URL_PREFIX . $uuid;
        $group = '@group:qa_ab_slot_group';
        $table = '@table:qa_ab_slot_table';

        $source = $this->slotConfig($groupId, $tableId, 'qa_ab_slot_group', [$groupId, 'qa_ab_slot_group', 'qa_ab_no_such_group'], (string) $tableId, $url);
        $portable = $references->toPortable('qa_ab_slots', ['group_ids' => [$groupId]], $source);

        self::assertSame(['group_ids' => [$group]], $portable['trigger_config'], 'A trigger names its groups.');
        self::assertSame(
            $this->slotConfig($group, $table, $group, [$group, $group, 'qa_ab_no_such_group'], $table, '@asset:' . $uuid),
            $portable['config'],
            'Stop rules, target groups, the groups of a task job, the form of a reminder and the attachments of a job and of its reminder; a value that names nothing here and a blank stay.',
        );

        $errors = [];
        $back = $references->resolve($portable['trigger_config'], $portable['config'], 'actions[0]', $errors);
        self::assertSame([], $errors);
        self::assertSame(['group_ids' => [$groupId]], $back['trigger_config']);
        self::assertSame(
            $this->slotConfig($groupId, $tableId, 'qa_ab_slot_group', ['qa_ab_slot_group', 'qa_ab_slot_group', 'qa_ab_no_such_group'], (string) $tableId, $url),
            $back['config'],
            'Each place gets the form it holds: an id, a name (a task job as the editor stores it), the id of a table as a string, the delivery URL.',
        );

        $errors = [];
        $references->resolve(null, ['stop_rules' => [['kind' => 'group_left', 'group_id' => '@group:qa_ab_gone']]], 'actions[2]', $errors);
        self::assertSame(['actions[2].config.stop_rules[0].group_id'], array_column($errors, 'path'), 'A reference nobody can resolve is reported where it stands.');
        self::assertSame([BundleEnvelope::CODE_REFERENCE], array_column($errors, 'code'));
    }

    #[TestDox('The ids of an export are whole numbers separated by commas, at most one hundred')]
    public function testTheIdsOfAnExportAreWholeNumbersSeparatedByCommas(): void
    {
        $service = $this->service(ActionBundleService::class);

        self::assertSame([3, 1, 2], $service->idsOf('3, 1,2,3'));

        foreach ([null, '', ' ', 'a', '1,,2', '0', '-1', '1.5', ['1'], implode(',', range(1, ActionBundleService::MAX_ACTIONS + 1))] as $bad) {
            $this->refusal(static fn () => $service->idsOf($bad), 400, 'idsOf ' . json_encode($bad));
        }
    }

    #[TestDox('An export of an action that does not exist answers 404 and one of a table that belongs to a form answers 400')]
    public function testAnExportRefusesAMissingActionAndATableOfAForm(): void
    {
        $this->refusal(fn () => $this->export([2147483000]), 404, 'An action that does not exist');

        // A form's table is named by the id of the form: no other install knows that name.
        $created = $this->asAdmin()->createAction([
            'name' => 'qa_ab_of_a_form',
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_FINISHED),
            'id_data_tables' => $this->tableId('90817'),
            'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::MAIL)])]),
            'translations' => $this->translations(),
        ]);

        try {
            $this->export([self::coerceInt($created['id'])]);
            self::fail('The action of a form table must not be exported.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('bad_request', $e->getMessage());
            self::assertStringContainsString('belongs to a form', $e->displayText());
            self::assertStringContainsString('qa_ab_of_a_form', $e->displayText(), 'The refusal names the action.');
        }
    }

    #[TestDox('An action whose trigger names a form table exports @form:<keyword>/<section name> and imports onto that table')]
    public function testFormTableTravels(): void
    {
        $pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $page = $pages->createPage('qa_form_page', true);
        $section = $pages->createSection('qa_form');
        $pages->linkSectionToPage($page, $section);
        $table = $this->service(DataTableService::class)->createDataTableForFormSection($section);
        self::assertInstanceOf(DataTable::class, $table);

        $created = $this->asAdmin()->createAction([
            'name' => 'qa_ab_form_travel',
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_FINISHED),
            'id_data_tables' => (int) $table->getId(),
            'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::MAIL)])]),
            'translations' => $this->translations(),
        ]);
        $id = self::coerceInt($created['id']);

        $bundle = $this->export([$id]);
        $entry = self::asArray(self::asList($bundle['actions'] ?? null)[0] ?? null);
        self::assertSame('@form:qa_form_page/qa_form', $entry['table'] ?? null);

        $this->asAdmin()->deleteAction($id);

        $imported = $this->import($bundle);
        $actions = self::asList($imported['actions'] ?? null);
        self::assertNotSame([], $actions);
        $newId = self::asInt(self::asArray($actions[0])['id'] ?? null);
        $action = $this->em->find(Action::class, $newId);
        self::assertInstanceOf(Action::class, $action);
        self::assertSame((int) $table->getId(), (int) $action->getDataTable()?->getId());
    }

    #[TestDox('A mixed export selection checks the view grant on every action: one hidden action refuses the whole export')]
    public function testAMixedExportSelectionChecksTheViewGrantOnEveryAction(): void
    {
        $visible = $this->sourceAction('qa_ab_visible', 'qa_ab_group_visible');
        $hidden = $this->sourceAction('qa_ab_hidden', 'qa_ab_group_hidden');
        $viewer = $this->persona('ab.viewer', ['admin.action.read']);
        $this->grants()->grantActionAccess($viewer['role'], $visible['id'], DataAccessSecurityService::PERMISSION_READ);
        $viewerId = (int) $viewer['user']->getId();
        $this->em->clear();

        $bundle = $this->export([$visible['id']], $viewerId);
        self::assertCount(1, self::asList($bundle['actions']), 'The action the caller may read exports.');

        $this->refusal(fn () => $this->export([$visible['id'], $hidden['id']], $viewerId), 403, 'One action without a grant');
        $this->refusal(fn () => $this->export([$hidden['id']], $viewerId), 403, 'The action without a grant alone');
    }

    // -- the import ------------------------------------------------------------------------------------------------------

    #[TestDox('The bundle imports as a new action whose German subject renders in a planned job')]
    public function testTheBundleImportsAsANewActionWhoseGermanSubjectRendersInAPlannedJob(): void
    {
        $world = $this->sourceAction();
        $bundle = $this->export([$world['id']]);
        $before = $this->counts();

        $result = $this->import($bundle);

        self::assertSame(1, $result['imported']);
        self::assertSame([], $result['warnings']);
        $created = self::asArray(self::asList($result['actions'])[0]);
        $newId = self::coerceInt($created['id']);
        self::assertNotSame($world['id'], $newId, 'An import makes a new action.');
        self::assertSame('qa_ab_welcome', $created['name']);

        $after = $this->counts();
        self::assertSame($before['actions'] + 1, $after['actions']);
        self::assertSame($before['texts'] + 4, $after['texts'], 'The subject and the body in two languages.');
        self::assertSame($before['revisions'] + 1, $after['revisions'], 'The first version of the action is written.');
        self::assertSame($before['transactions'] + 1, $after['transactions'], 'The creation is logged.');
        self::assertSame($this->textsOf($world['id']), $this->textsOf($newId), 'The new action has the texts of the old one.');
        self::assertSame(
            $this->json($this->db()->fetchOne('SELECT config FROM actions WHERE id = :id', ['id' => $world['id']])),
            $this->json($this->db()->fetchOne('SELECT config FROM actions WHERE id = :id', ['id' => $newId])),
            'The references resolved to what they named.',
        );

        // The German subject renders in a job planned for a German participant, the English one for an English participant.
        $german = $this->participantSpeaking('ab.german', 'de-CH');
        $english = $this->participantSpeaking('ab.english', 'en-GB');
        $this->saveRecord($german, [], self::TABLE);
        $this->saveRecord($english, [], self::TABLE);
        self::assertSame(self::GERMAN, $this->subjectOf($newId, $german));
        self::assertSame(self::ENGLISH, $this->subjectOf($newId, $english));
        self::assertSame(self::GERMAN, $this->subjectOf($world['id'], $german), 'The original plans the same.');
    }

    #[TestDox('References resolve by name on the install that imports: the table, the group and the asset of the bundle need not have the ids of the source')]
    public function testReferencesResolveByNameOnTheInstallThatImports(): void
    {
        $world = $this->sourceAction();
        (new GroupFactory($this->em))->createGroup('qa_ab_second_group');
        $otherTable = $this->tableId('qa_ab_second_table');
        $otherUuid = $this->asset('qa-ab-second.pdf');
        $bundle = $this->rewrite($this->export([$world['id']]), [
            '@table:' . self::TABLE => '@table:qa_ab_second_table',
            '@group:' . self::GROUP => '@group:qa_ab_second_group',
            '@asset:' . $world['uuid'] => '@asset:' . $otherUuid,
        ]);

        $result = $this->import($bundle);

        $newId = self::coerceInt(self::asArray(self::asList($result['actions'])[0])['id']);
        $row = $this->db()->fetchAssociative('SELECT id_data_tables, config FROM actions WHERE id = :id', ['id' => $newId]);
        self::assertIsArray($row);
        self::assertSame($otherTable, self::coerceInt($row['id_data_tables']), 'The table of the new action is the one of that name here.');
        $config = $this->json($row['config']);
        self::assertSame(['qa_ab_second_group'], self::jsonGet($config, 'blocks', 0, 'jobs', 1, 'job_add_remove_groups'), 'The group of this install, written as the editor writes it.');
        self::assertSame([AssetStorageService::URL_PREFIX . $otherUuid], self::jsonGet($config, 'blocks', 0, 'jobs', 0, 'notification', 'attachments'));
    }

    #[TestDox('A missing table, group and asset answer 400 bundle_reference, each listed with its place, and nothing is created')]
    public function testAMissingTableGroupAndAssetAnswerBundleReferenceAndCreateNothing(): void
    {
        $world = $this->sourceAction();
        $bundle = $this->rewrite($this->export([$world['id']]), [
            '@table:' . self::TABLE => '@table:qa_ab_missing_table',
            '@group:' . self::GROUP => '@group:qa_ab_missing_group',
            '@asset:' . $world['uuid'] => '@asset:00000000-0000-4000-8000-000000000000',
        ]);
        $before = $this->counts();

        $data = $this->refusal(fn () => $this->import($bundle), 400, BundleEnvelope::CODE_REFERENCE);

        self::assertSame(BundleEnvelope::CODE_REFERENCE, $data['code']);
        $errors = self::asList($data['errors']);
        $paths = array_map(static fn (mixed $error): string => self::asString(self::asArray($error)['path']), $errors);
        sort($paths);
        self::assertSame([
            'actions[0].config.blocks[0].jobs[0].notification.attachments[0]',
            'actions[0].config.blocks[0].jobs[1].job_add_remove_groups[0]',
            'actions[0].table',
        ], $paths, 'Every reference nobody can resolve is listed.');
        foreach ($errors as $error) {
            self::assertSame(BundleEnvelope::CODE_REFERENCE, self::asArray($error)['code']);
        }
        self::assertSame($before, $this->counts(), 'A refused bundle creates nothing.');
    }

    #[TestDox('A bundle of another format or version, no actions, or an action that is none answers 400 and creates nothing')]
    public function testABundleThatIsNoActionBundleIsRefusedBeforeAnythingIsCreated(): void
    {
        $world = $this->sourceAction();
        $bundle = $this->export([$world['id']]);
        $before = $this->counts();

        $data = $this->refusal(fn () => $this->import(['format' => BundleEnvelope::FORMAT_PAGE] + $bundle), 400, BundleEnvelope::CODE_FORMAT);
        self::assertSame(BundleEnvelope::FORMAT_ACTION, $data['expected']);
        self::assertSame(BundleEnvelope::FORMAT_PAGE, $data['received']);

        $data = $this->refusal(fn () => $this->import(['version' => '2.0'] + $bundle), 400, BundleEnvelope::CODE_VERSION);
        self::assertSame('3.0', $data['expected']);
        self::assertSame('2.0', $data['received']);

        $this->refusal(fn () => $this->import(['actions' => []] + $bundle), 400, BundleEnvelope::CODE_INVALID);

        $data = $this->refusal(
            fn () => $this->import(['actions' => [['name' => ' ', 'trigger' => 'no_such_trigger'], 'not an action']] + $bundle),
            400,
            BundleEnvelope::CODE_INVALID,
        );
        $paths = array_map(static fn (mixed $error): string => self::asString(self::asArray($error)['path']), self::asList($data['errors']));
        sort($paths);
        self::assertSame(['actions[0].name', 'actions[0].trigger', 'actions[1]'], $paths, 'Every problem is listed.');

        self::assertSame($before, $this->counts(), 'A refused bundle creates nothing.');
    }

    #[TestDox('A text in a locale this install does not have is left out with a warning and the rest imports')]
    public function testATextInAnUnknownLocaleIsLeftOutWithAWarning(): void
    {
        $world = $this->sourceAction();
        $subjectKey = ActionKeyService::textKey(self::BLOCK, self::MAIL, null, 'subject');
        $bundle = $this->rewrite($this->export([$world['id']]), [
            '"en-GB":"' . self::ENGLISH . '"' => '"en-GB":"' . self::ENGLISH . '","fr-FR":"Bienvenue"',
        ]);

        $result = $this->import($bundle);

        $warnings = self::asList($result['warnings']);
        self::assertCount(1, $warnings);
        $warning = self::asArray($warnings[0]);
        self::assertSame('unknown_locale', $warning['code']);
        self::assertSame('actions[0].texts.' . $subjectKey . '.fr-FR', $warning['path']);
        $newId = self::coerceInt(self::asArray(self::asList($result['actions'])[0])['id']);
        self::assertSame($this->textsOf($world['id']), $this->textsOf($newId), 'Every text of an installed locale came along.');
    }

    // -- who may import and what an import does for the creator ----------------------------------------------------------

    #[TestDox('A caller with the create permission but without read on the trigger table, or without update on a group of a task job, is refused and nothing is created')]
    public function testACallerWithoutReadOnTheTableOrUpdateOnATaskGroupIsRefused(): void
    {
        $world = $this->sourceAction();
        $tableId = $this->tableId(self::TABLE);
        $bundle = $this->export([$world['id']]);
        $withoutTable = $this->creator('ab.notable', null, [$world['group']]);
        $withoutGroup = $this->creator('ab.nogroup', $tableId);
        $this->em->clear();
        $before = $this->counts();

        $this->refusal(fn () => $this->import($bundle, $withoutTable['id']), 403, 'No read on the table the action listens to');
        $this->refusal(fn () => $this->import($bundle, $withoutGroup['id']), 403, 'No update on the group a task job changes');

        $this->em->clear();
        self::assertSame($before, $this->counts(), 'Nothing is created.');
    }

    #[TestDox('A refusal on the second action undoes the first one with its texts, the grants of the creator and the journal entries')]
    public function testARefusalOnTheSecondActionUndoesTheFirst(): void
    {
        $first = $this->sourceAction('qa_ab_first', 'qa_ab_group_one');
        $second = $this->sourceAction('qa_ab_second', 'qa_ab_group_two');
        $bundle = $this->export([$first['id'], $second['id']]);
        // The caller may update the group of the first action only: the first is created, the second is refused.
        $creator = $this->creator('ab.rollback', $this->tableId(self::TABLE), [$first['group']]);
        $this->em->clear();
        $before = $this->counts();

        $this->refusal(fn () => $this->import($bundle, $creator['id']), 403, 'The second action names a group the caller may not update');

        $this->em->clear();
        self::assertSame($before, $this->counts(), 'The first action, its texts, the grants of its creator, its versions and its log entry are gone.');

        // The same caller may import the first action alone.
        $result = $this->import($this->export([$first['id']]), $creator['id']);
        self::assertSame(1, $result['imported']);
        self::assertSame($before['actions'] + 1, $this->counts()['actions']);
    }

    #[TestDox('A successful import gives the creator the same rights on the new action as a normal creation')]
    public function testASuccessfulImportGrantsTheCreatorWhatANormalCreationGrants(): void
    {
        $world = $this->sourceAction();
        $tableId = $this->tableId(self::TABLE);
        $bundle = $this->export([$world['id']]);
        $importer = $this->creator('ab.importer', $tableId, [$world['group']]);
        $author = $this->creator('ab.author', $tableId, [$world['group']]);
        $this->em->clear();

        $result = $this->import($bundle, $importer['id']);
        $importedId = self::coerceInt(self::asArray(self::asList($result['actions'])[0])['id']);

        $this->actAs($author['id']);
        $normal = $this->service(AdminActionService::class)->createAction([
            'name' => 'qa_ab_normal',
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_FINISHED),
            'id_data_tables' => $tableId,
            'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::MAIL)])]),
            'translations' => $this->translations(),
        ]);
        $normalId = self::coerceInt($normal['id']);

        $expected = DataAccessSecurityService::PERMISSION_CREATE | DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE | DataAccessSecurityService::PERMISSION_DELETE;
        self::assertSame($expected, $this->grantBits($importer['role'], $importedId), 'The role of the importer has every right on what it imported.');
        self::assertSame($this->grantBits($author['role'], $normalId), $this->grantBits($importer['role'], $importedId), 'The same rights as a normal creation.');
        self::assertSame(0, $this->grantBits($author['role'], $importedId), 'A role that did not import gets nothing from it.');
        self::assertSame(1, self::coerceInt($this->db()->fetchOne(
            "SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id",
            ['id' => $importedId],
        )), 'The first version of the new action is written, as for a normal creation.');
    }

    // -- helpers ---------------------------------------------------------------------------------------------------------

    /**
     * An action of the QA table: one block with a mail (a German and an English subject and body, one attachment) and a
     * task job that adds the participant to a group.
     *
     * @return array{id: int, group: int, uuid: string}
     */
    private function sourceAction(string $name = 'qa_ab_welcome', string $group = self::GROUP, string $table = self::TABLE): array
    {
        $groupId = (int) (new GroupFactory($this->em))->createGroup($group)->getId();
        $uuid = $this->asset('qa-ab-' . $name . '.pdf');
        $mail = $this->keyedEmailJob(self::BLOCK, self::MAIL);
        $notification = self::asArray($mail[ActionConfig::NOTIFICATION]);
        $notification[ActionConfig::ATTACHMENTS] = [AssetStorageService::URL_PREFIX . $uuid];
        $mail[ActionConfig::NOTIFICATION] = $notification;
        // The editor stores the name of the group
        $task = $this->addGroupJob(self::TASK, []);
        $task[ActionConfig::JOB_ADD_REMOVE_GROUPS] = [$group];

        $created = $this->asAdmin()->createAction([
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId(LookupService::ACTION_TRIGGER_TYPES_FINISHED),
            'id_data_tables' => $this->tableId($table),
            'config' => $this->config([$this->block(self::BLOCK, [$mail, $task])]),
            'translations' => $this->translations(),
        ]);

        return ['id' => self::coerceInt($created['id']), 'group' => $groupId, 'uuid' => $uuid];
    }

    /**
     * A config with a value in every place that can name a group, a table or an asset (see {@see ActionBundleReferences}).
     *
     * @param list<int|string> $jobGroups
     * @return array<string, mixed>
     */
    private function slotConfig(int|string $groupIdSlot, int|string $tableIdSlot, string $groupNameSlot, array $jobGroups, string $reminderForm, string $attachment): array
    {
        return [
            'stop_rules' => [
                ['kind' => 'group_left', 'group_id' => $groupIdSlot],
                ['kind' => 'form_finished', 'data_table_id' => $tableIdSlot],
                ['kind' => 'date', 'at' => '2030-01-01T00:00:00Z'],
            ],
            'target_groups' => true,
            'selected_target_groups' => [$groupNameSlot],
            'blocks' => [[
                'key' => self::BLOCK,
                'jobs' => [[
                    'key' => self::MAIL,
                    'job_add_remove_groups' => $jobGroups,
                    'reminder_form_id' => $reminderForm,
                    'notification' => ['attachments' => [$attachment, '']],
                    'reminders' => [['key' => self::TASK, 'notification' => ['attachments' => [$attachment]]]],
                ]],
            ]],
        ];
    }

    /**
     * The subject and the body of the mail in German and in English.
     *
     * @return list<array{id_languages: int, translation_key: string, content: string}>
     */
    private function translations(): array
    {
        $subject = ActionKeyService::textKey(self::BLOCK, self::MAIL, null, 'subject');
        $body = ActionKeyService::textKey(self::BLOCK, self::MAIL, null, 'body');
        $german = $this->languageOf('de-CH');
        $english = $this->languageOf('en-GB');

        return [
            ['id_languages' => $german, 'translation_key' => $subject, 'content' => self::GERMAN],
            ['id_languages' => $english, 'translation_key' => $subject, 'content' => self::ENGLISH],
            ['id_languages' => $german, 'translation_key' => $body, 'content' => 'Schoen, dass Sie dabei sind'],
            ['id_languages' => $english, 'translation_key' => $body, 'content' => 'Good to have you with us'],
        ];
    }

    private function languageOf(string $locale): int
    {
        $language = $this->em->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Language::class, $language, 'The language ' . $locale . ' must be seeded.');

        return (int) $language->getId();
    }

    /** An asset row (the file is not needed: an action only names the asset), public because it has no groups. */
    private function asset(string $name): string
    {
        $type = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ASSET_TYPES,
            'lookupCode' => LookupService::ASSET_TYPES_ASSET,
        ]);
        self::assertInstanceOf(Lookup::class, $type);

        $uuid = $this->service(AssetStorageService::class)->generateUuid();
        $asset = new Asset(new \DateTimeImmutable('now'));
        $asset->setUuid($uuid);
        $asset->setAssetType($type);
        $asset->setName($name);
        $asset->setMimeType('application/pdf');
        $this->em->persist($asset);
        $this->em->flush();

        return $uuid;
    }

    /**
     * A staff person who may create actions, with read on the table and update on the groups given.
     *
     * @param list<int> $updatableGroups
     * @return array{id: int, role: Role}
     */
    private function creator(string $slug, ?int $readableTable, array $updatableGroups = []): array
    {
        $persona = $this->persona($slug, ['admin.action.create', 'admin.action.read', 'admin.action.update']);
        if ($readableTable !== null) {
            $this->grants()->grantDataTableAccess($persona['role'], $readableTable, DataAccessSecurityService::PERMISSION_READ);
        }
        foreach ($updatableGroups as $groupId) {
            $this->grants()->grantGroupAccess($persona['role'], $groupId, DataAccessSecurityService::PERMISSION_UPDATE);
        }

        return ['id' => (int) $persona['user']->getId(), 'role' => $persona['role']];
    }

    private function participantSpeaking(string $slug, string $locale): int
    {
        $user = $this->participant($slug);
        $language = $this->em->find(Language::class, $this->languageOf($locale));
        self::assertInstanceOf(Language::class, $language);
        $user->setLanguage($language);
        $this->em->flush();

        return (int) $user->getId();
    }

    /** The subject of the mail job planned for the participant. */
    private function subjectOf(int $actionId, int $userId): string
    {
        foreach ($this->jobRows($actionId) as $row) {
            if (self::coerceInt($row['id_users']) !== $userId) {
                continue;
            }
            $email = $this->json($row['config'])['email'] ?? null;
            if (is_array($email)) {
                return self::asString($email['subject'] ?? null);
            }
        }

        self::fail('The participant has no mail job of the action ' . $actionId . '.');
    }

    /**
     * The texts of an action: "<key>|<language id>" => text.
     *
     * @return array<string, string>
     */
    private function textsOf(int $actionId): array
    {
        $texts = [];
        foreach ($this->db()->fetchAllAssociative(
            "SELECT text_key, id_languages, content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . " AND owner_id = :id ORDER BY text_key, id_languages",
            ['id' => $actionId],
        ) as $row) {
            $texts[self::coerceString($row['text_key']) . '|' . self::coerceString($row['id_languages'])] = self::coerceString($row['content']);
        }

        return $texts;
    }

    /** The rights a role holds on one action (the bits of its grant, 0 without one). */
    private function grantBits(Role $role, int $actionId): int
    {
        return self::coerceInt($this->db()->fetchOne(
            "SELECT COALESCE(MAX(rda.crud_permissions), 0) FROM role_data_access rda JOIN lookups l ON l.id = rda.id_resource_types
              WHERE rda.id_roles = :role AND l.lookup_code = 'action' AND rda.resource_id = :id",
            ['role' => (int) $role->getId(), 'id' => $actionId],
        ));
    }

    /**
     * What an import and its refusal must leave as it was.
     *
     * @return array{actions: int, texts: int, grants: int, revisions: int, transactions: int}
     */
    private function counts(): array
    {
        $count = fn (string $sql): int => self::coerceInt($this->db()->fetchOne($sql));

        return [
            'actions' => $count('SELECT COUNT(*) FROM actions'),
            'texts' => $count("SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . ""),
            'grants' => $count("SELECT COUNT(*) FROM role_data_access rda JOIN lookups l ON l.id = rda.id_resource_types WHERE l.lookup_code = 'action'"),
            'revisions' => $count("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . ""),
            'transactions' => $count("SELECT COUNT(*) FROM transactions WHERE table_name = 'actions'"),
        ];
    }

    /**
     * The export of actions, as the caller (qa.admin when none is given).
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function export(array $ids, ?int $callerId = null): array
    {
        $this->actAs($callerId ?? $this->admin());

        return $this->service(ActionBundleService::class)->export($ids);
    }

    /**
     * The import of a bundle, as the caller (qa.admin when none is given).
     *
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function import(array $bundle, ?int $callerId = null): array
    {
        $this->actAs($callerId ?? $this->admin());

        return $this->service(ActionBundleService::class)->import($bundle);
    }

    /**
     * The bundle with some of its text replaced: a way to move it to an install where the table, the group and the
     * asset have other names (or none).
     *
     * @param array<string, mixed> $bundle
     * @param array<string, string> $replace
     * @return array<string, mixed>
     */
    private function rewrite(array $bundle, array $replace): array
    {
        return self::asArray(json_decode(strtr(json_encode($bundle, JSON_THROW_ON_ERROR), $replace), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Run something that must be refused with the status and the code (the message of the refusal) given.
     *
     * @return array<string, mixed> the data of the refusal
     */
    private function refusal(callable $attempt, int $status, string $message): array
    {
        try {
            $attempt();
        } catch (ServiceException $e) {
            self::assertSame($status, $e->getCode(), $message . ' (' . $e->getMessage() . ')');
            if (in_array($e->getMessage(), [BundleEnvelope::CODE_REFERENCE, BundleEnvelope::CODE_INVALID, BundleEnvelope::CODE_FORMAT, BundleEnvelope::CODE_VERSION], true)) {
                self::assertSame($message, $e->getMessage());
            }

            return $e->getData() ?? [];
        }

        self::fail($message . ': nothing was refused');
    }
}
