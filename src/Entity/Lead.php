<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\LeadActivityType;
use App\Entity\Enum\LeadPotential;
use App\Entity\Enum\LeadSource;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\SoftDeletableTrait;
use App\Entity\Trait\TaggableTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\LeadRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An acquisition target the research agent found or that was added manually — a
 * NOT-YET-customer. Deliberately a separate table from {@see Customer} so the
 * pipeline, scoring and discovery sources never pollute the CRM. On conversion
 * a real Customer is created and linked via {@see $convertedCustomer}. The
 * per-lead state history lives in {@see LeadActivity}.
 *
 * Key-account acquisition: a lead is the ACCOUNT. The people approached there
 * are {@see LeadContact}s; where the account stands is {@see $stage}, one of the
 * workspace's configurable {@see LeadPipelineStage}s. Every open account has
 * exactly one next step (what, by when, who) — the field triple below, so
 * "due this week" / "overdue" is a plain query instead of a task join.
 *
 * {@see $stage} is read-only over the generic PATCH: a stage change must leave
 * a stage_change activity behind, so it only moves through
 * /v1/leads/{id}/stage, /document and /convert.
 */
#[ORM\Entity(repositoryClass: LeadRepository::class)]
#[ORM\Table(name: 'leads')]
#[ORM\Index(name: 'lead_workspace_stage_idx', columns: ['workspace_id', 'stage_id'])]
#[ORM\Index(name: 'lead_next_step_due_idx', columns: ['workspace_id', 'next_step_due_on'])]
#[ORM\Index(name: 'lead_mission_idx', columns: ['mission_id'])]
#[ORM\Index(name: 'lead_dedupe_idx', columns: ['workspace_id', 'dedupe_key'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'Lead',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'id' => new QueryParameter(filter: new UuidExactFilter()),
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'mission' => new QueryParameter(filter: new UuidExactFilter()),
                'stage' => new QueryParameter(filter: new UuidExactFilter()),
                'stage.outcome' => new QueryParameter(filter: new ExactFilter(), property: 'stage.outcome'),
                'potential' => new QueryParameter(filter: new ExactFilter()),
                'nextStepAssignee' => new QueryParameter(filter: new UuidExactFilter()),
                'source' => new QueryParameter(filter: new ExactFilter()),
                'name' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'industry' => new QueryParameter(filter: new ExactFilter()),
                'assignedTo' => new QueryParameter(filter: new UuidExactFilter()),
                'tags.id' => new QueryParameter(filter: new UuidExactFilter(), property: 'tags.id'),
                'isCompany' => new QueryParameter(filter: new ExactFilter(), property: 'isCompany', nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'nextStepDueOn' => new QueryParameter(filter: new DateFilter()),
                'lastContactedAt' => new QueryParameter(filter: new DateFilter()),
                'exists[:property]' => new QueryParameter(filter: new ExistsFilter(), properties: ['deletedAt', 'convertedCustomer']),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['name', 'fitScore', 'stage.position', 'nextStepDueOn', 'lastContactedAt', 'createdAt', 'updatedAt']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('EDIT', object)",
        ),
        new Patch(
            security: "is_granted('EDIT', object)",
            securityPostDenormalize: "is_granted('EDIT', object)",
        ),
        new Delete(security: "is_granted('DELETE', object)"),
    ],
    mercure: true,
)]
class Lead implements TaggableInterface
{
    use EntityIdTrait;
    use TimestampableTrait;
    use SoftDeletableTrait;
    use WorkspaceScopedTrait;
    use AuditableTrait;
    use TaggableTrait;

    /** The mission that discovered this lead (null for manually added leads). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ResearchMission $mission = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isCompany = true;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $website = null;

    /** Job title / role of the person (or contact person at the company). */
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $role = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $industry = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $region = null;

    #[ORM\Column(length: 16, enumType: LeadSource::class)]
    private LeadSource $source = LeadSource::Manual;

    #[ORM\Column(length: 1024, nullable: true)]
    private ?string $sourceUrl = null;

    /** Provenance detail — e.g. forum thread/handle, search query, provider name. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $sourceDetail = null;

    /** Agent-computed fit 0–100. */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $fitScore = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $scoreReason = null;

    /**
     * Never null once persisted: {@see \App\EventSubscriber\LeadDefaultStageListener}
     * fills the workspace default on create.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    // Always an IRI (never embedded): clients resolve name/colour from the
    // small, cached stage list instead of getting it repeated per lead.
    #[ApiProperty(readableLink: false, writable: false)]
    private ?LeadPipelineStage $stage = null;

    /** When the lead entered its current stage ("seit 03.12."). */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $stageEnteredAt = null;

    #[ORM\Column(length: 8, enumType: LeadPotential::class, nullable: true)]
    private ?LeadPotential $potential = null;

    /** The one next step for this account, e.g. "Referenzprojekt und Muster senden". */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $nextStep = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $nextStepDueOn = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $nextStepAssignee = null;

    /** Stamped by "Kontakt dokumentieren" for the list's "Letzter Kontakt" column. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $lastContactedAt = null;

    #[ORM\Column(length: 16, enumType: LeadActivityType::class, nullable: true)]
    #[ApiProperty(writable: false)]
    private ?LeadActivityType $lastContactType = null;

    /** @var Collection<int, LeadContact> */
    #[ORM\OneToMany(mappedBy: 'lead', targetEntity: LeadContact::class)]
    #[ORM\OrderBy(['position' => 'ASC', 'name' => 'ASC'])]
    #[ApiProperty(readableLink: false, writable: false)]
    private Collection $contacts;

