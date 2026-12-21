<?php

namespace App\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use App\Entity\User;
use App\Kernel;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les erreurs de l'API avec un noyau de production (APP_ENV=prod, APP_DEBUG=0) : mêmes statuts, même format,
 * jamais de trace ni de nom de classe, et le 403 reste « Accès refusé. » en français. Le noyau de test est en
 * debug, où API Platform ajoute sa trace : seul ce test prouve qu'elle n'existe pas en production.
 *
 * Le noyau de production ouvre sa propre connexion : les comptes (et le produit et le favori du test des favoris)
 * sont écrits pour de bon (#[SkipDatabaseRollback]) et supprimés avant et après chaque test.
 */
final class ProductionErrorsTest extends ApiTestCase
{
    private const string USER = 'prod-user@example.com';
    private const string ADMIN = 'prod-admin@example.com';
    private const string CATEGORY = 'Production';
    private const string PRODUCT = 'Produit de production';

    private string $cacheDir = '';
    private string $databaseUrl = '';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->removeTestData();

        // Un noyau de production ne reconstruit jamais son cache seul : un dossier neuf pour ce test, jamais obsolète,
        // partagé par ses requêtes (le limiteur de connexion y garde ses compteurs).
        $this->cacheDir = sys_get_temp_dir().'/junior-plus-plus-nv1-prod-'.bin2hex(random_bytes(4));
        // Le noyau de production vise la base « app » ; les comptes sont dans la base de test (suffixe « _test »).
        $this->databaseUrl = (string) ($_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL'));
        $testUrl = preg_replace('#^([^/]*//[^/]*/)[^?]*#', '$1'.$this->connection()->getDatabase(), $this->databaseUrl);
        self::assertNotNull($testUrl);
        $this->setDatabaseUrl($testUrl);
    }

    protected function tearDown(): void
    {
        $this->setDatabaseUrl($this->databaseUrl);
        (new Filesystem())->remove($this->cacheDir);
        if (self::$booted) {
            $connection = $this->connection();
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->removeTestData();
        }
        parent::tearDown();
    }

    #[SkipDatabaseRollback]
    public function testErrorsAreProblemJsonWithoutTraceInProduction(): void
    {
        $user = $this->createAccount(self::USER, []);
        $admin = $this->createAccount(self::ADMIN, ['ROLE_ADMIN']);
        $product = ['name' => '', 'priceCents' => -1, 'stock' => 1, 'category' => '/api/categories/1'];

        $forbidden = $this->request('POST', '/api/products', $product, $user);
        $invalid = $this->request('POST', '/api/products', $product, $admin);
        $missing = $this->request('GET', '/api/products/123456789');
        $unknownRoute = $this->request('GET', '/api/nothing-here');
        $wrongMethod = $this->request('DELETE', '/api/products', null, $admin);
        $wrongType = $this->request('POST', '/api/products', $product, $admin, 'application/xml');
        $anonymous = $this->request('POST', '/api/products', $product);

        self::assertSame([403, 'Accès refusé.'], [$forbidden->getStatusCode(), json_decode((string) $forbidden->getContent(), true)['detail']]);
        self::assertSame([401, 'Jeton d\'accès requis.'], [$anonymous->getStatusCode(), json_decode((string) $anonymous->getContent(), true)['detail']]);
        foreach ([[$invalid, 422], [$missing, 404], [$unknownRoute, 404], [$wrongMethod, 405], [$wrongType, 415], [$forbidden, 403], [$anonymous, 401]] as [$response, $status]) {
            self::assertProblem($response, $status);
            self::assertStringNotContainsString('Junior', (string) $response->getContent());
        }
    }

    /**
     * Les routes d'authentification (réponses des événements Lexik et Gesdinet, exceptions du routeur) : le même
     * format, sans trace ni classe. handle_symfony_errors est global : il touche aussi ces routes.
     */
    #[SkipDatabaseRollback]
    public function testAuthenticationErrorsAreProblemJsonWithoutTraceInProduction(): void
    {
        $badLogin = $this->request('POST', '/api/auth/login', ['email' => 'inconnu@example.com', 'password' => 'x']);
        $noToken = $this->request('GET', '/api/me');
        $badRefresh = $this->request('POST', '/api/auth/refresh', ['refresh_token' => 'inconnu']);
        $logoutWithoutToken = $this->request('POST', '/api/auth/logout', []);
        $getLogout = $this->request('GET', '/api/auth/logout');
        $getLogin = $this->request('GET', '/api/auth/login');
        for ($i = 0; $i < 6; ++$i) {
            $throttled = $this->request('POST', '/api/auth/login', ['email' => 'trop@example.com', 'password' => 'x']);
        }

        foreach ([[$badLogin, 401], [$noToken, 401], [$badRefresh, 401], [$logoutWithoutToken, 400], [$getLogout, 405], [$getLogin, 405], [$throttled, 429]] as [$response, $status]) {
            self::assertProblem($response, $status);
        }
        self::assertSame('Identifiants invalides.', json_decode((string) $badLogin->getContent(), true)['detail']);
        self::assertMatchesRegularExpression('/^\d+$/', (string) $throttled->headers->get('Retry-After'));
    }

    /**
     * Le favori d'un autre compte : 404, au même corps, octet pour octet, qu'un identifiant qui n'existe pas. Rien ne
     * dit qu'il existe.
     */
    #[SkipDatabaseRollback]
    public function testSomeoneElsesFavoriteIsAPlain404InProduction(): void
    {
        $user = $this->createAccount(self::USER, []);
        $admin = $this->createAccount(self::ADMIN, ['ROLE_ADMIN']);
        $favoriteId = $this->createFavorite($admin);

        $someoneElses = $this->request('GET', '/api/favorites/'.$favoriteId, null, $user);
        $deleteSomeoneElses = $this->request('DELETE', '/api/favorites/'.$favoriteId, null, $user);
        $missing = $this->request('GET', '/api/favorites/123456789', null, $user);
        $deleteMissing = $this->request('DELETE', '/api/favorites/123456789', null, $user);

        foreach ([$someoneElses, $deleteSomeoneElses, $missing, $deleteMissing] as $response) {
            self::assertProblem($response, 404);
        }
        self::assertSame((string) $missing->getContent(), (string) $someoneElses->getContent());
        self::assertSame((string) $deleteMissing->getContent(), (string) $deleteSomeoneElses->getContent());
        self::assertSame((string) $missing->getContent(), (string) $deleteSomeoneElses->getContent());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM favorite WHERE id = ?', [$favoriteId]));
    }

    private static function assertProblem(Response $response, int $status): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame($status, $body['status']);
        self::assertArrayNotHasKey('trace', $body, (string) $response->getContent());
        self::assertArrayNotHasKey('class', $body, (string) $response->getContent());
    }

    /**
     * @param array<mixed>|null $json
     */
    private function request(string $method, string $path, ?array $json = null, ?User $as = null, string $contentType = 'application/json'): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/ld+json'];
        if (null !== $json) {
            $server['CONTENT_TYPE'] = $contentType;
        }
        if (null !== $as) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.static::getContainer()->get(JWTTokenManagerInterface::class)->create($as);
        }

        $kernel = new class('prod', false, $this->cacheDir) extends Kernel {
            public function __construct(string $environment, bool $debug, private readonly string $cacheDir)
            {
                parent::__construct($environment, $debug);
            }

            public function getCacheDir(): string
            {
                return $this->cacheDir;
            }
        };
        $request = Request::create($path, $method, server: $server, content: null === $json ? null : json_encode($json, \JSON_THROW_ON_ERROR));
        try {
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
        } finally {
            $kernel->shutdown();
        }

        return $response;
    }

    /**
     * @param list<string> $roles
     */
    private function createAccount(string $email, array $roles): User
    {
        $user = new User($email, '', new DatePoint());
        $user->setPassword('inutilisé : ce compte ne se connecte jamais');
        $user->setRoles($roles);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    /**
     * Un produit et le favori qu'en a fait $owner.
     *
     * @return int l'identifiant du favori
     */
    private function createFavorite(User $owner): int
    {
        $connection = $this->connection();
        $connection->executeStatement('INSERT INTO category (name, slug) VALUES (?, ?)', [self::CATEGORY, 'production']);
        $connection->executeStatement(
            'INSERT INTO product (name, category_id, price_cents, stock, created_at, updated_at) SELECT ?, id, 100, 1, now(), now() FROM category WHERE name = ?',
            [self::PRODUCT, self::CATEGORY],
        );
        $connection->executeStatement(
            'INSERT INTO favorite (owner_id, product_id, created_at) SELECT ?, id, now() FROM product WHERE name = ?',
            [$owner->getId(), self::PRODUCT],
        );

        return (int) $connection->fetchOne('SELECT id FROM favorite WHERE owner_id = ?', [$owner->getId()]);
    }

    private function removeTestData(): void
    {
        $connection = $this->connection();
        // Les favoris suivent, par les clés étrangères ON DELETE CASCADE.
        $connection->executeStatement('DELETE FROM product WHERE name = ?', [self::PRODUCT]);
        $connection->executeStatement('DELETE FROM category WHERE name = ?', [self::CATEGORY]);
        $connection->executeStatement('DELETE FROM "user" WHERE email IN (?, ?)', [self::USER, self::ADMIN]);
    }

    private function setDatabaseUrl(string $url): void
    {
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $url;
        putenv('DATABASE_URL='.$url);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
