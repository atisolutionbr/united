<?php

namespace App\Tests\Service;

use App\Entity\User;
use App\Service\KFlowAccess;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class KFlowAccessTest extends TestCase
{
    public function testOnlyReservedAdministrativeAccountIsKAdmin(): void
    {
        $access = new KFlowAccess(
            $this->createMock(EntityManagerInterface::class),
            new RequestStack(),
        );

        self::assertTrue($access->isKAdmin($this->user('Kadmin', [User::ROLE_ADMIN])));
        self::assertFalse($access->isKAdmin($this->user('administrador', [User::ROLE_ADMIN])));
        self::assertFalse($access->isKAdmin($this->user('kadmin', [User::ROLE_USER])));
        self::assertFalse($access->isKAdmin(null));
    }

    /** @param list<string> $roles */
    private function user(string $username, array $roles): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setRoles($roles);

        return $user;
    }
}
