<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\BankTransaction;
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
use App\Erp\Pdf\SwissQrBill;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * ERP E4b — camt import: storing statements once, suggestions by
 * reference, payer and amount, booking as a payment, setting aside, taking
 * a statement back, and who may do it.
 */
final class BankStatementsTest extends WebTestCase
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

    public function testImportSuggestBookAndLearnTheIban(): void
    {
        $ctx = $this->seed();
        $inv1 = $this->postedInvoice($ctx, '100');          // 119,00 — paid with its number in the text
        $inv2 = $this->postedInvoice($ctx, '200');          // 238,00 — paid with the QR reference
        $inv3 = $this->postedInvoice($ctx, '50', $ctx['other']); // 59,50 — no reference, payer name + amount
        $n1 = (string) $this->reload($inv1)->getNumber();
        $n2 = (string) $this->reload($inv2)->getNumber();

        $xml = $this->camt053([
            ['ref' => 'A1', 'amount' => '119.00', 'name' => 'KUNDE GMBH', 'iban' => 'DE02120300000000202051', 'text' => 'Rechnung ' . str_replace('-', ' ', $n1) . ' danke'],
            ['ref' => 'A2', 'amount' => '238.00', 'name' => 'Jemand Anderes', 'iban' => 'DE75512108001245126199', 'qrr' => SwissQrBill::qrReference($n2)],
            ['ref' => 'A3', 'amount' => '59.50', 'name' => 'Andere Firma GmbH', 'iban' => 'DE12500105170648489890', 'text' => 'Zahlung'],
            ['ref' => 'A4', 'amount' => '4.90', 'debit' => true, 'text' => 'Kontoführung'],
            ['ref' => 'A5', 'amount' => '77.00', 'name' => 'Unbekannt', 'text' => 'Spende'],
        ]);
        $this->upload($ctx, $xml, 'auszug.xml');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertSame([true, 5, 0], [$body['created'], $body['imported'], $body['duplicates']]);
        self::assertSame('DE89370400440532013000', $body['statements'][0]['accountIban']);
        $statementIri = $body['statements'][0]['@id'];

        $this->upload($ctx, $xml, 'auszug-nochmal.xml');
        self::assertSame(200, $this->responseStatus(), 'the same file again');
        self::assertFalse($this->jsonBody()['created']);

        // The morning's camt.054 with one of the transactions, then another day: only the new one counts.
        $this->upload($ctx, $this->camt053([
            ['ref' => 'A1', 'amount' => '119.00', 'name' => 'KUNDE GMBH', 'iban' => 'DE02120300000000202051', 'text' => 'Rechnung ' . str_replace('-', ' ', $n1) . ' danke'],
            ['ref' => 'B1', 'amount' => '10.00', 'name' => 'Neu', 'text' => 'x'],
        ], 'OTHER-MESSAGE'), 'zweiter.xml');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame([1, 1], [$this->jsonBody()['imported'], $this->jsonBody()['duplicates']]);

        $s = $this->suggestions($ctx, $statementIri);
        self::assertCount(5, $s);
        $a1 = $s['A1'];
        self::assertSame(['high', 'reference'], [$a1['confidence'], $a1['reason']], 'number in the text, blanks instead of dashes');
        self::assertSame($ctx['customer']->getId()->toRfc4122(), $a1['customer']['id']);
        self::assertSame([[$inv1, 11900]], self::alloc($a1));
        self::assertSame(['high', 'reference'], [$s['A2']['confidence'], $s['A2']['reason']], 'QR reference');
        self::assertSame([[$inv2, 23800]], self::alloc($s['A2']));
        self::assertSame(['medium', 'customer_amount'], [$s['A3']['confidence'], $s['A3']['reason']], 'payer name without the legal form, exact amount');
        self::assertSame([[$inv3, 5950]], self::alloc($s['A3']));
        self::assertNull($s['A4'], 'a fee matches nothing');
        self::assertNull($s['A5'], 'no document of 77,00');

        // Book A1 as suggested.
        $t1 = $this->transactionIri($ctx, 'A1');
        $this->book($ctx, $t1, $a1['customer']['id'], self::alloc($a1));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame('booked', $this->jsonBody()['state']);
        $paymentIri = $this->jsonBody()['payment'];
        $doc = $this->reload($inv1);
        self::assertSame(0, $doc->getOpenMinor());
        self::assertSame('2026-12-30', $doc->getSettledOn()?->format('Y-m-d'), 'the booking date is the payment date');
        $payment = $this->em->find(\App\Entity\Payment::class, basename($paymentIri));
        self::assertSame('KUNDE GMBH', $payment->getPayerName());
        self::assertStringContainsString('danke', (string) $payment->getReference());

        $this->book($ctx, $t1, $a1['customer']['id'], []);
        self::assertSame(409, $this->responseStatus(), 'booked once');
        self::assertArrayNotHasKey('A1', $this->suggestions($ctx, $statementIri));

        // The list reads back what the payment settles.
        $this->apiGet($t1, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('booked', $this->jsonBody()['state']);
        self::assertSame($n1, $this->jsonBody()['paymentDocuments'][0]['number']);

        // The IBAN is now known: a later payment from it finds the customer although the name differs.
        $inv4 = $this->postedInvoice($ctx, '10');
        $this->upload($ctx, $this->camt053([['ref' => 'C1', 'amount' => '11.90', 'name' => 'K. Inhaber', 'iban' => 'DE02120300000000202051', 'text' => 'Danke']], 'MSG-C'), 'dritter.xml');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $c1 = $this->suggestions($ctx)['C1'];
        self::assertSame(['medium', 'customer_amount'], [$c1['confidence'], $c1['reason']]);
        self::assertSame([[$inv4, 1190]], self::alloc($c1));

        // Partly: 100,00 on two open documents of the known payer — filled oldest first.
        $this->upload($ctx, $this->camt053([['ref' => 'C2', 'amount' => '100.00', 'name' => 'K. Inhaber', 'iban' => 'DE02120300000000202051', 'text' => 'Abschlag']], 'MSG-C2'), 'vierter.xml');
        $c2 = $this->suggestions($ctx)['C2'];
        self::assertSame(['low', 'customer'], [$c2['confidence'], $c2['reason']]);
        self::assertSame([[$inv2, 10000]], self::alloc($c2), 'oldest open document first, never beyond the amount');

        $events = $this->em->getRepository(DomainEventLog::class)->findBy(['workspace' => $this->managed($ctx['ws']), 'name' => 'bank_statement.imported']);
        self::assertCount(4, $events, 'every stored file is logged, the repeated one is not');
    }

    public function testIgnoreDeleteAndReopen(): void
    {
        $ctx = $this->seed();
        $inv = $this->postedInvoice($ctx, '100');
        $number = (string) $this->reload($inv)->getNumber();
        $this->upload($ctx, $this->camt053([
            ['ref' => 'X1', 'amount' => '119.00', 'name' => 'Kunde GmbH', 'text' => $number],
            ['ref' => 'X2', 'amount' => '4.90', 'debit' => true, 'text' => 'Gebühr'],
        ]), 'a.xml');
        $statementIri = $this->jsonBody()['statements'][0]['@id'];
        $token = $this->jwt($this->managed($ctx['admin']));

        $fee = $this->transactionIri($ctx, 'X2');
        $this->apiRequest('POST', $fee . '/ignore', $token, ['CONTENT_TYPE' => 'application/json'], '{"ignored":true}');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('ignored', $this->jsonBody()['state']);
        self::assertArrayNotHasKey('X2', $this->suggestions($ctx));
        $this->apiGet('/v1/bank_transactions?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&ignored=true', $token);
        self::assertSame(1, $this->jsonBody()['totalItems']);
        $this->apiRequest('POST', $fee . '/ignore', $token, ['CONTENT_TYPE' => 'application/json'], '{"ignored":false}');
        self::assertSame('open', $this->jsonBody()['state']);

        $t = $this->transactionIri($ctx, 'X1');
        $this->book($ctx, $t, null, [[$inv, 11900]]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $paymentIri = $this->jsonBody()['payment'];
        self::assertSame($ctx['customer']->getId()->toRfc4122(), (string) $this->em->find(\App\Entity\Payment::class, basename($paymentIri))->getCustomer()?->getId()->toRfc4122(), 'the customer comes from the document');

        $this->apiRequest('POST', $t . '/ignore', $token, ['CONTENT_TYPE' => 'application/json'], '{"ignored":true}');
        self::assertSame(409, $this->responseStatus(), 'a booked transaction is not set aside');
        $this->apiRequest('DELETE', $statementIri, $token);
        self::assertSame(409, $this->responseStatus(), 'a statement with booked transactions stays');
        self::assertStringContainsString('Lösche zuerst ihre Zahlungen', $this->jsonBody()['detail']);

        $this->apiRequest('DELETE', $paymentIri, $token);
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        $reopened = $this->em->find(BankTransaction::class, basename($t));
        self::assertSame('open', $reopened->getState(), 'deleting the payment reopens the transaction');
        self::assertSame(11900, $this->reload($inv)->getOpenMinor());

        $this->apiRequest('DELETE', $statementIri, $token);
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        self::assertNull($this->em->find(BankTransaction::class, basename($t)));
        self::assertCount(1, $this->em->getRepository(DomainEventLog::class)->findBy(['workspace' => $this->managed($ctx['ws']), 'name' => 'bank_statement.deleted']));

        // Taken back, the same file can be imported again.
        $this->upload($ctx, $this->camt053([
            ['ref' => 'X1', 'amount' => '119.00', 'name' => 'Kunde GmbH', 'text' => $number],
            ['ref' => 'X2', 'amount' => '4.90', 'debit' => true, 'text' => 'Gebühr'],
        ]), 'a.xml');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(2, $this->jsonBody()['imported']);
    }

    public function testBookingFollowsThePaymentRules(): void
    {
        $foreign = $this->seed();
        $ctx = $this->seed();
        $inv = $this->postedInvoice($ctx, '100');
        $credit = $this->postedDocument($ctx, 'credit_note', '20');
        $this->upload($ctx, $this->camt053([
            ['ref' => 'R1', 'amount' => '50.00', 'name' => 'Kunde GmbH', 'text' => 'x'],
            ['ref' => 'R2', 'amount' => '23.80', 'debit' => true, 'name' => 'Kunde GmbH', 'text' => 'Erstattung'],
        ]), 'r.xml');

        $this->book($ctx, $this->transactionIri($ctx, 'R1'), null, [[$inv, 6000]]);
        self::assertSame(422, $this->responseStatus(), 'more than the transaction');
        $this->book($ctx, $this->transactionIri($ctx, 'R1'), null, [[$credit, -2380]]);
        self::assertSame(422, $this->responseStatus(), 'money in does not settle a credit note');
        $r2 = $this->suggestions($ctx)['R2'];
        self::assertSame([[$credit, -2380]], self::alloc($r2), 'money out is matched against credit notes');
        $this->book($ctx, $this->transactionIri($ctx, 'R2'), null, self::alloc($r2));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(0, $this->reload($credit)->getOpenMinor(), 'the refund settles the credit note');

        // Unknown money is parked as an unallocated payment and matched later on the payments page.
        $this->book($ctx, $this->transactionIri($ctx, 'R1'), null, []);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(5000, $this->jsonBody()['unallocatedMinor']);

        // What the matcher must not suggest.
        $inv2 = $this->postedInvoice($ctx, '100', $ctx['other']);
        $twinA = $this->postedInvoice($ctx, '30');
        $twinB = $this->postedInvoice($ctx, '30', $ctx['other']);
        $single = $this->postedInvoice($ctx, '40', $ctx['other']);
        $credit2 = $this->postedDocument($ctx, 'credit_note', '20');
        $creditNo = (string) $this->reload($credit2)->getNumber();
        $this->upload($ctx, $this->camt053([
            ['ref' => 'S1', 'amount' => '23.80', 'name' => 'Irgendwer', 'text' => 'Gutschrift ' . $creditNo],
            ['ref' => 'S2', 'amount' => '500.00', 'name' => 'Irgendwer', 'text' => (string) $this->reload($inv2)->getNumber() . ' und ' . (string) $this->reload($inv)->getNumber()],
            ['ref' => 'S3', 'amount' => '35.70', 'name' => 'Irgendwer', 'text' => 'x'],
            ['ref' => 'S4', 'amount' => '47.60', 'name' => 'Irgendwer', 'text' => 'x'],
        ], 'MSG-S'), 's.xml');
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $s = $this->suggestions($ctx);
        self::assertNull($s['S1'], 'money in never settles a credit note, even when the text names it');
        self::assertSame([[$inv2, 11900]], self::alloc($s['S2']), 'one customer per payment: the one named first');
        self::assertNull($s['S3'], 'two documents of 35,70 — no guess');
        self::assertSame(['low', 'amount'], [$s['S4']['confidence'], $s['S4']['reason']]);
        self::assertSame([[$single, 4760]], self::alloc($s['S4']));

        // Filtering by a statement of another workspace looks like a missing one.
        $this->upload($foreign, $this->camt053([['ref' => 'F1', 'amount' => '1.00', 'text' => 'x']], 'MSG-F'), 'f.xml');
        $foreignStatement = $this->jsonBody()['statements'][0]['id'];
        $this->apiGet('/v1/bank_transaction_suggestions?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&statement=' . $foreignStatement, $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(404, $this->responseStatus());

        // A transaction of another workspace looks like a missing one.
        $this->book($foreign, $this->transactionIri($ctx, 'R1'), null, [[$inv, 5000]]);
        self::assertSame(404, $this->responseStatus());
    }

    public function testAccessAndBadFiles(): void
    {
        $ctx = $this->seed();
        $this->upload($ctx, '<html>nope</html>', 'x.xml');
        self::assertSame(422, $this->responseStatus());
        self::assertSame('Das ist keine camt-Datei (camt.052, camt.053 oder camt.054).', $this->jsonBody()['detail']);

        $this->upload($ctx, $this->camt053([['ref' => 'M1', 'amount' => '1.00', 'text' => 'x']]), 'a.xml');
        self::assertSame(201, $this->responseStatus());
        $t = $this->transactionIri($ctx, 'M1');

        $member = $this->jwt($this->managed($ctx['member']));
        $this->upload($ctx, $this->camt053([['ref' => 'M2', 'amount' => '1.00', 'text' => 'x']]), 'b.xml', $ctx['member']);
        self::assertSame(403, $this->responseStatus(), 'members do not manage payments');
        $this->apiGet('/v1/bank_transaction_suggestions?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame(403, $this->responseStatus());
        $this->apiGet('/v1/bank_transactions?workspace=' . $ctx['ws']->getId()->toRfc4122(), $member);
        self::assertSame(0, $this->jsonBody()['totalItems'], 'the list is scoped to payment.manage');
        $this->apiGet($t, $member);
        self::assertSame(403, $this->responseStatus());

        $module = $this->em->getRepository(WorkspaceModule::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => WorkspaceModuleCode::Payments]);
        $this->em->remove($module);
        $this->em->flush();
        $this->apiGet('/v1/bank_transaction_suggestions?workspace=' . $ctx['ws']->getId()->toRfc4122(), $this->jwt($this->managed($ctx['admin'])));
        self::assertSame(404, $this->responseStatus(), 'module off');
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A camt.053.001.02 statement for the seeded account.
     *
     * @param list<array{ref: string, amount: string, debit?: bool, name?: string, iban?: string, text?: string, qrr?: ?string}> $entries
     */
    private function camt053(array $entries, string $messageId = 'MSG-1'): string
    {
        $x = static fn (?string $s): string => htmlspecialchars((string) $s, \ENT_XML1);
        $ntry = '';
        foreach ($entries as $e) {
            $debit = $e['debit'] ?? false;
            $party = $debit ? 'Cdtr' : 'Dbtr';
            $ntry .= '<Ntry><Amt Ccy="EUR">' . $e['amount'] . '</Amt><CdtDbtInd>' . ($debit ? 'DBIT' : 'CRDT') . '</CdtDbtInd><Sts>BOOK</Sts>'
                . '<BookgDt><Dt>2026-12-30</Dt></BookgDt><AcctSvcrRef>' . $e['ref'] . '</AcctSvcrRef><NtryDtls><TxDtls>'
                . '<Refs><EndToEndId>' . $e['ref'] . '</EndToEndId></Refs><RltdPties>'
                . (isset($e['name']) ? '<' . $party . '><Nm>' . $x($e['name']) . '</Nm></' . $party . '>' : '')
                . (isset($e['iban']) ? '<' . $party . 'Acct><Id><IBAN>' . $e['iban'] . '</IBAN></Id></' . $party . 'Acct>' : '')
                . '</RltdPties><RmtInf>'
                . (isset($e['text']) ? '<Ustrd>' . $x($e['text']) . '</Ustrd>' : '')
                . (isset($e['qrr']) ? '<Strd><CdtrRefInf><Ref>' . $e['qrr'] . '</Ref></CdtrRefInf></Strd>' : '')
                . '</RmtInf></TxDtls></NtryDtls></Ntry>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
            . '<GrpHdr><MsgId>' . $messageId . '</MsgId></GrpHdr><Stmt><Id>1</Id>'
            . '<Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>EUR</Ccy></Acct>' . $ntry . '</Stmt></BkToCstmrStmt></Document>';
    }

    private function upload(array $ctx, string $bytes, string $name, ?User $as = null): void
    {
        $path = tempnam(sys_get_temp_dir(), 'camt');
        file_put_contents($path, $bytes);
        $this->client->request(
            'POST',
            '/v1/bank_statements/import',
            ['workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122()],
            ['file' => new UploadedFile($path, $name, 'application/xml', null, true)],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt($this->managed($as ?? $ctx['admin'])), 'HTTP_ACCEPT' => 'application/json'],
        );
    }

    /** @return array<string, ?array<string, mixed>> suggestion per end-to-end id */
    private function suggestions(array $ctx, ?string $statementIri = null): array
    {
        $token = $this->jwt($this->managed($ctx['admin']));
        $this->apiGet('/v1/bank_transaction_suggestions?workspace=' . $ctx['ws']->getId()->toRfc4122() . ($statementIri !== null ? '&statement=' . basename($statementIri) : ''), $token);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $out = [];
        foreach ($this->jsonBody()['items'] as $item) {
            $this->em->clear();
            $t = $this->em->find(BankTransaction::class, basename($item['transaction']));
            $out[(string) $t->getEndToEndId()] = $item['suggestion'];
        }

        return $out;
    }

    private function transactionIri(array $ctx, string $e2e): string
    {
        $t = $this->em->getRepository(BankTransaction::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'endToEndId' => $e2e]);
        self::assertNotNull($t, $e2e);

        return '/v1/bank_transactions/' . $t->getId()->toRfc4122();
    }

    /** @param list<array{0: string, 1: int}> $allocations */
    private function book(array $ctx, string $transactionIri, ?string $customerId, array $allocations): void
    {
        $this->apiRequest('POST', $transactionIri . '/book', $this->jwt($this->managed($ctx['admin'])), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'customer' => $customerId === null ? null : '/v1/customers/' . $customerId,
            'allocations' => array_map(static fn (array $a) => ['document' => $a[0], 'amountMinor' => $a[1]], $allocations),
        ], \JSON_THROW_ON_ERROR));
    }

    /** @return list<array{0: string, 1: int}> */
    private static function alloc(?array $suggestion): array
    {
        return array_map(static fn (array $a) => [$a['document'], $a['amountMinor']], $suggestion['allocations'] ?? []);
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('bank' . bin2hex(random_bytes(3)));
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

        return [
            'ws' => $ws, 'admin' => $admin, 'member' => $member,
            'customer' => $this->customer($ws, 'Kunde GmbH'),
            'other' => $this->customer($ws, 'Andere Firma AG'),
        ];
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

    private function postedInvoice(array $ctx, string $net, ?Customer $customer = null): string
    {
        return $this->postedDocument($ctx, 'invoice', $net, $customer);
    }

    private function postedDocument(array $ctx, string $type, string $net, ?Customer $customer = null): string
    {
        $token = $this->jwt($this->managed($ctx['admin']));
        $this->apiRequest('POST', '/v1/business_documents', $token, ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'workspace' => '/v1/workspaces/' . $ctx['ws']->getId()->toRfc4122(),
            'type' => $type,
            'customer' => '/v1/customers/' . ($customer ?? $ctx['customer'])->getId()->toRfc4122(),
            'documentDate' => '2026-12-01',
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $doc = $this->jsonBody()['@id'];
        $this->apiRequest('POST', '/v1/business_document_lines', $token, ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'document' => $doc, 'name' => 'Leistung', 'quantity' => '1', 'unitPriceNet' => $net, 'taxCode' => $this->taxIri($ctx['ws'], 'DE-19'),
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->apiRequest('POST', $doc . '/post', $token, ['CONTENT_TYPE' => 'application/json'], '{}');
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        return $doc;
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
