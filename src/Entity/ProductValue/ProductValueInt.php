<?php

declare(strict_types=1);

namespace App\Entity\ProductValue;

use App\Entity\Product;
use App\Entity\ProductAttribute;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'product_values_int')]
#[ORM\UniqueConstraint(name: 'product_values_int_uniq', columns: ['product_id', 'attribute_id', 'channel', 'locale'])]
#[ORM\Index(name: 'product_values_int_attr_value_idx', columns: ['attribute_id', 'value'])]
class ProductValueInt extends AbstractProductValue
{
    #[ORM\Column(type: 'string', length: 12, options: ['default' => ''])]
    private string $locale = '';

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $value = null;

    public function __construct(Product $product, ProductAttribute $attribute, string $channel = '', string $locale = '')
    {
        parent::__construct($product, $attribute, $channel);
        $this->locale = $locale;
    }

    public function getLocale(): string { return $this->locale; }

    public function getValue(): ?int { return $this->value; }

    public function setValue(?int $value): self { $this->value = $value; return $this; }
}
