<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use App\Entity\User;
use App\Tests\Support\ConcurrentRequest;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Deux rafraîchissements simultanés avec le même refresh token : un seul doit réussir.
 *
 * Les deux requêtes passent par l'API, chacune dans son processus avec sa connexion. Le test tient le verrou de
 * la ligne du refresh token (SELECT … FOR UPDATE) : les deux requêtes lisent la ligne, puis attendent toutes les
 * deux pour la supprimer. À la libération, elles se disputent la même ligne, comme deux appels partis au même instant.
 * Ces tests écrivent pour de bon dans la base (#[SkipDatabaseRollback]) : setUp() et tearDown() suppriment le compte
 * de la course et ses refresh tokens.
 */
final class RefreshTokenConcurrencyTest extends ApiTestCase
{
    // Absent des données de démonstration.
    private const string RACE_EMAIL = 'course@example.com';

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
    public function testTwoSimultaneousRefreshesWithTheSameToken(): void
    {
        $client = static::createClient();
        $this->createRaceUser();
        $refreshToken = $client->request('POST', '/api/auth/login', [
            'json' => ['email' => self::RACE_EMAIL, 'password' => 'motdepasse'],
            'headers' => ['Content-Type' => 'application/json'],
        ])->toArray()['refresh_token'];
        self::assertIsString($refreshToken);

        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->fetchOne('SELECT id FROM refresh_tokens WHERE username = ? FOR UPDATE', [self::RACE_EMAIL]);
        $first = ConcurrentRequest::start('POST', '/api/auth/refresh', ['refresh_token' => $refreshToken]);
        $second = ConcurrentRequest::start('POST', '/api/auth/refresh', ['refresh_token' => $refreshToken]);

        $this->assertTrue(
            ConcurrentRequest::waitForBlockedSessions($connection, 2, $first, $second),
            'Les deux rafraîchissements doivent attendre la ligne du refresh token.',
        );
        $connection->commit();
        $results = [$first->finish(), $second->finish()];

        $statuses = array_column($results, 0);
        sort($statuses);
        $this->assertSame([200, 401], $statuses, json_encode($results, \JSON_THROW_ON_ERROR));
        [$winner, $loser] = 200 === $results[0][0] ? $results : [$results[1], $results[0]];
        $this->assertSame('Jeton de rafraîchissement invalide.', $loser[1]['detail'] ?? null);

        // Le perdant présentait un jeton encore en base quand il l'a lu : ce n'est pas un rejeu, la famille reste.
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM refresh_tokens WHERE username = ?', [self::RACE_EMAIL]));
        $client->request('POST', '/api/auth/refresh', [
            'json' => ['refresh_token' => $winner[1]['refresh_token'] ?? null],
            'headers' => ['Content-Type' => 'application/json'],
        ]);
        $this->assertResponseStatusCodeSame(200);
    }

    private function createRaceUser(): void
    {
        $user = new User(self::RACE_EMAIL, '', new DatePoint());
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'motdepasse'));
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
    }

    private function removeRaceData(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM refresh_tokens WHERE username = ?', [self::RACE_EMAIL]);
        $connection->executeStatement('DELETE FROM "user" WHERE email = ?', [self::RACE_EMAIL]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
