<?php

namespace App\Command;

use App\Contract\IdentityProviderInterface;
use App\Entity\Role;
use App\Entity\User;
use App\Repository\RoleRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'nexus:bootstrap-admin',
    description: 'Seed ROLE_ADMIN + ROLE_USER in the database and create the first admin user from an existing Keycloak account.',
)]
final class BootstrapAdminCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RoleRepository $roleRepository,
        private UserRepository $userRepository,
        private IdentityProviderInterface $idp,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp('Run this once on a fresh deployment to seed roles and create the first admin user.')
            ->addOption('keycloak-id', null, InputOption::VALUE_REQUIRED, 'Keycloak user UUID (idpId)')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'User e-mail address')
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Username');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $keycloakId = $input->getOption('keycloak-id');
        $email      = $input->getOption('email');
        $username   = $input->getOption('username');

        if (!$keycloakId || !$email || !$username) {
            $io->error('--keycloak-id, --email, and --username are all required.');
            return Command::FAILURE;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $io->error(sprintf('"%s" is not a valid e-mail address.', $email));
            return Command::FAILURE;
        }

        // 1. The roles must already exist in Keycloak (realm-nexus.json ships them).
        //    nexus-user cannot create realm roles: its service account has no manage-realm.
        $roleDefs = [
            'ROLE_ADMIN' => 'Administrator with full access',
            'ROLE_USER'  => 'Standard authenticated user',
        ];

        $idpRoles = array_column($this->idp->listRoles(), 'name');
        $missing = array_values(array_diff(array_keys($roleDefs), $idpRoles));
        if ($missing !== []) {
            $io->error(sprintf(
                'Realm role(s) %s missing in Keycloak. Create them in the Keycloak admin console '
                . '(realm nexus -> Realm roles; ROLE_ADMIN as a composite including ROLE_USER), then run this again.',
                implode(', ', $missing),
            ));
            return Command::FAILURE;
        }

        // 2. Ensure the roles exist in the role table.
        foreach ($roleDefs as $name => $description) {
            if ($this->roleRepository->findOneBy(['name' => $name]) === null) {
                $role = (new Role())->setName($name)->setDescription($description);
                $this->entityManager->persist($role);
                $io->text(sprintf('Created role <info>%s</info> in database.', $name));
            } else {
                $io->text(sprintf('Role <info>%s</info> already exists in database.', $name));
            }
        }

        $this->entityManager->flush();

        // 3. Create the admin user in MySQL (the Keycloak account already exists).
        if ($this->userRepository->findByIdpId($keycloakId) !== null) {
            $io->warning(sprintf('A user with keycloak-id "%s" already exists. Nothing to do.', $keycloakId));
            return Command::SUCCESS;
        }

        $roles = ['ROLE_ADMIN', 'ROLE_USER'];

        $user = (new User())
            ->setIdpId($keycloakId)
            ->setEmail($email)
            ->setUsername($username)
            ->setRoles($roles);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        // 4. Sync roles to Keycloak for this user.
        $this->idp->syncRoles($keycloakId, $roles);

        $io->success(sprintf(
            'Admin user "%s" (%s) created with id %s and assigned ROLE_ADMIN + ROLE_USER.',
            $username,
            $email,
            $user->getId(),
        ));

        return Command::SUCCESS;
    }
}
