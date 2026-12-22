<?php

namespace App\Tests\Api;

use App\Entity\Category;
use App\Entity\Product;
use Symfony\Component\Clock\DatePoint;

/**
 * Filtres, tri et pagination de GET /api/products, d'après les 12 produits de démonstration.
 */
final class ProductFilterTest extends CatalogueTestCase
{
    /**
     * @param array<string, mixed> $query
     *
     * @return list<string> les noms des produits, dans l'ordre reçu
     */
    private function names(array $query): array
    {
        $list = $this->send('GET', '/api/products?'.http_build_query($query), accept: self::PLAIN_JSON)->toArray();
        self::assertResponseStatusCodeSame(200);

        return array_column($list, 'name');
    }

    public function testFilterByName(): void
    {
        self::assertSame(['Bougie de cire de soja'], $this->names(['name' => 'bougie']));
        // Sans tenir compte de la casse, au milieu du nom.
        self::assertSame(['Carnet à points A5'], $this->names(['name' => 'ARNET']));
        // Aucun résultat : une liste vide, pas une erreur.
        self::assertSame([], $this->names(['name' => 'introuvable']));
    }

    public function testNameFilterTreatsLikeWildcardsAsText(): void
    {
        self::assertSame([], $this->names(['name' => '%']));
        self::assertSame([], $this->names(['name' => '_']));
    }

    public function testFilterByCategory(): void
    {
        self::assertSame(
            ['Planche à découper en hêtre', 'Couteau d\'office', 'Théière en fonte'],
            $this->names(['category' => $this->categoryIri('Cuisine')]),
        );
    }

    public function testFilterByPriceRange(): void
    {
        self::assertSame(['Stylo plume', 'Sécateur de précision'], $this->names(['priceCents' => ['gte' => 2000, 'lte' => 3000], 'order' => ['priceCents' => 'asc']]));
        self::assertSame(['Plaid en laine'], $this->names(['priceCents' => ['gt' => 5500]]));
        self::assertSame(['Carnet à points A5', 'Graines de basilic'], $this->names(['priceCents' => ['lte' => 590], 'order' => ['priceCents' => 'asc']]));
    }

    public function testFilterByNameCategoryAndPrice(): void
    {
        self::assertSame(
            ['Trousse en toile', 'Stylo plume'],
            $this->names(['category' => $this->categoryIri('Papeterie'), 'priceCents' => ['gte' => 1000], 'order' => ['priceCents' => 'asc']]),
        );
        self::assertSame(['Stylo plume'], $this->names(['category' => $this->categoryIri('Papeterie'), 'name' => 'plume', 'priceCents' => ['gte' => 1000]]));
        self::assertSame([], $this->names(['category' => $this->categoryIri('Jardin'), 'name' => 'plume']));
    }

    public function testFilterByStock(): void
    {
        // Pas de filtre natif sur un champ calculé : « en stock » s'écrit stock[gt]=0.
        $inStock = $this->names(['stock' => ['gt' => 0], 'itemsPerPage' => 50]);
        self::assertCount(11, $inStock);
        self::assertNotContains('Trousse en toile', $inStock);

        self::assertSame(['Trousse en toile'], $this->names(['stock' => ['lte' => 0]]));
    }

    public function testSortByDeclaredFields(): void
    {
        self::assertSame('Plaid en laine', $this->names(['order' => ['priceCents' => 'desc']])[0]);
        self::assertSame('Arrosoir en zinc', $this->names(['order' => ['name' => 'asc']])[0]);
        self::assertSame('Trousse en toile', $this->names(['order' => ['name' => 'desc']])[0]);
    }

    public function testSortByCreationDate(): void
    {
        // Les 12 produits de démonstration ont la même date : deux produits datés autrement la rendent observable.
        $category = $this->entityManager()->find(Category::class, $this->categoryId('Jardin'));
        self::assertNotNull($category);
        $this->entityManager()->persist(new Product('Le plus ancien', $category, 100, 1, new DatePoint('2026-11-01 08:00:00 UTC')));
        $this->entityManager()->persist(new Product('Le plus récent', $category, 100, 1, new DatePoint('2026-12-15 08:00:00 UTC')));
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        $newestFirst = $this->names(['order' => ['createdAt' => 'desc'], 'itemsPerPage' => 50]);
        $oldestFirst = $this->names(['order' => ['createdAt' => 'asc'], 'itemsPerPage' => 50]);

        self::assertSame('Le plus récent', $newestFirst[0]);
        self::assertSame('Le plus ancien', $newestFirst[14 - 1]);
        self::assertSame('Le plus ancien', $oldestFirst[0]);
        self::assertSame('Le plus récent', $oldestFirst[14 - 1]);
    }

