<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\CMS\GlobalVariableService;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * A save of global values names what the person saw (D265, P2-A5, P2-A6): each entry of `PUT /admin/texts/global`
 * sends `seen_hash`, the `content_hash` of the list (`''` for a language without text). A stored text that changed
 * since refuses the whole save with `409 text_changed` and writes nothing; a missing `seen_hash` is `400`.
 */
#[Group('security')]
final class AdminGlobalTextsStaleWriteTest extends QaWebTestCase
{
    use InteractsWithActionPlanning;

    private const API = '/cms-api/v1/admin/texts/global';
    private const GERMAN = 1;
    private const KEY = 'qa_gstale';

    protected EntityManagerInterface $em;

    /** Read by the planning-job reader of {@see InteractsWithActionPlanning}, which this test does not use. */
    protected int $jobsAtStart = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    public function testAStaleSeenHashIs409TextChangedAndWritesNothing(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, $this->entry('A', ''), $admin));

        $envelope = $this->jsonRequest('PUT', self::API, $this->entry('B', ''), $admin);

        $this->assertEnvelopeError($envelope, 409);
        self::assertSame('text_changed', $envelope['error']);
        self::assertSame(['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN]]], self::asArray($envelope['data']));
        self::assertSame('A', $this->stored(), 'The stale save wrote nothing.');
    }

    public function testTheRightSeenHashSavesAndAMissingOneIs400(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, $this->entry('A', ''), $admin));
        $hash = $this->contentHashOf($this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API, null, $admin)));
        self::assertSame(hash('sha256', 'A'), $hash, 'The list carries the hash of the stored text.');

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, $this->entry('B', $hash), $admin));
        self::assertSame('B', $this->stored());

        $envelope = $this->jsonRequest('PUT', self::API, ['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN, 'content' => 'C']]], $admin);
        $this->assertEnvelopeError($envelope, 400);
        self::assertSame('B', $this->stored(), 'The refused save wrote nothing.');
    }

    /** @return array{entries: list<array{key: string, language_id: int, content: string, seen_hash: string}>} */
    private function entry(string $content, string $seenHash): array
    {
        return ['entries' => [['key' => self::KEY, 'language_id' => self::GERMAN, 'content' => $content, 'seen_hash' => $seenHash]]];
    }

    private function stored(): ?string
    {
        return $this->service(TextStore::class)->all(TextStore::OWNER_GLOBAL, [GlobalVariableService::OWNER_ID], [self::GERMAN], [self::KEY])[0][self::KEY][self::GERMAN] ?? null;
    }

    /** @param array<string, mixed> $data */
    private function contentHashOf(array $data): mixed
    {
        foreach (self::asList($data['entries'] ?? null) as $entry) {
            $entry = self::asArray($entry);
            if (($entry['key'] ?? null) !== self::KEY) {
                continue;
            }
            foreach (self::asList($entry['texts'] ?? null) as $text) {
                $text = self::asArray($text);
                if (($text['language_id'] ?? null) === self::GERMAN) {
                    return $text['content_hash'] ?? null;
                }
            }
        }
        self::fail('No German text of ' . self::KEY . ' in the answer.');
    }
}
