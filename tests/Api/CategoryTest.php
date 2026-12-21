<?php

namespace App\Tests\Api;

use App\Entity\Category;
use App\Entity\Product;

final class CategoryTest extends CatalogueTestCase
{
    public function testCatalogueIsPublic(): void
    {
        $body = $this->send('GET', '/api/categories')->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'application/ld+json');
        self::assertSame(4, $body['totalItems']);
        self::assertSame(['Papeterie', 'Maison', 'Cuisine', 'Jardin'], array_column($body['member'], 'name'));

        $id = $this->categoryId('Maison');
        $item = $this->send('GET', '/api/categories/'.$id)->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['@context' => '/api/contexts/Category', '@id' => '/api/categories/'.$id, '@type' => 'Category', 'id' => $id, 'name' => 'Maison', 'slug' => 'maison'], $item);
    }

    public function testPlainJsonIsAccepted(): void
    {
        $list = $this->send('GET', '/api/categories', accept: self::PLAIN_JSON)->toArray();

        self::assertResponseHeaderSame('content-type', 'application/json');
        self::assertCount(4, $list);
        self::assertArrayNotHasKey('totalItems', $list);
        self::assertSame(['id', 'name', 'slug'], array_keys($list[0]));

        $created = $this->send('POST', '/api/categories', ['name' => 'Bureau', 'slug' => 'bureau'], 'admin@example.com', self::PLAIN_JSON)->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame('bureau', $created['slug']);
    }

    public function testUserCannotWriteTheCategories(): void
    {
        $id = $this->categoryId('Jardin');
        $before = $this->countRows(Category::class);

        $this->send('POST', '/api/categories', ['name' => 'Bureau', 'slug' => 'bureau'], 'alice@example.com');
        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);
        $this->send('PUT', '/api/categories/'.$id, ['name' => 'Autre', 'slug' => 'autre'], 'alice@example.com');
        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);
        $this->send('DELETE', '/api/categories/'.$id, null, 'alice@example.com');
        $this->assertProblem(403, 'Accès refusé.', apiPlatformDebugTrace: true);

        self::assertSame($before, $this->countRows(Category::class));
    }

    public function testAnonymousWriteIs401(): void
    {
        $this->send('POST', '/api/categories', ['name' => 'Bureau', 'slug' => 'bureau']);
        $this->assertProblem(401, 'Jeton d\'accès requis.');
        $this->send('DELETE', '/api/categories/'.$this->categoryId('Jardin'));
        $this->assertProblem(401, 'Jeton d\'accès requis.');
    }

    public function testAdminCreatesUpdatesAndDeletes(): void
    {
        $created = $this->send('POST', '/api/categories', ['name' => 'Bureau', 'slug' => 'bureau'], 'admin@example.com')->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('location', $created['@id']);
        self::assertSame('Bureau', $created['name']);

        $updated = $this->send('PUT', $created['@id'], ['name' => 'Bureau et école', 'slug' => 'bureau-ecole'], 'admin@example.com')->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame('bureau-ecole', $updated['slug']);

        $this->send('DELETE', $created['@id'], null, 'admin@example.com');

        self::assertResponseStatusCodeSame(204);
        $this->send('GET', $created['@id']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testValidationErrorsAre422WithViolations(): void
    {
        $this->send('POST', '/api/categories', ['name' => '   ', 'slug' => 'Pas un slug'], 'admin@example.com');

        self::assertResponseStatusCodeSame(422);
        $paths = array_column($this->client->getResponse()?->toArray(false)['violations'] ?? [], 'propertyPath');
        sort($paths);
        self::assertSame(['name', 'slug'], $paths);

        $this->send('POST', '/api/categories', ['name' => str_repeat('a', 81), 'slug' => 'long'], 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
    }

    public function testNameAndSlugAreUnique(): void
    {
        $before = $this->countRows(Category::class);

        $this->send('POST', '/api/categories', ['name' => 'Maison', 'slug' => 'autre'], 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name'], array_column($this->client->getResponse()?->toArray(false)['violations'] ?? [], 'propertyPath'));

        $this->send('POST', '/api/categories', ['name' => 'Autre', 'slug' => 'maison'], 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['slug'], array_column($this->client->getResponse()?->toArray(false)['violations'] ?? [], 'propertyPath'));

        // Renommer une catégorie en une autre existante : même refus ; la garder telle quelle : accepté.
        $id = $this->categoryId('Jardin');
        $this->send('PUT', '/api/categories/'.$id, ['name' => 'Cuisine', 'slug' => 'jardin'], 'admin@example.com');
        self::assertResponseStatusCodeSame(422);
        $this->send('PUT', '/api/categories/'.$id, ['name' => 'Jardin', 'slug' => 'jardin'], 'admin@example.com');
        self::assertResponseStatusCodeSame(200);

        self::assertSame($before, $this->countRows(Category::class));
    }

    public function testDeletingAnEmptyCategoryIs204(): void
    {
        $id = $this->categoryId('Jardin');
        $this->entityManager()->createQuery('DELETE FROM '.Product::class.' p WHERE p.category = :c')->setParameter('c', $id)->execute();

        $this->send('DELETE', '/api/categories/'.$id, null, 'admin@example.com');

        self::assertResponseStatusCodeSame(204);
    }

    public function testDeletingANonEmptyCategoryIs409(): void
    {
        $id = $this->categoryId('Jardin');

        $this->send('DELETE', '/api/categories/'.$id, null, 'admin@example.com');

        $this->assertProblem(409, 'La catégorie contient encore des produits.', apiPlatformDebugTrace: true);
        $this->send('GET', '/api/categories/'.$id);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(12, $this->countRows(Product::class));
    }

    public function testUnknownCategoryIs404(): void
    {
        $this->send('GET', '/api/categories/99999999999');
        $this->assertProblemStatus(404);
        $this->send('GET', '/api/categories/abc');
        $this->assertProblemStatus(404);
        $this->send('GET', '/api/categories/123456789');
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
    }
}
