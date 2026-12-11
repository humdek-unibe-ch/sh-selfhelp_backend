<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Cache\Core\CacheService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The System texts routes (P3-A3): `GET /admin/texts/system` needs `admin.text.read`, `PUT /admin/texts/system`
 * `admin.text.update`. A save refuses a text that drops a required placeholder (`placeholder_missing`); `content: null`
 * removes the override, so the shipped text shows again.
 */
#[Group('security')]
final class AdminSystemTextsControllerTest extends QaWebTestCase
{
    use InteractsWithActionPlanning;
    use PermissionMatrixProvider;

    private const API = '/cms-api/v1/admin/texts/system';
    private const GERMAN = 1;
    private const SHIPPED_GERMAN_SUBJECT = 'Bitte bestätigen Sie Ihr Konto';

    protected EntityManagerInterface $em;

    /** Read by the planning-job reader of {@see InteractsWithActionPlanning}, which this test does not use. */
    protected int $jobsAtStart = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
        parent::tearDown();
    }

    public function testTheReadRouteAnswers403ToEveryPersonaButTheAdminAnd401ToAnonymous(): void
    {
        $this->assertAdminOnlyMatrix('GET', self::API);
    }

    public function testTheSaveRouteAnswers403ToEveryPersonaButTheAdminAnd401ToAnonymous(): void
    {
        $this->assertForbiddenForNonAdmins('PUT', self::API, $this->subject('x'));
    }

    public function testARoleWithOnlyTheTextReadRightReadsAndGets403OnSave(): void
    {
        $token = $this->tokenOf('st_read', ['admin.access', 'admin.text.read']);

        $listed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API, null, $token));
        self::assertSame(['value' => self::SHIPPED_GERMAN_SUBJECT, 'source' => 'shipped', 'override' => null], $this->germanValueOf($listed, 'mail.confirm.subject'));
        $this->assertEnvelope403($this->jsonRequest('PUT', self::API, $this->subject('Jetzt bestätigen'), $token));
        self::assertSame([], $this->service(TextStore::class)->all(TextStore::OWNER_SYSTEM, [0], [self::GERMAN], ['mail.confirm.subject']), 'The refused save wrote nothing.');
    }

    public function testARoleWithTheTextUpdateRightSavesAnOverrideAndNullResetsIt(): void
    {
        $token = $this->tokenOf('st_update', ['admin.access', 'admin.text.read', 'admin.text.update']);

        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, $this->subject('Jetzt bestätigen'), $token));
        self::assertSame(['value' => 'Jetzt bestätigen', 'source' => 'override', 'override' => 'Jetzt bestätigen'], $this->germanValueOf($saved, 'mail.confirm.subject'));

        $reset = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API, $this->subject(null), $token));
        self::assertSame(['value' => self::SHIPPED_GERMAN_SUBJECT, 'source' => 'shipped', 'override' => null], $this->germanValueOf($reset, 'mail.confirm.subject'));
        self::assertSame([], $this->service(TextStore::class)->all(TextStore::OWNER_SYSTEM, [0], [self::GERMAN], ['mail.confirm.subject']), 'No system row is left.');
    }

    public function testASaveThatDropsARequiredPlaceholderIsRefusedWithPlaceholderMissing(): void
    {
        $envelope = $this->jsonRequest('PUT', self::API, ['entries' => [
            ['key' => 'mail.confirm.body', 'language_id' => self::GERMAN, 'content' => '<p>Hallo {{system.user_name}}</p>'],
        ]], $this->loginAsQaAdmin());

        $this->assertEnvelopeError($envelope, 400);
        self::assertSame('placeholder_missing', $envelope['error']);
        $data = self::asArray($envelope['data']);
        self::assertSame('system.special.activation_link', $data['placeholder']);
        self::assertSame('mail.confirm.body', $data['key']);
        self::assertSame([], $this->service(TextStore::class)->all(TextStore::OWNER_SYSTEM, [0], [self::GERMAN], ['mail.confirm.body']));
    }

    public function testTheTextUpdateRightAloneGets403OnTheReadRoute(): void
    {
        $this->assertEnvelope403($this->jsonRequest('GET', self::API, null, $this->tokenOf('st_update_only', ['admin.access', 'admin.text.update'])));
    }

    /** @return array{entries: list<array{key: string, language_id: int, content: string|null}>} */
    private function subject(?string $content): array
    {
        return ['entries' => [['key' => 'mail.confirm.subject', 'language_id' => self::GERMAN, 'content' => $content]]];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{value: mixed, source: mixed, override: mixed}
     */
    private function germanValueOf(array $data, string $key): array
    {
        foreach (self::asList($data['entries'] ?? null) as $entry) {
            $entry = self::asArray($entry);
            if (($entry['key'] ?? null) !== $key) {
                continue;
            }
            foreach (self::asList($entry['values'] ?? null) as $value) {
                $value = self::asArray($value);
                if (($value['language_id'] ?? null) === self::GERMAN) {
                    return ['value' => $value['value'] ?? null, 'source' => $value['source'] ?? null, 'override' => $value['override'] ?? null];
                }
            }
        }
        self::fail(sprintf('No German value of %s in the answer.', $key));
    }

    /**
     * The token of a user whose only role holds the named route permissions.
     *
     * @param list<string> $permissions
     */
    private function tokenOf(string $slug, array $permissions): string
    {
        $persona = $this->persona($slug, $permissions);
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());

        return $this->loginAs(self::asString($persona['user']->getEmail()));
    }
}
