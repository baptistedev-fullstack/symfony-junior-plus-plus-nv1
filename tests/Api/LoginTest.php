<?php

namespace App\Tests\Api;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

final class LoginTest extends AuthTestCase
{
    public function testLoginReturnsBothTokens(): void
    {
        $body = $this->login('alice@example.com');

        self::assertResponseStatusCodeSame(200);
        self::assertIsString($body['token'] ?? null);
        $payload = self::payload($body['token']);
        self::assertIsInt($payload['iat'] ?? null);
        self::assertIsInt($payload['exp'] ?? null);
        self::assertSame(900, $payload['exp'] - $payload['iat']);
        self::assertSame('alice@example.com', $payload['username'] ?? null);
        self::assertIsString($body['refresh_token'] ?? null);
        self::assertNotSame('', $body['refresh_token']);
        self::assertIsInt($body['refresh_token_expiration'] ?? null);
        self::assertEqualsWithDelta(time() + 2592000, $body['refresh_token_expiration'], 5);
    }

    public function testWrongPasswordIs401Problem(): void
    {
        $this->login('alice@example.com', 'mauvais');

        $this->assertProblem(401, 'Identifiants invalides.');
    }

    public function testUnknownEmailGivesTheSameAnswer(): void
    {
        // Même statut, même détail que le mauvais mot de passe : la réponse ne dit pas si le compte existe.
        $this->login('inconnu@example.com');

        $this->assertProblem(401, 'Identifiants invalides.');
    }

    /**
     * Les compteurs du limiteur sont dans cache.rate_limiter, hors de la base (DAMA ne les annule pas) ; Symfony 8.2
     * vide les pools de cache à la fin de chaque test (étiquette kernel.test_state), d'où l'isolement des tests.
     */
    public function testLoginIsThrottledAfterFiveFailures(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->login('alice@example.com', 'mauvais');
            $this->assertProblem(401, 'Identifiants invalides.');
        }

        // Même le bon mot de passe est refusé : le compteur porte sur le compte et l'adresse, pas sur le mot de passe.
        $this->login('alice@example.com');

        $this->assertProblem(429, 'Trop de tentatives de connexion. Réessayez dans une minute.');
    }

    public function testMissingTokenOnProtectedRouteIs401(): void
    {
        $this->client->request('GET', '/api/me');

        $this->assertProblem(401, 'Jeton d\'accès requis.');
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    public function testValidTokenOpensTheProtectedRoute(): void
    {
        $this->client->request('GET', '/api/me', $this->bearer('alice@example.com'));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonEquals(['email' => 'alice@example.com', 'roles' => ['ROLE_USER']]);
    }

    public function testExpiredTokenIs401(): void
    {
        // Lexik lit l'heure avec time(), sans horloge à remplacer : le JWT est donc émis 901 s dans le passé,
        // avec la durée de vie configurée, ce qui revient à avancer l'horloge de 901 s après son émission.
        $issuedAt = time() - 901;
        $jwt = static::getContainer()->get(JWTTokenManagerInterface::class)
            ->createFromPayload($this->user('alice@example.com'), ['iat' => $issuedAt, 'exp' => $issuedAt + 900]);

        $this->client->request('GET', '/api/me', ['auth_bearer' => $jwt]);

        $this->assertProblem(401, 'Jeton d\'accès expiré.');
    }

    public function testTamperedTokenIs401(): void
    {
        [$header, $payload, $signature] = explode('.', $this->bearer('alice@example.com')['auth_bearer']);
        $middle = intdiv(\strlen($signature), 2);
        $signature[$middle] = 'A' === $signature[$middle] ? 'B' : 'A';

        $this->client->request('GET', '/api/me', ['auth_bearer' => $header.'.'.$payload.'.'.$signature]);

        $this->assertProblem(401, 'Jeton d\'accès invalide.');
    }
}
