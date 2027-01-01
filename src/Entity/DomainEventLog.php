<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Trait\EntityIdTrait;
use App\Repository\DomainEventLogRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Immutable event log. UUIDv7 PK gives a natural monotonic cursor —
 * subscribers paginate by "id greater than last seen".
 */
#[ORM\Entity(repositoryClass: DomainEventLogRepository::class)]
#[ORM\Table(name: 'domain_events')]
#[ORM\Index(name: 'domain_event_name_idx', columns: ['name'])]
#[ORM\Index(name: 'domain_event_aggregate_idx', columns: ['aggregate_type', 'aggregate_id'])]
#[ORM\Index(name: 'domain_event_workspace_idx', columns: ['workspace_id'])]
#[ORM\Index(name: 'domain_event_occurred_idx', columns: ['occurred_at'])]
#[ApiResource(
    shortName: 'DomainEvent',
    operations: [
        // Read-only audit log. Scoped to the caller's workspaces by
        // WorkspaceScopeExtension (via .workspace) so it can't leak other
        // tenants' event stream / payloads.
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'name' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'aggregateType' => new QueryParameter(filter: new ExactFilter()),
                'aggregateId' => new QueryParameter(filter: new UuidExactFilter()),
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'actor' => new QueryParameter(filter: new UuidExactFilter()),
                'occurredAt' => new QueryParameter(filter: new DateFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['occurredAt']),
            ],
        ),
        new Get(security: "is_granted('ROLE_USER')"),
    ],
)]
class DomainEventLog
{
    use EntityIdTrait;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 80)]
    private string $aggregateType;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $aggregateId = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Workspace $workspace = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $actor = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $payload = [];

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        string $name,
        string $aggregateType,
        ?Uuid $aggregateId,
        ?Workspace $workspace,
        ?User $actor,
        array $payload,
        ?\DateTimeImmutable $occurredAt = null,
    ) {
        $this->name = $name;
        $this->aggregateType = $aggregateType;
        $this->aggregateId = $aggregateId;
        $this->workspace = $workspace;
        $this->actor = $actor;
        $this->payload = $payload;
        $this->occurredAt = $occurredAt ?? new \DateTimeImmutable();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getAggregateType(): string
    {
        return $this->aggregateType;
    }

    public function getAggregateId(): ?Uuid
    {
        return $this->aggregateId;
    }

    public function getWorkspace(): ?Workspace
    {
        return $this->workspace;
    }

    public function getActor(): ?User
    {
        return $this->actor;
    }

    /** @return array<string, mixed> */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
