<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;

/**
 * The part of a payment that settles one invoice or credit note. The amount
 * has the sign of the document's open amount: positive on an invoice,
 * negative on a credit note (money paid back, or the credit used up in an
 * offset). Created and removed through PaymentsController only.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment_allocations')]
#[ORM\Index(name: 'payment_allocation_document_idx', columns: ['document_id'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Payments)]
#[ApiResource(
    shortName: 'PaymentAllocation',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'payment' => new QueryParameter(filter: new UuidExactFilter()),
                'document' => new QueryParameter(filter: new UuidExactFilter()),
            ],
        ),
        new Get(security: "is_granted('payment.manage', object.getWorkspace())"),
    ],
    order: ['createdAt' => 'ASC'],
)]
class PaymentAllocation
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Payment::class, inversedBy: 'allocations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Payment $payment;

    #[ORM\ManyToOne(targetEntity: BusinessDocument::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private BusinessDocument $document;

    #[ORM\Column(type: 'bigint')]
    private int|string $amountMinor;

    public function __construct(Payment $payment, BusinessDocument $document, int $amountMinor)
    {
        $this->workspace = $payment->getWorkspace();
        $this->payment = $payment;
        $this->document = $document;
        $this->amountMinor = $amountMinor;
    }

    public function getPayment(): Payment { return $this->payment; }
    public function getDocument(): BusinessDocument { return $this->document; }
    public function getAmountMinor(): int { return (int) $this->amountMinor; }

    /** For lists on the document: no second request for the payment. */
    public function getReceivedOn(): \DateTimeImmutable { return $this->payment->getReceivedOn(); }
    public function getMethod(): string { return $this->payment->getMethod()->value; }

    #[ApiProperty(readable: true)]
    public function getDocumentNumber(): ?string { return $this->document->getNumber(); }
}
