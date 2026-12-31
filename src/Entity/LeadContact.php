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
use App\Entity\Enum\LeadActivityChannel;
use App\Entity\Enum\LeadBuyingRole;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\LeadContactRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A person at a {@see Lead} account. Key-account acquisition works through
 * several people at once — the decision maker, purchasing, a champion in
 * product management — each approached with their own hook and at their own
 * pace, so each carries an individual stage next to the account's.
 *
 * The workspace always equals the lead's workspace: it is copied from the lead
 * on persist ({@see syncWorkspaceFromLead()}), never taken from the request
 * body, so a contact can't be planted in another tenant via a foreign lead IRI
 * plus a mismatching workspace.
 */
#[ORM\Entity(repositoryClass: LeadContactRepository::class)]
#[ORM\Table(name: 'lead_contacts')]
#[ORM\Index(name: 'lead_contact_lead_idx', columns: ['lead_id'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'LeadContact',
    operations: [
        new GetCollection(security: "is_granted('ROLE_USER')"),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('EDIT', object.getLead().getWorkspace())",
        ),
        new Patch(
            security: "is_granted('EDIT', object.getWorkspace())",
            securityPostDenormalize: "is_granted('EDIT', object.getLead().getWorkspace())",
        ),
        new Delete(security: "is_granted('EDIT', object.getWorkspace())"),
    ],
    paginationEnabled: false,
    mercure: true,
)]
#[ApiFilter(SearchFilter::class, properties: ['workspace' => 'exact', 'lead' => 'exact', 'name' => 'partial'])]
#[ApiFilter(OrderFilter::class, properties: ['position', 'name', 'lastContactedAt'])]
class LeadContact
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(inversedBy: 'contacts')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Lead $lead;

    #[ORM\Column(length: 160)]
    private string $name = '';

    /** Job title, e.g. "Leitung Haustechnik". */
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $jobTitle = null;

    #[ORM\Column(length: 20, enumType: LeadBuyingRole::class, nullable: true)]
    private ?LeadBuyingRole $buyingRole = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $linkedinUrl = null;

    /**
     * The individual angle for this person ("Vortrag zur Wasserbilanz im
     * Fertighaus") — what makes the approach personal instead of a mass mail.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $hook = null;

    #[ORM\Column(length: 16, enumType: LeadActivityChannel::class, nullable: true)]
    private ?LeadActivityChannel $preferredChannel = null;

    /** Where the approach to this person stands; null = not yet approached. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?LeadPipelineStage $stage = null;

    /** Stamped by "Kontakt dokumentieren" — not client-writable. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastContactedAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function syncWorkspaceFromLead(): void
    {
        $this->setWorkspace($this->lead->getWorkspace());
    }

    public function getLead(): Lead { return $this->lead; }
    public function setLead(Lead $lead): self { $this->lead = $lead; $this->setWorkspace($lead->getWorkspace()); return $this; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = trim($name); return $this; }

    public function getJobTitle(): ?string { return $this->jobTitle; }
    public function setJobTitle(?string $jobTitle): self { $this->jobTitle = $jobTitle; return $this; }

    public function getBuyingRole(): ?LeadBuyingRole { return $this->buyingRole; }
    public function setBuyingRole(?LeadBuyingRole $role): self { $this->buyingRole = $role; return $this; }

    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): self { $this->email = $email !== null ? mb_strtolower(trim($email)) : null; return $this; }

    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $phone): self { $this->phone = $phone; return $this; }

    public function getLinkedinUrl(): ?string { return $this->linkedinUrl; }
    public function setLinkedinUrl(?string $url): self { $this->linkedinUrl = $url; return $this; }

    public function getHook(): ?string { return $this->hook; }
    public function setHook(?string $hook): self { $this->hook = $hook; return $this; }

    public function getPreferredChannel(): ?LeadActivityChannel { return $this->preferredChannel; }
    public function setPreferredChannel(?LeadActivityChannel $channel): self { $this->preferredChannel = $channel; return $this; }

    public function getStage(): ?LeadPipelineStage { return $this->stage; }
    public function setStage(?LeadPipelineStage $stage): self { $this->stage = $stage; return $this; }

    public function getLastContactedAt(): ?\DateTimeImmutable { return $this->lastContactedAt; }

    /** Not exposed as a setter to the API — only the documentation flow stamps it. */
    public function markContacted(\DateTimeImmutable $at): self
    {
        if ($this->lastContactedAt === null || $at > $this->lastContactedAt) {
            $this->lastContactedAt = $at;
        }
        return $this;
    }

    public function getNotes(): ?string { return $this->notes; }
    public function setNotes(?string $notes): self { $this->notes = $notes; return $this; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
