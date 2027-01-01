<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Entity\Customer;
use App\Entity\Enum\CustomerStatus;
use App\Entity\Enum\ProductAttributeInputType as Type;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use App\Entity\TaxCode;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceModule;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E5a — article master data: unit, GTIN and tax code on the article,
 * the variant matrix with inherited values, price lists and the price a new
 * document line takes.
 */
final class ArticleMasterDataTest extends WebTestCase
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

    public function testArticleFields(): void
    {
        $ctx = $this->seed();
        $other = $this->seed();
        $p = $this->product($ctx['ws'], 'Tasse', 'TASSE');
        $iri = '/v1/products/' . $p->getId()->toRfc4122();
        $jwt = $this->jwt($this->managed($ctx['owner']));

        $this->apiPatch($iri, $jwt, ['gtin' => '4006381333932']);
        self::assertSame(422, $this->responseStatus(), 'wrong check digit');
        $this->apiPatch($iri, $jwt, ['gtin' => '400638133393']);
        self::assertSame(422, $this->responseStatus(), '12 digits but no valid UPC');
        $this->apiPatch($iri, $jwt, ['gtin' => '4006381 333931', 'unit' => 'h87', 'taxCode' => $this->taxIri($ctx['ws'], 'DE-7')]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertSame(['4006381333931', 'H87'], [$body['gtin'], $body['unit']]);
        $this->apiPatch($iri, $jwt, ['gtin' => '96385074']);
        self::assertSame(200, $this->responseStatus(), 'EAN-8');

        $this->apiPatch($iri, $jwt, ['taxCode' => $this->taxIri($other['ws'], 'DE-19')]);
        self::assertSame(400, $this->responseStatus(), 'a tax code of another workspace does not even resolve');
        // Writes that bypass the IRI resolver (imports, console) still meet the entity rule.
        $foreignTax = $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($other['ws']), 'code' => 'DE-19']);
        $violations = static::getContainer()->get('validator')->validate($this->managed($p)->setTaxCode($foreignTax));
        self::assertSame(['taxCode'], array_map(static fn ($v) => $v->getPropertyPath(), iterator_to_array($violations)));
        $this->em->refresh($this->managed($p));

        $parent = $this->product($ctx['ws'], 'Andere', 'ANDERE');
        $this->apiPatch($iri, $jwt, ['variantParent' => '/v1/products/' . $parent->getId()->toRfc4122()]);
        $this->em->clear();
        self::assertNull($this->em->find(Product::class, $p->getId())->getVariantParent(), 'only the matrix makes variants');
    }

    public function testVariantMatrix(): void
    {
        $ctx = $this->seed();
        $other = $this->seed();
        $color = $this->attribute($ctx['ws'], 'farbe', Type::Select, axis: true);
        $size = $this->attribute($ctx['ws'], 'groesse', Type::Select, axis: true);
        $material = $this->attribute($ctx['ws'], 'material');
        $red = $this->option($color, 'Rot');
        $blue = $this->option($color, 'Blau');
        $s = $this->option($size, 'S');
        $m = $this->option($size, 'M');
        $parent = $this->product($ctx['ws'], 'Shirt', 'SHIRT');
        $parent->setPriceCents(1990)->setCurrency('EUR')->setUnit('C62')->setTaxCode($this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ctx['ws']), 'code' => 'DE-19']));
        $this->em->flush();
        $this->patchValues($ctx['member'], $parent, [['attribute' => 'material', 'value' => 'Baumwolle']]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $this->matrix($ctx['member'], $parent, [['farbe', [$red, $blue]], ['groesse', [$s]]]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $body = $this->jsonBody();
        self::assertSame(0, $body['existing']);
        self::assertEqualsCanonicalizing(['Shirt – Rot / S', 'Shirt – Blau / S'], array_column($body['created'], 'name'));
        self::assertEqualsCanonicalizing(['SHIRT-ROT-S', 'SHIRT-BLAU-S'], array_column($body['created'], 'sku'));

        // The matrix grows: only the new combinations are added; axis order from the request does not matter.
        $this->matrix($ctx['member'], $parent, [['groesse', [$s, $m]], ['farbe', [$red, $blue]]]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(2, $this->jsonBody()['existing']);
        self::assertEqualsCanonicalizing(['Shirt – Rot / M', 'Shirt – Blau / M'], array_column($this->jsonBody()['created'], 'name'));
        $this->matrix($ctx['member'], $parent, [['farbe', [$red]], ['groesse', [$m]]]);
        self::assertSame(200, $this->responseStatus(), 'nothing new');
        self::assertSame([], $this->jsonBody()['created']);

        $this->apiGet('/v1/products?variantParent=' . $parent->getId()->toRfc4122(), $this->jwt($this->managed($ctx['member'])));
        self::assertSame(4, $this->jsonBody()['totalItems']);
        $this->apiGet('/v1/products?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&exists[variantParent]=false', $this->jwt($this->managed($ctx['member'])));
        self::assertSame(['Shirt'], array_column($this->jsonBody()['member'], 'name'), 'the catalogue list can hide variants');

        /** @var Product $variant */
        $variant = $this->em->getRepository(Product::class)->findOneBy(['sku' => 'SHIRT-ROT-M']);
        self::assertSame(['C62', 'DE-19', null], [$variant->getUnit(), $variant->getTaxCode()?->getCode(), $variant->getPriceCents()], 'unit and tax code copied, price inherited');

        // Values: own axis values, the parent's material inherited until it has its own.
        $this->apiGet($this->valuesUri($variant), $this->jwt($this->managed($ctx['member'])));
        $values = array_column($this->jsonBody()['values'], null, 'code');
        self::assertSame('/v1/product_attribute_options/' . $red->getId()->toRfc4122(), $values['farbe']['value']);
        self::assertFalse($values['farbe']['inherited']);
        self::assertSame(['Baumwolle', true], [$values['material']['value'], $values['material']['inherited']]);
        $this->patchValues($ctx['member'], $variant, [['attribute' => 'material', 'value' => 'Leinen']]);
        $values = array_column($this->jsonBody()['values'], null, 'code');
        self::assertSame(['Leinen', false], [$values['material']['value'], $values['material']['inherited']]);

        // The axis order follows the attribute positions; recognising existing combinations must not depend on it.
        $this->managed($color)->setPosition(5);
        $this->em->flush();
        $this->matrix($ctx['member'], $parent, [['farbe', [$red]], ['groesse', [$m]]]);
        self::assertSame(200, $this->responseStatus(), 'still nothing new when the positions reorder the axes');

        // An archived attribute is no longer inherited, unless archived values are asked for.
        $blueM = $this->em->getRepository(Product::class)->findOneBy(['sku' => 'SHIRT-BLAU-M']);
        $this->managed($material)->setIsArchived(true);
        $this->em->flush();
        $this->apiGet($this->valuesUri($blueM), $this->jwt($this->managed($ctx['member'])));
        self::assertArrayNotHasKey('material', array_column($this->jsonBody()['values'], null, 'code'));
        $this->apiGet($this->valuesUri($blueM) . '?includeArchived=1', $this->jwt($this->managed($ctx['member'])));
        self::assertTrue(array_column($this->jsonBody()['values'], null, 'code')['material']['inherited']);
        $this->managed($material)->setIsArchived(false);
        $this->em->flush();

        // What the matrix refuses.
        $this->matrix($ctx['member'], $parent, [['material', []]]);
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('keine Variantenachse', $this->jsonBody()['detail']);
        $this->matrix($ctx['member'], $parent, [['farbe', []]]);
        self::assertSame(422, $this->responseStatus(), 'an axis without options');
        $this->matrix($ctx['member'], $parent, [['farbe', [$s]]]);
        self::assertSame(422, $this->responseStatus(), 'an option of another axis');
        $this->matrix($ctx['member'], $variant, [['farbe', [$red]]]);
        self::assertSame(422, $this->responseStatus());
        self::assertStringContainsString('keine eigenen Varianten', $this->jsonBody()['detail']);
        $this->matrix($ctx['guest'], $parent, [['farbe', [$red]]]);
        self::assertSame(403, $this->responseStatus(), 'no catalogue permission');
        $this->matrix($other['owner'], $parent, [['farbe', [$red]]]);
        self::assertSame(404, $this->responseStatus(), 'another workspace');

        // A parent with live variants cannot go to the trash.
        $this->apiRequest('DELETE', '/v1/products/' . $parent->getId()->toRfc4122(), $this->jwt($this->managed($ctx['owner'])));
        self::assertSame(409, $this->responseStatus());
        foreach ($this->em->getRepository(Product::class)->findBy(['variantParent' => $this->managed($parent)]) as $v) {
            $this->apiRequest('DELETE', '/v1/products/' . $v->getId()->toRfc4122(), $this->jwt($this->managed($ctx['owner'])));
            self::assertSame(204, $this->responseStatus());
        }
        $this->apiRequest('DELETE', '/v1/products/' . $parent->getId()->toRfc4122(), $this->jwt($this->managed($ctx['owner'])));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
    }

    public function testPriceLists(): void
    {
        $ctx = $this->seed();
        $color = $this->attribute($ctx['ws'], 'farbe', Type::Select, axis: true);
        $red = $this->option($color, 'Rot');
        $blue = $this->option($color, 'Blau');
        $parent = $this->product($ctx['ws'], 'Shirt', 'SHIRT');
        $parent->setPriceCents(1990)->setCurrency('EUR');
        $this->em->flush();
        $this->matrix($ctx['member'], $parent, [['farbe', [$red, $blue]]]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $redV = $this->em->getRepository(Product::class)->findOneBy(['sku' => 'SHIRT-ROT']);
        $blueV = $this->em->getRepository(Product::class)->findOneBy(['sku' => 'SHIRT-BLAU']);
        $redV->setPriceCents(2190);
        $this->em->flush();

        $jwt = $this->jwt($this->managed($ctx['member']));
        $this->apiRequest('POST', '/v1/price_lists', $jwt, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Händler', 'currency' => 'eur'], \JSON_THROW_ON_ERROR));
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $list = $this->jsonBody()['@id'];
        $this->apiRequest('POST', '/v1/price_lists', $jwt, ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Händler'], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'name taken');

        // The 5-step comes after the 10-step on purpose: the best step is chosen by quantity, not by order.
        foreach ([[$parent, '1', 1500], [$parent, '10', 1200], [$parent, '5', 1300], [$redV, '1', 1700]] as [$product, $min, $price]) {
            $this->apiRequest('POST', '/v1/price_list_entries', $jwt, ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
                'priceList' => $list, 'product' => '/v1/products/' . $product->getId()->toRfc4122(), 'minQuantity' => $min, 'priceMinor' => $price,
            ], \JSON_THROW_ON_ERROR));
            self::assertSame(201, $this->responseStatus(), $this->rawBody());
        }
        $this->apiRequest('POST', '/v1/price_list_entries', $jwt, ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'priceList' => $list, 'product' => '/v1/products/' . $parent->getId()->toRfc4122(), 'minQuantity' => '10.0', 'priceMinor' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'the same step twice');
        $this->apiRequest('POST', '/v1/price_list_entries', $jwt, ['CONTENT_TYPE' => 'application/ld+json'], json_encode([
            'priceList' => $list, 'product' => '/v1/products/' . $parent->getId()->toRfc4122(), 'minQuantity' => '0', 'priceMinor' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertSame(422, $this->responseStatus(), 'minimum quantity 0');

        $dealer = $this->customer($ctx['ws'], 'Händler GmbH');
        $this->apiPatch('/v1/customers/' . $dealer->getId()->toRfc4122(), $this->jwt($this->managed($ctx['owner'])), ['priceList' => $list]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $walkIn = $this->customer($ctx['ws'], 'Laufkunde');

        $price = fn (Product $p, ?Customer $c, string $qty = '1', string $currency = 'EUR', ?string $date = null) => $this->price($ctx, $p, $c, $qty, $currency, $date);
        self::assertSame([1700, 'price_list', 'Händler'], $price($redV, $dealer), 'the variant\'s own entry');
        self::assertSame([1700, 'price_list', 'Händler'], $price($redV, $dealer, '20'), 'its own entries win over the parent\'s steps');
        self::assertSame([1500, 'price_list', 'Händler'], $price($blueV, $dealer, '4.5'), 'the parent\'s entry for a variant without one');
        self::assertSame([1200, 'price_list', 'Händler'], $price($blueV, $dealer, '10'), 'graduated');
        self::assertSame([1300, 'price_list', 'Händler'], $price($blueV, $dealer, '7'), 'the step reached');
        self::assertSame([1200, 'price_list', 'Händler'], $price($blueV, $dealer, '12'), 'the highest step reached');
        self::assertSame([2190, 'product', null], $price($redV, $walkIn), 'no list: the variant\'s own price');
        self::assertSame([1990, 'parent', null], $price($blueV, $walkIn), 'no own price: the parent\'s');
        self::assertSame([null, null, null], $price($blueV, $dealer, '1', 'CHF'), 'no list and no price in CHF');
        self::assertSame([null, null, null], $price($blueV, null, '1', 'CHF'));

        $this->apiPatch($list, $jwt, ['validTo' => '2020-12-31']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([1990, 'parent', null], $price($blueV, $dealer), 'an expired list is ignored');
        self::assertSame([1500, 'price_list', 'Händler'], $price($blueV, $dealer, '1', 'EUR', '2020-06-01'), 'the document date decides');
        self::assertSame([1500, 'price_list', 'Händler'], $price($blueV, $dealer, '1', 'EUR', '2020-06-01T00:00:00+02:00'), 'a timestamp counts by its day');
        $this->apiPatch($list, $jwt, ['validFrom' => '2021-01-01']);
        self::assertSame(422, $this->responseStatus(), 'ends before it starts');
        $this->apiPatch($list, $jwt, ['validTo' => null, 'active' => false]);
        self::assertSame([1990, 'parent', null], $price($blueV, $dealer), 'a list switched off is ignored');

        // The line also takes unit and tax code.
        $this->apiGet('/v1/product_prices?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&products[]=' . $redV->getId()->toRfc4122() . '&quantity=0', $jwt);
        self::assertSame(422, $this->responseStatus());

        // Permissions.
        $this->apiRequest('POST', '/v1/price_lists', $this->jwt($this->managed($ctx['guest'])), ['CONTENT_TYPE' => 'application/ld+json'], json_encode(['workspace' => $this->wsIri($ctx['ws']), 'name' => 'Gast'], \JSON_THROW_ON_ERROR));
        self::assertSame(403, $this->responseStatus());
        $other = $this->seed();
        $this->apiGet('/v1/product_prices?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&products[]=' . $redV->getId()->toRfc4122(), $this->jwt($this->managed($other['owner'])));
        self::assertSame(404, $this->responseStatus());
        $foreign = $this->customer($other['ws'], 'Fremd');
        $this->apiGet('/v1/product_prices?workspace=' . $ctx['ws']->getId()->toRfc4122() . '&products[]=' . $redV->getId()->toRfc4122() . '&customer=' . $foreign->getId()->toRfc4122(), $jwt);
        self::assertSame(422, $this->responseStatus(), 'a customer of another workspace');
    }

    /** @return array{0: ?int, 1: ?string, 2: ?string} */
    private function price(array $ctx, Product $p, ?Customer $c, string $qty, string $currency, ?string $date): array
    {
        $q = http_build_query(array_filter([
            'workspace' => $ctx['ws']->getId()->toRfc4122(),
            'products' => [$p->getId()->toRfc4122()],
            'customer' => $c?->getId()->toRfc4122(),
            'quantity' => $qty,
            'currency' => $currency,
            'date' => $date,
        ]));
        $this->apiGet('/v1/product_prices?' . $q, $this->jwt($this->managed($ctx['member'])));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $row = $this->jsonBody()['member'][0];

        return [$row['priceMinor'], $row['source'], $row['priceList']];
    }

    private function seed(): array
    {
        $ws = $this->makeWorkspace('art' . bin2hex(random_bytes(3)));
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $guest = $this->makeUser('guest-' . uniqid() . '@example.test');
        foreach ([$owner, $member, $guest] as $u) {
            $u->setPreferredLanguage('de');
        }
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->makeMember($guest, $ws, WorkspaceMemberRole::Guest);
        $this->em->flush();
        $m = (new WorkspaceModule())->setCode(WorkspaceModuleCode::Sales);
        $m->setWorkspace($ws);
        $this->em->persist($m);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member, 'guest' => $guest];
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

    private function attribute(Workspace $ws, string $code, Type $type = Type::Text, bool $axis = false): ProductAttribute
    {
        $a = (new ProductAttribute())->setCode($code)->setName(ucfirst($code))->setInputType($type)->setIsVariantAxis($axis);
        $a->setWorkspace($this->managed($ws));
        $this->em->persist($a);
        $this->em->flush();

        return $a;
    }

    private function option(ProductAttribute $attr, string $name): ProductAttributeOption
    {
        $o = (new ProductAttributeOption())->setAttribute($this->managed($attr))->setName($name);
        $this->em->persist($o);
        $this->em->flush();

        return $o;
    }

    private function product(Workspace $ws, string $name, string $sku): Product
    {
        $p = (new Product())->setName($name)->setSlug(strtolower($sku) . '-' . uniqid())->setSku($sku);
        $p->setWorkspace($this->managed($ws));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function customer(Workspace $ws, string $name): Customer
    {
        $c = (new Customer())->setWorkspace($this->managed($ws))->setName($name)->setIsCompany(true)->setStatus(CustomerStatus::Active);
        $this->em->persist($c);
        $this->em->flush();

        return $c;
    }

    /** @param list<array{0: string, 1: list<ProductAttributeOption>}> $axes */
    private function matrix(User $user, Product $parent, array $axes): void
    {
        $this->apiRequest('POST', '/v1/product_variants', $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], json_encode([
            'product' => '/v1/products/' . $parent->getId()->toRfc4122(),
            'axes' => array_map(static fn (array $a) => ['attribute' => $a[0], 'options' => array_map(static fn (ProductAttributeOption $o) => '/v1/product_attribute_options/' . $o->getId()->toRfc4122(), $a[1])], $axes),
        ], \JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $values */
    private function patchValues(User $user, Product $product, array $values): void
    {
        $this->apiRequest('PATCH', $this->valuesUri($product), $this->jwt($this->managed($user)), ['CONTENT_TYPE' => 'application/json'], json_encode(['values' => $values], \JSON_THROW_ON_ERROR));
    }

    private function valuesUri(Product $product): string
    {
        return '/v1/products/' . $product->getId()->toRfc4122() . '/attribute_values';
    }

    private function taxIri(Workspace $ws, string $code): string
    {
        return '/v1/tax_codes/' . $this->em->getRepository(TaxCode::class)->findOneBy(['workspace' => $this->managed($ws), 'code' => $code])->getId()->toRfc4122();
    }

    private function wsIri(Workspace $ws): string
    {
        return '/v1/workspaces/' . $ws->getId()->toRfc4122();
    }
}
