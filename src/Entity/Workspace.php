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
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\ExternalReferenceTrait;
use App\Entity\Trait\SoftDeletableTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\VersionedTrait;
use App\Repository\WorkspaceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: WorkspaceRepository::class)]
#[ORM\Table(name: 'workspaces')]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'Workspace',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'name' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'slug' => new QueryParameter(filter: new ExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['name', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object)"),
        new Post(security: "is_granted('ROLE_USER')"),
        new Patch(security: "is_granted('EDIT', object)"),
        new Delete(security: "is_granted('DELETE', object)"),
    ],
)]
class Workspace
{
    use EntityIdTrait;
    use TimestampableTrait;
    use SoftDeletableTrait;
    use VersionedTrait;
    use AuditableTrait;
    use ExternalReferenceTrait;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 60, unique: true)]
    private string $slug;

    #[ORM\Column(length: 8)]
    private string $locale = 'de';

    #[ORM\Column(length: 64)]
    private string $timezone = 'Europe/Berlin';

    /**
     * Free-form workspace settings as JSON. Currently holds:
     *
     *   {
     *     "sessionTtl": {
     *       "access":  3600,   // seconds, null = inherit Lexik default
     *       "refresh": 2592000 // INFO-only here; gesdinet TTL is global
     *     }
     *   }
     *
     * Future settings (project-number pattern, billing prefs, …) extend
     * this without a new migration each time. Validated client-side and
     * — for the security-relevant keys — by the JWTCreatedListener which
     * is the single authority on access-token TTL.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $settings = null;

    /** @var Collection<int, WorkspaceMember> */
    #[ORM\OneToMany(targetEntity: WorkspaceMember::class, mappedBy: 'workspace', orphanRemoval: true)]
    private Collection $members;

    public function __construct()
    {
        $this->members = new ArrayCollection();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;
        return $this;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): self
    {
        $this->locale = $locale;
        return $this;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): self
    {
        $this->timezone = $timezone;
        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getSettings(): ?array
    {
        return $this->settings;
    }

    /** @param array<string, mixed>|null $settings */
    public function setSettings(?array $settings): self
    {
        $this->settings = $settings;
        return $this;
    }

    /**
     * Access-token TTL in seconds, or null if this workspace inherits the
     * Lexik default. Walks the JSON tree defensively because the JSON
     * shape is free-form by design.
     */
    public function getSessionAccessTtl(): ?int
    {
        $raw = $this->settings['sessionTtl']['access'] ?? null;
        return is_int($raw) && $raw > 0 ? $raw : null;
    }

    /** @return Collection<int, WorkspaceMember> */
    public function getMembers(): Collection
    {
        return $this->members;
    }
}
