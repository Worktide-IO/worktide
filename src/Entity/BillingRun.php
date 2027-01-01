<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;

/**
 * One billing run (erp-plan 2.8, 2.9 point 5): billable time and due
 * subscriptions of a period, drafted into one invoice per customer.
 *
 * The run is the handle for undoing it as a whole: rolling it back deletes
 * the drafts it created that are still drafts, which releases their time
 * entries and subscription periods. Invoices posted in the meantime stay —
 * they are corrected by cancelling them.
 *
 * Created through POST /v1/billing_runs (after a preview), not plain CRUD.
 */
#[ORM\Entity]
#[ORM\Table(name: 'billing_runs')]
#[ORM\Index(name: 'billing_run_workspace_idx', columns: ['workspace_id', 'created_at'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::BillingServices)]
#[ApiResource(
    shortName: 'BillingRun',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['createdAt', 'periodFrom']),
            ],
        ),
        new Get(security: "is_granted('billing_run.execute', object.getWorkspace())"),
    ],
    order: ['createdAt' => 'DESC'],
)]
class BillingRun
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodFrom;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodTo;

    /** @var array{roundingMinutes: int, detail: string} */
    #[ORM\Column(type: 'json')]
    private array $options = ['roundingMinutes' => 0, 'detail' => 'grouped'];

    /** Drafts created by the run — kept as a count: the drafts themselves may be deleted later. */
    #[ORM\Column(type: 'integer')]
    private int $documentCount = 0;

    #[ORM\Column(type: 'integer')]
    private int $timeEntryCount = 0;

    #[ORM\Column(type: 'integer')]
    private int $subscriptionLineCount = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $rolledBackAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $rolledBackBy = null;

    /** @param array{roundingMinutes: int, detail: string} $options */
    public function __construct(Workspace $workspace, \DateTimeImmutable $from, \DateTimeImmutable $to, array $options)
    {
        $this->workspace = $workspace;
        $this->periodFrom = $from;
        $this->periodTo = $to;
        $this->options = $options;
    }

    public function getPeriodFrom(): \DateTimeImmutable { return $this->periodFrom; }
    public function getPeriodTo(): \DateTimeImmutable { return $this->periodTo; }
    /** @return array{roundingMinutes: int, detail: string} */
    public function getOptions(): array { return $this->options; }
    public function getDocumentCount(): int { return $this->documentCount; }
    public function getTimeEntryCount(): int { return $this->timeEntryCount; }
    public function getSubscriptionLineCount(): int { return $this->subscriptionLineCount; }
    public function getRolledBackAt(): ?\DateTimeImmutable { return $this->rolledBackAt; }

    #[ApiProperty(readable: false)]
    public function getRolledBackBy(): ?User { return $this->rolledBackBy; }

    public function getRolledBackByName(): ?string { return $this->rolledBackBy?->getFullName(); }

    public function getCreatedByName(): ?string { return $this->getCreatedByUser()?->getFullName(); }

    public function record(int $documents, int $timeEntries, int $subscriptionLines): void
    {
        $this->documentCount = $documents;
        $this->timeEntryCount = $timeEntries;
        $this->subscriptionLineCount = $subscriptionLines;
    }

    public function markRolledBack(?User $by, \DateTimeImmutable $at): void
    {
        $this->rolledBackAt = $at;
        $this->rolledBackBy = $by;
    }
}
