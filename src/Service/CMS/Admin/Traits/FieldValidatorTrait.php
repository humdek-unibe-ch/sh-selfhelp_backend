<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin\Traits;

use App\Entity\PageTypeField;
use App\Entity\StylesField;
use App\Exception\ServiceException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Trait for validating fields in admin services
 */
trait FieldValidatorTrait
{
    /**
     * Validate that fields belong to a page type
     * 
     * @param list<int> $fieldIds Array of field IDs to validate
     * @param int $pageTypeId The page type ID
     * @param EntityManagerInterface $entityManager
     * @throws ServiceException If any fields don't belong to the page type
     */
    protected function validatePageTypeFields(array $fieldIds, int $pageTypeId, EntityManagerInterface $entityManager): void
    {
        if (empty($fieldIds)) {
            return;
        }

        // Get all valid field IDs for this page type
        /** @var list<array<string, mixed>> $rows */
        $rows = $entityManager->getRepository(PageTypeField::class)
            ->createQueryBuilder('ptf')
            ->select('f.id')
            ->leftJoin('ptf.field', 'f')
            ->leftJoin('ptf.pageType', 'pt')
            ->where('pt.id = :pageTypeId')
            ->andWhere('f.id IN (:fieldIds)')
            ->setParameter('pageTypeId', $pageTypeId)
            ->setParameter('fieldIds', $fieldIds)
            ->getQuery()
            ->getScalarResult();

        $validFieldIds = array_map(fn ($v): int => $this->asInt($v), array_column($rows, 'id'));
        $invalidFieldIds = array_diff($fieldIds, $validFieldIds);

        if (!empty($invalidFieldIds)) {
            throw ServiceException::withText(
                'fields_not_in_page_type',
                sprintf(
                    "Fields [%s] do not belong to page type ID %d",
                    implode(', ', $invalidFieldIds),
                    $pageTypeId
                ),
                Response::HTTP_BAD_REQUEST
            );
        }
    }

    /**
     * Validate that fields belong to a style
     * 
     * @param list<int> $fieldIds Array of field IDs to validate
     * @param int $styleId The style ID
     * @param EntityManagerInterface $entityManager
     * @throws ServiceException If any fields don't belong to the style
     */
    protected function validateStyleFields(array $fieldIds, int $styleId, EntityManagerInterface $entityManager): void
    {
        if (empty($fieldIds)) {
            return;
        }

        /** @var list<array<array-key, mixed>> $rows */
        $rows = $entityManager->getRepository(StylesField::class)
            ->createQueryBuilder('sf')
            ->select('IDENTITY(sf.field)')
            ->where('sf.style = :styleId')
            ->andWhere('sf.field IN (:fieldIds)')
            ->setParameter('styleId', $styleId)
            ->setParameter('fieldIds', $fieldIds)
            ->getQuery()
            ->getScalarResult();
        
        $validFieldIds = array_map(fn ($v): int => $this->asInt($v), array_column($rows, 1)); // Extract field IDs from result
        $invalidFieldIds = array_diff($fieldIds, $validFieldIds);
        
        if (!empty($invalidFieldIds)) {
            throw ServiceException::withText(
                'fields_not_in_style',
                sprintf("Fields [%s] do not belong to style %d", 
                    implode(', ', $invalidFieldIds), 
                    $styleId
                ),
                Response::HTTP_BAD_REQUEST
            );
        }
    }
} 