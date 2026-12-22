<?php

namespace App\Tests\Api;

/**
 * Toutes les erreurs de l'API sont en application/problem+json, en JSON-LD comme en JSON simple, sans trace ni
 * nom de classe.
 */
final class ErrorFormatTest extends CatalogueTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedFormats(): iterable
    {
        yield 'JSON-LD' => [self::JSON_LD];
        yield 'JSON simple' => [self::PLAIN_JSON];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('acceptedFormats')]
    public function testForbiddenIsProblemJsonInFrench(string $accept): void
    {
        $this->send('POST', '/api/products', $this->validProduct(), 'alice@example.com', $accept);

        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('acceptedFormats')]
    public function testNotFoundIsProblemJson(string $accept): void
    {
        $this->send('GET', '/api/products/99999999', accept: $accept);

        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('acceptedFormats')]
    public function testValidationIsProblemJsonWithViolations(string $accept): void
    {
        $this->send('POST', '/api/products', ['name' => ''] + $this->validProduct(), 'admin@example.com', $accept);

        self::assertResponseStatusCodeSame(422);
        $body = $this->client->getResponse()?->toArray(false) ?? [];
        self::assertStringStartsWith('application/problem+json', $this->client->getResponse()?->getHeaders(false)['content-type'][0] ?? '');
        self::assertSame(422, $body['status']);
        self::assertSame('name', $body['violations'][0]['propertyPath']);
        self::assertIsString($body['violations'][0]['message']);
        self::assertArrayNotHasKey('trace', $body);
    }

    public function testMethodNotAllowedIsProblemJson(): void
    {
        $this->send('DELETE', '/api/products', null, 'admin@example.com');

        $this->assertProblemStatus(405);
        self::assertSame('GET, POST', $this->client->getResponse()?->getHeaders(false)['allow'][0] ?? null);
    }

    public function testUnsupportedMediaTypeIsProblemJson(): void
    {
        $this->send('POST', '/api/products', $this->validProduct(), 'admin@example.com', contentType: 'application/xml');

        $this->assertProblemStatus(415);
    }

    public function testMalformedJsonIs400ProblemJson(): void
    {
        $this->client->request('POST', '/api/products', [
            'headers' => ['Content-Type' => 'application/json', 'Accept' => self::JSON_LD],
            'body' => '{"name": ',
        ] + $this->bearer('admin@example.com'));

        $this->assertProblemStatus(400);
    }

    public function testNotAcceptableIsProblemJson(): void
    {
        $this->send('GET', '/api/products', accept: 'application/xml');

        $this->assertProblemStatus(406);
    }

    public function testUnknownRouteUnderTheApiIsProblemJson(): void
    {
        $this->send('GET', '/api/nothing-here', null, 'alice@example.com');

        $this->assertProblemStatus(404);
    }
}
