<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CmsApp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CmsApp>
 */
class CmsAppRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CmsApp::class);
    }

    /**
     * The live app with this slug: slugs are unique among live apps only (contract C3), an app marked deleted
     * keeps its slug but does not hold it.
     */
    public function findOneBySlug(string $slug): ?CmsApp
    {
        return $this->findOneBy(['slug' => $slug, 'deletedAt' => null]);
    }
}
