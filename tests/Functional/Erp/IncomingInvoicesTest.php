<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\Channel;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\Enum\Capability;
use App\Entity\Enum\ChannelCapability;
use App\Entity\Enum\InboundEventState;
use App\Entity\Enum\IncomingInvoiceStatus;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\InboundEvent;
use App\Entity\IncomingInvoice;
use App\Entity\RolePermissionOverride;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Service\Inbound\InboundEventProcessor;
use App\Tests\Support\TenantFixtureTrait;
use horstoeko\zugferd\ZugferdDocumentPdfMerger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * Incoming e-invoices: from mail in a shared mailbox, on demand from a
 * personal one, or uploaded — read, de-duplicated, archived unchanged,
 * matched to the supplier, then approved or rejected.
 */
final class IncomingInvoicesTest extends WebTestCase
{
    use TenantFixtureTrait;

    private const string FIXTURES = __DIR__ . '/../../Erp/EInvoice/fixtures/';

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testMailInASharedMailboxBecomesAnIncomingInvoice(): void
    {
        $ctx = $this->seed();
        $supplier = $this->makeCustomer($this->managed($ctx['ws']), 'Lieferant GmbH', true)->setVatId('DE123456789')->setIsVendor(true);
        $this->em->flush();
        // The same invoice twice (UBL and CII) plus an ordinary attachment.
        $event = $this->mail($ctx, true, [
            ['rechnung.xml', 'application/xml', $this->fixture('01.01a-INVOICE_ubl.xml')],
            ['rechnung-cii.xml', 'text/xml', $this->fixture('01.01a-INVOICE_uncefact.xml')],
            ['foto.pdf', 'application/pdf', "%PDF-1.4\n% no invoice\n%%EOF\n"],
        ]);

        self::getContainer()->get(InboundEventProcessor::class)->process($event, false);
        $this->em->flush();
        self::assertSame(InboundEventState::Processed, $event->getState());

        $rows = $this->em->getRepository(IncomingInvoice::class)->findBy(['workspace' => $this->managed($ctx['ws'])]);
        self::assertCount(1, $rows, 'UBL and CII of one invoice are one incoming invoice');
        $invoice = $rows[0];
        self::assertSame('123456XX', $invoice->getDocumentNumber());
        self::assertSame(33690, $invoice->getGrossMinor());
        self::assertSame('ubl', $invoice->getSyntax());
        self::assertSame('DE123456789', $invoice->getSellerVatId());
        self::assertSame($supplier->getId()->toRfc4122(), $invoice->getSupplier()?->getId()->toRfc4122(), 'matched by VAT ID');
        self::assertSame($event->getId()->toRfc4122(), $invoice->getSourceEvent()?->getId()->toRfc4122());
        self::assertContains('buyer_mismatch', $invoice->getWarnings(), 'the sample is addressed to "[Buyer name]"');
        self::assertSame(hash('sha256', $this->fixture('01.01a-INVOICE_ubl.xml')), $invoice->getOriginalChecksum());

        // Via the API, with the lines and without the storage path.
        $this->apiGet('/v1/incoming_invoices/' . $invoice->getId()->toRfc4122(), $this->token($ctx['member']));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertNotEmpty($body['lines']);
        self::assertArrayNotHasKey('originalPath', $body);
        self::assertArrayNotHasKey('sellerKey', $body);
        self::assertSame('Lieferant GmbH', $body['supplierName'], 'the assigned supplier, not the raw seller name');
    }

    public function testPersonalMailboxOnlyOnDemandAndOnlyForItsOwner(): void
    {
        $ctx = $this->seed();
        $event = $this->mail($ctx, false, [['x.xml', 'application/xml', $this->fixture('01.01a-INVOICE_uncefact.xml')]], $ctx['member']);
        self::getContainer()->get(InboundEventProcessor::class)->process($event, false);
        $this->em->flush();
        self::assertSame(0, $this->invoiceCount($ctx), 'personal mail is never imported by itself');

        $other = $this->makeUser('other-' . uniqid() . '@example.test');
        $this->makeMember($other, $this->managed($ctx['ws']), WorkspaceMemberRole::Member);
        $this->em->flush();
        $this->apiRequest('POST', '/v1/inbound_events/' . $event->getId()->toRfc4122() . '/import_einvoices', $this->token($other), ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(404, $this->responseStatus(), 'a colleague cannot see the personal mailbox');

        $this->apiRequest('POST', '/v1/inbound_events/' . $event->getId()->toRfc4122() . '/import_einvoices', $this->token($ctx['member']), ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertCount(1, $this->jsonBody()['invoices']);
        self::assertSame(1, $this->invoiceCount($ctx));
    }

    public function testUploadDeduplicatesAndRefusesWhatIsNoForeignEInvoice(): void
    {
        $ctx = $this->seed();
        $this->upload($ctx, $ctx['member'], 'r.xml', $this->fixture('01.01a-INVOICE_ubl.xml'));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $id = $this->jsonBody()['id'];
        $this->upload($ctx, $ctx['member'], 'r2.xml', $this->fixture('01.01a-INVOICE_uncefact.xml'));
        self::assertSame(200, $this->responseStatus(), 'already imported');
        self::assertSame($id, $this->jsonBody()['id']);

        // An official XRechnung variant the library knows only by its base profile.
        $this->upload($ctx, $ctx['member'], 'ext.xml', $this->fixture('04.05a-INVOICE_uncefact.xml'));
        self::assertContains($this->responseStatus(), [200, 201], $this->rawBody());

        foreach ([
            ["%PDF-1.4\n%%EOF\n", 'kein.pdf', 'Das PDF enthält keine E-Rechnung.'],
            ['<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>', 'xxe.xml', 'DOCTYPE'],
            ['<html><body>hi</body></html>', 'x.xml', 'keine XRechnung'],
        ] as [$bytes, $name, $message]) {
            $this->upload($ctx, $ctx['member'], $name, $bytes);
            self::assertSame(422, $this->responseStatus(), $name);
            self::assertStringContainsString($message, $this->jsonBody()['detail']);
        }

        // One of our own invoices coming back.
        $profile = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $this->managed($ctx['ws'])]);
        $profile->setVatId('DE 123 456 789');
        $this->em->flush();
        $this->upload($ctx, $ctx['member'], 'own.xml', str_replace('123456XX', 'OTHER-1', $this->fixture('01.01a-INVOICE_uncefact.xml')));
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('eigenen Firma', $this->jsonBody()['detail']);
    }

