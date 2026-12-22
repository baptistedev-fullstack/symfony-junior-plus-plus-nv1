<?php

namespace App\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Category;
use App\Entity\Product;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Écritures du catalogue (Category et Product) : le persist ou le remove d'API Platform, avec les conflits que
 * la base arbitre en cas de concurrence rendus en 409 au lieu d'une 500.
 *
 * La validation (422) vérifie avant l'écriture ; entre elle et le flush, une autre requête peut gagner la course :
 * une catégorie supprimée alors qu'on lui ajoute un produit, un produit ajouté alors qu'on la supprime, deux
 * catégories créées avec le même nom. La clé étrangère et l'unicité de la base tranchent, ici attrapées au flush.
 *
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class CatalogueWriteProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $persistProcessor
     * @param ProcessorInterface<mixed, mixed> $removeProcessor
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private ProcessorInterface $removeProcessor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($operation instanceof DeleteOperationInterface) {
            return $this->guard($data, fn () => $this->removeProcessor->process($data, $operation, $uriVariables, $context));
        }

        if ($data instanceof Product && null !== $data->getId()) {
            $data->setUpdatedAt(new DatePoint());
        }

        return $this->guard($data, fn () => $this->persistProcessor->process($data, $operation, $uriVariables, $context));
    }

    /**
     * @param \Closure(): mixed $write
     */
    private function guard(mixed $data, \Closure $write): mixed
    {
        try {
            return $write();
        } catch (ForeignKeyConstraintViolationException) {
            throw new ConflictHttpException($data instanceof Category ? 'La catégorie contient encore des produits.' : 'La catégorie du produit n\'existe plus.');
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException($data instanceof Category ? 'Une catégorie porte déjà ce nom ou cet identifiant d\'URL.' : 'Un produit identique existe déjà.');
        }
    }
}
