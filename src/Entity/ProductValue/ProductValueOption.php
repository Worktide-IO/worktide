<?php

declare(strict_types=1);

namespace App\Entity\ProductValue;

use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use Doctrine\ORM\Mapping as ORM;

/**
 * select/multiselect: one row per chosen option instead of comma-separated
 * ids, so options stay indexable and countable. Options are
 * language-independent (their labels are translated), hence no locale.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_values_option')]
#[ORM\UniqueConstraint(name: 'product_values_option_uniq', columns: ['product_id', 'attribute_id', 'channel', 'option_id'])]
#[ORM\Index(name: 'product_values_option_attr_option_idx', columns: ['attribute_id', 'option_id'])]
class ProductValueOption extends AbstractProductValue
{
    #[ORM\ManyToOne(targetEntity: ProductAttributeOption::class)]
    #[ORM\JoinColumn(name: 'option_id', nullable: false, onDelete: 'RESTRICT')]
    private ProductAttributeOption $option;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    public function __construct(Product $product, ProductAttribute $attribute, ProductAttributeOption $option, string $channel = '')
    {
        parent::__construct($product, $attribute, $channel);
        $this->option = $option;
    }

    public function getOption(): ProductAttributeOption { return $this->option; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
