<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Exception\ServiceException;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Completes the account setup a validation link leads to: the account is
 * activated (the token check is {@see UserValidationService::validateToken()}),
 * the person sets a password and a name, and the extra inputs of the validation
 * form are saved through {@see DataService} so configured actions are evaluated
 * and scheduled like for any other form.
 */
class UserValidationCompletionService
{
    public function __construct(
        private readonly UserValidationService $userValidationService,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly TransactionService $transactionService,
        private readonly DataService $dataService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param string               $password   new password; empty keeps the current one
     * @param string|null          $name       new name; null or empty keeps the current one
     * @param array<string, mixed> $formInputs extra inputs of the validation form
     * @param int|null             $sectionId  section of the validation form that holds the inputs
     * @return User the user whose account is set up
     * @throws ServiceException 400 with the message of the token check when it fails; 404 when the user does not exist
     */
    public function complete(string $token, string $password, ?string $name, array $formInputs, ?int $sectionId): User
    {
        $validationResult = $this->userValidationService->validateToken($token);
        if (!$validationResult['success']) {
            $messageKey = $validationResult['message_key'] ?? null;
            $messageKey = is_string($messageKey) ? $messageKey : 'server.validation.token_failed';

            throw ServiceException::keyed(substr($messageKey, strrpos($messageKey, '.') + 1), $messageKey, Response::HTTP_BAD_REQUEST);
        }

        $userId = isset($validationResult['user_id']) && is_numeric($validationResult['user_id']) ? (int) $validationResult['user_id'] : 0;
        $user = $this->entityManager->getRepository(User::class)->find($userId);
        if (!$user) {
            throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_NOT_FOUND);
        }

        $this->entityManager->beginTransaction();

        try {
            if ($password) {
                $hashedPassword = $this->passwordHasher->hashPassword($user, $password);
                $user->setPassword($hashedPassword);
            }

            if ($name) {
                $user->setName($name);
            }

            $this->entityManager->flush();
            $this->transactionService->logTransaction(
                'update',
                LookupService::TRANSACTION_BY_BY_USER,
                'users',
                $userId,
                false,
                json_encode([
                    'action' => 'account_validation_completed',
                    'email' => $user->getEmail(),
                    'name' => $user->getName(),
                    'has_password' => !empty($password),
                    'has_form_inputs' => !empty($formInputs),
                    'section_id' => $sectionId
                ]) ?: null
            );

            $this->entityManager->commit();

            if (!empty($formInputs) && $sectionId) {
                $this->saveUserFormInputs($userId, $formInputs, $sectionId, 'user_validation');
            }

            return $user;
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Save user form inputs to data_tables
     *
     * Uses `DataService` rather than legacy save helpers so configured actions are
     * evaluated and scheduled consistently for validation-form submissions.
     *
     * @param array<string, mixed> $formInputs Form input data
     */
    private function saveUserFormInputs(int $userId, array $formInputs, int $sectionId, string $formName): void
    {
        $dataToSave = [
            'id_users' => $userId,
            'user_id' => $userId,
            'section_id' => $sectionId,
            'form_name' => $formName,
            'created_at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];

        foreach ($formInputs as $key => $value) {
            $dataToSave[$key] = $value;
        }

        $this->dataService->saveData(
            'user_validation_inputs',
            $dataToSave,
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false
        );
    }
}
