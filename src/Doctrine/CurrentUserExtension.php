<?php

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Favorite;
use App\Entity\User;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Les favoris lus par API Platform (liste et élément, donc aussi avant un DELETE) sont ceux du compte connecté,
 * filtrés dans la requête SQL : le favori d'un autre compte n'est pas trouvé, et répond 404 comme un identifiant qui
 * n'existe pas. Un simple « security: object.getOwner() == user » répondrait 403, ce qui confirmerait son existence.
 * Autoconfigurée par ses interfaces : rien dans services.yaml.
 */
final readonly class CurrentUserExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(private Security $security)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->restrictToCurrentUser($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        $this->restrictToCurrentUser($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    private function restrictToCurrentUser(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass): void
    {
        if (Favorite::class !== $resourceClass) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            // La lecture précède le contrôle « security » de l'opération : sans compte, rien n'est lu (puis 401).
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $owner = $queryNameGenerator->generateParameterName('owner');
        $queryBuilder->andWhere(\sprintf('%s.owner = :%s', $alias, $owner))->setParameter($owner, $user);
    }
}
