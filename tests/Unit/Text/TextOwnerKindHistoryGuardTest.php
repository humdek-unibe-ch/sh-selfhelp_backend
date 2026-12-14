<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Text;

use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\Kind\GlobalValuesRevisionAdapter;
use App\Service\Revision\Kind\NavigationItemRevisionAdapter;
use App\Service\Revision\Kind\NavigationSettingsRevisionAdapter;
use App\Service\Revision\Kind\PageRevisionAdapter;
use App\Service\Revision\Kind\SystemTextsRevisionAdapter;
use App\Service\Text\TextStore;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Every text change is in a history (D241, F646): each owner kind of the text store names the journal kind that records
 * its texts, or a written reason why it has none here. A new `TextStore::OWNER_*` constant without either fails.
 */
final class TextOwnerKindHistoryGuardTest extends TestCase
{
    /**
     * The journal kind that records the texts of each owner kind.
     *
     * @var array<string, string>
     */
    private const JOURNAL_OF = [
        'section' => PageRevisionAdapter::KIND,
        'page' => PageRevisionAdapter::KIND,
        'navigation_item' => NavigationItemRevisionAdapter::KIND,
        'navigation_settings' => NavigationSettingsRevisionAdapter::KIND,
        'action' => ActionRevisionAdapter::KIND,
        'asset' => AssetRevisionAdapter::KIND,
        'global' => GlobalValuesRevisionAdapter::KIND,
        'system' => SystemTextsRevisionAdapter::KIND,
    ];

    /**
     * Owner kinds whose history is kept elsewhere, with the reason.
     *
     * @var array<string, string>
     */
    private const EXEMPT = [
        'res:' => 'Plugin items: each plugin records them through PluginRevisionJournalInterface (plugins.md)',
    ];

    public function testEveryTextOwnerKindHasAJournalKindOrAWrittenExemption(): void
    {
        $ownerKinds = [];
        foreach ((new ReflectionClass(TextStore::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'OWNER_') && is_string($value)) {
                $ownerKinds[] = $value;
            }
        }
        $named = array_merge(array_keys(self::JOURNAL_OF), array_keys(self::EXEMPT));

        $unnamed = array_values(array_diff($ownerKinds, $named));
        $unknown = array_values(array_diff($named, $ownerKinds));
        self::assertSame(
            [[], []],
            [$unnamed, $unknown],
            sprintf(
                'Owner kinds without a journal kind or exemption: [%s]; named but no TextStore::OWNER_* value: [%s]. '
                . 'Add the new owner kind to JOURNAL_OF with its journal kind, or to EXEMPT with the reason.',
                implode(', ', $unnamed),
                implode(', ', $unknown),
            ),
        );
    }

    public function testEveryNamedJournalKindHasAnAdapter(): void
    {
        $adapterKinds = [];
        foreach (glob(dirname(__DIR__, 3) . '/src/Service/Revision/Kind/*RevisionAdapter.php') ?: [] as $file) {
            $class = 'App\\Service\\Revision\\Kind\\' . basename($file, '.php');
            if (class_exists($class) && (new ReflectionClass($class))->hasConstant('KIND')) {
                $adapterKinds[] = (new ReflectionClass($class))->getConstant('KIND');
            }
        }

        foreach (self::JOURNAL_OF as $ownerKind => $journalKind) {
            self::assertContains($journalKind, $adapterKinds, sprintf('The journal kind "%s" of the owner kind "%s" has no adapter.', $journalKind, $ownerKind));
        }
        self::assertSame('system_texts', SystemTextsRevisionAdapter::KIND);
    }
}
