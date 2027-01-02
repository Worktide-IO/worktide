<?php

declare(strict_types=1);

namespace App\Erp\Sales;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creates the follow-up document as a draft (erp-plan 2.3): quote → order or
 * invoice, order → delivery note or invoice, delivery note → invoice,
 * invoice → credit note.
 *
 * Item lines carry only what is still open: the source quantity minus what
 * other documents of the target type already took from that line (drafts
 * count, so two people cannot invoice the same order twice; cancelled
 * documents do not). Every new line points at its source line.
 */
final class BusinessDocumentConverter
{
    /** @var array<string, list<T>> */
    private const array TARGETS = [
        'quote' => [T::Order, T::Invoice],
        'order' => [T::DeliveryNote, T::Invoice],
        'delivery_note' => [T::Invoice],
        'invoice' => [T::CreditNote],
        'purchase_order' => [T::GoodsReceipt],
    ];

    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @return list<T> */
    public static function targetsOf(T $type): array
    {
        return self::TARGETS[$type->value] ?? [];
    }

    /** @throws DocumentRuleException */
    public function convert(BusinessDocument $source, T $target): BusinessDocument
    {
        if ($source->getStatus() !== BusinessDocumentStatus::Posted) {
            throw new DocumentRuleException('Only a posted document can be converted.', conflict: true);
        }
        if (!\in_array($target, self::targetsOf($source->getType()), true)) {
            throw new DocumentRuleException('This document cannot be converted into that type.');
        }
        if ($source->getClosedAt() !== null) {
            throw new DocumentRuleException('This purchase order is closed; reopen it to receive more.', conflict: true);
        }

        $taken = $this->takenQuantities($source, $target);
        $draft = (new BusinessDocument())
            ->setType($target)
            ->setCustomer($source->getCustomer())
            ->setProject($source->getProject())
            ->setCurrency($source->getCurrency())
            ->setPaymentTerm($source->getPaymentTerm())
            ->setWarehouse($source->getWarehouse())
            ->setBillingAddress($source->getBillingAddress())
            ->setShippingAddress($source->getShippingAddress())
            ->setSubject($source->getSubject())
            ->setCustomerReference($source->getCustomerReference())
            ->setServiceDate($source->getServiceDate())
            ->setServicePeriodStart($source->getServicePeriodStart());
        $draft->setWorkspace($source->getWorkspace());
        $draft->linkTo($source, $target === T::CreditNote ? $source : null);

        $position = 0;
        $open = 0;
        foreach ($source->getLines() as $line) {
            $quantity = $line->getQuantity();
            if ($line->isItem()) {
                $rest = BigDecimal::of($quantity)->minus($taken[$line->getId()->toRfc4122()] ?? '0');
                if (!$rest->isPositive()) {
                    continue;
                }
                $quantity = (string) $rest;
                ++$open;
            }
            $copy = $this->copyLine($line, $draft, $position++)->setQuantity($quantity)->setSourceLine($line);
            $draft->getLines()->add($copy);
        }
        if ($open === 0) {
            throw new DocumentRuleException('Everything in this document has already been taken over.', conflict: true);
        }

        $this->em->persist($draft);
        $this->em->flush();

        return $draft;
    }

    public function copyLine(BusinessDocumentLine $line, BusinessDocument $into, int $position): BusinessDocumentLine
    {
        return (new BusinessDocumentLine())
            ->setDocument($into)
            ->setLineType($line->getLineType())
            ->setPosition($position)
            ->setProduct($line->getProduct())
            ->setSku($line->getSku())
            ->setName($line->getName())
            ->setDescription($line->getDescription())
            ->setQuantity($line->getQuantity())
            ->setUnit($line->getUnit())
            ->setUnitPriceNet($line->getUnitPriceNet())
            ->setDiscountPercent($line->getDiscountPercent())
            ->setTaxCode($line->getTaxCode());
    }

    /**
     * Quantity per source line id already in documents of the target type
     * (drafts and posted, not cancelled, not cancellations).
     *
     * @return array<string, string>
     */
    private function takenQuantities(BusinessDocument $source, T $target): array
    {
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(l.sourceLine) AS src, l.quantity AS qty
               FROM ' . BusinessDocumentLine::class . ' l JOIN l.document d JOIN l.sourceLine s
              WHERE s.document = :source AND d.type = :target AND d.status <> :cancelled',
        )->setParameters([
            'source' => $source,
            'target' => $target,
            'cancelled' => BusinessDocumentStatus::Cancelled,
        ])->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $key = $row['src'] instanceof \Symfony\Component\Uid\Uuid ? $row['src']->toRfc4122() : \Symfony\Component\Uid\Uuid::fromBinary((string) $row['src'])->toRfc4122();
            $out[$key] = (string) BigDecimal::of($out[$key] ?? '0')->plus((string) $row['qty']);
        }

        return $out;
    }
}
