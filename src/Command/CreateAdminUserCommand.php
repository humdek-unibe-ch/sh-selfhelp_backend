<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Command;

use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\Role;
use App\Entity\User;
use App\Entity\ValidationCode;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Membership\MembershipRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Bootstrap helper to create a pre-validated admin user on a fresh install.
 *
 * The migrations seed groups, roles and lookups but DO NOT create any
 * humans-with-passwords (no shared default login ships, because it would
 * leak a shared secret). After running migrations on an empty database
 * the operator runs this command once to get a working admin login:
 *
 *   php bin/console app:create-admin-user admin@example.com "Admin User"
 *   # prompted for a password (hidden)
 *
 *   # or non-interactive:
 *   php bin/console app:create-admin-user admin@example.com "Admin User" \
 *     --password=S3cret! --name=admin
 *
 * The created user is:
 *   - status     = active   (id_status -> lookups['userStatus']['active'])
 *   - blocked    = 0
 *   - user_type  = user     (id_user_types -> lookups['userTypes']['user'])
 *   - roles      = [the role with is_superuser] (admin rights come from the
 *                  role; there is no admin group. `--role=<name>` assigns a
 *                  role by name instead; `--group` adds a group if wanted.)
 *
 * Re-running the command with the same email updates the password and
 * re-asserts admin role membership instead of erroring out, so it
 * doubles as an "I forgot my admin password" recovery tool.
 */
