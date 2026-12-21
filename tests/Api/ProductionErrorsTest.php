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
 * jamais de trace ni de nom de classe, et le 403 reste « Accès refusé. » en français.
 *
 * Le noyau de production ouvre sa propre connexion : les comptes sont écrits pour de bon (#[SkipDatabaseRollback])
 * et supprimés avant et après chaque test.
 */
final class ProductionErrorsTest extends ApiTestCase
{
    private const string USER = 'prod-user@example.com';
    private const string ADMIN = 'prod-admin@example.com';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->removeAccounts();
    }

    protected function tearDown(): void
    {
        if (self::$booted) {
            $connection = $this->connection();
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->removeAccounts();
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
            self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
            self::assertStringStartsWith('application/problem+json', $response->headers->get('Content-Type', ''));
            $body = json_decode((string) $response->getContent(), true);
            self::assertIsArray($body);
            self::assertSame($status, $body['status']);
            self::assertArrayNotHasKey('trace', $body, (string) $response->getContent());
            self::assertArrayNotHasKey('class', $body, (string) $response->getContent());
            self::assertStringNotContainsString('Junior', (string) $response->getContent());
        }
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

        // Un noyau de production ne reconstruit jamais son cache seul : un dossier neuf à chaque test, jamais obsolète.
        $cacheDir = sys_get_temp_dir().'/junior-plus-plus-nv1-prod-'.bin2hex(random_bytes(4));
        // Le noyau de production vise la base « app » ; les comptes sont dans la base de test (suffixe « _test »).
        $databaseUrl = (string) ($_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL'));
        $testDatabase = $this->connection()->getDatabase();
        $testUrl = preg_replace('#^([^/]*//[^/]*/)[^?]*#', '$1'.$testDatabase, $databaseUrl);
        self::assertNotNull($testUrl);
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $testUrl;
        putenv('DATABASE_URL='.$testUrl);
        $kernel = new class('prod', false, $cacheDir) extends Kernel {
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
            $kernel->shutdown();
        } finally {
            (new Filesystem())->remove($cacheDir);
            $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $databaseUrl;
            putenv('DATABASE_URL='.$databaseUrl);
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

    private function removeAccounts(): void
    {
        $this->connection()->executeStatement('DELETE FROM "user" WHERE email IN (?, ?)', [self::USER, self::ADMIN]);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
