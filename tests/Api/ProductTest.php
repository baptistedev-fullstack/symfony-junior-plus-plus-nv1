<?php

namespace App\Tests\Api;

use App\Entity\Product;

final class ProductTest extends CatalogueTestCase
{
    public function testCatalogueIsPublic(): void
    {
        $id = $this->productId('Carnet à points A5');
        $categoryIri = $this->categoryIri('Papeterie');

        $item = $this->send('GET', '/api/products/'.$id)->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'application/ld+json');
        self::assertEquals([
            '@context' => '/api/contexts/Product',
            '@id' => '/api/products/'.$id,
            '@type' => 'Product',
            'id' => $id,
            'name' => 'Carnet à points A5',
            'description' => 'Carnet de 96 pages, papier 90 g.',
            'priceCents' => 490,
            'stock' => 120,
            'inStock' => true,
            'category' => $categoryIri,
            'createdAt' => '2026-12-01T10:00:00+00:00',
            'updatedAt' => '2026-12-01T10:00:00+00:00',
        ], $item);

        $list = $this->send('GET', '/api/products')->toArray();
        self::assertResponseStatusCodeSame(200);
        self::assertSame(12, $list['totalItems']);
    }

    public function testInStockFollowsTheStock(): void
    {
        $soldOut = $this->send('GET', '/api/products/'.$this->productId('Trousse en toile'))->toArray();

        self::assertSame(0, $soldOut['stock']);
        self::assertFalse($soldOut['inStock']);
    }

    public function testPlainJsonIsAccepted(): void
    {
        $list = $this->send('GET', '/api/products', accept: self::PLAIN_JSON)->toArray();

        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertCount(10, $list);
        self::assertSame('Carnet à points A5', $list[0]['name']);
        self::assertIsString($list[0]['category']);

        $created = $this->send('POST', '/api/products', $this->validProduct(), 'admin@example.com', self::PLAIN_JSON)->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame('Gomme blanche', $created['name']);
        self::assertTrue($created['inStock']);
    }

    public function testUserCannotWriteTheCatalogue(): void
    {
        $id = $this->productId('Stylo plume');

        $this->send('POST', '/api/products', $this->validProduct(), 'alice@example.com');
        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);
        $this->send('PUT', '/api/products/'.$id, $this->validProduct(), 'alice@example.com');
        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);
        $this->send('DELETE', '/api/products/'.$id, null, 'alice@example.com');
        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);

        self::assertSame(12, $this->countRows(Product::class));
    }

    public function testAnonymousWriteIs401(): void
    {
        $this->send('POST', '/api/products', $this->validProduct());
        $this->assertProblem(401, 'Jeton d\'accès requis.');
        $this->send('PUT', '/api/products/'.$this->productId('Stylo plume'), $this->validProduct());
        $this->assertProblem(401, 'Jeton d\'accès requis.');
    }

    public function testAdminCreatesUpdatesAndDeletes(): void
    {
        $created = $this->send('POST', '/api/products', $this->validProduct(), 'admin@example.com')->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('location', $created['@id']);
        self::assertSame($this->categoryIri('Papeterie'), $created['category']);
        self::assertSame($created['createdAt'], $created['updatedAt']);
        self::assertStringEndsWith('+00:00', $created['createdAt']);

        $updated = $this->send('PUT', $created['@id'], ['name' => 'Gomme grise', 'description' => null, 'priceCents' => 175, 'stock' => 0, 'category' => $this->categoryIri('Maison')], 'admin@example.com')->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Gomme grise', $updated['name']);
        self::assertNull($updated['description']);
        self::assertSame(0, $updated['stock']);
        self::assertFalse($updated['inStock']);
        self::assertSame($this->categoryIri('Maison'), $updated['category']);
        self::assertSame($created['createdAt'], $updated['createdAt']);
        self::assertGreaterThanOrEqual($created['updatedAt'], $updated['updatedAt']);

        $this->send('DELETE', $created['@id'], null, 'admin@example.com');

        self::assertResponseStatusCodeSame(204);
        $this->send('GET', $created['@id']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testClientCannotChooseTheDatesOrTheId(): void
    {
        $created = $this->send('POST', '/api/products', $this->validProduct() + ['createdAt' => '2000-01-01T00:00:00+00:00', 'updatedAt' => '2000-01-01T00:00:00+00:00', 'inStock' => false], 'admin@example.com')->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertStringStartsNotWith('2000', $created['createdAt']);
        self::assertStringStartsNotWith('2000', $created['updatedAt']);
        self::assertTrue($created['inStock']);
    }

    public function testUpdatingMovesUpdatedAtOnly(): void
    {
        $id = $this->productId('Stylo plume');

        $updated = $this->send('PUT', '/api/products/'.$id, ['name' => 'Stylo plume', 'description' => null, 'priceCents' => 2500, 'stock' => 35, 'category' => $this->categoryIri('Papeterie')], 'admin@example.com')->toArray();

        self::assertSame('2026-12-01T10:00:00+00:00', $updated['createdAt']);
        self::assertGreaterThan('2026-12-01T10:00:00+00:00', $updated['updatedAt']);
    }

    public function testValidationErrorsAre422WithViolations(): void
    {
        $this->send('POST', '/api/products', ['name' => '', 'priceCents' => 100, 'stock' => 1, 'category' => $this->categoryIri('Maison')], 'admin@example.com');

        self::assertResponseStatusCodeSame(422);
        $violations = $this->client->getResponse()?->toArray(false)['violations'] ?? [];
        self::assertSame(['name'], array_column($violations, 'propertyPath'));

        $this->send('POST', '/api/products', ['name' => " \t ", 'priceCents' => 100, 'stock' => 1, 'category' => $this->categoryIri('Maison')], 'admin@example.com');
        self::assertResponseStatusCodeSame(422);

        $this->send('POST', '/api/products', ['name' => str_repeat('a', 161), 'priceCents' => 100, 'stock' => 1, 'category' => $this->categoryIri('Maison')], 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
    }

    public function testNegativePriceAndStockAre422(): void
    {
        $this->send('POST', '/api/products', ['priceCents' => -1, 'stock' => -5] + $this->validProduct(), 'admin@example.com');

        self::assertResponseStatusCodeSame(422);
        $paths = array_column($this->client->getResponse()?->toArray(false)['violations'] ?? [], 'propertyPath');
        sort($paths);
        self::assertSame(['priceCents', 'stock'], $paths);

        // Zéro est permis (PositiveOrZero) : un produit gratuit ou épuisé.
        $this->send('POST', '/api/products', ['priceCents' => 0, 'stock' => 0] + $this->validProduct(), 'admin@example.com');
        self::assertResponseStatusCodeSame(201);
    }

    public function testPriceAndStockBeyondTheDatabaseIntegerAre422(): void
    {
        $this->send('POST', '/api/products', ['priceCents' => 2_147_483_648, 'stock' => 2_147_483_648] + $this->validProduct(), 'admin@example.com');

        self::assertResponseStatusCodeSame(422);
        self::assertCount(2, $this->client->getResponse()?->toArray(false)['violations'] ?? []);
    }

    public function testMissingFieldsAre422(): void
    {
        $this->send('POST', '/api/products', ['name' => 'Seul'], 'admin@example.com');

        self::assertResponseStatusCodeSame(422);
        $paths = array_column($this->client->getResponse()?->toArray(false)['violations'] ?? [], 'propertyPath');
        sort($paths);
        self::assertSame(['category', 'priceCents', 'stock'], $paths);
        self::assertSame(12, $this->countRows(Product::class));
    }

    public function testWrongTypesAre4xxNever500(): void
    {
        $this->send('POST', '/api/products', ['priceCents' => 'abc'] + $this->validProduct(), 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
        $this->send('POST', '/api/products', ['priceCents' => 1.5] + $this->validProduct(), 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
        $this->send('POST', '/api/products', ['category' => 3] + $this->validProduct(), 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
    }

    public function testUnknownCategoryIriIsRefused(): void
    {
        $this->send('POST', '/api/products', ['category' => '/api/categories/999999'] + $this->validProduct(), 'admin@example.com');

        // Constat (API Platform 5.1, collect_denormalization_errors) : 422 avec une violation sur « category »,
        // et non plus 400 « Item not found ».
        self::assertResponseStatusCodeSame(422);
        $violation = $this->client->getResponse()?->toArray(false)['violations'][0] ?? [];
        self::assertSame('category', $violation['propertyPath'] ?? null);
        self::assertSame('Item not found for "/api/categories/999999".', $violation['hint'] ?? null);
        self::assertSame(12, $this->countRows(Product::class));
    }

    public function testCategoryIriBeyondNineDigitsIsRefused(): void
    {
        // Hors du motif des identifiants : l'IRI ne désigne aucune route, la base n'est jamais interrogée (jamais une 500).
        $this->send('POST', '/api/products', ['category' => '/api/categories/99999999999'] + $this->validProduct(), 'admin@example.com');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('category', $this->client->getResponse()?->toArray(false)['violations'][0]['propertyPath'] ?? null);
        self::assertSame(12, $this->countRows(Product::class));
    }

    public function testPutOnlyChangesTheFieldsSent(): void
    {
        $id = $this->productId('Stylo plume');

        $updated = $this->send('PUT', '/api/products/'.$id, ['priceCents' => 2500], 'admin@example.com')->toArray();

        // Constat : PUT n'est pas un remplacement complet ici (standard_put désactivé, pour garder createdAt) ;
        // les champs absents gardent leur valeur.
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2500, $updated['priceCents']);
        self::assertSame('Stylo plume', $updated['name']);
        self::assertSame(35, $updated['stock']);
        self::assertSame($this->categoryIri('Papeterie'), $updated['category']);
    }

    public function testUnknownProductIs404(): void
    {
        // Neuf chiffres au plus : l'élément est cherché en base, qui répond « absent ».
        $this->send('GET', '/api/products/123456789');
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
        $this->send('GET', '/api/products/0');
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
        $this->send('DELETE', '/api/products/123456789', null, 'admin@example.com');
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
        // Davantage ne tiendrait pas dans la colonne integer : refusé par le routeur, jamais une 500 de la base.
        $this->send('GET', '/api/products/99999999999');
        $this->assertProblemStatus(404);
        $this->send('GET', '/api/products/abc');
        $this->assertProblemStatus(404);
    }

    public function testWrongContentTypeIs415(): void
    {
        $this->client->request('POST', '/api/products', [
            'headers' => ['Content-Type' => 'text/plain', 'Accept' => self::JSON_LD],
            'body' => 'name=Gomme',
        ] + $this->bearer('admin@example.com'));

        self::assertResponseStatusCodeSame(415);
        self::assertStringStartsWith('application/problem+json', $this->client->getResponse()?->getHeaders(false)['content-type'][0] ?? '');
    }

    public function testPatchIsNotExposed(): void
    {
        $this->client->request('PATCH', '/api/products/'.$this->productId('Stylo plume'), [
            'headers' => ['Content-Type' => 'application/merge-patch+json', 'Accept' => self::JSON_LD],
            'json' => ['stock' => 1],
        ] + $this->bearer('admin@example.com'));

        self::assertResponseStatusCodeSame(405);
    }
}
