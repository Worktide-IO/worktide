<?php

declare(strict_types=1);

namespace App\Erp\Payments;

use App\Entity\BankTransaction;
use App\Entity\BusinessDocument;
use App\Entity\Customer;
use App\Entity\DomainEventLog;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Entity\Enum\PaymentMethod;
use App\Entity\Payment;
use App\Entity\PaymentAllocation;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Sales\DocumentRuleException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Records payments and their allocations (erp-plan 2.6, E4), keeping the
 * open amounts of the documents in step (ReceivableLedger).
 *
 * Rules, checked with the documents locked so two people allocating at the
 * same time cannot overpay an invoice:
 *  - an allocation goes to a posted invoice or a credit note that is a
 *    receivable of its own, of the payment's customer and currency;
 *  - it has the sign of what is open there and is at most that amount;
 *  - together the allocations stay within the payment: between zero and
 *    the amount, and exactly zero for an offset (which moves a credit onto
 *    an invoice without money).
 */
final class PaymentRecorder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReceivableLedger $ledger,
    ) {}

    /**
     * @param list<array{0: BusinessDocument, 1: int}> $allocations
     *
     * @throws DocumentRuleException
     */
    public function record(
        Workspace $ws,
        ?Customer $customer,
        int $amountMinor,
        string $currency,
        \DateTimeImmutable $receivedOn,
        PaymentMethod $method,
        ?string $reference,
        ?string $payerName,
        ?string $note,
        array $allocations,
        User $by,
    ): Payment {
        if (($amountMinor === 0) !== ($method === PaymentMethod::Offset)) {
            throw new DocumentRuleException($method === PaymentMethod::Offset
                ? 'An offset moves no money: its amount is zero.'
                : 'Enter the amount of the payment.');
        }
        if ($method === PaymentMethod::Offset && \count($allocations) < 2) {
            throw new DocumentRuleException('An offset settles a credit note against an invoice: choose both.');
        }
        if ($receivedOn > new \DateTimeImmutable('today')) {
            throw new DocumentRuleException('The payment date lies in the future.');
        }
        if ($customer !== null && $customer->getWorkspace() !== $ws) {
            throw new DocumentRuleException('This customer belongs to another workspace.');
        }

        return $this->em->wrapInTransaction(function () use ($ws, $customer, $amountMinor, $currency, $receivedOn, $method, $reference, $payerName, $note, $allocations, $by): Payment {
            $payment = new Payment($ws, $customer, $amountMinor, $currency, $receivedOn, $method);
            $payment->describe($reference, $payerName, $note);
            $this->em->persist($payment);
            $this->apply($payment, $allocations);
            $this->em->persist(new DomainEventLog('payment.recorded', 'Payment', $payment->getId(), $ws, $by, [
                'amountMinor' => $amountMinor,
                'currency' => $currency,
                'receivedOn' => $receivedOn->format('Y-m-d'),
                'method' => $method->value,
                'allocations' => self::describeAllocations($allocations),
            ]));
            $this->em->flush();

            return $payment;
        });
    }

    /**
     * @param list<array{0: BusinessDocument, 1: int}> $allocations
     *
     * @throws DocumentRuleException
     */
    public function allocate(Payment $payment, array $allocations, User $by): void
    {
        if ($allocations === []) {
            throw new DocumentRuleException('Choose at least one invoice or credit note.');
        }
        $this->em->wrapInTransaction(function () use ($payment, $allocations, $by): void {
            $this->em->lock($payment, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($payment);
            $this->apply($payment, $allocations);
            $this->em->persist(new DomainEventLog('payment.allocated', 'Payment', $payment->getId(), $payment->getWorkspace(), $by, [
                'allocations' => self::describeAllocations($allocations),
            ]));
            $this->em->flush();
        });
    }

    /** @throws DocumentRuleException */
    public function unallocate(PaymentAllocation $allocation, User $by): void
    {
        $payment = $allocation->getPayment();
        $doc = $allocation->getDocument();
        $this->em->wrapInTransaction(function () use ($allocation, $payment, $doc, $by): void {
            $this->em->lock($payment, LockMode::PESSIMISTIC_WRITE);
            $rest = $payment->getAllocatedMinor() - $allocation->getAmountMinor();
            if ($payment->getMethod() === PaymentMethod::Offset && $payment->getAllocations()->count() > 1) {
                // Half an offset would leave money that never existed; take the whole offset back.
                throw new DocumentRuleException('An offset is removed as a whole: delete the payment.', conflict: true);
            }
            $payment->getAllocations()->removeElement($allocation);
            $this->em->remove($allocation);
            $payment->setAllocatedMinor($rest);
            $this->em->flush();
            $this->ledger->recompute($doc);
            $this->em->persist(new DomainEventLog('payment.unallocated', 'Payment', $payment->getId(), $payment->getWorkspace(), $by, [
                'document' => $doc->getNumber(),
                'amountMinor' => $allocation->getAmountMinor(),
            ]));
            $this->em->flush();
        });
    }

    /** @return int the number of documents whose allocation was released */
    public function delete(Payment $payment, User $by): int
    {
        if ($payment->getExportedAt() !== null) {
            // Its booking is at the tax consultant; deleting here would leave the ledgers apart.
            throw new DocumentRuleException('This payment has been handed to accounting. Record a refund instead of deleting it.', conflict: true);
        }
        return $this->em->wrapInTransaction(function () use ($payment, $by): int {
            $this->em->lock($payment, LockMode::PESSIMISTIC_WRITE);
            $docs = [];
            foreach ($payment->getAllocations()->toArray() as $allocation) {
                $docs[] = $allocation->getDocument();
                $this->em->remove($allocation);
            }
            $this->em->persist(new DomainEventLog('payment.deleted', 'Payment', $payment->getId(), $payment->getWorkspace(), $by, [
                'amountMinor' => $payment->getAmountMinor(),
                'currency' => $payment->getCurrency(),
                'receivedOn' => $payment->getReceivedOn()->format('Y-m-d'),
                'method' => $payment->getMethod()->value,
                'documents' => array_map(static fn (BusinessDocument $d) => $d->getNumber(), $docs),
            ]));
            // A bank transaction booked as this payment is open again (the FK would do it too, but not for loaded entities).
            foreach ($this->em->getRepository(BankTransaction::class)->findBy(['payment' => $payment]) as $transaction) {
                $transaction->unbook();
            }
            $this->em->remove($payment);
            $this->em->flush();
            foreach ($docs as $doc) {
                $this->ledger->recompute($doc);
            }
            $this->em->flush();

            return \count($docs);
        });
    }

    /**
     * @param list<array{0: BusinessDocument, 1: int}> $allocations
     *
     * @throws DocumentRuleException
     */
    private function apply(Payment $payment, array $allocations): void
    {
        $total = $payment->getAllocatedMinor();
        /** @var array<string, int> $openNow open amount per document, less what this call already allocated */
        $openNow = [];
        foreach ($allocations as [$doc, $amount]) {
            $key = $doc->getId()->toRfc4122();
            if (!\array_key_exists($key, $openNow)) {
                $this->assertAllocatable($payment, $doc);
                $this->em->lock($doc, LockMode::PESSIMISTIC_WRITE);
                $this->ledger->recompute($doc);
                $openNow[$key] = (int) $doc->getOpenMinor();
            }
            $open = $openNow[$key];
            if ($amount === 0 || $open === 0 || ($amount > 0) !== ($open > 0)) {
                throw new DocumentRuleException($open === 0
                    ? '{{ number }} is already settled.'
                    : ($open > 0 ? 'Allocate a positive amount to invoice {{ number }}.' : 'Allocate a negative amount to credit note {{ number }}.'),
                    ['{{ number }}' => (string) $doc->getNumber()], conflict: $open === 0);
            }
            if (abs($amount) > abs($open)) {
                throw new DocumentRuleException('At most {{ open }} is open on {{ number }}.', [
                    '{{ number }}' => (string) $doc->getNumber(),
                    '{{ open }}' => number_format(abs($open) / 100, 2, ',', '.') . ' ' . $payment->getCurrency(),
                ]);
            }
            $openNow[$key] = $open - $amount;
            $total += $amount;
            if ($payment->getCustomer() === null) {
                $payment->assignCustomer($doc->getCustomer() ?? throw new DocumentRuleException('{{ number }} has no customer.', ['{{ number }}' => (string) $doc->getNumber()]));
            }
            $allocation = new PaymentAllocation($payment, $doc, $amount);
            $payment->getAllocations()->add($allocation);
            $this->em->persist($allocation);
        }

        $amount = $payment->getAmountMinor();
        $withinPayment = match (true) {
            $amount > 0 => $total >= 0 && $total <= $amount,
            $amount < 0 => $total <= 0 && $total >= $amount,
            default => $total === 0,
        };
        if (!$withinPayment) {
            throw new DocumentRuleException($amount === 0
                ? 'In an offset the credit used must equal the amount settled on the invoices.'
                : 'The allocations add up to more than the payment.');
        }
        $payment->setAllocatedMinor($total);
        $this->em->flush();
        foreach ($allocations as [$doc]) {
            $this->ledger->recompute($doc);
        }
    }

    /** @throws DocumentRuleException */
    private function assertAllocatable(Payment $payment, BusinessDocument $doc): void
    {
        $number = ['{{ number }}' => (string) ($doc->getNumber() ?? '—')];
        if ($doc->getWorkspace() !== $payment->getWorkspace()) {
            throw new DocumentRuleException('This document belongs to another workspace.');
        }
        if ($doc->getStatus() !== BusinessDocumentStatus::Posted
            || !\in_array($doc->getType(), [T::Invoice, T::CreditNote, T::DunningNotice], true)
            || ($doc->getType() === T::CreditNote && $doc->getCorrects() !== null)) {
            throw new DocumentRuleException('Payments settle posted invoices and credit notes; {{ number }} is neither.', $number);
        }
        if ($doc->getCurrency() !== $payment->getCurrency()) {
            throw new DocumentRuleException('{{ number }} is in {{ currency }}, the payment in {{ paid }}.', $number + [
                '{{ currency }}' => (string) $doc->getCurrency(),
                '{{ paid }}' => $payment->getCurrency(),
            ]);
        }
        $customer = $payment->getCustomer();
        if ($customer !== null && $doc->getCustomer() !== $customer) {
            throw new DocumentRuleException('{{ number }} belongs to another customer.', $number);
        }
    }

    /**
     * @param list<array{0: BusinessDocument, 1: int}> $allocations
     *
     * @return list<array{document: ?string, amountMinor: int}>
     */
    private static function describeAllocations(array $allocations): array
    {
        return array_map(static fn (array $a) => ['document' => $a[0]->getNumber(), 'amountMinor' => $a[1]], $allocations);
    }
}
