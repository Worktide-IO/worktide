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
 * A price list (erp-plan 2.2, E5a): prices per article that differ from the
 * article price — for a customer group ("Händler"), a single key account or a
 * season. A customer points at one list; a new document line takes the
 * list's price for the quantity (graduated by minimum quantity) and falls
 * back to the article price.
 *
 * No Delete: customers point at lists. A list that no longer applies is
 * switched off, or limited with validFrom/validTo.
 */
#[ORM\Entity]
#[ORM\Table(name: 'price_lists')]
#[ORM\UniqueConstraint(name: 'price_list_ws_name_uniq', columns: ['workspace_id', 'name'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales)]
#[UniqueEntity(fields: ['workspace', 'name'], message: 'A price list with this name already exists.')]
#[ApiResource(
    shortName: 'PriceList',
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
            securityPostDenormalize: "is_granted('catalog.manage', object.getWorkspace()) and is_granted('module:sales', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('catalog.manage', object.getWorkspace())",
            securityPostDenormalize: "is_granted('catalog.manage', object.getWorkspace())",
        ),
        // No Delete — see class comment.
    ],
    order: ['name' => 'ASC'],
    paginationEnabled: false,
)]
class PriceList
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $name = '';

    /** Prices in this list are in this currency; a document in another currency ignores the list. */
    #[ORM\Column(length: 3)]
    #[Assert\Currency]
    private string $currency = 'EUR';

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $active = true;

    #[Assert\Callback]
    public function validatePeriod(\Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        if ($this->validFrom !== null && $this->validTo !== null && $this->validTo < $this->validFrom) {
            $context->buildViolation('The list ends before it starts.')->atPath('validTo')->addViolation();
        }
    }

    /** Applies on that day: active and within its period. */
    public function appliesOn(\DateTimeImmutable $day): bool
    {
        $d = $day->format('Y-m-d');

        return $this->active
            && ($this->validFrom === null || $this->validFrom->format('Y-m-d') <= $d)
            && ($this->validTo === null || $this->validTo->format('Y-m-d') >= $d);
    }

    public function getName(): string { return $this->name; }
    public function setName(string $n): self { $this->name = trim($n); return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $c): self { $this->currency = strtoupper(trim($c)); return $this; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function setValidFrom(?\DateTimeImmutable $d): self { $this->validFrom = $d; return $this; }
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    public function setValidTo(?\DateTimeImmutable $d): self { $this->validTo = $d; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $a): self { $this->active = $a; return $this; }
}
