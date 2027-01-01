<?php

declare(strict_types=1);

namespace App\Erp\EInvoice;

use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\InboundEvent;
use App\Entity\IncomingInvoice;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\VatId;
use App\Repository\WorkspaceModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * Turns received files into {@see IncomingInvoice} rows: reads them, skips
 * the workspace's own invoices (a copy of a sent invoice coming back), keeps
 * duplicates out (same supplier and number → the existing row), archives the
 * original file unchanged and matches the supplier by VAT ID or tax number.
 *
 * Does not flush: the inbox pipeline flushes once for the whole event, the
 * endpoints flush themselves.
 */
final class IncomingInvoiceImporter
{
    /** Rows created in this unit of work, by duplicate key — a mail often carries the PDF and the XML of the same invoice. @var array<string, IncomingInvoice> */
    private array $pending = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IncomingEInvoiceReader $reader,
        private readonly WorkspaceModuleRepository $modules,
        #[Autowire(service: 'file_storage.filesystem')]
        private readonly FilesystemOperator $storage,
        private readonly LoggerInterface $logger,
    ) {}

    public function isEnabled(Workspace $workspace): bool
    {
        return \in_array(WorkspaceModuleCode::EInvoice, $this->modules->enabledCodes($workspace), true);
    }

    /**
     * @return array{invoice: IncomingInvoice, created: bool}
     *
     * @throws NotAnEInvoiceException not an e-invoice, or one of the workspace's own
     */
    public function import(Workspace $workspace, string $bytes, string $filename, string $mimeType, ?InboundEvent $source = null): array
    {
        $data = $this->reader->read($bytes);

        $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $workspace]);
        if ($profile !== null && $this->isOwn($data, $profile)) {
            throw new NotAnEInvoiceException('This is an invoice of your own company.');
        }

        $key = $workspace->getId()->toRfc4122() . '|' . $data['sellerKey'] . '|' . $data['documentNumber'];
        $existing = $this->pending[$key] ?? $this->em->getRepository(IncomingInvoice::class)->findOneBy([
            'workspace' => $workspace,
            'sellerKey' => $data['sellerKey'],
            'documentNumber' => $data['documentNumber'],
        ]);
        if ($existing !== null) {
            return ['invoice' => $existing, 'created' => false];
        }

        if ($profile !== null && $this->buyerDiffers($data, $profile)) {
            $data['warnings'][] = 'buyer_mismatch';
        }

        $extension = str_starts_with($bytes, '%PDF-') ? 'pdf' : 'xml';
        $path = sprintf('%s/erp/incoming/%s.%s', $workspace->getId()->toRfc4122(), Uuid::v7()->toRfc4122(), $extension);
        $this->storage->write($path, $bytes);

        $invoice = IncomingInvoice::fromExtract($data, $path, $filename !== '' ? $filename : 'rechnung.' . $extension, $mimeType !== '' ? $mimeType : ($extension === 'pdf' ? 'application/pdf' : 'application/xml'), hash('sha256', $bytes));
        $invoice->setWorkspace($workspace);
        $invoice->setSourceEvent($source);
        $invoice->setSupplier($this->matchSupplier($workspace, $data));
        $this->em->persist($invoice);
        $this->pending[$key] = $invoice;

        return ['invoice' => $invoice, 'created' => true];
    }

    /**
     * Every attachment of a mail that is an e-invoice becomes an incoming
     * invoice; everything else is left alone.
     *
     * @return list<IncomingInvoice> the invoices of this mail, new or already known
     */
    public function importFromEvent(InboundEvent $event): array
    {
        $found = [];
        foreach ($event->getAttachments() as $attachment) {
            $path = $attachment['storedAt'] ?? null;
            $name = (string) ($attachment['filename'] ?? '');
            if (!\is_string($path) || $path === '' || !self::mayBeEInvoice($name, (string) ($attachment['mimeType'] ?? ''))
                || (int) ($attachment['sizeBytes'] ?? 0) > IncomingEInvoiceReader::MAX_BYTES) {
                continue;
            }
            try {
                $result = $this->import($event->getWorkspace(), $this->storage->read($path), $name, (string) ($attachment['mimeType'] ?? ''), $event);
                $found[spl_object_id($result['invoice'])] = $result['invoice'];
            } catch (NotAnEInvoiceException) {
                // An ordinary PDF or XML attachment.
            } catch (\League\Flysystem\FilesystemException $e) {
                $this->logger->warning('Attachment of inbound event {event} not readable: {reason}', ['event' => $event->getId()?->toRfc4122(), 'reason' => $e->getMessage()]);
            }
        }

        return array_values($found);
    }

    public static function mayBeEInvoice(string $filename, string $mimeType): bool
    {
        $ext = strtolower(pathinfo($filename, \PATHINFO_EXTENSION));

        return \in_array($ext, ['pdf', 'xml'], true) || \in_array(strtolower($mimeType), ['application/pdf', 'application/xml', 'text/xml'], true);
    }

    /** @param array<string, mixed> $data */
    private function isOwn(array $data, CompanyProfile $profile): bool
    {
        $own = $profile->getVatId() !== null ? VatId::normalize($profile->getVatId()) : null;
        if ($own !== null && $data['sellerVatId'] === $own) {
            return true;
        }

        return $data['sellerVatId'] === null && $profile->getTaxNumber() !== null && $data['sellerTaxNumber'] === $profile->getTaxNumber();
    }

    /** @param array<string, mixed> $data */
    private function buyerDiffers(array $data, CompanyProfile $profile): bool
    {
        $own = $profile->getVatId() !== null ? VatId::normalize($profile->getVatId()) : null;
        if ($own !== null && $data['buyerVatId'] !== null) {
            return $data['buyerVatId'] !== $own;
        }
        $buyer = mb_strtolower((string) $data['buyerName']);
        $name = mb_strtolower($profile->getLegalName());

        return $buyer !== '' && !str_contains($buyer, $name) && !str_contains($name, $buyer);
    }

    /** @param array<string, mixed> $data */
    private function matchSupplier(Workspace $workspace, array $data): ?Customer
    {
        $repo = $this->em->getRepository(Customer::class);
        foreach (['vatId' => $data['sellerVatId'], 'taxNumber' => $data['sellerTaxNumber']] as $field => $value) {
            if ($value === null) {
                continue;
            }
            $matches = $repo->findBy(['workspace' => $workspace, $field => $value, 'deletedAt' => null], null, 2);
            if (\count($matches) === 1) {
                return $matches[0];
            }
        }

        return null;
    }
}
