<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\AccountingExport;
use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\DomainEventLog;
use App\Entity\DunningLevel;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Payment;
use App\Entity\PaymentTerm;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E4d — DATEV export: settings, preview with what blocks it, the
 * booking batch and document images, nothing exported twice, exported
 * payments kept, dunning reversals, releasing an export, and who may do it.
 */
final class AccountingExportTest extends WebTestCase
{
    use TenantFixtureTrait;

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testDatevExport(): void
    {
        $ctx = $this->seed();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $year = substr($today, 0, 4);

        $this->preview($ctx, $year . '-01-01', $today);
        self::assertFalse($this->jsonBody()['ready']);
        self::assertContains('Trage in den Exporteinstellungen Berater- und Mandantennummer ein.', $this->jsonBody()['problems']);

        $this->settings($ctx, ['consultantNumber' => 1234567, 'clientNumber' => 12345, 'bankAccount' => '12000']);
        self::assertSame(422, $this->responseStatus(), 'an account with the wrong length');
        $this->settings($ctx, ['consultantNumber' => 1234567, 'clientNumber' => 12345]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame('8400', $this->jsonBody()['revenueAccounts']['DE-19'], 'SKR 03 defaults');
        $settingsIri = $this->jsonBody()['@id'];

        // Bookings of the period.
        $invoice = $this->postedDocument($ctx, 'invoice', [['100', 'DE-19'], ['50', 'DE-7']]);
        $credit = $this->postedDocument($ctx, 'credit_note', [['20', 'DE-19']], $ctx['anonymous']);
        // Level 1 has no fee; with it switched off the run drafts level 2 (5 €).
        $reminder = $this->em->getRepository(DunningLevel::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'level' => 1]);
        $reminder->setActive(false);
        $this->em->flush();
        $this->apiRequest('POST', '/v1/dunning_notices', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(), 'invoices' => [$invoice], 'post' => true,
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $feeIri = $this->jsonBody()['results'][0]['notice']['@id'];
        $this->pay($ctx, 10000, [[$invoice, 9900]], $today);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $payment = $this->jsonBody()['@id'];
        $this->pay($ctx, 700, [], $today, customer: null);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->preview($ctx, $year . '-01-01', $today);
        $p = $this->jsonBody();
        self::assertFalse($p['ready']);
        self::assertSame(['Steuerschlüssel DE-NS hat kein Erlöskonto (verwendet in ' . $this->reload($feeIri)->getNumber() . ').'], $p['problems'], 'fees are not guessed');
        self::assertContains('1 Zahlungen ohne Kunde warten auf einen späteren Export.', $p['notes']);
        self::assertSame(2, $p['documents'], 'a document with a missing revenue account is left out, not half booked');

        $this->apiPatch($settingsIri, $this->jwt($this->managed($ctx['admin'])), ['revenueAccounts' => ['DE-19' => '8400', 'DE-7' => '8300', 'DE-NS' => '2742']]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        // 2742 is no automatic account: the tax code's BU key goes along.
        $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => 'DE-NS'])->setAccountingKey('40');
        $this->em->flush();
        $this->preview($ctx, $year . '-01-01', $today);
        $p = $this->jsonBody();
        self::assertTrue($p['ready'], json_encode($p, \JSON_UNESCAPED_UNICODE));
        self::assertSame([3, 1, 6], [$p['documents'], $p['payments'], $p['rows']]);

        $this->export($ctx, $year . '-01-01', $today);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $export = $this->jsonBody();
        self::assertSame([3, 1, 6], [$export['documentCount'], $export['paymentCount'], $export['rowCount']]);

        // The ZIP: batch, document.xml, one PDF per document.
        [$csv, $files, $xml] = $this->download($ctx, $export['@id']);
        $inv = $this->reload($invoice);
        $names = [$inv->getNumber() . '.pdf', $this->reload($credit)->getNumber() . '.pdf', $this->reload($feeIri)->getNumber() . '.pdf'];
        self::assertEqualsCanonicalizing($names, array_values(array_filter($files, static fn (string $f) => str_ends_with($f, '.pdf'))));
        foreach ([$inv, $this->reload($credit)] as $d) {
            self::assertStringContainsString('guid="' . strtoupper($d->getId()->toRfc4122()) . '"', $xml);
        }
        $rows = array_map(static fn (string $l) => str_getcsv($l, ';', '"', ''), \array_slice(explode("\r\n", rtrim($csv)), 2));
        $short = array_map(static fn (array $r) => [$r[0], $r[1], $r[6], $r[7], $r[10]], $rows);
        $number = $inv->getNumber();
        $belegfeld = str_replace('_', '', (string) $number);
        self::assertEqualsCanonicalizing([
            ['119,00', 'S', '10042', '8400', $belegfeld],
            ['53,50', 'S', '10042', '8300', $belegfeld],
            ['23,80', 'H', '10000', '8400', (string) $this->reload($credit)->getNumber()],
            ['5,00', 'S', '10042', '2742', (string) $this->reload($feeIri)->getNumber()],
            ['99,00', 'S', '1200', '10042', $belegfeld],
            ['1,00', 'S', '1200', '10042', 'RE-2026'],
        ], $short, 'debtor from the customer number, collective debtor without one; payment per allocation plus rest');
        $feeRow = array_values(array_filter($rows, static fn (array $r) => $r[7] === '2742'))[0];
        self::assertSame('40', $feeRow[8]);
        $invoiceRow = array_values(array_filter($rows, static fn (array $r) => $r[7] === '8400' && $r[1] === 'S'))[0];
        self::assertSame('', $invoiceRow[8], 'automatic account, no BU key');
        self::assertSame('BEDI "' . strtoupper($inv->getId()->toRfc4122()) . '"', $invoiceRow[19]);
        self::assertSame($inv->getDueDate()?->format('dmY'), $invoiceRow[116]);

        // Nothing twice; an exported payment stays.
        self::assertNotNull($this->reload($invoice)->getExportedAt());
        $this->export($ctx, $year . '-01-01', $today);
        self::assertSame(409, $this->responseStatus(), 'nothing left to export');
        $this->apiRequest('DELETE', $payment, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(409, $this->responseStatus());
        self::assertStringContainsString('Rückzahlung', $this->jsonBody()['detail']);

        // A dunning notice cancelled after the export is booked back by the next one.
        $this->action($ctx['admin'], $feeIri, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->export($ctx, $year . '-01-01', $today);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $second = $this->jsonBody();
        [$csv2, $files2] = $this->download($ctx, $second['@id']);
        $rows2 = array_map(static fn (string $l) => str_getcsv($l, ';', '"', ''), \array_slice(explode("\r\n", rtrim($csv2)), 2));
        self::assertCount(1, $rows2);
        self::assertSame(['5,00', 'H', '10042', '2742'], [$rows2[0][0], $rows2[0][1], $rows2[0][6], $rows2[0][7]]);
        self::assertStringStartsWith('Storno Mahngebühr', $rows2[0][13]);
        self::assertSame('', $rows2[0][19], 'a reversal carries no document link');
        $this->export($ctx, $year . '-01-01', $today);
        self::assertSame(409, $this->responseStatus(), 'the reversal is not booked twice');
        self::assertSame([], array_values(array_filter($files2, static fn (string $f) => str_ends_with($f, '.pdf'))), 'no image for a reversal');

        // Deleting releases what an export marked — newest first, later exports build on earlier ones.
        $this->apiRequest('DELETE', $export['@id'], $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(409, $this->responseStatus(), 'the second export reverses a fee of the first');
        $this->apiRequest('DELETE', $second['@id'], $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        self::assertNull($this->reload($feeIri)->getExportedCancellationAt());
        self::assertNotNull($this->reload($feeIri)->getExportedAt(), 'the first export still holds the fee');
        $this->apiRequest('DELETE', $export['@id'], $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        self::assertNull($this->reload($invoice)->getExportedAt());
        self::assertNull($this->em->find(Payment::class, basename($payment))->getExportedAt());
        $this->preview($ctx, $year . '-01-01', $today);
        self::assertSame([3, 1, 5], [$this->jsonBody()['documents'], $this->jsonBody()['payments'], $this->jsonBody()['rows']], 'invoice, credit note and the cancelled notice again — the notice, never exported now, books nothing');

        $events = $this->em->getRepository(DomainEventLog::class)->findBy(['workspace' => $this->managed($ctx['ws']), 'aggregateType' => 'AccountingExport']);
        self::assertEqualsCanonicalizing(['accounting.exported', 'accounting.exported', 'accounting.export_deleted', 'accounting.export_deleted'], array_map(static fn (DomainEventLog $e) => $e->getName(), $events));

        // One fiscal year per batch.
        $this->preview($ctx, $year . '-01-01', ((int) $year + 1) . '-01-15');
        self::assertStringContainsString('Wirtschaftsjahr', implode(' ', $this->jsonBody()['problems']));
    }

    public function testAccess(): void
    {
        $ctx = $this->seed();
        $other = $this->seed();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');

        $this->apiGet('/v1/accounting_export_preview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&from=' . $today . '&to=' . $today, $this->jwt($this->managed($ctx['member'])));
        self::assertSame(403, $this->responseStatus());
        $this->apiGet('/v1/accounting_export_preview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&from=' . $today . '&to=' . $today, $this->jwt($this->managed($other['admin'])));
        self::assertSame(404, $this->responseStatus());
        $this->apiGet('/v1/accounting_export_preview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&from=2027-02-30&to=' . $today, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(422, $this->responseStatus(), 'no such date');

        $this->settings($ctx, ['consultantNumber' => 1234567, 'clientNumber' => 1], $ctx['member']);
        self::assertSame(403, $this->responseStatus());
        $this->settings($ctx, ['consultantNumber' => 1234567, 'clientNumber' => 1]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->apiGet('/v1/accounting_export_settings?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['member'])));
        self::assertSame(0, $this->jsonBody()['totalItems'], 'hidden from members');

        $this->postedDocument($ctx, 'invoice', [['10', 'DE-19']]);
        $this->export($ctx, $today, $today);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $iri = $this->jsonBody()['@id'];
        $this->apiGet($iri . '/download', $this->jwt($this->managed($other['admin'])));
        self::assertSame(404, $this->responseStatus(), 'another workspace');
        $this->apiRequest('DELETE', $iri, $this->jwt($this->managed($ctx['member'])));
        self::assertSame(403, $this->responseStatus());
        self::assertNotNull($this->em->find(AccountingExport::class, basename($iri)));

        $m = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::AccountingExport]);
        $m->setEnabled(false);
        $this->em->flush();
        $this->apiGet($iri . '/download', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(404, $this->responseStatus(), 'module off');
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('acc' . bin2hex(random_bytes(3)));
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        foreach ([$admin, $member] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::Payments, WorkspaceModuleCode::AccountingExport] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
            $this->em->flush();
        }
        $p = (new CompanyProfile())
            ->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678')->setIban('DE89370400440532013000');
        $p->setWorkspace($ws);
        $this->em->persist($p);
        $this->em->flush();
        $customer = $this->customer($ws, 'Kunde GmbH')->setCustomerNumber('10042');
        $anonymous = $this->customer($ws, 'Ohne Nummer AG')->setCustomerNumber('K-7');
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'member' => $member, 'customer' => $customer, 'anonymous' => $anonymous];
    }

    /** @param array<string, mixed> $body */
    private function settings(array $ctx, array $body, ?User $as = null): void
    {
        $this->apiRequest('POST', '/v1/accounting_export_settings', $this->jwt($this->managed($as ?? $ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(
            ['workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122()] + $body,
            \JSON_THROW_ON_ERROR,
        ));
    }

    private function preview(array $ctx, string $from, string $to): void
    {
        $this->apiGet('/v1/accounting_export_preview?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&from=' . $from . '&to=' . $to, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    private function export(array $ctx, string $from, string $to): void
    {
        $this->apiRequest('POST', '/v1/accounting_exports', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(), 'from' => $from, 'to' => $to,
        ], \JSON_THROW_ON_ERROR));
    }

    /** @return array{0: string, 1: list<string>, 2: string} the batch (UTF-8), file names, document.xml */
    private function download(array $ctx, string $iri): array
    {
        $this->apiGet($iri . '/download', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $this->rawBody());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $files = [];
        $csv = '';
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $files[] = $name;
            if (str_starts_with($name, 'EXTF_')) {
                $csv = mb_convert_encoding((string) $zip->getFromIndex($i), 'UTF-8', 'Windows-1252');
            }
        }
        $xml = (string) $zip->getFromName('document.xml');
        $zip->close();
        unlink($path);

        return [$csv, $files, $xml];
    }

    /** @param list<array{0: string, 1: string}> $lines net and tax code */
    private function postedDocument(array $ctx, string $type, array $lines, ?Customer $customer = null): string
    {
        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => '/v1/customers/' . ($customer ?? $ctx['customer'])->getId()->toRfc4122(),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $doc = $this->jsonBody()['@id'];
        foreach ($lines as [$net, $code]) {
            $this->apiRequest('POST', '/v1/business_document_lines', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
                'document' => $doc, 'name' => 'Leistung', 'quantity' => '1', 'unitPriceNet' => $net, 'taxCode' => $this->taxIri($ctx['ws'], $code),
            ], \JSON_THROW_ON_ERROR));
            self::assertSame(201, $this->responseStatus(), $this->rawBody());
        }
        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        return $doc;
    }

    private function customer(Workspace $ws, string $name): Customer
    {
        $ws = $this->managed($ws);
        $term = $this->em->getRepository(PaymentTerm::class)->findOneBy(['workspace' => $ws, 'code' => 'T14']);
        if ($term === null) {
            $term = (new PaymentTerm())->setCode('T14')->setName('14 Tage netto')->setNetDays(14);
            $term->setWorkspace($ws);
            $this->em->persist($term);
        }
        $c = $this->makeCustomer($ws, $name)->setCountry('DE')->setAddressLine1('Hauptstraße 1')->setZip('10115')->setCity('Berlin')->setPaymentTerm($term);
        $this->em->flush();

        return $c;
    }

    /**
     * @param list<array{0: string, 1: int}> $allocations
     */
    private function pay(array $ctx, int $amount, array $allocations, string $date, string $method = 'bank_transfer', string $currency = 'EUR', Customer|false|null $customer = false): void
    {
        $body = $this->paymentBody($ctx, $amount, $allocations, $date, $method, $currency);
        if ($customer !== false) {
            $body['customer'] = $customer === null ? null : '/v1/customers/' . $customer->getId()->toRfc4122();
        }
        $this->apiRequest('POST', '/v1/payments', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array{0: string, 1: int}> $allocations
     *
     * @return array<string, mixed>
     */
    private function paymentBody(array $ctx, int $amount, array $allocations, string $date = '2026-12-20', string $method = 'bank_transfer', string $currency = 'EUR'): array
    {
        return [
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'customer' => '/v1/customers/' . $ctx['customer']->getId()->toRfc4122(),
            'amountMinor' => $amount,
            'currency' => $currency,
            'receivedOn' => $date,
            'method' => $method,
            'reference' => 'RE-2026',
            'allocations' => array_map(static fn (array $a) => ['document' => $a[0], 'amountMinor' => $a[1]], $allocations),
        ];
    }

    private function action(User $user, string $docIri, string $action): void
    {
        $this->apiRequest('POST', $docIri . '/' . $action, $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function reload(string $iri): BusinessDocument
    {
        $this->em->clear();

        return $this->em->find(BusinessDocument::class, basename($iri));
    }

    private function taxIri(Workspace $ws, string $code): string
    {
        $tax = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ws), 'code' => $code]);
        self::assertNotNull($tax, $code);

        return '/v1/tax_codes/' . $tax->getId()->toRfc4122();
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
