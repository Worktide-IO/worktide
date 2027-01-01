<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\JsonAttributeAdopter;
use App\Entity\Enum\ProductAttributeInputType as Type;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeGroup;
use App\Entity\ProductAttributeGroupItem;
use App\Entity\ProductAttributeOption;
use App\Entity\ProductAttributeSet;
use App\Entity\User;
use App\Entity\Workspace;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E0d-2 — attribute values on the product: reading, writing, history,
 * the product's set, facets and the move of the old JSON attributes.
 */
final class ProductAttributeValuesTest extends WebTestCase
{
    use TenantFixtureTrait;

    protected function setUp(): void
    {
        $this->bootTenant();
    }

    public function testEveryTypeRoundTripsInItsApiForm(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $farbe = $this->attribute($ws, 'farbe', Type::Select);
        $rot = $this->option($farbe, 'Rot');
        $merkmale = $this->attribute($ws, 'merkmale', Type::Multiselect);
        $a = $this->option($merkmale, 'Leise');
        $b = $this->option($merkmale, 'Sparsam');
        foreach (['name' => Type::Text, 'text' => Type::Textarea, 'stueck' => Type::Number, 'gewicht' => Type::Decimal, 'dicht' => Type::Boolean, 'ab' => Type::Date] as $code => $type) {
            $this->attribute($ws, $code, $type);
        }
        $product = $this->product($ws);

        $this->patchValues($member, $product, [
            ['attribute' => 'name', 'value' => '  Regenfass  '],
            ['attribute' => 'text', 'value' => "Zeile 1\nZeile 2"],
            ['attribute' => 'stueck', 'value' => '12'],
            ['attribute' => 'gewicht', 'value' => '12,50'],
            ['attribute' => 'dicht', 'value' => 'true'],
            ['attribute' => 'ab', 'value' => '2027-02-01'],
            ['attribute' => $this->iri($farbe), 'value' => $this->iri($rot)],
            ['attribute' => 'merkmale', 'value' => [$this->iri($b), $this->iri($a), $this->iri($b)]],
        ]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $values = $this->valuesByCode($this->jsonBody());
        self::assertSame('Regenfass', $values['name']);
        self::assertSame("Zeile 1\nZeile 2", $values['text']);
        self::assertSame(12, $values['stueck']);
        self::assertSame('12.5', $values['gewicht']);
        self::assertTrue($values['dicht']);
        self::assertSame('2027-02-01', $values['ab']);
        self::assertSame($this->iri($rot), $values['farbe']);
        self::assertSame([$this->iri($b), $this->iri($a)], $values['merkmale'], 'order kept, duplicate dropped');

        // Reading again gives the same, and sending it back changes nothing.
        $this->apiGet($this->valuesUri($product), $this->jwt($member));
        $body = $this->jsonBody();
        self::assertSame($values, $this->valuesByCode($body));
        $historyBefore = $this->historyCount($member, $product);
        $this->patchValues($member, $product, array_map(static fn (array $v) => ['attribute' => $v['code'], 'value' => $v['value']], $body['values']));
        self::assertSame(200, $this->responseStatus());
        self::assertSame($historyBefore, $this->historyCount($member, $product));
    }

    public function testHistoryKeepsOldAndNewValueWithPerson(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $this->attribute($ws, 'material');
        $product = $this->product($ws);

        $this->patchValues($member, $product, [['attribute' => 'material', 'value' => 'Holz']]);
        $this->patchValues($member, $product, [['attribute' => 'material', 'value' => 'Stahl']]);
        $this->patchValues($member, $product, [['attribute' => 'material', 'value' => null]]);

        $this->apiGet($this->valuesUri($product) . '/history?attribute=material', $this->jwt($member));
        $history = $this->jsonBody()['member'];
        self::assertCount(3, $history);
        self::assertSame(['Stahl', null], [$history[0]['oldValue'], $history[0]['newValue']]);
        self::assertSame(['Holz', 'Stahl'], [$history[1]['oldValue'], $history[1]['newValue']]);
        self::assertSame([null, 'Holz'], [$history[2]['oldValue'], $history[2]['newValue']]);
        self::assertSame('Mira Member', $history[0]['user']);

        $this->apiGet($this->valuesUri($product), $this->jwt($member));
        self::assertSame([], $this->jsonBody()['values'], 'null removed the value');
    }

    public function testInvalidEntriesRejectTheWholeRequest(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $this->attribute($ws, 'material');
        $this->attribute($ws, 'stueck', Type::Number);
        $this->attribute($ws, 'ab', Type::Date);
        $product = $this->product($ws);

        $this->patchValues($member, $product, [
            ['attribute' => 'material', 'value' => 'Holz'],
            ['attribute' => 'stueck', 'value' => '1.5'],
            ['attribute' => 'ab', 'value' => '2027-02-30'],
            ['attribute' => 'unbekannt', 'value' => 'x'],
            ['attribute' => 'material', 'value' => str_repeat('x', 256)],
            ['attribute' => 'material', 'channel' => 'shop', 'value' => 'x'],
        ]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        $paths = array_column($this->jsonBody()['violations'], 'message', 'propertyPath');
        self::assertSame(['values[1]', 'values[2]', 'values[3]', 'values[4]', 'values[5]'], array_keys($paths));
        self::assertSame('Gib eine ganze Zahl ein.', $paths['values[1]'], 'messages in the user\'s language');
        self::assertSame('Dieser Wert steht doppelt in der Anfrage.', $paths['values[4]']);

        $this->apiGet($this->valuesUri($product), $this->jwt($member));
        self::assertSame([], $this->jsonBody()['values'], 'the valid entry was not written either');
    }

    public function testOptionsMustBelongToTheAttributeAndArchivedOnesOnlyStay(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $farbe = $this->attribute($ws, 'farbe', Type::Select);
        $rot = $this->option($farbe, 'Rot');
        $blau = $this->option($farbe, 'Blau');
        $groesse = $this->attribute($ws, 'groesse', Type::Select);
        $xl = $this->option($groesse, 'XL');
        $product = $this->product($ws);

        $this->patchValues($member, $product, [['attribute' => 'farbe', 'value' => $this->iri($xl)]]);
        self::assertSame(422, $this->responseStatus());

        $this->patchValues($member, $product, [['attribute' => 'farbe', 'value' => $this->iri($rot)]]);
        self::assertSame(200, $this->responseStatus());

        $this->managed($rot)->setIsArchived(true);
        $this->managed($blau)->setIsArchived(true);
        $this->em->flush();

        $this->patchValues($member, $product, [['attribute' => 'farbe', 'value' => $this->iri($rot)]]);
        self::assertSame(200, $this->responseStatus(), 'an archived option may stay selected');
        $this->patchValues($member, $product, [['attribute' => 'farbe', 'value' => $this->iri($blau)]]);
        self::assertSame(422, $this->responseStatus(), 'but cannot be newly chosen');
        self::assertStringContainsString('Blau', $this->rawBody());
    }

    public function testArchivedAttributesAreHiddenAndReadOnly(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $alt = $this->attribute($ws, 'alt');
        $product = $this->product($ws);
        $this->patchValues($member, $product, [['attribute' => 'alt', 'value' => 'bleibt']]);

        $this->managed($alt)->setIsArchived(true);
        $this->em->flush();

        $this->apiGet($this->valuesUri($product), $this->jwt($member));
        self::assertSame([], $this->jsonBody()['values']);
        $this->apiGet($this->valuesUri($product) . '?includeArchived=1', $this->jwt($member));
        self::assertSame(['alt' => 'bleibt'], $this->valuesByCode($this->jsonBody()), 'kept, only hidden');

        $this->patchValues($member, $product, [['attribute' => 'alt', 'value' => 'neu']]);
        self::assertSame(422, $this->responseStatus());
    }

    public function testChannelAndLocaleOnlyWhereTheAttributeHasThem(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $titel = $this->attribute($ws, 'titel');
        $this->managed($titel)->setIsTranslatable(true)->setIsChannelScoped(true);
        $this->em->flush();
        $product = $this->product($ws);

        $this->patchValues($member, $product, [
            ['attribute' => 'titel', 'value' => 'Regentonne'],
            ['attribute' => 'titel', 'locale' => 'en', 'value' => 'Rain barrel'],
            ['attribute' => 'titel', 'channel' => 'kaufland', 'value' => 'Regentonne 300 l'],
        ]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertCount(3, $this->jsonBody()['values']);

        $this->patchValues($member, $product, [['attribute' => 'titel', 'locale' => 'english', 'value' => 'x']]);
        self::assertSame(422, $this->responseStatus());
    }

    public function testAccess(): void
    {
        ['ws' => $ws, 'member' => $member, 'owner' => $owner] = $this->seed();
        $this->attribute($ws, 'material');
        $product = $this->product($ws);

        $guest = $this->makeUser('guest-' . uniqid() . '@example.test');
        $this->makeMember($guest, $this->managed($ws), WorkspaceMemberRole::Guest);
        $stranger = $this->makeUser('stranger-' . uniqid() . '@example.test');
        $other = $this->makeWorkspace('oth' . bin2hex(random_bytes(3)));
        $this->makeMember($stranger, $other, WorkspaceMemberRole::Owner);
        $this->em->flush();
        $foreignAttr = $this->attribute($other, 'material');

        $this->apiGet($this->valuesUri($product), $this->jwt($guest));
        self::assertSame(200, $this->responseStatus(), 'guests may read');
        $this->patchValues($guest, $product, [['attribute' => 'material', 'value' => 'x']]);
        self::assertSame(403, $this->responseStatus(), 'but not write');

        $this->apiGet($this->valuesUri($product), $this->jwt($stranger));
        self::assertSame(404, $this->responseStatus());
        $this->patchValues($stranger, $product, [['attribute' => 'material', 'value' => 'x']]);
        self::assertSame(404, $this->responseStatus());

        // An attribute of another workspace is unknown here, by IRI as well.
        $this->patchValues($owner, $product, [['attribute' => $this->iri($foreignAttr), 'value' => 'x']]);
        self::assertSame(422, $this->responseStatus());
    }

    public function testSetDecidesInSetAndRequiredButNeverDeletesValues(): void
    {
        ['ws' => $ws, 'owner' => $owner, 'member' => $member] = $this->seed();
        $material = $this->attribute($ws, 'material');
        $this->attribute($ws, 'farbe');
        $set = $this->set($ws, 'Tonnen');
        $this->item($this->group($set), $material);
        $this->managed($material)->setIsRequired(true);
        $product = $this->product($ws);
        $this->em->flush();

        $this->patchValues($member, $product, [['attribute' => 'material', 'value' => 'Holz'], ['attribute' => 'farbe', 'value' => 'grün']]);
        self::assertSame(200, $this->responseStatus());
        self::assertSame(null, $this->jsonBody()['attributeSet']);

        $this->apiPatch('/v1/products/' . $product->getId()->toRfc4122(), $this->jwt($owner), ['attributeSet' => $this->iri($set)]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $this->apiGet($this->valuesUri($product), $this->jwt($member));
        $body = $this->jsonBody();
        self::assertSame($this->iri($set), $body['attributeSet']);
        $inSet = array_column($body['values'], 'inSet', 'code');
        self::assertEquals(['material' => true, 'farbe' => false], $inSet, 'outside the set is kept and marked');

        $this->patchValues($member, $product, [['attribute' => 'material', 'value' => null]]);
        self::assertSame(422, $this->responseStatus(), 'required in the set');
        $this->patchValues($member, $product, [['attribute' => 'farbe', 'value' => null]]);
        self::assertSame(200, $this->responseStatus(), 'not in the set, not required');
    }

    public function testSetInUseCannotBeDeletedAndForeignSetIsRejected(): void
    {
        ['ws' => $ws, 'owner' => $owner] = $this->seed();
        $used = $this->set($ws, 'Benutzt');
        $unused = $this->set($ws, 'Frei');
        $product = $this->product($ws);
        $this->managed($product)->setAttributeSet($this->managed($used));
        $this->em->flush();

        $this->apiRequest('DELETE', $this->iri($used), $this->jwt($owner));
        self::assertSame(409, $this->responseStatus());
        self::assertStringContainsString('1', $this->rawBody());
        $this->apiRequest('DELETE', $this->iri($unused), $this->jwt($owner));
        self::assertSame(204, $this->responseStatus());

        $other = $this->makeWorkspace('oth' . bin2hex(random_bytes(3)));
        $this->makeMember($this->managed($owner), $other, WorkspaceMemberRole::Owner);
        $this->em->flush();
        $foreign = $this->set($other, 'Fremd');
        $this->apiPatch('/v1/products/' . $product->getId()->toRfc4122(), $this->jwt($owner), ['attributeSet' => $this->iri($foreign)]);
        self::assertSame(422, $this->responseStatus());
    }

    public function testFacetsAndFilterUseTheValueTables(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $farbe = $this->attribute($ws, 'farbe', Type::Select);
        $this->managed($farbe)->setIsFilterable(true);
        $rot = $this->option($farbe, 'Rot');
        $blau = $this->option($farbe, 'Blau');
        $dicht = $this->attribute($ws, 'dicht', Type::Boolean);
        $this->managed($dicht)->setIsFilterable(true);
        $this->em->flush();
        $p1 = $this->product($ws);
        $p2 = $this->product($ws);
        $p3 = $this->product($ws);
        $this->patchValues($member, $p1, [['attribute' => 'farbe', 'value' => $this->iri($rot)], ['attribute' => 'dicht', 'value' => true]]);
        $this->patchValues($member, $p2, [['attribute' => 'farbe', 'value' => $this->iri($rot)], ['attribute' => 'dicht', 'value' => false]]);
        $this->patchValues($member, $p3, [['attribute' => 'farbe', 'value' => $this->iri($blau)]]);

        $this->apiGet('/v1/product-facets', $this->jwt($member), $this->wsId($ws));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        $facets = array_column($this->jsonBody()['facets']['attributeFacets'], null, 'code');
        self::assertEquals(['Rot' => 2, 'Blau' => 1], array_column($facets['farbe']['values'], 'count', 'label'));
        self::assertEquals(['1' => 1, '0' => 1], array_column($facets['dicht']['values'], 'count', 'value'));

        $rotId = $rot->getId()->toRfc4122();
        $this->apiGet('/v1/products?av[farbe]=' . $rotId, $this->jwt($member), $this->wsId($ws));
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertEqualsCanonicalizing([$p1->getId()->toRfc4122(), $p2->getId()->toRfc4122()], $this->collectionIds());

        $this->apiGet('/v1/products?av[farbe]=' . $rotId . '&av[dicht]=1', $this->jwt($member), $this->wsId($ws));
        self::assertSame([$p1->getId()->toRfc4122()], $this->collectionIds(), 'attributes AND together');

        $this->apiGet('/v1/products?av[farbe][]=' . $rotId . '&av[farbe][]=' . $blau->getId()->toRfc4122(), $this->jwt($member), $this->wsId($ws));
        self::assertCount(3, $this->collectionIds(), 'values of one attribute OR together');
    }

    public function testJsonAttributesAreTakenOverOnceAndNotFacetedTwice(): void
    {
        ['ws' => $ws, 'member' => $member] = $this->seed();
        $long = str_repeat('lang ', 60);
        $p1 = $this->product($ws);
        $p2 = $this->product($ws);
        $this->managed($p1)->setAttributes(['Hersteller' => 'INTEWA', 'Farbe außen' => 'Grün', 'Hinweis' => $long]);
        $this->managed($p2)->setAttributes(['Hersteller' => 'Graf', 'Farbe außen' => 'Grün']);
        // Two more so "Hersteller" groups articles (the facet guard drops mostly-unique values).
        $p3 = $this->product($ws);
        $p4 = $this->product($ws);
        $this->managed($p3)->setAttributes(['Hersteller' => 'INTEWA']);
        $this->managed($p4)->setAttributes(['Hersteller' => 'Graf']);
        $this->em->flush();

        $adopter = self::getContainer()->get(JsonAttributeAdopter::class);
        foreach ([$p1, $p2, $p3, $p4] as $p) {
            $p = $this->managed($p);
            self::assertSame([], $adopter->adopt($p, $p->getAttributes()));
        }

        $codes = array_map(static fn (ProductAttribute $a) => $a->getCode(), $this->em->getRepository(ProductAttribute::class)->findBy(['workspace' => $this->managed($ws)]));
        self::assertEqualsCanonicalizing(['hersteller', 'farbe_aussen', 'hinweis'], $codes);
        $hinweis = $this->em->getRepository(ProductAttribute::class)->findOneBy(['workspace' => $this->managed($ws), 'code' => 'hinweis']);
        self::assertSame(Type::Textarea, $hinweis->getInputType(), 'long text gets a multi-line attribute');
        self::assertSame(JsonAttributeAdopter::DEFAULT_SET, $this->managed($p1)->getAttributeSet()?->getName());

        $this->apiGet($this->valuesUri($p1), $this->jwt($member));
        $values = $this->valuesByCode($this->jsonBody());
        self::assertSame(['INTEWA', 'Grün', trim($long)], [$values['hersteller'], $values['farbe_aussen'], $values['hinweis']]);
        self::assertTrue($this->jsonBody()['values'][0]['inSet']);

        // A second run changes nothing.
        $history = $this->historyCount($member, $p1);
        $p = $this->managed($p1);
        $adopter->adopt($p, $p->getAttributes());
        self::assertSame($history, $this->historyCount($member, $p1));

        // The JSON key "Hersteller" is now the attribute `hersteller`: faceted once.
        $this->apiGet('/v1/product-facets', $this->jwt($member), $this->wsId($ws));
        $facets = $this->jsonBody()['facets'];
        self::assertArrayNotHasKey('Hersteller', (array) $facets['attributes']);
        self::assertContains('hersteller', array_column($facets['attributeFacets'], 'code'));
    }

    public function testDerivedCodes(): void
    {
        self::assertSame('farbe_aussen', JsonAttributeAdopter::code('Farbe außen'));
        self::assertSame('groesse_cm', JsonAttributeAdopter::code('Größe (cm)'));
        self::assertSame('volumen', JsonAttributeAdopter::code('1. Volumen'));
        self::assertMatchesRegularExpression('/^attr_[0-9a-f]{8}$/', JsonAttributeAdopter::code('—'));
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, owner: User, member: User} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('val' . bin2hex(random_bytes(3)));
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $member->setFirstName('Mira')->setLastName('Member')->setPreferredLanguage('de');
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'member' => $member];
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

    private function attribute(Workspace $ws, string $code, Type $type = Type::Text): ProductAttribute
    {
        $a = (new ProductAttribute())->setCode($code)->setName(ucfirst($code))->setInputType($type);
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

    private function set(Workspace $ws, string $name): ProductAttributeSet
    {
        $s = (new ProductAttributeSet())->setName($name);
        $s->setWorkspace($this->managed($ws));
        $this->em->persist($s);
        $this->em->flush();

        return $s;
    }

    private function group(ProductAttributeSet $set): ProductAttributeGroup
    {
        $g = (new ProductAttributeGroup())->setAttributeSet($this->managed($set))->setName('Allgemein');
        $this->em->persist($g);
        $this->em->flush();

        return $g;
    }

    private function item(ProductAttributeGroup $group, ProductAttribute $attribute): void
    {
        $this->em->persist((new ProductAttributeGroupItem())->setGroup($this->managed($group))->setAttribute($this->managed($attribute)));
        $this->em->flush();
    }

    private function product(Workspace $ws): Product
    {
        $p = (new Product())->setName('Artikel')->setSlug('artikel-' . uniqid());
        $p->setWorkspace($this->managed($ws));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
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

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function valuesByCode(array $body): array
    {
        return array_column($body['values'], 'value', 'code');
    }

    private function historyCount(User $user, Product $product): int
    {
        $this->apiGet($this->valuesUri($product) . '/history', $this->jwt($this->managed($user)));

        return \count($this->jsonBody()['member']);
    }

    private function iri(object $entity): string
    {
        $segment = [
            ProductAttribute::class => 'product_attributes',
            ProductAttributeOption::class => 'product_attribute_options',
            ProductAttributeSet::class => 'product_attribute_sets',
        ][$entity::class];

        return '/v1/' . $segment . '/' . $entity->getId()->toRfc4122();
    }

    private function wsId(Workspace $ws): string
    {
        return (string) $ws->getId()?->toRfc4122();
    }
}
