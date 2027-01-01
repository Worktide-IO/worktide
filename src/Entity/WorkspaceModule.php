<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\WorkspaceModuleRepository;
use App\Validator\ModuleDependencies;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;

/**
 * One ERP module switched on or off for one workspace.
 *
 * A row exists once a module was enabled at least once; switching off keeps
 * the row (enabled = false) so the history of who enabled it stays visible.
 * No row means "off". Dependencies between modules are enforced by
 * {@see ModuleDependencies}: a module can only be enabled when the modules it
 * requires are on, and only be disabled when nothing that requires it is on.
 *
 * Toggling is a workspace setting (`workspace.manage_settings`), reading is
 * open to every member — the SPA needs it to decide what to show.
 */
#[ORM\Entity(repositoryClass: WorkspaceModuleRepository::class)]
#[ORM\Table(name: 'workspace_modules')]
#[ORM\UniqueConstraint(name: 'workspace_module_code_uniq', columns: ['workspace_id', 'code'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['workspace', 'code'], message: 'This module already has an entry; change it instead.')]
#[ModuleDependencies]
#[ApiResource(
    shortName: 'WorkspaceModule',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'code' => new QueryParameter(filter: new ExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('workspace.manage_settings', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('workspace.manage_settings', object.getWorkspace())",
            securityPostDenormalize: "is_granted('workspace.manage_settings', object.getWorkspace())",
        ),
    ],
    paginationEnabled: false,
)]
class WorkspaceModule
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'string', length: 32, enumType: WorkspaceModuleCode::class)]
    private WorkspaceModuleCode $code;

    #[ORM\Column(type: 'boolean')]
    private bool $enabled = true;

    /** Last time the module was switched on; kept when it is switched off again. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $enabledAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'enabled_by_user_id', nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?User $enabledBy = null;

    public function getCode(): WorkspaceModuleCode { return $this->code; }

    public function setCode(WorkspaceModuleCode $code): self
    {
        // The code identifies the row; changing it would silently move the
        // history of one module to another.
        if (isset($this->code) && $this->code !== $code && $this->id !== null) {
            throw new \LogicException('The module code of an existing entry cannot change.');
        }
        $this->code = $code;
        return $this;
    }

    public function isEnabled(): bool { return $this->enabled; }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;
        return $this;
    }

    public function getEnabledAt(): ?\DateTimeImmutable { return $this->enabledAt; }
    public function getEnabledBy(): ?User { return $this->enabledBy; }

    /** Called by {@see \App\EventSubscriber\WorkspaceModuleStampListener} when the module goes on. */
    public function stampEnabled(?User $by, \DateTimeImmutable $at): self
    {
        $this->enabledAt = $at;
        $this->enabledBy = $by;
        return $this;
    }
}
