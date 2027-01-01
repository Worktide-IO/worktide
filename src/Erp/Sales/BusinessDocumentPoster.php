<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\User;
use App\Erp\Billing\BilledTimeEntries;
use App\Erp\Dunning\DunningState;
use App\Erp\Payments\ReceivableLedger;
use App\Erp\EInvoice\EInvoicePolicy;
use App\Erp\Inventory\DocumentStock;
use App\Erp\NumberAllocator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Posts a draft (erp-plan 2.3): checks it is complete, allocates the number
 * in the same transaction, copies seller, customer and payment term into the
 * document, recalculates it one last time, stores the content hash. After
 * that PostedBusinessDocumentGuard keeps it as it is. Goods on delivery
 * notes and invoices leave the warehouse in the same transaction.
 */
final class BusinessDocumentPoster
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberAllocator $numbers,
        private readonly BusinessDocumentCalculator $calculator,
        private readonly BusinessDocumentHasher $hasher,
        private readonly EInvoicePolicy $einvoice,
        private readonly BilledTimeEntries $billedTime,
        private readonly ReceivableLedger $receivables,
        private readonly DunningState $dunning,
        private readonly DocumentStock $stock,
    ) {}

    /** @throws DocumentRuleException */
    public function post(BusinessDocument $document, ?User $by): void
    {
        if (!$document->isDraft()) {
            throw new DocumentRuleException('The document is already posted.', conflict: true);
        }
        $seller = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $document->getWorkspace()]);
        if ($seller === null) {
            throw new DocumentRuleException('Fill in the company profile first (name, address, tax number) — it is printed on every document.');
        }
        $this->assertComplete($document, $seller);
        if ($document->getType() === BusinessDocumentType::DunningNotice) {
            // Payments since the draft lower what it demands; a paid invoice is not dunned at all.
            // Before the transaction: a refusal inside it would close the entity manager.
            $this->calculator->recalculate($document, $document->getLines());
            $snapshot = $document->getDunningSnapshot() ?? [];
            $this->dunning->refreshSnapshot($document, ['level' => (int) ($snapshot['level'] ?? 0), 'levelName' => (string) ($snapshot['levelName'] ?? '')]);
        }

        // Delivery notes and invoices for goods book them out (E5c); not below zero.
        $this->stock->assertPostable($document);

        $this->em->wrapInTransaction(function () use ($document, $seller, $by): void {
            $this->calculator->recalculate($document, $document->getLines());

            if ($document->getType() === BusinessDocumentType::Invoice && $document->getDueDate() === null) {
                $days = $document->getPaymentTerm()?->getNetDays() ?? 0;
                $document->setDueDate($document->getDocumentDate()->modify("+{$days} days"));
            }

            $number = $this->numbers->allocate($document->getWorkspace(), $document->getType(), $document->getDocumentDate());
            $document->markPosted(
                $number,
                // The contact person of the e-invoice (BR-DE-2): whoever posted it.
                array_replace($seller->snapshot(), ['contactName' => $by?->getFullName()]),
                BusinessDocumentSnapshots::customer($document),
                BusinessDocumentSnapshots::paymentTermText($document),
                $by,
                new \DateTimeImmutable(),
            );
            $document->sealWith($this->hasher->hash($document));
            $this->em->flush();
            $this->stock->book($document, $by);
            if ($document->getType() === BusinessDocumentType::Invoice) {
                $this->billedTime->markBilled($document);
            }
            $this->receivables->documentChanged($document);
            if ($document->getType() === BusinessDocumentType::DunningNotice && $document->getSource() !== null) {
                $this->dunning->recompute($document->getSource());
            }
            $this->em->flush();
        });
    }

    /** @throws DocumentRuleException */
    private function assertComplete(BusinessDocument $document, CompanyProfile $seller): void
    {
        $items = array_filter($document->getLines()->toArray(), static fn ($l) => $l->isItem());
        // A reminder without fee has no lines: it demands the invoice's open amount.
        if ($items === [] && $document->getType() !== BusinessDocumentType::DunningNotice) {
            throw new DocumentRuleException('The document has no item lines.');
        }
        foreach ($items as $line) {
            if ($line->getTaxCode() === null) {
                throw new DocumentRuleException('Line "{{ line }}" has no tax code.', ['{{ line }}' => $line->getName()]);
            }
            if ($line->getTaxCode()->getCountry() !== $seller->getCountry()) {
                throw new DocumentRuleException('Line "{{ line }}" uses tax code {{ code }} of another country; use a code of {{ country }}.', [
                    '{{ line }}' => $line->getName(),
                    '{{ code }}' => $line->getTaxCode()->getCode(),
                    '{{ country }}' => $seller->getCountry(),
                ]);
            }
        }
        if ($document->getPrepaidAt() !== null) {
            if ($document->getType() !== BusinessDocumentType::Invoice) {
                throw new DocumentRuleException('Only invoices can be marked as paid in advance.');
            }
            if ($document->getPrepaidAt() > $document->getDocumentDate()) {
                throw new DocumentRuleException('"Paid in advance" must be on or before the document date.');
            }
        } elseif ($document->getPrepaidVia() !== null) {
            throw new DocumentRuleException('Enter the date of the advance payment.');
        }
        $address = $document->getBillingAddress() ?? [];
        if (\in_array($document->getType(), [BusinessDocumentType::Invoice, BusinessDocumentType::CreditNote, BusinessDocumentType::Cancellation], true)
            && (($address['addressLine1'] ?? null) === null || ($address['zip'] ?? null) === null || ($address['city'] ?? null) === null || ($address['country'] ?? null) === null)) {
            throw new DocumentRuleException('An invoice needs the full billing address of the customer.');
        }
        $this->einvoice->assertComplete($document, $seller);
    }

}
