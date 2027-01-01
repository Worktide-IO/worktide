<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog;

use App\Catalog\ProductValueStore;
use App\Entity\Enum\ProductAttributeInputType;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeGroup;
use App\Entity\ProductAttributeGroupItem;
use App\Entity\ProductAttributeOption;
use App\Entity\ProductAttributeSet;
use App\Entity\ProductValue\ProductValueOption;
use App\Entity\ProductValue\ProductValueVarchar;
use App\Entity\User;
use App\Entity\Workspace;
use App\Tests\Support\TenantFixtureTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * ERP E0d — attribute schema and the protection of product values (erp-plan 2.7).
 */
final class ProductAttributesTest extends WebTestCase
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

    // --- rights -----------------------------------------------------------------

    public function testAdminCreatesAttributeMemberCannotButCanRead(): void
    {
        $ctx = $this->seed();
        $payload = ['code' => 'colour', 'name' => 'Farbe', 'inputType' => 'select', 'nameTranslations' => ['en' => 'Colour'], 'isFilterable' => true, 'isVariantAxis' => true];

        $this->postJson($ctx['member'], '/v1/product_attributes', $ctx['ws'], $payload);
        self::assertSame(403, $this->responseStatus(), $this->rawBody());

        $this->postJson($ctx['admin'], '/v1/product_attributes', $ctx['ws'], $payload);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        self::assertSame(['en' => 'Colour'], $this->jsonBody()['nameTranslations']);
        // The flags keep their is-prefix in JSON (the SPA reads isFilterable, not filterable).
        self::assertTrue($this->jsonBody()['isFilterable'] ?? null, $this->rawBody());
        self::assertTrue($this->jsonBody()['isVariantAxis'] ?? null);
        self::assertFalse($this->jsonBody()['isArchived'] ?? null);

        $this->apiGet('/v1/product_attributes', $this->jwt($ctx['member']), $this->wsId($ctx['ws']));
        self::assertSame(200, $this->responseStatus());
        self::assertCount(1, $this->collectionIds());
    }

    public function testOtherWorkspaceSeesNothing(): void
    {
        $ctx = $this->seed();
        $this->attribute($ctx['ws'], 'material');
        $other = $this->seed();

        $this->apiGet('/v1/product_attributes', $this->jwt($other['owner']), $this->wsId($other['ws']));
        self::assertSame([], $this->collectionIds());
    }

    public function testCodeIsUniquePerWorkspace(): void
    {
        $ctx = $this->seed();
        $this->attribute($ctx['ws'], 'material');
        $this->postJson($ctx['admin'], '/v1/product_attributes', $ctx['ws'], ['code' => 'material', 'name' => 'Material']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidAttributes(): iterable
    {
        yield 'code with capitals' => [['code' => 'Farbe', 'name' => 'Farbe'], 'code'];
        yield 'variant axis on text' => [['code' => 'x', 'name' => 'X', 'isVariantAxis' => true], 'isVariantAxis'];
        yield 'translatable number' => [['code' => 'x', 'name' => 'X', 'inputType' => 'number', 'isTranslatable' => true], 'isTranslatable'];
        yield 'bad locale key' => [['code' => 'x', 'name' => 'X', 'nameTranslations' => ['english' => 'X']], 'nameTranslations'];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('invalidAttributes')]
    public function testInvalidAttributeIsRejected(array $payload, string $path): void
    {
        $ctx = $this->seed();
        $this->postJson($ctx['admin'], '/v1/product_attributes', $ctx['ws'], $payload);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertContains($path, array_column($this->jsonBody()['violations'] ?? [], 'propertyPath'));
    }

    // --- schema stays stable ----------------------------------------------------

    public function testCodeIsFixedAfterCreation(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $this->apiPatch($this->iri($attr), $this->jwt($ctx['admin']), ['code' => 'stoff']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        self::assertSame('material', $this->reload($attr)->getCode());
    }

    public function testTypeChangesOnlyWithoutValues(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $product = $this->product($ctx['ws']); // before any request: the auditable user is detached afterwards
        $token = $this->jwt($ctx['admin']);

        $this->apiPatch($this->iri($attr), $token, ['inputType' => 'textarea']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        $this->em->clear();
        $attr = $this->reload($attr);
        $attr->setInputType(ProductAttributeInputType::Text);
        $this->em->flush();
        $this->varchar($product, $attr, 'Holz');

        $this->apiPatch($this->iri($attr), $token, ['inputType' => 'number']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('1', $this->jsonBody()['violations'][0]['message']);
    }

    // --- deleting and archiving ---------------------------------------------------

    public function testUnusedAttributeCanBeDeleted(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $this->apiRequest('DELETE', $this->iri($attr), $this->jwt($ctx['admin']));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
    }

    public function testAttributeWithValuesCannotBeDeletedButArchived(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $this->varchar($this->product($ctx['ws']), $attr, 'Holz');
        $token = $this->jwt($ctx['admin']);

        $this->apiRequest('DELETE', $this->iri($attr), $token);
        self::assertSame(409, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('Archive', $this->rawBody());
        $this->em->clear();

        $this->apiPatch($this->iri($attr), $token, ['isArchived' => true]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertNotNull($this->jsonBody()['archivedAt']);
        self::assertSame(1, $this->store()->countForAttribute($this->reload($attr)));

        $this->apiGet('/v1/product_attributes?isArchived=false', $token, $this->wsId($ctx['ws']));
        self::assertSame([], $this->collectionIds());
    }

    public function testMemberCannotDeleteOrArchive(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $token = $this->jwt($ctx['member']);
        $this->apiRequest('DELETE', $this->iri($attr), $token);
        self::assertSame(403, $this->responseStatus());
        $this->apiPatch($this->iri($attr), $token, ['isArchived' => true]);
        self::assertSame(403, $this->responseStatus());
    }

    /** The database refuses too, for writes that bypass Doctrine. */
    public function testDatabaseRestrictsRawDelete(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $this->varchar($this->product($ctx['ws']), $attr, 'Holz');
        $conn = $this->em->getConnection();
        $conn->executeStatement('SAVEPOINT raw_delete');
        try {
            $conn->executeStatement('DELETE FROM product_attributes WHERE id = ?', [$attr->getId()->toBinary()], [\Doctrine\DBAL\ParameterType::BINARY]);
            self::fail('RESTRICT did not stop the delete');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
            $conn->executeStatement('ROLLBACK TO SAVEPOINT raw_delete');
        }
        self::assertSame(1, $this->store()->countForAttribute($attr));
    }

    public function testWorkspacePurgeClearsValuesFirst(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $this->varchar($this->product($ctx['ws']), $attr, 'Holz');
        $keep = $this->seed();
        $keepAttr = $this->attribute($keep['ws'], 'material');
        $this->varchar($this->product($keep['ws']), $keepAttr, 'Stein');

        self::assertSame(1, $this->store()->purgeWorkspaces([$ctx['ws']]));
        $this->em->getConnection()->executeStatement('DELETE FROM workspaces WHERE id = ?', [$ctx['ws']->getId()->toBinary()], [\Doctrine\DBAL\ParameterType::BINARY]);
        self::assertSame(1, $this->store()->countForAttribute($keepAttr));
    }

    // --- options ----------------------------------------------------------------

    public function testOptionsOnlyForSelectAttributes(): void
    {
        $ctx = $this->seed();
        $text = $this->attribute($ctx['ws'], 'material');
        $this->postJson($ctx['admin'], '/v1/product_attribute_options', $ctx['ws'], ['attribute' => $this->iri($text), 'name' => 'Holz']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());

        $select = $this->attribute($ctx['ws'], 'colour', ProductAttributeInputType::Select);
        $this->postJson($ctx['admin'], '/v1/product_attribute_options', $ctx['ws'], ['attribute' => $this->iri($select), 'name' => 'Rot', 'swatch' => '#CC0000']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $this->postJson($ctx['member'], '/v1/product_attribute_options', $ctx['ws'], ['attribute' => $this->iri($select), 'name' => 'Blau']);
        self::assertSame(403, $this->responseStatus(), $this->rawBody());
    }

    public function testMissingAttributeIsValidationErrorNotCrash(): void
    {
        $ctx = $this->seed();
        $this->postJson($ctx['admin'], '/v1/product_attribute_options', $ctx['ws'], ['name' => 'Rot']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
    }

    public function testOptionCannotMoveToAnotherAttribute(): void
    {
        $ctx = $this->seed();
        $a = $this->attribute($ctx['ws'], 'colour', ProductAttributeInputType::Select);
        $b = $this->attribute($ctx['ws'], 'size', ProductAttributeInputType::Select);
        $red = $this->option($a, 'Rot');
        $this->apiPatch($this->iri($red), $this->jwt($ctx['admin']), ['attribute' => $this->iri($b)]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
    }

    public function testUsedOptionCannotBeDeletedUnusedCan(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'colour', ProductAttributeInputType::Select);
        $red = $this->option($attr, 'Rot');
        $blue = $this->option($attr, 'Blau');
        $this->optionValue($this->product($ctx['ws']), $red);
        $token = $this->jwt($ctx['admin']);

        $this->apiRequest('DELETE', $this->iri($red), $token);
        self::assertSame(409, $this->responseStatus(), $this->rawBody());
        $this->em->clear();
        $this->apiRequest('DELETE', $this->iri($blue), $token);
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
    }

    public function testMergeMovesValuesAndDropsDuplicates(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'colour', ProductAttributeInputType::Multiselect);
        $red = $this->option($attr, 'rot');
        $rot = $this->option($attr, 'Rot');
        $onlyOld = $this->product($ctx['ws']);
        $both = $this->product($ctx['ws']);
        $this->optionValue($onlyOld, $red);
        $this->optionValue($both, $red);
        $this->optionValue($both, $rot);

        [$redId, $rotId] = [$red->getId(), $rot->getId()]; // removal nulls the id on the object
        $this->mergeRequest($ctx['admin'], $red, $rot);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(2, $this->jsonBody()['products']);

        $this->em->clear();
        self::assertNull($this->em->find(ProductAttributeOption::class, $redId));
        self::assertSame(2, $this->store()->countForOption($this->em->find(ProductAttributeOption::class, $rotId)));
    }

    public function testMergeRules(): void
    {
        $ctx = $this->seed();
        $colour = $this->attribute($ctx['ws'], 'colour', ProductAttributeInputType::Select);
        $size = $this->attribute($ctx['ws'], 'size', ProductAttributeInputType::Select);
        $red = $this->option($colour, 'Rot');
        $xl = $this->option($size, 'XL');

        $this->mergeRequest($ctx['member'], $red, $this->option($colour, 'Rot2'));
        self::assertSame(403, $this->responseStatus(), 'member');
        $this->mergeRequest($ctx['admin'], $red, $xl);
        self::assertSame(422, $this->responseStatus(), 'other attribute');
        $this->mergeRequest($ctx['admin'], $red, $red);
        self::assertSame(422, $this->responseStatus(), 'itself');

        $other = $this->seed();
        $this->mergeRequest($other['owner'], $red, $red);
        self::assertSame(404, $this->responseStatus(), 'foreign workspace');
    }

    // --- sets -------------------------------------------------------------------

    public function testSetGroupsAndPlacementRules(): void
    {
        $ctx = $this->seed();
        $set = (new ProductAttributeSet())->setName('Standard');
        $set->setWorkspace($this->managed($ctx['ws']));
        $this->em->persist($set);
        $this->em->flush();
        $token = $this->jwt($ctx['admin']);

        $this->postJson($ctx['admin'], '/v1/product_attribute_groups', $ctx['ws'], ['attributeSet' => $this->iri($set), 'name' => 'Allgemein']);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $groupIri = $this->jsonBody()['@id'];
        $this->postJson($ctx['admin'], '/v1/product_attribute_groups', $ctx['ws'], ['attributeSet' => $this->iri($set), 'name' => 'Technik']);
        $secondIri = $this->jsonBody()['@id'];

        $attr = $this->attribute($ctx['ws'], 'material');
        $this->postJson($ctx['admin'], '/v1/product_attribute_group_items', $ctx['ws'], ['group' => $groupIri, 'attribute' => $this->iri($attr)]);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
        $itemIri = $this->jsonBody()['@id'];

        // Once per set, even in another group.
        $this->postJson($ctx['admin'], '/v1/product_attribute_group_items', $ctx['ws'], ['group' => $secondIri, 'attribute' => $this->iri($attr)]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());

        // Moving within the set is fine.
        $this->apiPatch($itemIri, $token, ['group' => $secondIri]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());

        // Another workspace's attribute cannot be placed (admin of both).
        $foreign = $this->seed();
        $this->makeMember($this->managed($ctx['admin']), $this->managed($foreign['ws']), WorkspaceMemberRole::Admin);
        $this->em->flush();
        $foreignAttr = $this->attribute($foreign['ws'], 'weight');
        $this->postJson($ctx['admin'], '/v1/product_attribute_group_items', $ctx['ws'], ['group' => $groupIri, 'attribute' => $this->iri($foreignAttr)]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
    }

    public function testMovingToAnotherSetIsRejected(): void
    {
        $ctx = $this->seed();
        [$a, $b] = [$this->set($ctx['ws'], 'A'), $this->set($ctx['ws'], 'B')];
        $ga = $this->group($a);
        $gb = $this->group($b);
        $item = (new ProductAttributeGroupItem())->setGroup($this->managed($ga))->setAttribute($this->attribute($ctx['ws'], 'material'));
        $this->em->persist($item);
        $this->em->flush();

        $this->apiPatch($this->iri($item), $this->jwt($ctx['admin']), ['group' => $this->iri($gb)]);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
    }

    public function testRemovingFromSetKeepsValues(): void
    {
        $ctx = $this->seed();
        $attr = $this->attribute($ctx['ws'], 'material');
        $item = (new ProductAttributeGroupItem())->setGroup($this->group($this->set($ctx['ws'], 'A')))->setAttribute($this->managed($attr));
        $this->em->persist($item);
        $this->em->flush();
        $this->varchar($this->product($ctx['ws']), $attr, 'Holz');

        $this->apiRequest('DELETE', $this->iri($item), $this->jwt($ctx['admin']));
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
        self::assertSame(1, $this->store()->countForAttribute($attr));
    }

    // --- helpers ------------------------------------------------------------------

    /** @return array{ws: Workspace, owner: User, admin: User, member: User} */
    private function seed(): array
    {
        $ws = $this->makeWorkspace('cat' . bin2hex(random_bytes(3)));
        $owner = $this->makeUser('owner-' . uniqid() . '@example.test');
        $admin = $this->makeUser('admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('member-' . uniqid() . '@example.test');
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->makeMember($admin, $ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $ws, WorkspaceMemberRole::Member);
        $this->em->flush();

        return ['ws' => $ws, 'owner' => $owner, 'admin' => $admin, 'member' => $member];
    }

    /**
     * The test shares the client's EntityManager, which API requests clear:
     * re-attach fixtures before using them in a new relation.
     *
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function managed(object $entity): object
    {
        return $this->em->contains($entity) ? $entity : $this->em->find($entity::class, $entity->getId());
    }

    private function attribute(Workspace $ws, string $code, ProductAttributeInputType $type = ProductAttributeInputType::Text): ProductAttribute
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

    private function product(Workspace $ws): Product
    {
        $p = (new Product())->setName('Artikel')->setSlug('artikel-' . uniqid());
        $p->setWorkspace($this->managed($ws));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function varchar(Product $p, ProductAttribute $a, string $value): void
    {
        $this->em->persist((new ProductValueVarchar($this->managed($p), $this->managed($a)))->setValue($value));
        $this->em->flush();
    }

    private function optionValue(Product $p, ProductAttributeOption $o): void
    {
        $this->em->persist(new ProductValueOption($this->managed($p), $this->managed($o->getAttribute()), $this->managed($o)));
        $this->em->flush();
    }

    private function mergeRequest(User $user, ProductAttributeOption $from, ProductAttributeOption $into): void
    {
        $this->apiRequest('POST', $this->iri($from) . '/merge', $this->jwt($user), ['CONTENT_TYPE' => 'application/json'], json_encode(['into' => $this->iri($into)], \JSON_THROW_ON_ERROR));
    }

    private function reload(ProductAttribute $a): ProductAttribute
    {
        return $this->em->find(ProductAttribute::class, $a->getId());
    }

    private function store(): ProductValueStore
    {
        return self::getContainer()->get(ProductValueStore::class);
    }

    private function iri(object $entity): string
    {
        $segment = [
            ProductAttribute::class => 'product_attributes',
            ProductAttributeOption::class => 'product_attribute_options',
            ProductAttributeSet::class => 'product_attribute_sets',
            ProductAttributeGroup::class => 'product_attribute_groups',
            ProductAttributeGroupItem::class => 'product_attribute_group_items',
        ][$entity::class];

        return '/v1/' . $segment . '/' . $entity->getId()->toRfc4122();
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
}
