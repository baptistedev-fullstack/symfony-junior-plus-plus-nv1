<?php

namespace App\Tests\Entity;

use App\Entity\Category;
use App\Entity\Product;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

final class ProductTest extends TestCase
{
    public function testPriceIsStoredInCents(): void
    {
        $now = new DatePoint('2026-12-01 10:00 UTC');
        $product = new Product('Carnet', new Category('Papeterie', 'papeterie'), 490, 3, $now);

        $this->assertSame(490, $product->getPriceCents());
        $this->assertSame(3, $product->getStock());
        $this->assertEquals($now, $product->getCreatedAt());
        $this->assertEquals($now, $product->getUpdatedAt());
    }
}
