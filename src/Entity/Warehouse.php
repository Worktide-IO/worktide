<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A place that holds stock (erp-plan 2.5, E5b): the own warehouse, an
 * external fulfilment partner, a van. Switching the inventory module on
 * creates "Hauptlager" as the default; bookings without a warehouse go there.
 *
 * No Delete: movements point at warehouses. One that is no longer used is
 * switched off, which WarehouseGuardListener allows only when it is empty
 * and not the default.
 */
#[ORM\Entity]
#[ORM\Table(name: 'warehouses')]
#[ORM\UniqueConstraint(name: 'warehouse_ws_code_uniq', columns: ['workspace_id', 'code'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Inventory)]
#[UniqueEntity(fields: ['workspace', 'code'], message: 'A warehouse with this code already exists.')]
#[ApiResource(
    shortName: 'Warehouse',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'active' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('inventory.adjust', object.getWorkspace()) and is_granted('module:inventory', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('inventory.adjust', object.getWorkspace())",
            securityPostDenormalize: "is_granted('inventory.adjust', object.getWorkspace())",
        ),
        // No Delete — see class comment.
    ],
    order: ['isDefault' => 'DESC', 'name' => 'ASC'],
    paginationEnabled: false,
)]
class Warehouse
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $name = '';

    /** Short code for lists and exports ("MAIN", "FBA"). */
    #[ORM\Column(length: 12)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[A-Z0-9][A-Z0-9_-]{0,11}$/', message: 'Use up to 12 letters, digits, - or _.')]
    private string $code = '';

    /** Exactly one per workspace; setting it moves the mark (WarehouseGuardListener). */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isDefault = false;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $active = true;

    public function getName(): string { return $this->name; }
    public function setName(string $n): self { $this->name = trim($n); return $this; }
    public function getCode(): string { return $this->code; }
    public function setCode(string $c): self { $this->code = strtoupper(trim($c)); return $this; }
    public function isDefault(): bool { return $this->isDefault; }
    public function getIsDefault(): bool { return $this->isDefault; }
    public function setIsDefault(bool $d): self { $this->isDefault = $d; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $a): self { $this->active = $a; return $this; }
}
