<?php

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use ApiPlatform\Validator\ValidatorInterface;
use App\Entity\Favorite;
use App\Entity\User;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Création d'un favori (POST /api/favorites) : le propriétaire est le compte connecté, quoi que dise le corps,
 * puis le persist d'API Platform.
 *
 * API Platform valide avant ce processeur, quand le propriétaire n'est pas encore connu : #[UniqueEntity] n'y voit
 * qu'un propriétaire nul et passe. La validation est donc rejouée ici, une fois le propriétaire fixé : un doublon
 * donne 422. Entre cette vérification et le flush, un ajout simultané du même produit peut gagner la course : la
 * contrainte unique de la base tranche, et sa violation, attrapée au flush, donne la même 422, jamais une 500.
 * De même, un produit supprimé par un admin entre la validation (son IRI a été résolue) et le flush : la clé
 * étrangère refuse l'INSERT, et sa violation donne une 422 sur « product », comme un produit inexistant.
 *
 * @implements ProcessorInterface<Favorite, Favorite>
 */
final readonly class FavoriteOwnerProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<Favorite, Favorite> $persistProcessor
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private Security $security,
        private ValidatorInterface $validator,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Favorite
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            // Impossible : l'opération exige ROLE_USER, que seul un compte de l'application porte.
            throw new \LogicException('Un favori ne se crée que pour un compte connecté.');
        }
        $data->setOwner($user);
        $this->validator->validate($data, $operation->getValidationContext() ?? []);

        try {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        } catch (UniqueConstraintViolationException $exception) {
            // La violation que #[UniqueEntity] aurait donnée : même champ, même message, même code.
            $duplicate = new ConstraintViolation(Favorite::DUPLICATE_MESSAGE, Favorite::DUPLICATE_MESSAGE, [], $data, 'product', $data->getProduct(), code: UniqueEntity::NOT_UNIQUE_ERROR);

            throw new ValidationException(new ConstraintViolationList([$duplicate]), previous: $exception);
        } catch (ForeignKeyConstraintViolationException $exception) {
            $missing = new ConstraintViolation(Favorite::MISSING_PRODUCT_MESSAGE, Favorite::MISSING_PRODUCT_MESSAGE, [], $data, 'product', null);

            throw new ValidationException(new ConstraintViolationList([$missing]), previous: $exception);
        }
    }
}
