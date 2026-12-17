<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\User;
use App\Entity\ValidationCode;
use App\Exception\ServiceException;
use App\Service\Auth\UserValidationService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validation codes and the activation mail of a user: the registration code a created user consumes, the validation
 * set up with a new user, the email sent after the commit, and the "send the activation mail again" action.
 */
class AdminUserActivationService extends BaseService
{
    public function __construct(
        private readonly UserValidationService $userValidationService,
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly AdminUserReader $reader,
        private readonly AdminUserWriteRunner $writes,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Send activation mail with new validation URL
     *
     * @return array<string, mixed>
     */
    public function sendActivationMail(int $userId): array
    {
        return $this->writes->run(function () use ($userId) {
            $user = $this->reader->findUserOrThrow($userId);

            // Use UserValidationService to resend validation email
            $validationResult = $this->userValidationService->resendValidationEmail($userId);

            if (!$validationResult['success']) {
                throw ServiceException::withText('failed_send_activation_email', 'Failed to send activation email: ' . $this->asString($validationResult['error']), Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            // Log transaction
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_UPDATE,
                $user,
                'Activation email sent: ' . $user->getEmail() . ' (token: ' . $this->asString($validationResult['token']) . ', job_id: ' . $this->asString($validationResult['job_id']) . ')'
            );

            // Invalidate user list caches
            $this->cache
                ->withCategory(CacheService::CATEGORY_USERS)
                ->invalidateAllListsInCategory();

            return [
                'success' => true,
                'message' => 'Activation email sent successfully',
                'user_id' => $userId,
                'email' => $user->getEmail(),
                'token' => $validationResult['token'],
                'job_id' => $validationResult['job_id'],
                'validation_url' => $validationResult['validation_url']
            ];
        });
    }

    /**
     * Setup user validation if enabled
     *
     * @param array<string, mixed> $userData
     * @return array<string, mixed>|null
     */
    public function setupUserValidation(User $user, array $userData): ?array
    {
        $enableValidation = $userData['enable_validation'] ?? true;

        if (!$enableValidation) {
            return null;
        }

        $emailConfig = $userData['email_config'] ?? [];
        if (!is_array($emailConfig)) {
            $emailConfig = [];
        }
        /** @var array<string, mixed> $emailConfig */
        $validationResult = $this->userValidationService->setupUserValidation(
            $user,
            $emailConfig
        );

        if (!$validationResult['success']) {
            throw ServiceException::withText('failed_setup_user_validation', 'Failed to setup user validation: ' . $this->asString($validationResult['error']), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $validationResult;
    }

    /**
     * Build log message for user creation
     *
     * @param array<string, mixed>|null $validationResult
     */
    public function buildCreateLogMessage(User $user, ?array $validationResult): string
    {
        $logMessage = 'User created: ' . $user->getEmail();

        if ($validationResult && $validationResult['success']) {
            $logMessage .= ' (with validation - token: ' . $this->asString($validationResult['token']) . ', job_id: ' . $this->asString($validationResult['job_id']) . ')';
        } elseif ($validationResult) {
            $logMessage .= ' (validation setup failed)';
        }

        return $logMessage;
    }

    /**
     * Format validation result for response
     *
     * @param array<string, mixed> $validationResult
     * @return array<string, mixed>
     */
    public function formatValidationResult(array $validationResult): array
    {
        return [
            'token' => $validationResult['token'],
            'job_id' => $validationResult['job_id'],
            'validation_url' => $validationResult['validation_url'],
            'message' => $validationResult['message']
        ];
    }

    /**
     * Consume a registration validation code and attach it to the user.
     */
    public function handleValidationCode(User $user, string $code): void
    {
        $existingCode = $this->entityManager->getRepository(ValidationCode::class)->find($code);

        if ($existingCode) {
            if ($existingCode->getConsumed()) {
                throw ServiceException::withText('validation_code_already_used', 'Validation code already used', Response::HTTP_BAD_REQUEST);
            }
            $existingCode->setUser($user);
            $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
            $existingCode->setConsumed($now);
        } else {
            $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
            $validationCode = new ValidationCode($now);
            $validationCode->setCode($code);
            $validationCode->setUser($user);
            $validationCode->setCreated($now);
            $validationCode->setConsumed($now);
            $this->entityManager->persist($validationCode);
        }
    }

    /**
     * After a user was created and the transaction committed: send the validation email that was queued with the
     * user (it must not go out before the commit) and add the `validation` block to the response.
     *
     * @param array<string, mixed> $result the created user, as the response shows it
     * @param array<string, mixed>|null $validationResult what {@see setupUserValidation()} returned, null when no validation was asked for
     * @return array<string, mixed>
     */
    public function sendQueuedValidationMail(array $result, ?array $validationResult): array
    {
        if ($validationResult && isset($validationResult['job_id'])) {
            $emailSent = $this->userValidationService->executeScheduledValidationEmail($this->asInt($validationResult['job_id']));

            if ($emailSent) {
                $validationResult['message'] = 'Validation email sent successfully.';
            } else {
                $validationResult['message'] = 'Validation email queued, but immediate send failed. You can resend it from the admin user actions.';
                $this->logger->warning('Immediate validation email send failed after user creation', [
                    'userId' => $result['id'] ?? null,
                    'jobId' => $validationResult['job_id'],
                ]);
            }

            $result['validation'] = $this->formatValidationResult($validationResult);
        }

        return $result;
    }
}
