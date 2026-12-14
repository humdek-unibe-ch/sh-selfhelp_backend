<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Repository\StyleRepository;
use App\Tests\Support\QaKernelTestCase;

/**
 * Integration coverage for the CMS field-scope contract (mobile rendering plan,
 * section 6.4). The backend is the single source of truth for field scope:
 * {@see StyleRepository::deriveFieldScope()} classifies every field by its two
 * independent dimensions — translatability (`translatable`) and platform prefix — and
 * {@see StyleRepository::findAllStylesWithFields()} emits a `scope` per field so
 * the CMS groups by it instead of re-deriving from the field name or its translatability.
 *
 * Proves:
 *   - translatable fields (translatable=1) are always `content`, even when prefixed;
 *   - property fields (translatable=0) split into common/web/mobile by prefix,
 *     matching only at the start of the name (no `shared` scope: the redundant
 *     `shared_` prefix was retired in Version20260622165615, so cross-platform
 *     presentation is plain `common`, incl. the reserved shared_height/width/icon);
 *   - every field in the established catalog emits a valid scope equal to the
 *     central derivation for its (name, translatable) pair;
 *   - the catalog actually contains content, common and web fields
 *     (representative coverage of the non-mobile buckets present today).
 */
final class StyleFieldScopeTest extends QaKernelTestCase
{
    /** @var list<string> */
    private const VALID_SCOPES = ['content', 'common', 'web', 'mobile'];

    public function testDeriveFieldScopeClassifiesBothDimensions(): void
    {
        // Dimension 1 — translatable content (translatable=1) is always content,
        // regardless of any platform prefix on the name.
        self::assertSame('content', StyleRepository::deriveFieldScope('label', true));
        self::assertSame('content', StyleRepository::deriveFieldScope('title', true));
        self::assertSame('content', StyleRepository::deriveFieldScope('text', true));
        self::assertSame('content', StyleRepository::deriveFieldScope('placeholder', true));
        self::assertSame('content', StyleRepository::deriveFieldScope('web_html', true));

        // Dimension 2 — property fields (translatable=0) split by prefix.
        // unprefixed behavior/data property -> common
        self::assertSame('common', StyleRepository::deriveFieldScope('is_required', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('value', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('name', false));
        // unprefixed cross-platform presentation -> common (the redundant shared_
        // prefix was retired in Version20260622165615: no prefix = both platforms)
        self::assertSame('common', StyleRepository::deriveFieldScope('size', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('spacing', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('text_align', false));
        // reserved-name exceptions keep the shared_ prefix (collide with page-type
        // fields) but are still common-scope, not a separate scope
        self::assertSame('common', StyleRepository::deriveFieldScope('shared_height', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('shared_width', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('shared_icon', false));
        // web-only presentation
        self::assertSame('web', StyleRepository::deriveFieldScope('web_variant', false));
        self::assertSame('web', StyleRepository::deriveFieldScope('web_card_shadow', false));
        // mobile-only presentation
        self::assertSame('mobile', StyleRepository::deriveFieldScope('mobile_keyboard_type', false));
        self::assertSame('mobile', StyleRepository::deriveFieldScope('mobile_haptic_feedback', false));
        // prefix must be at the start, never mid-name
        self::assertSame('common', StyleRepository::deriveFieldScope('is_web_thing', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('user_shared_note', false));
        self::assertSame('common', StyleRepository::deriveFieldScope('row_mobile_count', false));
    }

    public function testEveryCatalogFieldEmitsAScopeMatchingItsContract(): void
    {
        $repository = $this->service(StyleRepository::class);
        $schema = $repository->findAllStylesWithFields();
        self::assertNotEmpty($schema, 'The QA baseline must seed the style/field catalog.');

        $checked = 0;
        $sawContent = false;
        $sawCommon = false;
        $sawWeb = false;

        foreach ($schema as $styleName => $styleMeta) {
            $fields = self::asArray(self::asArray($styleMeta)['fields'] ?? []);
            foreach ($fields as $fieldName => $fieldMeta) {
                $meta = self::asArray($fieldMeta);
                self::assertArrayHasKey('scope', $meta, "Field '{$fieldName}' on style '{$styleName}' must emit a scope.");
                self::assertArrayHasKey('translatable', $meta, "Field '{$fieldName}' on style '{$styleName}' must emit translatable.");

                $scope = self::asString($meta['scope'] ?? null);
                self::assertContains($scope, self::VALID_SCOPES, "Field '{$fieldName}' on '{$styleName}' has an invalid scope '{$scope}'.");

                $name = (string) $fieldName;
                $translatable = $meta['translatable'] === true;
                $expected = StyleRepository::deriveFieldScope($name, $translatable);
                self::assertSame($expected, $scope, "Emitted scope for '{$name}' (translatable=" . ($translatable ? '1' : '0') . ") must match the central derivation.");

                $sawContent = $sawContent || $scope === 'content';
                $sawCommon = $sawCommon || $scope === 'common';
                $sawWeb = $sawWeb || $scope === 'web';
                $checked++;
            }
        }

        self::assertGreaterThan(0, $checked, 'The catalog must expose fields with a scope.');
        self::assertTrue($sawContent, 'The catalog must contain translatable content fields (translatable=1).');
        self::assertTrue($sawCommon, 'The catalog must contain unprefixed common properties (behaviour, data, and cross-platform presentation; translatable=0).');
        self::assertTrue($sawWeb, 'The catalog must contain web_* fields.');
    }
}
