<?php

namespace App\Tests\Api;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

/**
 * La limite de login_throttling (5 essais par minute pour un courriel et une IP, 25 pour une IP) ne porte que sur
 * la connexion : ni les requêtes avec un JWT, ni les rafraîchissements ne la consomment ou ne la subissent.
 *
 * Les compteurs sont dans cache.rate_limiter, hors de la base (DAMA ne les annule pas) ; Symfony 8.2 vide les pools
 * de cache à la fin de chaque test (étiquette kernel.test_state), d'où l'isolement des tests. Toutes les requêtes
 * d'un test viennent de la même adresse (127.0.0.1).
 */
final class LoginThrottlingTest extends AuthTestCase
{
    // Une de plus que la limite par IP.
    private const int BEYOND_THE_IP_LIMIT = 26;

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

    public function testThrottledLoginTellsHowManySecondsToWait(): void
    {
        for ($i = 0; $i < 6; ++$i) {
            $this->login('alice@example.com', 'mauvais');
        }
        $this->assertProblem(429, 'Trop de tentatives de connexion. Réessayez dans une minute.');

        $response = $this->client->getResponse();
        self::assertNotNull($response);
        $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;

        // Fenêtre d'une minute qui vient de s'ouvrir : 60 secondes, 61 au plus avec l'arrondi, jamais moins que le délai réel.
        self::assertMatchesRegularExpression('/^\d+$/', (string) $retryAfter);
        self::assertGreaterThanOrEqual(59, (int) $retryAfter);
        self::assertLessThanOrEqual(61, (int) $retryAfter);

        // Le délai suit le temps qui passe : le repli fixe (60) ou une valeur figée ne passeraient pas ce contrôle.
        sleep(3);
        $this->login('alice@example.com');
        $this->assertProblem(429, 'Trop de tentatives de connexion. Réessayez dans une minute.');
        $later = $this->client->getResponse()?->getHeaders(false)['retry-after'][0] ?? null;
        self::assertGreaterThanOrEqual(56, (int) $later);
        self::assertLessThanOrEqual(58, (int) $later);
    }

    public function testThrottledLoginLeavesTheValidAccessTokenWorking(): void
    {
        $jwt = $this->bearer('alice@example.com');
        for ($i = 0; $i < 6; ++$i) {
            $this->login('alice@example.com', 'mauvais');
        }
        $this->assertProblem(429, 'Trop de tentatives de connexion. Réessayez dans une minute.');

        $this->client->request('GET', '/api/me', $jwt);

        self::assertResponseStatusCodeSame(200);
    }

    public function testRefusedAccessTokensDoNotCountAsLoginAttempts(): void
    {
        $issuedAt = time() - 901;
        $expired = static::getContainer()->get(JWTTokenManagerInterface::class)
            ->createFromPayload($this->user('alice@example.com'), ['iat' => $issuedAt, 'exp' => $issuedAt + 900]);
        for ($i = 0; $i < self::BEYOND_THE_IP_LIMIT; ++$i) {
            $this->client->request('GET', '/api/me', ['auth_bearer' => $expired]);
            $this->assertProblem(401, 'Jeton d\'accès expiré.');
        }

        $this->client->request('GET', '/api/me', $this->bearer('alice@example.com'));
        self::assertResponseStatusCodeSame(200);
        $this->login('bob@example.com');
        self::assertResponseStatusCodeSame(200);
    }

    public function testRefusedRefreshesDoNotCountAsLoginAttempts(): void
    {
        // Des refresh tokens d'un compte supprimé : refusés après le chargement du compte, le cas où l'authentificateur
        // de Gesdinet va le plus loin (un jeton inconnu est refusé avant même d'avoir un compte à charger).
        $refreshTokens = [];
        for ($i = 0; $i < self::BEYOND_THE_IP_LIMIT; ++$i) {
            $refreshTokens[] = $this->login('alice@example.com')['refresh_token'];
        }
        $this->entityManager()->remove($this->user('alice@example.com'));
        $this->entityManager()->flush();
        foreach ($refreshTokens as $refreshToken) {
            self::assertIsString($refreshToken);
            $this->refresh($refreshToken);
            $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
        }

        $this->login('bob@example.com');

        self::assertResponseStatusCodeSame(200);
    }
}
