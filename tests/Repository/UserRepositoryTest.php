<?php

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\DatePoint;

final class UserRepositoryTest extends KernelTestCase
{
    public function testEmailIsUniqueInTheDatabase(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $now = new DatePoint('2026-12-01 10:00 UTC');
        $entityManager->persist(new User('doublon@example.com', 'haché', $now));
        $entityManager->flush();
        $entityManager->persist(new User('doublon@example.com', 'haché', $now));

        $this->expectException(UniqueConstraintViolationException::class);
        $entityManager->flush();
    }

    public function testUserTableIsQuotedForPostgreSQL(): void
    {
        // « user » est un mot réservé de PostgreSQL : sans guillemets, l'insertion ou la lecture échoue.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User('guillemets@example.com', 'haché', new DatePoint('2026-12-01 10:00 UTC'));
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        $found = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'guillemets@example.com']);

        $this->assertInstanceOf(User::class, $found);
        $this->assertSame(['ROLE_USER'], $found->getRoles());
        $this->assertSame('guillemets@example.com', $found->getUserIdentifier());
    }
}
