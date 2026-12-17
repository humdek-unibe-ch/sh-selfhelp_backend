<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\Auth;

use App\Entity\User;
use App\Repository\AuthRepository;
use App\Repository\UserRepository;
use App\Service\Core\PublicId;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class LoginService
{
    private UserRepository $userRepository;
    private UserPasswordHasherInterface $passwordHasher;

    public function __construct(
        UserRepository $userRepository,
        UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuthRepository $authRepository,
        private readonly ClockInterface $clock,
    ) {
        $this->userRepository = $userRepository;
        $this->passwordHasher = $passwordHasher;
    }

    /**
     * Validate user credentials (username/email and password).
     * Returns the matching User entity, or false if the credentials are invalid.
     *
     * @param string $user
     * @param string $password
     * @return User|false
     */
    public function validateUser(string $user, string $password): User|false
    {
        // Find the user by email using UserRepository
        $userEntity = $this->userRepository->findOneBy(['email' => $user]);
        if (!$userEntity || !$this->passwordHasher->isPasswordValid($userEntity, $password)) {
            return false;
        }        
        return $userEntity;
    }

    /** Stamp a completed sign-in (the 2FA path does this in AuthRepository::verify2faCode). */
    public function recordLogin(User $user): void
    {
        $user->setLastLogin(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $this->entityManager->flush();
    }

    /** The user with this id, or null. */
    public function findUser(int $userId): ?User
    {
        return $this->userRepository->find($userId);
    }

    /**
     * A new two-factor code for the user (valid for ten minutes), stored for the check in
     * {@see verifyTwoFactorCode()}. The caller sends it to the user.
     */
    public function issueTwoFactorCode(int $userId): string
    {
        return $this->authRepository->generateAndStore2faCode($userId, $this->utcNow(), PublicId::generate())->getChallenge();
    }

    public function twoFactorRow(string $challenge): ?\App\Entity\Users2faCode
    {
        return $this->authRepository->find2faByChallenge($challenge);
    }

    /**
     * Whether the code is a valid, unused two-factor code of the challenge; a valid one is marked used and stamps the
     * sign-in.
     */
    public function verifyTwoFactorChallenge(string $challenge, string $code): ?User
    {
        return $this->authRepository->verify2faChallenge($challenge, $code, $this->utcNow());
    }

    private function utcNow(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}
