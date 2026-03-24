<?php

namespace App\Contract;

final readonly class IdpUpdateUserRequest
{
    public function __construct(
        public ?string $email = null,
        public ?string $firstName = null,
        public ?string $lastName = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->email === null && $this->firstName === null && $this->lastName === null;
    }
}
