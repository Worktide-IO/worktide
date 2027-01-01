<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\User;
use App\Erp\NumberAllocator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Posts a draft (erp-plan 2.3): checks it is complete, allocates the number
 * in the same transaction, copies seller, customer and payment term into the
 * document, recalculates it one last time, stores the content hash. After
 * that PostedBusinessDocumentGuard keeps it as it is.
 */
final class BusinessDocumentPoster
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NumberAllocator $numbers,
        private readonly BusinessDocumentCalculator $calculator,
        private readonly BusinessDocumentHasher $hasher,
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

        $this->em->wrapInTransaction(function () use ($document, $seller, $by): void {
            $this->calculator->recalculate($document, $document->getLines());

            if ($document->getType() === BusinessDocumentType::Invoice && $document->getDueDate() === null) {
                $days = $document->getPaymentTerm()?->getNetDays() ?? 0;
                $document->setDueDate($document->getDocumentDate()->modify("+{$days} days"));
            }

            $number = $this->numbers->allocate($document->getWorkspace(), $document->getType(), $document->getDocumentDate());
            $customer = $document->getCustomer();
            $document->markPosted(
                $number,
                $seller->snapshot(),
                [
                    'name' => $customer->getLegalName() ?? $customer->getName(),
                    'customerNumber' => $customer->getCustomerNumber(),
                    'vatId' => $customer->getVatId(),
                    'taxNumber' => $customer->getTaxNumber(),
                    'isCompany' => $customer->isCompany(),
                    'email' => $customer->getInvoiceEmail() ?? $customer->getEmail(),
                ],
                $this->paymentTermText($document),
                $by,
                new \DateTimeImmutable(),
            );
            $document->sealWith($this->hasher->hash($document));
            $this->em->flush();
        });
    }

    /** @throws DocumentRuleException */
    private function assertComplete(BusinessDocument $document, CompanyProfile $seller): void
    {
        $items = array_filter($document->getLines()->toArray(), static fn ($l) => $l->isItem());
        if ($items === []) {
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
        $address = $document->getBillingAddress() ?? [];
        if (\in_array($document->getType(), [BusinessDocumentType::Invoice, BusinessDocumentType::CreditNote, BusinessDocumentType::Cancellation], true)
            && (($address['addressLine1'] ?? null) === null || ($address['zip'] ?? null) === null || ($address['city'] ?? null) === null || ($address['country'] ?? null) === null)) {
            throw new DocumentRuleException('An invoice needs the full billing address of the customer.');
        }
    }

    private function paymentTermText(BusinessDocument $document): ?string
    {
        $term = $document->getPaymentTerm();
        if ($term === null || !\in_array($document->getType(), [BusinessDocumentType::Invoice, BusinessDocumentType::Order, BusinessDocumentType::Quote], true)) {
            return null;
        }

        return $term->getPrintText() ?? $term->getName();
    }
}
