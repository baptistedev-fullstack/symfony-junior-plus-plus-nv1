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
 * Un produit ajouté pendant qu'on supprime sa catégorie : la clé étrangère tranche, la réponse est un 409, jamais
 * une 500. Les deux courses sont jouées pour de bon : le test tient une transaction ouverte (donc le verrou de la
 * ligne de la catégorie), la requête de l'API, dans un autre processus avec sa propre connexion, attend ce verrou,
 * puis le test valide et la requête s'achève.
 *
 * Ces tests écrivent pour de bon dans la base (#[SkipDatabaseRollback]) : la catégorie, ses produits et le compte
 * administrateur de la course sont supprimés avant et après chaque test.
 */
final class CatalogueConcurrencyTest extends ApiTestCase
{
    private const string ADMIN = 'course-admin@example.com';
    private const string CATEGORY = 'Course';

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
    public function testDeletingACategoryWhileAProductIsBeingAddedIs409(): void
    {
        $connection = $this->connection();
        $jwt = $this->createAdminJwt();
        $categoryId = $this->createCategory();

        // Le produit est écrit, pas encore validé : il tient la ligne de la catégorie (clé étrangère).
        $connection->beginTransaction();
        $connection->executeStatement(
            'INSERT INTO product (name, category_id, price_cents, stock, created_at, updated_at) VALUES (?, ?, 100, 1, now(), now())',
            ['Produit de la course', $categoryId],
        );
        $delete = ConcurrentRequest::start('DELETE', '/api/categories/'.$categoryId, null, $jwt);

        self::assertTrue($delete->waitsForALock($connection), 'La suppression doit attendre la ligne de la catégorie.');
        $connection->commit();
        [$status, $body] = $delete->finish();

        self::assertSame(409, $status, json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertSame('La catégorie contient encore des produits.', $body['detail'] ?? null);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM category WHERE id = ?', [$categoryId]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM product WHERE category_id = ?', [$categoryId]));
    }

    #[SkipDatabaseRollback]
    public function testAddingAProductWhileItsCategoryIsBeingDeletedIs409(): void
    {
        $connection = $this->connection();
        $jwt = $this->createAdminJwt();
        $categoryId = $this->createCategory();

        // La catégorie est supprimée, pas encore validé : l'écriture d'un produit qui la désigne attend.
        $connection->beginTransaction();
        $connection->executeStatement('DELETE FROM category WHERE id = ?', [$categoryId]);
        $create = ConcurrentRequest::start('POST', '/api/products', [
            'name' => 'Produit de la course',
            'priceCents' => 100,
            'stock' => 1,
            'category' => '/api/categories/'.$categoryId,
        ], $jwt);

        self::assertTrue($create->waitsForALock($connection), 'La création doit attendre la ligne de la catégorie.');
        $connection->commit();
        [$status, $body] = $create->finish();

        self::assertSame(409, $status, json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertSame('La catégorie du produit n\'existe plus.', $body['detail'] ?? null);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM product WHERE name = ?', ['Produit de la course']));
    }

    private function createAdminJwt(): string
    {
        $user = new User(self::ADMIN, '', new DatePoint());
        $user->setPassword('inutilisé : ce compte ne se connecte jamais');
        $user->setRoles(['ROLE_ADMIN']);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function createCategory(): int
    {
        $connection = $this->connection();
        $connection->executeStatement('INSERT INTO category (name, slug) VALUES (?, ?)', [self::CATEGORY, 'course']);

        return (int) $connection->fetchOne('SELECT id FROM category WHERE name = ?', [self::CATEGORY]);
    }

    private function removeRaceData(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM product WHERE name = ?', ['Produit de la course']);
        $connection->executeStatement('DELETE FROM category WHERE name = ?', [self::CATEGORY]);
        $connection->executeStatement('DELETE FROM "user" WHERE email = ?', [self::ADMIN]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
