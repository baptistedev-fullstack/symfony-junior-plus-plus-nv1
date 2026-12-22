<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\Repository\FavoriteRepository;
use App\State\FavoriteOwnerProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Un produit mis de côté par un compte. Chacun ne voit et ne supprime que les siens : CurrentUserExtension
 * restreint les requêtes (liste et élément) au compte connecté, le favori d'un autre répond donc 404, comme un
 * identifiant qui n'existe pas. Le client n'envoie que le produit ; le propriétaire, jamais lu ni écrit par lui
 * (hors des groupes), est fixé par FavoriteOwnerProcessor. Pas de PUT : un favori se crée ou se supprime.
 */
#[ORM\Entity(repositoryClass: FavoriteRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_FAVORITE_OWNER_PRODUCT', fields: ['owner', 'product'])]
// Vérifiée par FavoriteOwnerProcessor, une fois le propriétaire connu ; la contrainte de la base tranche les
// ajouts simultanés. errorPath : le client n'envoie pas « owner », la violation porte sur « product ».
#[UniqueEntity(fields: ['owner', 'product'], message: self::DUPLICATE_MESSAGE, errorPath: 'product')]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.'),
        new Get(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.'),
        new Post(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.', processor: FavoriteOwnerProcessor::class),
        new Delete(security: "is_granted('ROLE_USER')", securityMessage: 'Accès refusé.'),
    ],
    normalizationContext: ['groups' => ['favorite:read']],
    denormalizationContext: ['groups' => ['favorite:write']],
    // Au plus neuf chiffres : au-delà, l'identifiant ne tiendrait pas dans la colonne integer (500 de la base au lieu de 404).
    requirements: ['id' => '\d{1,9}'],
    order: ['id' => 'ASC'],
)]
class Favorite
{
    public const string DUPLICATE_MESSAGE = 'Ce produit est déjà dans vos favoris.';
    public const string MISSING_PRODUCT_MESSAGE = 'Ce produit n\'existe plus.';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['favorite:read'])]
    private ?int $id = null;

    // Sans côté inverse dans User : rien à exposer, rien à charger.
    // Non initialisé jusqu'à FavoriteOwnerProcessor, qui le fixe avant de valider puis d'écrire : rien ne doit
    // appeler getOwner() avant (une règle security_post_denormalize « object.getOwner() == user » sur le Post
    // lèverait une Error, donc une 500) ; le contrôle d'accès passe par CurrentUserExtension.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\Column]
    #[Groups(['favorite:read'])]
    private DatePoint $createdAt;

    public function __construct(
        // Sans côté inverse dans Product : sa sérialisation n'exposera jamais les favoris de tout le monde.
        // Un produit supprimé emporte ses favoris (ON DELETE CASCADE de la base).
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Groups(['favorite:read', 'favorite:write'])]
        private Product $product,
        // Jamais écrite par le client : l'horloge donne l'instant courant.
        DatePoint $createdAt = new DatePoint(),
    ) {
        // Doctrine enregistre l'heure sans fuseau : on convertit une fois pour toutes en UTC.
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function setOwner(User $owner): static
    {
        $this->owner = $owner;

        return $this;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getCreatedAt(): DatePoint
    {
        return $this->createdAt;
    }
}