#[AsCommand(
    name: 'app:create-admin-user',
    description: 'Create a pre-validated admin user (or reset its password) for fresh installs.'
)]
class CreateAdminUserCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly CacheService $cache,
        private readonly MembershipRecorder $membership,
        private readonly LookupService $lookupService,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Email (used as login identifier).')
            ->addArgument('display-name', InputArgument::OPTIONAL, 'Display name shown in the admin UI.', 'Admin')
            ->addOption('password', 'p', InputOption::VALUE_REQUIRED, 'Password (prompted if omitted).')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'user_name column (defaults to email).')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Group keyword to add the user to (optional).')
            ->addOption('role', null, InputOption::VALUE_REQUIRED, 'Role name to assign, looked up by name. Omit it (or pass an empty value) to assign the role with is_superuser.')
            ->addOption('no-admin', null, InputOption::VALUE_NONE, 'Skip admin group/role assignment (creates a plain validated user).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $emailArg = $input->getArgument('email');
        $email = is_string($emailArg) ? $emailArg : '';
        $displayNameArg = $input->getArgument('display-name');
        $displayName = is_string($displayNameArg) ? $displayNameArg : '';
        $nameOpt = $input->getOption('name');
        $userName = is_string($nameOpt) && $nameOpt !== '' ? $nameOpt : $email;

        $passwordRaw = $input->getOption('password');
        $password = is_string($passwordRaw) ? $passwordRaw : '';
        if ($password === '') {
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            $question = new Question('Password (hidden input): ');
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            $answer = $helper->ask($input, $output, $question);
            if (!is_string($answer) || $answer === '') {
                $io->error('Password is required.');
                return Command::FAILURE;
            }
            $password = $answer;
        }

        $em = $this->entityManager;

        // Look up the active user status. We do not invent lookup rows here
        // because the seed migrations already create them; failing loud if
        // they are missing is the safer path on a half-migrated install.
        $activeStatus = $em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::USER_STATUS,
            'lookupCode' => LookupService::USER_STATUS_ACTIVE,
        ]);
        if (!$activeStatus instanceof Lookup) {
            $io->error('Active user status lookup not found. Run migrations first: php bin/console doctrine:migrations:migrate.');
            return Command::FAILURE;
        }

        // `users.id_user_types` has no database default: the type is set by code.
        try {
            $userType = $this->lookupService->getDefaultUserType();
        } catch (\LogicException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);
        $isNew = false;
        if (!$user instanceof User) {
            $user = new User(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), PublicId::generate());
            $user->setEmail($email);
            $isNew = true;
        }

        $user
            ->setName($displayName)
            ->setUserName($userName)
            ->setBlocked(false)
            ->setStatus($activeStatus)
            ->setUserType($userType);

        $hashed = $this->passwordHasher->hashPassword($user, $password);
        $user->setPassword($hashed);
        $user->markActivated(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));

        if ($isNew) {
            $em->persist($user);
        }

        if (!$input->getOption('no-admin')) {
            $groupOpt = $input->getOption('group');
            $groupKw = is_string($groupOpt) ? $groupOpt : '';
            $roleOpt = $input->getOption('role');
            $roleKw = is_string($roleOpt) ? $roleOpt : '';

            $group = $em->getRepository(Group::class)->findOneBy(['name' => $groupKw, 'deletedAt' => null]);
            // No value resolves the superuser role by flag (F10), so a renamed
            // superuser role still works. Any given value is a plain name lookup.
            $role = $roleKw === ''
                ? $em->getRepository(Role::class)->findOneBy(['isSuperuser' => true])
                : $em->getRepository(Role::class)->findOneBy(['name' => $roleKw, 'deletedAt' => null]);

            if ($groupKw !== '' && !$group instanceof Group) {
                $io->warning("Group '{$groupKw}' not found — skipping group assignment.");
            }
            if (!$role instanceof Role) {
                $io->warning(
                    $roleKw === ''
                        ? 'No superuser role found — skipping role assignment.'
                        : "Role '{$roleKw}' not found — skipping role assignment."
                );
            }

            // Group membership goes through the rel_groups_users join table.
            // We attach it raw so we do not pull in AdminUserService's full
            // transactional / validation pipeline for a bootstrap command.
            $em->flush();

            // The groups and roles the command gives are one `membership` revision (door: system, no actor) and
            // call the membership hooks, like every other path that changes a user's groups or roles.
            $this->membership->around(
                (int) $user->getId(),
                LookupService::DATA_REVISION_SOURCES_SYSTEM,
                function () use ($em, $group, $role, $user): void {
                    if ($group instanceof Group) {
                        $conn = $em->getConnection();
                        $conn->executeStatement(
                            'INSERT IGNORE INTO `rel_groups_users` (`id_groups`, `id_users`) VALUES (:g, :u)',
                            ['g' => $group->getId(), 'u' => $user->getId()],
                        );
                    }
                    if ($role instanceof Role) {
                        $user->addRole($role);
                    }
                },
                interactive: false,
            );
        }

        $validationCode = $this->ensureActiveValidationCode($user);

        $user->bumpAclVersion();
        $em->flush();
        $this->invalidateUserCaches((int) $user->getId());

        $io->success(($isNew ? 'Created' : 'Updated') . " admin user #{$user->getId()} <{$email}>.");
        $io->writeln('You can now log in with:');
        $io->writeln('  email:    ' . $email);
        $io->writeln('  password: (the one you just set)');
        $io->writeln('  user code: ' . $validationCode);

        return Command::SUCCESS;
    }

    private function ensureActiveValidationCode(User $user): string
    {
        foreach ($user->getValidationCodes() as $existingCode) {
            if ($existingCode->getConsumed() === null) {
                return (string) $existingCode->getCode();
            }
        }

        $validationCode = new ValidationCode(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $validationCode->setCode($this->generateUniqueValidationCode());
        $validationCode->setUser($user);
        $this->entityManager->persist($validationCode);

        return (string) $validationCode->getCode();
    }

    private function generateUniqueValidationCode(): string
    {
        do {
            $code = strtoupper(bin2hex(random_bytes(8)));
        } while ($this->entityManager->getRepository(ValidationCode::class)->find($code) instanceof ValidationCode);

        return $code;
    }

    private function invalidateUserCaches(int $userId): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();

        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();
    }
}
