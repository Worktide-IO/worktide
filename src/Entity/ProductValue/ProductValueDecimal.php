<?php

declare(strict_types=1);

namespace App\Entity\ProductValue;

use App\Entity\Product;
use App\Entity\ProductAttribute;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'product_values_decimal')]
#[ORM\UniqueConstraint(name: 'product_values_decimal_uniq', columns: ['product_id', 'attribute_id', 'channel', 'locale'])]
#[ORM\Index(name: 'product_values_decimal_attr_value_idx', columns: ['attribute_id', 'value'])]
class ProductValueDecimal extends AbstractProductValue
{
    #[ORM\Column(type: 'string', length: 12, options: ['default' => ''])]
    private string $locale = '';

    #[ORM\Column(type: 'decimal', precision: 20, scale: 6, nullable: true)]
    private ?string $value = null;

    public function __construct(Product $product, ProductAttribute $attribute, string $channel = '', string $locale = '')
    {
        parent::__construct($product, $attribute, $channel);
        $this->locale = $locale;
    }

    public function getLocale(): string { return $this->locale; }

    public function getValue(): ?string { return $this->value; }

    public function setValue(?string $value): self { $this->value = $value; return $this; }
}
