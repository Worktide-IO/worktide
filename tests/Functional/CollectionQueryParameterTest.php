<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Product;
use App\Entity\Tag;
use App\Entity\User;
use App\Entity\Workspace;
use App\Entity\WorkspaceMember;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Pins the query-string contract of the collection filters (API Platform
 * `QueryParameter`s on GetCollection) to what the SPA's dataProvider sends:
 *
 *  - relations and uuid columns accept an IRI *or* a bare uuid, single or `[]`
 *    (UuidExactFilter) — `id[]` batching in getMany() relies on it;
 *  - an unparseable id yields no rows instead of being silently dropped, which
 *    would widen the result to "everything";
 *  - `order[x]` only sorts by whitelisted properties;
 *  - `attr[key]` / `attr[key][]` facet filtering (JsonAttributeFilter);
 *  - RangeFilter `between` still works;
 *  - filters are collection-only: an item GET ignores them.
 *
 * Product is used because it carries every filter kind in one resource.
 */
final class CollectionQueryParameterTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $conn = $this->em->getConnection();
        if ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
        parent::tearDown();
    }

    public function testIdsAcceptIriAndUuidSingleAndList(): void
    {
        [$token, $ws, $p] = $this->seed();
        [$a, $b, $c] = [$p['a'], $p['b'], $p['c']];

        self::assertSame([$a], $this->ids("/v1/products?id=$a", $token));
        self::assertSame([$a], $this->ids("/v1/products?id=/v1/products/$a", $token));

        // getMany() batching: mixed IRI + uuid in one list.
        self::assertEqualsCanonicalizing([$a, $b], $this->ids("/v1/products?id[]=/v1/products/$a&id[]=$b", $token));

        // A bad entry is dropped, the valid ones still filter.
        self::assertSame([$c], $this->ids("/v1/products?id[]=not-a-uuid&id[]=$c", $token));

        // Nothing valid → no rows, never "filter ignored → everything".
        self::assertSame([], $this->ids('/v1/products?id=not-a-uuid', $token));
        self::assertSame([], $this->ids('/v1/products?id[]=x&id[]=y', $token));

        // Relation: workspace by IRI and by uuid.
        $wsId = $ws->getId()?->toRfc4122();
        self::assertCount(3, $this->ids("/v1/products?workspace=/v1/workspaces/$wsId", $token));
        self::assertCount(3, $this->ids("/v1/products?workspace=$wsId", $token));

        // Nested path (tags.id).
        self::assertSame([$a], $this->ids('/v1/products?tags.id=' . $p['tag'], $token));
    }

    public function testOrderIsWhitelisted(): void
    {
        [$token, , $p] = $this->seed();

        self::assertSame([$p['c'], $p['b'], $p['a']], $this->ids('/v1/products?order[priceCents]=desc', $token, sorted: false));
        self::assertSame([$p['a'], $p['b'], $p['c']], $this->ids('/v1/products?order[priceCents]=asc', $token, sorted: false));

        // `description` is not in the whitelist: must not become a sort key (and must not 500).
        $this->get('/v1/products?order[description]=desc', $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->get('/v1/products?order[attributes]=asc', $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testAttributeFacetsRangeAndPartial(): void
    {
        [$token, , $p] = $this->seed();

        self::assertSame([$p['a']], $this->ids('/v1/products?attr[Farbe]=rot', $token));
        self::assertEqualsCanonicalizing([$p['a'], $p['b']], $this->ids('/v1/products?attr[Farbe][]=rot&attr[Farbe][]=blau', $token));
        self::assertSame([$p['b']], $this->ids('/v1/products?attr[Farbe][]=blau&attr[Steuer]=7%25', $token));

        self::assertEqualsCanonicalizing([$p['a'], $p['b']], $this->ids('/v1/products?priceCents[between]=100..200', $token));
        self::assertSame([$p['c']], $this->ids('/v1/products?priceCents[gt]=200', $token));

        self::assertSame([$p['b']], $this->ids('/v1/products?sku=QP-B', $token));
        self::assertCount(3, $this->ids('/v1/products?sku=QP-', $token));
    }

    public function testItemGetIgnoresCollectionFilters(): void
    {
        [$token, , $p] = $this->seed();

        $this->get('/v1/products/' . $p['a'] . '?id=' . $p['b'] . '&sku=nope', $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /** @return array{0: string, 1: Workspace, 2: array<string, string>} */
    private function seed(): array
    {
        $ws = (new Workspace())
            ->setName('QP')
            ->setSlug('qp-' . substr(Uuid::v7()->toRfc4122(), 0, 8))
            ->setLocale('de')
            ->setTimezone('Europe/Berlin')
            ->setSettings([]);
        $this->em->persist($ws);

        $user = (new User())->setEmail('qp.' . substr(Uuid::v7()->toRfc4122(), 0, 8) . '@example.test')
            ->setFirstName('Q')->setLastName('P')->setRoles([]);
        $user->setPassword('x');
        $this->em->persist($user);
        $this->em->persist((new WorkspaceMember())->setUser($user)->setWorkspace($ws)->setRole(WorkspaceMemberRole::Owner));

        $tag = (new Tag())->setName('qp-tag');
        $tag->setWorkspace($ws);
        $this->em->persist($tag);

        $ids = ['tag' => ''];
        foreach ([['a', 100, ['Farbe' => 'rot', 'Steuer' => '19%']], ['b', 200, ['Farbe' => 'blau', 'Steuer' => '7%']], ['c', 300, null]] as [$k, $price, $attrs]) {
            $product = (new Product())->setName("QP $k")->setSlug("qp-$k-" . substr(Uuid::v7()->toRfc4122(), 0, 8))
                ->setSku('QP-' . strtoupper($k))->setPriceCents($price)->setAttributes($attrs);
            $product->setWorkspace($ws);
            if ($k === 'a') {
                $product->addTag($tag);
            }
            $this->em->persist($product);
            $products[$k] = $product;
        }
        $this->em->flush();

        foreach ($products as $k => $product) {
            $ids[$k] = $product->getId()?->toRfc4122() ?? '';
        }
        $ids['tag'] = $tag->getId()?->toRfc4122() ?? '';

        return [self::getContainer()->get(JWTTokenManagerInterface::class)->create($user), $ws, $ids];
    }

    private function get(string $uri, string $token): void
    {
        $this->client->request('GET', $uri, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
    }

    /** @return list<string> member uuids (sorted unless the test checks order) */
    private function ids(string $uri, string $token, bool $sorted = true): array
    {
        $this->get($uri, $token);
        $res = $this->client->getResponse();
        self::assertSame(200, $res->getStatusCode(), $uri . ' → ' . mb_substr((string) $res->getContent(), 0, 400));
        $data = json_decode((string) $res->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        $ids = array_map(static fn (array $m) => basename((string) $m['@id']), $data['member'] ?? $data['hydra:member'] ?? []);
        if ($sorted) {
            sort($ids);
        }

        return $ids;
    }
}
