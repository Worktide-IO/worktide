<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;

/**
 * One booked transaction from a bank statement (E4b). It is open until it is
 * booked as a payment or set aside as ignored (supplier payments, fees, …).
 * Deleting the payment makes it open again (the link is SET NULL).
 *
 * The fingerprint recognises the same transaction in a later file, so a
 * camt.054 notification followed by the day's camt.053 is imported once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bank_transactions')]
#[ORM\UniqueConstraint(name: 'bank_transaction_fingerprint_uniq', columns: ['workspace_id', 'fingerprint'])]
#[ORM\Index(name: 'bank_transaction_workspace_booking_idx', columns: ['workspace_id', 'booking_date'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Payments)]
#[ApiResource(
    shortName: 'BankTransaction',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'statement' => new QueryParameter(filter: new UuidExactFilter()),
                'ignored' => new QueryParameter(filter: new BooleanFilter()),
                'exists[:property]' => new QueryParameter(filter: new ExistsFilter(), properties: ['payment']),
                'bookingDate' => new QueryParameter(filter: new DateFilter()),
                'remittance' => new QueryParameter(filter: new PartialSearchFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['bookingDate', 'amountMinor']),
            ],
        ),
        new Get(security: "is_granted('payment.manage', object.getWorkspace())"),
    ],
    order: ['bookingDate' => 'DESC', 'createdAt' => 'DESC'],
)]
class BankTransaction
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: BankStatement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private BankStatement $statement;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $bookingDate;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $valueDate;

    /** Positive: credit (money in). Negative: debit. */
    #[ORM\Column(type: 'bigint')]
    private int|string $amountMinor;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency;

    #[ORM\Column(type: 'string', length: 140, nullable: true)]
    private ?string $counterpartyName;

    #[ORM\Column(type: 'string', length: 34, nullable: true)]
    private ?string $counterpartyIban;

    /** Unstructured remittance (Verwendungszweck). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $remittance;

    /** Structured creditor reference: QR reference or ISO 11649 (RF…). */
    #[ORM\Column(type: 'string', length: 35, nullable: true)]
    private ?string $reference;

    #[ORM\Column(type: 'string', length: 35, nullable: true)]
    private ?string $endToEndId;

    #[ORM\Column(type: 'string', length: 64)]
    #[ApiProperty(readable: false)]
    private string $fingerprint;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Payment $payment = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $ignored = false;

    public function __construct(
        BankStatement $statement,
        \DateTimeImmutable $bookingDate,
        ?\DateTimeImmutable $valueDate,
        int $amountMinor,
        string $currency,
        ?string $counterpartyName,
        ?string $counterpartyIban,
        ?string $remittance,
        ?string $reference,
        ?string $endToEndId,
        string $fingerprint,
    ) {
        $this->workspace = $statement->getWorkspace();
        $this->statement = $statement;
        $this->bookingDate = $bookingDate;
        $this->valueDate = $valueDate;
        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
        $this->counterpartyName = $counterpartyName === null ? null : mb_substr($counterpartyName, 0, 140);
        $this->counterpartyIban = $counterpartyIban;
        $this->remittance = $remittance;
        $this->reference = $reference === null ? null : mb_substr($reference, 0, 35);
        $this->endToEndId = $endToEndId === null ? null : mb_substr($endToEndId, 0, 35);
        $this->fingerprint = $fingerprint;
    }

    public function getStatement(): BankStatement { return $this->statement; }
    public function getBookingDate(): \DateTimeImmutable { return $this->bookingDate; }
    public function getValueDate(): ?\DateTimeImmutable { return $this->valueDate; }
    public function getAmountMinor(): int { return (int) $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getCounterpartyName(): ?string { return $this->counterpartyName; }
    public function getCounterpartyIban(): ?string { return $this->counterpartyIban; }
    public function getRemittance(): ?string { return $this->remittance; }
    public function getReference(): ?string { return $this->reference; }
    public function getEndToEndId(): ?string { return $this->endToEndId; }
    public function getFingerprint(): string { return $this->fingerprint; }
    public function getPayment(): ?Payment { return $this->payment; }
    public function isIgnored(): bool { return $this->ignored; }

    /** open | booked | ignored */
    public function getState(): string
    {
        return $this->payment !== null ? 'booked' : ($this->ignored ? 'ignored' : 'open');
    }

    /** What the booked payment settles, for the list without a request per row. */
    public function getPaymentDocuments(): array
    {
        if ($this->payment === null) {
            return [];
        }

        return array_map(static fn (array $a) => ['number' => $a['documentNumber'], 'document' => $a['document']], $this->payment->getAllocationList());
    }

    /** @internal BankTransactionBooker only */
    public function book(Payment $payment): void
    {
        $this->payment = $payment;
        $this->ignored = false;
    }

    /** @internal PaymentRecorder only, when the payment is deleted */
    public function unbook(): void { $this->payment = null; }

    /** @internal BankTransactionBooker only */
    public function setIgnored(bool $ignored): void { $this->ignored = $ignored; }
}
