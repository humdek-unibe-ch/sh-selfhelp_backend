<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Frontend;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Core\PublicId;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;

/**
 * `{{user_id}}` and `{{record_id}}` render public ids (D313).
 */
final class PublicIdVariablesTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testUserIdIsPublic(): void
    {
        $page = $this->pages->createPage('qa_pid_user', true);
        $text = $this->pages->createSection('qa_pid_user_text', 'text');
        $this->pages->linkSectionToPage($page, $text, 10);
        $this->pages->setSectionField($text, 'text', '{{user_id}}');
        $token = $this->loginAsQaUser();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        $payload = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/by-keyword/qa_pid_user',
            null,
            $token,
        ));
        $rendered = $this->textOfSection($payload, (int) $text->getId());
        self::assertSame($user->getPublicId(), $rendered);
        self::assertTrue(PublicId::isValid($rendered));
    }

    public function testRecordIdIsPublic(): void
    {
        [$page, $view] = $this->customDataView('qa_pid_record', ['page_size' => '1']);
        $text = $this->pages->createSection('qa_pid_record_text', 'text');
        $this->pages->linkSectionToParent($view, $text, 10);
        $this->pages->setSectionField($text, 'text', '{{record_id}}');

        $data = $this->assertEnvelopeSuccess($this->state($page, $view, ''));
        $rows = $data['rows'] ?? null;
        self::assertIsArray($rows);
        self::assertNotSame([], $rows);
        $row = $rows[0];
        self::assertIsArray($row);
        $publicId = $row['record_id'] ?? null;
        self::assertIsString($publicId);
        self::assertTrue(PublicId::isValid($publicId));
        $sections = $row['sections'] ?? null;
        self::assertIsArray($sections);
        $section = $sections[0] ?? null;
        self::assertIsArray($section);
        self::assertSame($publicId, $this->contentOf($section, 'text'));
    }

    private function contentOf(mixed $section, string $field): string
    {
        if (!is_array($section)) {
            return '';
        }
        $value = $section[$field] ?? null;
        if (is_array($value)) {
            $value = $value['content'] ?? null;
        }

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function textOfSection(array $payload, int $sectionId): string
    {
        $page = is_array($payload['page'] ?? null) ? $payload['page'] : $payload;
        $found = $this->findSection($page['sections'] ?? [], $sectionId);
        self::assertIsArray($found);

        return $this->contentOf($found, 'text');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSection(mixed $sections, int $sectionId): ?array
    {
        if (!is_array($sections)) {
            return null;
        }
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            if (is_numeric($section['id'] ?? null) && (int) $section['id'] === $sectionId) {
                $keyed = [];
                foreach ($section as $key => $value) {
                    $keyed[(string) $key] = $value;
                }

                return $keyed;
            }
            $inner = $this->findSection($section['children'] ?? [], $sectionId);
            if ($inner !== null) {
                return $inner;
            }
        }

        return null;
    }
}
