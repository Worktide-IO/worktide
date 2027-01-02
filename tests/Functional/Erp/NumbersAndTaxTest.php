<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\Enum\BusinessDocumentType;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\NumberRange;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Erp\NumberAllocator;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E0b — number ranges, tax codes, and the module gate that hides ERP
 * data while its module is off.
 */
final class NumbersAndTaxTest extends WebTestCase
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

    // --- provisioning ---------------------------------------------------------

    public function testEnablingSalesProvisionsRangesAndTaxCodes(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);

        $types = array_map(static fn (NumberRange $r) => $r->getDocumentType(), $this->ranges($ctx['ws']));
        self::assertContains(BusinessDocumentType::Invoice, $types);
        self::assertContains(BusinessDocumentType::Quote, $types);
        self::assertNotContains(BusinessDocumentType::PurchaseOrder, $types, 'purchase ranges come with purchasing');

        $codes = $this->taxCodes($ctx['ws']);
        self::assertSame('19.00', $codes['DE-19']->getRatePercent());
        self::assertSame('20.00', $codes['AT-20']->getRatePercent());
        self::assertSame('8.10', $codes['CH-8.1']->getRatePercent());
        self::assertSame('2024-01-01', $codes['CH-8.1']->getValidFrom()?->format('Y-m-d'));
    }

    public function testReEnablingKeepsOwnChanges(): void
    {
        $ctx = $this->seed();
        $sales = $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $this->taxCodes($ctx['ws'])['DE-7']->setName('Ermäßigt (Bücher)');
        $invoice = $this->range($ctx['ws'], BusinessDocumentType::Invoice)->setPattern('R{YY}{#####}');
        $this->em->flush();

        $sales->setEnabled(false);
        $this->em->flush();
        $sales->setEnabled(true);
        $this->em->flush();

        self::assertSame('Ermäßigt (Bücher)', $this->taxCodes($ctx['ws'])['DE-7']->getName());
        self::assertSame('R{YY}{#####}', $this->range($ctx['ws'], BusinessDocumentType::Invoice)->getPattern());
        self::assertCount(\count(BusinessDocumentType::cases()) - 2, $this->ranges($ctx['ws']));
        self::assertSame($invoice->getId()?->toRfc4122(), $this->range($ctx['ws'], BusinessDocumentType::Invoice)->getId()?->toRfc4122());
    }

    public function testPurchasingProvisionsPurchaseRanges(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Inventory);
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Purchasing);

        $types = array_map(static fn (NumberRange $r) => $r->getDocumentType(), $this->ranges($ctx['ws']));
        self::assertEqualsCanonicalizing([BusinessDocumentType::PurchaseOrder, BusinessDocumentType::GoodsReceipt], $types);
        // Purchase order lines carry tax codes too (E6b).
        self::assertGreaterThan(0, \count($this->taxCodes($ctx['ws'])), 'purchase lines need tax codes');
    }

    // --- allocation -------------------------------------------------------------

    public function testAllocatorHandsOutSequentialNumbers(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $allocator = $this->allocator();

        $date = new \DateTimeImmutable('2027-02-01');
        // bootTenant() already opened the test transaction, as a posting would.
        self::assertSame('RE-2027-00001', $allocator->allocate($ctx['ws'], BusinessDocumentType::Invoice, $date));
        self::assertSame('RE-2027-00002', $allocator->allocate($ctx['ws'], BusinessDocumentType::Invoice, $date));
        self::assertSame('AN-2027-00001', $allocator->allocate($ctx['ws'], BusinessDocumentType::Quote, $date), 'each type counts on its own');
    }

    public function testAllocatorReadsTheLockedRowNotTheCache(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice);
        // Another process advanced the counter behind the identity map's back.
        $this->em->getConnection()->executeStatement(
            'UPDATE number_ranges SET next_number = 50, current_period = ? WHERE id = ?',
            ['2027', $range->getId()?->toBinary()],
        );

        $number = $this->allocator()
            ->allocate($ctx['ws'], BusinessDocumentType::Invoice, new \DateTimeImmutable('2027-02-01'));
        self::assertSame('RE-2027-00050', $number);
    }

    public function testAllocatorWithoutRangeFails(): void
    {
        $ctx = $this->seed();
        $this->expectException(\DomainException::class);
        $this->allocator()
            ->allocate($ctx['ws'], BusinessDocumentType::Invoice, new \DateTimeImmutable());
    }

    // --- module gate ------------------------------------------------------------

    public function testErpDataIsHiddenWhileModuleIsOff(): void
    {
        $ctx = $this->seed();
        $sales = $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $code = $this->taxCodes($ctx['ws'])['DE-19'];

        $this->apiGet($this->wsQuery('/v1/tax_codes', $ctx['ws']), $this->jwt($ctx['member']));
        self::assertCount(\count($this->taxCodes($ctx['ws'])), $this->jsonBody()['member']);

        $sales->setEnabled(false);
        $this->em->flush();

        $this->apiGet($this->wsQuery('/v1/tax_codes', $ctx['ws']), $this->jwt($ctx['member']));
        self::assertSame([], $this->jsonBody()['member']);
        $this->apiGet('/v1/tax_codes/' . $code->getId()?->toRfc4122(), $this->jwt($ctx['owner']));
        self::assertSame(404, $this->responseStatus());
        $this->apiGet($this->wsQuery('/v1/number_ranges', $ctx['ws']), $this->jwt($ctx['owner']));
        self::assertSame([], $this->jsonBody()['member']);
    }

    public function testCannotCreateTaxCodeWhileModuleIsOff(): void
    {
        $ctx = $this->seed();
        $this->postTaxCode($ctx['owner'], $ctx['ws'], ['code' => 'DE-16', 'name' => 'x', 'country' => 'DE', 'category' => 'standard', 'ratePercent' => '16.00']);
        self::assertSame(403, $this->responseStatus());
    }

    // --- number range API ---------------------------------------------------------

    public function testAdminConfiguresRangeAndSeesPreview(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice);

        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['admin']), [
            'pattern' => 'R-{YY}-{####}', 'nextNumber' => 100,
        ]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('R-' . date('y') . '-0001', $this->jsonBody()['preview'], 'a fresh period starts at startNumber');
    }

    public function testNextNumberCannotBeLowered(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice)->setNextNumber(40);
        $this->em->flush();

        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['owner']), ['nextNumber' => 12]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('nextNumber', $this->rawBody());
    }

    public function testResettingRangeNeedsPeriodInPattern(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice);

        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['owner']), ['pattern' => 'RE-{#####}']);
        self::assertSame(422, $this->responseStatus(), 'yearly reset without year would repeat RE-00001 every year');

        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['owner']), ['pattern' => 'RE-{#####}', 'resetPolicy' => 'never']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    public function testInvalidPatternIsRejected(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice);

        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['owner']), ['pattern' => 'RE-{YYYY}']);
        self::assertSame(422, $this->responseStatus());
    }

    public function testMemberMayReadButNotConfigureRanges(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice);

        $this->apiGet('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['member']));
        self::assertSame(200, $this->responseStatus());
        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['member']), ['nextNumber' => 500]);
        self::assertSame(403, $this->responseStatus());
    }

    public function testDocumentTypeOfRangeIsFixed(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $range = $this->range($ctx['ws'], BusinessDocumentType::Invoice);

        $this->apiPatch('/v1/number_ranges/' . $range->getId()?->toRfc4122(), $this->jwt($ctx['owner']), ['documentType' => 'quote']);
        $this->em->clear();
        self::assertSame(BusinessDocumentType::Invoice, $this->em->find(NumberRange::class, $range->getId())?->getDocumentType());
    }

    // --- tax code API ---------------------------------------------------------------

    public function testAdminAddsTaxCode(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);

        $this->postTaxCode($ctx['admin'], $ctx['ws'], [
            'code' => 'DE-16', 'name' => 'Umsatzsteuer 16 % (2020)', 'country' => 'de', 'category' => 'standard',
            'ratePercent' => '16', 'validFrom' => '2020-07-01', 'validTo' => '2020-12-31',
        ]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame('DE', $this->jsonBody()['country']);
        self::assertSame('16.00', $this->jsonBody()['ratePercent']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidTaxCodes(): iterable
    {
        $base = ['code' => 'X-1', 'name' => 'x', 'country' => 'DE', 'category' => 'standard', 'ratePercent' => '10'];
        yield 'zero-rated with rate' => [['category' => 'export', 'ratePercent' => '19'] + $base];
        yield 'standard without rate' => [['ratePercent' => '0'] + $base];
        yield 'rate above 100' => [['ratePercent' => '120'] + $base];
        yield 'unknown country' => [['country' => 'XX'] + $base];
        yield 'validTo before validFrom' => [['validFrom' => '2027-02-01', 'validTo' => '2027-01-01'] + $base];
        yield 'duplicate code' => [['code' => 'DE-19'] + $base];
    }

    /** @param array<string, mixed> $payload */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidTaxCodes')]
    public function testInvalidTaxCodeIsRejected(array $payload): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $this->postTaxCode($ctx['owner'], $ctx['ws'], $payload);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
    }

    public function testMemberCannotChangeTaxCodes(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $code = $this->taxCodes($ctx['ws'])['DE-19'];

        $this->apiPatch('/v1/tax_codes/' . $code->getId()?->toRfc4122(), $this->jwt($ctx['member']), ['ratePercent' => '21.00']);
        self::assertSame(403, $this->responseStatus());
    }

    public function testTaxCodesCannotBeDeletedOnlySwitchedOff(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $code = $this->taxCodes($ctx['ws'])['DE-7'];
        $uri = '/v1/tax_codes/' . $code->getId()?->toRfc4122();

        // Even the owner: posted documents will point at the code they were calculated with.
        $this->apiRequest('DELETE', $uri, $this->jwt($ctx['admin']));
        self::assertSame(405, $this->responseStatus());

        $this->apiPatch($uri, $this->jwt($ctx['admin']), ['active' => false]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertFalse($this->jsonBody()['active']);
    }

    public function testTaxCodesStayInTheirWorkspace(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $outsider = $this->makeUser('outsider-' . uniqid() . '@example.test');
        $own = $this->makeWorkspace('own');
        $this->makeMember($outsider, $own, WorkspaceMemberRole::Owner);
        $this->em->flush();
        $this->enableModule($own, WorkspaceModuleCode::Sales);

        $this->apiGet('/v1/tax_codes', $this->jwt($outsider));
        $ids = array_column($this->jsonBody()['member'], 'id');
        foreach ($this->taxCodes($ctx['ws']) as $code) {
            self::assertNotContains($code->getId()?->toRfc4122(), $ids);
        }

        $victim = $this->taxCodes($ctx['ws'])['DE-19'];
        $this->apiPatch('/v1/tax_codes/' . $victim->getId()?->toRfc4122(), $this->jwt($outsider), ['ratePercent' => '1.00']);
        self::assertContains($this->responseStatus(), [403, 404]);
        $this->postTaxCode($outsider, $ctx['ws'], ['code' => 'EVIL', 'name' => 'x', 'country' => 'DE', 'category' => 'standard', 'ratePercent' => '1']);
        self::assertContains($this->responseStatus(), [400, 403]);
    }

    // --- helpers ------------------------------------------------------------------------

    /** Built by hand: until E1 posts documents nothing injects it, so the container drops it. */
    private function allocator(): NumberAllocator
    {
        $repo = $this->em->getRepository(NumberRange::class);
        self::assertInstanceOf(\App\Repository\NumberRangeRepository::class, $repo);

        return new NumberAllocator($this->em, $repo);
    }

    /** @return array{ws: Workspace, owner: User, admin: User, member: User} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('erp');
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'admin' => $admin, 'member' => $member];
    }

    private function enableModule(Workspace $ws, WorkspaceModuleCode $code): WorkspaceModule
    {
        $module = (new WorkspaceModule())->setCode($code);
        $module->setWorkspace($ws);
        $this->em->persist($module);
        $this->em->flush();

        return $module;
    }

    /** @return list<NumberRange> */
    private function ranges(Workspace $ws): array
    {
        return $this->em->getRepository(NumberRange::class)->findBy(['workspace' => $ws]);
    }

    private function range(Workspace $ws, BusinessDocumentType $type): NumberRange
    {
        $range = $this->em->getRepository(NumberRange::class)->findOneBy(['workspace' => $ws, 'documentType' => $type]);
        self::assertNotNull($range);

        return $range;
    }

    /** @return array<string, TaxCode> */
    private function taxCodes(Workspace $ws): array
    {
        $byCode = [];
        foreach ($this->em->getRepository(TaxCode::class)->findBy(['workspace' => $ws]) as $code) {
            $byCode[$code->getCode()] = $code;
        }

        return $byCode;
    }

    private function wsQuery(string $uri, Workspace $ws): string
    {
        return $uri . '?workspace=/v1/workspaces/' . $ws->getId()?->toRfc4122();
    }

    /** @param array<string, mixed> $payload */
    private function postTaxCode(User $user, Workspace $ws, array $payload): void
    {
        $this->apiRequest('POST', '/v1/tax_codes', $this->jwt($user), [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode(['workspace' => '/v1/workspaces/' . $ws->getId()?->toRfc4122()] + $payload, \JSON_THROW_ON_ERROR));
    }
}
