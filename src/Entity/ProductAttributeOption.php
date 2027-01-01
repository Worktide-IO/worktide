<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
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
use App\Repository\ProductAttributeOptionRepository;
use App\Validator\FixedAfterCreate;
use App\Validator\LocaleMap;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A choice of a select/multiselect attribute. A used option cannot be deleted
 * (guard + RESTRICT): archive it, or merge it into another option of the same
 * attribute — POST /v1/product_attribute_options/{id}/merge — which moves all
 * values along.
 */
#[ORM\Entity(repositoryClass: ProductAttributeOptionRepository::class)]
#[ORM\Table(name: 'product_attribute_options')]
#[ORM\Index(name: 'product_attribute_option_attr_idx', columns: ['attribute_id', 'position'])]
#[ORM\HasLifecycleCallbacks]
#[FixedAfterCreate(fields: ['attribute'])]
#[ApiResource(
    shortName: 'ProductAttributeOption',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'attribute' => new QueryParameter(filter: new UuidExactFilter()),
                'isArchived' => new QueryParameter(filter: new ExactFilter(), property: 'isArchived', nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "object.getAttribute() === null or is_granted('catalog.manage_attributes', object.getAttribute().getWorkspace())",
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
class ProductAttributeOption
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: ProductAttribute::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?ProductAttribute $attribute = null;

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    /** @var array<string, string> */
    #[ORM\Column(type: 'json')]
    #[LocaleMap(maxLength: 120)]
    private array $nameTranslations = [];

    /** Colour swatch as #RRGGBB, e.g. for a colour attribute. */
    #[ORM\Column(type: 'string', length: 7, nullable: true)]
    #[Assert\Regex(pattern: '/^#[0-9A-Fa-f]{6}$/', message: 'Use a colour like #1A2B3C.')]
    private ?string $swatch = null;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    #[ORM\Column(type: 'boolean')]
    private bool $isArchived = false;

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function syncWorkspace(): void
    {
        if ($this->attribute !== null) {
            $this->setWorkspace($this->attribute->getWorkspace());
        }
    }

    #[Assert\Callback]
    public function validateAttribute(ExecutionContextInterface $context): void
    {
        if ($this->attribute !== null && !$this->attribute->getInputType()->hasOptions()) {
            $context->buildViolation('Only select attributes have options.')->atPath('attribute')->addViolation();
        }
    }

    public function getAttribute(): ?ProductAttribute { return $this->attribute; }

    public function setAttribute(ProductAttribute $attribute): self
    {
        $this->attribute = $attribute;
        $this->syncWorkspace();
        return $this;
    }

    public function getName(): string { return $this->name; }

    public function setName(string $name): self { $this->name = trim($name); return $this; }

    /** @return array<string, string> */
    public function getNameTranslations(): array { return $this->nameTranslations; }

    /** @param array<string, string> $translations */
    public function setNameTranslations(array $translations): self { $this->nameTranslations = LocaleMap::clean($translations); return $this; }

    public function getSwatch(): ?string { return $this->swatch; }

    public function setSwatch(?string $swatch): self { $this->swatch = $swatch === '' ? null : $swatch; return $this; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }

    public function isArchived(): bool { return $this->isArchived; }

    public function setIsArchived(bool $archived): self { $this->isArchived = $archived; return $this; }
}
