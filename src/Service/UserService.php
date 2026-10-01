<?php

namespace App\Service;

use App\Contract\IdpCreateUserRequest;
use App\Contract\IdpUpdateUserRequest;
use App\Contract\IdentityProviderInterface;
use App\Entity\User;
use App\Messaging\EventOutbox;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class UserService
{
    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Tells every service to clean up the user's data. Payload: {userId: <Keycloak sub>}. */
    public const USER_DELETED = 'user.user.deleted';

    public function __construct(
        private UserRepository $userRepository,
        private EntityManagerInterface $entityManager,
        private IdentityProviderInterface $idp,
        private string $avatarStoragePath,
        private EventOutbox $outbox,
    ) {}

    public function createUser(array $data): User
    {
        foreach (['username', 'email', 'password'] as $required) {
            if (empty($data[$required])) {
                throw new BadRequestHttpException(sprintf('Field "%s" is required', $required));
            }
        }

        $this->validateFields($data);

        $idpId = $this->idp->createUser(new IdpCreateUserRequest(
            username: $data['username'],
            email: $data['email'],
            temporaryPassword: $data['password'],
            firstName: $data['first_name'] ?? null,
            lastName: $data['last_name'] ?? null,
        ));

        $user = (new User())
            ->setIdpId($idpId)
            ->setEmail($data['email'])
            ->setUsername($data['username'])
            ->setRoles($data['roles'] ?? [])
            ->setFirstName($data['first_name'] ?? null)
            ->setLastName($data['last_name'] ?? null)
            ->setAge(isset($data['age']) ? $data['age'] : null);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        if (!empty($user->getRoles())) {
            $this->idp->syncRoles($idpId, $user->getRoles());
        }

        return $user;
    }

    public function updateUser(User $user, array $data): void
    {
        $this->validateFields($data);

        $idpEmail = null;
        $idpFirstName = null;
        $idpLastName = null;

        if (isset($data['email']) && $data['email'] !== $user->getEmail()) {
            $user->setEmail($data['email']);
            $idpEmail = $data['email'];
        }
        if (isset($data['username'])) {
            $user->setUsername($data['username']);
        }
        if (array_key_exists('first_name', $data) && $data['first_name'] !== $user->getFirstName()) {
            $user->setFirstName($data['first_name']);
            $idpFirstName = $data['first_name'];
        }
        if (array_key_exists('last_name', $data) && $data['last_name'] !== $user->getLastName()) {
            $user->setLastName($data['last_name']);
            $idpLastName = $data['last_name'];
        }
        if (array_key_exists('age', $data)) {
            $user->setAge($data['age']);
        }
        $rolesChanged = false;
        if (isset($data['roles']) && is_array($data['roles'])) {
            $invalid = array_filter($data['roles'], fn (string $r) => !str_starts_with($r, 'ROLE_'));
            if (!empty($invalid)) {
                throw new BadRequestHttpException(sprintf(
                    'Invalid role(s): "%s". All roles must start with ROLE_',
                    implode('", "', $invalid),
                ));
            }
            $user->setRoles($data['roles']);
            $rolesChanged = true;
        }

        $idpRequest = new IdpUpdateUserRequest(
            email: $idpEmail,
            firstName: $idpFirstName,
            lastName: $idpLastName,
        );

        if (!$idpRequest->isEmpty()) {
            $this->idp->updateUser($user->getIdpId(), $idpRequest);
        }

        if ($rolesChanged) {
            $this->idp->syncRoles($user->getIdpId(), $user->getRoles());
        }

        $user->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
    }

    private function validateFields(array $data): void
    {
        if (isset($data['email']) && filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new BadRequestHttpException('Field "email" must be a valid email address');
        }

        foreach (['first_name', 'last_name', 'username', 'password'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && !is_string($data[$field])) {
                throw new BadRequestHttpException(sprintf('Field "%s" must be a string', $field));
            }
        }

        if (array_key_exists('age', $data) && $data['age'] !== null) {
            if (!is_int($data['age']) || $data['age'] < 0) {
                throw new BadRequestHttpException('Field "age" must be a non-negative integer');
            }
        }
    }

    public function deleteUser(User $user): void
    {
        $userId = $user->getIdpId();
        $this->idp->deleteUser($userId);
        $this->entityManager->remove($user);
        // Same flush, same transaction: the event exists exactly when the delete does.
        $this->outbox->record(self::USER_DELETED, ['userId' => $userId]);
        $this->entityManager->flush();
    }

    public function handleAvatarUpload(User $user, UploadedFile $file): void
    {
        $mimeType = $file->getMimeType();
        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw new UnprocessableEntityHttpException(sprintf(
                'Invalid avatar type "%s". Allowed: jpeg, png, gif, webp',
                $mimeType,
            ));
        }

        $extension = $file->guessExtension() ?? 'jpg';
        $filename = $user->getId() . '.' . $extension;

        if (!is_dir($this->avatarStoragePath)) {
            mkdir($this->avatarStoragePath, 0755, true);
        }

        $file->move($this->avatarStoragePath, $filename);
        $user->setProfilePicture($filename);
        $user->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();
    }

    public function selfUpdate(User $user, array $data, ?UploadedFile $avatar): void
    {
        $allowed = ['email', 'first_name', 'last_name', 'age'];
        $filtered = array_intersect_key($data, array_flip($allowed));

        if (!empty($filtered)) {
            $this->updateUser($user, $filtered);
        }

        if ($avatar !== null) {
            $this->handleAvatarUpload($user, $avatar);
        }
    }
}
