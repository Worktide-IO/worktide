<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\ProposalOrigin;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\SoftDeletableTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\VersionedTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\ProjectProposalRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A proposal pitched to a customer for a specific project — the portal
 * "Ideen-Pitch" screen (wireframe screen 7). The agency (or an AI suggestion)
 * presents a rationale, expected benefit, and a rough estimate (effort / cost /
 * timeframe), optionally with A/B {@see self::$variants}. The customer reviews
 * it (Neu → In Prüfung → Angenommen/Abgelehnt); accepting materializes a Task
 * (and, later, an offer — see {@see self::$convertedAgreement}).
 *
 * Distinct from {@see Idea} (the customer-level idea board with voting): a
 * proposal is project-coupled and carries estimates + a review workflow.
 */
#[ORM\Entity(repositoryClass: ProjectProposalRepository::class)]
#[ORM\Table(name: 'project_proposals')]
#[ORM\Index(name: 'project_proposal_project_idx', columns: ['project_id'])]
#[ORM\Index(name: 'project_proposal_workspace_idx', columns: ['workspace_id'])]
#[ORM\Index(name: 'project_proposal_status_idx', columns: ['status'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'ProjectProposal',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'project' => new QueryParameter(filter: new UuidExactFilter()),
                'status' => new QueryParameter(filter: new ExactFilter()),
                'origin' => new QueryParameter(filter: new ExactFilter()),
                'title' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['status', 'position', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(security: "is_granted('ROLE_USER')"),
        new Patch(security: "is_granted('EDIT', object.getWorkspace())"),
        new Delete(security: "is_granted('EDIT', object.getWorkspace())"),
    ],
    mercure: true,
)]
class ProjectProposal
{
    use EntityIdTrait;
    use TimestampableTrait;
    use SoftDeletableTrait;
    use WorkspaceScopedTrait;
    use VersionedTrait;
    use AuditableTrait;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Project $project;

    #[ORM\Column(length: 200)]
    #[Assert\NotBlank]
    private string $title;

    /** Why we're proposing this ("Warum"). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $rationale = null;

    /** Expected benefit ("Erwarteter Nutzen"). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $expectedBenefit = null;

    #[ORM\Column(nullable: true)]
    private ?int $effortHours = null;

    #[ORM\Column(nullable: true)]
    private ?int $costCents = null;

    #[ORM\Column(length: 3)]
    private string $currency = 'EUR';

    /** Free-form timeframe label, e.g. "3 Wochen". */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $timeframeText = null;

    #[ORM\Column(length: 16, enumType: ProposalStatus::class, options: ['default' => 'new'])]
    private ProposalStatus $status = ProposalStatus::New;

    #[ORM\Column(length: 16, enumType: ProposalOrigin::class, options: ['default' => 'agency'])]
    private ProposalOrigin $origin = ProposalOrigin::Agency;

    /**
     * Optional A/B alternatives for comparison ("Varianten vergleichen").
     * Each: { label: string, effortHours?: int, costCents?: int }.
     *
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(type: 'json')]
    private array $variants = [];

    /**
     * Before/after mockup images for the pitch ("Vorher/Nachher-Mockup").
     * Agency-hosted image URLs (their asset host / CDN); rendered read-only in
     * the portal. Either may be null (e.g. only a proposed "after" design).
     */
    #[ORM\Column(length: 1024, nullable: true)]
    #[Assert\Url]
    #[Assert\Length(max: 1024)]
    private ?string $mockupBeforeUrl = null;

    #[ORM\Column(length: 1024, nullable: true)]
    #[Assert\Url]
    #[Assert\Length(max: 1024)]
    private ?string $mockupAfterUrl = null;

    /** Latest customer question/feedback ("Rückfrage"); sets status to InReview. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $customerFeedback = null;

    /** Set when accepted → the work item created for it. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Task $convertedTask = null;

    /** Reserved for the eventual offer generated on accept. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CustomerAgreement $convertedAgreement = null;

    /** The lightweight offer generated when this proposal was accepted. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ProjectOffer $convertedOffer = null;

    #[ORM\Column]
    private int $position = 0;

    public function getProject(): Project { return $this->project; }
    public function setProject(Project $project): self
    {
        $this->project = $project;
        $this->setWorkspace($project->getWorkspace());
        return $this;
    }

    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): self { $this->title = $title; return $this; }

    public function getRationale(): ?string { return $this->rationale; }
    public function setRationale(?string $v): self { $this->rationale = $v; return $this; }

    public function getExpectedBenefit(): ?string { return $this->expectedBenefit; }
    public function setExpectedBenefit(?string $v): self { $this->expectedBenefit = $v; return $this; }

    public function getEffortHours(): ?int { return $this->effortHours; }
    public function setEffortHours(?int $v): self { $this->effortHours = $v; return $this; }

    public function getCostCents(): ?int { return $this->costCents; }
    public function setCostCents(?int $v): self { $this->costCents = $v; return $this; }

    public function getCurrency(): string { return $this->currency; }
    public function setCurrency(string $v): self { $this->currency = $v; return $this; }

    public function getTimeframeText(): ?string { return $this->timeframeText; }
    public function setTimeframeText(?string $v): self { $this->timeframeText = $v; return $this; }

    public function getStatus(): ProposalStatus { return $this->status; }
    public function setStatus(ProposalStatus $v): self { $this->status = $v; return $this; }

    public function getOrigin(): ProposalOrigin { return $this->origin; }
    public function setOrigin(ProposalOrigin $v): self { $this->origin = $v; return $this; }

    /** @return list<array<string, mixed>> */
    public function getVariants(): array { return $this->variants; }

    /** @param list<array<string, mixed>> $variants */
    public function setVariants(array $variants): self { $this->variants = $variants; return $this; }

    public function getMockupBeforeUrl(): ?string { return $this->mockupBeforeUrl; }
    public function setMockupBeforeUrl(?string $v): self { $this->mockupBeforeUrl = $v; return $this; }

    public function getMockupAfterUrl(): ?string { return $this->mockupAfterUrl; }
    public function setMockupAfterUrl(?string $v): self { $this->mockupAfterUrl = $v; return $this; }

    public function getCustomerFeedback(): ?string { return $this->customerFeedback; }
    public function setCustomerFeedback(?string $v): self { $this->customerFeedback = $v; return $this; }

    public function getConvertedTask(): ?Task { return $this->convertedTask; }
    public function setConvertedTask(?Task $v): self { $this->convertedTask = $v; return $this; }

    public function getConvertedAgreement(): ?CustomerAgreement { return $this->convertedAgreement; }
    public function setConvertedAgreement(?CustomerAgreement $v): self { $this->convertedAgreement = $v; return $this; }

    public function getConvertedOffer(): ?ProjectOffer { return $this->convertedOffer; }
    public function setConvertedOffer(?ProjectOffer $v): self { $this->convertedOffer = $v; return $this; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $v): self { $this->position = $v; return $this; }
}
