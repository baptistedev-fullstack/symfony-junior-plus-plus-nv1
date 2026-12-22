<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use App\Repository\CategoryRepository;
use App\State\CatalogueWriteProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Lecture publique ; écriture réservée à l'administrateur (securityMessage : 403 en français dans tous les
 * environnements). Pas de PATCH, mais le PUT est partiel
 * (`standard_put: false`) : les champs absents du corps gardent leur valeur.
 */
#[ORM\Entity(repositoryClass: CategoryRepository::class)]
#[UniqueEntity(fields: ['name'], message: 'Une catégorie porte déjà ce nom.')]
#[UniqueEntity(fields: ['slug'], message: 'Une catégorie porte déjà cet identifiant d\'URL.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
        new Put(extraProperties: ['standard_put' => false], security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
        new Delete(security: "is_granted('ROLE_ADMIN')", securityMessage: 'Accès refusé.', processor: CatalogueWriteProcessor::class),
    ],
    normalizationContext: ['groups' => ['category:read']],
    denormalizationContext: ['groups' => ['category:write']],
    requirements: ['id' => '\d{1,9}'],
    paginationItemsPerPage: 10,
    paginationMaximumItemsPerPage: 50,
    paginationClientItemsPerPage: true,
)]
class Category
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['category:read'])]
    private ?int $id = null;

    /**
     * @var Collection<int, Product>
     */
    #[ORM\OneToMany(targetEntity: Product::class, mappedBy: 'category')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $products;

    public function __construct(
        #[ORM\Column(length: 80, unique: true)]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 80)]
        #[Groups(['category:read', 'category:write'])]
        private string $name,
        #[ORM\Column(length: 80, unique: true)]
        #[Assert\NotBlank]
        #[Assert\Length(max: 80)]
        #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Un identifiant d\'URL se compose de minuscules, de chiffres et de tirets.')]
        #[Groups(['category:read', 'category:write'])]
        private string $slug,
    ) {
        $this->products = new ArrayCollection();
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

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    /**
     * @return Collection<int, Product>
     */
    public function getProducts(): Collection
    {
        return $this->products;
    }
}
