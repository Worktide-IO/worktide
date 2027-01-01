<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiProperty;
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
use App\Repository\ProductAttributeGroupItemRepository;
use App\Validator\FixedAfterCreate;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An attribute placed in a group, in order. An attribute appears at most once
 * per set (the set is stored alongside for that rule). Moving it to another
 * group of the same set is a PATCH of `group`; removing it from the set is a
 * DELETE of this row — values on products stay.
 */
#[ORM\Entity(repositoryClass: ProductAttributeGroupItemRepository::class)]
#[ORM\Table(name: 'product_attribute_group_items')]
#[ORM\UniqueConstraint(name: 'product_attribute_set_attribute_uniq', columns: ['attribute_set_id', 'attribute_id'])]
#[ORM\Index(name: 'product_attribute_group_item_group_idx', columns: ['group_id', 'position'])]
#[ORM\HasLifecycleCallbacks]
#[FixedAfterCreate(fields: ['attribute'])]
#[UniqueEntity(fields: ['attributeSet', 'attribute'], message: 'This attribute is already in the set.', errorPath: 'attribute')]
#[ApiResource(
    shortName: 'ProductAttributeGroupItem',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'attributeSet' => new QueryParameter(filter: new UuidExactFilter()),
                'group' => new QueryParameter(filter: new UuidExactFilter()),
                'attribute' => new QueryParameter(filter: new UuidExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "object.getGroup() === null or is_granted('catalog.manage_attributes', object.getGroup().getWorkspace())",
        ),
        new Patch(
            security: "is_granted('catalog.manage_attributes', object.getWorkspace())",
            securityPostDenormalize: "is_granted('catalog.manage_attributes', object.getWorkspace())",
        ),
        new Delete(security: "is_granted('catalog.manage_attributes', object.getWorkspace())"),
    ],
    order: ['position' => 'ASC'],
    paginationEnabled: false,
)]
class ProductAttributeGroupItem
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: ProductAttributeGroup::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?ProductAttributeGroup $group = null;

    /** Follows the group; kept for the "once per set" rule. */
    #[ApiProperty(writable: false)]
    #[ORM\ManyToOne(targetEntity: ProductAttributeSet::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?ProductAttributeSet $attributeSet = null;

    #[ORM\ManyToOne(targetEntity: ProductAttribute::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?ProductAttribute $attribute = null;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function syncFromGroup(): void
    {
        if ($this->group !== null) {
            $this->attributeSet = $this->group->getAttributeSet();
            $this->setWorkspace($this->group->getWorkspace());
        }
    }

    #[Assert\Callback]
    public function validateScope(ExecutionContextInterface $context, mixed $payload = null): void
    {
        if ($this->group === null || $this->attribute === null) {
            return;
        }
        // Both come as IRIs from the client; a user in two workspaces could mix them.
        if ($this->attribute->getWorkspace() !== $this->group->getWorkspace()) {
            $context->buildViolation('This attribute belongs to another workspace.')->atPath('attribute')->addViolation();
        }
        if ($this->attributeSet !== null && $this->group->getAttributeSet() !== $this->attributeSet) {
            $context->buildViolation('An attribute can only move between groups of the same set.')->atPath('group')->addViolation();
        }
    }

    public function getGroup(): ?ProductAttributeGroup { return $this->group; }

    public function setGroup(ProductAttributeGroup $group): self
    {
        $this->group = $group;
        if ($this->attributeSet === null) {
            $this->syncFromGroup();
        }
        return $this;
    }

    public function getAttributeSet(): ?ProductAttributeSet { return $this->attributeSet; }

    public function getAttribute(): ?ProductAttribute { return $this->attribute; }

    public function setAttribute(ProductAttribute $attribute): self { $this->attribute = $attribute; return $this; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
