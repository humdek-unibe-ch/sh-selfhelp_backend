<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\ScheduledJob;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\InteractsWithAssetApi;
use App\Tests\Support\Notifier\RecordingNotifier;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Mime\Email;

/**
 * A mail job keeps the version of the asset it was queued with (F285): the job holds `asset:<id>@v<n>` next to the
 * asset's URL and sends that version's bytes when it runs, whatever happened to the asset in between. Replacing an
 * asset keeps the old bytes, so the job still finds them.
 */
#[PhpUnitGroup('integration')]
final class AssetJobAttachmentVersionTest extends QaWebTestCase
{
    use InteractsWithAssetApi;

    private const API = '/cms-api/v1';

    protected function tearDown(): void
    {
        $this->removeUploadedAssetFiles();
        parent::tearDown();
    }

    public function testAJobQueuedBeforeAReplaceSendsTheOldBytes(): void
    {
        $admin = $this->loginAsQaAdmin();
        $asset = $this->uploadAsset($admin, AssetFixtures::upload('qa-job-attachment.png', null, 'old'));
        $assetId = $this->coerceInt($asset['id'] ?? null);
        $url = $this->coerceString($asset['url'] ?? '');

        $jobId = $this->queueMailWithAttachment($url);
        self::assertSame('asset:' . $assetId . '@v1', $this->pinnedRefOf($jobId), 'The job is pinned to the version the asset had when it was queued.');

        $this->replaceBytes($admin, $assetId, 'new');
        self::assertSame(AssetFixtures::png('new'), $this->deliveredBytes($url), 'Visitors get the new bytes now.');

        $email = $this->runJobAndReadTheMail($jobId);

        self::assertSame(AssetFixtures::png('old'), $email->getAttachments()[0]->getBody(), 'The job sends the bytes of the version it was queued with.');
    }

    public function testAJobQueuedBeforeADeleteStillSendsItsVersion(): void
    {
        $admin = $this->loginAsQaAdmin();
        $asset = $this->uploadAsset($admin, AssetFixtures::upload('qa-job-attachment-del.png', null, 'kept'));
        $assetId = $this->coerceInt($asset['id'] ?? null);

        $jobId = $this->queueMailWithAttachment($this->coerceString($asset['url'] ?? ''));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/assets/' . $assetId, null, $admin));

        $email = $this->runJobAndReadTheMail($jobId);

        self::assertSame(AssetFixtures::png('kept'), $email->getAttachments()[0]->getBody(), 'A marked asset is still sent to the job that pinned it.');
    }

    // -- helpers ----------------------------------------------------------------

    private function queueMailWithAttachment(string $assetUrl): int
    {
        $jobId = $this->service(JobSchedulerService::class)->scheduleDirectEmailJob(
            [
                'subject' => 'qa asset attachment version',
                'from_email' => 'qa_from@selfhelp.test',
                'from_name' => 'QA',
                'recipient_emails' => ['qa_to@selfhelp.test'],
                'body' => 'qa body',
                'is_html' => false,
                'attachments' => [['filename' => 'qa-job-attachment.png', 'path' => $assetUrl]],
            ],
            new \DateTime('now', new \DateTimeZone('UTC')),
            $this->qaUserId(),
        );
        self::assertIsInt($jobId, 'The mail job was queued.');

        return $jobId;
    }

    private function pinnedRefOf(int $jobId): ?string
    {
        $job = $this->service(EntityManagerInterface::class)->getRepository(ScheduledJob::class)->find($jobId);
        self::assertInstanceOf(ScheduledJob::class, $job);
        $config = $job->getConfig() ?? [];
        $email = is_array($config['email'] ?? null) ? $config['email'] : [];
        $attachments = is_array($email['attachments'] ?? null) ? $email['attachments'] : [];
        $first = is_array($attachments[0] ?? null) ? $attachments[0] : [];

        return is_string($first['asset_ref'] ?? null) ? $first['asset_ref'] : null;
    }

    private function replaceBytes(string $token, int $assetId, string $salt): void
    {
        $this->client->request(
            'POST',
            self::API . '/admin/assets/' . $assetId,
            [],
            ['file' => AssetFixtures::upload('qa-job-attachment.png', null, $salt)],
            $this->assetBearer($token),
        );
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    private function deliveredBytes(string $assetUrl): string
    {
        $this->client->request('GET', $assetUrl);
        $response = $this->client->getResponse();
        if ($response instanceof BinaryFileResponse) {
            return (string) file_get_contents($response->getFile()->getPathname());
        }

        return (string) $response->getContent();
    }

    private function runJobAndReadTheMail(int $jobId): Email
    {
        $this->service(JobSchedulerService::class)->executeJob($jobId, LookupService::TRANSACTION_BY_BY_SYSTEM);

        $messages = $this->getMailerMessages();
        RecordingNotifier::fromMailerMessages($messages)->assertEmailSentTo(QaBaselineFixture::QA_USER_EMAIL, 'qa asset attachment version');

        $mails = array_values(array_filter($messages, static fn (mixed $message): bool => $message instanceof Email));
        self::assertNotEmpty($mails);
        // The recorder may list one mail under both its queued and its sent event: every copy carries the same file.
        foreach ($mails as $mail) {
            self::assertCount(1, $mail->getAttachments());
            self::assertSame($mails[0]->getAttachments()[0]->getBody(), $mail->getAttachments()[0]->getBody());
        }

        return $mails[0];
    }

    private function qaUserId(): int
    {
        return $this->coerceInt($this->service(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT id FROM users WHERE email = :email',
            ['email' => QaBaselineFixture::QA_USER_EMAIL],
        ));
    }
}
