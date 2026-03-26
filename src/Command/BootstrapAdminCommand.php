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
    description: 'Seed ROLE_ADMIN + ROLE_USER and create the first admin user from an existing Keycloak account.',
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

        // 1. Ensure roles exist in the role table and in Keycloak.
        $roleDefs = [
            'ROLE_ADMIN' => 'Administrator with full access',
            'ROLE_USER'  => 'Standard authenticated user',
        ];

        $idpRoles = array_column($this->idp->listRoles(), 'name');

        foreach ($roleDefs as $name => $description) {
            if ($this->roleRepository->findOneBy(['name' => $name]) === null) {
                $role = (new Role())->setName($name)->setDescription($description);
                $this->entityManager->persist($role);
                $io->text(sprintf('Created role <info>%s</info> in database.', $name));
            } else {
                $io->text(sprintf('Role <info>%s</info> already exists in database.', $name));
            }

            if (!in_array($name, $idpRoles, true)) {
                $this->idp->createRole($name, $description);
                $io->text(sprintf('Created role <info>%s</info> in Keycloak.', $name));
            } else {
                $io->text(sprintf('Role <info>%s</info> already exists in Keycloak.', $name));
            }
        }

        $this->entityManager->flush();

        // 2. Create the admin user in MySQL (the Keycloak account already exists).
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

        // 3. Sync roles to Keycloak for this user.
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