    public function testSortIsLimitedToDeclaredFields(): void
    {
        // Constat (API Platform 5.1) : un champ de tri non déclaré est ignoré, sans erreur ; l'ordre reste celui par défaut (par id).
        $default = $this->names([]);

        self::assertSame($default, $this->names(['order' => ['stock' => 'asc']]));
        self::assertSame($default, $this->names(['order' => ['stock' => 'desc']]));
        self::assertSame($default, $this->names(['order' => ['category' => 'asc']]));
        // Le tri par stock n'a donc pas eu lieu : le premier de la liste par id n'est pas le moins fourni.
        self::assertSame('Carnet à points A5', $default[0]);
    }

    public function testInvalidFilterValuesNeverGive500(): void
    {
        $requests = [
            ['priceCents' => ['gte' => 'abc']],
            ['priceCents' => ['bogus' => 3]],
            ['priceCents' => 'abc'],
            ['category' => '/api/categories/999999'],
            // Plus de neuf chiffres : l'IRI n'est plus une route, elle ne doit jamais arriver à la base.
            ['category' => '/api/categories/99999999999'],
            ['category' => '999999'],
            ['category' => 'abc'],
            ['category' => ['a', 'b']],
            ['name' => ['x']],
            ['order' => ['priceCents' => 'sideways']],
            ['order' => 'priceCents'],
            ['page' => 'abc'],
            ['page' => '0'],
            ['page' => '-3'],
            ['page' => '99999999999999999999'],
            ['itemsPerPage' => 'abc'],
            ['itemsPerPage' => '0'],
            ['itemsPerPage' => '-1'],
            ['stock' => ['gt' => 'x']],
            ['unknown' => 'x'],
        ];

        foreach ($requests as $query) {
            $this->send('GET', '/api/products?'.http_build_query($query), accept: self::PLAIN_JSON);
            $status = $this->client->getResponse()?->getStatusCode();
            self::assertContains($status, [200, 400, 404, 422], \sprintf('?%s a répondu %s.', http_build_query($query), $status));
        }
    }

    public function testInvalidFilterValuesAreIgnoredOrRefusedAsDocumented(): void
    {
        // Constats figés pour la documentation (API Platform 5.1, PostgreSQL).
        $all = $this->names(['itemsPerPage' => 50]);

        // IRI inexistante : un filtre qui ne trouve rien, donc une liste vide.
        self::assertSame([], $this->names(['category' => '/api/categories/999999']));
        self::assertSame([], $this->names(['category' => '/api/categories/99999999999']));
        // Un identifiant seul n'est pas une IRI : même résultat vide.
        self::assertSame([], $this->names(['category' => $this->categoryId('Cuisine')]));
        // Un nombre invalide dans une borne est ignoré : tous les produits.
        self::assertCount(12, $all);
        self::assertSame($all, $this->names(['priceCents' => ['gte' => 'abc'], 'itemsPerPage' => 50]));
        // Une valeur de tri inconnue est refusée.
        $this->send('GET', '/api/products?order[priceCents]=sideways', accept: self::PLAIN_JSON);
        self::assertResponseStatusCodeSame(422);
        // Une page invalide (illisible ou inférieure à 1) est refusée en 400.
        $this->send('GET', '/api/products?page=abc', accept: self::PLAIN_JSON);
        self::assertResponseStatusCodeSame(400);
        // itemsPerPage invalide ou nul : ni erreur ni élément (200, liste vide) ; ce n'est pas une 500.
        self::assertSame([], $this->names(['itemsPerPage' => 0]));
    }

    public function testItemsPerPageIsCappedAt50(): void
    {
        $this->addProducts(45);

        self::assertCount(10, $this->names([]));
        self::assertCount(20, $this->names(['itemsPerPage' => 20]));
        self::assertCount(50, $this->names(['itemsPerPage' => 10000]));
        self::assertCount(50, $this->names(['itemsPerPage' => 50]));
    }

    public function testPaginationInJsonLd(): void
    {
        $first = $this->send('GET', '/api/products')->toArray();

        self::assertSame(12, $first['totalItems']);
        self::assertCount(10, $first['member']);
        self::assertSame('/api/products?page=1', $first['view']['first']);
        self::assertSame('/api/products?page=2', $first['view']['next']);
        self::assertSame('/api/products?page=2', $first['view']['last']);
        self::assertArrayNotHasKey('previous', $first['view']);

        $second = $this->send('GET', '/api/products?page=2')->toArray();

        self::assertCount(2, $second['member']);
        self::assertArrayNotHasKey('next', $second['view']);
        self::assertSame('/api/products?page=1', $second['view']['previous']);
    }

    public function testPageBeyondTheLastIsEmpty(): void
    {
        $page = $this->send('GET', '/api/products?page=3')->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $page['member']);
        self::assertSame(12, $page['totalItems']);
    }

    private function addProducts(int $count): void
    {
        $category = $this->entityManager()->find(Category::class, $this->categoryId('Jardin'));
        self::assertNotNull($category);
        for ($i = 1; $i <= $count; ++$i) {
            $this->entityManager()->persist(new Product('Extra '.$i, $category, 100, 1, new DatePoint()));
        }
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }
}
