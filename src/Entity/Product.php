<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\IriFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\RangeFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use App\Repository\ProductRepository;
use App\State\CatalogueWriteProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Lecture publique ; écriture réservée à l'administrateur. Pas de PATCH, mais le PUT est partiel
 * (`standard_put: false`, pour que `createdAt` ne soit pas réécrit) : les champs absents du corps gardent leur valeur.
 * Filtres déclarés par `parameters`, la forme qu'`api:upgrade-filter` produit à partir d'`#[ApiFilter]` ; la commande
 * laisse tous les champs triables : `properties` du tri est restreint à la main. 10 produits par page, 50 au plus.
 */
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
        new Put(extraProperties: ['standard_put' => false], security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
        new Delete(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
    ],
    normalizationContext: ['groups' => ['product:read']],
    denormalizationContext: ['groups' => ['product:write']],
    // Au plus neuf chiffres : au-delà, l'identifiant ne tiendrait pas dans la colonne integer (500 de la base au lieu de 404).
    requirements: ['id' => '\d{1,9}'],
    paginationItemsPerPage: 10,
    paginationMaximumItemsPerPage: 50,
    paginationClientItemsPerPage: true,
    parameters: [
        'name' => new QueryParameter(filter: new PartialSearchFilter(), properties: ['name']),
        'category' => new QueryParameter(filter: new IriFilter(), properties: ['category']),
        'priceCents' => new QueryParameter(filter: new RangeFilter(), properties: ['priceCents']),
        // Pas de filtre natif sur « inStock » (calculé) : stock[gt]=0 donne les produits en stock.
        'stock' => new QueryParameter(filter: new RangeFilter(), properties: ['stock']),
        'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['name', 'priceCents', 'createdAt']),
    ],
)]
class Product
{
    private const int MAX_INTEGER = 2_147_483_647;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['product:read'])]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 2000)]
    #[Groups(['product:read', 'product:write'])]
    private ?string $description = null;

    #[ORM\Column]
    #[Groups(['product:read'])]
    private DatePoint $createdAt;

    #[ORM\Column]
    #[Groups(['product:read'])]
    private DatePoint $updatedAt;

    /**
     * @param int $priceCents le prix en centimes : jamais de flottant pour de l'argent
     */
    public function __construct(
        #[ORM\Column(length: 160)]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 160)]
        #[Groups(['product:read', 'product:write'])]
        private string $name,
        // Sans cascade : une catégorie qui a des produits ne se supprime pas.
        #[ORM\ManyToOne(inversedBy: 'products')]
        #[ORM\JoinColumn(nullable: false)]
        #[Groups(['product:read', 'product:write'])]
        private Category $category,
        #[ORM\Column]
        #[Assert\PositiveOrZero]
        // Colonne integer de PostgreSQL : au-delà, la base refuserait l'écriture (500 au lieu de 422).
        #[Assert\LessThanOrEqual(self::MAX_INTEGER)]
        #[Groups(['product:read', 'product:write'])]
        private int $priceCents,
        #[ORM\Column]
        #[Assert\PositiveOrZero]
        #[Assert\LessThanOrEqual(self::MAX_INTEGER)]
        #[Groups(['product:read', 'product:write'])]
        private int $stock,
        // Absente d'une création par l'API (jamais écrite par le client) : l'horloge donne l'instant courant.
        DatePoint $createdAt = new DatePoint(),
    ) {
        // Doctrine enregistre l'heure sans fuseau : on convertit une fois pour toutes en UTC.
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getPriceCents(): int
    {
        return $this->priceCents;
    }

    public function setPriceCents(int $priceCents): static
    {
        $this->priceCents = $priceCents;

        return $this;
    }

    public function getStock(): int
    {
        return $this->stock;
    }

    public function setStock(int $stock): static
    {
        $this->stock = $stock;

        return $this;
    }

    #[Groups(['product:read'])]
    public function isInStock(): bool
    {
        return $this->stock > 0;
    }

    public function getCategory(): Category
    {
        return $this->category;
    }

    public function setCategory(Category $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getCreatedAt(): DatePoint
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DatePoint
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DatePoint $updatedAt): static
    {
        $this->updatedAt = $updatedAt->setTimezone(new \DateTimeZone('UTC'));

        return $this;
    }
}
