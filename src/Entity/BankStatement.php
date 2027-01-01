<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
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
 * One account statement or notification from an imported camt file
 * (camt.052/053/054, erp-plan 2.6, E4b). A file may hold several — one per
 * account. The file itself is not kept: its transactions are the record,
 * and the SHA-256 recognises a file imported twice.
 *
 * Written through BankStatementsController (import, delete), read as a
 * plain resource.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bank_statements')]
#[ORM\UniqueConstraint(name: 'bank_statement_file_uniq', columns: ['workspace_id', 'file_sha256', 'position'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Payments)]
#[ApiResource(
    shortName: 'BankStatement',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'accountIban' => new QueryParameter(filter: new ExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['createdAt', 'toDate']),
            ],
        ),
        new Get(security: "is_granted('payment.manage', object.getWorkspace())"),
    ],
    order: ['createdAt' => 'DESC'],
)]
class BankStatement
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    /** camt.052, camt.053 or camt.054 */
    #[ORM\Column(type: 'string', length: 10)]
    private string $format;

    #[ORM\Column(type: 'string', length: 35, nullable: true)]
    private ?string $messageId;

    #[ORM\Column(type: 'string', length: 34, nullable: true)]
    private ?string $accountIban;

    #[ORM\Column(type: 'string', length: 3, nullable: true)]
    private ?string $currency;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $fromDate;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $toDate;

    #[ORM\Column(type: 'string', length: 255)]
    private string $fileName;

    #[ORM\Column(name: 'file_sha256', type: 'string', length: 64)]
    private string $fileSha256;

    /** Which statement of the file this is (files hold one per account). */
    #[ORM\Column(type: 'smallint')]
    private int $position;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $transactionCount = 0;

    /** Transactions of this statement already known from an earlier file (camt.054, then camt.053). */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $duplicateCount = 0;

    public function __construct(
        Workspace $workspace,
        string $format,
        ?string $messageId,
        ?string $accountIban,
        ?string $currency,
        ?\DateTimeImmutable $fromDate,
        ?\DateTimeImmutable $toDate,
        string $fileName,
        string $fileSha256,
        int $position,
    ) {
        $this->workspace = $workspace;
        $this->format = $format;
        $this->messageId = $messageId;
        $this->accountIban = $accountIban;
        $this->currency = $currency;
        $this->fromDate = $fromDate;
        $this->toDate = $toDate;
        $this->fileName = mb_substr($fileName, 0, 255);
        $this->fileSha256 = $fileSha256;
        $this->position = $position;
    }

    public function getFormat(): string { return $this->format; }
    public function getMessageId(): ?string { return $this->messageId; }
    public function getAccountIban(): ?string { return $this->accountIban; }
    public function getCurrency(): ?string { return $this->currency; }
    public function getFromDate(): ?\DateTimeImmutable { return $this->fromDate; }
    public function getToDate(): ?\DateTimeImmutable { return $this->toDate; }
    public function getFileName(): string { return $this->fileName; }
    public function getFileSha256(): string { return $this->fileSha256; }
    public function getPosition(): int { return $this->position; }
    public function getTransactionCount(): int { return $this->transactionCount; }
    public function getDuplicateCount(): int { return $this->duplicateCount; }

    /** @internal BankStatementImporter only */
    public function setCounts(int $imported, int $duplicates): void
    {
        $this->transactionCount = $imported;
        $this->duplicateCount = $duplicates;
    }

    public function getCreatedByName(): ?string { return $this->getCreatedByUser()?->getFullName(); }
}
