<?php

declare(strict_types=1);

namespace App\Security;

/** The realm's public signing keys, as a JWKS document (`{"keys": [...]}`). */
interface JwksProvider
{
    /**
     * @param bool $refresh skip the cache, e.g. after a token named an unknown key id
     *
     * @return array{keys: list<array<string, mixed>>}
     */
    public function keys(bool $refresh = false): array;
}
