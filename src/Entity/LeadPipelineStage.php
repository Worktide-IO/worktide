<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Entity\Enum\LeadStageOutcome;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\LeadPipelineStageRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One step of a workspace's acquisition pipeline ("0 · Offen" … "6 · Gewonnen").
 *
 * Configurable per workspace like {@see TaskStatus}: name, colour, order and the
 * criterion that must hold to reach the stage are free text. What the stage
 * *means* to the code is fixed by {@see LeadStageOutcome} — so renaming
 * "Gewonnen" to "Rahmenvertrag" never breaks conversion or the progress bar.
 *
 * Every workspace gets a default set on creation
 * ({@see \App\Service\Lead\LeadPipelineStageProvisioner}). Exactly one stage
 * per workspace is the default for new leads.
 *
 * onDelete RESTRICT on {@see Lead::$stage}: a stage still holding leads cannot
 * be deleted; the admin moves them first.
 */
#[ORM\Entity(repositoryClass: LeadPipelineStageRepository::class)]
#[ORM\Table(name: 'lead_pipeline_stages')]
#[ORM\UniqueConstraint(name: 'lead_stage_workspace_name_unique', columns: ['workspace_id', 'name'])]
#[ORM\Index(name: 'lead_stage_workspace_position_idx', columns: ['workspace_id', 'position'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'LeadPipelineStage',
    operations: [
        new GetCollection(security: "is_granted('ROLE_USER')"),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        // Shaping the pipeline is workspace configuration → owner/admin (EDIT).
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('EDIT', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('EDIT', object.getWorkspace())",
            securityPostDenormalize: "is_granted('EDIT', object.getWorkspace())",
        ),
        new Delete(security: "is_granted('EDIT', object.getWorkspace())"),
    ],
    paginationEnabled: false,
)]
#[ApiFilter(SearchFilter::class, properties: ['workspace' => 'exact', 'outcome' => 'exact'])]
#[ApiFilter(OrderFilter::class, properties: ['position', 'name'])]
class LeadPipelineStage
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(length: 60)]
    private string $name = '';

    /** Short subtitle on the overview tile, e.g. "noch nicht bearbeitet". */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $description = null;

    /**
     * What must be true to move a lead INTO this stage, e.g. "ein
     * Gesprächstermin ist mit Datum bestätigt". Shown on the lead page next to
     * the "Weiter auf Stufe …" button so the team applies stages the same way.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $criterion = null;

    #[ORM\Column(length: 16)]
    private string $color = '#64748b';

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column(length: 16, enumType: LeadStageOutcome::class)]
    private LeadStageOutcome $outcome = LeadStageOutcome::Progress;

    /** New leads (import, research agent, manual) land here. */
    #[ORM\Column(options: ['default' => false])]
    private bool $isDefault = false;

    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = trim($name); return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): self { $this->description = $description; return $this; }

    public function getCriterion(): ?string { return $this->criterion; }
    public function setCriterion(?string $criterion): self { $this->criterion = $criterion; return $this; }

    public function getColor(): string { return $this->color; }
    public function setColor(string $color): self { $this->color = $color; return $this; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): self { $this->position = $position; return $this; }

    public function getOutcome(): LeadStageOutcome { return $this->outcome; }
    public function setOutcome(LeadStageOutcome $outcome): self { $this->outcome = $outcome; return $this; }

    public function isDefault(): bool { return $this->isDefault; }
    public function setIsDefault(bool $v): self { $this->isDefault = $v; return $this; }
    // Serializer strips the `is` prefix → exposed as `default`; PropertyAccess
    // needs a matching mutator for the API to accept writes.
    public function setDefault(bool $v): self { return $this->setIsDefault($v); }
}
