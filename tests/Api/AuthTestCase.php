<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use ApiPlatform\Test\Client;
use App\DataFixtures\AppFixtures;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Base des tests d'API : chaque test part des données de démonstration (admin@, alice@, bob@, mot de passe
 * « motdepasse »), annulées à la fin par DAMA. Les aides envoient du JSON, comme l'application mobile.
 */
abstract class AuthTestCase extends ApiTestCase
{
    public const string PASSWORD = 'motdepasse';

    protected Client $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager());
        $this->entityManager()->clear();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function user(string $email): User
    {
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, \sprintf('Compte « %s » absent des données de démonstration.', $email));

        return $user;
    }

    /**
     * Connexion par POST /api/auth/login.
     *
     * @return array<mixed> le corps décodé, réussite ou erreur
     */
    protected function login(string $email, string $password = self::PASSWORD): array
    {
        return $this->post('/api/auth/login', ['email' => $email, 'password' => $password])->toArray(false);
    }

    /**
     * @return array<mixed> le corps décodé, réussite ou erreur
     */
    protected function refresh(string $refreshToken): array
    {
        return $this->post('/api/auth/refresh', ['refresh_token' => $refreshToken])->toArray(false);
    }

    /**
     * Déconnexion : le refresh token dans le corps, le JWT (s'il est donné) dans l'en-tête Authorization.
     *
     * @param array<mixed> $body
     */
    protected function logout(array $body, ?string $jwt = null): ResponseInterface
    {
        return $this->post('/api/auth/logout', $body, $jwt);
    }

    /**
     * Options de requête qui portent « Authorization: Bearer … », avec un JWT créé directement par Lexik,
     * sans passer par la connexion : pour les tests qui ne portent pas sur l'authentification.
     *
     * @return array{auth_bearer: string}
     */
    protected function bearer(string $email): array
    {
        return ['auth_bearer' => static::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user($email))];
    }

    /**
     * Charge utile d'un JWT, sans vérifier sa signature.
     *
     * @return array<mixed>
     */
    protected static function payload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts, 'Un JWT a trois parties.');
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/'), true) ?: '', true);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * La dernière réponse est une erreur application/problem+json, sans détail technique.
     */
    protected function assertProblem(int $status, string $detail, bool $apiPlatformDebugTrace = false): void
    {
        $response = $this->client->getResponse();
        self::assertNotNull($response, 'Aucune requête envoyée.');
        self::assertSame($status, $response->getStatusCode(), $response->getContent(false));
        self::assertStringStartsWith('application/problem+json', $response->getHeaders(false)['content-type'][0] ?? '');

        $body = $response->toArray(false);
        self::assertIsString($body['title'] ?? null);
        self::assertNotSame('', $body['title']);
        if (401 === $status) {
            self::assertSame('Authentification requise', $body['title']);
        }
        self::assertSame($status, $body['status'] ?? null);
        self::assertSame($detail, $body['detail'] ?? null);
        // Jamais de « class ». Jamais de « trace », sauf dans un seul cas, à demander par son nom : une erreur rendue
        // par API Platform (403, 404, 409, 422 du catalogue et des favoris) dans le noyau de test, qui est en debug ;
        // en production elle n'en a jamais (ProductionErrorsTest).
        self::assertArrayNotHasKey('class', $body);
        if (!$apiPlatformDebugTrace || !static::getContainer()->getParameter('kernel.debug')) {
            self::assertArrayNotHasKey('trace', $body);
        }
    }

    /**
     * Comme assertProblem(), pour les erreurs dont le détail est celui, en anglais, de Symfony ou d'API Platform
     * (404, 405, 415…) : seuls le statut et le format sont vérifiés.
     */
    protected function assertProblemStatus(int $status): void
    {
        $response = $this->client->getResponse();
        self::assertNotNull($response, 'Aucune requête envoyée.');
        self::assertSame($status, $response->getStatusCode(), $response->getContent(false));
        self::assertStringStartsWith('application/problem+json', $response->getHeaders(false)['content-type'][0] ?? '');
        $body = $response->toArray(false);
        self::assertSame($status, $body['status'] ?? null);
        self::assertIsString($body['title'] ?? null);
        self::assertIsString($body['detail'] ?? null);
        self::assertNotSame('', $body['detail']);
    }

    /**
     * @param array<mixed> $json
     */
    private function post(string $uri, array $json, ?string $jwt = null): ResponseInterface
    {
        $options = ['json' => $json, 'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json']];
        if (null !== $jwt) {
            $options['auth_bearer'] = $jwt;
        }

        return $this->client->request('POST', $uri, $options);
    }
}
