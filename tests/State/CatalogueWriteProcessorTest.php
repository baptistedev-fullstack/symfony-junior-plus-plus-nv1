<?php

namespace App\Tests\State;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Category;
use App\Entity\Product;
use App\State\CatalogueWriteProcessor;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Les conflits que seule la base peut trancher (course entre deux requêtes) : l'exception de la base devient un 409.
 * Le cas d'une course réelle est dans CatalogueConcurrencyTest ; l'unicité d'un nom ne se joue pas avec un verrou
 * posé par le test, d'où cet essai avec un processeur interne qui échoue.
 */
final class CatalogueWriteProcessorTest extends TestCase
{
    public function testAUniqueViolationAtFlushIsA409(): void
    {
        $processor = new CatalogueWriteProcessor(self::failing(new UniqueConstraintViolationException(self::driverException(), null)), self::unused());

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Une catégorie porte déjà ce nom ou cet identifiant d\'URL.');

        $processor->process(new Category('Maison', 'maison'), new Post());
    }

    public function testAForeignKeyViolationWhenDeletingACategoryIsA409(): void
    {
        $processor = new CatalogueWriteProcessor(self::unused(), self::failing(new ForeignKeyConstraintViolationException(self::driverException(), null)));

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('La catégorie contient encore des produits.');

        $processor->process(new Category('Maison', 'maison'), new Delete());
    }

    public function testAForeignKeyViolationWhenWritingAProductIsA409(): void
    {
        $processor = new CatalogueWriteProcessor(self::failing(new ForeignKeyConstraintViolationException(self::driverException(), null)), self::unused());

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('La catégorie du produit n\'existe plus.');

        $processor->process(new Product('Gomme', new Category('Maison', 'maison'), 100, 1), new Post());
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
     * @return ProcessorInterface<mixed, mixed>
     */
    private static function failing(\Throwable $exception): ProcessorInterface
    {
        return new class($exception) implements ProcessorInterface {
            public function __construct(private readonly \Throwable $exception)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                throw $this->exception;
            }
        };
    }

    /**
     * @return ProcessorInterface<mixed, mixed>
     */
    private static function unused(): ProcessorInterface
    {
        return new class implements ProcessorInterface {
            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                throw new \LogicException('Ce processeur ne doit pas être appelé.');
            }
        };
    }
}
