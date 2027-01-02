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
use App\Entity\Enum\TaxCategory;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use App\Repository\TaxCodeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A tax code of the workspace: country, treatment and rate, e.g. "DE-19"
 * (Germany, standard rate, 19 %) or "CH-8.1".
 *
 * Templates for DE, AT and CH are created when the sales module is first
 * switched on ({@see \App\Erp\TaxCodeTemplates}); the workspace can adapt,
 * add or deactivate them. Rates change over time (CH raised its rates on
 * 1.1.2024), hence validFrom/validTo instead of editing a rate in place —
 * documents copy the rate when they are posted (E1), so changing a code
 * never alters a posted document.
 */
#[ORM\Entity(repositoryClass: TaxCodeRepository::class)]
#[ORM\Table(name: 'tax_codes')]
#[ORM\UniqueConstraint(name: 'tax_code_workspace_code_uniq', columns: ['workspace_id', 'code'])]
#[ORM\Index(name: 'tax_code_country_idx', columns: ['workspace_id', 'country', 'category'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing)]
#[UniqueEntity(fields: ['workspace', 'code'], message: 'This tax code already exists.')]
#[ApiResource(
    shortName: 'TaxCode',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'country' => new QueryParameter(filter: new ExactFilter()),
                'category' => new QueryParameter(filter: new ExactFilter()),
                'code' => new QueryParameter(filter: new ExactFilter()),
                'active' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['country', 'position', 'code']),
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
        // No Delete: document lines will reference tax codes (E1), and a posted
        // invoice must keep pointing at the code it was calculated with. A code
        // that is no longer used is switched off (`active = false`) or ended
        // with `validTo`; a new rate gets a new code.
    ],
    order: ['country' => 'ASC', 'position' => 'ASC'],
    paginationEnabled: false,
)]
class TaxCode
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

    /** ISO 3166-1 alpha-2 country the code applies to. */
    #[ORM\Column(type: 'string', length: 2)]
    #[Assert\NotBlank]
    #[Assert\Country]
    private string $country;

    #[ORM\Column(type: 'string', length: 24, enumType: TaxCategory::class)]
    private TaxCategory $category = TaxCategory::Standard;

    /** Rate in percent as a decimal string, e.g. "19.00" or "8.10". */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    #[Assert\NotBlank]
    #[Assert\Range(min: 0, max: 100)]
    private string $ratePercent = '0.00';

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $active = true;

    /** Tax key for the accounting export (DATEV "BU-Schlüssel"); depends on the chart of accounts. */
    #[ORM\Column(type: 'string', length: 8, nullable: true)]
    #[Assert\Length(max: 8)]
    private ?string $accountingKey = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    public function getCode(): string { return $this->code; }
    public function setCode(string $code): self { $this->code = trim($code); return $this; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = trim($name); return $this; }
    public function getCountry(): string { return $this->country; }
    public function setCountry(string $country): self { $this->country = strtoupper(trim($country)); return $this; }
    public function getCategory(): TaxCategory { return $this->category; }
    public function setCategory(TaxCategory $category): self { $this->category = $category; return $this; }
    public function getRatePercent(): string { return $this->ratePercent; }

    public function setRatePercent(string|int|float $rate): self
    {
        // Normalise to the column's two decimals so "19" and "19.00" compare equal.
        $this->ratePercent = number_format((float) $rate, 2, '.', '');
        return $this;
    }

    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function setValidFrom(?\DateTimeImmutable $d): self { $this->validFrom = $d; return $this; }
    public function getValidTo(): ?\DateTimeImmutable { return $this->validTo; }
    public function setValidTo(?\DateTimeImmutable $d): self { $this->validTo = $d; return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): self { $this->active = $active; return $this; }
    public function getAccountingKey(): ?string { return $this->accountingKey; }
    public function setAccountingKey(?string $key): self { $this->accountingKey = $key !== null && trim($key) !== '' ? trim($key) : null; return $this; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): self { $this->position = $position; return $this; }

    /** Whether the code applies on $date (inclusive bounds, null = open). */
    public function isValidOn(\DateTimeInterface $date): bool
    {
        $day = $date->format('Y-m-d');

        return $this->active
            && ($this->validFrom === null || $this->validFrom->format('Y-m-d') <= $day)
            && ($this->validTo === null || $this->validTo->format('Y-m-d') >= $day);
    }

    #[Assert\Callback]
    public function validateConsistency(ExecutionContextInterface $context): void
    {
        if ($this->category->isZeroRated() && (float) $this->ratePercent !== 0.0) {
            $context->buildViolation('A {{ category }} code has a rate of 0 %.')
                ->setParameter('{{ category }}', $this->category->value)
                ->atPath('ratePercent')->addViolation();
        }
        if (!$this->category->isZeroRated() && (float) $this->ratePercent === 0.0) {
            $context->buildViolation('A {{ category }} code needs a rate above 0 %; use "zero" for a zero rate.')
                ->setParameter('{{ category }}', $this->category->value)
                ->atPath('ratePercent')->addViolation();
        }
        if ($this->validFrom !== null && $this->validTo !== null && $this->validTo < $this->validFrom) {
            $context->buildViolation('validTo lies before validFrom.')->atPath('validTo')->addViolation();
        }
    }
}
