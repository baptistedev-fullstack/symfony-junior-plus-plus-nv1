<?php

namespace App\Tests\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use ApiPlatform\Validator\ValidatorInterface;
use App\Entity\Category;
use App\Entity\Favorite;
use App\Entity\Product;
use App\Entity\User;
use App\State\FavoriteOwnerProcessor;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Le produit supprimé (par un admin) entre la validation du favori, qui a résolu son IRI, et le flush : la clé
 * étrangère de la base refuse l'INSERT. Cette course ne se provoque pas de façon fiable par HTTP, d'où cet essai
 * avec un processeur interne qui échoue, comme dans CatalogueWriteProcessorTest. Elle doit donner une 422 sur
 * « product », comme un produit inexistant, jamais une 500.
 */
final class FavoriteOwnerProcessorTest extends TestCase
{
    public function testAForeignKeyViolationAtFlushIsA422OnProduct(): void
    {
        $user = new User('alice@example.com', 'haché', new DatePoint());
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'api', $user->getRoles()));
        $container = new Container();
        $container->set('security.token_storage', $tokenStorage);

        $processor = new FavoriteOwnerProcessor(self::failing(new ForeignKeyConstraintViolationException(self::driverException(), null)), new Security($container), self::passingValidator());

        try {
            $processor->process(new Favorite(new Product('Gomme', new Category('Maison', 'maison'), 100, 1)), new Post());
            self::fail('Une ValidationException était attendue.');
        } catch (ValidationException $exception) {
            $violations = array_map(
                static fn ($violation): array => [$violation->getPropertyPath(), $violation->getMessage()],
                iterator_to_array($exception->getConstraintViolationList()),
            );
            self::assertSame([['product', Favorite::MISSING_PRODUCT_MESSAGE]], $violations);
            self::assertInstanceOf(ForeignKeyConstraintViolationException::class, $exception->getPrevious());
        }
    }

    private static function driverException(): DriverException
    {
        return new class('violation') extends \Exception implements DriverException {
            public function getSQLState(): ?string
            {
                return null;
            }
        };
    }

    /**
     * @return ProcessorInterface<Favorite, Favorite>
     */
    private static function failing(\Throwable $exception): ProcessorInterface
    {
        return new class($exception) implements ProcessorInterface {
            public function __construct(private readonly \Throwable $exception)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Favorite
            {
                throw $this->exception;
            }
        };
    }

    private static function passingValidator(): ValidatorInterface
    {
        return new class implements ValidatorInterface {
            public function validate(object $data, array $context = []): void
            {
            }
        };
    }
}
