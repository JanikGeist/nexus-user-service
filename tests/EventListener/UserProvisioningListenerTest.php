<?php

namespace App\Tests\EventListener;

use App\Entity\User;
use App\EventListener\UserProvisioningListener;
use App\Repository\UserRepository;
use App\Security\ForwardedIdentity;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class UserProvisioningListenerTest extends TestCase
{
    private Security $security;
    private UserRepository $userRepository;
    private EntityManagerInterface $entityManager;
    private UserProvisioningListener $listener;

    protected function setUp(): void
    {
        $this->security = $this->createStub(Security::class);
        $this->userRepository = $this->createStub(UserRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $this->listener = new UserProvisioningListener(
            $this->security,
            $this->userRepository,
            $this->entityManager,
        );
    }

    private function createMainRequestEvent(): RequestEvent
    {
        $request = new Request();
        $request->headers->set('X-User-Username', 'alice');
        $kernel = $this->createStub(HttpKernelInterface::class);

        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function createSubRequestEvent(): RequestEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);

        return new RequestEvent($kernel, new Request(), HttpKernelInterface::SUB_REQUEST);
    }

    public function testSkipsSubRequest(): void
    {
        $this->entityManager->expects(self::never())->method('flush');

        ($this->listener)($this->createSubRequestEvent());
    }

    public function testSkipsUnauthenticatedRequest(): void
    {
        $this->security->method('getUser')->willReturn(null);
        $this->entityManager->expects(self::never())->method('flush');

        ($this->listener)($this->createMainRequestEvent());
    }

    public function testCreatesNewUserOnFirstContact(): void
    {
        $identity = new ForwardedIdentity('idp-new', 'alice', 'alice@example.com', ['ROLE_USER']);
        $this->security->method('getUser')->willReturn($identity);
        $this->userRepository->method('findByIdpId')->with('idp-new')->willReturn(null);

        $this->entityManager->expects(self::once())->method('persist')->with(self::isInstanceOf(User::class));
        $this->entityManager->expects(self::once())->method('flush');

        ($this->listener)($this->createMainRequestEvent());
    }

    public function testUpdatesExistingUser(): void
    {
        $identity = new ForwardedIdentity('idp-existing', 'alice', 'alice-new@example.com', ['ROLE_USER', 'ROLE_ADMIN']);
        $this->security->method('getUser')->willReturn($identity);

        $existingUser = new User();
        $existingUser->setIdpId('idp-existing');
        $existingUser->setEmail('alice-old@example.com');
        $existingUser->setUsername('alice-old');
        $existingUser->setRoles(['ROLE_USER']);

        $this->userRepository->method('findByIdpId')->with('idp-existing')->willReturn($existingUser);

        $this->entityManager->expects(self::never())->method('persist');
        $this->entityManager->expects(self::once())->method('flush');

        ($this->listener)($this->createMainRequestEvent());

        self::assertSame('alice-new@example.com', $existingUser->getEmail());
        self::assertContains('ROLE_ADMIN', $existingUser->getRoles());
    }
}
