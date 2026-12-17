<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use App\Entity\DataAccessAudit;
use App\Entity\Transaction;
use App\Plugin\Event\UserDataCleanupEvent;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataRevision\DataRevisionErasureService;
use App\Service\CMS\FormFileUploadService;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The one function that removes what a user produced. Every path that removes
 * a user (admin delete, bulk delete, self-service account deletion) and the
 * admin "clean user data" action call it, so no row is left pointing at a user
 * that no longer exists (concept rule "Removing a user removes their data", F24).
 *
 * Two phases, because files and caches cannot roll back:
 *  1. {@see removeData()} runs INSIDE the caller's database transaction, so a
 *     failure anywhere (for example while deleting the user afterwards) rolls the
 *     whole erasure back.
 *  2. {@see finishAfterCommit()} runs once that transaction has committed: it
 *     deletes the uploaded form files, runs the work plugins asked to do after
 *     the commit, and clears the caches that showed the data.
 *
 * What goes, what stays:
 *  - Removed: scheduled jobs of the user, the jobs of anybody (or nobody) that were
 *    made for one of the user's records, and the recipient rows that point at
 *    the user on other people's jobs, every data row the user owns with its
 *    cells and its whole revision history (including what other people edited on
 *    those records) and the files that history kept, the user's own membership
 *    history (which groups they were in, when, through which door; F294), their
     *    navigation state (the last page they visited; F137), their devices,
     *    their activity events, the user's API request log rows, and the form files they uploaded.
 *  - Detached, not removed: the user as author of history on records somebody else
 *    owns, and as the person behind a deletion marker. That content belongs to the
 *    other person's record; only the name goes.
 *  - Kept, with the person removed: the `transactions` and `data_access_audits`
 *    rows. They are the audit trail of what changed and who was refused, so the
 *    rows stay and only the link to the user is cleared. (`transactions` records
 *    the ACTING user, so this cuts loose what the user did; admin actions
 *    performed ON them stay attributed to that admin.)
 *  - Not touched here: session and sign-in state (refresh tokens, 2FA codes,
 *    validation codes). It is not user-produced content and dies with the
 *    account or expires on its own. Page views hold no user id.
 *
 * Plugin-owned user data (for example chat conversations) in tables a plugin
 * owns itself is removed by the plugin: it listens to
 * {@see UserDataCleanupEvent}, which {@see removeData()} dispatches inside the
 * transaction (F83). Plugin data in the generic data store is removed here.
 */
