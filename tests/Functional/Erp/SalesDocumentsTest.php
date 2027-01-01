<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\BusinessDocumentStatus;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\PaymentTerm;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Erp\Sales\BusinessDocumentHasher;
use App\Tests\Support\FakePdfRenderer;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E1 — sales documents: drafting, totals, posting (GoBD), the document
 * chain with open quantities, cancelling, tax suggestions, access.
 */
final class SalesDocumentsTest extends WebTestCase
{
    use TenantFixtureTrait;

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    public function testDraftTotalsAndDefaultsFromTheCustomer(): void
    {
        $ctx = $this->seed();
        $doc = $this->createDocument($ctx['member'], $ctx, 'quote');
        $this->addLine($ctx['member'], $doc, ['name' => 'Regentonne', 'quantity' => '3', 'unitPriceNet' => '19.99', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $this->addLine($ctx['member'], $doc, ['lineType' => 'text', 'name' => 'Zubehör', 'position' => 1]);
        $this->addLine($ctx['member'], $doc, ['name' => 'Deckel', 'quantity' => '1', 'unitPriceNet' => '10', 'discountPercent' => '10', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19'), 'position' => 2]);

        $this->apiGet($doc, $this->jwt($ctx['member']));
        $body = $this->jsonBody();
        self::assertSame('draft', $body['status']);
        self::assertNull($body['number']);
        self::assertSame('EUR', $body['currency']);
        self::assertSame('Kunde GmbH', $body['customerName']);
        self::assertSame('Hauptstraße 1', $body['billingAddress']['addressLine1'], 'address taken from the customer');
        // 3 × 19.99 = 59.97; 10 − 10 % = 9.00; net 68.97; 19 % once on the sum = 13.10 (13.1043)
        self::assertSame([6897, 1310, 8207], [$body['netMinor'], $body['taxMinor'], $body['grossMinor']]);
        self::assertEquals([['category' => 'standard', 'ratePercent' => '19.00', 'netMinor' => 6897, 'taxMinor' => 1310]], $body['taxBreakdown']);
        self::assertIsString($body['paymentTerm'] ?? null, 'payment term taken from the customer');
    }

    public function testPostingNumbersAndFreezesTheDocument(): void
    {
        $ctx = $this->seed();
        $doc = $this->quoteWithLine($ctx);
        $lineIri = $this->firstLineIri($ctx, $doc);

        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertMatchesRegularExpression('/^AN-\d{4}-00001$/', $this->jsonBody()['number']);

        $entity = $this->reload($doc);
        self::assertSame(BusinessDocumentStatus::Posted, $entity->getStatus());
        self::assertSame(self::getContainer()->get(BusinessDocumentHasher::class)->hash($entity), $entity->getContentHash(), 'hash matches the stored content');
        self::assertSame('Muster GmbH', $entity->getSellerSnapshot()['legalName']);

        $this->apiPatch($doc, $this->jwt($ctx['admin']), ['subject' => 'geändert']);
        self::assertSame(409, $this->responseStatus(), 'document frozen');
        $this->apiPatch($lineIri, $this->jwt($ctx['admin']), ['quantity' => '5']);
        self::assertSame(409, $this->responseStatus(), 'line frozen');
        $this->addLine($ctx['admin'], $doc, ['name' => 'Nachtrag', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        self::assertSame(409, $this->responseStatus(), 'no new lines');
        $this->apiRequest('DELETE', $lineIri, $this->jwt($ctx['admin']));
        self::assertSame(409, $this->responseStatus());
        $this->apiRequest('DELETE', $doc, $this->jwt($ctx['admin']));
        self::assertSame(409, $this->responseStatus(), 'posted documents are never deleted');

        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(409, $this->responseStatus());
    }

    public function testPostingNeedsCompanyProfileItemsAndOwnCountryCodes(): void
    {
        $ctx = $this->seed(withProfile: false);
        $doc = $this->quoteWithLine($ctx);
        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('Firmenprofil', $this->jsonBody()['detail'], 'message in the user\'s language');

        $this->profile($ctx['ws']);
        $empty = $this->createDocument($ctx['admin'], $ctx, 'quote');
        $this->action($ctx['admin'], $empty, 'post');
        self::assertSame(422, $this->responseStatus(), 'no item lines');

        $foreign = $this->createDocument($ctx['admin'], $ctx, 'quote');
        $this->addLine($ctx['admin'], $foreign, ['name' => 'X', 'unitPriceNet' => '1', 'taxCode' => $this->taxIri($ctx['ws'], 'AT-20')]);
        $this->action($ctx['admin'], $foreign, 'post');
        self::assertSame(422, $this->responseStatus(), 'AT code on a German seller\'s document');
        self::assertStringContainsString('AT-20', $this->jsonBody()['detail']);
    }

    public function testInvoiceDueDateAndAddressRule(): void
    {
        $ctx = $this->seed();
        $invoice = $this->createDocument($ctx['admin'], $ctx, 'invoice', ['documentDate' => '2027-01-10']);
        $this->addLine($ctx['admin'], $invoice, ['name' => 'Beratung', 'quantity' => '2', 'unit' => 'HUR', 'unitPriceNet' => '95', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $this->action($ctx['admin'], $invoice, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('2027-01-24', $this->reload($invoice)->getDueDate()?->format('Y-m-d'), '14 days net from the payment term');

        $noAddress = $this->createDocument($ctx['admin'], $ctx, 'invoice', ['billingAddress' => ['recipient' => 'Kunde', 'country' => 'DE']]);
        $this->addLine($ctx['admin'], $noAddress, ['name' => 'X', 'unitPriceNet' => '1', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $this->action($ctx['admin'], $noAddress, 'post');
        self::assertSame(422, $this->responseStatus());
    }

    public function testChainTakesOverOnlyOpenQuantities(): void
    {
        $ctx = $this->seed();
        $quote = $this->quoteWithLine($ctx, quantity: '3');
        $this->action($ctx['admin'], $quote, 'post');

        $order = $this->convert($ctx['admin'], $quote, 'order');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->action($ctx['admin'], $order, 'post');

        $invoice = $this->convert($ctx['member'], $order, 'invoice');
        self::assertSame(201, $this->responseStatus());
        $invoiceLine = $this->reload($invoice)->getLines()->first();
        self::assertSame('3.0000', $invoiceLine->getQuantity());
        self::assertNotNull($invoiceLine->getSourceLine());

        $this->convert($ctx['member'], $order, 'invoice');
        self::assertSame(409, $this->responseStatus(), 'the draft already takes everything');

        // Invoice only 1 of 3, post it; the next invoice gets the remaining 2.
        $this->apiPatch('/v1/business_document_lines/' . $invoiceLine->getId()->toRfc4122(), $this->jwt($ctx['member']), ['quantity' => '1']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->action($ctx['admin'], $invoice, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $second = $this->convert($ctx['member'], $order, 'invoice');
        self::assertSame(201, $this->responseStatus());
        self::assertSame('2.0000', $this->reload($second)->getLines()->first()->getQuantity());

        // Deleting that draft frees the quantity again.
        $this->apiRequest('DELETE', $second, $this->jwt($ctx['member']));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        $this->convert($ctx['member'], $order, 'invoice');
        self::assertSame(201, $this->responseStatus());

        $this->convert($ctx['member'], $quote, 'credit_note');
        self::assertSame(422, $this->responseStatus(), 'quote → credit note is not a transition');
        $draft = $this->createDocument($ctx['member'], $ctx, 'order');
        $this->convert($ctx['member'], $draft, 'invoice');
        self::assertSame(409, $this->responseStatus(), 'drafts are not converted');
    }

    public function testCancellingAnInvoicePostsAMirroredCancellation(): void
    {
        $ctx = $this->seed();
        $invoice = $this->createDocument($ctx['admin'], $ctx, 'invoice');
        $this->addLine($ctx['admin'], $invoice, ['name' => 'Beratung', 'quantity' => '2', 'unitPriceNet' => '100', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $this->action($ctx['admin'], $invoice, 'post');

        // The rate changes after posting; the cancellation must still mirror 19 %.
        $code = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => 'DE-19']);
        $code->setRatePercent('16.00');
        $this->em->flush();

        // Someone other than the last editor cancels: the audit fields may still move.
        $this->action($ctx['owner'], $invoice, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertSame('cancelled', $body['document']['status']);
        self::assertMatchesRegularExpression('/^ST-\d{4}-00001$/', $body['cancellation']['number']);
        self::assertSame(-23800, $body['cancellation']['grossMinor']);

        $storno = $this->em->find(BusinessDocument::class, $body['cancellation']['id']);
        self::assertSame($this->reload($invoice)->getId()->toRfc4122(), $storno->getCorrects()?->getId()->toRfc4122());
        self::assertSame('-2.0000', $storno->getLines()->first()->getQuantity());
        self::assertSame('19.00', $storno->getLines()->first()->getTaxRatePercent());

        $this->action($ctx['admin'], $invoice, 'cancel');
        self::assertSame(409, $this->responseStatus(), 'already cancelled');
        $this->action($ctx['admin'], $body['cancellation']['@id'], 'cancel');
        self::assertSame(409, $this->responseStatus(), 'a cancellation is final');
    }

    public function testOrderWithPostedInvoiceCannotBeCancelled(): void
    {
        $ctx = $this->seed();
        $order = $this->createDocument($ctx['admin'], $ctx, 'order');
        $this->addLine($ctx['admin'], $order, ['name' => 'X', 'unitPriceNet' => '10', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $this->action($ctx['admin'], $order, 'post');
        $invoice = $this->convert($ctx['admin'], $order, 'invoice');
        $this->action($ctx['admin'], $invoice, 'post');

        $this->action($ctx['admin'], $order, 'cancel');
        self::assertSame(409, $this->responseStatus());
        $this->action($ctx['admin'], $invoice, 'cancel');
        self::assertSame(200, $this->responseStatus());
        $this->action($ctx['admin'], $order, 'cancel');
        self::assertSame(200, $this->responseStatus(), 'after the invoice is cancelled');
        self::assertNull($this->jsonBody()['cancellation'], 'an order is only marked');
    }

    public function testTaxSuggestionsFollowTheCustomer(): void
    {
        $ctx = $this->seed();
        $domestic = $this->createDocument($ctx['admin'], $ctx, 'quote');
        $this->apiGet($domestic . '/tax_suggestions', $this->jwt($ctx['admin']));
        self::assertSame('domestic', $this->jsonBody()['treatment']);
        self::assertSame($this->taxIri($ctx['ws'], 'DE-19'), $this->jsonBody()['taxCodes'][0]);
        self::assertSame(['order', 'invoice'], $this->jsonBody()['convertInto']);

        $at = $this->customer($ctx['ws'], 'Wien GmbH', 'AT', 'ATU13585627');
        $eu = $this->createDocument($ctx['admin'], $ctx, 'quote', ['customer' => '/v1/customers/' . $at->getId()->toRfc4122()]);
        $this->apiGet($eu . '/tax_suggestions', $this->jwt($ctx['admin']));
        self::assertSame('eu_business', $this->jsonBody()['treatment']);
        self::assertSame([$this->taxIri($ctx['ws'], 'DE-IGL'), $this->taxIri($ctx['ws'], 'DE-RC')], $this->jsonBody()['taxCodes']);

        $ch = $this->customer($ctx['ws'], 'Zürich AG', 'CH', null);
        $export = $this->createDocument($ctx['admin'], $ctx, 'quote', ['customer' => '/v1/customers/' . $ch->getId()->toRfc4122()]);
        $this->apiGet($export . '/tax_suggestions', $this->jwt($ctx['admin']));
        self::assertSame('export', $this->jsonBody()['treatment']);
        self::assertSame([$this->taxIri($ctx['ws'], 'DE-EXPORT')], $this->jsonBody()['taxCodes']);
    }

    public function testAccessAndTenantBoundaries(): void
    {
        $ctx = $this->seed();
        $doc = $this->quoteWithLine($ctx);

        $this->action($ctx['member'], $doc, 'post');
        self::assertSame(403, $this->responseStatus(), 'members draft, they do not post');

        $guest = $this->makeUser('guest-' . uniqid() . '@example.test');
        $this->makeMember($guest, $this->managed($ctx['ws']), WorkspaceMemberRole::Guest);
        $this->em->flush();
        $this->createDocument($guest, $ctx, 'quote');
        self::assertSame(403, $this->responseStatus());

        $other = $this->seed();
        $this->apiGet($doc, $this->jwt($other['owner']));
        self::assertSame(404, $this->responseStatus());
        $this->action($other['owner'], $doc, 'post');
        self::assertSame(404, $this->responseStatus());
        $this->apiGet($doc . '/pdf', $this->jwt($other['owner']));
        self::assertSame(404, $this->responseStatus());

        // Foreign references are refused.
        $this->createDocument($ctx['admin'], $ctx, 'quote', ['customer' => '/v1/customers/' . $other['customer']->getId()->toRfc4122()]);
        self::assertContains($this->responseStatus(), [400, 422], 'a foreign customer is invisible or refused');
        $this->addLine($ctx['admin'], $doc, ['name' => 'X', 'unitPriceNet' => '1', 'taxCode' => $this->taxIri($other['ws'], 'DE-19')]);
        self::assertContains($this->responseStatus(), [400, 422], 'a foreign tax code is invisible or refused');

        // Module off: the documents disappear.
        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::Sales]);
        $this->em->remove($module);
        $this->em->flush();
        $this->apiGet($doc, $this->jwt($ctx['owner']));
        self::assertSame(404, $this->responseStatus());
        $this->action($ctx['owner'], $doc, 'post');
        self::assertSame(404, $this->responseStatus());
    }

    public function testMemberOfTwoWorkspacesCannotMixThem(): void
    {
        $a = $this->seed();
        $b = $this->seed();
        // The admin of A is also owner of B: both customers and tax codes are visible to them.
        $this->makeMember($this->managed($a['admin']), $this->managed($b['ws']), WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->createDocument($a['admin'], $a, 'quote', ['customer' => '/v1/customers/' . $b['customer']->getId()->toRfc4122()]);
        self::assertSame(422, $this->responseStatus(), 'customer of B on a document of A');

        $doc = $this->createDocument($a['admin'], $a, 'quote');
        $this->addLine($a['admin'], $doc, ['name' => 'X', 'unitPriceNet' => '1', 'taxCode' => $this->taxIri($b['ws'], 'DE-19')]);
        self::assertSame(422, $this->responseStatus(), 'tax code of B on a line of A');
    }

    public function testPostingArchivesThePdfAndServesItUnchanged(): void
    {
        $ctx = $this->seed();
        $invoice = $this->createDocument($ctx['admin'], $ctx, 'invoice');
        $this->addLine($ctx['admin'], $invoice, ['name' => 'Beratung', 'quantity' => '2', 'unitPriceNet' => '100', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $this->action($ctx['admin'], $invoice, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $doc = $this->reload($invoice);
        self::assertNotNull($doc->getPdfPath(), 'archived at posting');
        $checksum = $doc->getPdfChecksum();
        $fake = self::getContainer()->get(FakePdfRenderer::class);
        $calls = $fake->calls;

        $this->apiGet($invoice . '/pdf', $this->jwt($ctx['member']));
        self::assertSame(200, $this->responseStatus());
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString($doc->getNumber() . '.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $first = $this->rawBody();
        self::assertSame($checksum, hash('sha256', $first));
        self::assertSame($calls, $fake->calls, 'served from the archive, not rendered again');

        // The seller renames itself: the archived invoice stays as it was.
        $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $this->managed($ctx['ws'])]);
        $profile->setLegalName('Umbenannt GmbH');
        $this->em->flush();
        $this->apiGet($invoice . '/pdf', $this->jwt($ctx['member']));
        self::assertSame($first, $this->rawBody());
        self::assertStringContainsString('Muster GmbH', $fake->lastHtml);

        // A second archive is refused below the API.
        $doc = $this->reload($invoice);
        $doc->archivePdf('elsewhere.pdf', str_repeat('0', 64));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        $this->em->flush();
    }

    public function testAlteredArchiveIsReportedNotServed(): void
    {
        $ctx = $this->seed();
        $doc = $this->quoteWithLine($ctx);
        $this->action($ctx['admin'], $doc, 'post');
        $storage = self::getContainer()->get('file_storage.filesystem');
        $storage->write($this->reload($doc)->getPdfPath(), "%PDF-1.7\nforged\n");

        $this->apiGet($doc . '/pdf', $this->jwt($ctx['admin']));
        self::assertSame(500, $this->responseStatus());
        self::assertStringContainsString('verändert', $this->jsonBody()['detail']);
    }

    public function testDraftPreviewIsRenderedLiveAndNeverArchived(): void
    {
        $ctx = $this->seed();
        $doc = $this->quoteWithLine($ctx);
        // An English-speaking member downloads it: the document stays German.
        $this->managed($ctx['member'])->setPreferredLanguage('en');
        $this->em->flush();
        $this->apiGet($doc . '/pdf', $this->jwt($ctx['member']));
        self::assertSame(200, $this->responseStatus());
        self::assertNull($this->reload($doc)->getPdfPath());
        $html = self::getContainer()->get(FakePdfRenderer::class)->lastHtml;
        self::assertStringContainsString('class="watermark">Entwurf', $html);
        self::assertStringContainsString('119,00', $html, 'gross formatted in German');
        self::assertStringContainsString('Steuernummer 007/123/45678', (string) self::getContainer()->get(FakePdfRenderer::class)->lastFooter, 'seller details in the footer on every page');
        self::assertStringContainsString('Entwurf-quote.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testPdfPrintsTheMandatoryTaxNotes(): void
    {
        $ctx = $this->seed();
        $at = $this->customer($ctx['ws'], 'Wien GmbH', 'AT', 'ATU13585627');
        $doc = $this->createDocument($ctx['admin'], $ctx, 'invoice', ['customer' => '/v1/customers/' . $at->getId()->toRfc4122()]);
        $this->addLine($ctx['admin'], $doc, ['name' => 'Tonne', 'unitPriceNet' => '50', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-IGL')]);
        $pdf = self::getContainer()->get(\App\Erp\Sales\BusinessDocumentPdf::class);
        $html = $pdf->html($this->reload($doc));
        self::assertStringContainsString('Steuerfreie innergemeinschaftliche Lieferung.', $html);
        self::assertStringContainsString('ATU13585627', $html, 'the customer\'s VAT id is required next to the exemption');
        self::assertStringContainsString('ÖSTERREICH', $html, 'country line for a foreign address');

        $delivery = $this->createDocument($ctx['admin'], $ctx, 'delivery_note');
        $this->addLine($ctx['admin'], $delivery, ['name' => 'Tonne', 'unitPriceNet' => '50', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        $html = $pdf->html($this->reload($delivery));
        self::assertStringNotContainsString('50,00', $html, 'a delivery note shows no prices');
        self::assertStringNotContainsString('DEUTSCHLAND', $html, 'no country line at home');
    }

    public function testPostingSucceedsWhileThePdfServiceIsDown(): void
    {
        $ctx = $this->seed();
        $doc = $this->quoteWithLine($ctx);
        $fake = self::getContainer()->get(FakePdfRenderer::class);
        $fake->unavailable = true;
        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNull($this->reload($doc)->getPdfPath());

        $this->apiGet($doc . '/pdf', $this->jwt($ctx['admin']));
        self::assertSame(503, $this->responseStatus());
        self::assertStringContainsString('lassen sich gerade nicht erstellen', $this->rawBody(), 'still in the user\'s language after the German-only PDF attempt');

        // Renamed in between: the late archive still prints the seller as posted.
        $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $this->managed($ctx['ws'])]);
        $profile->setLegalName('Umbenannt GmbH');
        $this->em->flush();

        $fake->unavailable = false;
        $this->apiGet($doc . '/pdf', $this->jwt($ctx['member']));
        self::assertSame(200, $this->responseStatus(), 'a member\'s first download archives it');
        self::assertNotNull($this->reload($doc)->getPdfPath());
        self::assertStringContainsString('Muster GmbH', $fake->lastHtml);
        self::assertStringNotContainsString('Umbenannt', $fake->lastHtml);
    }

    public function testSendingAPostedInvoiceQueuesTheArchivedPdf(): void
    {
        $ctx = $this->seed();
        $shared = $this->mailbox($ctx['ws'], true, null, 'Buchhaltung');
        $ownOfMember = $this->mailbox($ctx['ws'], false, $ctx['member'], 'Mein Postfach');
        $ownOfAdmin = $this->mailbox($ctx['ws'], false, $ctx['admin'], 'Admin privat');
        $other = $this->seed();
        $foreign = $this->mailbox($other['ws'], true, null, 'Fremd');
        $invoice = $this->convert($ctx['admin'], $this->postedQuote($ctx), 'invoice');
        $this->action($ctx['admin'], $invoice, 'post');

        // Drafts of the dialog: customer address, German text, only allowed mailboxes.
        $this->apiGet($invoice . '/email', $this->jwt($ctx['member']));
        self::assertSame(403, $this->responseStatus(), 'sending needs sales_document.post');
        $this->apiGet($invoice . '/email', $this->jwt($ctx['admin']));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $draft = $this->jsonBody();
        self::assertSame('kunde@example.test', $draft['to']);
        self::assertMatchesRegularExpression('/^Rechnung RE-\d{4}-\d{5} – Muster GmbH$/', $draft['subject']);
        self::assertStringEndsWith("Muster GmbH", $draft['body'], 'signed with the company');
        self::assertStringContainsString('zahlbar bis', $draft['body']);
        self::assertStringContainsString('119,00', $draft['body']);
        self::assertSame(['Admin privat', 'Buchhaltung'], array_column($draft['channels'], 'name'), 'shared + own personal, never a colleague\'s personal mailbox');

        $send = fn (array $payload) => $this->apiRequest('POST', $invoice . '/email', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode(array_merge([
            'channel' => '/v1/channels/' . $shared->getId()->toRfc4122(),
            'to' => 'kunde@example.test', 'cc' => [], 'subject' => 'Rechnung', 'body' => 'Anbei.',
        ], $payload)));

        foreach ([
            ['channel' => '/v1/channels/' . $foreign->getId()->toRfc4122()],
            ['channel' => '/v1/channels/' . $ownOfMember->getId()->toRfc4122()],
            ['channel' => '/v1/channels/' . $ownOfAdmin->getId()->toRfc4122() . 'x'],
            ['channel' => null],
            ['to' => 'kein-mail'],
            ['cc' => ['ok@example.test', "evil@example.test\r\nBcc: x@example.test"]],
            ['subject' => '  '],
            ['subject' => "Rechnung\r\nBcc: x@example.test"],
            ['body' => ''],
        ] as $bad) {
            $this->client->enableProfiler();
            $send($bad);
            self::assertSame(422, $this->responseStatus(), json_encode($bad) . ' ' . $this->rawBody());
            self::assertSame(0, $this->queuedSends(), 'nothing queued for a refused mail');
        }

        $this->client->enableProfiler();
        $send(['cc' => ['chef@example.test', 'kunde@example.test', '']]);
        self::assertSame(202, $this->responseStatus(), $this->rawBody());
        self::assertSame(1, $this->queuedSends(), 'handed to the async sender');
        $messageIri = $this->jsonBody()['outboundMessage'];
        $doc = $this->reload($invoice);
        self::assertNotNull($doc->getSentAt());
        $this->em->clear();
        $message = $this->em->find(\App\Entity\OutboundMessage::class, \Symfony\Component\Uid\Uuid::fromString(basename($messageIri)));
        self::assertSame('kunde@example.test', $message->getRecipientRaw());
        self::assertEquals([['address' => 'chef@example.test', 'kind' => 'cc']], $message->getAdditionalRecipients(), 'duplicate and empty cc dropped');
        self::assertSame($shared->getId()->toRfc4122(), $message->getChannel()->getId()->toRfc4122());
        $attachment = $message->getAttachments()[0];
        self::assertSame($doc->getPdfPath(), $attachment['storedAt'], 'the archived PDF, no copy');
        self::assertSame($doc->getNumber() . '.pdf', $attachment['filename']);
    }

    public function testDraftsAreNotSent(): void
    {
        $ctx = $this->seed();
        $shared = $this->mailbox($ctx['ws'], true, null, 'Buchhaltung');
        $doc = $this->quoteWithLine($ctx);
        $this->apiRequest('POST', $doc . '/email', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'channel' => '/v1/channels/' . $shared->getId()->toRfc4122(), 'to' => 'kunde@example.test', 'subject' => 'A', 'body' => 'B',
        ]));
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('Buche den Beleg', $this->rawBody());
        self::assertNull($this->reload($doc)->getSentAt());
        self::assertSame(0, self::getContainer()->get(FakePdfRenderer::class)->calls, 'no PDF rendered for a refused send');
    }

    public function testInvoiceCarriesATransferQrCodeUnlessPaidInAdvance(): void
    {
        $ctx = $this->seed();
        $fake = self::getContainer()->get(FakePdfRenderer::class);

        $open = $this->convert($ctx['admin'], $this->postedQuote($ctx), 'invoice');
        $this->action($ctx['admin'], $open, 'post');
        $this->apiGet($open . '/pdf', $this->jwt($ctx['admin']));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('<svg', $fake->lastHtml);
        self::assertStringContainsString('DE89 3704 0044 0532 0130 00', $fake->lastHtml);
        self::assertStringContainsString('Fällig am', $fake->lastHtml);
        self::assertNull($fake->lastAppendix, 'a German account gets the EPC code, not the Swiss QR-bill');

        // Quote: no QR code even with a company IBAN.
        $this->apiGet($this->quoteWithLine($ctx) . '/pdf', $this->jwt($ctx['admin']));
        self::assertStringNotContainsString('<svg', $fake->lastHtml);

        $paid = $this->convert($ctx['admin'], $this->postedQuote($ctx), 'invoice');
        $this->apiPatch($paid, $this->jwt($ctx['admin']), ['prepaidAt' => (new \DateTimeImmutable('yesterday'))->format('Y-m-d'), 'prepaidVia' => 'PayPal']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->action($ctx['admin'], $paid, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $this->apiGet($paid . '/pdf', $this->jwt($ctx['admin']));
        self::assertStringNotContainsString('<svg', $fake->lastHtml, 'no transfer code for a paid invoice');
        self::assertStringContainsString('per PayPal. Bitte nicht erneut überweisen.', $fake->lastHtml);
        self::assertStringNotContainsString('Fällig am', $fake->lastHtml);
        self::assertStringNotContainsString('14 Tage netto', $fake->lastHtml, 'no payment term next to "already paid"');
        $hasher = self::getContainer()->get(BusinessDocumentHasher::class);
        $entity = $this->reload($paid);
        self::assertSame($hasher->hash($entity), $entity->getContentHash());
        $entity->setPrepaidVia('bar');
        self::assertNotSame($hasher->hash($entity), $entity->getContentHash(), 'advance payment is part of the posted content');
        $this->em->clear();

        $this->apiPatch($paid, $this->jwt($ctx['admin']), ['prepaidVia' => 'bar']);
        self::assertSame(409, $this->responseStatus(), 'frozen after posting');
    }

    public function testSwissAccountGetsTheQrBillAsLastPage(): void
    {
        $ctx = $this->seed();
        $fake = self::getContainer()->get(FakePdfRenderer::class);
        $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $this->managed($ctx['ws'])]);
        // A German company with a Swiss account: the bill depends on the account, not the seat.
        $profile->setIban('CH93 0076 2011 6238 5295 7');
        $this->em->flush();

        $quote = $this->quoteWithLine($ctx);
        $this->action($ctx['admin'], $quote, 'post');
        self::assertSame(200, $this->responseStatus(), 'quote: ' . $this->rawBody());
        $invoice = $this->convert($ctx['admin'], $quote, 'invoice');
        $this->action($ctx['admin'], $invoice, 'post');
        self::assertSame(200, $this->responseStatus(), $invoice . ' ' . $this->rawBody());
        $number = (string) $this->reload($invoice)->getNumber();
        $this->apiGet($invoice . '/pdf', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        self::assertNotNull($fake->lastAppendix, 'the QR-bill is rendered as its own page');
        self::assertStringContainsString('Zahlteil', $fake->lastAppendix);
        self::assertStringContainsString('Empfangsschein', $fake->lastAppendix);
        self::assertStringContainsString('CH93 0076 2011 6238 5295 7', $fake->lastAppendix);
        // Ordinary IBAN → ISO 11649 creditor reference from the invoice number, printed in blocks of four.
        $reference = \App\Erp\Pdf\SwissQrBill::creditorReference($number);
        self::assertNotNull($reference);
        self::assertStringContainsString(trim(chunk_split($reference, 4, ' ')), $fake->lastAppendix);
        self::assertStringContainsString('<svg', $fake->lastAppendix);
        self::assertStringContainsString('QR-Zahlteil auf der letzten Seite', $fake->lastHtml);
        self::assertStringNotContainsString('<svg', $fake->lastHtml, 'no EPC code next to the QR-bill');

        $paid = $this->convert($ctx['admin'], $this->postedQuote($ctx), 'invoice');
        $this->apiPatch($paid, $this->jwt($this->managed($ctx['admin'])), ['prepaidAt' => (new \DateTimeImmutable('yesterday'))->format('Y-m-d')]);
        $this->action($ctx['admin'], $paid, 'post');
        $this->apiGet($paid . '/pdf', $this->jwt($this->managed($ctx['admin'])));
        self::assertNull($fake->lastAppendix, 'no payment part for a paid invoice');
    }

    public function testAdvancePaymentRules(): void
    {
        $ctx = $this->seed();
        $cases = [
            ['quote', ['prepaidAt' => '2026-12-01'], 'Nur Rechnungen'],
            ['invoice', ['prepaidAt' => (new \DateTimeImmutable('+3 days'))->format('Y-m-d')], 'nicht nach dem Belegdatum'],
            ['invoice', ['prepaidVia' => 'PayPal'], 'Datum der Vorauszahlung'],
        ];
        foreach ($cases as [$type, $fields, $message]) {
            $doc = $type === 'quote' ? $this->quoteWithLine($ctx) : $this->convert($ctx['admin'], $this->postedQuote($ctx), 'invoice');
            $this->apiPatch($doc, $this->jwt($ctx['admin']), $fields);
            self::assertSame(200, $this->responseStatus(), $this->rawBody());
            $this->action($ctx['admin'], $doc, 'post');
            self::assertSame(422, $this->responseStatus(), json_encode($fields));
            self::assertStringContainsString($message, $this->rawBody());
        }
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, owner: User, admin: User, member: User, customer: Customer} */
    private function seed(bool $withProfile = true): array
    {
        $ws = $this->makeWorkspace('erp' . bin2hex(random_bytes(3)));
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        foreach ([$owner, $admin, $member] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();
        $module = (new WorkspaceModule())->setCode(WorkspaceModuleCode::Sales);
        $module->setWorkspace($ws);
        $this->em->persist($module);
        $this->em->flush();
        if ($withProfile) {
            $this->profile($ws);
        }
        $customer = $this->customer($ws, 'Kunde GmbH', 'DE', null);

        return ['ws' => $ws, 'owner' => $owner, 'admin' => $admin, 'member' => $member, 'customer' => $customer];
    }

    private function profile(Workspace $ws): void
    {
        $p = (new CompanyProfile())
            ->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678')->setIban('DE89370400440532013000');
        $p->setWorkspace($this->managed($ws));
        $this->em->persist($p);
        $this->em->flush();
    }

    private function customer(Workspace $ws, string $name, string $country, ?string $vatId): Customer
    {
        $ws = $this->managed($ws);
        $term = $this->em->getRepository(PaymentTerm::class)->findOneBy(['workspace' => $ws, 'code' => 'T14']);
        if ($term === null) {
            $term = (new PaymentTerm())->setCode('T14')->setName('14 Tage netto')->setNetDays(14);
            $term->setWorkspace($ws);
            $this->em->persist($term);
        }
        $c = $this->makeCustomer($ws, $name)->setCountry($country)->setAddressLine1('Hauptstraße 1')->setZip('10115')->setCity('Berlin')->setVatId($vatId)->setPaymentTerm($term)->setEmail('kunde@example.test');
        $this->em->flush();

        return $c;
    }

    /** @param array<string, mixed> $extra */
    private function createDocument(User $user, array $ctx, string $type, array $extra = []): string
    {
        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(array_merge([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => '/v1/customers/' . $ctx['customer']->getId()->toRfc4122(),
        ], $extra), \JSON_THROW_ON_ERROR));

        return $this->responseStatus() === 201 ? $this->jsonBody()['@id'] : '';
    }

    /** @param array<string, mixed> $line */
    private function addLine(User $user, string $docIri, array $line): void
    {
        $this->apiRequest('POST', '/v1/business_document_lines', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['document' => $docIri] + $line, \JSON_THROW_ON_ERROR));
    }

    private function quoteWithLine(array $ctx, string $quantity = '1'): string
    {
        $doc = $this->createDocument($ctx['admin'], $ctx, 'quote');
        $this->addLine($ctx['admin'], $doc, ['name' => 'Regentonne', 'quantity' => $quantity, 'unitPriceNet' => '100', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19')]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        return $doc;
    }

    private function action(User $user, string $docIri, string $action): void
    {
        $this->apiRequest('POST', $docIri . '/' . $action, $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function convert(User $user, string $docIri, string $type): string
    {
        $this->apiRequest('POST', $docIri . '/convert', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], json_encode(['type' => $type], \JSON_THROW_ON_ERROR));

        return $this->responseStatus() === 201 ? $this->jsonBody()['@id'] : '';
    }

    private function firstLineIri(array $ctx, string $docIri): string
    {
        return '/v1/business_document_lines/' . $this->reload($docIri)->getLines()->first()->getId()->toRfc4122();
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
     * @param T $entity
     * @return T
     */
    private function mailbox(Workspace $ws, bool $shared, ?User $owner, string $name): \App\Entity\Channel
    {
        $c = (new \App\Entity\Channel())->setName($name)->setAdapterCode('email_imap')->setIsShared($shared)
            ->setOwnerUser($owner !== null ? $this->managed($owner) : null)
            ->setCapabilities([\App\Entity\Enum\ChannelCapability::Inbound->value, \App\Entity\Enum\ChannelCapability::Outbound->value])
            ->setAddress(strtolower($name) . '@example.test');
        $c->setWorkspace($this->managed($ws));
        $this->em->persist($c);
        $this->em->flush();

        return $c;
    }

    private function postedQuote(array $ctx): string
    {
        $doc = $this->quoteWithLine($ctx);
        $this->action($ctx['admin'], $doc, 'post');

        return $doc;
    }

    /** SendOutboundMessage dispatches of the last request (profiler enabled for it). */
    private function queuedSends(): int
    {
        $messages = $this->client->getProfile()->getCollector('messenger')->getMessages();

        return \count(array_filter(iterator_to_array($messages), static fn ($m) => (string) $m['message']['type'] === \App\Message\SendOutboundMessage::class));
    }

    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }
}
