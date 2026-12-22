<?php

namespace App\Tests\Api;

final class AuthOpenApiTest extends AuthTestCase
{
    public function testAuthRoutesAreDocumented(): void
    {
        $doc = $this->client->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']])->toArray();

        self::assertIsArray($doc['paths'] ?? null);
        foreach (['/api/auth/login', '/api/auth/refresh', '/api/auth/logout'] as $path) {
            self::assertIsArray($doc['paths'][$path]['post'] ?? null, $path.' : POST non documenté.');
        }
        self::assertResponsesDocumented(['204', '400'], $doc['paths']['/api/auth/logout']['post']);
        self::assertResponsesDocumented(['200', '401', '429'], $doc['paths']['/api/auth/login']['post']);
        self::assertProblemsDocumented(['401', '429'], $doc['paths']['/api/auth/login']['post']);
        self::assertProblemsDocumented(['400'], $doc['paths']['/api/auth/logout']['post']);

        $me = $doc['paths']['/api/me']['get'] ?? null;
        self::assertIsArray($me, '/api/me : GET non documenté.');
        self::assertResponsesDocumented(['200', '401'], $me);
        self::assertProblemsDocumented(['401'], $me);
        self::assertSame([['JWT' => []]], $me['security'] ?? null);

        self::assertSame(
            ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'],
            $doc['components']['securitySchemes']['JWT'] ?? null,
        );
    }

    /**
     * @param list<string> $statuses
     * @param array<mixed> $operation
     */
    private static function assertResponsesDocumented(array $statuses, array $operation): void
    {
        self::assertIsArray($operation['responses'] ?? null);
        foreach ($statuses as $status) {
            self::assertArrayHasKey($status, $operation['responses']);
        }
    }

    /**
     * Ces réponses sont décrites en application/problem+json, comme l'API les rend.
     *
     * @param list<string> $statuses
     * @param array<mixed> $operation
     */
    private static function assertProblemsDocumented(array $statuses, array $operation): void
    {
        foreach ($statuses as $status) {
            $content = $operation['responses'][$status]['content'] ?? null;
            self::assertIsArray($content, $status.' : aucun contenu documenté.');
            self::assertSame(['application/problem+json'], array_keys($content), $status);
        }
    }
}