final class UserDataCleanerService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FormFileUploadService $formFileUploadService,
        private readonly CacheService $cache,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly DataRevisionErasureService $historyErasure,
        private readonly ScheduledJobEraser $scheduledJobs,
        private readonly DeletedMarker $deletedMarker,
        private readonly RevisionJournal $journal,
        private readonly MembershipRevisionAdapter $membershipAdapter,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Phase 1: remove the user's data inside the caller's open transaction.
     *
     * @return UserDataRemoval what was removed (`removed` counts rows per
     *         kind; for `transactions` and `data_access_audits` the rows that
     *         were detached from the user, not deleted) and what phase 2 needs:
     *         pass it to {@see finishAfterCommit()} once the transaction commits
     */
    public function removeData(int $userId): UserDataRemoval
    {
        // Which data tables lose rows, so their caches can be cleared later.
        $dataTableIds = [];
        $rawTableIds = $this->entityManager
            ->createQuery('SELECT DISTINCT IDENTITY(dr.dataTable) FROM App\Entity\DataRow dr WHERE IDENTITY(dr.owner) = :userId')
            ->setParameter('userId', $userId)
            ->getSingleColumnResult();
        foreach ($rawTableIds as $rawTableId) {
            if (is_numeric($rawTableId) && (int) $rawTableId > 0) {
                $dataTableIds[] = (int) $rawTableId;
            }
        }

        // Plugins that own tables with user data remove their rows first (F83).
        // Inside this transaction, so a listener that fails stops the whole
        // erasure; before the core rows go, so a plugin row that points at one
        // can still be removed and the plugin can still read what it needs to
        // find its files. Audit rows a listener writes for the user are cut
        // loose with the others below.
        $event = new UserDataCleanupEvent($userId);
        $this->eventDispatcher->dispatch($event);

        $removed = [];

        // Recipient rows pointing at this user on jobs owned by SOMEONE ELSE.
        // They are not reachable from "jobs this user owns" below, but they are
        // a record of what this user was sent, so an erasure covers them. Their
        // FK is ON DELETE SET NULL, so deleting the jobs would otherwise leave
        // them behind with a null user.
        $removed['scheduled_job_recipients'] = $this->affected(
            'DELETE FROM App\Entity\ScheduledJobRecipient r WHERE r.user = :userId',
            $userId
        );

        // Jobs owned by the user. scheduled_job_recipients and
        // scheduled_job_reminders both FK to scheduled_jobs with ON DELETE
        // CASCADE, so their remaining rows go with these.
        $removed['scheduled_jobs'] = $this->affected(
            'DELETE FROM App\Entity\ScheduledJob j WHERE j.user = :userId',
            $userId
        );

        // Jobs about the user that belong to somebody else or to nobody (an external mailbox, `id_users` NULL): a
        // coordinator's mail quoting the user's score. The fact that they existed stays (recipient, type, status,
        // dates, action version, position); their texts, values, attachments and record reference go, and a queued
        // one is cancelled (C20, F357). Before the records go: the job's reference to its record is RESTRICT.
        $redaction = $this->scheduledJobs->redactAboutPerson($userId, \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $removed['scheduled_jobs_redacted'] = $redaction['redacted'];
        $removed['scheduled_jobs_cancelled'] = $redaction['cancelled'];

        // What the planning of actions recorded about the user is theirs (C20): the trigger logs copy their answers,
        // the assignments say which arm they got, the attention items name them. The counts and the sequence
        // positions of a randomized action stay: no person is in them. An open delivery decision about a job that
        // stays (its mail went to somebody else) is not about the person: it stays open, without the person's name.
        $connection = $this->entityManager->getConnection();
        $removed['action_trigger_logs'] = (int) $connection->executeStatement('DELETE FROM action_trigger_logs WHERE id_users = :user', ['user' => $userId]);
        $removed['action_assignments'] = (int) $connection->executeStatement('DELETE FROM action_assignments WHERE id_users = :user', ['user' => $userId]);
        $connection->executeStatement(
            'UPDATE attention_items SET id_users = NULL WHERE id_users = :user AND resolved_at IS NULL AND id_scheduled_jobs IS NOT NULL',
            ['user' => $userId],
        );
        $removed['attention_items'] = (int) $connection->executeStatement('DELETE FROM attention_items WHERE id_users = :user', ['user' => $userId]);

        // The history of the user's records goes first: its files are named from the
        // current cells and the history values, which the statements below delete.
        // History the user only wrote on somebody else's records is detached, not deleted.
        $history = $this->historyErasure->eraseOwnedBy($userId);
        $removed['data_revisions'] = $history->revisions;
        $removed['data_revision_changes'] = $history->changes;
        $removed['data_revision_values'] = $history->values;
        // The person goes from the deletion markers too: the item stays marked, nobody is named.
        $removed['data_revision_actor_links'] = $history->actorLinksDetached + $this->deletedMarker->detachUser($userId);

        // The user's own membership history is theirs: which groups they were in, when, through which door. It goes
        // with the rest (F294); it names no file.
        $membership = $this->journal->eraseScope($this->membershipAdapter->scopeKey($userId));
        $removed['data_revisions'] += $membership->revisions;
        $removed['data_revision_changes'] += $membership->changes;
        $removed['data_revision_values'] += $membership->values;

        // Data cells are deleted explicitly rather than relying on the
        // fk_data_cells_id_data_rows ON DELETE CASCADE: a bulk DQL DELETE
        // bypasses Doctrine's ORM-level cascade entirely, so the erasure must
        // not depend on the DB constraint staying in place.
        $removed['data_cells'] = $this->affected(
            'DELETE FROM App\Entity\DataCell c WHERE c.dataRow IN ('
            . 'SELECT dr FROM App\Entity\DataRow dr WHERE IDENTITY(dr.owner) = :userId)',
            $userId
        );
        $removed['data_rows'] = $this->affected(
            'DELETE FROM App\Entity\DataRow dr WHERE IDENTITY(dr.owner) = :userId',
            $userId
        );

        // The last page the user visited is theirs too (F137): the clean-up action keeps the account, so the
        // ON DELETE CASCADE of the row would never fire.
        $removed['user_navigation_state'] = $this->affected(
            'DELETE FROM App\Entity\UserNavigationState s WHERE s.user = :userId',
            $userId
        );

        // Devices hold a push token of the person. The clean-up keeps the account, so the
        // ON DELETE CASCADE of the row would never fire (D305, D315).
        $removed['devices'] = $this->affected(
            'DELETE FROM App\Entity\Device d WHERE IDENTITY(d.user) = :userId',
            $userId
        );

        // Activity events are the person's research trail. The clean-up keeps the
        // account, so the ON DELETE CASCADE of the row would never fire (D321).
        $removed['activity_events'] = $this->affected(
            'DELETE FROM App\Entity\ActivityEvent e WHERE IDENTITY(e.user) = :userId',
            $userId
        );

        // Audit rows stay, the person goes: clear the link, keep the row. Done
        // explicitly (not only by the ON DELETE SET NULL rule) because the
        // "clean data" action keeps the account, so the foreign key never fires.
        $removed['transactions'] = $this->affected(
            'UPDATE App\Entity\Transaction t SET t.idUsers = NULL WHERE t.idUsers = :userId',
            $userId
        );
        $removed['data_access_audits'] = $this->affected(
            'UPDATE App\Entity\DataAccessAudit a SET a.idUsers = NULL WHERE a.idUsers = :userId',
            $userId
        );

        // The request log stores URLs and parameters that can carry personal
        // data, so it is erased, not kept. It has no foreign key to users.
        $removed['api_request_logs'] = $this->affected(
            'DELETE FROM App\Entity\ApiRequestLog l WHERE l.userId = :userId',
            $userId
        );

        $this->refreshManagedAuditRows($userId);

        return new UserDataRemoval($removed, $dataTableIds, $event->getAfterCommitCallbacks(), $history->fileKeys);
    }

    /**
     * Phase 2: after the caller's transaction committed, delete the user's
     * uploaded form files, run the work plugins asked to do after the commit,
     * and clear the caches that showed their data.
     *
     * @param UserDataRemoval $removal what {@see removeData()} returned
     * @return int number of form files removed
     */
    public function finishAfterCommit(int $userId, UserDataRemoval $removal): int
    {
        // Files cannot roll back, so they go only once the rows are gone. The
        // data cells and history values that pointed at them were just deleted.
        // First the files the erased records (and their history) named, wherever
        // they were stored: another person's upload onto this user's record is part
        // of this user's data. A key some remaining value still names stays.
        $files = $this->formFileUploadService->deleteUnreferencedFiles($removal->fileKeys);
        $files += $this->formFileUploadService->deleteUserFiles($userId);

        // The data is gone for good, so a plugin that fails here must not make
        // the removal look failed, and must not stop the plugins after it.
        foreach ($removal->afterCommit as $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                $this->logger->error('A plugin failed to finish removing user data after the commit', [
                    'userId' => $userId,
                    'exception' => $e,
                ]);
            }
        }

        // Redacted and removed jobs show in the cached job lists and details.
        $this->cache->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)->invalidateCategory();

        if ($removal->dataTableIds !== []) {
            // Every data table read is cached under the table's own scope, so
            // bumping it also refreshes what other users see of that table.
            $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_DATA_TABLE, $removal->dataTableIds);
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();
        }

        return $files;
    }

    /**
     * The bulk statements above bypass the unit of work. An audit row that was
     * already loaded or written in this request (the deletion log of a user who
     * deletes their own account) still points at the user in memory; once the
     * user is removed, the next flush of the same request would stop with
     * "a new entity was found through the relationship". Re-read those rows so
     * memory matches the database: kept, without the user.
     */
    private function refreshManagedAuditRows(int $userId): void
    {
        $identityMap = $this->entityManager->getUnitOfWork()->getIdentityMap();

        foreach ([Transaction::class, DataAccessAudit::class] as $class) {
            foreach ($identityMap[$class] ?? [] as $row) {
                if (
                    ($row instanceof Transaction || $row instanceof DataAccessAudit)
                    && $row->getUser()?->getId() === $userId
                ) {
                    $this->entityManager->refresh($row);
                }
            }
        }
    }

    /**
     * Run a bulk DQL statement and return how many rows it touched.
     */
    private function affected(string $dql, int $userId): int
    {
        $result = $this->entityManager
            ->createQuery($dql)
            ->setParameter('userId', $userId)
            ->execute();

        return is_numeric($result) ? (int) $result : 0;
    }
}
