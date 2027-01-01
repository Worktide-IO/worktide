<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use App\Validator\UniqueHourlyRate;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A net hourly rate for billing time (erp-plan 2.8).
 *
 * Every dimension left empty matches anything. For a time entry the most
 * specific matching rate wins, in this order: project, customer, person,
 * type of work — so "project X" beats "customer of X", which beats "Anna",
 * which beats "travel", which beats the workspace default (all empty).
 * Among rates with the same dimensions the one with the latest `validFrom`
 * on or before the day of the entry applies; that is how a rate increase is
 * entered without rewriting history. {@see \App\Erp\Billing\HourlyRateResolver}
 *
 * Invoices copy the price into their lines, so editing or deleting a rate
 * never changes an invoice. Rates are internal prices: only holders of
 * `hourly_rate.manage` see them.
 */
#[ORM\Entity]
#[ORM\Table(name: 'hourly_rates')]
#[ORM\Index(name: 'hourly_rate_workspace_idx', columns: ['workspace_id'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::BillingServices)]
#[UniqueHourlyRate]
#[ApiResource(
    shortName: 'HourlyRate',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'customer' => new QueryParameter(filter: new UuidExactFilter()),
                'project' => new QueryParameter(filter: new UuidExactFilter()),
                'user' => new QueryParameter(filter: new UuidExactFilter()),
                'typeOfWork' => new QueryParameter(filter: new UuidExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['rateMinor', 'validFrom', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('hourly_rate.manage', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('hourly_rate.manage', object.getWorkspace()) and is_granted('module:billing_services', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('hourly_rate.manage', object.getWorkspace())",
            securityPostDenormalize: "is_granted('hourly_rate.manage', object.getWorkspace())",
        ),
        new Delete(security: "is_granted('hourly_rate.manage', object.getWorkspace())"),
    ],
    order: ['createdAt' => 'ASC'],
    paginationEnabled: false,
)]
class HourlyRate
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Customer $customer = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Project $project = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: TypeOfWork::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?TypeOfWork $typeOfWork = null;

    /** Net price of one hour in minor units (cents, Rappen). */
    #[ORM\Column(type: 'integer')]
    #[Assert\PositiveOrZero]
    #[Assert\LessThanOrEqual(100000000)]
    private int $rateMinor = 0;

    /** ISO 4217, upper case. Time is billed only on invoices in this currency. */
    #[ORM\Column(length: 3)]
    #[Assert\Regex(pattern: '/^[A-Z]{3}$/', message: 'Use a three-letter currency code such as EUR or CHF.')]
    private string $currency = 'EUR';

    /** First day the rate applies; null = always. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $note = null;

    #[Assert\Callback]
    public function validateRate(ExecutionContextInterface $context): void
    {
        $ws = $this->workspace ?? null;
        if ($ws === null) {
            return;
        }
        foreach (['customer' => $this->customer, 'project' => $this->project, 'typeOfWork' => $this->typeOfWork] as $path => $ref) {
            if ($ref !== null && $ref->getWorkspace() !== $ws) {
                $context->buildViolation('This entry belongs to another workspace.')->atPath($path)->addViolation();
            }
        }
        if ($this->project !== null && $this->customer !== null && $this->project->getCustomer() !== $this->customer) {
            $context->buildViolation('The project belongs to another customer.')->atPath('project')->addViolation();
        }
    }

    public function getCustomer(): ?Customer { return $this->customer; }
    public function setCustomer(?Customer $c): self { $this->customer = $c; return $this; }
    public function getProject(): ?Project { return $this->project; }
    public function setProject(?Project $p): self { $this->project = $p; return $this; }
    public function getUser(): ?User { return $this->user; }
    public function setUser(?User $u): self { $this->user = $u; return $this; }
    public function getTypeOfWork(): ?TypeOfWork { return $this->typeOfWork; }
    public function setTypeOfWork(?TypeOfWork $t): self { $this->typeOfWork = $t; return $this; }
    public function getRateMinor(): int { return $this->rateMinor; }
    public function setRateMinor(int $r): self { $this->rateMinor = $r; return $this; }
    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $c): self { $this->currency = strtoupper(trim($c)); return $this; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function setValidFrom(?\DateTimeImmutable $d): self { $this->validFrom = $d; return $this; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $n): self { $n = $n === null ? null : trim($n); $this->note = $n === '' ? null : $n; return $this; }

    public function getCustomerName(): ?string { return $this->customer?->getName(); }
    public function getProjectName(): ?string { return $this->project?->getName(); }
    public function getUserName(): ?string { return $this->user?->getFullName(); }
    public function getTypeOfWorkName(): ?string { return $this->typeOfWork?->getName(); }

    /**
     * Specificity for the resolver: project 8, customer 4, person 2, type 1.
     * Weights are powers of two, so a more important dimension always beats
     * any combination of less important ones.
     */
    public function specificity(): int
    {
        return ($this->project !== null ? 8 : 0)
            + ($this->customer !== null ? 4 : 0)
            + ($this->user !== null ? 2 : 0)
            + ($this->typeOfWork !== null ? 1 : 0);
    }
}
