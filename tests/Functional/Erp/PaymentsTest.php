<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\DomainEventLog;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\PaymentTerm;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E4a — payments and open items: partial payments, overpayment,
 * credit notes lowering what is open, offsets, refunds, the ageing
 * summary, and who may do it.
 */
final class PaymentsTest extends WebTestCase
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

    public function testPartialPaymentsSettleAnInvoiceAndDeletingReopensIt(): void
    {
        $ctx = $this->seed();
        $invoice = $this->postedInvoice($ctx, '100');
        self::assertSame(11900, $this->reload($invoice)->getOpenMinor(), 'posting opens the gross amount');
        self::assertNull($this->reload($invoice)->getSettledOn());

        $this->pay($ctx, 5000, [[$invoice, 5000]], '2026-12-20');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(0, $this->jsonBody()['unallocatedMinor']);
        self::assertSame(6900, $this->reload($invoice)->getOpenMinor());

        $this->pay($ctx, 7000, [[$invoice, 7000]], '2026-12-22');
        self::assertSame(422, $this->responseStatus(), 'more than is open');
        self::assertStringContainsString('höchstens 69,00 EUR offen', $this->jsonBody()['detail']);

        $this->pay($ctx, 7000, [[$invoice, 6900]], '2026-12-22');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $second = $this->jsonBody();
        self::assertSame(100, $second['unallocatedMinor'], 'the overpayment stays on the payment');
        $doc = $this->reload($invoice);
        self::assertSame(0, $doc->getOpenMinor());
        self::assertSame('2026-12-22', $doc->getSettledOn()?->format('Y-m-d'), 'settled on the day of the last payment');

        $this->pay($ctx, 100, [[$invoice, 100]], '2026-12-23');
        self::assertSame(409, $this->responseStatus(), 'a settled invoice takes nothing more');

        $this->summary($ctx);
        self::assertSame([['currency' => 'EUR', 'amountMinor' => 100, 'count' => 1]], $this->jsonBody()['unallocated']);
        self::assertSame([], $this->jsonBody()['currencies'], 'nothing open');

        $this->action($ctx['admin'], $invoice, 'cancel');
        self::assertSame(409, $this->responseStatus(), 'an invoice with payments is not cancelled');

        $this->apiRequest('DELETE', $second['@id'], $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        $doc = $this->reload($invoice);
        self::assertSame(6900, $doc->getOpenMinor(), 'deleting a payment reopens what it settled');
        self::assertNull($doc->getSettledOn());

        $events = $this->em->getRepository(DomainEventLog::class)->findBy(['workspace' => $this->managed($ctx['ws']), 'aggregateType' => 'Payment']);
        self::assertEqualsCanonicalizing(['payment.recorded', 'payment.recorded', 'payment.deleted'], array_map(static fn (DomainEventLog $e) => $e->getName(), $events));
    }

    public function testCreditNotesOffsetsAndRefunds(): void
    {
        $ctx = $this->seed();
        $invoice = $this->postedInvoice($ctx, '100');

        // A credit note made from the invoice lowers what is open on it.
        $correction = $this->convert($ctx['admin'], $invoice, 'credit_note');
        $line = $this->firstLineIri($correction);
        $this->apiPatch($line, $this->jwt($this->managed($ctx['admin'])), ['unitPriceNet' => '50']);
        $this->action($ctx['admin'], $correction, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(5950, $this->reload($invoice)->getOpenMinor());
        self::assertSame(0, $this->reload($correction)->getOpenMinor(), 'a correcting credit note is no receivable of its own');

        // A credit note on its own is money owed to the customer.
        $credit = $this->postedDocument($ctx, 'credit_note', '20');
        self::assertSame(-2380, $this->reload($credit)->getOpenMinor());

        $this->pay($ctx, 0, [[$invoice, 2380], [$credit, -2000]], '2026-12-20', 'offset');
        self::assertSame(422, $this->responseStatus(), 'an offset must balance');

        $this->pay($ctx, 0, [[$invoice, -2380]], '2026-12-20', 'offset');
        self::assertSame(422, $this->responseStatus(), 'an offset needs both sides');

        $this->pay($ctx, 0, [[$invoice, -2380], [$credit, 2380]], '2026-12-20', 'offset');
        self::assertSame(422, $this->responseStatus(), 'balanced, but each side has the wrong sign');

        $this->pay($ctx, 100, [[$correction, 100]], '2026-12-20');
        self::assertSame(422, $this->responseStatus(), 'a correcting credit note takes no payments');

        $this->pay($ctx, 0, [[$invoice, 2380], [$credit, -2380]], '2026-12-20', 'offset');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $offset = $this->jsonBody();
        self::assertSame(3570, $this->reload($invoice)->getOpenMinor());
        self::assertSame(0, $this->reload($credit)->getOpenMinor());
        self::assertSame('2026-12-20', $this->reload($credit)->getSettledOn()?->format('Y-m-d'));

        $this->apiRequest('DELETE', '/v1/payment_allocations/' . $offset['allocations'][0]['id'], $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(409, $this->responseStatus(), 'half an offset is not taken back');

        $this->apiRequest('DELETE', $offset['@id'], $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(204, $this->responseStatus());
        self::assertSame(-2380, $this->reload($credit)->getOpenMinor());

        // Paying the credit back: a negative payment on the credit note.
        $this->pay($ctx, -2380, [[$credit, 2380]], '2026-12-21');
        self::assertSame(422, $this->responseStatus(), 'the sign follows the document');
        $this->pay($ctx, -2380, [[$credit, -2380]], '2026-12-21');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(0, $this->reload($credit)->getOpenMinor());

        // Cancelling the correcting credit note puts its amount back on the invoice.
        $this->action($ctx['admin'], $correction, 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(11900, $this->reload($invoice)->getOpenMinor());
        self::assertNull($this->reload($correction)->getOpenMinor());
    }

    public function testValidation(): void
    {
        $ctx = $this->seed();
        $invoice = $this->postedInvoice($ctx, '100');
        $other = $this->customer($ctx['ws'], 'Andere AG');
        $draft = $this->createDocument($ctx['admin'], $ctx, 'invoice');

        $cases = [
            'future date' => [5000, [[$invoice, 5000]], (new \DateTimeImmutable('+1 day'))->format('Y-m-d'), 'bank_transfer', 'EUR'],
            'no amount' => [0, [], '2026-12-20', 'cash', 'EUR'],
            'offset with money' => [100, [[$invoice, 100]], '2026-12-20', 'offset', 'EUR'],
            'other currency' => [5000, [[$invoice, 5000]], '2026-12-20', 'bank_transfer', 'CHF'],
            'draft' => [5000, [[$draft, 5000]], '2026-12-20', 'bank_transfer', 'EUR'],
            'unknown method' => [5000, [], '2026-12-20', 'bitcoin', 'EUR'],
            'allocations over the payment' => [5000, [[$invoice, 6000]], '2026-12-20', 'bank_transfer', 'EUR'],
        ];
        foreach ($cases as $label => [$amount, $allocations, $date, $method, $currency]) {
            $this->pay($ctx, $amount, $allocations, $date, $method, $currency);
            self::assertSame(422, $this->responseStatus(), $label . ': ' . $this->rawBody());
        }

        $this->pay($ctx, 5000, [[$invoice, 5000]], '2026-12-20', 'bank_transfer', 'EUR', $other);
        self::assertSame(422, $this->responseStatus(), 'the invoice of another customer');

        // Without a customer the payment takes the invoice's.
        $this->pay($ctx, 5000, [[$invoice, 5000]], '2026-12-20', 'bank_transfer', 'EUR', null);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame('Kunde GmbH', $this->jsonBody()['customerName']);

        // An unallocated payment is allocated later.
        $this->pay($ctx, 3000, [], '2026-12-21');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $later = $this->jsonBody()['@id'];
        $this->apiRequest('POST', $later . '/allocations', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode(['allocations' => [
            ['document' => $invoice, 'amountMinor' => 3000],
        ]], \JSON_THROW_ON_ERROR));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(3900, $this->reload($invoice)->getOpenMinor());
        $this->apiRequest('POST', $later . '/allocations', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode(['allocations' => [
            ['document' => $invoice, 'amountMinor' => 1],
        ]], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'nothing of the payment is left');

        $this->apiGet('/v1/payment_allocations?payment=' . basename($later), $this->jwt($this->managed($ctx['admin'])));
        $allocation = $this->jsonBody()['member'][0]['@id'];
        $this->apiRequest('DELETE', $allocation, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        self::assertSame(6900, $this->reload($invoice)->getOpenMinor(), 'removing an allocation reopens its amount');
        $this->apiGet($later, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(3000, $this->jsonBody()['unallocatedMinor']);
        $this->apiGet('/v1/payments?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&order[receivedOn]=asc', $this->jwt($this->managed($ctx['admin'])));
        $list = $this->jsonBody()['member'];
        self::assertCount(2, $list);
        self::assertSame([['documentNumber' => $this->reload($invoice)->getNumber(), 'amountMinor' => 5000]], array_map(static fn (array $a) => ['documentNumber' => $a['documentNumber'], 'amountMinor' => $a['amountMinor']], $list[0]['allocationList']));
        self::assertSame([], $list[1]['allocationList']);
    }

    public function testOpenItemsListAndAgeing(): void
    {
        $ctx = $this->seed();
        $old = $this->postedInvoice($ctx, '100', (new \DateTimeImmutable('-120 days'))->format('Y-m-d'));
        $recent = $this->postedInvoice($ctx, '10');
        $paid = $this->postedInvoice($ctx, '20');
        $this->pay($ctx, 2380, [[$paid, 2380]], (new \DateTimeImmutable('today'))->format('Y-m-d'));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        $this->apiGet('/v1/business_documents?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&exists[openMinor]=true&exists[settledOn]=false&order[dueDate]=asc', $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([$old, $recent], array_column($this->jsonBody()['member'], '@id'));

        $this->summary($ctx);
        $body = $this->jsonBody();
        self::assertSame(11900 + 1190, $body['currencies'][0]['openMinor']);
        self::assertSame(11900, $body['currencies'][0]['overdueMinor']);
        self::assertSame(['notDue' => 1190, 'days1to30' => 0, 'days31to60' => 0, 'days61to90' => 0, 'over90' => 11900], $body['currencies'][0]['buckets']);
        self::assertSame('Kunde GmbH', $body['customers'][0]['customer']['name']);
        self::assertSame(2, $body['customers'][0]['count']);
    }

    public function testAccess(): void
    {
        $ctx = $this->seed();
        $invoice = $this->postedInvoice($ctx, '100');
        $this->pay($ctx, 5000, [[$invoice, 5000]], '2026-12-20');
        $payment = $this->jsonBody()['@id'];

        $member = $this->jwt($this->managed($ctx['member']));
        $this->apiRequest('POST', '/v1/payments', $member, ['CONTENT_TYPE' => 'application/json'], json_encode($this->paymentBody($ctx, 100, []), \JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->responseStatus(), 'members do not record payments');
        $this->apiGet('/v1/payments?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame(0, $this->jsonBody()['totalItems'], 'nor see them');
        $this->apiGet($payment, $member);
        self::assertSame(403, $this->responseStatus());
        $this->apiGet('/v1/open_items/summary?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame(403, $this->responseStatus());
        $this->apiRequest('DELETE', $payment, $member);
        self::assertSame(403, $this->responseStatus());

        // Another workspace: its documents look missing, its payments too.
        $foreign = $this->seed();
        $foreignInvoice = $this->postedInvoice($foreign, '10');
        $this->pay($ctx, 1190, [[$foreignInvoice, 1190]], '2026-12-20');
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Diesen Beleg gibt es nicht.', $this->jsonBody()['detail']);
        $this->apiRequest('DELETE', $payment, $this->jwt($this->managed($foreign['admin'])));
        self::assertSame(404, $this->responseStatus());

        // Without the module the endpoints do not exist for the workspace.
        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::Payments]);
        $this->em->remove($module);
        $this->em->flush();
        $this->pay($ctx, 100, [], '2026-12-20');
        self::assertSame(404, $this->responseStatus());
    }

    /** @return array{ws: Workspace, admin: User, member: User, customer: Customer} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('pay' . bin2hex(random_bytes(3)));
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        foreach ([$admin, $member] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();
        foreach ([WorkspaceModuleCode::Sales, WorkspaceModuleCode::Payments] as $code) {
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

        return ['ws' => $ws, 'admin' => $admin, 'member' => $member, 'customer' => $this->customer($ws, 'Kunde GmbH')];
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

    private function postedInvoice(array $ctx, string $net, ?string $date = null): string
    {
        return $this->postedDocument($ctx, 'invoice', $net, $date);
    }

    private function postedDocument(array $ctx, string $type, string $net, ?string $date = null): string
    {
        $doc = $this->createDocument($ctx['admin'], $ctx, $type, $date !== null ? ['documentDate' => $date] : []);
        self::assertNotSame('', $doc, $this->rawBody());
        $this->apiRequest('POST', '/v1/business_document_lines', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'document' => $doc, 'name' => 'Leistung', 'quantity' => '1', 'unitPriceNet' => $net, 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19'),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->action($ctx['admin'], $doc, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        return $doc;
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

    private function summary(array $ctx): void
    {
        $this->apiGet('/v1/open_items/summary?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    private function action(User $user, string $docIri, string $action): void
    {
        $this->apiRequest('POST', $docIri . '/' . $action, $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    private function convert(User $user, string $docIri, string $type): string
    {
        $this->apiRequest('POST', $docIri . '/convert', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], json_encode(['type' => $type], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());

        return $this->jsonBody()['@id'];
    }

    private function firstLineIri(string $docIri): string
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
