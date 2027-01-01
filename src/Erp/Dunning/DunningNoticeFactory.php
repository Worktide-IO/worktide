<?php

declare(strict_types=1);

namespace App\Erp\Dunning;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\CompanyProfile;
use App\Entity\DunningLevel;
use App\Entity\Enum\BusinessDocumentLineType;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\BusinessDocumentType as T;
use App\Entity\Enum\TaxCategory;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Erp\Sales\DocumentRuleException;
use App\Erp\TaxCodeTemplates;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Drafts the dunning notice for an invoice (E4c): one notice per invoice
 * and level, addressed like the invoice, with the level's text and — if the
 * level charges one — a fee line that is not taxable. The draft can be
 * edited and is posted and sent like any other document.
 */
final class DunningNoticeFactory
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DunningState $state,
    ) {}

    /** @throws DocumentRuleException */
    public function draft(BusinessDocument $invoice, DunningLevel $level, User $by, \DateTimeImmutable $today): BusinessDocument
    {
        $number = ['{{ number }}' => (string) $invoice->getNumber()];
        if ($invoice->getType() !== T::Invoice || $invoice->getStatus() !== BusinessDocumentStatus::Posted) {
            throw new DocumentRuleException('Only posted invoices are dunned.');
        }
        if ($level->getWorkspace() !== $invoice->getWorkspace() || !$level->isActive()) {
            throw new DocumentRuleException('This dunning level does not exist.');
        }
        if ($invoice->getPrepaidAt() !== null || (int) $invoice->getOpenMinor() <= 0) {
            throw new DocumentRuleException('Invoice {{ number }} is paid: there is nothing to dun.', $number, conflict: true);
        }
        if ($level->getLevel() <= $invoice->getDunnedLevel()) {
            throw new DocumentRuleException('Invoice {{ number }} has already reached this dunning level.', $number, conflict: true);
        }
        $draft = $this->em->getRepository(BusinessDocument::class)->findOneBy(['source' => $invoice, 'type' => T::DunningNotice, 'status' => BusinessDocumentStatus::Draft]);
        if ($draft !== null) {
            throw new DocumentRuleException('A dunning notice for {{ number }} is already drafted.', $number, conflict: true);
        }
        $seller = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $invoice->getWorkspace()]);
        if ($seller === null) {
            throw new DocumentRuleException('Fill in the company profile first (name, address, tax number) — it is printed on every document.');
        }

        $deadline = $today->modify('+' . $level->getPaymentDays() . ' days');
        $notice = (new BusinessDocument())
            ->setType(T::DunningNotice)
            ->setCustomer($invoice->getCustomer())
            ->setCurrency((string) $invoice->getCurrency())
            ->setDocumentDate($today)
            ->setDueDate($deadline)
            ->setBillingAddress($invoice->getBillingAddress())
            // The heading already names the level; the subject says what it is about.
            ->setSubject('zu Rechnung ' . $invoice->getNumber() . ' vom ' . $invoice->getDocumentDate()->format('d.m.Y'))
            ->setIntroText(strtr($level->getIntroText(), [
                '{invoice}' => (string) $invoice->getNumber(),
                '{invoiceDate}' => $invoice->getDocumentDate()->format('d.m.Y'),
                '{dueDate}' => $invoice->getDueDate()?->format('d.m.Y') ?? '',
                '{deadline}' => $deadline->format('d.m.Y'),
            ]));
        $notice->setWorkspace($invoice->getWorkspace());
        $notice->setCreatedByUser($by);
        $notice->linkTo($invoice, null);

        if ($level->getFeeMinor() > 0) {
            $line = (new BusinessDocumentLine())
                ->setDocument($notice)
                ->setPosition(0)
                ->setLineType(BusinessDocumentLineType::Item)
                ->setName('Mahngebühr')
                ->setQuantity('1')
                ->setUnitPriceNet(number_format($level->getFeeMinor() / 100, 2, '.', ''))
                ->setTaxCode($this->notTaxable($invoice, (string) $seller->getCountry()));
            $notice->getLines()->add($line);
            $this->em->persist($line);
        }
        $this->em->persist($notice);
        $this->em->flush();

        $this->state->refreshSnapshot($notice, ['level' => $level->getLevel(), 'levelName' => $level->getName()]);
        $this->em->flush();

        return $notice;
    }

    /** The seller country's "not taxable" code; workspaces from before E4c get it on first use. */
    private function notTaxable(BusinessDocument $invoice, string $country): TaxCode
    {
        $ws = $invoice->getWorkspace();
        $code = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $ws, 'country' => $country, 'category' => TaxCategory::OutOfScope]);
        if ($code !== null) {
            return $code;
        }
        foreach (TaxCodeTemplates::all() as $position => $t) {
            if ($t['country'] === $country && $t['category'] === TaxCategory::OutOfScope) {
                $code = (new TaxCode())->setCode($t['code'])->setName($t['name'])->setCountry($t['country'])
                    ->setCategory($t['category'])->setRatePercent($t['rate'])->setPosition($position);
                $code->setWorkspace($ws);
                $this->em->persist($code);

                return $code;
            }
        }

        throw new DocumentRuleException('There is no tax code for dunning fees in {{ country }}.', ['{{ country }}' => $country]);
    }
}
