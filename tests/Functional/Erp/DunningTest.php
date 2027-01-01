<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BusinessDocument;
use App\Entity\CompanyProfile;
use App\Entity\Customer;
use App\Entity\DunningLevel;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\PaymentTerm;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Erp\Dunning\DunningNoticeFactory;
use App\Erp\Sales\BusinessDocumentPdf;
use App\Erp\Sales\DocumentRuleException;
use App\Erp\Pdf\EpcQrCode;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * ERP E4c — dunning: levels provisioned with the module, proposals by due
 * date, notices with fees that are not taxable, the totals they demand, the
 * QR code over that total, payments on fees, and cancelling a notice.
 */
final class DunningTest extends WebTestCase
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

    public function testDunningAnInvoiceThroughAllLevels(): void
    {
        $ctx = $this->seed();
        $ws = $this->managed($ctx['ws']);
        $levels = $this->em->getRepository(DunningLevel::class)->findBy(['workspace' => $ws], ['level' => 'ASC']);
        self::assertSame([[1, 0], [2, 500], [3, 1000]], array_map(static fn (DunningLevel $l) => [$l->getLevel(), $l->getFeeMinor()], $levels), 'three levels come with the module');
        $ns = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $ws, 'code' => 'DE-NS']);
        self::assertNotNull($ns, 'and the tax code for fees');

        $overdue = $this->postedInvoice($ctx, '100', self::daysAgo(30));   // due 16 days ago
        $recent = $this->postedInvoice($ctx, '50', self::daysAgo(18));     // due 4 days ago: not yet
        $paid = $this->postedInvoice($ctx, '10', self::daysAgo(60));
        $this->pay($ctx, 1190, [[$paid, 1190]], self::daysAgo(1));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->pay($ctx, 1900, [[$overdue, 1900]], self::daysAgo(2));

        $proposals = $this->proposals($ctx);
        self::assertSame([basename($overdue)], array_column(array_column($proposals, 'invoice'), 'id'), 'only what is past due + 7 days and open');
        self::assertSame(1, $proposals[0]['level']['level']);
        self::assertSame(16, $proposals[0]['daysOverdue']);
        self::assertSame(10000, $proposals[0]['invoice']['openMinor']);

        // Level 1: a reminder without fee, posted straight away.
        $first = $this->dun($ctx, [$overdue, $paid], true);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(1, $first['created']);
        self::assertStringContainsString('ist bezahlt', $first['results'][1]['error'], 'a paid invoice is refused on its own');
        self::assertNull($this->em->getRepository(BusinessDocument::class)->findOneBy(['source' => $this->reload($paid)]), 'and leaves no draft behind');
        $reminder = $this->reload($first['results'][0]['notice']['@id']);
        self::assertSame('posted', $reminder->getStatus()->value);
        self::assertMatchesRegularExpression('/^MA-\d{4}-\d{5}$/', (string) $reminder->getNumber());
        self::assertSame(0, $reminder->getGrossMinor());
        self::assertNull($reminder->getOpenMinor(), 'a reminder without fee is no receivable');
        self::assertSame(basename($overdue), $reminder->getSource()?->getId()->toRfc4122());
        self::assertSame(self::daysAgo(-7), $reminder->getDueDate()?->format('Y-m-d'), 'new deadline after the level\'s payment days');
        $s = $reminder->getDunningSnapshot();
        self::assertSame(['level' => 1, 'levelName' => 'Zahlungserinnerung', 'paid' => 1900, 'open' => 10000, 'fee' => 0, 'total' => 10000], [
            'level' => $s['level'], 'levelName' => $s['levelName'], 'paid' => $s['invoice']['paidMinor'], 'open' => $s['invoice']['openMinor'], 'fee' => $s['feeMinor'], 'total' => $s['totalMinor'],
        ]);
        self::assertStringContainsString('Rechnung ' . $this->reload($overdue)->getNumber(), (string) $reminder->getIntroText(), 'placeholders filled');
        $invoice = $this->reload($overdue);
        self::assertSame(1, $invoice->getDunnedLevel());
        self::assertSame(self::daysAgo(0), $invoice->getDunnedOn()?->format('Y-m-d'));
        self::assertSame([], $this->proposals($ctx), 'level 2 only after the reminder\'s deadline + 7 days');
        $this->em->createQuery('UPDATE App\Entity\BusinessDocument d SET d.dueDate = :d WHERE d.id = :id')
            ->setParameters(['d' => new \DateTimeImmutable(self::daysAgo(7)), 'id' => $reminder->getId(), ])->execute();
        $proposals = $this->proposals($ctx);
        self::assertSame(2, $proposals[0]['level']['level'] ?? null, 'a week after the reminder\'s deadline: level 2');
        try {
            static::getContainer()->get(DunningNoticeFactory::class)->draft(
                $this->reload($overdue),
                $this->em->getRepository(DunningLevel::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'level' => 1]),
                $this->managed($ctx['admin']),
                new \DateTimeImmutable('today'),
            );
            self::fail('a level reached is not dunned again');
        } catch (DocumentRuleException $e) {
            self::assertSame('Invoice {{ number }} has already reached this dunning level.', $e->getMessage());
        }

        // Level 2 on purpose before it is due: a draft first, with a fee.
        $second = $this->dun($ctx, [$overdue], false);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $noticeIri = $second['results'][0]['notice']['@id'];
        $notice = $this->reload($noticeIri);
        self::assertSame('draft', $notice->getStatus()->value);
        self::assertSame(500, $notice->getGrossMinor());
        self::assertSame(0, $notice->getTaxMinor(), 'a fee is not taxable');
        self::assertSame('out_of_scope', $notice->getLines()->first()->getTaxCode()?->getCategory()->value);
        self::assertSame(1, $this->reload($overdue)->getDunnedLevel(), 'a draft does not count');
        $this->apiPatch($noticeIri, $this->jwt($this->managed($ctx['admin'])), ['introText' => 'Bitte zahlen Sie jetzt.']);
        self::assertSame(200, $this->responseStatus(), 'a draft notice is edited like any draft: ' . $this->rawBody());
        $this->dun($ctx, [$overdue], false);
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('bereits ein Mahnungsentwurf', $this->jsonBody()['results'][0]['error']);

        // A payment between draft and posting lowers what the notice demands.
        $this->pay($ctx, 2000, [[$overdue, 2000]], self::daysAgo(0));
        $this->action($ctx['admin'], $noticeIri, 'post');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $notice = $this->reload($noticeIri);
        self::assertSame(['open' => 8000, 'fee' => 500, 'earlier' => 0, 'total' => 8500], self::totals($notice));
        self::assertSame(500, $notice->getOpenMinor(), 'the fee is owed');
        self::assertSame(2, $this->reload($overdue)->getDunnedLevel());

        // The PDF lists the invoice and asks for open amount + fee, QR code included.
        $html = static::getContainer()->get(BusinessDocumentPdf::class)->html($notice);
        self::assertStringContainsString('<h1>1. Mahnung ' . $notice->getNumber(), $html);
        self::assertStringContainsString('Offener Rechnungsbetrag', $html);
        self::assertMatchesRegularExpression('/Zu zahlen bis [0-9.]+<\/td><td class="num">85,00/u', $html);
        $seller = $this->em->getRepository(CompanyProfile::class)->findOneBy(['workspace' => $this->managed($ctx['ws'])]);
        $qr = EpcQrCode::svg((string) EpcQrCode::payload('Muster GmbH', (string) $seller->getIban(), null, 8500, 'EUR', (string) $this->reload($overdue)->getNumber()));
        self::assertStringContainsString($qr, $html, 'EPC QR code over open amount + fee, with the invoice number');
        self::assertStringNotContainsString('Summe netto', $html, 'no line totals on a notice');

        // A transfer quoting the invoice number settles the invoice first, then the fee.
        $number = (string) $this->reload($overdue)->getNumber();
        $this->upload($ctx, '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
            . '<GrpHdr><MsgId>D-1</MsgId></GrpHdr><Stmt><Id>1</Id><Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>EUR</Ccy></Acct>'
            . '<Ntry><Amt Ccy="EUR">85.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>' . self::daysAgo(0) . '</Dt></BookgDt>'
            . '<NtryDtls><TxDtls><Refs><EndToEndId>E2E-D</EndToEndId></Refs><RmtInf><Ustrd>' . $number . '</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>'
            . '</Stmt></BkToCstmrStmt></Document>');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->apiGet('/v1/bank_transaction_suggestions?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        $suggestion = $this->jsonBody()['items'][0]['suggestion'];
        self::assertSame('high', $suggestion['confidence']);
        self::assertSame([[$overdue, 8000], [$noticeIri, 500]], array_map(static fn (array $a) => [$a['document'], $a['amountMinor']], $suggestion['allocations']));

        // Level 3 carries the unpaid fee of level 2.
        $third = $this->dun($ctx, [$overdue], true);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $final = $this->reload($third['results'][0]['notice']['@id']);
        self::assertSame(['open' => 8000, 'fee' => 1000, 'earlier' => 500, 'total' => 9500], self::totals($final));
        $this->dun($ctx, [$overdue], true);
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('letzte Mahnstufe', $this->jsonBody()['results'][0]['error']);

        // Fees are paid like invoices.
        $this->pay($ctx, 8500, [[$overdue, 8000], [$noticeIri, 500]], self::daysAgo(0));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(0, $this->reload($noticeIri)->getOpenMinor());
        self::assertSame(0, $this->reload($overdue)->getOpenMinor());

        // Cancelling: the notice with a payment stays, the other one goes and lowers the level.
        $this->action($ctx['admin'], $noticeIri, 'cancel');
        self::assertSame(409, $this->responseStatus(), 'a notice with payments is not cancelled');
        $this->action($ctx['admin'], $third['results'][0]['notice']['@id'], 'cancel');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNull($this->reload($third['results'][0]['notice']['@id'])->getOpenMinor(), 'its fee is no longer owed');
        self::assertSame(2, $this->reload($overdue)->getDunnedLevel(), 'back to the level before');

        // A paid invoice's draft notice is not posted.
        $late = $this->postedInvoice($ctx, '20', self::daysAgo(40));
        $draft = $this->dun($ctx, [$late], false)['results'][0]['notice']['@id'];
        $proposal = array_values(array_filter($this->proposals($ctx), static fn (array $p) => $p['invoice']['@id'] === $late));
        self::assertSame($draft, $proposal[0]['draft'], 'the proposal points at the draft');
        $this->pay($ctx, 2380, [[$late, 2380]], self::daysAgo(0));
        $this->action($ctx['admin'], $draft, 'post');
        self::assertSame(409, $this->responseStatus());
        self::assertStringContainsString('ist bezahlt', $this->jsonBody()['detail']);
        self::assertSame(0, $this->reload($late)->getDunnedLevel());

        self::assertSame(0, $this->reload($recent)->getDunnedLevel());
    }

    public function testAccess(): void
    {
        $ctx = $this->seed();
        $other = $this->seed();
        $invoice = $this->postedInvoice($ctx, '100', self::daysAgo(30));
        $foreign = $this->postedInvoice($other, '100', self::daysAgo(30));

        $this->apiGet('/v1/dunning_proposals?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['member'])));
        self::assertSame(403, $this->responseStatus(), 'members do not dun');
        $this->apiGet('/v1/dunning_proposals?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($other['admin'])));
        self::assertSame(404, $this->responseStatus(), 'another workspace');
        $this->apiGet('/v1/dunning_levels?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['member'])));
        self::assertSame(200, $this->responseStatus());
        self::assertSame(0, $this->jsonBody()['totalItems'], 'levels are hidden from members');

        $this->dun($ctx, [$foreign], true);
        self::assertSame(422, $this->responseStatus(), 'an invoice of another workspace is not found');
        self::assertSame('Beleg nicht gefunden.', $this->jsonBody()['results'][0]['error']);
        self::assertSame(0, $this->reload($foreign)->getDunnedLevel());

        $this->dun($ctx, [], true);
        self::assertSame(422, $this->responseStatus());

        $this->apiRequest('POST', '/v1/business_documents', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(), 'type' => 'dunning_notice', 'customer' => '/v1/customers/' . $ctx['customer']->getId()->toRfc4122(),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'notices come from the dunning run only');

        $level = $this->em->getRepository(DunningLevel::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'level' => 2]);
        $this->apiPatch('/v1/dunning_levels/' . $level->getId()->toRfc4122(), $this->jwt($this->managed($ctx['member'])), ['feeMinor' => 0]);
        self::assertSame(403, $this->responseStatus());
        $this->apiPatch('/v1/dunning_levels/' . $level->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])), ['feeMinor' => 750, 'active' => false]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        // With level 2 off, the notice after the reminder is level 3.
        $this->dun($ctx, [$invoice], true);
        $next = $this->dun($ctx, [$invoice], true);
        self::assertSame(3, $this->reload($next['results'][0]['notice']['@id'])->getDunningSnapshot()['level']);

        $m = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::Payments]);
        $m->setEnabled(false);
        $this->em->flush();
        $this->apiGet('/v1/dunning_proposals?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(404, $this->responseStatus(), 'module off');
    }

    private function upload(array $ctx, string $bytes): void
    {
        $path = tempnam(sys_get_temp_dir(), 'camt');
        file_put_contents($path, $bytes);
        $this->client->request(
            'POST',
            '/v1/bank_statements/import',
            ['workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122()],
            ['file' => new UploadedFile($path, 'd.xml', 'application/xml', null, true)],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt($this->managed($ctx['admin'])), 'HTTP_ACCEPT' => 'application/json'],
        );
    }

    private static function daysAgo(int $days): string
    {
        return (new \DateTimeImmutable('today'))->modify(-$days . ' days')->format('Y-m-d');
    }

    /** @return array{open: int, fee: int, earlier: int, total: int} */
    private static function totals(BusinessDocument $notice): array
    {
        $s = $notice->getDunningSnapshot();

        return ['open' => $s['invoice']['openMinor'], 'fee' => $s['feeMinor'], 'earlier' => $s['earlierFeesMinor'], 'total' => $s['totalMinor']];
    }

    /** @return list<array<string, mixed>> */
    private function proposals(array $ctx): array
    {
        $this->apiGet('/v1/dunning_proposals?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        return $this->jsonBody()['items'];
    }

    /**
     * @param list<string> $invoices
     *
     * @return array<string, mixed>
     */
    private function dun(array $ctx, array $invoices, bool $post): array
    {
        $this->apiRequest('POST', '/v1/dunning_notices', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'invoices' => $invoices,
            'post' => $post,
        ], \JSON_THROW_ON_ERROR));

        return $this->jsonBody();
    }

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
