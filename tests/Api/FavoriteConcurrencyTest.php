<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use App\Entity\User;
use App\Tests\Support\ConcurrentRequest;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\Clock\DatePoint;

/**
 * Deux ajouts simultanés du même favori : un 201, un 422, jamais une 500 de la contrainte unique.
 *
 * Les deux requêtes passent la validation (#[UniqueEntity] ne voit encore aucun favori), puis écrivent au même
 * moment. Pour qu'elles se croisent pour de bon, le test écrit lui-même ce favori dans une transaction ouverte :
 * les deux requêtes, chacune dans son processus avec sa connexion, le cherchent sans le voir, puis attendent sur
 * l'index unique. Le test annule alors sa transaction : les deux écritures se disputent la même place, la base
 * en accepte une et refuse l'autre au flush.
 *
 * Ce test écrit pour de bon dans la base (#[SkipDatabaseRollback]) : le compte, la catégorie et le produit de la
 * course (et donc ses favoris, supprimés en cascade) sont supprimés avant et après.
 */
final class FavoriteConcurrencyTest extends ApiTestCase
{
    private const string EMAIL = 'course-favoris@example.com';
    private const string CATEGORY = 'Course aux favoris';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->removeRaceData();
    }

    protected function tearDown(): void
    {
        if (self::$booted) {
            $connection = $this->connection();
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->removeRaceData();
        }
        parent::tearDown();
    }

    #[SkipDatabaseRollback]
    public function testDuplicateFavoriteRaceNeverGives500(): void
    {
        $connection = $this->connection();
        $user = $this->createUser();
        $jwt = static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $productId = $this->createProduct();

        $connection->beginTransaction();
        $connection->executeStatement(
            'INSERT INTO favorite (owner_id, product_id, created_at) VALUES (?, ?, now())',
            [$user->getId(), $productId],
        );
        $first = ConcurrentRequest::start('POST', '/api/favorites', ['product' => '/api/products/'.$productId], $jwt);
        $second = ConcurrentRequest::start('POST', '/api/favorites', ['product' => '/api/products/'.$productId], $jwt);

        self::assertTrue(
            ConcurrentRequest::waitForBlockedSessions($connection, 2, $first, $second),
            'Les deux ajouts doivent attendre sur l\'index unique.',
        );
        $connection->rollBack();
        $results = [$first->finish(), $second->finish()];

        $statuses = array_column($results, 0);
        sort($statuses);
        self::assertSame([201, 422], $statuses, json_encode($results, \JSON_THROW_ON_ERROR));
        $loser = 422 === $results[0][0] ? $results[0][1] : $results[1][1];
        self::assertSame(
            [['product', 'Ce produit est déjà dans vos favoris.']],
            array_map(static fn (array $violation): array => [$violation['propertyPath'] ?? null, $violation['message'] ?? null], $loser['violations'] ?? []),
        );
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM favorite WHERE product_id = ?', [$productId]));
    }

    private function createUser(): User
    {
        $user = new User(self::EMAIL, '', new DatePoint());
        $user->setPassword('inutilisé : ce compte ne se connecte jamais');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function createProduct(): int
    {
        $connection = $this->connection();
        $connection->executeStatement('INSERT INTO category (name, slug) VALUES (?, ?)', [self::CATEGORY, 'course-aux-favoris']);
        $categoryId = (int) $connection->fetchOne('SELECT id FROM category WHERE name = ?', [self::CATEGORY]);
        $connection->executeStatement(
            'INSERT INTO product (name, category_id, price_cents, stock, created_at, updated_at) VALUES (?, ?, 100, 1, now(), now())',
            ['Produit de la course aux favoris', $categoryId],
        );

        return (int) $connection->fetchOne('SELECT id FROM product WHERE category_id = ?', [$categoryId]);
    }

    private function removeRaceData(): void
    {
        $connection = $this->connection();
        // Les favoris suivent, par les clés étrangères ON DELETE CASCADE.
        $connection->executeStatement('DELETE FROM product WHERE name = ?', ['Produit de la course aux favoris']);
        $connection->executeStatement('DELETE FROM category WHERE name = ?', [self::CATEGORY]);
        $connection->executeStatement('DELETE FROM "user" WHERE email = ?', [self::EMAIL]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
