<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\Project;
use App\Entity\ProjectStatus;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every collection filter must resolve to a property. API Platform derives it
 * from the parameter key via the resource's property metadata; for a boolean
 * with an `isX()` getter the serializer calls the property `x`, so a key
 * `isX` finds nothing and every request using it fails with a 400 ("must
 * specify a property") — the SPA's "Meine Projekte" list broke exactly so.
 *
 * Calls each GetCollection once per parameter with a harmless value and fails
 * on that error (or a 500). It does not judge the result rows.
 */
final class QueryParameterPropertyTest extends WebTestCase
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

    public function testEveryFilterResolvesToAProperty(): void
    {
        $ws = $this->makeWorkspace('qp');
        $owner = $this->makeUser('qp-' . uniqid() . '@example.test');
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $this->em->flush();
        $token = $this->jwt($owner);

        $names = self::getContainer()->get(ResourceNameCollectionFactoryInterface::class);
        $metadata = self::getContainer()->get(ResourceMetadataCollectionFactoryInterface::class);

        $broken = [];
        $checked = 0;
        foreach ($names->create() as $class) {
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if (!$operation instanceof GetCollection) {
                        continue;
                    }
                    $template = (string) $operation->getUriTemplate();
                    $path = (string) preg_replace('/\{\._format\}$/', '', $template);
                    if (str_contains($path, '{')) {
                        continue; // sub-resource collections need parent ids
                    }
                    foreach ($operation->getParameters() ?? [] as $parameter) {
                        $key = $parameter->getKey();
                        if (str_contains((string) $key, ':property')) {
                            continue; // order[]/exists[] carry explicit property lists
                        }
                        $query = http_build_query([$key => $this->sampleValue($parameter)]);
                        $this->apiRequest('GET', '/v1' . $path . '?' . $query, $token, [
                            'HTTP_X_WORKSPACE_ID' => $ws->getId()->toRfc4122(),
                        ]);
                        ++$checked;
                        $status = $this->responseStatus();
                        if ($status >= 500 || str_contains($this->rawBody(), 'must specify a property')) {
                            $broken[] = sprintf('%s ?%s → %d', $path, $key, $status);
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(100, $checked, 'Sanity: the walk reached the filters.');
        self::assertSame([], $broken);
    }

    public function testArchivedFilterReallyFilters(): void
    {
        // The case that surfaced the bug: the SPA's "Meine Projekte" asks for isArchived=false.
        $ws = $this->makeWorkspace('qp-arch');
        $owner = $this->makeUser('qp-arch-' . uniqid() . '@example.test');
        $this->makeMember($owner, $ws, WorkspaceMemberRole::Owner);
        $status = (new ProjectStatus())->setName('Aktiv');
        $status->setWorkspace($ws);
        $this->em->persist($status);
        $active = (new Project())->setName('Läuft')->setKey('RUN')->setStatus($status);
        $archived = (new Project())->setName('Alt')->setKey('OLD')->setStatus($status)->setIsArchived(true);
        foreach ([$active, $archived] as $project) {
            $project->setWorkspace($ws);
            $this->em->persist($project);
        }
        $this->em->flush();
        $token = $this->jwt($owner);
        $wsHeader = ['HTTP_X_WORKSPACE_ID' => $ws->getId()->toRfc4122()];

        $this->apiRequest('GET', '/v1/projects?isArchived=false', $token, $wsHeader);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame([$active->getId()->toRfc4122()], $this->collectionIds());

        $this->apiRequest('GET', '/v1/projects?isArchived=true', $token, $wsHeader);
        self::assertSame([$archived->getId()->toRfc4122()], $this->collectionIds());
    }

    private function sampleValue(object $parameter): string
    {
        $filter = $parameter->getFilter();
        $short = \is_object($filter) ? (new \ReflectionClass($filter))->getShortName() : (string) $filter;

        return match (true) {
            (string) $parameter->getNativeType() === 'bool' => 'true',
            str_contains($short, 'Uuid') => '00000000-0000-7000-8000-000000000000',
            str_contains($short, 'Date') => '2027-01-01',
            default => 'x',
        };
    }
}
