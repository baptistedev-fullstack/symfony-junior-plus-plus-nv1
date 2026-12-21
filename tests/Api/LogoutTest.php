<?php

namespace App\Tests\Api;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

final class LogoutTest extends AuthTestCase
{
    public function testLogoutRevokesTheRefreshToken(): void
    {
        $login = $this->login('alice@example.com');

        $response = $this->logout(['refresh_token' => $login['refresh_token']], $login['token']);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        $this->refresh($login['refresh_token']);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testLogoutBlocksTheAccessToken(): void
    {
        $login = $this->login('alice@example.com');
        $this->client->request('GET', '/api/me', ['auth_bearer' => $login['token']]);
        self::assertResponseStatusCodeSame(200);

        $this->logout(['refresh_token' => $login['refresh_token']], $login['token']);
        self::assertResponseStatusCodeSame(204);

        // Le JWT n'a pas expiré, mais il est dans la liste de blocage depuis la déconnexion.
        $this->client->request('GET', '/api/me', ['auth_bearer' => $login['token']]);
        $this->assertProblem(401, 'Jeton d\'accès invalide.');
    }

    public function testLogoutWithAnExpiredAccessTokenStillRevokesTheRefreshToken(): void
    {
        $login = $this->login('alice@example.com');
        // Même artifice que LoginTest::testExpiredTokenIs401 : le JWT de la session, 901 s plus tard.
        $issuedAt = time() - 901;
        $expired = static::getContainer()->get(JWTTokenManagerInterface::class)
            ->createFromPayload($this->user('alice@example.com'), ['iat' => $issuedAt, 'exp' => $issuedAt + 900]);

        $response = $this->logout(['refresh_token' => $login['refresh_token']], $expired);

        self::assertSame(204, $response->getStatusCode(), $response->getContent(false));
        $this->refresh($login['refresh_token']);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testLogoutWithATamperedAccessTokenStillRevokesTheRefreshToken(): void
    {
        $login = $this->login('alice@example.com');

        $response = $this->logout(['refresh_token' => $login['refresh_token']], $login['token'].'x');

        self::assertSame(204, $response->getStatusCode(), $response->getContent(false));
        $this->refresh($login['refresh_token']);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testLogoutWithASpentRefreshTokenRevokesTheFamily(): void
    {
        $first = $this->login('alice@example.com')['refresh_token'];
        $second = $this->refresh($first)['refresh_token'];
        self::assertIsString($second);

        // R1 a déjà été échangé : le présenter à la déconnexion est un rejeu, traité comme au rafraîchissement.
        $response = $this->logout(['refresh_token' => $first]);
        self::assertSame(204, $response->getStatusCode());

        $this->refresh($second);
        $this->assertProblem(401, 'Jeton de rafraîchissement invalide.');
    }

    public function testLogoutOfAnotherDeviceKeepsThisOne(): void
    {
        $phone = $this->login('alice@example.com');
        $tablet = $this->login('alice@example.com');

        $this->logout(['refresh_token' => $tablet['refresh_token']]);
        self::assertResponseStatusCodeSame(204);

        $this->refresh($phone['refresh_token']);
        self::assertResponseStatusCodeSame(200);
    }

    public function testLogoutWithoutRefreshTokenIs400(): void
    {
        $this->logout([]);

        $this->assertProblem(400, 'Jeton de rafraîchissement manquant.');
    }

    public function testLogoutIsPostOnly(): void
    {
        $this->client->request('GET', '/api/auth/logout', ['headers' => ['Accept' => 'application/json']]);

        self::assertResponseStatusCodeSame(405);
        self::assertResponseHeaderSame('Allow', 'POST');
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()?->getHeaders(false)['content-type'][0]);
    }

    /**
     * Constaté : l'authentificateur JWT de Lexik recharge le compte par le fournisseur d'entités à chaque
     * requête (UserBadge → loadUserByIdentifier), et le jeton de sécurité prend les rôles du compte relu,
     * pas le claim « roles » du JWT. Un administrateur rétrogradé perd donc ses droits dès la requête suivante.
     */
    public function testDemotedAdminLosesRolesImmediately(): void
    {
        $login = $this->login('admin@example.com');
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], self::payload($login['token'])['roles'] ?? null);

        $this->user('admin@example.com')->setRoles([]);
        $this->entityManager()->flush();

        $this->client->request('GET', '/api/me', ['auth_bearer' => $login['token']]);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonEquals(['email' => 'admin@example.com', 'roles' => ['ROLE_USER']]);
    }

    /**
     * Constaté : le compte relu n'existe plus, l'authentificateur JWT échoue (UserNotFoundException), et
     * Lexik répond comme pour un jeton invalide, alors que le JWT est bien signé et pas encore expiré.
     */
    public function testDeletedUserTokenIsRefused(): void
    {
        $login = $this->login('alice@example.com');
        $this->entityManager()->remove($this->user('alice@example.com'));
        $this->entityManager()->flush();

        $this->client->request('GET', '/api/me', ['auth_bearer' => $login['token']]);

        $this->assertProblem(401, 'Jeton d\'accès invalide.');
    }
}
