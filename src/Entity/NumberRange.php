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
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\NumberRangeResetPolicy;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Erp\NumberFormatter;
use App\Module\RequiresModule;
use App\Repository\NumberRangeRepository;
use App\Validator\NumberRangeNotLowered;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Number range of one document type in one workspace, e.g. invoices as
 * `RE-{YYYY}-{#####}`, restarting every year.
 *
 * Numbers are handed out only by {@see \App\Erp\NumberAllocator}, which locks
 * this row for the duration of the surrounding transaction — that is what
 * makes them gapless and unique, an auto-increment would be neither (GoBD).
 * Through the API a range can be configured, but `nextNumber` can only move
 * up: lowering it would hand out a number twice. No DELETE for the same
 * reason; a range is created when its module is first switched on.
 */
#[ORM\Entity(repositoryClass: NumberRangeRepository::class)]
#[ORM\Table(name: 'number_ranges')]
#[ORM\UniqueConstraint(name: 'number_range_type_uniq', columns: ['workspace_id', 'document_type'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing)]
#[UniqueEntity(fields: ['workspace', 'documentType'], message: 'This document type already has a number range.')]
#[NumberRangeNotLowered]
#[ApiResource(
    shortName: 'NumberRange',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'documentType' => new QueryParameter(filter: new ExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('workspace.manage_settings', object.getWorkspace()) and is_granted('module:' ~ object.getDocumentType().module().value, object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('workspace.manage_settings', object.getWorkspace())",
            securityPostDenormalize: "is_granted('workspace.manage_settings', object.getWorkspace()) and is_granted('module:' ~ object.getDocumentType().module().value, object.getWorkspace())",
        ),
    ],
    paginationEnabled: false,
)]
class NumberRange
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'string', length: 32, enumType: BusinessDocumentType::class)]
    private BusinessDocumentType $documentType;

    /** Tokens: {YYYY} {YY} {MM} and exactly one counter {#…} (the number of # is the minimum width). */
    #[ORM\Column(type: 'string', length: 64)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    private string $pattern;

    #[ORM\Column(type: 'string', length: 16, enumType: NumberRangeResetPolicy::class)]
    private NumberRangeResetPolicy $resetPolicy = NumberRangeResetPolicy::Yearly;

    /** Where the counter starts again after a reset. */
    #[ORM\Column(type: 'integer')]
    #[Assert\Positive]
    private int $startNumber = 1;

    /** The number the next document gets. Can only be raised through the API. */
    #[ORM\Column(type: 'integer')]
    #[Assert\Positive]
    private int $nextNumber = 1;

    /** Counting period the counter belongs to ('2027', '2027-03', '' for never). */
    #[ORM\Column(type: 'string', length: 7, options: ['default' => ''])]
    #[ApiProperty(writable: false)]
    private string $currentPeriod = '';

    public function getDocumentType(): BusinessDocumentType { return $this->documentType; }

    public function setDocumentType(BusinessDocumentType $type): self
    {
        if (isset($this->documentType) && $this->documentType !== $type && $this->id !== null) {
            throw new \LogicException('The document type of a number range cannot change.');
        }
        $this->documentType = $type;
        return $this;
    }

    public function getPattern(): string { return $this->pattern; }
    public function setPattern(string $pattern): self { $this->pattern = trim($pattern); return $this; }

    public function getResetPolicy(): NumberRangeResetPolicy { return $this->resetPolicy; }
    public function setResetPolicy(NumberRangeResetPolicy $policy): self { $this->resetPolicy = $policy; return $this; }

    public function getStartNumber(): int { return $this->startNumber; }
    public function setStartNumber(int $n): self { $this->startNumber = $n; return $this; }

    public function getNextNumber(): int { return $this->nextNumber; }
    public function setNextNumber(int $n): self { $this->nextNumber = $n; return $this; }

    public function getCurrentPeriod(): string { return $this->currentPeriod; }

    /** What the next number would look like today — for the settings UI. */
    #[ApiProperty(writable: false)]
    public function getPreview(): ?string
    {
        if (!isset($this->pattern) || NumberFormatter::validate($this->pattern) !== null) {
            return null;
        }
        $today = new \DateTimeImmutable();
        $n = $this->resetPolicy->periodKey($today) === $this->currentPeriod ? $this->nextNumber : $this->startNumber;

        return NumberFormatter::format($this->pattern, $today, $n);
    }

    /**
     * Hands out the number for a document dated $date and advances the
     * counter. Only {@see \App\Erp\NumberAllocator} calls this, with the row
     * locked.
     *
     * A date in an earlier period than the current one is refused: after the
     * yearly reset a late 2026 invoice would otherwise get number 1 again.
     */
    public function take(\DateTimeImmutable $date): string
    {
        $period = $this->resetPolicy->periodKey($date);
        if ($period !== $this->currentPeriod) {
            if ($this->currentPeriod !== '' && $period !== '' && strcmp($period, $this->currentPeriod) < 0) {
                throw new \DomainException(\sprintf(
                    'Document date %s lies before the current numbering period %s of the %s range.',
                    $date->format('Y-m-d'), $this->currentPeriod, $this->documentType->value,
                ));
            }
            $this->currentPeriod = $period;
            $this->nextNumber = $this->startNumber;
        }

        $number = NumberFormatter::format($this->pattern, $date, $this->nextNumber);
        ++$this->nextNumber;

        return $number;
    }

    #[Assert\Callback]
    public function validatePattern(ExecutionContextInterface $context): void
    {
        if (!isset($this->pattern)) {
            return;
        }
        $error = NumberFormatter::validate($this->pattern);
        if ($error !== null) {
            $context->buildViolation($error)->atPath('pattern')->addViolation();
            return;
        }
        // A counter that restarts must be told apart by the period in the
        // number itself, otherwise RE-00001 would exist once per year.
        $hasYear = str_contains($this->pattern, '{YYYY}') || str_contains($this->pattern, '{YY}');
        $hasMonth = str_contains($this->pattern, '{MM}');
        $missing = match ($this->resetPolicy) {
            NumberRangeResetPolicy::Never => false,
            NumberRangeResetPolicy::Yearly => !$hasYear,
            NumberRangeResetPolicy::Monthly => !$hasYear || !$hasMonth,
        };
        if ($missing) {
            $context->buildViolation('A range that restarts {{ policy }} needs the period in the pattern ({YYYY} or {YY}, plus {MM} for monthly).')
                ->setParameter('{{ policy }}', $this->resetPolicy->value)
                ->atPath('pattern')
                ->addViolation();
        }
    }
}
