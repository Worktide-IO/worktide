<?php

declare(strict_types=1);

namespace App\Erp\Banking;

use App\Entity\BankStatement;
use App\Entity\BankTransaction;
use App\Entity\BusinessDocument;
use App\Entity\Customer;
use App\Entity\DomainEventLog;
use App\Entity\Enum\PaymentMethod;
use App\Entity\Payment;
use App\Entity\User;
use App\Erp\Payments\PaymentRecorder;
use App\Erp\Sales\DocumentRuleException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns a bank transaction into a payment (E4b), sets one aside, or takes
 * back a whole statement. The payment carries the transaction's date,
 * amount, payer and remittance; the allocations are what the person
 * confirmed — usually the matcher's suggestion.
 */
final class BankTransactionBooker
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaymentRecorder $recorder,
    ) {}

    /**
     * @param list<array{0: BusinessDocument, 1: int}> $allocations
     *
     * @throws DocumentRuleException
     */
    public function book(BankTransaction $t, ?Customer $customer, array $allocations, ?string $note, User $by): Payment
    {
        return $this->em->wrapInTransaction(function () use ($t, $customer, $allocations, $note, $by): Payment {
            $this->em->lock($t, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($t);
            if ($t->getPayment() !== null) {
                throw new DocumentRuleException('This transaction is already booked.', conflict: true);
            }
            if ($t->getAmountMinor() === 0) {
                throw new DocumentRuleException('A transaction without an amount cannot be booked.');
            }
            $payment = $this->recorder->record(
                $t->getWorkspace(),
                $customer,
                $t->getAmountMinor(),
                $t->getCurrency(),
                $t->getBookingDate(),
                PaymentMethod::BankTransfer,
                $t->getRemittance() === null ? $t->getReference() : mb_substr($t->getRemittance(), 0, 500),
                $t->getCounterpartyName() === null ? null : mb_substr($t->getCounterpartyName(), 0, 160),
                $note,
                $allocations,
                $by,
            );
            $t->book($payment);
            $this->em->flush();

            return $payment;
        });
    }

    /** @throws DocumentRuleException */
    public function ignore(BankTransaction $t, bool $ignored): void
    {
        if ($t->getPayment() !== null) {
            throw new DocumentRuleException('This transaction is booked: delete its payment first.', conflict: true);
        }
        $t->setIgnored($ignored);
        $this->em->flush();
    }

    /** @throws DocumentRuleException */
    public function deleteStatement(BankStatement $statement, User $by): void
    {
        $this->em->wrapInTransaction(function () use ($statement, $by): void {
            $booked = (int) $this->em->createQuery('SELECT COUNT(t.id) FROM App\Entity\BankTransaction t WHERE t.statement = :s AND t.payment IS NOT NULL')
                ->setParameter('s', $statement)->getSingleScalarResult();
            if ($booked > 0) {
                throw new DocumentRuleException('Transactions of this statement are booked: delete their payments first.', conflict: true);
            }
            $this->em->createQuery('DELETE FROM App\Entity\BankTransaction t WHERE t.statement = :s')->setParameter('s', $statement)->execute();
            $this->em->persist(new DomainEventLog('bank_statement.deleted', 'BankStatement', $statement->getId(), $statement->getWorkspace(), $by, [
                'file' => $statement->getFileName(),
                'accountIban' => $statement->getAccountIban(),
                'transactions' => $statement->getTransactionCount(),
            ]));
            $this->em->remove($statement);
            $this->em->flush();
        });
    }
}
