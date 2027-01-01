<?php

declare(strict_types=1);

namespace App\ApiPlatform\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractUuidFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\State\ParameterNotFound;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Exact match on a uuid column or an association, by IRI *or* bare uuid.
 *
 * Declared through a QueryParameter (`new QueryParameter(filter: new UuidExactFilter())`).
 * It replaces two legacy filters with one URL contract:
 *  - SearchFilter 'exact' on relations, which accepted both `?project=/v1/projects/<uuid>`
 *    and `?project=<uuid>`. API Platform's IriFilter only takes IRIs (a bare uuid is a
 *    500, and an invalid entry in a list silently truncates the list), and its
 *    UuidFilter only takes uuids — both would break existing clients (SPA, portal,
 *    MCP, personal-access-token users).
 *  - our old AbstractFilter-based UuidExactFilter on uuid columns (`?id[]=…`, `?targetId=…`).
 *
 * Joins, nested paths (`tags.id`, `members.user`), collection associations and the
 * uuid → BINARY(16) conversion come from AbstractUuidFilter; this class only
 * normalises the input. Values that are neither a uuid nor an IRI ending in one are
 * dropped; if none is left the query matches nothing — a malformed filter must never
 * widen the result to the unfiltered collection.
 */
final class UuidExactFilter extends AbstractUuidFilter
{
    private const STRING_SCHEMA = ['type' => 'string'];

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'] ?? null;
        if (!$parameter instanceof Parameter) {
            return;
        }

        $value = $parameter->getValue();
        if ($value instanceof ParameterNotFound || null === $value || '' === $value || [] === $value) {
            return;
        }

        $uuids = [];
        foreach (\is_array($value) ? $value : [$value] as $candidate) {
            if (null !== $uuid = self::toUuid($candidate)) {
                $uuids[] = $uuid;
            }
        }

        if ([] === $uuids) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        // Keep the caller's shape: a list stays a list (IN), a scalar stays a scalar (=).
        $normalised = \is_array($value) ? array_values(array_unique($uuids)) : $uuids[0];
        $context['parameter'] = $parameter->withValue($normalised);

        parent::apply($queryBuilder, $queryNameGenerator, $resourceClass, $operation, $context);
    }

    /**
     * Accepts `<uuid>`, `/v1/projects/<uuid>` or an absolute IRI URL; returns the
     * canonical rfc4122 string or null.
     */
    private static function toUuid(mixed $candidate): ?string
    {
        if (!\is_string($candidate)) {
            return null;
        }

        $candidate = trim($candidate);
        if (str_contains($candidate, '/')) {
            $path = parse_url($candidate, \PHP_URL_PATH);
            $candidate = \is_string($path) ? basename(rtrim($path, '/')) : '';
        }

        return Uuid::isValid($candidate) ? Uuid::fromString($candidate)->toRfc4122() : null;
    }

    protected function getDoctrineParameterType(): ParameterType
    {
        return ParameterType::BINARY;
    }

    protected function getDoctrineArrayParameterType(): ArrayParameterType
    {
        return ArrayParameterType::BINARY;
    }

    /**
     * Plain strings, not `format: uuid`: parameter validation is derived from this
     * schema and would otherwise reject IRIs before the filter sees them.
     *
     * @return array<string, mixed>
     */
    public function getSchema(Parameter $parameter): array
    {
        if (false === $parameter->getCastToArray()) {
            return self::STRING_SCHEMA;
        }

        return ['oneOf' => [self::STRING_SCHEMA, ['type' => 'array', 'items' => self::STRING_SCHEMA]]];
    }

    public function getOpenApiParameters(Parameter $parameter): OpenApiParameter|array|null
    {
        $in = $parameter instanceof QueryParameter ? 'query' : 'header';
        $description = 'Exact match by IRI or uuid.';

        return [
            new OpenApiParameter(name: $parameter->getKey(), in: $in, description: $description, schema: self::STRING_SCHEMA),
            new OpenApiParameter(
                name: $parameter->getKey().'[]',
                in: $in,
                description: $description,
                schema: ['type' => 'array', 'items' => self::STRING_SCHEMA],
                style: 'deepObject',
                explode: true,
            ),
        ];
    }
}
