<?php

namespace App\EventListener;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Upserts a local User record on every authenticated request.
 * Creates the user on first contact, syncs email/username/roles on subsequent requests.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: -100)]
final class UserProvisioningListener
{
    public function __construct(
        private Security $security,
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $identity = $this->security->getUser();
        if (!$identity instanceof ForwardedIdentity) {
            return;
        }

        $user = $this->userRepository->findByIdpId($identity->getIdpId());

        if ($user === null) {
            $user = new User();
            $user->setIdpId($identity->getIdpId());
            $this->entityManager->persist($user);
        }

        $user->setEmail($identity->getEmail());
        $user->setUsername($identity->getUserIdentifier() !== $identity->getIdpId()
            ? $identity->getUserIdentifier()
            : $identity->getEmail());

        // Use the actual header username, not the identifier
        $username = $event->getRequest()->headers->get('X-User-Username', '');
        if ($username !== '') {
            $user->setUsername($username);
        }

        $user->setRoles($identity->getRoles());
        $user->setUpdatedAt(new \DateTimeImmutable());

        $this->entityManager->flush();
    }
}
