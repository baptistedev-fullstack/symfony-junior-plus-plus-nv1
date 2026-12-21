<?php

namespace App\Tests\Api;

use App\Entity\Category;
use App\Entity\Product;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Aides des tests du catalogue : les données de démonstration (4 catégories, 12 produits), des requêtes JSON
 * avec ou sans jeton, et la recherche d'un identifiant par le nom.
 */
abstract class CatalogueTestCase extends AuthTestCase
{
    public const string JSON_LD = 'application/ld+json';
    public const string PLAIN_JSON = 'application/json';

    /**
     * @param array<mixed>|null $json  corps envoyé en JSON
     * @param string|null       $email compte connecté (jeton créé directement), ou null pour une requête anonyme
     */
    protected function send(string $method, string $uri, ?array $json = null, ?string $email = null, string $accept = self::JSON_LD, string $contentType = self::PLAIN_JSON): ResponseInterface
    {
        $options = null === $email ? [] : $this->bearer($email);
        $options['headers'] = ['Accept' => $accept];
        if (null !== $json) {
            $options['json'] = $json;
            $options['headers']['Content-Type'] = $contentType;
        }

        return $this->client->request($method, $uri, $options);
    }

    /**
     * Les erreurs du catalogue sont rendues par API Platform, qui ajoute sa trace en debug (noyau de test) :
     * la trace y est tolérée ici, et seulement ici ; ProductionErrorsTest prouve qu'elle n'existe pas en production.
     */
    protected function assertProblem(int $status, string $detail, bool $apiPlatformDebugTrace = true): void
    {
        parent::assertProblem($status, $detail, $apiPlatformDebugTrace);
    }

    protected function categoryId(string $name): int
    {
        $category = $this->entityManager()->getRepository(Category::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Category::class, $category, \sprintf('Catégorie « %s » absente des données de démonstration.', $name));

        return (int) $category->getId();
    }

    protected function categoryIri(string $name): string
    {
        return '/api/categories/'.$this->categoryId($name);
    }

    protected function productId(string $name): int
    {
        $product = $this->entityManager()->getRepository(Product::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Product::class, $product, \sprintf('Produit « %s » absent des données de démonstration.', $name));

        return (int) $product->getId();
    }

    /**
     * @param class-string $class
     */
    protected function countRows(string $class): int
    {
        return $this->entityManager()->getRepository($class)->count([]);
    }

    /**
     * @return array<mixed>
     */
    protected function validProduct(string $categoryName = 'Papeterie'): array
    {
        return [
            'name' => 'Gomme blanche',
            'description' => 'Ne laisse pas de traces.',
            'priceCents' => 150,
            'stock' => 40,
            'category' => $this->categoryIri($categoryName),
        ];
    }
}
