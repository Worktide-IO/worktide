<?php

declare(strict_types=1);

namespace App\ApiPlatform\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\WorkspaceModule;
use App\Module\RequiresModule;
use Doctrine\ORM\QueryBuilder;

/**
 * Hides the rows of a {@see RequiresModule} resource in workspaces where that
 * module is off: collections come back empty, items 404 — the endpoint looks
 * as if it did not exist for that workspace. Runs in addition to
 * WorkspaceScopeExtension, which already limits rows to the caller's
 * workspaces; this adds "… and the module is enabled there".
 *
 * Deliberately no super-admin bypass: a switched-off module is a missing
 * feature, not a permission question.
 */
final class ModuleScopeExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    /** @var array<class-string, ?RequiresModule> */
    private array $attributeCache = [];

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->apply($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->apply($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    private function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass): void
    {
        $requires = $this->requiredModule($resourceClass);
        if ($requires === null) {
            return;
        }

        $root = $queryBuilder->getRootAliases()[0];
        $alias = $queryNameGenerator->generateJoinAlias('wsmod');
        $codeParam = $queryNameGenerator->generateParameterName('moduleCode');

        $queryBuilder
            ->andWhere(\sprintf(
                'EXISTS (SELECT 1 FROM %s %s WHERE %s.workspace = %s.workspace AND %s.code IN (:%s) AND %s.enabled = true)',
                WorkspaceModule::class, $alias, $alias, $root, $alias, $codeParam, $alias,
            ))
            ->setParameter($codeParam, array_map(static fn ($m) => $m->value, $requires->modules));
    }

    /** @param class-string $resourceClass */
    private function requiredModule(string $resourceClass): ?RequiresModule
    {
        if (!\array_key_exists($resourceClass, $this->attributeCache)) {
            $attributes = (new \ReflectionClass($resourceClass))->getAttributes(RequiresModule::class);
            $this->attributeCache[$resourceClass] = $attributes === [] ? null : $attributes[0]->newInstance();
        }

        return $this->attributeCache[$resourceClass];
    }
}
