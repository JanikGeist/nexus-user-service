<?php

namespace App\Service;

use App\Contract\IdpCreateUserRequest;
use App\Http\FieldValidationException;
use App\Contract\IdpUpdateUserRequest;
use App\Contract\IdentityProviderInterface;
use App\Entity\User;
use App\Messaging\EventOutbox;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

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

    /** Fields an admin may set when creating a user (camelCase, as the API takes them). */
    public const CREATE_FIELDS = ['username', 'email', 'password', 'firstName', 'lastName', 'age', 'roles'];
    public const CREATE_REQUIRED = ['username', 'email', 'password'];

    /** Fields an admin may change on a user. */
    public const UPDATE_FIELDS = ['username', 'email', 'firstName', 'lastName', 'age', 'roles'];

    /** Fields users may change on their own profile. */
    public const SELF_UPDATE_FIELDS = ['email', 'firstName', 'lastName', 'age'];

    /** @param array<string, mixed> $data camelCase fields, already checked against CREATE_FIELDS */
    public function createUser(array $data): User
    {
        $this->validateFields($data, self::CREATE_REQUIRED);
        $this->assertUsernameFree($data['username']);

        $idpId = $this->idp->createUser(new IdpCreateUserRequest(
            username: $data['username'],
            email: $data['email'],
            temporaryPassword: $data['password'],
            firstName: $data['firstName'] ?? null,
            lastName: $data['lastName'] ?? null,
        ));

        $user = (new User())
            ->setIdpId($idpId)
            ->setEmail($data['email'])
            ->setUsername($data['username'])
            ->setRoles($data['roles'] ?? [])
            ->setFirstName($data['firstName'] ?? null)
            ->setLastName($data['lastName'] ?? null)
            ->setAge($data['age'] ?? null);

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        if (!empty($user->getRoles())) {
            $this->idp->syncRoles($idpId, $user->getRoles());
        }

        return $user;
    }

    /**
     * Partial update: a field that is absent stays unchanged, `null` clears a nullable one.
     *
     * @param array<string, mixed> $data camelCase fields, already checked against UPDATE_FIELDS
     */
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
        if (isset($data['username']) && $data['username'] !== $user->getUsername()) {
            $this->assertUsernameFree($data['username'], $user);
            $user->setUsername($data['username']);
        }
        if (array_key_exists('firstName', $data) && $data['firstName'] !== $user->getFirstName()) {
            $user->setFirstName($data['firstName']);
            // null means "unchanged" to the IdP request, so a cleared name goes as ''.
            $idpFirstName = $data['firstName'] ?? '';
        }
        if (array_key_exists('lastName', $data) && $data['lastName'] !== $user->getLastName()) {
            $user->setLastName($data['lastName']);
            $idpLastName = $data['lastName'] ?? '';
        }
        if (array_key_exists('age', $data)) {
            $user->setAge($data['age']);
        }
        $rolesChanged = false;
        if (isset($data['roles'])) {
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

    /**
     * Checks every sent field and reports all problems at once.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $required
     */
    private function validateFields(array $data, array $required = []): void
    {
        $errors = [];
        $fail = static function (string $field, string $message) use (&$errors): void {
            $errors[] = ['field' => $field, 'message' => $message];
        };

        foreach ($required as $field) {
            if (!array_key_exists($field, $data)) {
                $fail($field, sprintf('%s is required', $field));
            }
        }

        foreach (['username', 'email', 'password'] as $field) {
            if (array_key_exists($field, $data) && (!is_string($data[$field]) || trim($data[$field]) === '')) {
                $fail($field, sprintf('%s must be a non-empty string', $field));
            }
        }
        if (isset($data['email']) && is_string($data['email']) && filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            $fail('email', 'email must be a valid email address');
        }
        foreach (['firstName', 'lastName'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && !is_string($data[$field])) {
                $fail($field, sprintf('%s must be a string', $field));
            }
        }
        if (array_key_exists('age', $data) && $data['age'] !== null && (!is_int($data['age']) || $data['age'] < 0)) {
            $fail('age', 'age must be a non-negative integer');
        }
        if (array_key_exists('roles', $data)) {
            if (!is_array($data['roles']) || !array_is_list($data['roles'])) {
                $fail('roles', 'roles must be an array of role names');
            } else {
                foreach ($data['roles'] as $i => $role) {
                    if (!is_string($role) || !str_starts_with($role, 'ROLE_')) {
                        $fail(sprintf('roles[%d]', $i), 'each role must start with ROLE_');
                    }
                }
            }
        }

        if ($errors !== []) {
            throw new FieldValidationException($errors);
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
            throw FieldValidationException::single('avatar', sprintf(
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
        // The avatar URL is versioned by updatedAt in whole seconds and cached
        // as immutable: a second upload within the same second still needs a
        // new version, or browsers would keep showing the previous image.
        $now = new \DateTimeImmutable();
        $previous = $user->getUpdatedAt();
        $user->setUpdatedAt($now->getTimestamp() > $previous->getTimestamp() ? $now : $previous->modify('+1 second'));
        $this->entityManager->flush();
    }

    /** @param array<string, mixed> $data camelCase fields, already checked against SELF_UPDATE_FIELDS */
    public function selfUpdate(User $user, array $data): void
    {
        // The controller already refuses other fields; this keeps roles and
        // username out of reach even for a caller that skips it.
        $forbidden = array_diff(array_keys($data), self::SELF_UPDATE_FIELDS);
        if ($forbidden !== []) {
            throw new FieldValidationException(array_values(array_map(
                static fn (string $field) => ['field' => $field, 'message' => sprintf('property %s should not exist', $field)],
                $forbidden,
            )));
        }
        if ($data !== []) {
            $this->updateUser($user, $data);
        }
    }

    /** Usernames are unique (case-insensitive, like the column's collation). */
    private function assertUsernameFree(string $username, ?User $self = null): void
    {
        $owner = $this->userRepository->findByUsername($username);
        if ($owner !== null && $owner !== $self) {
            throw new ConflictHttpException('A user with that username already exists');
        }
    }
}
