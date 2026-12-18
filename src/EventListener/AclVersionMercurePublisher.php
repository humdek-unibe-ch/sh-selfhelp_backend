<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\Mercure\MercureTopicResolver;
use App\Service\Sync\ChangeNotifier;
use App\Service\Sync\SyncTag;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Queues the live-sync `changed` notice with the tag `acl` whenever a User's
 * `acl_version` column is flushed with a new value.
 *
 * ## Why a Doctrine listener?
 *
 * `User::bumpAclVersion()` is called from many code paths
 * (`AdminUserCacheInvalidator`, async job executor, profile edits, etc.). Hooking the notice on every caller would
 * be brittle — one missing call and the frontend menu would silently fall
 * out of sync. Listening at the persistence boundary guarantees the wire
 * notification fires exactly when the database state changes, regardless of
 * which service triggered the bump.
 *
 * ## Two-phase notice
 *
 * 1. {@see onFlush()} runs *before* the SQL is sent. We collect every User
 *    update whose changeset includes `acl_version`. We **don't** notify
 *    yet, because the flush could still fail / roll back, and we'd push a
 *    stale notice to subscribers.
 *
 * 2. {@see postFlush()} runs *after* the flush completes successfully. At
 *    that point the new `acl_version` is durable and the notice (`acl`, to
 *    the user's sync topic) is queued with the {@see ChangeNotifier}, which
 *    sends it once when the request or job is done. A client that receives
 *    it reads the access stamp (`X-Acl-Stamp`) and fetches what it shows again.
 *
 * There is one notice and nothing else: the former per-user `acl-changed`
 * event is gone (see `docs/developer/31-live-sync-change-notices.md`).
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class AclVersionMercurePublisher
{
    /**
     * Users whose `acl_version` changed in the flush that is running, keyed by public id. Cleared in {@see postFlush()}.
     *
     * @var array<string, string>
     */
    private array $pending = [];

    public function __construct(
        private readonly MercureTopicResolver $topics,
        private readonly ChangeNotifier $notifier,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof User) {
                continue;
            }
            $changeSet = $uow->getEntityChangeSet($entity);
            if (!isset($changeSet['acl_version'])) {
                continue;
            }
            $userId = $entity->getId();
            if ($userId === null) {
                continue;
            }
            $publicId = $entity->getPublicId();
            $this->pending[$publicId] = $publicId;
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->pending === []) {
            return;
        }

        $batch = array_values($this->pending);
        $this->pending = [];

        foreach ($batch as $userPublicId) {
            // The live-sync notice (`acl` to the user's sync topic) is queued here, at the same
            // persistence boundary, so every path that bumps the version (admin, bulk, import,
            // job, profile) is covered. It is sent once when the request or job is done.
            $this->notifier->notify([$this->topics->syncUserTopic($userPublicId)], [SyncTag::ACL]);
        }
    }
}
