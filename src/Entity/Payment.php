<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\PaymentMethod;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\AuditableTrait;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Money received from (positive) or paid back to (negative) a customer
 * (erp-plan 2.6, E4). Allocations say which invoices and credit notes it
 * settles; whatever is not allocated stays on the payment as an unapplied
 * amount (overpayment, not yet matched).
 *
 * Payments are not documents: they carry no number and are not frozen. A
 * wrong one is deleted, which releases its allocations — both recorded in
 * the domain event log.
 *
 * Written through PaymentsController (POST /v1/payments, …/allocations,
 * DELETE), read as a plain resource.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payments')]
#[ORM\Index(name: 'payment_workspace_received_idx', columns: ['workspace_id', 'received_on'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Payments)]
#[ApiResource(
    shortName: 'Payment',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'customer' => new QueryParameter(filter: new UuidExactFilter()),
                'method' => new QueryParameter(filter: new ExactFilter()),
                'currency' => new QueryParameter(filter: new ExactFilter()),
                'receivedOn' => new QueryParameter(filter: new DateFilter()),
                'reference' => new QueryParameter(filter: new PartialSearchFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['receivedOn', 'amountMinor', 'createdAt']),
            ],
        ),
        new Get(security: "is_granted('payment.manage', object.getWorkspace())"),
    ],
    order: ['receivedOn' => 'DESC', 'createdAt' => 'DESC'],
)]
class Payment
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Customer $customer = null;

    /** Positive: received. Negative: paid back. Zero: an offset. */
    #[ORM\Column(type: 'bigint')]
    private int|string $amountMinor;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $receivedOn;

    #[ORM\Column(type: 'string', length: 20, enumType: PaymentMethod::class)]
    private PaymentMethod $method;

    /** Remittance information as the bank shows it (Verwendungszweck). */
    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(type: 'string', length: 160, nullable: true)]
    private ?string $payerName = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $note = null;

    /** Stored so "not fully allocated" can be filtered; kept by PaymentRecorder. */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int|string $allocatedMinor = 0;

    /** Handed to accounting (E4d); an exported payment is no longer deleted. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(writable: false)]
    private ?\DateTimeImmutable $exportedAt = null;

    /** @var Collection<int, PaymentAllocation> */
    #[ORM\OneToMany(targetEntity: PaymentAllocation::class, mappedBy: 'payment')]
    #[ApiProperty(readable: false)]
    private Collection $allocations;

    public function __construct(Workspace $workspace, ?Customer $customer, int $amountMinor, string $currency, \DateTimeImmutable $receivedOn, PaymentMethod $method)
    {
        $this->workspace = $workspace;
        $this->customer = $customer;
        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
        $this->receivedOn = $receivedOn;
        $this->method = $method;
        $this->allocations = new ArrayCollection();
    }

    public function getCustomer(): ?Customer { return $this->customer; }
    public function assignCustomer(Customer $customer): void { $this->customer = $customer; }
    public function getCustomerName(): ?string { return $this->customer?->getName(); }
    public function getAmountMinor(): int { return (int) $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getReceivedOn(): \DateTimeImmutable { return $this->receivedOn; }
    public function getMethod(): PaymentMethod { return $this->method; }
    public function getReference(): ?string { return $this->reference; }
    public function getPayerName(): ?string { return $this->payerName; }
    public function getNote(): ?string { return $this->note; }
    public function getAllocatedMinor(): int { return (int) $this->allocatedMinor; }
    public function getUnallocatedMinor(): int { return $this->getAmountMinor() - $this->getAllocatedMinor(); }

    /** @return Collection<int, PaymentAllocation> */
    public function getAllocations(): Collection { return $this->allocations; }

    /**
     * The allocations as the payment list shows them, without a request per row.
     *
     * @return list<array{id: string, document: string, documentNumber: ?string, documentType: string, amountMinor: int}>
     */
    public function getAllocationList(): array
    {
        return array_values(array_map(static fn (PaymentAllocation $a) => [
            'id' => (string) $a->getId()?->toRfc4122(),
            'document' => '/v1/business_documents/' . $a->getDocument()->getId()->toRfc4122(),
            'documentNumber' => $a->getDocument()->getNumber(),
            'documentType' => $a->getDocument()->getType()->value,
            'amountMinor' => $a->getAmountMinor(),
        ], $this->allocations->toArray()));
    }

    public function describe(?string $reference, ?string $payerName, ?string $note): void
    {
        $this->reference = $reference;
        $this->payerName = $payerName;
        $this->note = $note;
    }

    /** @internal PaymentRecorder only */
    public function setAllocatedMinor(int $allocated): void { $this->allocatedMinor = $allocated; }

    public function getCreatedByName(): ?string { return $this->getCreatedByUser()?->getFullName(); }

    public function getExportedAt(): ?\DateTimeImmutable { return $this->exportedAt; }

    /** @internal AccountingExporter only */
    public function markExported(?\DateTimeImmutable $at): void { $this->exportedAt = $at; }
}
