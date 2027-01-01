<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\UuidExactFilter;
use App\Entity\Enum\PartnerAddressType;
use App\Entity\Trait\EntityIdTrait;
use App\Entity\Trait\TimestampableTrait;
use App\Entity\Trait\WorkspaceScopedTrait;
use App\Repository\PartnerAddressRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A billing or shipping address of a partner ({@see Customer}), in addition to
 * the partner's main address on the customer record itself.
 *
 * One address per partner and type is `preferred` (the default); marking
 * another one clears the previous ({@see \App\EventSubscriber\PartnerAddressDefaultListener}),
 * and the first address of a type becomes the default on its own. Without a
 * billing address, documents use the main address.
 *
 * Deleting an address is a plain delete: documents (E1) store a snapshot of
 * the address they were sent to, so no posted document loses its address.
 * Not module-gated — addresses are useful for CRM alone.
 */
#[ORM\Entity(repositoryClass: PartnerAddressRepository::class)]
#[ORM\Table(name: 'partner_addresses')]
#[ORM\Index(name: 'partner_address_customer_idx', columns: ['customer_id', 'type'])]
#[ORM\HasLifecycleCallbacks]
#[ApiResource(
    shortName: 'PartnerAddress',
    operations: [
        new GetCollection(
            security: "is_granted('ROLE_USER')",
            parameters: [
                'workspace' => new QueryParameter(filter: new UuidExactFilter()),
                'customer' => new QueryParameter(filter: new UuidExactFilter()),
                'type' => new QueryParameter(filter: new ExactFilter()),
            ],
        ),
        new Get(security: "is_granted('VIEW', object.getWorkspace())"),
        // Same rule as editing the customer itself (workspace EDIT).
        new Post(
            security: "is_granted('ROLE_USER')",
            securityPostDenormalize: "is_granted('EDIT', object.getCustomer().getWorkspace())",
        ),
        new Patch(
            security: "is_granted('EDIT', object.getWorkspace())",
            securityPostDenormalize: "is_granted('EDIT', object.getCustomer().getWorkspace())",
        ),
        new Delete(security: "is_granted('EDIT', object.getWorkspace())"),
    ],
    order: ['type' => 'ASC', 'preferred' => 'DESC', 'createdAt' => 'ASC'],
    paginationEnabled: false,
)]
class PartnerAddress
{
    use EntityIdTrait;
    use TimestampableTrait;
    use WorkspaceScopedTrait;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?Customer $customer = null;

    #[ORM\Column(type: 'string', length: 16, enumType: PartnerAddressType::class)]
    private PartnerAddressType $type = PartnerAddressType::Billing;

    /** Internal label, e.g. "Werk Süd" or "Buchhaltung". */
    #[ORM\Column(type: 'string', length: 80, nullable: true)]
    #[Assert\Length(max: 80)]
    private ?string $label = null;

    /** First address line on the letter; null = the partner's name. */
    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $recipient = null;

    /** "z. Hd." line. */
    #[ORM\Column(type: 'string', length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $attention = null;

    #[ORM\Column(type: 'string', length: 200)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    private string $addressLine1 = '';

    #[ORM\Column(type: 'string', length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $addressLine2 = null;

    #[ORM\Column(type: 'string', length: 20)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 20)]
    private string $zip = '';

    #[ORM\Column(type: 'string', length: 120)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 120)]
    private string $city = '';

    /** ISO 3166-1 alpha-2, stored uppercase. Drives the tax treatment of deliveries (E1). */
    #[ORM\Column(type: 'string', length: 2)]
    #[Assert\NotBlank]
    #[Assert\Country]
    private string $country = '';

    /** The default address of its type for this partner (at most one). */
    #[ORM\Column(type: 'boolean')]
    private bool $preferred = false;

    /** The workspace always follows the partner; a client cannot move an address elsewhere. */
    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function syncWorkspace(): void
    {
        if ($this->customer !== null) {
            $this->setWorkspace($this->customer->getWorkspace());
        }
    }

    #[Assert\Callback]
    public function validateCustomer(ExecutionContextInterface $context): void
    {
        if ($this->customer?->isDeleted()) {
            $context->buildViolation('This partner is deleted.')->atPath('customer')->addViolation();
        }
    }

    public function getCustomer(): ?Customer { return $this->customer; }

    public function setCustomer(Customer $customer): self
    {
        $this->customer = $customer;
        $this->syncWorkspace();
        return $this;
    }

    public function getType(): PartnerAddressType { return $this->type; }

    public function setType(PartnerAddressType $type): self { $this->type = $type; return $this; }

    public function getLabel(): ?string { return $this->label; }

    public function setLabel(?string $label): self { $this->label = self::clean($label); return $this; }

    public function getRecipient(): ?string { return $this->recipient; }

    public function setRecipient(?string $recipient): self { $this->recipient = self::clean($recipient); return $this; }

    public function getAttention(): ?string { return $this->attention; }

    public function setAttention(?string $attention): self { $this->attention = self::clean($attention); return $this; }

    public function getAddressLine1(): string { return $this->addressLine1; }

    public function setAddressLine1(string $line): self { $this->addressLine1 = trim($line); return $this; }

    public function getAddressLine2(): ?string { return $this->addressLine2; }

    public function setAddressLine2(?string $line): self { $this->addressLine2 = self::clean($line); return $this; }

    public function getZip(): string { return $this->zip; }

    public function setZip(string $zip): self { $this->zip = trim($zip); return $this; }

    public function getCity(): string { return $this->city; }

    public function setCity(string $city): self { $this->city = trim($city); return $this; }

    public function getCountry(): string { return $this->country; }

    public function setCountry(string $country): self { $this->country = strtoupper(trim($country)); return $this; }

    public function isPreferred(): bool { return $this->preferred; }

    public function setPreferred(bool $preferred): self { $this->preferred = $preferred; return $this; }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
