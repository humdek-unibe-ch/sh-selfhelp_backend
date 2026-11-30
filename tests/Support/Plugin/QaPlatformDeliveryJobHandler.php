<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Plugin;

use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Plugin\ScheduledJob\PluginScheduledJobDeliveryAwareInterface;
use App\Plugin\ScheduledJob\PluginScheduledJobHandlerInterface;

/**
 * QA double for the handler of a plugin job type that sends a message to the person the job belongs to. It declares that
 * it delivers ({@see PluginScheduledJobDeliveryAwareInterface}), so the host runs it like an email job: the claim is
 * committed before it runs, a job that is left `running` past the limit becomes `delivery_unknown`, and the preferences
 * of the recipient are honoured. Registered in `config/packages/test/plugin_platform_services.yaml` for the job type
 * {@see QaPlatformPluginFixture::DELIVERY_JOB}.
 */
final class QaPlatformDeliveryJobHandler implements PluginScheduledJobHandlerInterface, PluginScheduledJobDeliveryAwareInterface
{
    /** @var list<int> the ids of the jobs it ran in this process */
    public static array $sent = [];

    public function getSupportedJobType(): string
    {
        return QaPlatformPluginFixture::DELIVERY_JOB;
    }

    public function execute(ScheduledJob $job, string $transactionBy): bool
    {
        self::$sent[] = (int) $job->getId();

        return true;
    }

    public function getDeliveryChannel(ScheduledJob $job): string
    {
        return self::CHANNEL_EMAIL;
    }

    public function getDeliveryRecipient(ScheduledJob $job): ?User
    {
        return $job->getUser();
    }

    public function isRequiredSystemDelivery(ScheduledJob $job): bool
    {
        return false;
    }
}
