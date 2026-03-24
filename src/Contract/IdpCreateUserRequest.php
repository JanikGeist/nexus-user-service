<?php

namespace App\Contract;

final readonly class IdpCreateUserRequest
{
    public function __construct(
        public string $username,
        public string $email,
        public string $temporaryPassword,
        public ?string $firstName = null,
        public ?string $lastName = null,
    ) {}
}
