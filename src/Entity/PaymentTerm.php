<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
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
use App\Module\RequiresModule;
use App\Repository\PaymentTermRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A payment term of the workspace, e.g. "30 Tage netto" or "14 Tage 2 %
 * Skonto, 30 Tage netto". Partners reference one for sales and one for
 * purchasing; documents (E1) copy the values when they are posted, so editing
 * a term never changes a posted invoice.
 *
 * Templates are created when sales or purchasing is switched on
 * ({@see \App\Erp\PaymentTermTemplates}). No Delete, for the same reason as
 * tax codes: partners and documents point at terms. A term that is no longer
 * offered is switched off (`active = false`).
 */
#[ORM\Entity(repositoryClass: PaymentTermRepository::class)]
#[ORM\Table(name: 'payment_terms')]
#[ORM\UniqueConstraint(name: 'payment_term_workspace_code_uniq', columns: ['workspace_id', 'code'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing)]
#[UniqueEntity(fields: ['workspace', 'code'], message: 'This payment term already exists.')]
#[ApiResource(
    shortName: 'PaymentTerm',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'code' => new QueryParameter(filter: new ExactFilter()),
                'active' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['position', 'code', 'netDays']),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('workspace.manage_settings', object.getWorkspace()) and (is_granted('module:sales', object.getWorkspace()) or is_granted('module:purchasing', object.getWorkspace()))",
        ),
        new Patch(
            security: "is_granted('workspace.manage_settings', object.getWorkspace())",
            securityPostDenormalize: "is_granted('workspace.manage_settings', object.getWorkspace())",
        ),
        // No Delete — see class comment.
    ],
    order: ['position' => 'ASC', 'netDays' => 'ASC'],
    paginationEnabled: false,
)]
class PaymentTerm
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'string', length: 32)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 32)]
    #[Assert\Regex(pattern: '/^[A-Za-z0-9][A-Za-z0-9.\-_]*$/', message: 'Use letters, digits and . - _ only.')]
    private string $code;

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $name;

    /** Days after the document date until the full amount is due; 0 = due immediately. */
    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 0, max: 365)]
    private int $netDays = 0;

    /** Early-payment discount in percent ("2.00"), null = none. */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, nullable: true)]
    #[Assert\Range(min: 0.01, max: 100)]
    private ?string $discountPercent = null;

    /** Days within which the discount applies. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    #[Assert\Range(min: 0, max: 365)]
    private ?int $discountDays = null;

    /**
     * Text printed on documents instead of the generated one, e.g. for a
     * customer-specific agreement. Null = generated from the values.
     */
    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    private ?string $printText = null;

    #[ORM\Column(type: 'boolean')]
    private bool $active = true;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    #[Assert\Callback]
    public function validateDiscount(ExecutionContextInterface $context): void
    {
        $hasPercent = $this->discountPercent !== null;
        $hasDays = $this->discountDays !== null;
        if ($hasPercent !== $hasDays) {
            $context->buildViolation('Discount percent and discount days go together.')
                ->atPath($hasPercent ? 'discountDays' : 'discountPercent')
                ->addViolation();

            return;
        }
        if ($hasDays && $this->discountDays >= $this->netDays) {
            $context->buildViolation('The discount period must end before the net period.')
                ->atPath('discountDays')
                ->addViolation();
        }
    }

    public function getCode(): string { return $this->code; }

    public function setCode(string $code): self { $this->code = trim($code); return $this; }

    public function getName(): string { return $this->name; }

    public function setName(string $name): self { $this->name = trim($name); return $this; }

    public function getNetDays(): int { return $this->netDays; }

    public function setNetDays(int $days): self { $this->netDays = $days; return $this; }

    public function getDiscountPercent(): ?string { return $this->discountPercent; }

    public function setDiscountPercent(string|int|float|null $percent): self
    {
        $this->discountPercent = $percent === null || $percent === '' ? null : number_format((float) $percent, 2, '.', '');
        return $this;
    }

    public function getDiscountDays(): ?int { return $this->discountDays; }

    public function setDiscountDays(?int $days): self { $this->discountDays = $days; return $this; }

    public function getPrintText(): ?string { return $this->printText; }

    public function setPrintText(?string $text): self
    {
        $text = $text === null ? null : trim($text);
        $this->printText = $text === '' ? null : $text;
        return $this;
    }

    public function isActive(): bool { return $this->active; }

    public function setActive(bool $active): self { $this->active = $active; return $this; }

    public function getPosition(): int { return $this->position; }

    public function setPosition(int $position): self { $this->position = $position; return $this; }
}
