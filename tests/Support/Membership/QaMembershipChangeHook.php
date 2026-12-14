<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Membership;

use App\Repository\LookupCodeSql;
use App\Service\Membership\MembershipChanged;
use App\Service\Membership\MembershipChangeHook;
use App\Service\Membership\RegistrationCompleted;
use Doctrine\DBAL\Connection;

/**
 * A membership hook for the tests (contract C2): it records every call with what the call could see, and it throws
 * on demand.
 *
 * What it sees is what the contract promises a hook: it runs inside a transaction (the connection has one open)
 * and after the `membership` revision of the change was written (the revision row is visible to it). The state is
 * static on purpose: a web test boots a new container for most requests, and the calls must outlive it. A test calls
 * {@see start()} first and {@see reset()} at the end, so the hook records nothing for the tests that do not care.
 */
final class QaMembershipChangeHook implements MembershipChangeHook
{
    private static bool $recording = false;

    private static bool $failing = false;

    /** @var list<array{type: 'changed'|'registered', event: MembershipChanged|RegistrationCompleted, in_transaction: bool, revision_visible: bool}> */
    private static array $calls = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Start recording; with `$failing` every call throws after it recorded itself.
     */
    public static function start(bool $failing = false): void
    {
        self::$recording = true;
        self::$failing = $failing;
        self::$calls = [];
    }

    public static function reset(): void
    {
        self::$recording = false;
        self::$failing = false;
        self::$calls = [];
    }

    /**
     * @return list<array{type: 'changed'|'registered', event: MembershipChanged|RegistrationCompleted, in_transaction: bool, revision_visible: bool}>
     */
    public static function calls(): array
    {
        return self::$calls;
    }

    public function onChanged(MembershipChanged $event): void
    {
        $this->record('changed', $event, $event->membershipRef);
    }

    public function onRegistered(RegistrationCompleted $event): void
    {
        $this->record('registered', $event, $event->membershipRef);
    }

    /**
     * @param 'changed'|'registered' $type
     */
    private function record(string $type, MembershipChanged|RegistrationCompleted $event, string $membershipRef): void
    {
        if (self::$recording) {
            self::$calls[] = [
                'type' => $type,
                'event' => $event,
                'in_transaction' => $this->connection->isTransactionActive(),
                'revision_visible' => $this->revisionExists($membershipRef),
            ];
        }

        if (self::$failing) {
            throw new \RuntimeException('qa membership hook failure');
        }
    }

    private function revisionExists(string $membershipRef): bool
    {
        if (preg_match('/^membership:(\d+)@v(\d+)$/', $membershipRef, $match) !== 1) {
            return false;
        }

        $count = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'membership'") . " AND item_id = :item AND version = :version",
            ['item' => (int) $match[1], 'version' => (int) $match[2]],
        );

        return is_numeric($count) && (int) $count === 1;
    }
}
