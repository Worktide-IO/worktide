<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\ProductAttributeInputType;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\ProductAttributeRepository;
use App\Validator\LocaleMap;
use App\Validator\ProductAttributeSchemaStable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A product attribute of the workspace (model and codes as in ws_commerce).
 *
 * Values live in the typed value tables ({@see ProductValue\AbstractProductValue}),
 * one row per product × attribute × channel × locale. Protection (erp-plan 2.7):
 * - An attribute with values cannot be deleted — archive it (`isArchived`); the
 *   values stay and come back when it is restored. Deleting works only without
 *   values ({@see \App\EventSubscriber\ProductAttributeGuardListener}, backed by
 *   RESTRICT foreign keys on the value tables).
 * - The code is fixed after creation (ws_commerce and the channels map by it);
 *   the input type changes only while there are no values
 *   ({@see ProductAttributeSchemaStable}).
 * - Changing the schema needs `catalog.manage_attributes`; maintaining values on
 *   products stays `catalog.manage`.
 */
#[ORM\Entity(repositoryClass: ProductAttributeRepository::class)]
#[ORM\Table(name: 'product_attributes')]
#[ORM\UniqueConstraint(name: 'product_attribute_workspace_code_uniq', columns: ['workspace_id', 'code'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['workspace', 'code'], message: 'This attribute code already exists.')]
#[ProductAttributeSchemaStable]
#[ApiResource(
    shortName: 'ProductAttribute',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'code' => new QueryParameter(filter: new ExactFilter()),
                'name' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'inputType' => new QueryParameter(filter: new ExactFilter()),
                'isArchived' => new QueryParameter(filter: new ExactFilter(), property: 'isArchived', nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'isFilterable' => new QueryParameter(filter: new ExactFilter(), property: 'isFilterable', nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'isVariantAxis' => new QueryParameter(filter: new ExactFilter(), property: 'isVariantAxis', nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['position', 'code', 'name']),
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
        // Only without values (guard → 409); with values, archive instead.
        new Delete(security: "is_granted('catalog.manage_attributes', object.getWorkspace())"),
    ],
    order: ['position' => 'ASC', 'code' => 'ASC'],
    paginationEnabled: false,
)]
class ProductAttribute
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    /** Mapping key for ws_commerce and the channels; fixed after creation. */
    #[ORM\Column(type: 'string', length: 64)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z][a-z0-9_]{0,63}$/', message: 'Use lowercase letters, digits and _, starting with a letter.')]
    private string $code;

    /** Label in the workspace language. */
    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    /** @var array<string, string> Labels by locale, e.g. {"en": "Colour"}. */
    #[ORM\Column(type: 'json')]
    #[LocaleMap(maxLength: 120)]
    private array $nameTranslations = [];

    #[ORM\Column(type: 'string', length: 16, enumType: ProductAttributeInputType::class)]
    private ProductAttributeInputType $inputType = ProductAttributeInputType::Text;

    /** Unit shown next to the value, e.g. "kg", "mm". */
    #[ORM\Column(type: 'string', length: 16, nullable: true)]
    #[Assert\Length(max: 16)]
    private ?string $unit = null;

    #[ORM\Column(type: 'boolean')]
    private bool $isRequired = false;

    /** A value per locale (text types only). */
    #[ORM\Column(type: 'boolean')]
    private bool $isTranslatable = false;

    /** A value per sales channel, e.g. an Amazon title (ws_commerce: is_site_scoped). */
    #[ORM\Column(type: 'boolean')]
    private bool $isChannelScoped = false;

    #[ORM\Column(type: 'boolean')]
    private bool $isFilterable = false;

    #[ORM\Column(type: 'boolean')]
    private bool $isSearchable = false;

    #[ORM\Column(type: 'boolean')]
    private bool $isSortable = false;

    #[ORM\Column(type: 'boolean')]
    private bool $isComparable = false;

    /** Variants are built from combinations of these (select only). */
    #[ORM\Column(type: 'boolean')]
    private bool $isVariantAxis = false;

    /** Hidden from forms, filters, exports and channel syncs; values are kept. */
    #[ORM\Column(type: 'boolean')]
    private bool $isArchived = false;

    #[ApiProperty(writable: false)]
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    #[Assert\Callback]
    public function validateFlags(ExecutionContextInterface $context): void
    {
        if ($this->isVariantAxis && $this->inputType !== ProductAttributeInputType::Select) {
            $context->buildViolation('Only select attributes can be variant axes.')->atPath('isVariantAxis')->addViolation();
        }
        if ($this->isTranslatable && !\in_array($this->inputType, [ProductAttributeInputType::Text, ProductAttributeInputType::Textarea], true)) {
            $context->buildViolation('Only text attributes can have a value per language.')->atPath('isTranslatable')->addViolation();
        }
    }

    public function getCode(): string { return $this->code; }

    public function setCode(string $code): self { $this->code = trim($code); return $this; }

    public function getName(): string { return $this->name; }

    public function setName(string $name): self { $this->name = trim($name); return $this; }

    /** @return array<string, string> */
    public function getNameTranslations(): array { return $this->nameTranslations; }

    /** @param array<string, string> $translations */
    public function setNameTranslations(array $translations): self { $this->nameTranslations = LocaleMap::clean($translations); return $this; }

    public function getInputType(): ProductAttributeInputType { return $this->inputType; }

    public function setInputType(ProductAttributeInputType $type): self { $this->inputType = $type; return $this; }

    public function getUnit(): ?string { return $this->unit; }

    public function setUnit(?string $unit): self
    {
        $unit = $unit === null ? null : trim($unit);
        $this->unit = $unit === '' ? null : $unit;
        return $this;
    }

    public function isRequired(): bool { return $this->isRequired; }

    public function setIsRequired(bool $v): self { $this->isRequired = $v; return $this; }

    public function isTranslatable(): bool { return $this->isTranslatable; }

    public function setIsTranslatable(bool $v): self { $this->isTranslatable = $v; return $this; }

    public function isChannelScoped(): bool { return $this->isChannelScoped; }

    public function setIsChannelScoped(bool $v): self { $this->isChannelScoped = $v; return $this; }

    public function isFilterable(): bool { return $this->isFilterable; }

    public function setIsFilterable(bool $v): self { $this->isFilterable = $v; return $this; }

    public function isSearchable(): bool { return $this->isSearchable; }

    public function setIsSearchable(bool $v): self { $this->isSearchable = $v; return $this; }

    public function isSortable(): bool { return $this->isSortable; }

    public function setIsSortable(bool $v): self { $this->isSortable = $v; return $this; }

    public function isComparable(): bool { return $this->isComparable; }

    public function setIsComparable(bool $v): self { $this->isComparable = $v; return $this; }

    public function isVariantAxis(): bool { return $this->isVariantAxis; }

    public function setIsVariantAxis(bool $v): self { $this->isVariantAxis = $v; return $this; }

    public function isArchived(): bool { return $this->isArchived; }

    public function setIsArchived(bool $archived): self
    {
        if ($archived !== $this->isArchived) {
            $this->archivedAt = $archived ? new \DateTimeImmutable() : null;
        }
        $this->isArchived = $archived;
        return $this;
    }

    public function getArchivedAt(): ?\DateTimeImmutable { return $this->archivedAt; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
