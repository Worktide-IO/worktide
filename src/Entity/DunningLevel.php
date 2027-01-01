<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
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
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One step of the dunning procedure (erp-plan 2.6, E4c): reminder, first
 * notice, second notice … Each says how long after the due date (level 1)
 * or after the previous notice's deadline it is due, the fee it adds and
 * the new deadline it grants.
 *
 * Provisioned with three levels when the payments module goes on. No
 * Delete: a level is switched off instead; notices keep their own copy of
 * name and fee (BusinessDocument::dunningSnapshot), so changing a level
 * never changes a notice already sent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'dunning_levels')]
#[ORM\UniqueConstraint(name: 'dunning_level_workspace_level_uniq', columns: ['workspace_id', 'level'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Payments)]
#[UniqueEntity(fields: ['workspace', 'level'], message: 'This dunning level already exists.')]
#[ApiResource(
    shortName: 'DunningLevel',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['level']),
            ],
        ),
        new Get(security: "is_granted('payment.manage', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('payment.manage', object.getWorkspace()) and is_granted('module:payments', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('payment.manage', object.getWorkspace())",
            securityPostDenormalize: "is_granted('payment.manage', object.getWorkspace())",
        ),
    ],
    order: ['level' => 'ASC'],
    paginationEnabled: false,
)]
class DunningLevel
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 1, max: 9)]
    private int $level = 1;

    /** Printed as the notice's title: "Zahlungserinnerung", "1. Mahnung" … */
    #[ORM\Column(type: 'string', length: 80)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 80)]
    private string $name = '';

    /** Level 1: days after the invoice's due date. Later levels: days after the previous notice's deadline. */
    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 0, max: 365)]
    private int $daysAfter = 7;

    /** Fee in minor units of the invoice currency; not taxable (damages). */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Assert\Range(min: 0, max: 100000)]
    private int $feeMinor = 0;

    /** The new deadline: days after the notice's date. */
    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 1, max: 90)]
    private int $paymentDays = 7;

    /** Opening text; placeholders {invoice}, {invoiceDate}, {dueDate}, {deadline}. */
    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank]
    #[Assert\Length(max: 4000)]
    private string $introText = '';

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $active = true;

    public function getLevel(): int { return $this->level; }
    public function setLevel(int $v): self { $this->level = $v; return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $v): self { $this->name = trim($v); return $this; }
    public function getDaysAfter(): int { return $this->daysAfter; }
    public function setDaysAfter(int $v): self { $this->daysAfter = $v; return $this; }
    public function getFeeMinor(): int { return $this->feeMinor; }
    public function setFeeMinor(int $v): self { $this->feeMinor = $v; return $this; }
    public function getPaymentDays(): int { return $this->paymentDays; }
    public function setPaymentDays(int $v): self { $this->paymentDays = $v; return $this; }
    public function getIntroText(): string { return $this->introText; }
    public function setIntroText(string $v): self { $this->introText = trim($v); return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $v): self { $this->active = $v; return $this; }
}
