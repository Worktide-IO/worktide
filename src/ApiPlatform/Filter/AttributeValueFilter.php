<?php

declare(strict_types=1);

namespace App\ApiPlatform\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\JsonSchemaFilterInterface;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\State\ParameterNotFound;
use App\Entity\ProductAttribute;
use App\Entity\ProductValue\ProductValueDatetime;
use App\Entity\ProductValue\ProductValueDecimal;
use App\Entity\ProductValue\ProductValueInt;
use App\Entity\ProductValue\ProductValueOption;
use App\Entity\ProductValue\ProductValueText;
use App\Entity\ProductValue\ProductValueVarchar;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Filters products by typed attribute values (erp-plan 2.7):
 *
 *   ?av[farbe]=<option uuid>                 select / multiselect: option id
 *   ?av[farbe][]=<uuid>&av[farbe][]=<uuid>   several values of one attribute OR together
 *   ?av[material]=Holz&av[wasserdicht]=1     different attributes AND together
 *
 * Text matches exactly, booleans as 1/0, numbers and dates by their value.
 * Only default-channel values count (channel-specific values are for the
 * channel export, not the back-office list). The attribute is looked up by
 * code within the product's own workspace — a code never reaches another
 * workspace's rows.
 */
final class AttributeValueFilter implements FilterInterface, JsonSchemaFilterInterface, OpenApiParameterFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    private const string CODE_RE = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * Which value entity may hold a plain (non-option) value, and which input
     * shape fits its column. Sending a value to a column it cannot be cast to
     * would make MySQL's strict mode fail the whole query (a UUID compared
     * with a DATETIME), so each value only goes where it fits.
     */
    private const array SCALAR_ENTITIES = [
        ProductValueVarchar::class => null,
        ProductValueText::class => null,
        ProductValueInt::class => '/^-?\d{1,10}$/',
        ProductValueDecimal::class => '/^-?\d{1,14}(\.\d{1,6})?$/',
        ProductValueDatetime::class => '/^\d{4}-\d{2}-\d{2}$/',
    ];

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $parameter = $context['parameter'] ?? null;
        $value = $parameter instanceof Parameter ? $parameter->getValue() : null;
        if ($value instanceof ParameterNotFound || !\is_array($value)) {
            return;
        }
        $alias = $queryBuilder->getRootAliases()[0];

        foreach ($value as $code => $raw) {
            if (!\is_string($code) || preg_match(self::CODE_RE, $code) !== 1) {
                continue;
            }
            $values = array_values(array_filter(
                \is_array($raw) ? $raw : [$raw],
                static fn ($v) => \is_scalar($v) && (string) $v !== '',
            ));
            if ($values === []) {
                continue;
            }

            $codeParam = $queryNameGenerator->generateParameterName('avCode');
            $queryBuilder->setParameter($codeParam, $code);
            // DQL aliases must be unique across the whole query, so each subquery gets its own.
            $attrDql = static fn (): string => sprintf('SELECT %1$s.id FROM %2$s %1$s WHERE %1$s.code = :%3$s AND %1$s.workspace = %4$s.workspace', $queryNameGenerator->generateJoinAlias('ava'), ProductAttribute::class, $codeParam, $alias);

            $ors = [];
            $optionIds = array_values(array_filter(array_map(
                static fn ($v) => Uuid::isValid((string) $v) ? Uuid::fromString((string) $v)->toBinary() : null,
                $values,
            )));
            if ($optionIds !== []) {
                $v = $queryNameGenerator->generateJoinAlias('avo');
                $idsParam = $queryNameGenerator->generateParameterName('avOpt');
                $queryBuilder->setParameter($idsParam, $optionIds, ArrayParameterType::BINARY);
                $ors[] = sprintf(
                    'EXISTS (SELECT 1 FROM %s %s WHERE %2$s.product = %s AND %2$s.channel = \'\' AND %2$s.attribute IN (%s) AND IDENTITY(%2$s.option) IN (:%s))',
                    ProductValueOption::class, $v, $alias, $attrDql(), $idsParam,
                );
            }

            foreach (self::SCALAR_ENTITIES as $entity => $shape) {
                $fitting = array_values(array_filter(
                    array_map('strval', $values),
                    static fn (string $v) => $shape === null || preg_match($shape, $v) === 1,
                ));
                if ($fitting === []) {
                    continue;
                }
                $v = $queryNameGenerator->generateJoinAlias('avs');
                $valsParam = $queryNameGenerator->generateParameterName('avVal');
                $queryBuilder->setParameter($valsParam, $fitting);
                $ors[] = sprintf(
                    'EXISTS (SELECT 1 FROM %s %s WHERE %2$s.product = %s AND %2$s.channel = \'\' AND %2$s.attribute IN (%s) AND %2$s.value IN (:%s))',
                    $entity, $v, $alias, $attrDql(), $valsParam,
                );
            }

            $queryBuilder->andWhere('(' . implode(' OR ', $ors) . ')');
        }
    }

    /** @return array<string, mixed> */
    public function getSchema(Parameter $parameter): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => [
                'oneOf' => [['type' => 'string'], ['type' => 'array', 'items' => ['type' => 'string']]],
            ],
        ];
    }

    public function getOpenApiParameters(Parameter $parameter): OpenApiParameter|array|null
    {
        return new OpenApiParameter(
            name: $parameter->getKey(),
            in: 'query',
            description: 'Filter by attribute value, keyed by attribute code, e.g. av[farbe]=<option id> (repeat for OR).',
            schema: $this->getSchema($parameter),
            style: 'deepObject',
            explode: true,
        );
    }
}