    /** email/domain used to dedupe against existing leads + customers. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $dedupeKey = null;

    /** Set on conversion — the Customer this lead became. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Customer $convertedCustomer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $assignedTo = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $notes = null;

    public function __construct()
    {
        $this->tags = new ArrayCollection();
        $this->contacts = new ArrayCollection();
    }

    /** A stage or assignee from another workspace would leak its name and break scoping. */
    #[Assert\Callback]
    public function validateSameWorkspace(ExecutionContextInterface $context): void
    {
        if ($this->stage !== null && $this->stage->getWorkspace() !== $this->getWorkspace()) {
            $context->buildViolation('The stage belongs to another workspace.')->atPath('stage')->addViolation();
        }
    }

    public function getMission(): ?ResearchMission { return $this->mission; }
    public function setMission(?ResearchMission $mission): self { $this->mission = $mission; return $this; }

    public function isCompany(): bool { return $this->isCompany; }
    public function setIsCompany(bool $v): self { $this->isCompany = $v; return $this; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = $name; return $this; }

    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): self { $this->email = $email; return $this; }

    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $phone): self { $this->phone = $phone; return $this; }

    public function getWebsite(): ?string { return $this->website; }
    public function setWebsite(?string $website): self { $this->website = $website; return $this; }

    public function getRole(): ?string { return $this->role; }
    public function setRole(?string $role): self { $this->role = $role; return $this; }

    public function getIndustry(): ?string { return $this->industry; }
    public function setIndustry(?string $industry): self { $this->industry = $industry; return $this; }

    public function getRegion(): ?string { return $this->region; }
    public function setRegion(?string $region): self { $this->region = $region; return $this; }

    public function getSource(): LeadSource { return $this->source; }
    public function setSource(LeadSource $source): self { $this->source = $source; return $this; }

    public function getSourceUrl(): ?string { return $this->sourceUrl; }
    public function setSourceUrl(?string $url): self { $this->sourceUrl = $url; return $this; }

    /** @return array<string, mixed>|null */
    public function getSourceDetail(): ?array { return $this->sourceDetail; }
    /** @param array<string, mixed>|null $detail */
    public function setSourceDetail(?array $detail): self { $this->sourceDetail = $detail; return $this; }

    public function getFitScore(): ?int { return $this->fitScore; }
    public function setFitScore(?int $score): self { $this->fitScore = $score; return $this; }

    public function getScoreReason(): ?string { return $this->scoreReason; }
    public function setScoreReason(?string $reason): self { $this->scoreReason = $reason; return $this; }

    public function getStage(): ?LeadPipelineStage { return $this->stage; }

    /** Moves the lead and stamps {@see $stageEnteredAt}; a no-op for the current stage. */
    public function setStage(LeadPipelineStage $stage, ?\DateTimeImmutable $at = null): self
    {
        if ($this->stage !== $stage) {
            $this->stage = $stage;
            $this->stageEnteredAt = $at ?? new \DateTimeImmutable();
        }
        return $this;
    }

    public function getStageEnteredAt(): ?\DateTimeImmutable { return $this->stageEnteredAt; }

    public function getPotential(): ?LeadPotential { return $this->potential; }
    public function setPotential(?LeadPotential $potential): self { $this->potential = $potential; return $this; }

    public function getNextStep(): ?string { return $this->nextStep; }
    public function setNextStep(?string $step): self { $this->nextStep = $step !== null && trim($step) !== '' ? trim($step) : null; return $this; }

    public function getNextStepDueOn(): ?\DateTimeImmutable { return $this->nextStepDueOn; }
    public function setNextStepDueOn(?\DateTimeImmutable $due): self { $this->nextStepDueOn = $due; return $this; }

    public function getNextStepAssignee(): ?User { return $this->nextStepAssignee; }
    public function setNextStepAssignee(?User $user): self { $this->nextStepAssignee = $user; return $this; }

    public function getLastContactedAt(): ?\DateTimeImmutable { return $this->lastContactedAt; }
    public function getLastContactType(): ?LeadActivityType { return $this->lastContactType; }

    /** Only the documentation flow calls this; an older backdated entry never overwrites a newer one. */
    public function markContacted(\DateTimeImmutable $at, LeadActivityType $type): self
    {
        if ($this->lastContactedAt === null || $at >= $this->lastContactedAt) {
            $this->lastContactedAt = $at;
            $this->lastContactType = $type;
        }
        return $this;
    }

    /** @return Collection<int, LeadContact> */
    public function getContacts(): Collection { return $this->contacts; }

    public function getDedupeKey(): ?string { return $this->dedupeKey; }
    public function setDedupeKey(?string $key): self { $this->dedupeKey = $key; return $this; }

    public function getConvertedCustomer(): ?Customer { return $this->convertedCustomer; }
    public function setConvertedCustomer(?Customer $customer): self { $this->convertedCustomer = $customer; return $this; }

    public function getAssignedTo(): ?User { return $this->assignedTo; }
    public function setAssignedTo(?User $user): self { $this->assignedTo = $user; return $this; }

    public function getNotes(): ?string { return $this->notes; }
    public function setNotes(?string $notes): self { $this->notes = $notes; return $this; }
}
