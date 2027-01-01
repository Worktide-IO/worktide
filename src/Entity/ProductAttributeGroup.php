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
use App\Repository\ProductAttributeGroupRepository;
use App\Validator\FixedAfterCreate;
use App\Validator\LocaleMap;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/** A group (tab) of an attribute set. */
#[ORM\Entity(repositoryClass: ProductAttributeGroupRepository::class)]
#[ORM\Table(name: 'product_attribute_groups')]
#[ORM\Index(name: 'product_attribute_group_set_idx', columns: ['attribute_set_id', 'position'])]
#[ORM\HasLifecycleCallbacks]
#[FixedAfterCreate(fields: ['attributeSet'])]
#[ApiResource(
    shortName: 'ProductAttributeGroup',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'attributeSet' => new QueryParameter(filter: new UuidExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "object.getAttributeSet() === null or is_granted('catalog.manage_attributes', object.getAttributeSet().getWorkspace())",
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
class ProductAttributeGroup
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: ProductAttributeSet::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?ProductAttributeSet $attributeSet = null;

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    /** @var array<string, string> */
    #[ORM\Column(type: 'json')]
    #[LocaleMap(maxLength: 120)]
    private array $nameTranslations = [];

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function syncWorkspace(): void
    {
        if ($this->attributeSet !== null) {
            $this->setWorkspace($this->attributeSet->getWorkspace());
        }
    }

    public function getAttributeSet(): ?ProductAttributeSet { return $this->attributeSet; }

    public function setAttributeSet(ProductAttributeSet $set): self
    {
        $this->attributeSet = $set;
        $this->syncWorkspace();
        return $this;
    }

    public function getName(): string { return $this->name; }

    public function setName(string $name): self { $this->name = trim($name); return $this; }

    /** @return array<string, string> */
    public function getNameTranslations(): array { return $this->nameTranslations; }

    /** @param array<string, string> $translations */
    public function setNameTranslations(array $translations): self { $this->nameTranslations = LocaleMap::clean($translations); return $this; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
