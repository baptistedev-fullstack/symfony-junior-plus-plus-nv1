<?php

namespace App\Tests\Api;

/**
 * Les favoris : chaque compte ne voit, ne crée et ne supprime que les siens. Le favori d'un autre compte répond
 * 404, comme un identifiant qui n'existe pas (un 403 confirmerait son existence).
 */
final class FavoriteTest extends CatalogueTestCase
{
    private const string ALICE = 'alice@example.com';
    private const string BOB = 'bob@example.com';

    public function testUserSeesOnlyTheirFavorites(): void
    {
        $this->addFavorite('Stylo plume', self::ALICE);
        $this->addFavorite('Tasse en grès', self::ALICE);
        $this->addFavorite('Arrosoir en zinc', self::BOB);

        $alice = $this->send('GET', '/api/favorites', null, self::ALICE)->toArray();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, $alice['totalItems']);
        self::assertSame(
            [$this->productIri('Stylo plume'), $this->productIri('Tasse en grès')],
            array_column($alice['member'], 'product'),
        );

        $bob = $this->send('GET', '/api/favorites', null, self::BOB, self::PLAIN_JSON)->toArray();

        self::assertSame([$this->productIri('Arrosoir en zinc')], array_column($bob, 'product'));
        foreach ([...$alice['member'], ...$bob] as $favorite) {
            self::assertArrayNotHasKey('owner', $favorite);
        }
    }

    public function testOwnerIsSetByTheServer(): void
    {
        $bobId = $this->user(self::BOB)->getId();

        $created = $this->send('POST', '/api/favorites', [
            'product' => $this->productIri('Stylo plume'),
            'owner' => '/api/users/'.$bobId,
        ], self::ALICE)->toArray();

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['@context', '@id', '@type', 'id', 'createdAt', 'product'], array_keys($created));
        self::assertSame($this->productIri('Stylo plume'), $created['product']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $created['createdAt']);
        self::assertSame(
            $this->user(self::ALICE)->getId(),
            (int) $this->entityManager()->getConnection()->fetchOne('SELECT owner_id FROM favorite WHERE id = ?', [$created['id']]),
        );
        self::assertSame(0, $this->send('GET', '/api/favorites', null, self::BOB)->toArray()['totalItems']);
    }

    public function testSomeoneElsesFavoriteIs404(): void
    {
        $bobs = $this->addFavorite('Stylo plume', self::BOB);

        $this->send('GET', '/api/favorites/'.$bobs, null, self::ALICE);
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
        $this->send('DELETE', '/api/favorites/'.$bobs, null, self::ALICE);
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
        // Même réponse qu'un identifiant qui n'existe pas.
        $this->send('GET', '/api/favorites/123456789', null, self::ALICE);
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);

        // Le favori de Bob est intact, et Bob y a accès.
        $this->send('GET', '/api/favorites/'.$bobs, null, self::BOB);
        self::assertResponseStatusCodeSame(200);
        $this->send('DELETE', '/api/favorites/'.$bobs, null, self::BOB);
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', '/api/favorites/'.$bobs, null, self::BOB);
        self::assertResponseStatusCodeSame(404);
    }

    public function testDuplicateFavoriteIs422(): void
    {
        $first = $this->addFavorite('Stylo plume', self::ALICE);

        $this->send('POST', '/api/favorites', ['product' => $this->productIri('Stylo plume')], self::ALICE);

        self::assertResponseStatusCodeSame(422);
        $response = $this->client->getResponse();
        self::assertNotNull($response);
        self::assertStringStartsWith('application/problem+json', $response->getHeaders(false)['content-type'][0] ?? '');
        $violations = $response->toArray(false)['violations'] ?? [];
        self::assertSame([['product', 'Ce produit est déjà dans vos favoris.']], array_map(
            static fn (array $violation): array => [$violation['propertyPath'] ?? null, $violation['message'] ?? null],
            $violations,
        ));
        self::assertSame(1, $this->countFavorites());

        // Le même produit reste permis à un autre compte. Son identifiant suit directement le premier : le doublon a
        // été refusé par la validation (#[UniqueEntity]), sans INSERT ; un INSERT refusé par la base aurait consommé
        // un numéro de la séquence (la contrainte unique attrapée au flush n'est que le filet des ajouts simultanés).
        // Hypothèse : rien d'autre n'insère dans « favorite » entre les deux POST. Vrai tant que la suite tourne en
        // séquence ; des tests en parallèle sur la même base (paratest) casseraient cette assertion.
        self::assertSame($first + 1, $this->addFavorite('Stylo plume', self::BOB));
        self::assertSame(2, $this->countFavorites());
    }

    public function testInvalidProductIs422(): void
    {
        // Sans produit, produit inexistant, ou identifiant trop grand pour la colonne integer (l'IRI ne désigne
        // aucune route, la base n'est jamais interrogée) : 422 sur « product », jamais une 500.
        foreach ([[], ['product' => '/api/products/123456789'], ['product' => '/api/products/99999999999'], ['product' => 'abc']] as $body) {
            $this->send('POST', '/api/favorites', $body, self::ALICE);

            self::assertResponseStatusCodeSame(422, json_encode($body, \JSON_THROW_ON_ERROR));
            self::assertSame(['product'], array_column($this->client->getResponse()?->toArray(false)['violations'] ?? [], 'propertyPath'));
        }
        self::assertSame(0, $this->countFavorites());
    }

    public function testUnknownFavoriteIs404(): void
    {
        $this->send('GET', '/api/favorites/0', null, self::ALICE);
        $this->assertProblem(404, 'Not Found', apiPlatformDebugTrace: true);
        // Au-delà de neuf chiffres : refusé par le routeur, jamais une 500 de la base.
        $this->send('GET', '/api/favorites/99999999999', null, self::ALICE);
        $this->assertProblemStatus(404);
        $this->send('DELETE', '/api/favorites/99999999999', null, self::ALICE);
        $this->assertProblemStatus(404);
        $this->send('GET', '/api/favorites/abc', null, self::ALICE);
        $this->assertProblemStatus(404);
    }

    public function testAnonymousIs401(): void
    {
        $id = $this->addFavorite('Stylo plume', self::ALICE);

        $this->send('GET', '/api/favorites');
        $this->assertProblem(401, 'Jeton d\'accès requis.');
        $this->send('GET', '/api/favorites/'.$id);
        $this->assertProblem(401, 'Jeton d\'accès requis.');
        $this->send('POST', '/api/favorites', ['product' => $this->productIri('Tasse en grès')]);
        $this->assertProblem(401, 'Jeton d\'accès requis.');
        $this->send('DELETE', '/api/favorites/'.$id);
        $this->assertProblem(401, 'Jeton d\'accès requis.');
        self::assertSame(1, $this->countFavorites());
    }

    public function testDeletingAProductRemovesItsFavorites(): void
    {
        $this->addFavorite('Stylo plume', self::ALICE);
        $this->addFavorite('Stylo plume', self::BOB);
        $this->addFavorite('Tasse en grès', self::ALICE);

        $this->send('DELETE', $this->productIri('Stylo plume'), null, 'admin@example.com');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->countFavorites());
        $alice = $this->send('GET', '/api/favorites', null, self::ALICE)->toArray();
        self::assertSame([$this->productIri('Tasse en grès')], array_column($alice['member'], 'product'));
    }

    /**
     * Ajoute un favori par l'API.
     *
     * @return int son identifiant
     */
    private function addFavorite(string $productName, string $email): int
    {
        $created = $this->send('POST', '/api/favorites', ['product' => $this->productIri($productName)], $email)->toArray();
        self::assertResponseStatusCodeSame(201);
        self::assertIsInt($created['id'] ?? null);

        return $created['id'];
    }

    private function productIri(string $name): string
    {
        return '/api/products/'.$this->productId($name);
    }

    private function countFavorites(): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM favorite');
    }
}
