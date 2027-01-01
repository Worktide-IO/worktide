<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\Discipline;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\ExternalReferenceTrait;
use App\Entity\Trait\SoftDeletableTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\VersionedTrait;
use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\HasLifecycleCallbacks]
// Writes are intentionally NOT exposed here: users are created only through
// dedicated controllers (SetupController, WorkspaceInvitationAcceptController,
// PortalAccessGrantController) and edited via MeProfileController — never via a
// generic API Platform Post/Patch, which would let any authenticated user set
// their own `roles` (→ ROLE_SUPER_ADMIN) or overwrite another user's password
// hash. Reads are scoped to co-workspace users by WorkspaceScopeExtension.
#[ApiResource(
    shortName: 'User',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'id' => new QueryParameter(filter: new UuidExactFilter()),
                'email' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'firstName' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'lastName' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['email', 'lastName', 'firstName', 'createdAt', 'lastLoginAt']),
            ],
        ),
        new Get(security: "is_granted('ROLE_USER')"),
    ],
)]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    use EntityIdTrait;
    use TimestampableTrait;
    use SoftDeletableTrait;
    use VersionedTrait;
    use ExternalReferenceTrait;

    #[ORM\Column(length: 180, unique: true)]
    private string $email;

    #[ORM\Column]
    private string $password;

    /** @var list<string> */
    #[ORM\Column]
    private array $roles = [];

    #[ORM\Column(length: 100)]
    private string $firstName = '';

    #[ORM\Column(length: 100)]
    private string $lastName = '';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    /**
     * Preferred display language (a supported-locale code, e.g. "de" / "en").
     * Null = no explicit preference → the LocaleResolver falls back to the
     * workspace locale, then the app default. Applies to both the staff SPA
     * and the customer portal (both are User rows). Written only via
     * MeProfileController, validated against app.supported_locales.
     */
    #[ORM\Column(length: 8, nullable: true)]
    private ?string $preferredLanguage = null;

    /**
     * Skill discipline (developer/designer/…) — drives role-based ticket
     * offering + AI scheduling. Set via MeProfileController (self) or member edit.
     */
    #[ORM\Column(length: 20, nullable: true, enumType: Discipline::class)]
    private ?Discipline $discipline = null;

    /** @var Collection<int, WorkspaceMember> */
    #[ORM\OneToMany(targetEntity: WorkspaceMember::class, mappedBy: 'user', orphanRemoval: true)]
    private Collection $workspaceMemberships;

    public function __construct()
    {
        $this->workspaceMemberships = new ArrayCollection();
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = $email;
        return $this;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    #[Ignore]
    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashed): self
    {
        $this->password = $hashed;
        return $this;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // Portal users (external CRM contacts) are deliberately NOT ROLE_USER:
        // the `^/v1 → ROLE_USER` firewall baseline must lock them out of every
        // staff endpoint. Granting the implicit ROLE_USER here would defeat
        // that boundary. Everyone else keeps the historical implicit ROLE_USER.
        if (!\in_array('ROLE_PORTAL', $roles, true)) {
            $roles[] = 'ROLE_USER';
        }
        return array_values(array_unique($roles));
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): self
    {
        $this->roles = $roles;
        return $this;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): self
    {
        $this->firstName = $firstName;
        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): self
    {
        $this->lastName = $lastName;
        return $this;
    }

    public function getFullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName) ?: $this->email;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(?\DateTimeImmutable $when): self
    {
        $this->lastLoginAt = $when;
        return $this;
    }

    public function getPreferredLanguage(): ?string
    {
        return $this->preferredLanguage;
    }

    public function setPreferredLanguage(?string $locale): self
    {
        $this->preferredLanguage = $locale;
        return $this;
    }

    public function getDiscipline(): ?Discipline
    {
        return $this->discipline;
    }

    public function setDiscipline(?Discipline $discipline): self
    {
        $this->discipline = $discipline;
        return $this;
    }

    /** @return Collection<int, WorkspaceMember> */
    public function getWorkspaceMemberships(): Collection
    {
        return $this->workspaceMemberships;
    }

    public function eraseCredentials(): void
    {
    }
}
