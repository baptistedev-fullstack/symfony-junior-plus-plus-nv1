<?php

namespace App\DataFixtures;

use App\Entity\Category;
use App\Entity\Product;
use App\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Trois comptes, quatre catégories et douze produits, toujours les mêmes : aucun hasard, et des dates tirées
 * d'une horloge figée au 2026-12-01 10:00 UTC. Le mot de passe de démonstration des trois comptes est « motdepasse ».
 */
class AppFixtures extends Fixture
{
    private const string DEMO_PASSWORD = 'motdepasse';

    /**
     * Courriel, puis rôles supplémentaires.
     */
    private const array USERS = [
        ['admin@example.com', ['ROLE_ADMIN']],
        ['alice@example.com', []],
        ['bob@example.com', []],
    ];

    /**
     * Nom et identifiant d'URL de la catégorie, puis nom, prix en centimes, stock et description de chaque produit.
     */
    private const array CATEGORIES = [
        ['Papeterie', 'papeterie', [
            ['Carnet à points A5', 490, 120, 'Carnet de 96 pages, papier 90 g.'],
            ['Stylo plume', 2400, 35, null],
            ['Trousse en toile', 1290, 0, 'Épuisée : réassort prévu.'],
        ]],
        ['Maison', 'maison', [
            ['Bougie de cire de soja', 1890, 40, 'Parfum figue, 40 heures de combustion.'],
            ['Plaid en laine', 8900, 8, 'Laine mérinos, 130 x 170 cm.'],
            ['Tasse en grès', 1450, 60, null],
        ]],
        ['Cuisine', 'cuisine', [
            ['Planche à découper en hêtre', 3290, 15, null],
            ['Couteau d\'office', 1990, 25, 'Lame de 9 cm en acier inoxydable.'],
            ['Théière en fonte', 5500, 6, 'Contenance de 80 cl.'],
        ]],
        ['Jardin', 'jardin', [
            ['Sécateur de précision', 2790, 18, null],
            ['Arrosoir en zinc', 3490, 9, 'Capacité de 5 litres.'],
            ['Graines de basilic', 590, 200, 'Sachet de 2 g.'],
        ]],
    ];

    public function __construct(private readonly UserPasswordHasherInterface $passwordHasher)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $now = (new MockClock('2026-12-01 10:00:00 UTC'))->now();

        foreach (self::USERS as [$email, $roles]) {
            $user = new User($email, '', $now);
            $user->setPassword($this->passwordHasher->hashPassword($user, self::DEMO_PASSWORD));
            $user->setRoles($roles);
            $manager->persist($user);
        }

        foreach (self::CATEGORIES as [$name, $slug, $products]) {
            $category = new Category($name, $slug);
            $manager->persist($category);

            foreach ($products as [$productName, $priceCents, $stock, $description]) {
                $manager->persist(
                    (new Product($productName, $category, $priceCents, $stock, $now))->setDescription($description),
                );
            }
        }

        $manager->flush();
    }
}
