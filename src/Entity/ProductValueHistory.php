<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One change of a product attribute value (erp-plan 2.7 "Verlauf"): old and
 * new value in the API form (JSON), so an earlier value can be sent back
 * unchanged to restore it. Kept when the attribute is deleted (the code is
 * stored alongside); goes with the product.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_value_history')]
#[ORM\Index(name: 'product_value_history_product_idx', columns: ['product_id', 'created_at'])]
class ProductValueHistory
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true])]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: Workspace::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Workspace $workspace;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: ProductAttribute::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ProductAttribute $attribute = null;

    #[ORM\Column(type: 'string', length: 64)]
    private string $attributeCode;

    #[ORM\Column(type: 'string', length: 64, options: ['default' => ''])]
    private string $channel = '';

    #[ORM\Column(type: 'string', length: 12, options: ['default' => ''])]
    private string $locale = '';

    /** API form, JSON-encoded; null = no value. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $oldValue = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $newValue = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    private function __construct() {}
}
