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
use App\Erp\VatId;
use App\Module\RequiresModule;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The workspace as seller on its documents: the mandatory details of an
 * invoice (DE § 14 Abs. 4 UStG, AT § 11 UStG, CH Art. 26 MWSTG) plus bank
 * details and base currency. One per workspace.
 *
 * Posting copies it into the document (`sellerSnapshot`), so changing the
 * address later never alters a posted invoice.
 */
#[ORM\Entity]
#[ORM\Table(name: 'company_profiles')]
#[ORM\UniqueConstraint(name: 'company_profile_workspace_uniq', columns: ['workspace_id'])]
#[ORM\HasLifecycleCallbacks]
#[RequiresModule(WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing)]
#[UniqueEntity(fields: ['workspace'], message: 'This workspace already has a company profile.')]
#[ApiResource(
    shortName: 'CompanyProfile',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: ['workspace' => new QueryParameter(filter: new UuidExactFilter())],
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
        // No Delete: posted documents keep their own copy, but new documents need a seller.
    ],
    paginationEnabled: false,
)]
class CompanyProfile
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\Column(type: 'string', length: 200)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    private string $legalName = '';

    #[ORM\Column(type: 'string', length: 200)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    private string $addressLine1 = '';

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $addressLine2 = null;

    #[ORM\Column(type: 'string', length: 16)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 16)]
    private string $zip = '';

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $city = '';

    /** ISO 3166-1 alpha-2; decides domestic vs. cross-border tax. */
    #[ORM\Column(type: 'string', length: 2)]
    #[Assert\NotBlank]
    #[Assert\Country]
    private string $country = 'DE';

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    private ?string $vatId = null;

    /** Steuernummer (DE/AT) or UID (CH) when there is no VAT id. */
    #[ORM\Column(type: 'string', length: 40, nullable: true)]
    #[Assert\Length(max: 40)]
    private ?string $taxNumber = null;

    #[ORM\Column(type: 'string', length: 3)]
    #[Assert\Currency]
    private string $baseCurrency = 'EUR';

    #[ORM\Column(type: 'string', length: 34, nullable: true)]
    #[Assert\Iban]
    private ?string $iban = null;

    #[ORM\Column(type: 'string', length: 11, nullable: true)]
    #[Assert\Bic]
    private ?string $bic = null;

    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $bankName = null;

    #[ORM\Column(type: 'string', length: 180, nullable: true)]
    #[Assert\Email]
    private ?string $email = null;

    #[ORM\Column(type: 'string', length: 60, nullable: true)]
    #[Assert\Length(max: 60)]
    private ?string $phone = null;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $website = null;

    /** e.g. "Amtsgericht Darmstadt HRB 12345" — mandatory for companies in DE. */
    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $registerEntry = null;

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $managingDirectors = null;

    /** Small businesses (DE § 19 UStG, AT § 6 Abs. 1 Z 27) charge no VAT. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isSmallBusiness = false;

    #[Assert\Callback]
    public function validateTaxIdentity(ExecutionContextInterface $context): void
    {
        if ($this->vatId === null && $this->taxNumber === null) {
            $context->buildViolation('An invoice needs a VAT id or a tax number.')->atPath('taxNumber')->addViolation();
        }
        if ($this->vatId !== null && !VatId::isValid($this->vatId)) {
            $context->buildViolation('This VAT id is not valid.')->atPath('vatId')->addViolation();
        }
    }

    /** @return array<string, mixed> what a posted document keeps */
    public function snapshot(): array
    {
        return [
            'legalName' => $this->legalName,
            'addressLine1' => $this->addressLine1,
            'addressLine2' => $this->addressLine2,
            'zip' => $this->zip,
            'city' => $this->city,
            'country' => $this->country,
            'vatId' => $this->vatId,
            'taxNumber' => $this->taxNumber,
            'iban' => $this->iban,
            'bic' => $this->bic,
            'bankName' => $this->bankName,
            'email' => $this->email,
            'phone' => $this->phone,
            'website' => $this->website,
            'registerEntry' => $this->registerEntry,
            'managingDirectors' => $this->managingDirectors,
            'isSmallBusiness' => $this->isSmallBusiness,
        ];
    }

    private static function clean(?string $v): ?string
    {
        $v = $v === null ? null : trim($v);

        return $v === '' ? null : $v;
    }

    public function getLegalName(): string { return $this->legalName; }
    public function setLegalName(string $v): self { $this->legalName = trim($v); return $this; }
    public function getAddressLine1(): string { return $this->addressLine1; }
    public function setAddressLine1(string $v): self { $this->addressLine1 = trim($v); return $this; }
    public function getAddressLine2(): ?string { return $this->addressLine2; }
    public function setAddressLine2(?string $v): self { $this->addressLine2 = self::clean($v); return $this; }
    public function getZip(): string { return $this->zip; }
    public function setZip(string $v): self { $this->zip = trim($v); return $this; }
    public function getCity(): string { return $this->city; }
    public function setCity(string $v): self { $this->city = trim($v); return $this; }
    public function getCountry(): string { return $this->country; }
    public function setCountry(string $v): self { $this->country = strtoupper(trim($v)); return $this; }
    public function getVatId(): ?string { return $this->vatId; }
    public function setVatId(?string $v): self { $v = self::clean($v); $this->vatId = $v === null ? null : VatId::normalize($v); return $this; }
    public function getTaxNumber(): ?string { return $this->taxNumber; }
    public function setTaxNumber(?string $v): self { $this->taxNumber = self::clean($v); return $this; }
    public function getBaseCurrency(): string { return $this->baseCurrency; }
    public function setBaseCurrency(string $v): self { $this->baseCurrency = strtoupper(trim($v)); return $this; }
    public function getIban(): ?string { return $this->iban; }
    public function setIban(?string $v): self { $v = self::clean($v); $this->iban = $v === null ? null : strtoupper(str_replace(' ', '', $v)); return $this; }
    public function getBic(): ?string { return $this->bic; }
    public function setBic(?string $v): self { $v = self::clean($v); $this->bic = $v === null ? null : strtoupper($v); return $this; }
    public function getBankName(): ?string { return $this->bankName; }
    public function setBankName(?string $v): self { $this->bankName = self::clean($v); return $this; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $v): self { $this->email = self::clean($v); return $this; }
    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $v): self { $this->phone = self::clean($v); return $this; }
    public function getWebsite(): ?string { return $this->website; }
    public function setWebsite(?string $v): self { $this->website = self::clean($v); return $this; }
    public function getRegisterEntry(): ?string { return $this->registerEntry; }
    public function setRegisterEntry(?string $v): self { $this->registerEntry = self::clean($v); return $this; }
    public function getManagingDirectors(): ?string { return $this->managingDirectors; }
    public function setManagingDirectors(?string $v): self { $this->managingDirectors = self::clean($v); return $this; }
    public function isSmallBusiness(): bool { return $this->isSmallBusiness; }
    public function setIsSmallBusiness(bool $v): self { $this->isSmallBusiness = $v; return $this; }
}
