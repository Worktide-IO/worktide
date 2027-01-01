<?php

declare(strict_types=1);

namespace App\Erp\Banking;

use App\Entity\BankTransaction;
use App\Entity\BusinessDocument;
use App\Entity\Customer;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Workspace;
use App\Erp\Pdf\SwissQrBill;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suggests which open documents a bank transaction settles (E4b). Only a
 * suggestion: nothing is booked until someone confirms it.
 *
 * In order of confidence:
 *  1. high   — a reference names documents: the QR reference or RF creditor
 *              reference printed on the invoice (E2c), or the document number
 *              in the remittance text (the EPC QR code carries it there).
 *  2. medium — no reference, but the payer is a known customer (an IBAN
 *              booked for them before, or their name) and one open document
 *              of theirs has exactly this amount.
 *  3. low    — exactly one open document in the workspace has this amount.
 *
 * Money in is matched against invoices, money out against credit notes.
 */
final class BankMatcher
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * @param list<BankTransaction> $transactions all of one workspace
     *
     * @return array<string, array{confidence: string, reason: string, customer: ?array{id: string, name: string}, allocations: list<array{document: string, number: ?string, type: string, openMinor: int, amountMinor: int}>}|null>
     *                                                                                                                                                                                                                  keyed by transaction id
     */
    public function suggest(Workspace $ws, array $transactions): array
    {
        $open = $this->openDocuments($ws);
        $byIban = $this->customersByIban($ws, $transactions);

        // Lookup tables: every way a reference can name a document.
        $byRef = [];
        foreach ($open as $d) {
            $number = (string) $d->getNumber();
            foreach ([self::norm($number), SwissQrBill::qrReference($number), SwissQrBill::creditorReference($number)] as $key) {
                if ($key !== null && $key !== '') {
                    $byRef[$key][] = $d;
                }
            }
        }

        $out = [];
        foreach ($transactions as $t) {
            $out[$t->getId()->toRfc4122()] = $this->suggestOne($t, $open, $byRef, $byIban);
        }

        return $out;
    }

    /**
     * @param list<BusinessDocument>                $open
     * @param array<string, list<BusinessDocument>> $byRef
     * @param array<string, Customer>               $byIban
     */
    private function suggestOne(BankTransaction $t, array $open, array $byRef, array $byIban): ?array
    {
        $amount = $t->getAmountMinor();
        if ($amount === 0) {
            return null;
        }
        $fits = static fn (BusinessDocument $d): bool => $d->getCurrency() === $t->getCurrency()
            && ($amount > 0 ? (int) $d->getOpenMinor() > 0 : (int) $d->getOpenMinor() < 0);

        // 1. References.
        $named = [];
        foreach ($this->referencesIn($t) as $ref) {
            foreach ($byRef[$ref] ?? [] as $d) {
                if ($fits($d)) {
                    $named[$d->getId()->toRfc4122()] = $d;
                }
            }
        }
        if ($named !== []) {
            // One customer per payment: keep the documents of the customer named first.
            $first = reset($named);
            $named = array_filter($named, static fn (BusinessDocument $d) => $d->getCustomer() === $first->getCustomer());
            // A dunning notice quotes the invoice number: its open fee belongs to the same payment.
            foreach ($open as $d) {
                if ($d->getType() === BusinessDocumentType::DunningNotice && $d->getSource() !== null
                    && isset($named[$d->getSource()->getId()->toRfc4122()]) && $fits($d)) {
                    $named[$d->getId()->toRfc4122()] = $d;
                }
            }

            return $this->result('high', 'reference', $first->getCustomer(), array_values($named), $amount);
        }

        // 2. Known payer with a document of exactly this amount.
        $candidates = array_values(array_filter($open, static fn (BusinessDocument $d) => $fits($d) && (int) $d->getOpenMinor() === $amount));
        $customer = $t->getCounterpartyIban() !== null ? ($byIban[$t->getCounterpartyIban()] ?? null) : null;
        if ($customer === null && $t->getCounterpartyName() !== null) {
            $payer = self::words($t->getCounterpartyName());
            foreach ($candidates as $d) {
                $c = $d->getCustomer();
                if ($c !== null && self::namesMatch($payer, self::words($c->getName()))) {
                    $customer = $c;
                    break;
                }
            }
        }
        if ($customer !== null) {
            $theirs = array_values(array_filter($candidates, static fn (BusinessDocument $d) => $d->getCustomer() === $customer));
            if ($theirs !== []) {
                return $this->result('medium', 'customer_amount', $customer, [$theirs[0]], $amount);
            }
            // Known customer, no exact amount: offer their open documents, oldest first.
            $all = array_values(array_filter($open, static fn (BusinessDocument $d) => $fits($d) && $d->getCustomer() === $customer));
            if ($all !== []) {
                return $this->result('low', 'customer', $customer, $all, $amount);
            }
        }

        // 3. A unique amount.
        if (\count($candidates) === 1) {
            return $this->result('low', 'amount', $candidates[0]->getCustomer(), $candidates, $amount);
        }

        return null;
    }

    /**
     * Fill the documents oldest first, never beyond what is open.
     *
     * @param list<BusinessDocument> $docs
     */
    private function result(string $confidence, string $reason, ?Customer $customer, array $docs, int $amount): array
    {
        usort($docs, static fn (BusinessDocument $a, BusinessDocument $b) => [$a->getDueDate() ?? $a->getDocumentDate(), (string) $a->getNumber()] <=> [$b->getDueDate() ?? $b->getDocumentDate(), (string) $b->getNumber()]);
        $rest = abs($amount);
        $allocations = [];
        foreach ($docs as $d) {
            if ($rest === 0) {
                break;
            }
            $open = abs((int) $d->getOpenMinor());
            $take = min($open, $rest);
            $rest -= $take;
            $allocations[] = [
                'document' => '/v1/business_documents/' . $d->getId()->toRfc4122(),
                'number' => $d->getNumber(),
                'type' => $d->getType()->value,
                'openMinor' => (int) $d->getOpenMinor(),
                'amountMinor' => $amount > 0 ? $take : -$take,
            ];
        }

        return [
            'confidence' => $confidence,
            'reason' => $reason,
            'customer' => $customer === null ? null : ['id' => $customer->getId()->toRfc4122(), 'name' => $customer->getName()],
            'allocations' => $allocations,
        ];
    }

    /** @return list<string> normalised candidates: the structured reference and every token of the text */
    private function referencesIn(BankTransaction $t): array
    {
        $refs = [];
        if ($t->getReference() !== null) {
            $refs[] = strtoupper($t->getReference());
        }
        $text = strtoupper((string) $t->getRemittance());
        // QR reference (27 digits, often grouped by 5) and RF references, spaces removed.
        $compact = (string) preg_replace('/\s+/', '', $text);
        if (preg_match_all('/\d{27}/', $compact, $m) > 0) {
            array_push($refs, ...$m[0]);
        }
        if (preg_match_all('/RF\d{2}[A-Z0-9]{1,21}/', $compact, $m) > 0) {
            array_push($refs, ...$m[0]);
        }
        // Document numbers: "RE-2027-00042", "RE 2027 00042", "RE202700042".
        if (preg_match_all('/[A-Z]{1,6}[\s\-\/_.]?\d{2,4}[\s\-\/_.]?\d{1,8}/', $text, $m) > 0) {
            foreach ($m[0] as $hit) {
                $refs[] = self::norm($hit);
            }
        }

        return array_values(array_unique($refs));
    }

    /** @return list<BusinessDocument> */
    private function openDocuments(Workspace $ws): array
    {
        return $this->em->createQuery(
            'SELECT d, c FROM App\Entity\BusinessDocument d LEFT JOIN d.customer c
             WHERE d.workspace = :ws AND d.status = :posted AND d.type IN (:types)
               AND d.openMinor IS NOT NULL AND d.openMinor <> 0
             ORDER BY d.dueDate ASC, d.number ASC'
        )
            ->setParameter('ws', $ws)
            ->setParameter('posted', BusinessDocumentStatus::Posted)
            ->setParameter('types', [BusinessDocumentType::Invoice, BusinessDocumentType::CreditNote, BusinessDocumentType::DunningNotice])
            ->getResult();
    }

    /**
     * IBANs booked for a customer before — the bank statement teaches who pays
     * from which account.
     *
     * @param list<BankTransaction> $transactions
     *
     * @return array<string, Customer>
     */
    private function customersByIban(Workspace $ws, array $transactions): array
    {
        $ibans = array_values(array_unique(array_filter(array_map(static fn (BankTransaction $t) => $t->getCounterpartyIban(), $transactions))));
        if ($ibans === []) {
            return [];
        }
        $rows = $this->em->createQuery(
            'SELECT t.counterpartyIban AS iban, c.id AS cid, MAX(t.bookingDate) AS last FROM App\Entity\BankTransaction t
             JOIN t.payment p JOIN p.customer c
             WHERE t.workspace = :ws AND t.counterpartyIban IN (:ibans)
             GROUP BY t.counterpartyIban, c.id ORDER BY last ASC'
        )->setParameter('ws', $ws)->setParameter('ibans', $ibans)->getArrayResult();
        $out = [];
        foreach ($rows as $r) {
            // The most recent customer wins when one account paid for two.
            $out[$r['iban']] = $this->em->getReference(Customer::class, $r['cid']);
        }

        return $out;
    }

    private static function norm(string $s): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $ascii = strtolower((string) (transliterator_transliterate('Any-Latin; Latin-ASCII', $name) ?: $name));
        $words = preg_split('/[^a-z0-9]+/', $ascii, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['gmbh', 'ag', 'kg', 'ug', 'co', 'mbh', 'ohg', 'gbr', 'ev', 'sa', 'sarl', 'ltd', 'inc', 'und', 'the', 'herr', 'frau', 'dr'];

        return array_values(array_filter($words, static fn ($w) => \strlen($w) > 1 && !\in_array($w, $stop, true)));
    }

    /** Every significant word of the shorter name occurs in the longer one ("Tester, Test" ↔ "TEST TESTER"). */
    private static function namesMatch(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        [$short, $long] = \count($a) <= \count($b) ? [$a, $b] : [$b, $a];

        return array_diff($short, $long) === [];
    }
}
