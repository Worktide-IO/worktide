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
use App\Entity\Enum\TaskPriority;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\SoftDeletableTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\TranslatableTrait;
use App\Entity\Trait\VersionedTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\PublicFormRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * A workspace-global form. Anyone with the {@see $slug} can GET its schema and
 * POST a submission at `/v1/forms/<slug>` — no authentication; the slug is the
 * only credential, so those routes live behind PUBLIC_ACCESS in security.yaml.
 * In the portal it's shown to the customers it's distributed to
 * ({@see $recipients}); an empty recipient set means staff-only (reachable via
 * the slug / internally, shown in no portal).
 *
 * Every valid submission records an audit {@see PublicFormSubmission} row. If a
 * target {@see $project} is set it ALSO materializes a {@see Task} there (status
 * / tracker / priority from the form defaults); with no project the submission
 * is recorded only (read via the submissions inbox). No moderation queue.
 *
 * Admin CRUD is exposed under `/v1/public_forms` (shortName-derived), kept
 * distinct from the public `/v1/forms/{slug}` controller routes.
 *
 * {@see $fields} is the form schema: a list of field definitions
 *   { key, label, type, required, options?, mapsTo? }
 * where `mapsTo` routes the submitted value to a native task field
 * (`title` | `description` | `priority`), to a custom field (`cf:<key>`,
 * resolved against {@see CustomFieldDefinition} by (workspace, target=task, key)),
 * or — when omitted — only into the recorded submission payload.
 *
 * Submission processing lives in {@see \App\Service\PublicFormSubmissionService}.
 */
#[ORM\Entity(repositoryClass: PublicFormRepository::class)]
#[ORM\Table(name: 'public_forms')]
#[ORM\UniqueConstraint(name: 'public_form_slug_unique', columns: ['slug'])]
#[ORM\Index(name: 'public_form_workspace_idx', columns: ['workspace_id'])]
#[ORM\Index(name: 'public_form_project_idx', columns: ['project_id'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'PublicForm',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'project' => new QueryParameter(filter: new UuidExactFilter()),
                'slug' => new QueryParameter(filter: new ExactFilter()),
                'title' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'isEnabled' => new QueryParameter(filter: new ExactFilter(), property: 'isEnabled', nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['title', 'slug', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object)"),
        new Post(security: "is_granted('ROLE_USER')"),
        new Patch(security: "is_granted('EDIT', object)"),
        new Delete(security: "is_granted('DELETE', object)"),
    ],
    mercure: true,
)]
class PublicForm implements TranslatableInterface
{
    use TranslatableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use SoftDeletableTrait;
    use WorkspaceScopedTrait;
    use VersionedTrait;
    use AuditableTrait;

    /** Public URL path segment — globally unique, lowercase kebab. */
    #[ORM\Column(length: 60)]
    private string $slug;

    #[ORM\Column(length: 160)]
    private string $title;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    /** Shown to the visitor after a successful submission. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $successMessage = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isEnabled = true;

    /**
     * Optional target project — a submission creates a Task here. Null = no task
     * (the submission is still recorded and read via the submissions inbox).
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Project $project = null;

    /**
     * Customers this form is distributed to — drives portal visibility. Empty =
     * staff-only (shown in no portal; still reachable via the public slug).
     *
     * @var Collection<int, Customer>
     */
    #[ORM\ManyToMany(targetEntity: Customer::class)]
    #[ORM\JoinTable(name: 'public_form_recipients')]
    private Collection $recipients;

