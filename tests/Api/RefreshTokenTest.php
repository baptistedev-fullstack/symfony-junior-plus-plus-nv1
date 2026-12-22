<?php

namespace App\Tests\Api;

final class RefreshTokenTest extends AuthTestCase
{
    public function testRefreshRotatesTheRefreshToken(): void
    {
        $login = $this->login('alice@example.com');

        $refreshed = $this->refresh($login['refresh_token']);

        self::assertResponseStatusCodeSame(200);
        self::assertIsString($refreshed['refresh_token'] ?? null);
        // Deux JWT émis dans la même seconde sont identiques : seul le refresh token est comparé.
        self::assertNotSame($login['refresh_token'], $refreshed['refresh_token']);
        self::assertIsString($refreshed['token'] ?? null);
        $this->client->request('GET', '/api/me', ['auth_bearer' => $refreshed['token']]);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonEquals(['email' => 'alice@example.com', 'roles' => ['ROLE_USER']]);
    }

    public function testReusedRefreshTokenIsRefused(): void
    {
        $login = $this->login('alice@example.com');
        $this->refresh($login['refresh_token']);
        self::assertResponseStatusCodeSame(200);

        $this->refresh($login['refresh_token']);

        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testReusingARotatedTokenRevokesTheFamily(): void
    {
        $first = $this->login('alice@example.com')['refresh_token'];
        $second = $this->refresh($first)['refresh_token'];
        self::assertIsString($second);

        // R1 rejoué (par un voleur, ou par le client) : refusé, et toute la chaîne de R1 est révoquée.
        $this->refresh($first);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');

        // R2, pourtant jamais utilisé, ne marche plus : le voleur et la victime doivent se reconnecter.
        $this->refresh($second);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testOtherSessionsSurviveAReuse(): void
    {
        $other = $this->login('alice@example.com')['refresh_token'];
        $first = $this->login('alice@example.com')['refresh_token'];
        $this->refresh($first);
        $this->refresh($first);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');

        // Seule la famille du jeton rejoué tombe : une connexion sur un autre appareil continue.
        $this->refresh($other);
        self::assertResponseStatusCodeSame(200);
    }

    public function testExpiredRefreshTokenIsRefused(): void
    {
        $login = $this->login('alice@example.com');
        $this->entityManager()->getConnection()->executeStatement(
            'UPDATE refresh_tokens SET valid = ? WHERE username = ?',
            [gmdate('Y-m-d H:i:s', time() - 1), 'alice@example.com'],
        );

        $this->refresh($login['refresh_token']);

        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testUnknownRefreshTokenIsRefused(): void
    {
        $this->refresh(str_repeat('0', 128));

        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testMissingRefreshTokenIsRefused(): void
    {
        $this->client->request('POST', '/api/auth/refresh', ['json' => [], 'headers' => ['Content-Type' => 'application/json']]);

        $this->assertProblem(401, 'Jeton de rafraîchissement manquant.');
    }

    public function testRefreshTokensAreHashedInTheDatabase(): void
    {
        $refreshToken = $this->login('alice@example.com')['refresh_token'];
        self::assertIsString($refreshToken);

        $stored = $this->entityManager()->getConnection()->fetchFirstColumn(
            'SELECT refresh_token FROM refresh_tokens WHERE username = ?',
            ['alice@example.com'],
        );

        // Une copie de la table ne permet pas de rafraîchir : elle ne contient que l'empreinte du jeton.
        self::assertCount(1, $stored);
        self::assertNotSame($refreshToken, $stored[0]);
        self::assertStringNotContainsString($refreshToken, (string) $stored[0]);
        $this->refresh((string) $stored[0]);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testDeletedUserCannotRefresh(): void
    {
        $login = $this->login('alice@example.com');
        $this->entityManager()->remove($this->user('alice@example.com'));
        $this->entityManager()->flush();

        $this->refresh($login['refresh_token']);

        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }
}
