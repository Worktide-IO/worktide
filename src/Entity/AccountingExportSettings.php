<?php

declare(strict_types=1);

namespace App\Entity;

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
use App\Erp\Accounting\Datev\DatevChart;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * How the workspace hands its bookings to the tax consultant (erp-plan 2.6,
 * E4d): DATEV consultant and client number, chart of accounts, account
 * length, the money accounts and the revenue account per tax code. One per
 * workspace; created on first save.
 */
#[ORM\Entity]
#[ORM\Table(name: 'accounting_export_settings')]
#[ORM\UniqueConstraint(name: 'accounting_export_settings_workspace_uniq', columns: ['workspace_id'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::AccountingExport)]
#[UniqueEntity(fields: ['workspace'], message: 'This workspace already has export settings.')]
#[ApiResource(
    shortName: 'AccountingExportSettings',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: ['workspace' => new QueryParameter(filter: new UuidExactFilter())],
        ),
        new Get(security: "is_granted('accounting.export', object.getWorkspace())"),
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('accounting.export', object.getWorkspace()) and is_granted('module:accounting_export', object.getWorkspace())",
        ),
        new Patch(
            security: "is_granted('accounting.export', object.getWorkspace())",
            securityPostDenormalize: "is_granted('accounting.export', object.getWorkspace())",
        ),
    ],
    paginationEnabled: false,
)]
class AccountingExportSettings
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    /** DATEV Beraternummer */
    #[ORM\Column(type: 'integer', nullable: true)]
    #[Assert\Range(min: 1001, max: 9999999)]
    private ?int $consultantNumber = null;

    /** DATEV Mandantennummer */
    #[ORM\Column(type: 'integer', nullable: true)]
    #[Assert\Range(min: 1, max: 99999)]
    private ?int $clientNumber = null;

    #[ORM\Column(type: 'string', length: 8)]
    #[Assert\Choice(choices: DatevChart::CHARTS)]
    private string $chart = 'skr03';

    /** Digits of a G/L account; debtors have one more. */
    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 4, max: 8)]
    private int $accountLength = 4;

    /** First month of the fiscal year (1 = calendar year). */
    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 1, max: 12)]
    private int $fiscalYearStartMonth = 1;

    #[ORM\Column(type: 'string', length: 9)]
    #[Assert\Regex(pattern: '/^\d{4,8}$/', message: 'Enter the account number (digits only).')]
    private string $bankAccount = '1200';

    #[ORM\Column(type: 'string', length: 9)]
    #[Assert\Regex(pattern: '/^\d{4,8}$/', message: 'Enter the account number (digits only).')]
    private string $cashAccount = '1000';

    /** Debtor for customers without a usable customer number. */
    #[ORM\Column(type: 'string', length: 9)]
    #[Assert\Regex(pattern: '/^\d{5,9}$/', message: 'Enter the debtor number (digits only).')]
    private string $collectiveDebtor = '10000';

    /** Use the customer number as debtor account when it fits (digits, account length + 1, 1xxxx–6xxxx). */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $debtorFromCustomerNumber = true;

    /** Mark the batch as final (Festschreibung) in DATEV. */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $lockBookings = true;

    /** @var array<string, string> tax code → revenue account */
    #[ORM\Column(type: 'json')]
    private array $revenueAccounts = [];

    public function __construct()
    {
        $this->revenueAccounts = DatevChart::defaults('skr03')['revenue'];
    }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        foreach (['bankAccount', 'cashAccount'] as $field) {
            if (\strlen($this->{$field}) !== $this->accountLength) {
                $context->buildViolation('G/L accounts have {{ length }} digits.')->setParameter('{{ length }}', (string) $this->accountLength)->atPath($field)->addViolation();
            }
        }
        if (!self::isDebtor($this->collectiveDebtor, $this->accountLength)) {
            $context->buildViolation('Debtors have {{ length }} digits and start with 1 to 6.')->setParameter('{{ length }}', (string) ($this->accountLength + 1))->atPath('collectiveDebtor')->addViolation();
        }
        foreach ($this->revenueAccounts as $code => $account) {
            if (!\is_string($account) || !preg_match('/^\d+$/', $account) || \strlen($account) !== $this->accountLength) {
                $context->buildViolation('G/L accounts have {{ length }} digits.')->setParameter('{{ length }}', (string) $this->accountLength)->atPath('revenueAccounts[' . $code . ']')->addViolation();
            }
        }
    }

    public static function isDebtor(string $number, int $accountLength): bool
    {
        return preg_match('/^[1-6]\d+$/', $number) === 1 && \strlen($number) === $accountLength + 1;
    }

    public function getConsultantNumber(): ?int { return $this->consultantNumber; }
    public function setConsultantNumber(?int $v): self { $this->consultantNumber = $v; return $this; }
    public function getClientNumber(): ?int { return $this->clientNumber; }
    public function setClientNumber(?int $v): self { $this->clientNumber = $v; return $this; }
    public function getChart(): string { return $this->chart; }
    public function setChart(string $v): self { $this->chart = $v; return $this; }
    public function getAccountLength(): int { return $this->accountLength; }
    public function setAccountLength(int $v): self { $this->accountLength = $v; return $this; }
    public function getFiscalYearStartMonth(): int { return $this->fiscalYearStartMonth; }
    public function setFiscalYearStartMonth(int $v): self { $this->fiscalYearStartMonth = $v; return $this; }
    public function getBankAccount(): string { return $this->bankAccount; }
    public function setBankAccount(string $v): self { $this->bankAccount = trim($v); return $this; }
    public function getCashAccount(): string { return $this->cashAccount; }
    public function setCashAccount(string $v): self { $this->cashAccount = trim($v); return $this; }
    public function getCollectiveDebtor(): string { return $this->collectiveDebtor; }
    public function setCollectiveDebtor(string $v): self { $this->collectiveDebtor = trim($v); return $this; }
    public function isDebtorFromCustomerNumber(): bool { return $this->debtorFromCustomerNumber; }
    public function setDebtorFromCustomerNumber(bool $v): self { $this->debtorFromCustomerNumber = $v; return $this; }
    public function isLockBookings(): bool { return $this->lockBookings; }
    public function setLockBookings(bool $v): self { $this->lockBookings = $v; return $this; }

    /** @return array<string, string> */
    public function getRevenueAccounts(): array { return $this->revenueAccounts; }

    /** @param array<string, mixed> $v empty values remove a mapping */
    public function setRevenueAccounts(array $v): self
    {
        $clean = [];
        foreach ($v as $code => $account) {
            $account = trim((string) $account);
            if ($account !== '') {
                $clean[(string) $code] = $account;
            }
        }
        ksort($clean);
        $this->revenueAccounts = $clean;

        return $this;
    }
}