    public function testZugferdPdfIsArchivedUnchangedAndServedAsDownload(): void
    {
        $ctx = $this->seed();
        $pdf = (new ZugferdDocumentPdfMerger($this->fixture('01.01a-INVOICE_uncefact.xml'), self::minimalPdf()))->generateDocument()->downloadString();
        $this->upload($ctx, $ctx['member'], 'Rechnung 123456XX.pdf', $pdf);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $id = $this->jsonBody()['id'];

        $this->apiGet('/v1/incoming_invoices/' . $id . '/original', $this->token($ctx['member']));
        self::assertSame(200, $this->responseStatus());
        $response = $this->client->getResponse();
        self::assertSame($pdf, $response->getContent());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));

        $invoice = $this->em->find(IncomingInvoice::class, $id);
        self::getContainer()->get('file_storage.filesystem')->write($invoice->getOriginalPath(), 'x');
        $this->apiGet('/v1/incoming_invoices/' . $id . '/original', $this->token($ctx['member']));
        self::assertSame(500, $this->responseStatus());
    }

    public function testApprovalIsSeparateFromCapture(): void
    {
        $ctx = $this->seed();
        $this->upload($ctx, $ctx['member'], 'r.xml', $this->fixture('01.01a-INVOICE_ubl.xml'));
        $iri = '/v1/incoming_invoices/' . $this->jsonBody()['id'];

        $this->apiRequest('POST', $iri . '/approve', $this->token($ctx['member']), ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(403, $this->responseStatus(), 'members capture, admins approve');

        $this->apiRequest('POST', $iri . '/reject', $this->token($ctx['admin']), ['CONTENT_TYPE' => 'application/json'], '{"reason":""}');
        self::assertSame(422, $this->responseStatus());

        $this->apiRequest('POST', $iri . '/approve', $this->token($ctx['admin']), ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('approved', $this->jsonBody()['status']);
        $this->apiGet($iri, $this->token($ctx['member']));
        self::assertSame($ctx['admin']->getFullName(), $this->jsonBody()['decidedByName']);
        $this->apiRequest('POST', $iri . '/reject', $this->token($ctx['admin']), ['CONTENT_TYPE' => 'application/json'], '{"reason":"doppelt"}');
        self::assertSame(409, $this->responseStatus(), 'decided once');

        $this->em->clear();
        $invoice = $this->em->find(IncomingInvoice::class, basename($iri));
        self::assertSame(IncomingInvoiceStatus::Approved, $invoice->getStatus());
        self::assertSame($ctx['admin']->getId()->toRfc4122(), $invoice->getDecidedBy()?->getId()->toRfc4122());
    }

    public function testEditingIsLimitedToSupplierAndNote(): void
    {
        $ctx = $this->seed();
        $this->upload($ctx, $ctx['member'], 'r.xml', $this->fixture('01.01a-INVOICE_ubl.xml'));
        $iri = '/v1/incoming_invoices/' . $this->jsonBody()['id'];
        $foreign = $this->makeCustomer($this->makeWorkspace('other' . bin2hex(random_bytes(3))), 'Fremd');
        $own = $this->makeCustomer($this->managed($ctx['ws']), 'Eigen GmbH', true)->setIsVendor(true);
        $this->em->flush();

        $this->apiPatch($iri, $this->token($ctx['member']), ['supplier' => '/v1/customers/' . $foreign->getId()->toRfc4122()]);
        self::assertContains($this->responseStatus(), [400, 422], 'no supplier of another workspace');
        // Second line of defence behind the IRI resolution: the entity's own check.
        $entity = $this->em->find(IncomingInvoice::class, basename($iri));
        $entity->setSupplier($this->managed($foreign));
        $violations = self::getContainer()->get('validator')->validate($entity);
        self::assertSame('supplier', $violations->count() > 0 ? $violations[0]->getPropertyPath() : null);
        $entity->setSupplier(null);

        $this->apiPatch($iri, $this->token($ctx['member']), ['supplier' => '/v1/customers/' . $own->getId()->toRfc4122(), 'note' => 'Skonto beachten', 'documentNumber' => 'HACKED', 'grossMinor' => 1]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('123456XX', $this->jsonBody()['documentNumber']);
        self::assertSame(33690, $this->jsonBody()['grossMinor']);
        self::assertSame('Skonto beachten', $this->jsonBody()['note']);
    }

    public function testGatedByModuleAndCapability(): void
    {
        $ctx = $this->seed();
        $this->upload($ctx, $ctx['member'], 'r.xml', $this->fixture('01.01a-INVOICE_ubl.xml'));
        $iri = '/v1/incoming_invoices/' . $this->jsonBody()['id'];
        $list = '/v1/incoming_invoices?workspace=' . $ctx['ws']->getId()->toRfc4122();

        $this->apiGet($list, $this->token($ctx['member']));
        self::assertCount(1, $this->jsonBody()['member']);

        $override = (new RolePermissionOverride())->setRole(WorkspaceMemberRole::Member)->setCapability(Capability::IncomingInvoiceCapture)->setIsGranted(false);
        $override->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($override);
        $this->em->flush();
        $this->apiGet($list, $this->token($ctx['member']));
        self::assertCount(0, $this->jsonBody()['member'], 'capture taken away from members');
        $this->apiGet($iri, $this->token($ctx['member']));
        self::assertSame(403, $this->responseStatus());
        $this->upload($ctx, $ctx['member'], 'r.xml', $this->fixture('01.01a-INVOICE_ubl.xml'));
        self::assertSame(403, $this->responseStatus());

        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::EInvoice]);
        $module->setEnabled(false);
        $this->em->flush();
        $this->apiGet($list, $this->token($ctx['admin']));
        self::assertCount(0, $this->jsonBody()['member'], 'module off');
        $this->apiGet($iri . '/original', $this->token($ctx['admin']));
        self::assertSame(404, $this->responseStatus());
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, admin: User, member: User} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('inc' . bin2hex(random_bytes(3)));
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        foreach ([$admin, $member] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::EInvoice] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ws);
            $this->em->persist($m);
        }
        $p = (new CompanyProfile())->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678');
        $p->setWorkspace($ws);
        $this->em->persist($p);
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'member' => $member];
    }

    /** @param list<array{0: string, 1: string, 2: string}> $files */
    private function mail(array $ctx, bool $shared, array $files, ?User $owner = null): InboundEvent
    {
        $ws = $this->managed($ctx['ws']);
        $channel = (new Channel())->setName('Rechnungen')->setAdapterCode('email_imap')->setIsShared($shared)
            ->setOwnerUser($owner !== null ? $this->managed($owner) : null)
            ->setCapabilities([ChannelCapability::Inbound->value, ChannelCapability::Outbound->value])
            ->setAddress('rechnungen-' . uniqid() . '@example.test');
        $channel->setWorkspace($ws);
        $this->em->persist($channel);
        $storage = self::getContainer()->get('file_storage.filesystem');
        $attachments = [];
        foreach ($files as [$name, $mime, $bytes]) {
            $path = $ws->getId()->toRfc4122() . '/inbox-test/' . Uuid::v7()->toRfc4122() . '-' . $name;
            $storage->write($path, $bytes);
            $attachments[] = ['filename' => $name, 'mimeType' => $mime, 'sizeBytes' => \strlen($bytes), 'storedAt' => $path, 'oversized' => false];
        }
        $event = (new InboundEvent())->setWorkspace($ws)->setChannel($channel)->setExternalId('<' . uniqid() . '@lieferant.example>')
            ->setSenderRaw('Lieferant <rechnung@lieferant.example>')->setSubject('Rechnung 123456XX')->setBody('Anbei die Rechnung.')
            ->setAttachments($attachments)->setReceivedAt(new \DateTimeImmutable());
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function upload(array $ctx, User $user, string $name, string $bytes): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'einv');
        file_put_contents($tmp, $bytes);
        $this->client->request('POST', '/v1/incoming_invoices/import', ['workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122()], [
            'file' => new UploadedFile($tmp, $name, null, null, true),
        ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token($user), 'HTTP_ACCEPT' => 'application/json']);
    }

    private function token(User $user): string
    {
        return $this->jwt($this->managed($user));
    }

    private function invoiceCount(array $ctx): int
    {
        return \count($this->em->getRepository(IncomingInvoice::class)->findBy(['workspace' => $this->managed($ctx['ws'])]));
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(self::FIXTURES . $name);
    }

    private static function minimalPdf(): string
    {
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << >> >>'];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= "xref\n0 4\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf . "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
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
