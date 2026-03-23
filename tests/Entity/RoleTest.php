<?php

namespace App\Tests\Entity;

use App\Entity\Role;
use PHPUnit\Framework\TestCase;

final class RoleTest extends TestCase
{
    public function testSettersAndGetters(): void
    {
        $role = new Role();
        $role->setName('ROLE_ADMIN');
        $role->setDescription('Full administrative access');

        self::assertSame('ROLE_ADMIN', $role->getName());
        self::assertSame('Full administrative access', $role->getDescription());
        self::assertNull($role->getId());
    }

    public function testDescriptionIsNullable(): void
    {
        $role = new Role();
        $role->setName('ROLE_USER');

        self::assertNull($role->getDescription());
    }
}
