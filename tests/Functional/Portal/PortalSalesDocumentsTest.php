<?php

declare(strict_types=1);

namespace App\Tests\Functional\Portal;

use App\Entity\BusinessDocument;
use App\Entity\BusinessDocumentLine;
use App\Entity\CompanyProfile;
use App\Entity\Contact;
use App\Entity\Customer;
use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Erp\Sales\BusinessDocumentCanceller;
use App\Erp\Sales\BusinessDocumentPoster;
use App\Tests\Support\FakePdfRenderer;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Portal "Belege": a customer sees exactly the documents issued to them —
 * posted or cancelled, never drafts, never another customer's — and gets the
 * archived PDF.
 */
final class PortalSalesDocumentsTest extends WebTestCase
{
    use TenantFixtureTrait;

    private const HOST = 'api.worktide.ddev.site';

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testCustomerSeesOnlyTheirIssuedDocuments(): void
    {
        $ctx = $this->seed();
        $invoice = $this->document($ctx, $ctx['x'], BusinessDocumentType::Invoice, post: true);
        $quote = $this->document($ctx, $ctx['x'], BusinessDocumentType::Quote, post: true);
        $draft = $this->document($ctx, $ctx['x'], BusinessDocumentType::Invoice, post: false);
        $other = $this->document($ctx, $ctx['y'], BusinessDocumentType::Invoice, post: true);
        $cancelled = $this->document($ctx, $ctx['x'], BusinessDocumentType::Invoice, post: true);
        $storno = self::getContainer()->get(BusinessDocumentCanceller::class)->cancel($cancelled, $ctx['admin']);
        $this->em->flush();
        // A customer who also supplies us: our purchase orders to them stay internal (E6b).
        foreach ([\App\Entity\Enum\WorkspaceModuleCode::Inventory, \App\Entity\Enum\WorkspaceModuleCode::Purchasing] as $code) {
            $m = (new \App\Entity\WorkspaceModule())->setCode($code);
            $m->setWorkspace($this->managed($ctx['ws']));
            $this->em->persist($m);
        }
        $this->em->flush();
        $purchase = $this->document($ctx, $ctx['x'], BusinessDocumentType::PurchaseOrder, post: true);

        $this->portalGet('/v1/portal/sales_documents', $ctx['tokenX']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $docs = array_column($this->jsonBody()['documents'], null, 'number');
        self::assertEqualsCanonicalizing(
            [$invoice->getNumber(), $quote->getNumber(), $cancelled->getNumber(), $storno->getNumber()],
            array_keys($docs),
            'own posted + cancelled, no draft, nothing of customer Y',
        );
        self::assertSame('Rechnung', $docs[$invoice->getNumber()]['typeLabel']);
        self::assertSame(11900, $docs[$invoice->getNumber()]['grossMinor']);
        self::assertNotNull($docs[$invoice->getNumber()]['dueDate']);
        self::assertNull($docs[$quote->getNumber()]['dueDate'], 'a quote has no due date for the customer');
        self::assertTrue($docs[$cancelled->getNumber()]['cancelled']);
        self::assertSame($cancelled->getNumber(), $docs[$storno->getNumber()]['corrects']);

        // PDF: the archived bytes, own documents only.
        $archived = self::getContainer()->get('file_storage.filesystem')->read((string) $this->reload($invoice)->getPdfPath());
        $this->portalGet('/v1/portal/sales_documents/' . $invoice->getId()->toRfc4122() . '/pdf?download=1', $ctx['tokenX']);
        self::assertSame(200, $this->responseStatus());
        self::assertSame($archived, $this->client->getResponse()->getContent(), 'the archived PDF, not a re-render');
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        foreach ([$draft, $other, $purchase] as $hidden) {
            $this->portalGet('/v1/portal/sales_documents/' . $hidden->getId()->toRfc4122() . '/pdf', $ctx['tokenX']);
            self::assertSame(404, $this->responseStatus(), 'draft / other customer / purchase order');
        }
    }

    public function testGatedByFeatureContactAndModule(): void
    {
        $ctx = $this->seed(feature: false);
        $this->portalGet('/v1/portal/sales_documents', $ctx['tokenX']);
        self::assertSame(403, $this->responseStatus(), 'portal feature off');

        $ctx = $this->seed();
        $contact = $this->em->getRepository(Contact::class)->findOneBy(['customer' => $this->managed($ctx['x'])]);
        $contact->setPortalHiddenFeatures(['sales_documents']);
        $this->em->flush();
        $this->portalGet('/v1/portal/sales_documents', $ctx['tokenX']);
        self::assertSame(403, $this->responseStatus(), 'hidden for this contact');

        $ctx = $this->seed(module: false);
        $this->portalGet('/v1/portal/sales_documents', $ctx['tokenX']);
        self::assertSame(404, $this->responseStatus(), 'sales module off');
    }

    public function testLateArchiveAndUnavailableService(): void
    {
        $ctx = $this->seed();
        $fake = self::getContainer()->get(FakePdfRenderer::class);
        $fake->unavailable = true;
        $invoice = $this->document($ctx, $ctx['x'], BusinessDocumentType::Invoice, post: true);
        $this->portalGet('/v1/portal/sales_documents/' . $invoice->getId()->toRfc4122() . '/pdf', $ctx['tokenX']);
        self::assertSame(503, $this->responseStatus());
        self::assertStringContainsString('später noch einmal', $this->jsonBody()['detail']);

        $fake->unavailable = false;
        $this->portalGet('/v1/portal/sales_documents/' . $invoice->getId()->toRfc4122() . '/pdf', $ctx['tokenX']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNotNull($this->reload($invoice)->getPdfPath(), 'the customer\'s first download archives it');
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, admin: User, x: Customer, y: Customer, tokenX: string} */
    private function seed(bool $feature = true, bool $module = true): array
    {
        $ws = $this->makeWorkspace('psd' . bin2hex(random_bytes(3)), [
            'portal' => ['enabled' => true, 'features' => ['sales_documents' => $feature]],
        ]);
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $m = (new WorkspaceModule())->setCode(WorkspaceModuleCode::Sales)->setEnabled($module);
        $m->setWorkspace($ws);
        $this->em->persist($m);
        $profile = (new CompanyProfile())->setLegalName('Muster GmbH')->setAddressLine1('Werkstraße 5')->setZip('64283')->setCity('Darmstadt')
            ->setCountry('DE')->setTaxNumber('007/123/45678')->setIban('DE89370400440532013000');
        $profile->setWorkspace($ws);
        $this->em->persist($profile);
        $x = $this->makeCustomer($ws, 'Kunde X', true)->setCountry('DE')->setAddressLine1('Hauptstraße 1')->setZip('10115')->setCity('Berlin');
        $y = $this->makeCustomer($ws, 'Kunde Y', true)->setCountry('DE')->setAddressLine1('Nebenweg 2')->setZip('10115')->setCity('Berlin');
        $this->em->flush();

        $user = $this->makeUser('x-' . uniqid() . '@example.test', ['ROLE_PORTAL']);
        $this->em->persist((new Contact())->setCustomer($x)->setFirstName('P')->setLastName('Contact')->setEmail($user->getEmail())->setLinkedUser($user));
        $this->em->flush();

        return ['ws' => $ws, 'admin' => $admin, 'x' => $x, 'y' => $y, 'tokenX' => $this->jwt($user)];
    }

    private function document(array $ctx, Customer $customer, BusinessDocumentType $type, bool $post): BusinessDocument
    {
        $ws = $this->managed($ctx['ws']);
        $doc = (new BusinessDocument())->setType($type)->setCustomer($this->managed($customer));
        $doc->setWorkspace($ws);
        $this->em->persist($doc);
        $tax = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $ws, 'code' => 'DE-19']);
        self::assertNotNull($tax);
        $line = (new BusinessDocumentLine())->setDocument($doc)->setName('Leistung')->setQuantity('1')->setUnitPriceNet('100')->setTaxCode($tax);
        $line->setWorkspace($ws);
        $this->em->persist($line);
        $this->em->flush();
        $this->em->refresh($doc); // loads the line into the document's collection (totals, posting)
        if ($post) {
            self::getContainer()->get(BusinessDocumentPoster::class)->post($doc, $this->managed($ctx['admin']));
            self::getContainer()->get(\App\Erp\Sales\BusinessDocumentPdf::class)->archiveQuietly($doc);
            $this->em->flush();
        }

        return $doc;
    }

    private function reload(BusinessDocument $doc): BusinessDocument
    {
        $this->em->clear();

        return $this->em->find(BusinessDocument::class, $doc->getId());
    }

    private function portalGet(string $uri, string $token): void
    {
        $this->apiRequest('GET', $uri, $token, ['HTTP_HOST' => self::HOST]);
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
