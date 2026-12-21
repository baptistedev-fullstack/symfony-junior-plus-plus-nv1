<?php

namespace App\Entity;

use App\Repository\ProductRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ProductRepository::class)]
class Product
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column]
    private DatePoint $createdAt;

    #[ORM\Column]
    private DatePoint $updatedAt;

    /**
     * @param int $priceCents le prix en centimes : jamais de flottant pour de l'argent
     */
    public function __construct(
        #[ORM\Column(length: 160)]
        private string $name,
        // Sans cascade : une catégorie qui a des produits ne se supprime pas.
        #[ORM\ManyToOne(inversedBy: 'products')]
        #[ORM\JoinColumn(nullable: false)]
        private Category $category,
        #[ORM\Column]
        #[Assert\PositiveOrZero]
        private int $priceCents,
        #[ORM\Column]
        #[Assert\PositiveOrZero]
        private int $stock,
        DatePoint $createdAt,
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
