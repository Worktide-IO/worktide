<?php

declare(strict_types=1);

namespace App\Entity\ProductValue;

use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\Workspace;
use Doctrine\ORM\Mapping as ORM;

/**
 * One attribute value of a product, in a table per data type (as ws_commerce):
 * a new attribute is a new row, never a new column.
 *
 * `channel` is the sales channel code for a channel-specific value, '' for the
 * default; `locale` likewise for translatable text ('' = default). Values are
 * not an API resource: they are written through the product (E0d-2).
 *
 * The attribute is referenced with ON DELETE RESTRICT — never CASCADE — so no
 * way of deleting an attribute can take values with it. The product cascades:
 * a product that is purged takes its values along. Purging a whole workspace
 * clears the values first ({@see \App\Catalog\ProductValueStore::purgeWorkspaces()}),
 * because its cascade to the attributes would otherwise run into the RESTRICT.
 */
#[ORM\MappedSuperclass]
abstract class AbstractProductValue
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
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ProductAttribute $attribute;

    #[ORM\Column(type: 'string', length: 64, options: ['default' => ''])]
    private string $channel = '';

    public function __construct(Product $product, ProductAttribute $attribute, string $channel = '')
    {
        $this->product = $product;
        $this->attribute = $attribute;
        $this->workspace = $product->getWorkspace();
        $this->channel = $channel;
    }

    public function getId(): ?string { return $this->id; }

    public function getWorkspace(): Workspace { return $this->workspace; }

    public function getProduct(): Product { return $this->product; }

    public function getAttribute(): ProductAttribute { return $this->attribute; }

    public function getChannel(): string { return $this->channel; }
}
