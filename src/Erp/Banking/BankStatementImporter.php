<?php

declare(strict_types=1);

namespace App\Erp\Banking;

use App\Entity\BankStatement;
use App\Entity\BankTransaction;
use App\Entity\DomainEventLog;
use App\Entity\User;
use App\Entity\Workspace;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stores the statements of a camt upload (E4b). A file imported before is
 * recognised by its SHA-256 and not stored again; a transaction already
 * known from another file (the camt.054 of the morning, then the day's
 * camt.053) by its fingerprint.
 */
final class BankStatementImporter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CamtParser $parser,
    ) {}

    /**
     * @return array{statements: list<BankStatement>, created: bool, imported: int, duplicates: int}
     *
     * @throws NotACamtFileException
     */
    public function import(Workspace $ws, string $bytes, string $fileName, ?User $by): array
    {
        $sha = hash('sha256', $bytes);
        $existing = $this->em->getRepository(BankStatement::class)->findBy(['workspace' => $ws, 'fileSha256' => $sha], ['position' => 'ASC']);
        if ($existing !== []) {
            return ['statements' => $existing, 'created' => false, 'imported' => 0, 'duplicates' => 0];
        }

        $parsed = $this->parser->parse($bytes);
        if ($parsed === []) {
            throw new NotACamtFileException('The file holds no account statement.');
        }

        return $this->em->wrapInTransaction(function () use ($ws, $parsed, $fileName, $sha, $by): array {
            $known = $this->knownFingerprints($ws, $parsed);
            $statements = [];
            $imported = $duplicates = 0;
            foreach ($parsed as $position => $p) {
                $statement = new BankStatement($ws, $p->format, $p->messageId, $p->accountIban, $p->currency, $p->fromDate, $p->toDate, $fileName, $sha, $position);
                $this->em->persist($statement);
                $new = $dup = 0;
                foreach ($p->transactions as $t) {
                    if (isset($known[$t->fingerprint])) {
                        ++$dup;
                        continue;
                    }
                    $known[$t->fingerprint] = true;
                    $this->em->persist(new BankTransaction(
                        $statement,
                        $t->bookingDate,
                        $t->valueDate,
                        $t->amountMinor,
                        $t->currency,
                        $t->counterpartyName,
                        $t->counterpartyIban,
                        $t->remittance,
                        $t->reference,
                        $t->endToEndId,
                        $t->fingerprint,
                    ));
                    ++$new;
                }
                $statement->setCounts($new, $dup);
                $statements[] = $statement;
                $imported += $new;
                $duplicates += $dup;
            }
            $this->em->flush();
            $this->em->persist(new DomainEventLog('bank_statement.imported', 'BankStatement', $statements[0]->getId(), $ws, $by, [
                'file' => $fileName,
                'statements' => \count($statements),
                'transactions' => $imported,
                'duplicates' => $duplicates,
            ]));
            $this->em->flush();

            return ['statements' => $statements, 'created' => true, 'imported' => $imported, 'duplicates' => $duplicates];
        });
    }

    /**
     * @param list<ParsedStatement> $parsed
     *
     * @return array<string, true>
     */
    private function knownFingerprints(Workspace $ws, array $parsed): array
    {
        $all = [];
        foreach ($parsed as $p) {
            foreach ($p->transactions as $t) {
                $all[] = $t->fingerprint;
            }
        }
        $known = [];
        foreach (array_chunk(array_values(array_unique($all)), 500) as $chunk) {
            $rows = $this->em->createQuery('SELECT t.fingerprint FROM App\Entity\BankTransaction t WHERE t.workspace = :ws AND t.fingerprint IN (:f)')
                ->setParameter('ws', $ws)
                ->setParameter('f', $chunk)
                ->getSingleColumnResult();
            foreach ($rows as $f) {
                $known[$f] = true;
            }
        }

        return $known;
    }
}
