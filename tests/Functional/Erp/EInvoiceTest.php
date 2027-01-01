<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\PaymentTerm;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use horstoeko\zugferd\ZugferdDocumentPdfReaderExt;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * E-invoicing (module `einvoice`): posted invoices, credit notes and
 * cancellations get an archived XRechnung, embedded byte for byte into their
 * PDF (ZUGFeRD). Missing mandatory data blocks the posting.
 *
 * With EINVOICE_DUMP_DIR set, every generated XML is written there, so CI can
 * run the KoSIT validator over the real output.
 */
final class EInvoiceTest extends WebTestCase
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

    public function testServicePeriodBecomesTheInvoicingPeriod(): void
    {
        $ctx = $this->seed();
        $doc = $this->invoice($ctx, [
            ['name' => 'Betreuung', 'quantity' => '3', 'unit' => 'HUR', 'unitPriceNet' => '100', 'taxCode' => 'DE-19'],
        ], ['servicePeriodStart' => '2026-12-01', 'serviceDate' => '2026-12-31']);
        $this->action($ctx, $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $xml = $this->xml($ctx, $doc, 'invoice');
        self::assertMatchesRegularExpression('#<ram:BillingSpecifiedPeriod>\s*<ram:StartDateTime>\s*<udt:DateTimeString format="102">20261201</udt:DateTimeString>\s*</ram:StartDateTime>\s*<ram:EndDateTime>\s*<udt:DateTimeString format="102">20261231</udt:DateTimeString>#', $xml);
    }

    public function testPostedInvoiceIsAnXRechnungEmbeddedInThePdf(): void
    {
        $ctx = $this->seed();
        $doc = $this->invoice($ctx, [
            ['name' => 'Regentonne 300 l', 'quantity' => '2', 'unitPriceNet' => '100', 'discountPercent' => '10', 'taxCode' => 'DE-19'],
            ['name' => 'Fachbuch', 'quantity' => '1', 'unitPriceNet' => '20', 'unit' => 'H87', 'taxCode' => 'DE-7'],
        ], ['customerReference' => 'PO-4711']);
        $this->action($ctx, $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $xml = $this->xml($ctx, $doc, 'invoice');
        self::assertStringContainsString('urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', $xml);
        self::assertStringContainsString('<ram:TypeCode>380</ram:TypeCode>', $xml);
        self::assertStringContainsString('<ram:BuyerReference>PO-4711</ram:BuyerReference>', $xml);
        self::assertStringContainsString('DE89370400440532013000', $xml);
        self::assertMatchesRegularExpression('#<ram:GrandTotalAmount>235\.60</ram:GrandTotalAmount>#', $xml, '180 + 34.20 + 20 + 1.40');
        self::assertStringContainsString('<ram:DuePayableAmount>235.60</ram:DuePayableAmount>', $xml);
        self::assertStringContainsString('<ram:PersonName>Admin Person</ram:PersonName>', $xml, 'whoever posted is the contact');

        $document = $this->reload($doc);
        $pdf = self::getContainer()->get('file_storage.filesystem')->read((string) $document->getPdfPath());
        self::assertSame($xml, ZugferdDocumentPdfReaderExt::getInvoiceDocumentContentFromContent($pdf), 'the archived XML is embedded unchanged');
        self::assertSame(hash('sha256', $xml), $document->getEinvoiceChecksum());
    }

    public function testCancellationAndCreditNoteReferToTheInvoice(): void
    {
        $ctx = $this->seed();
        $doc = $this->invoice($ctx, [['name' => 'Wartung', 'quantity' => '3', 'unitPriceNet' => '85', 'unit' => 'HUR', 'taxCode' => 'DE-19']]);
        $this->action($ctx, $doc, 'post');
        $number = $this->reload($doc)->getNumber();
        $this->action($ctx, $doc, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $storno = $this->jsonBody()['cancellation']['@id'];

        $xml = $this->xml($ctx, $storno, 'cancellation');
        self::assertStringContainsString('<ram:TypeCode>384</ram:TypeCode>', $xml);
        self::assertStringContainsString('<ram:IssuerAssignedID>' . $number . '</ram:IssuerAssignedID>', $xml);
        self::assertStringContainsString('<ram:GrandTotalAmount>-303.45</ram:GrandTotalAmount>', $xml);

        $credit = $this->createDocument($ctx, 'credit_note');
        $this->addLine($ctx, $credit, ['name' => 'Kulanz', 'quantity' => '1', 'unitPriceNet' => '50', 'taxCode' => 'DE-19']);
        $this->action($ctx, $credit, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $xml = $this->xml($ctx, $credit, 'credit-note');
        self::assertStringContainsString('<ram:TypeCode>381</ram:TypeCode>', $xml);
        self::assertStringContainsString('Der Betrag wird Ihnen erstattet.', $xml);
    }

    public function testVatExemptionsPrepaymentAndLeitwegId(): void
    {
        $ctx = $this->seed();
        $eu = $this->customer($ctx['ws'], 'Klant BV', 'NL', 'NL123456789B01');
        $doc = $this->invoice($ctx, [['name' => 'Filtermodul', 'quantity' => '4', 'unitPriceNet' => '12.5', 'taxCode' => 'DE-IGL']], [
            'customer' => '/v1/customers/' . $eu->getId()->toRfc4122(),
        ]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $xml = $this->xml($ctx, $doc, 'intra-community');
        self::assertStringContainsString('<ram:CategoryCode>K</ram:CategoryCode>', $xml);
        self::assertStringContainsString('VATEX-EU-IC', $xml);
        self::assertStringContainsString('NL123456789B01', $xml);

        $authority = $this->customer($ctx['ws'], 'Stadt Musterstadt', 'DE', null)->setLeitwegId('991-01234-44')->setEmail(null);
        $this->em->flush();
        $doc = $this->invoice($ctx, [['name' => 'Beratung', 'quantity' => '1', 'unitPriceNet' => '500', 'taxCode' => 'DE-19']], [
            'customer' => '/v1/customers/' . $authority->getId()->toRfc4122(),
            'prepaidAt' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d'),
            'prepaidVia' => 'Überweisung',
        ]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $xml = $this->xml($ctx, $doc, 'leitweg-prepaid');
        self::assertStringContainsString('<ram:BuyerReference>991-01234-44</ram:BuyerReference>', $xml);
        self::assertStringContainsString('schemeID="0204">991-01234-44<', $xml);
        self::assertStringContainsString('<ram:TotalPrepaidAmount>595.00</ram:TotalPrepaidAmount>', $xml);
        self::assertStringContainsString('<ram:DuePayableAmount>0.00</ram:DuePayableAmount>', $xml);
    }

    public function testSmallBusinessWithoutVatIdIsIdentifiedByRegisterOrTaxNumber(): void
    {
        foreach (['register' => 'Amtsgericht Darmstadt HRB 12345', 'tax-number' => null] as $variant => $register) {
            $ctx = $this->seed();
            $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $this->managed($ctx['ws'])]);
            $profile->setVatId(null)->setRegisterEntry($register)->setIsSmallBusiness(true);
            $this->em->flush();
            $doc = $this->invoice($ctx, [['name' => 'Gartenpflege', 'quantity' => '2', 'unitPriceNet' => '40', 'unit' => 'HUR', 'taxCode' => 'DE-EXEMPT']]);
            $this->action($ctx, $doc, 'post');
            self::assertSame(200, $this->responseStatus(), $this->rawBody());
            $xml = $this->xml($ctx, $doc, 'small-business-' . $variant);
            self::assertStringContainsString('Kleinunternehmer gemäß § 19 UStG', $xml);
            self::assertStringContainsString('<ram:CategoryCode>E</ram:CategoryCode>', $xml);
            self::assertStringNotContainsString('schemeID="VA"', $xml);
            $register !== null
                ? self::assertStringContainsString('<ram:SpecifiedLegalOrganization>', $xml)
                : self::assertStringContainsString('<ram:ID>007/123/45678</ram:ID>', $xml);
        }
    }

    public function testMissingMandatoryDataBlocksPosting(): void
    {
        $ctx = $this->seed(phone: false);
        $doc = $this->invoice($ctx, [['name' => 'X', 'quantity' => '1', 'unitPriceNet' => '10', 'taxCode' => 'DE-19']]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('Telefonnummer und E-Mail-Adresse im Firmenprofil', $this->rawBody());

        $ctx = $this->seed();
        $ctx['customer'] = $this->customer($ctx['ws'], 'Ohne Mail', 'DE', null)->setEmail(null);
        $this->em->flush();
        $doc = $this->invoice($ctx, [['name' => 'X', 'quantity' => '1', 'unitPriceNet' => '10', 'taxCode' => 'DE-19']]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('E-Mail-Adresse oder Leitweg-ID des Kunden', $this->rawBody());

        $doc = $this->invoice($ctx = $this->seed(), [['name' => 'X', 'quantity' => '1', 'unitPriceNet' => '10', 'taxCode' => 'DE-RC']]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(422, $this->responseStatus(), 'reverse charge without the customer\'s VAT ID');
        self::assertStringContainsString('USt-IdNr. von dir und vom Kunden', $this->rawBody());

        // Quotes are no e-invoices: nothing of this applies.
        $quote = $this->createDocument($ctx, 'quote');
        $this->addLine($ctx, $quote, ['name' => 'X', 'quantity' => '1', 'unitPriceNet' => '10', 'taxCode' => 'DE-RC']);
        $this->action($ctx, $quote, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->apiGet($quote . '/xrechnung', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(404, $this->responseStatus());
    }

    public function testWithoutTheModuleThereIsNoEInvoice(): void
    {
        $ctx = $this->seed(einvoice: false, phone: false);
        $doc = $this->invoice($ctx, [['name' => 'X', 'quantity' => '1', 'unitPriceNet' => '10', 'taxCode' => 'DE-19']]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(200, $this->responseStatus(), 'the e-invoice rules only apply with the module');
        $this->apiGet($doc . '/xrechnung', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(404, $this->responseStatus());
        self::assertNull($this->reload($doc)->getEinvoicePath());
    }

    public function testTamperedXmlIsRefusedAndLeitwegMailCarriesIt(): void
    {
        $ctx = $this->seed();
        $authority = $this->customer($ctx['ws'], 'Landratsamt', 'DE', null)->setLeitwegId('08111-ABC123-45');
        $this->em->flush();
        $doc = $this->invoice($ctx, [['name' => 'Wartung', 'quantity' => '1', 'unitPriceNet' => '100', 'taxCode' => 'DE-19']], [
            'customer' => '/v1/customers/' . $authority->getId()->toRfc4122(),
        ]);
        $this->action($ctx, $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $channel = (new \App\Entity\Channel())->setName('Buchhaltung')->setAdapterCode('email_imap')->setIsShared(true)
            ->setCapabilities([\App\Entity\Enum\ChannelCapability::Inbound->value, \App\Entity\Enum\ChannelCapability::Outbound->value])
            ->setAddress('rechnung@example.test');
        $channel->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($channel);
        $this->em->flush();
        $this->apiRequest('POST', $doc . '/email', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'channel' => '/v1/channels/' . $channel->getId()->toRfc4122(),
            'to' => 'poststelle@mailtest.wappler.systems',
            'subject' => 'Rechnung',
            'body' => 'Anbei.',
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(202, $this->responseStatus(), $this->rawBody());
        $message = $this->em->find(\App\Entity\OutboundMessage::class, basename($this->jsonBody()['outboundMessage']));
        self::assertSame(['application/pdf', 'application/xml'], array_column($message->getAttachments(), 'mimeType'));

        $document = $this->reload($doc);
        self::getContainer()->get('file_storage.filesystem')->write((string) $document->getEinvoicePath(), '<x/>');
        $this->apiGet($doc . '/xrechnung', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(500, $this->responseStatus());
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, admin: User, customer: Customer} */
    private function seed(bool $einvoice = true, bool $phone = true): array
    {
        $ws = $this->makeWorkspace('einv' . bin2hex(random_bytes(3)));
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $admin->setPreferredLanguage('de')->setFirstName('Admin')->setLastName('Person');
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::EInvoice] as $code) {
            $m = (new WorkspaceModule())->setCode($code)->setEnabled($code === WorkspaceModuleCode::Sales || $einvoice);
            $m->setWorkspace($ws);
            $this->em->persist($m);
        }
        $p = (new CompanyProfile())
            ->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678')->setVatId('DE123456789')->setIban('DE89370400440532013000')->setBic('COBADEFFXXX')
            ->setEmail('buchhaltung@muster.example')->setPhone($phone ? '+49 6151 123456' : null)
            ->setRegisterEntry('Amtsgericht Darmstadt HRB 12345')->setManagingDirectors('Erika Muster');
        $p->setWorkspace($ws);
        $this->em->persist($p);
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'customer' => $this->customer($ws, 'Kunde GmbH', 'DE', null)];
    }

    private function customer(Workspace $ws, string $name, string $country, ?string $vatId): Customer
    {
        $ws = $this->managed($ws);
        $term = $this->em->getRepository(PaymentTerm::class)->findOneBy(['workspace' => $ws, 'code' => 'T14']);
        if ($term === null) {
            $term = (new PaymentTerm())->setCode('T14')->setName('14 Tage netto')->setNetDays(14)->setPrintText('Zahlbar innerhalb von 14 Tagen ohne Abzug.');
            $term->setWorkspace($ws);
            $this->em->persist($term);
        }
        $c = $this->makeCustomer($ws, $name, true)->setCountry($country)->setAddressLine1('Hauptstraße 1')->setZip('10115')->setCity('Berlin')
            ->setVatId($vatId)->setPaymentTerm($term)->setEmail('kunde@example.test');
        $this->em->flush();

        return $c;
    }

    /**
     * @param list<array<string, string>> $lines
     * @param array<string, mixed>        $extra
     */
    private function invoice(array $ctx, array $lines, array $extra = []): string
    {
        $doc = $this->createDocument($ctx, 'invoice', $extra);
        self::assertNotSame('', $doc, $this->rawBody());
        foreach ($lines as $line) {
            $this->addLine($ctx, $doc, $line);
        }

        return $doc;
    }

    /** @param array<string, mixed> $extra */
    private function createDocument(array $ctx, string $type, array $extra = []): string
    {
        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(array_replace([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => '/v1/customers/' . $ctx['customer']->getId()->toRfc4122(),
        ], $extra), \JSON_THROW_ON_ERROR));

        return $this->responseStatus() === 201 ? $this->jsonBody()['@id'] : '';
    }

    /** @param array<string, string> $line */
    private function addLine(array $ctx, string $docIri, array $line): void
    {
        $tax = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => $line['taxCode']]);
        self::assertNotNull($tax, $line['taxCode']);
        $line['taxCode'] = '/v1/tax_codes/' . $tax->getId()->toRfc4122();
        $this->apiRequest('POST', '/v1/business_document_lines', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['document' => $docIri] + $line, \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    private function action(array $ctx, string $docIri, string $action): void
    {
        $this->apiRequest('POST', $docIri . '/' . $action, $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function xml(array $ctx, string $docIri, string $dumpName): string
    {
        $this->apiGet($docIri . '/xrechnung', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $xml = (string) $this->client->getResponse()->getContent();
        $dir = getenv('EINVOICE_DUMP_DIR');
        if (\is_string($dir) && $dir !== '') {
            @mkdir($dir, 0o777, true);
            file_put_contents($dir . '/' . $dumpName . '.xml', $xml);
        }

        return $xml;
    }

    private function reload(string $iri): BusinessDocument
    {
        $this->em->clear();

        return $this->em->find(BusinessDocument::class, basename($iri));
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
