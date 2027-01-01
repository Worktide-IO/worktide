<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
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
 * One hand-over to accounting (erp-plan 2.6, E4d): a DATEV booking batch
 * with its document images as one ZIP, kept in the file storage with a
 * checksum. What it contains is marked exported, so the next export does
 * not book it twice; deleting the export releases it again (the consultant
 * rejected the batch) — the newest only, since later exports build on the
 * earlier ones.
 *
 * Written through AccountingExportsController, read as a plain resource.
 */
#[ORM\Entity]
#[ORM\Table(name: 'accounting_exports')]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::AccountingExport)]
#[ApiResource(
    shortName: 'AccountingExport',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['createdAt', 'periodTo']),
            ],
        ),
        new Get(security: "is_granted('accounting.export', object.getWorkspace())"),
    ],
    order: ['createdAt' => 'DESC'],
)]
class AccountingExport
{
    use AuditableTrait;
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    /** datev (lexoffice follows) */
    #[ORM\Column(type: 'string', length: 16)]
    private string $format;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodFrom;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $periodTo;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $documentCount = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $paymentCount = 0;

    /** Booking rows of the batch. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $rowCount = 0;

    #[ORM\Column(type: 'string', length: 120)]
    private string $fileName = '';

    #[ORM\Column(type: 'string', length: 255)]
    #[ApiProperty(readable: false)]
    private string $filePath = '';

    #[ORM\Column(name: 'file_sha256', type: 'string', length: 64)]
    private string $fileSha256 = '';

    /**
     * What this export marked: document ids, dunning notices whose
     * cancellation it booked, payment ids — released again on delete.
     *
     * @var array{documents: list<string>, reversals: list<string>, payments: list<string>}
     */
    #[ORM\Column(type: 'json')]
    #[ApiProperty(readable: false)]
    private array $items = ['documents' => [], 'reversals' => [], 'payments' => []];

    public function __construct(Workspace $workspace, string $format, \DateTimeImmutable $from, \DateTimeImmutable $to)
    {
        $this->workspace = $workspace;
        $this->format = $format;
        $this->periodFrom = $from;
        $this->periodTo = $to;
    }

    /** @param array{documents: list<string>, reversals: list<string>, payments: list<string>} $items */
    public function complete(string $fileName, string $filePath, string $sha256, int $rows, array $items): void
    {
        $this->fileName = $fileName;
        $this->filePath = $filePath;
        $this->fileSha256 = $sha256;
        $this->rowCount = $rows;
        $this->items = $items;
        $this->documentCount = \count($items['documents']) + \count($items['reversals']);
        $this->paymentCount = \count($items['payments']);
    }

    public function getFormat(): string { return $this->format; }
    public function getPeriodFrom(): \DateTimeImmutable { return $this->periodFrom; }
    public function getPeriodTo(): \DateTimeImmutable { return $this->periodTo; }
    public function getDocumentCount(): int { return $this->documentCount; }
    public function getPaymentCount(): int { return $this->paymentCount; }
    public function getRowCount(): int { return $this->rowCount; }
    public function getFileName(): string { return $this->fileName; }
    public function getFilePath(): string { return $this->filePath; }
    public function getFileSha256(): string { return $this->fileSha256; }

    /** @return array{documents: list<string>, reversals: list<string>, payments: list<string>} */
    public function getItems(): array { return $this->items; }

    public function getCreatedByName(): ?string { return $this->getCreatedByUser()?->getFullName(); }
}
