<?php

declare(strict_types=1);

namespace App\Tests\Functional\Erp;

use App\Entity\Customer;
use App\Entity\Enum\PartnerAddressType;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\PartnerAddress;
use App\Entity\PaymentTerm;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E0c — partner master data: payment terms, debtor/creditor numbers,
 * VAT id, additional billing/shipping addresses.
 */
final class PartnersTest extends WebTestCase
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

    // --- payment terms --------------------------------------------------------

    public function testSalesAndPurchasingTogetherProvisionTermsOnce(): void
    {
        $ctx = $this->seed();
        foreach ([WorkspaceModuleCode::Inventory, WorkspaceModuleCode::Sales, WorkspaceModuleCode::Purchasing] as $code) {
            $m = (new WorkspaceModule())->setCode($code);
            $m->setWorkspace($ctx['ws']);
            $this->em->persist($m);
        }
        $this->em->flush(); // one flush: both modules on at once

        $codes = array_map(static fn (PaymentTerm $t) => $t->getCode(), $this->terms($ctx['ws']));
        sort($codes);
        self::assertSame(['NETTO-14', 'NETTO-30', 'SKONTO-2-14-30', 'SOFORT'], $codes);
    }

    public function testTermsAreHiddenWhileNeitherModuleIsOn(): void
    {
        $ctx = $this->seed();
        $this->apiGet('/v1/payment_terms', $this->jwt($ctx['owner']), $this->wsId($ctx['ws']));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([], $this->collectionIds());

        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $this->apiGet('/v1/payment_terms', $this->jwt($ctx['member']), $this->wsId($ctx['ws']));
        self::assertCount(4, $this->collectionIds());
    }

    public function testAdminAddsTermMemberCannot(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $payload = ['code' => 'NETTO-60', 'name' => '60 Tage netto', 'netDays' => 60];

        $this->postJson($ctx['member'], '/v1/payment_terms', $ctx['ws'], $payload);
        self::assertSame(403, $this->responseStatus(), $this->rawBody());

        $this->postJson($ctx['admin'], '/v1/payment_terms', $ctx['ws'], $payload);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidTerms(): iterable
    {
        yield 'percent without days' => [['netDays' => 30, 'discountPercent' => '2'], 'discountDays'];
        yield 'days without percent' => [['netDays' => 30, 'discountDays' => 10], 'discountPercent'];
        yield 'discount period not shorter' => [['netDays' => 14, 'discountPercent' => '2', 'discountDays' => 14], 'discountDays'];
        yield 'negative net days' => [['netDays' => -1], 'netDays'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidTerms')]
    public function testInvalidTermIsRejected(array $payload, string $path): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $this->postJson($ctx['owner'], '/v1/payment_terms', $ctx['ws'], ['code' => 'X', 'name' => 'X'] + $payload);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertContains($path, array_column($this->jsonBody()['violations'] ?? [], 'propertyPath'));
    }

    public function testTermsCannotBeDeleted(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $term = $this->terms($ctx['ws'])[0];
        $this->apiRequest('DELETE', '/v1/payment_terms/' . $term->getId()?->toRfc4122(), $this->jwt($ctx['owner']));
        self::assertSame(405, $this->responseStatus());
    }

    // --- customer master data -------------------------------------------------

    public function testVatIdIsNormalisedAndChecked(): void
    {
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Acme');

        $this->apiPatch($this->iri($customer), $this->jwt($ctx['admin']), ['vatId' => 'DE 136 695 970']);
        self::assertSame(422, $this->responseStatus(), 'wrong check digit');
        self::assertSame('vatId', $this->jsonBody()['violations'][0]['propertyPath'] ?? null);

        $this->apiPatch($this->iri($customer), $this->jwt($ctx['admin']), ['vatId' => 'CHE-116.281.710 MWST']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('CHE116281710', $this->jsonBody()['vatId']);
    }

    public function testInvalidLegacyVatIdDoesNotBlockOtherEdits(): void
    {
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Altbestand');
        // Imported before validation existed.
        $this->em->getConnection()->executeStatement(
            'UPDATE customers SET vat_id = :v WHERE id = :id',
            ['v' => 'DE136695970', 'id' => $customer->getId()?->toBinary()], // wrong check digit
        );
        $this->em->clear(); // the shared entity manager would still hold vatId = null

        $this->apiPatch($this->iri($customer), $this->jwt($ctx['admin']), ['phone' => '+49 6151 0']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame('DE136695970', $this->jsonBody()['vatId'], 'left as it was');
    }

    public function testDebtorAndCreditorNumbersAreUniquePerWorkspace(): void
    {
        $ctx = $this->seed();
        $first = $this->customer($ctx['ws'], 'Erster');
        $first->setCustomerNumber('10001')->setSupplierNumber('70001');
        $second = $this->customer($ctx['ws'], 'Zweiter');
        $other = $this->makeWorkspace('erp-other');
        $otherOwner = $this->makeUser('o-' . uniqid() . '@example.test');
        $this->makeMember($otherOwner, $other, WorkspaceMemberRole::Owner);
        $foreign = $this->customer($other, 'Fremd');
        $this->em->flush();

        $this->apiPatch($this->iri($second), $this->jwt($ctx['admin']), ['customerNumber' => '10001']);
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('Erster', $this->rawBody());

        $this->apiPatch($this->iri($second), $this->jwt($ctx['admin']), ['supplierNumber' => '70001']);
        self::assertSame(422, $this->responseStatus());
        $this->em->clear(); // drop the rejected values the shared entity manager still holds

        // Another workspace may use the same numbers.
        $this->apiPatch($this->iri($foreign), $this->jwt($otherOwner), ['customerNumber' => '10001']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        // A deleted partner frees its number.
        $this->em->getConnection()->executeStatement(
            'UPDATE customers SET deleted_at = NOW() WHERE id = ?',
            [$first->getId()?->toBinary()],
        );
        $this->apiPatch($this->iri($second), $this->jwt($ctx['admin']), ['customerNumber' => '10001']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    public function testPaymentTermMustComeFromSameWorkspaceAndBeActive(): void
    {
        $ctx = $this->seed();
        $this->enableModule($ctx['ws'], WorkspaceModuleCode::Sales);
        $customer = $this->customer($ctx['ws'], 'Kunde');

        // The admin also owns a second workspace with its own terms.
        $other = $this->makeWorkspace('erp-second');
        $this->makeMember($ctx['admin'], $other, WorkspaceMemberRole::Owner);
        $this->enableModule($other, WorkspaceModuleCode::Sales);
        $foreignTerm = $this->terms($other)[0];

        $this->apiPatch($this->iri($customer), $this->jwt($ctx['admin']), ['paymentTerm' => '/v1/payment_terms/' . $foreignTerm->getId()?->toRfc4122()]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());

        $own = $this->terms($ctx['ws'])[0];
        $own->setActive(false);
        $this->em->flush();
        $this->apiPatch($this->iri($customer), $this->jwt($ctx['admin']), ['paymentTerm' => '/v1/payment_terms/' . $own->getId()?->toRfc4122()]);
        self::assertSame(422, $this->responseStatus(), 'switched-off term');

        $active = $this->terms($ctx['ws'])[1];
        $this->apiPatch($this->iri($customer), $this->jwt($ctx['admin']), [
            'paymentTerm' => '/v1/payment_terms/' . $active->getId()?->toRfc4122(),
            'supplierPaymentTerm' => '/v1/payment_terms/' . $active->getId()?->toRfc4122(),
            'defaultCurrency' => 'chf',
            'taxNumber' => ' 007/123/45678 ',
        ]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertSame('CHF', $body['defaultCurrency']);
        self::assertSame('007/123/45678', $body['taxNumber']);
    }

    // --- addresses ------------------------------------------------------------

    public function testFirstAddressBecomesPreferredAndOnlyOneStaysPreferred(): void
    {
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Versand GmbH');

        $this->postAddress($ctx['admin'], $customer, ['type' => 'shipping', 'label' => 'Lager Nord']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertTrue($this->jsonBody()['preferred'], 'first of its type');
        $first = $this->jsonBody()['@id'];

        $this->postAddress($ctx['admin'], $customer, ['type' => 'shipping', 'label' => 'Lager Süd']);
        self::assertFalse($this->jsonBody()['preferred']);
        $second = $this->jsonBody()['@id'];

        $this->postAddress($ctx['admin'], $customer, ['type' => 'billing']);
        self::assertTrue($this->jsonBody()['preferred'], 'billing is counted separately');

        $this->apiPatch($second, $this->jwt($ctx['admin']), ['preferred' => true]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $this->em->clear();
        $shipping = $this->em->getRepository(PartnerAddress::class)->findBy(['customer' => $customer->getId(), 'type' => PartnerAddressType::Shipping]);
        $preferred = array_values(array_filter($shipping, static fn (PartnerAddress $a) => $a->isPreferred()));
        self::assertCount(1, $preferred);
        self::assertSame($second, '/v1/partner_addresses/' . $preferred[0]->getId()?->toRfc4122());
        self::assertNotSame($first, $second);
    }

    public function testAddressFollowsItsPartnersWorkspace(): void
    {
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Kunde');
        $other = $this->makeWorkspace('erp-elsewhere');
        $this->makeMember($ctx['admin'], $other, WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->postAddress($ctx['admin'], $customer, [], $other);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        $address = $this->em->getRepository(PartnerAddress::class)->findOneBy(['customer' => $customer->getId()]);
        self::assertNotNull($address);
        self::assertTrue($address->getWorkspace()->getId()?->equals($ctx['ws']->getId()), 'workspace taken from the partner');
    }

    public function testOutsiderCannotAddOrReadAddresses(): void
    {
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Kunde');
        $outsiderWs = $this->makeWorkspace('erp-outside');
        $outsider = $this->makeUser('x-' . uniqid() . '@example.test');
        $this->makeMember($outsider, $outsiderWs, WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->postAddress($outsider, $customer, [], $outsiderWs);
        self::assertContains($this->responseStatus(), [400, 403, 404, 422], $this->rawBody());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM partner_addresses WHERE customer_id = ?',
            [$customer->getId()?->toBinary()],
        ));

        $this->postAddress($ctx['admin'], $customer, []);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $iri = $this->jsonBody()['@id'];
        $this->apiGet($iri, $this->jwt($outsider));
        self::assertContains($this->responseStatus(), [403, 404]);
        $this->apiGet('/v1/partner_addresses', $this->jwt($outsider), $this->wsId($outsiderWs));
        self::assertSame([], $this->collectionIds());
        $this->apiRequest('DELETE', $iri, $this->jwt($outsider));
        self::assertContains($this->responseStatus(), [403, 404]);
    }

    public function testMemberMayReadButNotChangeAddresses(): void
    {
        // Same rule as the partner record itself: editing needs workspace EDIT.
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Kunde');
        $this->postAddress($ctx['member'], $customer, []);
        self::assertSame(403, $this->responseStatus());

        $this->postAddress($ctx['admin'], $customer, []);
        $iri = $this->jsonBody()['@id'];
        $this->apiGet($iri, $this->jwt($ctx['member']));
        self::assertSame(200, $this->responseStatus());
        $this->apiPatch($iri, $this->jwt($ctx['member']), ['city' => 'Berlin']);
        self::assertSame(403, $this->responseStatus());
        $this->apiRequest('DELETE', $iri, $this->jwt($ctx['member']));
        self::assertSame(403, $this->responseStatus());
    }

    public function testAddressNeedsCountryAndLines(): void
    {
        $ctx = $this->seed();
        $customer = $this->customer($ctx['ws'], 'Kunde');
        $this->postAddress($ctx['admin'], $customer, ['country' => 'XX', 'city' => '']);
        self::assertSame(422, $this->responseStatus());
        $paths = array_column($this->jsonBody()['violations'] ?? [], 'propertyPath');
        self::assertContains('country', $paths);
        self::assertContains('city', $paths);
    }

    // --- helpers --------------------------------------------------------------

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

    private function enableModule(Workspace $ws, WorkspaceModuleCode $code): void
    {
        $module = (new WorkspaceModule())->setCode($code);
        $module->setWorkspace($ws);
        $this->em->persist($module);
        $this->em->flush();
    }

    /** @return list<PaymentTerm> */
    private function terms(Workspace $ws): array
    {
        return $this->em->getRepository(PaymentTerm::class)->findBy(['workspace' => $ws], ['position' => 'ASC']);
    }

    private function customer(Workspace $ws, string $name): Customer
    {
        $customer = $this->makeCustomer($ws, $name);
        $this->em->flush();

        return $customer;
    }

    private function iri(Customer $customer): string
    {
        return '/v1/customers/' . $customer->getId()?->toRfc4122();
    }

    private function wsId(Workspace $ws): string
    {
        return (string) $ws->getId()?->toRfc4122();
    }

    /** @param array<string, mixed> $payload */
    private function postJson(User $user, string $uri, Workspace $ws, array $payload): void
    {
        $this->apiRequest('POST', $uri, $this->jwt($user), [
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode(['workspace' => '/v1/workspaces/' . $ws->getId()?->toRfc4122()] + $payload, \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $overrides */
    private function postAddress(User $user, Customer $customer, array $overrides, ?Workspace $claimedWorkspace = null): void
    {
        $this->postJson($user, '/v1/partner_addresses', $claimedWorkspace ?? $customer->getWorkspace(), $overrides + [
            'customer' => $this->iri($customer),
            'type' => 'billing',
            'addressLine1' => 'Hauptstraße 1',
            'zip' => '64283',
            'city' => 'Darmstadt',
            'country' => 'de',
        ]);
    }
}
