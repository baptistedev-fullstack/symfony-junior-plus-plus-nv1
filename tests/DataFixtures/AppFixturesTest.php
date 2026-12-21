<?php

namespace App\Tests\DataFixtures;

use App\DataFixtures\AppFixtures;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AppFixturesTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // DAMA annule tout à la fin du test : la base de test n'est jamais laissée remplie.
        self::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
    }

    public function testFixturesLoad(): void
    {
        $users = $this->entityManager->getRepository(User::class)->findAll();
        $admins = array_filter($users, static fn (User $user): bool => \in_array('ROLE_ADMIN', $user->getRoles(), true));
        $products = $this->entityManager->getRepository(Product::class)->findAll();
        $outOfStock = array_filter($products, static fn (Product $product): bool => 0 === $product->getStock());
        $prices = array_map(static fn (Product $product): int => $product->getPriceCents(), $products);

        $this->assertCount(3, $users);
        $this->assertCount(1, $admins);
        $this->assertCount(4, $this->entityManager->getRepository(Category::class)->findAll());
        $this->assertCount(12, $products);
        $this->assertNotEmpty($prices);
        $this->assertCount(1, $outOfStock);
        $this->assertSame(490, min($prices));
        $this->assertSame(8900, max($prices));
        $this->assertSame('2026-12-01T10:00:00+00:00', $products[0]->getCreatedAt()->format(\DATE_ATOM));
    }

    public function testPasswordsAreHashed(): void
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $alice = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'alice@example.com']);

        $this->assertInstanceOf(User::class, $alice);
        $this->assertNotSame('motdepasse', $alice->getPassword());
        $this->assertTrue($hasher->isPasswordValid($alice, 'motdepasse'));
        $this->assertFalse($hasher->isPasswordValid($alice, 'autre'));
    }
}
