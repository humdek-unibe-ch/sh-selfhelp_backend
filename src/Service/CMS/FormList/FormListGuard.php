<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormList;

use App\Exception\ServiceException;
use App\Repository\DataTableRepository;
use App\Service\Core\BaseService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operation rules of a list, enforced where the write happens.
 *
 * An `entry-form-list` is itself the form and writes through the ordinary form
 * endpoints (create, update, delete). The list decides what it may do: the
 * operations it allows, whether it works on the user's own records only, and
 * which table it is bound to. A list with a foreign `data_table` only deletes
 * and runs quick actions. The page may show or hide buttons; this is the check
 * that actually refuses.
 *
 * The configuration it checks is the one the effective page holds (published
 * for a visitor, the draft for an authorized preview): the caller reads it with
 * {@see FormListConfigReader::readIn()} and hands it in.
 */
class FormListGuard extends BaseService
{
    public const OP_CREATE = 'create';
    public const OP_UPDATE = 'update';
    public const OP_DELETE = 'delete';

    public function __construct(
        private readonly DataTableRepository $dataTableRepository,
    ) {
    }

    /**
     * Refuse the operation unless the list allows it.
     *
     * @param FormListConfig $config the list the write goes through, as the effective page holds it
     * @param string $operation one of the OP_* constants
     * @param bool $authenticated whether a user is signed in
     * @param int|null $formSectionId the form section that writes (the list itself when it owns the table); null when a list action writes (a delete or quick action)
     * @throws ServiceException 401 for a guest on a list of own records, 403 for an operation the list does not offer, 400 for a form bound to another table
     */
    public function assertOperation(FormListConfig $config, string $operation, bool $authenticated, ?int $formSectionId = null): void
    {
        $allowed = match ($operation) {
            self::OP_CREATE => $config->allowCreate,
            self::OP_UPDATE => $config->allowUpdate,
            self::OP_DELETE => $config->allowDelete,
            default => false,
        };
        if (!$allowed) {
            throw ServiceException::keyed(
                'operation_disabled',
                'server.form_list.operation_disabled',
                Response::HTTP_FORBIDDEN,
                ['reason' => 'operation_disabled', 'operation' => $operation],
                ['operation' => $operation],
            );
        }

        if ($config->ownEntriesOnly && !$authenticated) {
            throw ServiceException::keyed('sign_in_required', 'server.form_list.sign_in_own_entries', Response::HTTP_UNAUTHORIZED);
        }

        // A foreign data_table list never accepts create/update through the form
        // endpoints: its table name is not the writing section's id.
        if ($formSectionId !== null && $config->dataTableId !== null) {
            $table = $this->dataTableRepository->find($config->dataTableId);
            if ($table === null || $table->getName() !== (string) $formSectionId) {
                throw ServiceException::keyed(
                    'table_mismatch',
                    'server.form_list.table_mismatch',
                    Response::HTTP_BAD_REQUEST,
                    ['reason' => 'table_mismatch'],
                );
            }
        }
    }

    /**
     * The table a list reads and writes: its own `data_table`, otherwise the
     * table named by the list section id. Null when neither exists (yet): a
     * list that was never submitted has no records.
     *
     * @param list<array<array-key, mixed>> $rows the page tree rows (unused; kept for call-site stability)
     */
    public function tableIdOf(FormListConfig $config, array $rows): ?int
    {
        unset($rows);
        if ($config->dataTableId !== null) {
            return $config->dataTableId;
        }
        $formSectionId = FormListLayout::formSectionIdOf($config->style, $config->sectionId);

        return $formSectionId === null ? null : $this->tableIdOfForm($formSectionId);
    }

    /**
     * The id of the table a form section writes into; null while the form was never submitted.
     */
    public function tableIdOfForm(int $formSectionId): ?int
    {
        $table = $this->dataTableRepository->findOneBy(['name' => (string) $formSectionId, 'deletedAt' => null]);

        return $table?->getId();
    }
}
