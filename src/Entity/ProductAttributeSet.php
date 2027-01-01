<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\ProductAttributeSetRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * An attribute set: groups (tabs of the product form) with attributes in
 * order. Every product belongs to one set (E0d-2); the set decides form and
 * required fields. Taking an attribute out of a set never touches values —
 * they belong to product × attribute, not to the set.
 */
#[ORM\Entity(repositoryClass: ProductAttributeSetRepository::class)]
#[ORM\Table(name: 'product_attribute_sets')]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'ProductAttributeSet',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('catalog.manage_attributes', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('catalog.manage_attributes', object.getWorkspace())",
            securityPostDenormalize: "is_granted('catalog.manage_attributes', object.getWorkspace())",
        ),
        new Delete(security: "is_granted('catalog.manage_attributes', object.getWorkspace())"),
    ],
    order: ['position' => 'ASC', 'name' => 'ASC'],
    paginationEnabled: false,
)]
class ProductAttributeSet
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    public function getName(): string { return $this->name; }

    public function setName(string $name): self { $this->name = trim($name); return $this; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