    /** Status applied to created tasks; null falls back to the workspace default. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TaskStatus $defaultStatus = null;

    /** Tracker applied to created tasks; null lets the workspace default apply. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Tracker $defaultTracker = null;

    #[ORM\Column(length: 8, enumType: TaskPriority::class, nullable: true)]
    private ?TaskPriority $defaultPriority = null;

    /**
     * Legacy flat form schema (schema v1). Each entry:
     *   { "key": string, "label": string, "type": string,
     *     "required"?: bool, "options"?: list<string>, "mapsTo"?: string }
     *
     * Still the storage for v1 forms and always the fallback the
     * {@see \App\Service\Form\FormSchemaNormalizer} synthesises a v2 document
     * from when {@see $schema} is null. New engine capabilities live in $schema.
     *
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(type: 'json')]
    private array $fields = [];

    /**
     * Tally-like engine schema (schema v2), or null for legacy flat forms.
     * A nested document — pages → blocks — plus branching logic and computed
     * fields. The canonical shape is documented on
     * {@see \App\Service\Form\FormSchemaNormalizer}; everything downstream
     * consumes the *normalised* document that service produces, never this raw
     * column, so a null here transparently falls back to {@see $fields}.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'form_schema', type: 'json', nullable: true)]
    private ?array $schema = null;

    /** Schema generation: 1 = legacy flat {@see $fields}, 2 = {@see $schema} document. */
    #[ORM\Column(options: ['default' => 1])]
    private int $schemaVersion = 1;

    /** Optional cap on accepted submissions; null = unlimited. */
    #[ORM\Column(nullable: true)]
    private ?int $submissionLimit = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $submissionCount = 0;

    public function __construct()
    {
        $this->recipients = new ArrayCollection();
    }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $slug): self { $this->slug = $slug; return $this; }

    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): self { $this->title = $title; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $d): self { $this->description = $d; return $this; }

    public function getSuccessMessage(): ?string { return $this->successMessage; }
    public function setSuccessMessage(?string $m): self { $this->successMessage = $m; return $this; }

    public function isEnabled(): bool { return $this->isEnabled; }
    public function setIsEnabled(bool $e): self { $this->isEnabled = $e; return $this; }

    public function getProject(): ?Project { return $this->project; }
    public function setProject(?Project $project): self { $this->project = $project; return $this; }

    /** @return Collection<int, Customer> */
    public function getRecipients(): Collection { return $this->recipients; }

    public function addRecipient(Customer $customer): self
    {
        if (!$this->recipients->contains($customer)) {
            $this->recipients->add($customer);
        }

        return $this;
    }

    public function removeRecipient(Customer $customer): self
    {
        $this->recipients->removeElement($customer);

        return $this;
    }

    public function getDefaultStatus(): ?TaskStatus { return $this->defaultStatus; }
    public function setDefaultStatus(?TaskStatus $s): self { $this->defaultStatus = $s; return $this; }

    public function getDefaultTracker(): ?Tracker { return $this->defaultTracker; }
    public function setDefaultTracker(?Tracker $t): self { $this->defaultTracker = $t; return $this; }

    public function getDefaultPriority(): ?TaskPriority { return $this->defaultPriority; }
    public function setDefaultPriority(?TaskPriority $p): self { $this->defaultPriority = $p; return $this; }

    /** @return list<array<string, mixed>> */
    public function getFields(): array { return $this->fields; }

    /** @param list<array<string, mixed>> $fields */
    public function setFields(array $fields): self { $this->fields = $fields; return $this; }

    /** @return array<string, mixed>|null */
    public function getSchema(): ?array { return $this->schema; }

    /** @param array<string, mixed>|null $schema */
    public function setSchema(?array $schema): self { $this->schema = $schema; return $this; }

    public function getSchemaVersion(): int { return $this->schemaVersion; }
    public function setSchemaVersion(int $version): self { $this->schemaVersion = $version; return $this; }

    public function getSubmissionLimit(): ?int { return $this->submissionLimit; }
    public function setSubmissionLimit(?int $limit): self { $this->submissionLimit = $limit; return $this; }

    public function getSubmissionCount(): int { return $this->submissionCount; }
    public function setSubmissionCount(int $count): self { $this->submissionCount = $count; return $this; }
    public function incrementSubmissionCount(): self { ++$this->submissionCount; return $this; }
    /**
     * @return list<string>
     */
    public static function translatableFields(): array
    {
        return ['title', 'description', 'successMessage'];
    }

}
